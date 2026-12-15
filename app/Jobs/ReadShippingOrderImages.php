<?php

namespace App\Jobs;

use App\Enums\ShippingOrderStatus;
use App\Models\ShippingOrder;
use App\Services\Shipping\AddressJobService;
use App\Services\Shipping\ShippingOrderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Gọi Claude API đọc ảnh chat của đơn vừa tải lên (chạy ngầm, request parse trả về ngay với status reading).
 * Có addressJobId: đơn đã giao worker điều phối, job này là dự phòng, chỉ đọc khi worker không làm.
 */
class ReadShippingOrderImages implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    // Claude đọc 10 ảnh mất tới ~1 phút (thử lại 1 lần), tra địa chỉ khó tối đa 35 + 50 giây, cộng thời gian gọi danh mục GHN
    public int $timeout = 240;

    // Khai báo riêng có mặc định: job xếp hàng từ trước khi có trường này vẫn chạy được
    public ?int $addressJobId = null;

    public function __construct(public int $orderId, ?int $addressJobId = null)
    {
        $this->addressJobId = $addressJobId;
    }

    public function handle(ShippingOrderService $orders, AddressJobService $addressJobs): void
    {
        $seconds = $this->addressJobId ? $addressJobs->secondsToWait($this->addressJobId) : 0;
        if ($seconds === null) {
            return;
        }
        if ($seconds > 0) {
            // Job mới thay vì release() để không tốn lượt thử
            self::dispatch($this->orderId, $this->addressJobId)->delay(now()->addSeconds($seconds));

            return;
        }

        $orders->readImages($this->orderId);
    }

    /** Hết lượt thử: chuyển nháp trống để người dùng tự nhập, không kẹt ở "đang đọc ảnh". */
    public function failed(?Throwable $e): void
    {
        ShippingOrder::query()
            ->whereKey($this->orderId)
            ->where('status', ShippingOrderStatus::Reading)
            ->update(['status' => ShippingOrderStatus::Draft]);
    }
}
