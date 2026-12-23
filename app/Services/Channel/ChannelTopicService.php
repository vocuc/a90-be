<?php

namespace App\Services\Channel;

use App\Models\Channel;
use App\Models\ChannelTopic;
use App\Models\ContentPlanItem;
use App\Models\Hashtag;
use App\Models\User;
use App\Support\ProductTags;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Chủ đề kênh (a90-fe note/xay-kenh-tiktok/chu-de-va-tag-san-pham.txt mục 4): mọi bài lệnh /lap-ke-hoach gửi phải có
 * chủ đề CÓ SẴN của shop (chung mọi kênh từ 2026-12-04; topic_id; chủ đề do worker lập chủ đề hoặc chủ shop tạo, worker-lap-chu-de.txt). Cùng chủ đề +
 * cùng loại bài không lặp trong ChannelTopic::REPEAT_DAYS ngày, tính riêng từng kênh.
 */
class ChannelTopicService
{
    /**
     * Khoá trong $raw (chỉ server đặt): bài có chủ đề đã bị xoá, chủ shop sửa bài không chọn chủ đề -> giữ "không xác định".
     */
    public const NO_TOPIC = '_no_topic';

    /**
     * Kiểm tra chủ đề của 1 bài (không ghi DB). Trả {id: ?int (null = chủ đề mới), name, note} hoặc null nếu lỗi.
     * $raw[NO_TOPIC] hoặc không gửi chủ đề (chủ đề tuỳ chọn, 2026-11-24): trả {id: null, name: null, note: null} = không chủ đề.
     */
    public function check(Channel $channel, array $raw, string $sampleKey, CarbonImmutable $at, array &$errors,
        ?int $exceptPostId = null, ?int $exceptItemId = null): ?array
    {
        if (! empty($raw[self::NO_TOPIC])) {
            return ['id' => null, 'name' => null, 'note' => null];
        }
        $topic = null;
        if (! empty($raw['topic_id'])) {
            $model = $channel->topics()->find((int) $raw['topic_id']);
            if (! $model) {
                $errors[] = "topic_id {$raw['topic_id']} không phải chủ đề của shop.";

                return null;
            }
            $topic = $model;
        } elseif (is_array($raw['topic'] ?? null)) {
            $name = ChannelTopic::cleanName($raw['topic']['name'] ?? '');
            if ($name === '' || mb_strlen($name) > ChannelTopic::NAME_MAX) {
                $errors[] = 'topic.name bắt buộc, tối đa '.ChannelTopic::NAME_MAX.' ký tự (chủ đề cụ thể, vd "Đi chúc Tết").';

                return null;
            }
            $topic = $channel->topics()->where('name', $name)->first();
            if (! $topic) {
                // Chỉ dùng chủ đề CÓ SẴN của kênh (người dùng chốt 2026-11-21): chủ đề do worker lập chủ đề / chủ shop tạo
                $errors[] = "Chủ đề \"{$name}\" chưa có trong shop. Chỉ dùng chủ đề có sẵn (topic_id); hết chủ đề dùng được thì nhờ chủ shop bấm \"Xây dựng chủ đề\" ở trang Chủ đề (TOPIC_NOT_FOUND).";

                return null;
            }
        } else {
            // Chủ đề TUỲ CHỌN (người dùng chốt 2026-11-24): không gửi topic_id / topic -> bài không chủ đề (topic_id null)
            return ['id' => null, 'name' => null, 'note' => null];
        }

        if ($topic->status !== ChannelTopic::ACTIVE) {
            $errors[] = "Chủ đề \"{$topic->name}\" đang tạm tắt, chọn chủ đề khác.";

            return null;
        }
        if ($this->repeated($channel, $topic->id, $sampleKey, $at, $exceptPostId, $exceptItemId)) {
            $errors[] = "Chủ đề \"{$topic->name}\" đã có bài \"{$sampleKey}\" trong vòng ".ChannelTopic::REPEAT_DAYS.' ngày (TOPIC_REPEATED). Đổi chủ đề hoặc loại bài.';

            return null;
        }

        return ['id' => $topic->id, 'name' => $topic->name, 'note' => $topic->note];
    }

