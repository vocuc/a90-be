<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Lỗi nghiệp vụ có mã lỗi ổn định để frontend xử lý.
 */
class BusinessException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }

    public static function creativeNotAvailable(): self
    {
        return new self('CREATIVE_NOT_AVAILABLE', 'AI Creative không tồn tại hoặc không còn hoạt động.', 404);
    }

    public static function creativeTemporarilyUnavailable(): self
    {
        return new self('CREATIVE_TEMPORARILY_UNAVAILABLE', 'AI Creative tạm thời không thể tạo ảnh. Vui lòng thử lại sau.', 409);
    }

    public static function tiktokNotConnected(): self
    {
        return new self('TIKTOK_NOT_CONNECTED', 'Mất kết nối TikTok, vui lòng kết nối lại.', 409);
    }

    public static function tiktokUnavailable(): self
    {
        return new self('TIKTOK_UNAVAILABLE', 'Không kết nối được TikTok, vui lòng thử lại sau.', 502);
    }

    public static function idempotencyConflict(): self
    {
        return new self('IDEMPOTENCY_CONFLICT', 'idempotency_key đã được dùng cho một yêu cầu khác.', 409);
    }

    public static function notPublishable(array $reasons): self
    {
        return new self('CREATIVE_NOT_PUBLISHABLE', 'AI Creative chưa đủ điều kiện để đăng.', 422, ['reasons' => $reasons]);
    }

    public static function invalidState(string $message): self
    {
        return new self('INVALID_STATE', $message, 409);
    }

    public static function ghnSettingsRequired(): self
    {
        return new self('GHN_SETTINGS_REQUIRED', 'Bạn cần kết nối GHN (Token, ShopId) trong Quản lý cửa hàng trước.', 400);
    }

    /** GHN trả lỗi: message là lời báo của GHN. */
    public static function ghnError(string $message): self
    {
        return new self('GHN_ERROR', $message, 422);
    }

    /** Sửa đơn đã gửi: GHN nhận các thông tin khác nhưng không cho đổi tiền thu hộ. */
    public static function ghnCodNotUpdated(string $message): self
    {
        return new self('GHN_COD_NOT_UPDATED', "Đã cập nhật các thông tin khác, riêng tiền thu hộ chưa đổi được: {$message}", 422);
    }

    public function render(): JsonResponse
    {
        return response()->json(array_filter([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
            'context' => $this->context ?: null,
        ]), $this->status);
    }
}
