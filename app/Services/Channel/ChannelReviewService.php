<?php

namespace App\Services\Channel;

use App\Exceptions\BusinessException;
use App\Models\Channel;
use App\Models\ChannelLineup;
use App\Models\ChannelReview;
use App\Models\SocialPost;
use App\Models\TikTokVideo;
use App\Services\TikTok\TikTokStudioService;
use App\Support\HookTypes;
use App\Support\PostSamples;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Đánh giá dạng bài + dạng hook của kênh sau mỗi lần máy FlowKit đọc TikTok Studio (3 ngày / lần). Chủ shop duyệt thì tỉ lệ
 * dạng bài đổi theo và lệnh /lap-ke-hoach nhận nhận xét qua context.review. a90-fe note/so-lieu-tiktok-studio.txt mục 6.
 */
class ChannelReviewService
{
    /** Cộng dồn các bài đăng trong N ngày. */
    public const WINDOW_DAYS = 30;

    /** Ít bài hơn thì không kết luận. */
    public const MIN_POSTS = 20;

    /** So mọi bài ở cùng tuổi: view lần đọc đầu tiên khi bài đủ 4 ngày (tối đa 10 ngày). */
    private const AGE = [4, 10];

    /** Mức thường của 1 bài = view giữa của các bài kênh đăng cách nó tối đa N ngày (view cả kênh lên xuống theo thời gian). */
    private const BASE_DAYS = 3;

    private const UP = 1.3;

    private const DOWN = 0.7;

    private const MIN_HITS = 3;

    private const MIN_PERCENT = 5;

    public function __construct(private ChannelPlanService $plans) {}

    /** Bài đã đăng + khớp TikTok, có hook mà chưa biết dạng. @return Collection<int, SocialPost> */
    public function untypedHooks(Channel $channel): Collection
    {
        return SocialPost::query()->where('channel_id', $channel->id)->whereNull('hook_type')->where('hook', '!=', '')
            ->whereIn('id', TikTokVideo::query()->where('channel_id', $channel->id)->whereNotNull('social_post_id')
                ->where('posted_at', '>=', now()->subDays(self::WINDOW_DAYS))->select('social_post_id'))
            ->orderByDesc('id')->limit(500)->get(['id', 'hook', 'sample_key']);
    }

    /** @param  array<int, int>  $ids  bài không thuộc kênh thì bỏ qua */
    public function postLabels(Channel $channel, array $ids): Collection
    {
        return SocialPost::query()->where('channel_id', $channel->id)->whereKey($ids)->with('topic:id,name')->orderBy('id')
            ->get(['id', 'sample_key', 'hook', 'hook_type', 'title', 'topic_id', 'scheduled_at'])
            ->map(fn (SocialPost $p) => [
                'id' => $p->id,
                'scheduled_at' => $p->scheduled_at?->toIso8601String(),
                'sample_key' => $p->sample_key,
                'sample_name' => $p->sample_key ? (PostSamples::all()[$p->sample_key]['name'] ?? $p->sample_key) : null,
                'hook_type' => $p->hook_type,
                'hook_type_name' => $p->hook_type ? (HookTypes::NAMES[$p->hook_type] ?? $p->hook_type) : null,
                'topic' => $p->topic?->name,
                'hook' => $p->hook,
                'title' => $p->title,
            ])->values();
    }

    /** @param  array<int, array{post_id: int, type: string}>  $items */
    public function saveHookTypes(Channel $channel, array $items): int
    {
        $saved = 0;
        foreach (collect($items)->groupBy('type') as $type => $rows) {
            $saved += SocialPost::query()->where('channel_id', $channel->id)->whereKey($rows->pluck('post_id')->all())
                ->toBase()->update(['hook_type' => $type]);
        }

        return $saved;
    }