    /** Cùng chủ đề + cùng loại bài đã có bài đăng / bài kế hoạch chưa duyệt trong ± REPEAT_DAYS ngày quanh $at. */
    public function repeated(Channel $channel, int $topicId, string $sampleKey, CarbonImmutable $at, ?int $exceptPostId = null, ?int $exceptItemId = null): bool
    {
        $from = $at->subDays(ChannelTopic::REPEAT_DAYS);
        $to = $at->addDays(ChannelTopic::REPEAT_DAYS);
        $post = $channel->posts()->where('topic_id', $topicId)->where('sample_key', $sampleKey)
            ->whereBetween('scheduled_at', [$from, $to])
            ->when($exceptPostId, fn ($q) => $q->whereKeyNot($exceptPostId))
            ->exists();
        if ($post) {
            return true;
        }

        return ContentPlanItem::query()->where('topic_id', $topicId)->where('sample_key', $sampleKey)
            ->where('status', ContentPlanItem::DRAFT)
            ->whereHas('plan', fn ($q) => $q->where('channel_id', $channel->id))
            ->whereBetween('scheduled_at', [$from, $to])
            ->when($exceptItemId, fn ($q) => $q->whereKeyNot($exceptItemId))
            ->exists();
    }

    /** Id chủ đề đã kiểm tra (chủ đề luôn có sẵn; giữ nhánh tạo cho dữ liệu cũ). null = không xác định (chủ đề đã xoá). */
    public function resolve(Channel $channel, array $topic): ?int
    {
        if ($topic['id']) {
            return $topic['id'];
        }
        if ($topic['name'] === null) {
            return null;
        }

        return $channel->topics()->firstOrCreate(['name' => $topic['name']], [
            'note' => $topic['note'] ?? null,
            'source' => ProductTags::SOURCE_AI,
            'status' => ChannelTopic::ACTIVE,
        ])->id;
    }

    /**
     * Chủ đề của shop (chung mọi kênh) kèm số bài theo loại bài + lần dùng gần nhất (bài đăng còn lại + bài kế hoạch chưa
     * duyệt). Truyền Channel: chỉ đếm bài của kênh đó (lệnh lập kế hoạch); truyền User: đếm bài mọi kênh (trang Chủ đề).
     *
     * @return array<int, array{id: int, name: string, note: ?string, source: string, status: string, posts: array<string, int>, last_used: array<string, string>}>
     */
    public function listFor(Channel|User $owner, bool $activeOnly = false): array
    {
        $topics = $owner->topics()->when($activeOnly, fn ($q) => $q->where('status', ChannelTopic::ACTIVE))->orderBy('name')->get();
        $channelIds = $this->channelIds($owner);
        $posts = DB::table('social_posts')->whereIn('channel_id', $channelIds)->whereNotNull('topic_id')
            ->groupBy('topic_id', 'sample_key')
            ->selectRaw('topic_id, sample_key, COUNT(*) AS total, MAX(scheduled_at) AS last_at')->get();
        $items = DB::table('content_plan_items')->join('content_plans', 'content_plans.id', '=', 'content_plan_items.plan_id')
            ->whereIn('content_plans.channel_id', $channelIds)->where('content_plan_items.status', ContentPlanItem::DRAFT)
            ->whereNotNull('content_plan_items.topic_id')
            ->groupBy('content_plan_items.topic_id', 'content_plan_items.sample_key')
            ->selectRaw('content_plan_items.topic_id, content_plan_items.sample_key, COUNT(*) AS total, MAX(content_plan_items.scheduled_at) AS last_at')->get();
        $rows = $posts->concat($items)->groupBy('topic_id');

        return $topics->map(function (ChannelTopic $t) use ($rows) {
            $counts = [];
            $last = [];
            foreach ($rows->get($t->id, collect()) as $r) {
                $counts[$r->sample_key] = ($counts[$r->sample_key] ?? 0) + (int) $r->total;
                $at = Str::substr((string) $r->last_at, 0, 10);
                $last[$r->sample_key] = max($last[$r->sample_key] ?? '', $at);
            }

            return [
                'id' => $t->id,
                'name' => $t->name,
                'note' => $t->note,
                'source' => $t->source,
                'status' => $t->status,
                'posts' => (object) $counts,
                'last_used' => (object) $last,
            ];
        })->values()->all();
    }

