<?php

namespace App\Services\Shipping;

use App\Enums\ShippingOrderStatus;
use App\Exceptions\BusinessException;
use App\Jobs\ReadShippingOrderImages;
use App\Models\AddressJob;
use App\Models\ShippingOrder;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerJob;
use App\Services\MediaStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Giao việc đọc ảnh đơn GHN cho worker điều phối (skill Claude /doc-don-ghn). Worker tắt, lỗi hoặc không nhận kịp thì
 * job ReadShippingOrderImages gọi Claude API như cũ, đơn không bị kẹt ở "đang đọc ảnh".
 */
class AddressJobService
{
    public function __construct(private MediaStorage $media, private ShippingOrderService $orders) {}

    /** Shop có worker đang chạy và không tạm dừng worker. */
    public static function hasOnlineWorker(User $shop): bool
    {
        return ! $shop->workersPaused() && Worker::query()->assignedTo($shop->id, Worker::TYPE_ADDRESS)
            ->where('last_seen_at', '>=', now()->subMinutes(AddressJob::ONLINE_MINUTES))->exists();
    }

    /** Đơn vừa tạo (gọi trong transaction): có worker thì giao worker, không thì gọi Claude API ngay. */
    public static function start(User $shop, ShippingOrder $order): void
    {
        if (! self::hasOnlineWorker($shop)) {
            ReadShippingOrderImages::dispatch($order->id)->afterCommit();

            return;
        }
        $job = AddressJob::query()->create([
            'user_id' => $shop->id,
            'status' => WorkerJob::QUEUED,
            'payload' => ['order_id' => $order->id],
        ]);
        ReadShippingOrderImages::dispatch($order->id, $job->id)->delay(now()->addMinutes(AddressJob::WAIT_MINUTES))->afterCommit();
    }

    /**
     * Job dự phòng hỏi có phải gọi Claude API không. Worker đang làm, hoặc đang bận đơn khác của shop -> chưa (số giây
     * nữa hỏi lại). Worker đã trả kết quả / báo lỗi (fail() đã gọi API) -> null, không phải làm gì. Còn lại thu việc về để
     * worker không làm nữa -> 0.
     */
    public function secondsToWait(int $jobId): ?int
    {
        return DB::transaction(function () use ($jobId) {
            $job = AddressJob::query()->lockForUpdate()->find($jobId);
            if (! $job || $job->status === WorkerJob::SUPERSEDED) {
                return 0;
            }
            if (in_array($job->status, [WorkerJob::COMPLETED, WorkerJob::FAILED], true)) {
                return null;
            }
            $working = fn ($q) => $q->where('status', WorkerJob::PROCESSING)->where('lease_expires_at', '>=', now());
            $busy = $job->status === WorkerJob::PROCESSING
                ? $job->lease_expires_at?->isFuture()
                : $job->created_at->gt(now()->subMinutes(AddressJob::MAX_WAIT_MINUTES))
                    && AddressJob::query()->where('user_id', $job->user_id)->where($working)->exists();
            if ($busy) {
                return 30;
            }
            $job->update(['status' => WorkerJob::SUPERSEDED, 'lease_expires_at' => null, 'finished_at' => now()]);

            return 0;
        });
    }

    /** Việc cũ nhất đang chờ. Việc worker bỏ dở không giao lại: job dự phòng gọi Claude API. */
    public function claim(Worker $worker): ?AddressJob
    {
        $worker->assertType(Worker::TYPE_ADDRESS);

        return DB::transaction(function () use ($worker) {
            while ($job = AddressJob::query()
                ->whereIn('user_id', DB::table('worker_user')->select('user_id')->where('worker_id', $worker->id))
                ->whereNotIn('user_id', User::workersPausedIds())
                ->where('status', WorkerJob::QUEUED)
                ->orderBy('id')
                ->lock('for update skip locked')
                ->first()) {
                // Người dùng đã xoá đơn
                if ($job->order()?->status !== ShippingOrderStatus::Reading) {
                    $job->update(['status' => WorkerJob::SUPERSEDED, 'finished_at' => now()]);

                    continue;
                }
                $job->update([
                    'status' => WorkerJob::PROCESSING,
                    'worker_id' => $worker->id,
                    'attempts' => $job->attempts + 1,
                    'claimed_at' => now(),
                    'lease_expires_at' => now()->addMinutes(AddressJob::LEASE_MINUTES),
                ]);

                return $job;
            }

            return null;
        });
    }

