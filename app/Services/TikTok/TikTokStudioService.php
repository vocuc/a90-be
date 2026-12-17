<?php

namespace App\Services\TikTok;

use App\Exceptions\BusinessException;
use App\Models\Channel;
use App\Models\TikTokConnection;
use App\Models\TikTokVideo;
use App\Models\TikTokVideoInsight;
use App\Support\HookTypes;
use App\Support\PostSamples;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Số liệu TikTok Studio do máy FlowKit đọc (D:\FlowKit\so-lieu-tiktok) gửi về + bảng phân tích ở tab Số liệu của kênh.
 * a90-fe note/so-lieu-tiktok-studio.txt. Chỉ là số liệu bài viết, không chứa khái niệm test sản phẩm.
 */
class TikTokStudioService
{
    /** Bài "lên view". */
    public const HIT_VIEWS = 1000;

    /** Bài mới hơn mức này chưa đủ thời gian lên view: không tính vào phân tích. */
    public const MIN_AGE_DAYS = 2;

    /** Lần đọc sâu => [tuổi bài từ, tới dưới (ngày)]. Khoảng rộng hơn 3 ngày để kỳ đọc lỗi / máy tắt vẫn bù được. */
    public const STAGES = ['d4' => [4, 10], 'd14' => [14, 21]];

    private const TOP_TERMS = 30;

    private const INSIGHT_FIELDS = ['photo_count', 'play_seconds', 'avg_watch', 'finish_rate', 'photos_viewed', 'photo_retention',
        'new_followers', 'viewers', 'new_viewer_rate', 'follower_rate', 'sources', 'search_terms'];

    private const DAY_FIELDS = ['views', 'profile_views', 'likes', 'comments', 'shares', 'followers', 'reached'];

    public function __construct(private TikTokStatsService $stats) {}

    /**
     * need_insight: video_id các bài tới tuổi mà chưa đọc sâu, máy FlowKit đọc tiếp.
     *
     * @return array{videos: int, insights: int, days: int, need_insight: string[]}
     */
    public function store(Channel $channel, array $data): array
    {
        $connection = $channel->tiktokConnection ?? throw BusinessException::tiktokNotConnected();
        // Trình duyệt đăng nhập nhầm tài khoản thì số của kênh này lẫn sang kênh kia
        if ($connection->username && strcasecmp($connection->username, $data['username']) !== 0) {
            throw new BusinessException('TIKTOK_WRONG_ACCOUNT', "TikTok Studio đang đăng nhập @{$data['username']}, kênh này là @{$connection->username}.", 409);
        }
        $videos = $data['videos'] ?? [];
        $days = $data['days'] ?? [];
        // Bài đã thuộc tài khoản khác: không ghi đè
        $taken = TikTokVideo::query()->whereIn('video_id', array_column($videos, 'video_id'))
            ->where('open_id', '!=', $connection->open_id)->pluck('video_id')->all();
        $videos = array_values(array_filter($videos, fn ($v) => ! in_array($v['video_id'], $taken, true)));

        $insights = DB::transaction(function () use ($connection, $channel, $videos, $days) {
            $insights = 0;
            foreach ($videos as $v) {
                $insights += (int) $this->storeVideo($connection, $v);
            }
            foreach ($days as $day) {
                // Ngày TikTok chưa tính xong 1 số thì giữ số đã có
                $values = array_filter(Arr::only($day, self::DAY_FIELDS), fn ($x) => $x !== null);
                if ($values) {
                    DB::table('tiktok_channel_stats')->upsert(
                        [['channel_id' => $channel->id, 'stat_on' => $day['date'], 'created_at' => now(), 'updated_at' => now(), ...$values]],
                        ['channel_id', 'stat_on'], [...array_keys($values), 'updated_at']);
                }
            }

            return $insights;
        });
        $this->stats->matchPosts($connection);
        $connection->update(['studio_read_at' => now()]);

        return ['videos' => count($videos), 'insights' => $insights, 'days' => count($days), 'need_insight' => $this->needInsight($connection)];
    }

    private function needInsight(TikTokConnection $connection): array
    {
        $ids = collect();
        foreach (self::STAGES as $stage => [$from, $to]) {
            $ids = $ids->merge(TikTokVideo::query()->where('open_id', $connection->open_id)
                ->where('posted_at', '<=', now()->subDays($from))->where('posted_at', '>', now()->subDays($to))
                ->whereDoesntHave('insights', fn ($q) => $q->where('stage', $stage))->pluck('video_id'));
        }

        return $ids->all();
    }

    private function storeVideo(TikTokConnection $connection, array $v): bool
    {
        $video = TikTokVideo::query()->updateOrCreate(['video_id' => $v['video_id']], [
            'channel_id' => $connection->channel_id,
            'open_id' => $connection->open_id,
            'posted_at' => CarbonImmutable::createFromTimestamp($v['posted_at'], config('app.timezone')),
            'caption' => trim((string) ($v['caption'] ?? '')) ?: null,
            'duration' => $v['duration'],
            'share_url' => $v['share_url'] ?? null,
        ]);
        $video->stats()->updateOrCreate(['read_on' => now()->startOfDay()], [
            'view_count' => $v['views'], 'like_count' => $v['likes'], 'comment_count' => $v['comments'],
            'share_count' => $v['shares'], 'save_count' => $v['saves'],
        ]);
        // TikTok tính xong từng số ở thời điểm khác nhau: số chưa có thì giữ lần đọc trước
        $insight = array_filter(Arr::only($v['insight'] ?? [], self::INSIGHT_FIELDS), fn ($x) => $x !== null);
        $age = $video->posted_at->diffInDays(now());
        $stage = array_key_first(array_filter(self::STAGES, fn ($s) => $age >= $s[0] && $age < $s[1]));
        if (! $insight || ! $stage) {
            return false;
        }
        TikTokVideoInsight::query()->updateOrCreate(['tiktok_video_id' => $video->id, 'stage' => $stage], [...$insight, 'read_at' => now()]);

        return true;
    }

