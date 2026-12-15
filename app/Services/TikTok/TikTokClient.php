<?php

namespace App\Services\TikTok;

use App\Exceptions\BusinessException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Gọi TikTok Open API v2, CHỈ ĐỌC (Login Kit + Display API; a90-fe note/test-san-pham-moi.txt). Không ghi log token.
 * Lỗi mạng / 5xx -> BusinessException TIKTOK_UNAVAILABLE; TikTok từ chối -> TikTokApiException.
 */
class TikTokClient
{
    public const AUTHORIZE_URL = 'https://www.tiktok.com/v2/auth/authorize/';

    private const API = 'https://open.tiktokapis.com/v2';

    private const VIDEO_FIELDS = 'id,create_time,title,video_description,duration,share_url,view_count,like_count,comment_count,share_count';

    public function authorizeUrl(string $state): string
    {
        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_key' => config('services.tiktok.client_key'),
            'response_type' => 'code',
            'scope' => config('services.tiktok.scopes'),
            'redirect_uri' => config('services.tiktok.redirect_uri'),
            'state' => $state,
            // Luôn hiện màn hình ủy quyền để người dùng chọn / đổi tài khoản TikTok (kết nối thêm tài khoản khác)
            'disable_auto_auth' => 1,
        ]);
    }

    /** @return array{open_id: string, scope: string, access_token: string, expires_in: int, refresh_token: string, refresh_expires_in: int} */
    public function exchangeCode(string $code): array
    {
        return $this->oauth('/oauth/token/', [
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => config('services.tiktok.redirect_uri'),
        ]);
    }

    /** TikTok có thể trả refresh_token mới: luôn lưu lại cả hai. */
    public function refresh(string $refreshToken): array
    {
        return $this->oauth('/oauth/token/', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
    }

    public function revoke(string $accessToken): void
    {
        $this->send(fn () => $this->http()->asForm()->post(self::API.'/oauth/revoke/', [
            'client_key' => config('services.tiktok.client_key'),
            'client_secret' => config('services.tiktok.client_secret'),
            'token' => $accessToken,
        ]));
    }

    /** @return array{open_id?: string, avatar_url?: string, display_name?: string} */
    public function userInfo(string $accessToken): array
    {
        $response = $this->send(fn () => $this->http()->withToken($accessToken)
            ->get(self::API.'/user/info/', ['fields' => 'open_id,avatar_url,display_name']));

        return $this->data($response)['user'] ?? [];
    }

    /**
     * 1 trang bài công khai của tài khoản, mới nhất trước (tối đa 20 bài). Trả cả bài ẢNH (duration = 0, đã thử thật 2026-12-15).
     *
     * @param  ?int  $cursor  mốc thời gian (mili giây) của trang trước
     * @return array{videos: array<int, array>, cursor: ?int, has_more: bool}
     */
    public function listVideos(string $accessToken, ?int $cursor = null): array
    {
        $response = $this->send(fn () => $this->http()->withToken($accessToken)->asJson()
            ->post(self::API.'/video/list/?fields='.self::VIDEO_FIELDS, ['max_count' => 20, ...($cursor ? ['cursor' => $cursor] : [])]));
        $data = $this->data($response);

        return [
            'videos' => $data['videos'] ?? [],
            'cursor' => isset($data['cursor']) ? (int) $data['cursor'] : null,
            'has_more' => (bool) ($data['has_more'] ?? false),
        ];
    }

    private function oauth(string $path, array $params): array
    {
        $response = $this->send(fn () => $this->http()->asForm()->post(self::API.$path, [
            'client_key' => config('services.tiktok.client_key'),
            'client_secret' => config('services.tiktok.client_secret'),
            ...$params,
        ]));

        $json = $response->json() ?? [];
        // OAuth trả lỗi dạng { error, error_description } (có khi kèm HTTP 200)
        if (! empty($json['error']) || empty($json['access_token'])) {
            throw new TikTokApiException((string) ($json['error'] ?? 'invalid_response'), (string) ($json['error_description'] ?? ''), $response->status());
        }

        return $json;
    }

    /** Content / user API trả { data, error: { code, message, log_id } }, code "ok" là thành công. */
    private function data(Response $response): array
    {
        $json = $response->json() ?? [];
        $code = $json['error']['code'] ?? ($response->successful() ? 'ok' : 'unknown_error');
        if ($code !== 'ok' || ! $response->successful()) {
            throw new TikTokApiException((string) $code, (string) ($json['error']['message'] ?? ''), $response->status());
        }

        return $json['data'] ?? [];
    }

    private function http(): PendingRequest
    {
        return Http::timeout(30)->connectTimeout(10);
    }

    /** @param  callable(): Response  $request */
    private function send(callable $request): Response
    {
        try {
            $response = $request();
        } catch (ConnectionException) {
            throw BusinessException::tiktokUnavailable();
        }

        if ($response->serverError()) {
            throw BusinessException::tiktokUnavailable();
        }

        return $response;
    }
}