    /** Dữ liệu gửi worker. */
    public function request(AddressJob $job): array
    {
        $order = $job->order();

        return [
            'order_id' => $order->id,
            'address_type' => $order->address_type,
            'images' => $order->images->map(fn ($image) => $this->media->url($image->path))->all(),
        ];
    }

    /**
     * Danh mục GHN cho skill chọn id: không province_id -> tỉnh; old + province_id -> quận; old + district_id hoặc
     * new + province_id -> phường.
     *
     * @return array<int, array{id: int|string, name: string}>
     */
    public function areas(Worker $worker, int $jobId, string $addressType, ?int $provinceId, ?int $districtId): array
    {
        $job = AddressJob::query()->find($jobId);
        $this->assertAssigned($job, $worker);
        $order = $job->order() ?? throw $this->notAssigned();
        $catalog = $this->orders->catalog($order->user);

        try {
            $items = match (true) {
                ! $provinceId => $catalog->provinces($addressType),
                $addressType === ShippingOrder::ADDRESS_NEW => $catalog->wards($addressType, $provinceId),
                ! $districtId => $catalog->districts($provinceId),
                default => $catalog->wards($addressType, $districtId),
            };
        } catch (GhnException $e) {
            throw BusinessException::ghnError($e->getMessage());
        }

        return array_map(fn ($item) => ['id' => $item['id'] ?? $item['code'], 'name' => $item['name']], $items);
    }

    /** Worker trả kết quả: $ai như ShippingOrderReader::read(), $location = id GHN skill chọn. */
    public function complete(Worker $worker, int $jobId, array $ai, ?array $location): array
    {
        $job = AddressJob::query()->find($jobId);
        $this->assertAssigned($job, $worker);
        $order = $job->order();
        // Gọi GHN trước, ngoài transaction
        $fields = $order ? $this->orders->fieldsFromWorker($order, $ai, $location) : [];

        return DB::transaction(function () use ($worker, $jobId, $order, $fields) {
            $job = AddressJob::query()->lockForUpdate()->find($jobId);
            $this->assertAssigned($job, $worker);
            if ($order) {
                $this->orders->saveDraft($order->id, $fields);
            }
            $result = ['has_ward' => filled($fields['to_ward_code'] ?? null)];
            $job->update([
                'status' => WorkerJob::COMPLETED, 'result' => $result, 'lease_expires_at' => null, 'finished_at' => now(),
                'error_code' => null, 'error_message' => null,
            ]);

            return $result;
        });
    }

    /** Worker báo lỗi -> gọi Claude API ngay, không đợi job dự phòng. */
    public function fail(Worker $worker, int $jobId, string $errorCode, ?string $errorMessage): void
    {
        DB::transaction(function () use ($worker, $jobId, $errorCode, $errorMessage) {
            $job = AddressJob::query()->lockForUpdate()->find($jobId);
            $this->assertAssigned($job, $worker);
            $job->update([
                'status' => WorkerJob::FAILED, 'lease_expires_at' => null, 'finished_at' => now(), 'error_code' => $errorCode,
                'error_message' => Str::limit((string) ($errorMessage ?: 'Worker không đọc được đơn.'), 490, ''),
            ]);
            ReadShippingOrderImages::dispatch($job->payload['order_id'])->afterCommit();
        });
    }

    private function assertAssigned(?AddressJob $job, Worker $worker): void
    {
        if (! $job || $job->status !== WorkerJob::PROCESSING || $job->worker_id !== $worker->id) {
            throw $this->notAssigned();
        }
    }

    private function notAssigned(): BusinessException
    {
        return new BusinessException('JOB_NOT_ASSIGNED', 'Job không còn được giao cho worker này.', 409);
    }
}
