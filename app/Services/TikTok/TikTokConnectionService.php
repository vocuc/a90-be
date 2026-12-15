<?php

namespace App\Services\TikTok;

use App\Enums\TikTokConnectionStatus;
use App\Exceptions\BusinessException;
use App\Models\Channel;
use App\Models\TikTokConnection;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Chủ shop ủy quyền tài khoản TikTok của kênh cho A51 đọc số liệu (OAuth Login Kit; a90-fe note/test-san-pham-moi.txt mục 2).
 * TikTok trả người dùng về trang frontend /mxh/tiktok/author?code=&state=, trang đó gửi code + state cho callback().
 */
class TikTokConnectionService
{
    private const STATE_TTL_MINUTES = 10;

    public function __construct(
        private TikTokClient $client,
        private TikTokTokenManager $tokens,
        private AuditLogger $audit,
    ) {}

    /** URL ủy quyền; state dùng 1 lần, sống 10 phút, gắn với người dùng + kênh. */
    public function authorizeUrl(User $user, Channel $channel): string
    {
        if (! config('services.tiktok.client_key') || ! config('services.tiktok.client_secret')) {
            throw new BusinessException('TIKTOK_NOT_CONFIGURED', 'A51 chưa cấu hình ứng dụng TikTok.', 503);
        }
        $state = Str::random(48);
        Cache::put(self::stateKey($state), ['user_id' => $user->id, 'channel_id' => $channel->id], now()->addMinutes(self::STATE_TTL_MINUTES));

        return $this->client->authorizeUrl($state);
    }

    /**
     * @param  array{code?: ?string, state?: ?string, error?: ?string}  $params  tham số TikTok trả về trang redirect
     * @return array{status: string, reason: ?string, channel_id: ?int} status: connected | error
     */
    public function callback(User $user, array $params): array
    {
        $state = (string) ($params['state'] ?? '');
        // pull: xoá ngay để link cũ không dùng lại được
        $saved = $state !== '' ? Cache::pull(self::stateKey($state)) : null;
        // state của người khác (link ủy quyền bị gửi cho người khác mở) cũng coi là không hợp lệ
        $channel = is_array($saved) && $saved['user_id'] === $user->id ? $user->channels()->find($saved['channel_id']) : null;
        if (! $channel) {
            return self::result('error', 'state_invalid', null);
        }
        $fail = fn (string $reason) => self::result('error', $reason, $channel->id);

        if (! empty($params['error'])) {
            return $fail($params['error'] === 'access_denied' ? 'access_denied' : 'server_error');
        }
        if (empty($params['code'])) {
            return $fail('server_error');
        }

        try {
            $token = $this->client->exchangeCode($params['code']);
        } catch (TikTokApiException|BusinessException $e) {
            report($e);

            return $fail('server_error');
        }
        if (! TikTokConnection::hasRequiredScope($token['scope'] ?? null)) {
            return $fail('scope_missing');
        }
        // Tài khoản đã thuộc kênh khác: bỏ token vừa cấp, KHÔNG thu hồi (thu hồi có thể làm hỏng luôn kết nối của kênh kia)
        if (TikTokConnection::query()->where('open_id', $token['open_id'])->where('channel_id', '!=', $channel->id)->exists()) {
            return $fail('account_taken');
        }

        try {
            $info = $this->client->userInfo($token['access_token']);
        } catch (TikTokApiException|BusinessException) {
            $info = []; // chỉ để hiển thị, lần đọc số liệu sau lấy lại
        }

        $current = $channel->tiktokConnection()->first();
        $switched = $current && $current->open_id !== $token['open_id'];
        if ($switched) {
            $this->tokens->revoke($current);
        }
        try {
            $connection = TikTokConnection::query()->updateOrCreate(['channel_id' => $channel->id], [
                // Đổi sang tài khoản khác: bỏ thông tin của tài khoản cũ, đọc lại từ đầu
                ...($switched ? ['username' => null, 'display_name' => null, 'avatar_url' => null, 'last_synced_at' => null] : []),
                'open_id' => $token['open_id'],
                ...TikTokTokenManager::tokenAttributes($token),
                ...self::profile($info),
                'status' => TikTokConnectionStatus::Active,
                'last_error' => null,
                'connected_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $fail('account_taken');
        }
        $this->audit->log('tiktok.connect', $connection, ['channel_id' => $channel->id, 'open_id' => $connection->open_id], $user->id);

        return self::result('connected', null, $channel->id);
    }

    /** Thu hồi token ở TikTok rồi xoá kết nối. Số liệu đã đọc giữ nguyên. */
    public function disconnect(User $user, Channel $channel): void
    {
        $connection = $channel->tiktokConnection()->first();
        if (! $connection) {
            return;
        }
        $this->tokens->revoke($connection);
        $this->audit->log('tiktok.disconnect', $connection, ['channel_id' => $channel->id, 'open_id' => $connection->open_id], $user->id);
        $connection->delete();
    }

    /** Tên + ảnh đại diện từ user/info (trường thiếu thì giữ giá trị cũ). */
    public static function profile(array $info): array
    {
        return array_filter([
            'display_name' => isset($info['display_name']) ? Str::limit((string) $info['display_name'], 100, '') : null,
            'avatar_url' => isset($info['avatar_url']) && strlen((string) $info['avatar_url']) <= 1000 ? $info['avatar_url'] : null,
        ]);
    }

    private static function result(string $status, ?string $reason, ?int $channelId): array
    {
        return ['status' => $status, 'reason' => $reason, 'channel_id' => $channelId];
    }

    private static function stateKey(string $state): string
    {
        return 'tiktok-oauth-state:'.hash('sha256', $state);
    }
}