    /** Kỳ mới thay kỳ chưa duyệt trước đó (số cộng dồn nên kỳ mới đã gồm cả kỳ cũ). */
    public function create(Channel $channel): ChannelReview
    {
        $connection = $channel->tiktokConnection ?? throw BusinessException::tiktokNotConnected();
        $videos = TikTokVideo::query()->where('open_id', $connection->open_id)
            ->whereBetween('posted_at', [now()->subDays(self::WINDOW_DAYS + self::BASE_DAYS), now()->subDays(self::AGE[0])])
            ->with(['stats', 'insight', 'post:id,sample_key,hook_type'])->get()
            ->map(fn (TikTokVideo $v) => $this->score($v))->filter()->values();
        foreach ($videos as $v) {
            $base = $videos->filter(fn ($x) => abs($x->posted->diffInDays($v->posted)) <= self::BASE_DAYS)->median('views');
            $v->score = $base > 0 ? $v->views / $base : null;
        }
        $videos = $videos->filter(fn ($v) => $v->posted->gte(now()->subDays(self::WINDOW_DAYS)));
        $matched = $videos->filter(fn ($v) => $v->post);
        $all = $this->measure($videos);
        $samples = $this->groups($matched, $all, fn ($v) => $v->post->sample_key, fn ($k) => PostSamples::all()[$k]['name'] ?? $k);
        $hooks = $this->groups($matched, $all, fn ($v) => $v->post->hook_type, fn ($k) => HookTypes::NAMES[$k] ?? $k);

        return DB::transaction(function () use ($channel, $videos, $matched, $all, $samples, $hooks) {
            ChannelReview::query()->where('channel_id', $channel->id)->where('status', ChannelReview::PENDING)
                ->update(['status' => ChannelReview::DISMISSED, 'decided_at' => now()]);

            return ChannelReview::query()->create(['channel_id' => $channel->id, 'status' => ChannelReview::PENDING, 'data' => [
                'window_days' => self::WINDOW_DAYS,
                'min_posts' => self::MIN_POSTS,
                'hit_views' => TikTokStudioService::HIT_VIEWS,
                'posts' => $videos->count(),
                'matched' => $matched->count(),
                'summary' => $all,
                'samples' => $samples,
                'hooks' => $hooks,
                'lineup' => $this->proposeLineup($channel->approvedLineup(), $samples),
            ]]);
        });
    }

    /** Duyệt: đổi tỉ lệ dạng bài nếu kỳ có đề xuất; tuyến đã bị sửa sau lúc đánh giá thì không ghi đè. */
    public function decide(Channel $channel, ChannelReview $review, bool $approve): ChannelReview
    {
        return DB::transaction(function () use ($channel, $review, $approve) {
            $review = ChannelReview::query()->lockForUpdate()->findOrFail($review->id);
            if ($review->status !== ChannelReview::PENDING) {
                throw new BusinessException('REVIEW_DECIDED', 'Kỳ đánh giá này đã được duyệt, bỏ qua hoặc đã có kỳ mới hơn.', 409);
            }
            if ($approve && ($lineup = $review->data['lineup'] ?? null)) {
                if ($channel->approvedLineup()?->id !== $lineup['id']) {
                    throw new BusinessException('LINEUP_CHANGED', 'Tỉ lệ dạng bài đã được sửa sau kỳ đánh giá này. Bỏ qua kỳ này và chờ kỳ sau.', 409);
                }
                $items = array_map(fn ($i) => ['sample_key' => $i['sample_key'], 'percent' => $i['to'], 'reason' => $i['reason']], $lineup['items']);
                $this->plans->decideLineup($this->plans->saveLineup($channel, $items, false), true);
            }
            $review->update(['status' => $approve ? ChannelReview::APPROVED : ChannelReview::DISMISSED, 'decided_at' => now()]);

            return $review;
        });
    }

    /** Nhận xét đã duyệt gần nhất cho lệnh /lap-ke-hoach; null: chưa có. */
    public static function forPlan(Channel $channel): ?array
    {
        $review = ChannelReview::query()->where('channel_id', $channel->id)->where('status', ChannelReview::APPROVED)->latest('id')->first();
        $pick = fn (array $rows) => array_map(fn ($r) => ['key' => $r['key'], 'name' => $r['label'], 'verdict' => $r['verdict'],
            'posts' => $r['posts'], 'score' => $r['score']], $rows);

        return $review ? ['date' => $review->created_at->toDateString(), 'hooks' => $pick($review->data['hooks']), 'samples' => $pick($review->data['samples'])] : null;
    }

