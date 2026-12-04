<?php

namespace App\Http\Controllers\Api\V1\Creator;

use App\Http\Controllers\Controller;
use App\Models\ChannelTopic;
use App\Models\TopicJob;
use App\Services\Channel\ChannelTopicService;
use App\Services\Channel\TopicJobService;
use App\Support\ProductTags;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Trang Chủ đề của shop (/creator/topics): chủ đề dùng CHUNG mọi kênh, bật / tắt chung (người dùng chốt 2026-12-04; trước
 * đó là tab Chủ đề trong từng kênh). a90-fe note/xay-kenh-tiktok/chu-de-va-tag-san-pham.txt mục 4.
 */
class TopicController extends Controller
{
    public function __construct(private ChannelTopicService $topics, private TopicJobService $topicJobs) {}

    /**
     * Chủ đề của shop kèm số bài theo loại bài + lần dùng gần nhất + hook (mọi kênh).
     * -> { topics, topic_worker (shop có worker lập chủ đề), job (lượt xây dựng tự động gần nhất | null), count: { min, max, default } }
     */
    public function index(Request $request): JsonResponse
    {
        $shop = $request->user();
        // Mỗi chủ đề kèm hooks: hook đã viết theo chủ đề (bài đăng + bài kế hoạch chờ duyệt, mọi kênh), mới trước
        $hooks = $this->topics->hooksFor($shop);

        return response()->json(['data' => [
            'topics' => array_map(fn ($t) => [...$t, 'hooks' => $hooks[$t['id']] ?? []], $this->topics->listFor($shop)),
            'topic_worker' => TopicJobService::hasWorker($shop->id),
            'job' => $this->topicJob($this->topicJobs->latest($shop)),
            'count' => ['min' => TopicJob::COUNT_MIN, 'max' => TopicJob::COUNT_MAX, 'default' => TopicJob::COUNT_DEFAULT],
        ]]);
    }

    /** Xây dựng chủ đề THỦ CÔNG: { name, note? } -> 201 { data: Topic } (nguồn owner, bật sẵn). */
    public function store(Request $request): JsonResponse
    {
        $shop = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:'.ChannelTopic::NAME_MAX],
            'note' => ['nullable', 'string', 'max:'.ChannelTopic::NOTE_MAX],
        ], ['note.max' => 'Ghi chú tối đa '.ChannelTopic::NOTE_MAX.' ký tự.']);
        $name = $this->name($data['name']);
        if ($shop->topics()->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'Shop đã có chủ đề tên này.']);
        }
        $note = ChannelTopic::cleanNote($data['note'] ?? null);
        $topic = $shop->topics()->create(['name' => $name, 'note' => $note, 'source' => ProductTags::SOURCE_OWNER, 'status' => ChannelTopic::ACTIVE]);

        return response()->json(['data' => $this->find($request, $topic->id)], 201);
    }

    /**
     * Xây dựng chủ đề TỰ ĐỘNG: { count (1-30), note? } -> 201 { data: job } (việc cho worker lập chủ đề, dựa vào mọi kênh).
     * 409 TOPIC_WORKER_REQUIRED (shop chưa gắn worker lập chủ đề) | TOPIC_JOB_RUNNING (đang có lượt chưa xong).
     */
    public function startJob(Request $request): JsonResponse
    {
        $data = $request->validate([
            'count' => ['required', 'integer', 'min:'.TopicJob::COUNT_MIN, 'max:'.TopicJob::COUNT_MAX],
            'note' => ['nullable', 'string', 'max:'.TopicJob::NOTE_MAX],
        ]);

        return response()->json(['data' => $this->topicJob($this->topicJobs->create($request->user(), (int) $data['count'], $data['note'] ?? null))], 201);
    }

    /** { name?, note?, status?: active|paused } Chủ shop sửa tên / ghi chú -> nguồn owner. Bật / tắt áp dụng mọi kênh. */
    public function update(Request $request, int $topic): JsonResponse
    {
        $shop = $request->user();
        $model = $shop->topics()->findOrFail($topic);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:'.ChannelTopic::NAME_MAX],
            'note' => ['sometimes', 'nullable', 'string', 'max:'.ChannelTopic::NOTE_MAX],
            'status' => ['sometimes', 'required', 'in:'.ChannelTopic::ACTIVE.','.ChannelTopic::PAUSED],
        ], ['note.max' => 'Ghi chú tối đa '.ChannelTopic::NOTE_MAX.' ký tự.']);
        $changes = [];
        if (array_key_exists('name', $data)) {
            $name = $this->name($data['name']);
            if ($shop->topics()->where('name', $name)->whereKeyNot($model->id)->exists()) {
                throw ValidationException::withMessages(['name' => 'Shop đã có chủ đề tên này.']);
            }
            $changes['name'] = $name;
        }
        if (array_key_exists('note', $data)) {
            $changes['note'] = ChannelTopic::cleanNote($data['note']);
        }
        if ($changes) {
            $changes['source'] = ProductTags::SOURCE_OWNER;
        }
        if (isset($data['status'])) {
            $changes['status'] = $data['status'];
        }
        $model->update($changes);

        return response()->json(['data' => $this->find($request, $model->id)]);
    }

    /**
     * Xoá chủ đề, kể cả chủ đề đã có bài (người dùng chốt 2026-11-23): bài đăng / bài kế hoạch của chủ đề (mọi kênh) giữ
     * nguyên, chủ đề thành "không xác định" (topic_id null, FK nullOnDelete). -> 204
     */
    public function destroy(Request $request, int $topic): Response
    {
        $request->user()->topics()->findOrFail($topic)->delete();

        return response()->noContent();
    }

    private function name(string $raw): string
    {
        $name = ChannelTopic::cleanName($raw);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Tên chủ đề không được trống.']);
        }

        return $name;
    }

    private function find(Request $request, int $id): ?array
    {
        return collect($this->topics->listFor($request->user()))->firstWhere('id', $id);
    }

    private function topicJob(?TopicJob $job): ?array
    {
        return $job ? [
            'id' => $job->id,
            // queued | processing | completed | failed
            'status' => $job->status,
            'count' => $job->payload['count'] ?? null,
            'note' => $job->payload['note'] ?? null,
            // { created, skipped, errors } khi xong
            'result' => $job->result,
            'error_message' => $job->error_message,
            'created_at' => $job->created_at,
            'finished_at' => $job->finished_at,
        ] : null;
    }
}
