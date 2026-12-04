<?php

namespace App\Http\Controllers\Api\V1\Creator;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Worker;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Chủ shop xem worker admin đã gắn cho mình (note/quan-ly-worker.txt ở repo frontend), đổi tên, tạo lại token; thêm /
 * gắn / bật tắt vẫn ở trang admin. Worker đang tắt không hiện.
 *
 * Worker được gắn cho shop: tài khoản shop nằm trong các tài khoản được gắn của worker (worker_user). Mỗi worker một loại:
 * - image: nhận job tạo ảnh của shop (functions: ['image']).
 * - publish: shop chọn ở trang bài đăng để đăng bài ảnh / video, lấy ảnh tạo video (functions: ['publish', 'video']).
 *   Worker tự lo tài khoản đăng (note/gop-luong-dang-bai.txt ở repo frontend).
 */
class ShopWorkerController extends Controller
{
    /** Worker gọi API trong khoảng này coi là đang online. */
    public const ONLINE_MINUTES = 5;

    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $workers = Worker::query()
            ->assignedTo($request->user()->id)
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $workers->map(fn (Worker $worker) => $this->present($worker))->values()]);
    }

    /**
     * Công tắc tạm dừng worker của tài khoản (người dùng chốt 2026-12-04, chỉ chủ tài khoản tự bật / tắt):
     * GET -> { data: { paused, paused_at } }. Đang tạm dừng: mọi worker không nhận việc MỚI của tài khoản (việc vẫn xếp
     * hàng, việc đang làm vẫn trả kết quả); việc của tài khoản khác trên worker dùng chung vẫn chạy.
     */
    public function pause(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->pauseState($request->user())]);
    }

    /** PUT { paused: bool } -> { data: { paused, paused_at } }. Bật lại -> worker nhận tiếp việc đang chờ. */
    public function setPause(Request $request): JsonResponse
    {
        $data = $request->validate(['paused' => ['required', 'boolean']]);
        $user = $request->user();
        if ($user->workersPaused() !== (bool) $data['paused']) {
            $user->forceFill(['workers_paused_at' => $data['paused'] ? now() : null])->save();
            $this->audit->log('creator.workers.pause', $user, ['paused' => (bool) $data['paused']]);
        }

        return response()->json(['data' => $this->pauseState($user)]);
    }

    private function pauseState(User $user): array
    {
        return ['paused' => $user->workersPaused(), 'paused_at' => $user->workers_paused_at?->toIso8601String()];
    }

    /**
     * Đổi tên worker được gắn cho shop: chỉ để hiển thị (worker xác thực bằng token), máy đang chạy không bị ảnh hưởng.
     * Tên dùng chung (admin và các shop cùng được gắn worker đều thấy tên mới), duy nhất như ở trang admin.
     * Worker không gắn cho shop / đang tắt -> 404.
     */
    public function rename(Request $request, int $worker): JsonResponse
    {
        $model = Worker::query()->assignedTo($request->user()->id)->findOrFail($worker);

        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('workers', 'name')->ignore($model->id)],
        ], [
            'name.required' => 'Vui lòng nhập tên worker.',
            'name.max' => 'Tên worker tối đa 100 ký tự.',
            'name.unique' => 'Tên worker đã tồn tại.',
        ]);

        $old = $model->name;
        if ($old !== $data['name']) {
            $model->update(['name' => $data['name']]);
            $this->audit->log('creator.worker.rename', $model, ['from' => $old, 'to' => $model->name]);
        }

        return response()->json($this->present($model));
    }

    /**
     * Tạo lại token: token cũ hết hiệu lực ngay, máy worker phải dán token mới vào .env mới chạy tiếp. Token dùng chung
     * (mọi shop cùng được gắn worker và admin đều thấy token mới). Worker không gắn cho shop / đang tắt -> 404.
     */
    public function regenerateToken(Request $request, int $worker): JsonResponse
    {
        $model = Worker::query()->assignedTo($request->user()->id)->findOrFail($worker);

        $model->regenerateToken();
        $this->audit->log('creator.worker.regenerate_token', $model);

        return response()->json($this->present($model));
    }

    private function present(Worker $worker): array
    {
        return [
            'id' => $worker->id,
            'name' => $worker->name,
            // image | publish | outfit | content | topic | tag | dispatch (điều phối: content + topic + tag + plan)
            'type' => $worker->type,
            'functions' => match ($worker->type) {
                Worker::TYPE_IMAGE => ['image'],
                Worker::TYPE_OUTFIT => ['outfit'],
                Worker::TYPE_CONTENT => ['content'],
                Worker::TYPE_TOPIC => ['topic'],
                Worker::TYPE_TAG => ['tag'],
                Worker::TYPE_DISPATCH => Worker::DISPATCH_TYPES,
                default => ['publish', 'video'],
            },
            'online' => (bool) $worker->last_seen_at?->greaterThanOrEqualTo(now()->subMinutes(self::ONLINE_MINUTES)),
            'last_seen_at' => $worker->last_seen_at,
            // Chủ shop tự chạy máy worker nên được xem token; null với worker tạo trước khi lưu token mã hoá
            'token' => $worker->plainToken(),
            // Worker đăng bài thuộc kênh nào (mọi bài thuộc 1 kênh, a90-fe note/xay-kenh-tiktok/dac-ta-giai-doan-1.txt mục 5.2)
            'channel' => ($channel = \App\Models\Channel::query()->where('worker_id', $worker->id)->first(['id', 'name']))
                ? ['id' => $channel->id, 'name' => $channel->name] : null,
        ];
    }
}