    private function score(TikTokVideo $video): ?object
    {
        $posted = $video->posted_at->copy()->startOfDay();
        $at = fn (int $from, int $to) => $video->stats->first(fn ($s) => $s->read_on->betweenIncluded(
            $posted->copy()->addDays($from), $posted->copy()->addDays($to)))?->view_count;
        $views = $at(...self::AGE);

        return $views === null ? null : (object) ['posted' => $video->posted_at, 'post' => $video->post, 'insight' => $video->insight,
            'views' => $views, 'late' => $at(14, 21), 'latest' => $video->stats->last()->view_count, 'score' => null];
    }

    private function groups(Collection $videos, array $all, callable $key, callable $label): array
    {
        return $videos->filter(fn ($v) => $key($v))->groupBy($key)->map(function ($items, $k) use ($all, $label) {
            $m = $this->measure($items);

            return ['key' => (string) $k, 'label' => $label($k), ...$m, 'verdict' => $this->verdict($m, $all)];
        })->sortByDesc('score')->values()->all();
    }

    private function measure(Collection $videos): array
    {
        $hits = $videos->filter(fn ($v) => $v->latest >= TikTokStudioService::HIT_VIEWS)->count();
        $median = function (Collection $values, int $decimals) {
            $value = $values->filter(fn ($x) => $x !== null)->median();

            return $value === null ? null : round((float) $value, $decimals);
        };
        $insights = $videos->pluck('insight')->filter();

        return [
            'posts' => $videos->count(),
            'median_views' => $median($videos->pluck('views'), 0),
            'score' => $median($videos->pluck('score'), 2),
            'hits' => $hits,
            'hit_rate' => $videos->count() ? round($hits / $videos->count(), 4) : 0,
            // View lúc 14 ngày so với lúc 4 ngày: dạng bài còn lên nhờ Tìm kiếm
            'late_growth' => $median($videos->filter(fn ($v) => $v->late !== null && $v->views > 0)->map(fn ($v) => $v->late / $v->views), 2),
            'avg_watch' => $median($insights->pluck('avg_watch'), 1),
            'finish_rate' => $median($insights->pluck('finish_rate'), 4),
            'swipe_rate' => $median($insights->map(fn ($i) => $i->photo_retention[1] ?? null), 4),
        ];
    }

    /** up | keep | down | few. Dạng hay có bài bật lên thì không giảm dù bài thường của nó thấp. */
    private function verdict(array $m, array $all): string
    {
        if ($m['posts'] < self::MIN_POSTS || $m['score'] === null) {
            return 'few';
        }
        if ($m['score'] >= self::UP || ($m['hits'] >= self::MIN_HITS && $m['hit_rate'] >= 2 * $all['hit_rate'])) {
            return 'up';
        }

        return $m['score'] <= self::DOWN && $m['hit_rate'] <= $all['hit_rate'] ? 'down' : 'keep';
    }

    /** Tỉ lệ dạng bài đề xuất: tăng x1.3, giảm x0.7 rồi chia lại cho đủ 100%. null: không đổi gì. */
    private function proposeLineup(?ChannelLineup $lineup, array $samples): ?array
    {
        $verdicts = array_column($samples, 'verdict', 'key');
        $old = collect($lineup?->items ?? [])->filter(fn ($i) => PostSamples::isEnabled($i['sample_key']))->values();
        if (! $old->contains(fn ($i) => in_array($verdicts[$i['sample_key']] ?? null, ['up', 'down'], true))) {
            return null;
        }
        $new = collect($this->plans->normalizeLineupItems($old->map(fn ($i) => [
            'sample_key' => $i['sample_key'],
            'percent' => match ($verdicts[$i['sample_key']] ?? null) {
                'up' => $i['percent'] * self::UP,
                'down' => max(min($i['percent'], self::MIN_PERCENT), $i['percent'] * self::DOWN),
                default => $i['percent'],
            },
        ])->all()))->keyBy('sample_key');
        $items = $old->map(fn ($i) => [
            'sample_key' => $i['sample_key'],
            'label' => PostSamples::all()[$i['sample_key']]['name'],
            'reason' => $i['reason'] ?? null,
            'from' => (int) $i['percent'],
            'to' => $new[$i['sample_key']]['percent'] ?? 0,
        ]);

        return $items->contains(fn ($i) => $i['from'] !== $i['to']) ? ['id' => $lineup->id, 'items' => $items->all()] : null;
    }
}
