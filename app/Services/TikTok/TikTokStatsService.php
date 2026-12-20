<?php

namespace App\Services\TikTok;

use App\Exceptions\BusinessException;
use App\Models\SocialPost;
use App\Models\TikTokConnection;
use App\Models\TikTokVideo;
use App\Models\TikTokVideoStat;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Đọc số liệu bài TikTok của kênh, khớp với bài đăng của A51 (a90-fe note/test-san-pham-moi.txt mục 3). */
class TikTokStatsService
{
    /** Chặn vòng lặp vô hạn: 50 trang x 20 bài. */
    private const MAX_PAGES = 50;

    private const LOCK_SECONDS = 300;

    public function __construct(private TikTokClient $client, private TikTokTokenManager $tokens) {}

    /**
     * Đọc mọi bài trong days() ngày, ghi số liệu của hôm nay. Lỗi giữa chừng: giữ phần đã đọc, last_synced_at không đổi
     * nên lần chạy sau đọc lại.
     *
     * @return int số bài đã đọc
     */
    public function sync(TikTokConnection $connection): int
    {
        $lock = Cache::lock("tiktok-sync:{$connection->id}", self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new BusinessException('TIKTOK_SYNC_RUNNING', 'Đang đọc số liệu kênh này, vui lòng chờ.', 409);
        }
        try {
            [$count, $username] = $this->readVideos($connection);
            $this->matchPosts($connection);
            $connection->update([
                'last_synced_at' => now(), 'last_error' => null,
                ...($username ? ['username' => $username] : []),
                ...$this->freshProfile($connection),
            ]);

            return $count;
        } catch (TikTokApiException $e) {
            $connection->update(['last_error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]]);
            throw new BusinessException('TIKTOK_ERROR', "TikTok từ chối đọc số liệu ({$e->errorCode}).", 502);
        } finally {
            $lock->release();
        }
    }

    /** Số ngày theo dõi 1 bài kể từ lúc đăng (.env TIKTOK_STATS_DAYS). */
    public static function days(): int
    {
        return config('services.tiktok.stats_days');
    }

    /** Số bài đã đọc / đã khớp trong days() ngày gần nhất (ô "Số liệu TikTok" ở trang kênh). */
    public function summary(TikTokConnection $connection): array
    {
        $videos = $this->recentVideos($connection);

        return ['days' => self::days(), 'videos' => (clone $videos)->count(), 'matched' => $videos->whereNotNull('social_post_id')->count()];
    }

    /** Các bài trong days() ngày kèm số liệu lần đọc gần nhất. $sort: newest | views. */
    public function videos(TikTokConnection $connection, string $sort, int $perPage): LengthAwarePaginator
    {
        return $this->withLatestStats($connection)
            ->select(['tiktok_videos.*', 's.view_count', 's.like_count', 's.comment_count', 's.share_count', 's.save_count'])->with('insight')
            ->when($sort === 'views', fn ($q) => $q->orderByDesc('s.view_count'))
            ->orderByDesc('tiktok_videos.posted_at')->orderByDesc('tiktok_videos.id')
            ->paginate($perPage);
    }

    /** Tổng số liệu lần đọc gần nhất của các bài trong days() ngày. */
    public function totals(TikTokConnection $connection): array
    {
        $sum = $this->withLatestStats($connection)->toBase()
            ->selectRaw('sum(s.view_count) as views, sum(s.like_count) as likes, sum(s.comment_count) as comments, sum(s.share_count) as shares')->first();

        return ['views' => (int) $sum->views, 'likes' => (int) $sum->likes, 'comments' => (int) $sum->comments, 'shares' => (int) $sum->shares];
    }

    private function recentVideos(TikTokConnection $connection): Builder
    {
        return TikTokVideo::query()->where('tiktok_videos.open_id', $connection->open_id)
            ->where('tiktok_videos.posted_at', '>=', now()->subDays(self::days()));
    }

    private function withLatestStats(TikTokConnection $connection): Builder
    {
        return $this->recentVideos($connection)->leftJoin('tiktok_video_stats as s', fn ($join) => $join
            ->on('s.tiktok_video_id', '=', 'tiktok_videos.id')
            ->whereRaw('s.read_on = (select max(x.read_on) from tiktok_video_stats x where x.tiktok_video_id = tiktok_videos.id)'));
    }

    /** @return array{0: int, 1: ?string} [số bài, @username lấy từ link bài] */
    private function readVideos(TikTokConnection $connection): array
    {
        $since = now()->subDays(self::days())->timestamp;
        $cursor = null;
        $count = 0;
        $username = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->tokens->call($connection, fn (string $token) => $this->client->listVideos($token, $cursor));
            // Bài mới nhất trước: gặp bài quá cũ là đã đọc đủ
            $videos = array_filter($data['videos'], fn ($v) => ! empty($v['id']) && ($v['create_time'] ?? 0) >= $since);
            $username = $this->store($connection, $videos) ?? $username;
            $count += count($videos);
            if (! $data['has_more'] || ! $data['cursor'] || $data['cursor'] === $cursor || count($videos) < count($data['videos'])) {
                break;
            }
            $cursor = $data['cursor'];
        }

        return [$count, $username];
    }

    private function store(TikTokConnection $connection, array $videos): ?string
    {
        $stats = [];
        $username = null;
        foreach ($videos as $v) {
            // Bỏ phần ?utm_... (có chứa client key)
            $url = Str::before((string) ($v['share_url'] ?? ''), '?');
            $video = TikTokVideo::query()->updateOrCreate(['video_id' => (string) $v['id']], [
                'channel_id' => $connection->channel_id,
                'open_id' => $connection->open_id,
                'posted_at' => CarbonImmutable::createFromTimestamp((int) $v['create_time'], config('app.timezone')),
                'caption' => trim((string) ($v['video_description'] ?? '')) ?: (trim((string) ($v['title'] ?? '')) ?: null),
                'duration' => (int) ($v['duration'] ?? 0),
                'share_url' => $url !== '' ? Str::limit($url, 500, '') : null,
            ]);
            $stats[] = [
                'tiktok_video_id' => $video->id,
                'read_on' => now()->toDateString(),
                'view_count' => (int) ($v['view_count'] ?? 0),
                'like_count' => (int) ($v['like_count'] ?? 0),
                'comment_count' => (int) ($v['comment_count'] ?? 0),
                'share_count' => (int) ($v['share_count'] ?? 0),
            ];
            if (preg_match('#tiktok\.com/@([^/]+)/#', $url, $m)) {
                $username = Str::limit($m[1], 100, '');
            }
        }
        if ($stats) {
            TikTokVideoStat::query()->upsert($stats, ['tiktok_video_id', 'read_on'], ['view_count', 'like_count', 'comment_count', 'share_count']);
        }

        return $username;
    }

    /** Link avatar TikTok có hạn: lấy lại mỗi lần đọc số liệu. Lỗi thì giữ cái cũ. */
    private function freshProfile(TikTokConnection $connection): array
    {
        try {
            return TikTokConnectionService::profile($this->tokens->call($connection, fn (string $token) => $this->client->userInfo($token)));
        } catch (TikTokApiException|BusinessException) {
            return [];
        }
    }

    /**
     * Gắn bài TikTok với bài A51 theo hashtag "#BM<id>" trong caption (SocialPost::tiktokHashtags); bài đăng trước 2026-12-20 có
     * "[ID bài]" đầu nội dung, vẫn nhận. Không có ID thì bỏ qua, KHÔNG đoán
     * theo giờ / caption (người dùng chốt 2026-12-15). Chỉ nhận bài của kênh, giờ đăng lệch không quá 1 ngày: caption có thể tự
     * có số trong ngoặc, vd "[2026]".
     */
    public function matchPosts(TikTokConnection $connection): void
    {
        $videos = TikTokVideo::query()->where('open_id', $connection->open_id)->whereNull('social_post_id')
            ->where('posted_at', '>=', now()->subDays(self::days()))
            ->where(fn ($q) => $q->where('caption', 'like', '%#'.SocialPost::CODE_PREFIX.'%')->orWhere('caption', 'like', '%[%]%'))->get();
        foreach ($videos as $video) {
            if (! preg_match_all('/#'.SocialPost::CODE_PREFIX.'(\d{1,12})(?!\w)|\[(\d{1,12})\]/iu', $video->caption, $m)) {
                continue;
            }
            $post = SocialPost::query()->whereKey(array_map('intval', array_filter([...$m[1], ...$m[2]])))
                ->where('channel_id', $connection->channel_id)
                ->whereBetween('published_at', [$video->posted_at->copy()->subDay(), $video->posted_at->copy()->addDay()])
                ->whereNotIn('id', TikTokVideo::query()->whereNotNull('social_post_id')->select('social_post_id'))
                ->first(['id']);
            if ($post) {
                $video->update(['social_post_id' => $post->id]);
            }
        }
    }
}
