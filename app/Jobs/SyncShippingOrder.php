<?php

namespace App\Jobs;

use App\Exceptions\BusinessException;
use App\Services\Shipping\GhnException;
use App\Services\Shipping\ShippingOrderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Cập nhật đơn GHN lần lượt từng đơn: mỗi job làm đơn đầu danh sách rồi mới xếp job cho các đơn còn lại. Job khác
 * (đọc ảnh, đăng bài) chen được vào giữa; khoá chung để cả hệ thống chỉ cập nhật 1 đơn một lúc dù có nhiều queue worker.
 */
class SyncShippingOrder implements ShouldQueue
{
    use Queueable;

    public const LOCK = 'ghn-order-sync';

    /** Giây chờ khi đơn của shop khác đang được cập nhật. */
    private const BUSY_DELAY = 2;

    public int $tries = 2;

    public int $timeout = 90;

    /** @param  int[]  $orderIds các đơn còn phải làm, đơn đầu là đơn của job này */
    public function __construct(public int $userId, public string $runId, public array $orderIds) {}

    public function handle(ShippingOrderService $orders): void
    {
        if (! $orders->isCurrentSync($this->userId, $this->runId)) {
            return;
        }

        $lock = Cache::lock(self::LOCK, $this->timeout + 10);
        if (! $lock->get()) {
            // Job mới thay vì release() để không tốn lượt thử
            self::dispatch($this->userId, $this->runId, $this->orderIds)->delay(now()->addSeconds(self::BUSY_DELAY));

            return;
        }

        $changed = false;
        $error = null;
        try {
            $changed = $orders->syncOrder($this->userId, $this->orderIds[0]);
        } catch (GhnException|BusinessException $e) {
            $error = $e->getMessage();
        } finally {
            $lock->release();
        }

        $this->next($orders, $changed, $error);
    }

    /** Lỗi bất ngờ ở 1 đơn: tính đơn đó là lỗi rồi làm tiếp các đơn sau. */
    public function failed(?Throwable $e): void
    {
        $orders = app(ShippingOrderService::class);
        if ($orders->isCurrentSync($this->userId, $this->runId)) {
            $this->next($orders, false, 'Không cập nhật được đơn, vui lòng thử lại sau.');
        }
    }

    private function next(ShippingOrderService $orders, bool $changed, ?string $error): void
    {
        $rest = array_slice($this->orderIds, 1);
        $orders->recordSync($this->userId, $changed, $error, last: $rest === []);
        if ($rest) {
            self::dispatch($this->userId, $this->runId, $rest);
        }
    }
}
