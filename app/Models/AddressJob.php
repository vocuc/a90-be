<?php

namespace App\Models;

/**
 * Việc đọc ảnh chat + tra địa chỉ của 1 đơn GHN (worker_jobs type address): worker điều phối chạy skill Claude
 * /doc-don-ghn thay cho gọi Claude API. payload = {order_id}; result = {has_ward}: không lưu thông tin khách ở đây.
 */
class AddressJob extends WorkerJob
{
    protected const JOB_TYPES = [self::TYPE_ADDRESS];

    /** Worker im lặng quá số phút này -> A51 tự gọi Claude API (điều phối gia hạn mỗi 4 phút). */
    public const LEASE_MINUTES = 5;

    /** Chờ worker nhận việc (kể cả khi worker đang bận đơn khác). Hết giờ -> gọi Claude API. */
    public const WAIT_SECONDS = 30;

    /** Worker hỏi việc trong khoảng này mới coi là đang chạy (điều phối hỏi mỗi 20 giây, gặp lỗi thì nghỉ 60 giây). */
    public const ONLINE_MINUTES = 2;

    public function order(): ?ShippingOrder
    {
        return ShippingOrder::query()->with(['images', 'user.creatorProfile'])->find($this->payload['order_id'] ?? null);
    }
}
