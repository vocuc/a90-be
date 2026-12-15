<?php

namespace App\Services\TikTok;

use App\Enums\TikTokConnectionStatus;
use App\Exceptions\BusinessException;
use App\Models\TikTokConnection;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Cấp access token còn hạn cho mọi lời gọi TikTok của kênh, tự làm mới khi sắp hết hạn (token sống 24 giờ).
 */
class TikTokTokenManager
{
    /** Làm mới trước khi access token còn dưới khoảng này. */
    private const REFRESH_BEFORE_SECONDS = 300;

    public function __construct(private TikTokClient $client) {}

    /**
     * Chạy $call với access token; TikTok báo token không hợp lệ thì làm mới và thử lại 1 lần.
     * Kết nối không dùng được (expired / làm mới thất bại) -> TIKTOK_NOT_CONNECTED.
     *
     * @template T
     *
     * @param  callable(string): T  $call
     * @return T
     */
    public function call(TikTokConnection $connection, callable $call): mixed
    {
        try {
            return $call($this->accessToken($connection));
        } catch (TikTokApiException $e) {
            if (! self::isInvalidToken($e)) {
                throw $e;
            }
        }

        $this->refresh($connection, force: true);

        try {
            return $call($connection->access_token);
        } catch (TikTokApiException $e) {
            if (self::isInvalidToken($e)) {
                $this->markExpired($connection, $e);
                throw BusinessException::tiktokNotConnected();
            }
            throw $e;
        }
    }

    public function accessToken(TikTokConnection $connection): string
    {
        if (! $connection->isUsable()) {
            throw BusinessException::tiktokNotConnected();
        }

        if (! $connection->access_token || ! $connection->access_token_expires_at
            || $connection->access_token_expires_at->lt(now()->addSeconds(self::REFRESH_BEFORE_SECONDS))) {
            $this->refresh($connection);
        }

        return $connection->access_token;
    }

    /**
     * Khoá theo kết nối: lệnh nền và request người dùng làm mới cùng lúc sẽ làm refresh token cũ mất hiệu lực.
     * Lỗi token -> expired + TIKTOK_NOT_CONNECTED; lỗi mạng / 5xx -> giữ nguyên, TIKTOK_UNAVAILABLE.
     */
    public function refresh(TikTokConnection $connection, bool $force = false): void
    {
        $lock = Cache::lock("tiktok-refresh:{$connection->id}", 30);

        try {
            $lock->block(15);
        } catch (LockTimeoutException) {
            throw BusinessException::tiktokUnavailable();
        }

        try {
            $previousToken = $connection->access_token;
            $connection->refresh();
            if (! $connection->isUsable()) {
                throw BusinessException::tiktokNotConnected();
            }
            // Request khác vừa làm mới xong trong lúc chờ khoá
            $refreshedMeanwhile = $connection->access_token !== $previousToken;
            $stillValid = $connection->access_token_expires_at?->gt(now()->addSeconds(self::REFRESH_BEFORE_SECONDS));
            if ($stillValid && (! $force || $refreshedMeanwhile)) {
                return;
            }

            try {
                $token = $this->client->refresh($connection->refresh_token);
            } catch (TikTokApiException $e) {
                // Chỉ refresh token hỏng mới là mất kết nối; sai key app trong .env / TikTok giới hạn tần suất: giữ kết nối
                if (! in_array($e->errorCode, ['invalid_grant', 'invalid_request'], true)) {
                    throw $e;
                }
                $this->markExpired($connection, $e);
                throw BusinessException::tiktokNotConnected();
            }

            $connection->update([
                ...self::tokenAttributes($token),
                'last_error' => null,
            ]);
        } finally {
            $lock->release();
        }
    }

    /** Thu hồi token ở TikTok; lỗi thì bỏ qua (phía A51 vẫn xoá kết nối). */
    public function revoke(TikTokConnection $connection): void
    {
        if (! $connection->access_token) {
            return;
        }
        try {
            $this->client->revoke($connection->access_token);
        } catch (\Throwable) {
            // Token tự hết hạn
        }
    }

    public function markExpired(TikTokConnection $connection, TikTokApiException $e): void
    {
        $connection->update([
            'status' => TikTokConnectionStatus::Expired,
            'last_error' => ['code' => $e->errorCode, 'message' => $e->getMessage()],
        ]);
    }

    /** Thuộc tính token từ phản hồi /oauth/token/ (đổi code hoặc làm mới). */
    public static function tokenAttributes(array $token): array
    {
        return [
            // Phản hồi làm mới có thể không kèm scope: giữ scope cũ
            ...(! empty($token['scope']) ? ['scope' => (string) $token['scope']] : []),
            'access_token' => $token['access_token'],
            'access_token_expires_at' => now()->addSeconds((int) ($token['expires_in'] ?? 0)),
            'refresh_token' => $token['refresh_token'],
            'refresh_token_expires_at' => now()->addSeconds((int) ($token['refresh_expires_in'] ?? 0)),
        ];
    }

    private static function isInvalidToken(TikTokApiException $e): bool
    {
        return $e->httpStatus === 401 || $e->errorCode === 'access_token_invalid';
    }
}