    /**
     * Lệnh /lap-ke-hoach tạo chủ đề theo yêu cầu người dùng (2026-11-24): [{name, note?}], nguồn ai, bật sẵn. Trùng tên
     * chủ đề đã có (kể cả đang tạm dừng) -> bỏ qua.
     *
     * @return array{created: array<int, array>, skipped: array<int, array{name: string, reason: string}>}
     */
    public function addTopics(Channel $channel, array $rows): array
    {
        $created = $skipped = [];
        foreach ($rows as $row) {
            $name = ChannelTopic::cleanName($row['name'] ?? '');
            if ($name === '') {
                $skipped[] = ['name' => (string) ($row['name'] ?? ''), 'reason' => 'Tên chủ đề trống.'];

                continue;
            }
            if ($channel->topics()->where('name', $name)->exists()) {
                $skipped[] = ['name' => $name, 'reason' => 'Shop đã có chủ đề tên này.'];

                continue;
            }
            $note = ChannelTopic::cleanNote($row['note'] ?? null);
            $topic = $channel->topics()->create(['name' => $name, 'note' => $note, 'source' => ProductTags::SOURCE_AI, 'status' => ChannelTopic::ACTIVE]);
            $created[] = ['id' => $topic->id, 'name' => $topic->name, 'note' => $topic->note];
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * Máy nghiên cứu nội dung cập nhật chủ đề + kho hashtag của kênh (2026-12-23). Chủ đề tìm theo tên: chưa có thì tạo (nguồn
     * ai); đã có và nguồn ai thì sửa ghi chú, đổi trạng thái khi có gửi status; nguồn owner (chủ shop tạo hoặc đã sửa) thì bỏ qua. Hashtag chỉ
     * thêm / bỏ đúng cái được gửi, giữ thứ tự kho cũ, tối đa Channel::MAX_HASHTAGS.
     *
     * @return array{created: string[], updated: string[], skipped: array<int, array{name: string, reason: string}>, hashtags_added: string[], hashtags_removed: string[]}
     */
    public function applyResearch(Channel $channel, array $topics, array $add, array $remove): array
    {
        return DB::transaction(function () use ($channel, $topics, $add, $remove) {
            Channel::query()->whereKey($channel->id)->lockForUpdate()->first();
            $out = ['created' => [], 'updated' => [], 'skipped' => [], 'hashtags_added' => [], 'hashtags_removed' => []];
            foreach ($topics as $row) {
                $name = ChannelTopic::cleanName($row['name']);
                $status = $row['status'] ?? ChannelTopic::ACTIVE;
                $topic = $name === '' ? null : $channel->topics()->where('name', $name)->first();
                if ($name === '' || (! $topic && $status === ChannelTopic::PAUSED)) {
                    $out['skipped'][] = ['name' => (string) $row['name'], 'reason' => $name === '' ? 'Tên chủ đề trống.' : 'Không có chủ đề này để tạm tắt.'];
                } elseif (! $topic) {
                    $channel->topics()->create(['name' => $name, 'note' => ChannelTopic::cleanNote($row['note'] ?? null),
                        'source' => ProductTags::SOURCE_AI, 'status' => $status]);
                    $out['created'][] = $name;
                } elseif ($topic->source !== ProductTags::SOURCE_AI) {
                    $out['skipped'][] = ['name' => $name, 'reason' => 'Chủ shop tạo hoặc đã sửa chủ đề này.'];
                } else {
                    // Không gửi status thì giữ nguyên: máy không tự bật lại chủ đề chủ shop đã tạm tắt
                    $topic->fill((isset($row['status']) ? ['status' => $status] : [])
                        + (array_key_exists('note', $row) ? ['note' => ChannelTopic::cleanNote($row['note'])] : []));
                    if ($topic->isDirty()) {
                        $topic->save();
                        $out['updated'][] = $name;
                    }
                }
            }

            $pool = $channel->hashtags()->pluck('name')->keyBy(fn ($n) => Hashtag::slugFor($n));
            foreach ($remove as $name) {
                if ($old = $pool->pull(Hashtag::slugFor($name))) {
                    $out['hashtags_removed'][] = $old;
                }
            }
            foreach ($add as $name) {
                $slug = Hashtag::slugFor($name);
                if ($slug !== '' && ! $pool->has($slug) && $pool->count() < Channel::MAX_HASHTAGS) {
                    $pool->put($slug, Hashtag::cleanName($name));
                    $out['hashtags_added'][] = Hashtag::cleanName($name);
                }
            }
            if ($out['hashtags_added'] || $out['hashtags_removed']) {
                $channel->hashtags()->sync(Hashtag::syncPivot($pool->values()->all()));
            }

            return $out;
        });
    }

    /** Số hook gần nhất mỗi chủ đề trả cho trang Chủ đề. */
    public const HOOKS_PER_TOPIC = 50;

    /**
     * Hook đã viết theo từng chủ đề (trang Chủ đề, người dùng yêu cầu 2026-11-21), mới trước: bài đăng + bài kế hoạch chờ
     * duyệt của kênh (Channel) hoặc mọi kênh của shop (User), kèm tên kênh. KHÔNG gửi trong context /lap-ke-hoach (tối ưu
     * token; lệnh đã có recent_posts).
     *
     * @return array<int, array<int, array{hook: string, sample_key: ?string, at: ?string, kind: string, status: ?string, channel: ?string}>>  topic_id => hooks
     */
    public function hooksFor(Channel|User $owner): array
    {
        $channelIds = $this->channelIds($owner);
        $names = Channel::query()->whereIn('id', $channelIds)->pluck('name', 'id');
        $posts = DB::table('social_posts')->whereIn('channel_id', $channelIds)->whereNotNull('topic_id')->whereNotNull('hook')
            ->get(['topic_id', 'hook', 'sample_key', 'scheduled_at as at', 'status', 'channel_id'])
            ->map(fn ($r) => [...(array) $r, 'kind' => 'post']);
        $items = DB::table('content_plan_items')->join('content_plans', 'content_plans.id', '=', 'content_plan_items.plan_id')
            ->whereIn('content_plans.channel_id', $channelIds)->where('content_plan_items.status', ContentPlanItem::DRAFT)
            ->whereNotNull('content_plan_items.topic_id')
            ->get(['content_plan_items.topic_id', 'content_plan_items.hook', 'content_plan_items.sample_key', 'content_plan_items.scheduled_at as at', 'content_plans.channel_id'])
            ->map(fn ($r) => [...(array) $r, 'kind' => 'draft', 'status' => null]);

        return $posts->concat($items)->groupBy('topic_id')
            ->map(fn ($rows) => $rows->sortByDesc('at')->take(self::HOOKS_PER_TOPIC)
                ->map(fn ($r) => ['hook' => $r['hook'], 'sample_key' => $r['sample_key'],
                    // Cột DB lưu theo múi giờ app: trả ISO có múi giờ như các API khác
                    'at' => $r['at'] ? \Carbon\CarbonImmutable::parse($r['at'], config('app.timezone'))->toIso8601String() : null,
                    'kind' => $r['kind'], 'status' => $r['status'], 'channel' => $names[$r['channel_id']] ?? null])
                ->values()->all())
            ->all();
    }

    /** @return int[] kênh tính số bài / hook: 1 kênh hoặc mọi kênh của shop. */
    private function channelIds(Channel|User $owner): array
    {
        return $owner instanceof Channel ? [$owner->id] : $owner->channels()->pluck('id')->all();
    }
}