    /**
     * Bài đăng trong $days ngày, đã đủ MIN_AGE_DAYS ngày tuổi. Nhóm theo dạng bài / mẫu bìa / chủ đề / giờ đăng chỉ có bài
     * khớp với A51 (trừ giờ đăng).
     */
    public function analysis(TikTokConnection $connection, int $days): array
    {
        $videos = TikTokVideo::query()->where('open_id', $connection->open_id)
            ->whereBetween('posted_at', [now()->subDays($days), now()->subDays(self::MIN_AGE_DAYS)])
            ->with(['latestStat', 'insight', 'post:id,sample_key,hook_type,topic_id,cover', 'post.topic:id,name'])
            ->get()->filter(fn (TikTokVideo $v) => $v->latestStat);
        $matched = $videos->filter(fn (TikTokVideo $v) => $v->post);
        $samples = PostSamples::all();

        return [
            'days' => $days,
            'hit_views' => self::HIT_VIEWS,
            'min_age_days' => self::MIN_AGE_DAYS,
            'studio_read_at' => $connection->studio_read_at,
            'matched' => $matched->count(),
            'summary' => $this->measure($videos),
            'groups' => [
                'sample' => $this->groups($matched, fn ($v) => $v->post->sample_key ? ($samples[$v->post->sample_key]['name'] ?? $v->post->sample_key) : 'Ảnh thường'),
                'hook' => $this->groups($matched->filter(fn ($v) => $v->post->hook_type), fn ($v) => HookTypes::NAMES[$v->post->hook_type] ?? $v->post->hook_type),
                'cover' => $this->groups($matched, fn ($v) => $v->post->cover['name'] ?? 'Không dùng mẫu bìa'),
                'topic' => $this->groups($matched, fn ($v) => $v->post->topic?->name ?? 'Không chủ đề'),
                'hour' => $this->groups($videos, fn ($v) => $v->posted_at->format('H').' giờ')->sortBy('label')->values(),
            ],
            'sources' => $this->sources($videos),
            'search_terms' => $this->searchTerms($videos),
            'channel_days' => DB::table('tiktok_channel_stats')->where('channel_id', $connection->channel_id)
                ->where('stat_on', '>=', now()->subDays($days)->toDateString())->orderBy('stat_on')
                ->get(['stat_on as date', ...self::DAY_FIELDS]),
        ];
    }

    /** @param  Collection<int, TikTokVideo>  $videos */
    private function groups(Collection $videos, callable $label): Collection
    {
        return $videos->groupBy($label)->map(fn ($items, $name) => ['label' => (string) $name, ...$this->measure($items)])
            ->sortByDesc('median_views')->values();
    }

    /** Trung vị, không dùng trung bình: 1 bài 160K view kéo lệch cả nhóm. */
    private function measure(Collection $videos): array
    {
        $views = $videos->map(fn ($v) => $v->latestStat->view_count);
        $insights = $videos->map(fn ($v) => $v->insight)->filter();
        $hits = $views->filter(fn ($n) => $n >= self::HIT_VIEWS)->count();

        return [
            'posts' => $videos->count(),
            'views' => $views->sum(),
            'median_views' => (int) $views->median(),
            'hits' => $hits,
            'hit_rate' => $videos->count() ? round($hits / $videos->count(), 4) : null,
            'avg_watch' => $this->median($insights->pluck('avg_watch'), 1),
            'finish_rate' => $this->median($insights->pluck('finish_rate'), 4),
            // Tỉ lệ người xem vuốt sang ảnh thứ 2
            'swipe_rate' => $this->median($insights->map(fn ($i) => $i->photo_retention[1] ?? null), 4),
        ];
    }

    private function median(Collection $values, int $decimals): ?float
    {
        $value = $values->filter(fn ($x) => $x !== null)->median();

        return $value === null ? null : round((float) $value, $decimals);
    }

    /** Nguồn view gộp mọi bài, tính theo số view. @return array<string, float> */
    private function sources(Collection $videos): array
    {
        $sum = [];
        foreach ($videos as $v) {
            foreach ($v->insight?->sources ?? [] as $key => $share) {
                $sum[$key] = ($sum[$key] ?? 0) + $share * $v->latestStat->view_count;
            }
        }
        $total = array_sum($sum);
        arsort($sum);

        return $total > 0 ? array_map(fn ($n) => round($n / $total, 4), $sum) : [];
    }

    /** Từ khoá ra view: view ước tính = view bài x phần từ Tìm kiếm x phần của từ khoá. */
    private function searchTerms(Collection $videos): array
    {
        $terms = [];
        foreach ($videos as $v) {
            $search = ($v->insight?->sources['Search'] ?? 0) * $v->latestStat->view_count;
            foreach ($v->insight?->search_terms ?? [] as $t) {
                $term = mb_strtolower($t['term']);
                $terms[$term]['views'] = ($terms[$term]['views'] ?? 0) + $search * $t['share'];
                $terms[$term]['posts'] = ($terms[$term]['posts'] ?? 0) + 1;
            }
        }

        return collect($terms)->map(fn ($t, $term) => ['term' => (string) $term, 'views' => (int) round($t['views']), 'posts' => $t['posts']])
            ->sortByDesc('views')->take(self::TOP_TERMS)->values()->all();
    }
}
