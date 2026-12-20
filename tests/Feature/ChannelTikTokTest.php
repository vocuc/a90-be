<?php

namespace Tests\Feature;

use App\Enums\TikTokConnectionStatus;
use App\Models\Channel;
use App\Models\SocialPost;
use App\Models\TikTokConnection;
use App\Models\TikTokVideo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Kết nối TikTok theo kênh + đọc số liệu bài đăng (a90-fe note/test-san-pham-moi.txt, giai đoạn 1). */
class ChannelTikTokTest extends TestCase
{
    private const API = 'https://open.tiktokapis.com/v2';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.tiktok.client_key' => 'client-key',
            'services.tiktok.client_secret' => 'client-secret',
            'services.tiktok.redirect_uri' => 'https://app.test/mxh/tiktok/author',
            'services.tiktok.stats_days' => 15,
        ]);
        $this->travelTo(now()->setTime(20, 0));
    }

    private static function ok(array $data): array
    {
        return ['data' => $data, 'error' => ['code' => 'ok', 'message' => '']];
    }

    private static function token(array $extra = []): array
    {
        return ['open_id' => 'open-1', 'scope' => 'user.info.basic,video.list', 'access_token' => 'access-new', 'expires_in' => 86400,
            'refresh_token' => 'refresh-new', 'refresh_expires_in' => 31536000, ...$extra];
    }

    private static function user(): array
    {
        return self::ok(['user' => ['open_id' => 'open-1', 'display_name' => 'Batman giày nữ', 'avatar_url' => 'https://cdn.test/a.jpg']]);
    }

    private static function video(string $id, $at, array $extra = []): array
    {
        return ['id' => $id, 'create_time' => $at->timestamp, 'title' => '#giaynu', 'video_description' => '#giaynu', 'duration' => 0,
            'share_url' => "https://www.tiktok.com/@batman/video/{$id}?utm_source=client-key",
            'view_count' => 100, 'like_count' => 5, 'comment_count' => 2, 'share_count' => 1, ...$extra];
    }

    private function connectionFor(Channel $channel, array $attrs = []): TikTokConnection
    {
        return TikTokConnection::query()->create(['channel_id' => $channel->id, 'open_id' => 'open-'.$channel->id, 'scope' => 'user.info.basic,video.list',
            'access_token' => 'access-old', 'access_token_expires_at' => now()->addHours(20), 'refresh_token' => 'refresh-old',
            'refresh_token_expires_at' => now()->addDays(300), 'status' => TikTokConnectionStatus::Active, 'connected_at' => now(), ...$attrs]);
    }

    private function publishedPost(Channel $channel, $publishedAt, array $attrs = []): SocialPost
    {
        return SocialPost::query()->create(['user_id' => $channel->user_id, 'channel_id' => $channel->id, 'source' => SocialPost::SOURCE_PLAN,
            'status' => 'published', 'tiktok_status' => 'published', 'platforms' => ['tiktok'], 'published_at' => $publishedAt,
            'title' => 'Tiêu đề ảnh', 'content' => '', 'hashtags' => ['giaynu'], 'idempotency_key' => (string) str()->uuid(), ...$attrs]);
    }

    private function state(User $user, Channel $channel): string
    {
        $url = $this->actingAs($user)->postJson("/api/v1/creator/channels/{$channel->id}/tiktok/authorize")->assertOk()->json('data.url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(['client-key', 'user.info.basic,video.list', 'https://app.test/mxh/tiktok/author'], [$query['client_key'], $query['scope'], $query['redirect_uri']]);

        return $query['state'];
    }

    private function sendCallback(User $user, array $params)
    {
        return $this->actingAs($user)->postJson('/api/v1/creator/tiktok/callback', $params)->assertOk();
    }

    public function test_connect_show_and_disconnect(): void
    {
        $owner = $this->creator();
        $channel = $this->channelFor($owner);
        $url = "/api/v1/creator/channels/{$channel->id}/tiktok";
        $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('data', null);
        $this->actingAs($this->creator())->getJson($url)->assertNotFound();

        Http::fake([self::API.'/oauth/token/' => Http::response(self::token()), self::API.'/user/info/*' => Http::response(self::user()),
            self::API.'/oauth/revoke/' => Http::response([])]);
        $state = $this->state($owner, $channel);
        $this->sendCallback($owner, ['code' => 'ma', 'state' => $state])->assertJsonPath('data', ['status' => 'connected', 'reason' => null, 'channel_id' => $channel->id]);

        $body = $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.display_name', 'Batman giày nữ');
        $this->assertStringNotContainsString('access-new', $body->getContent());
        $this->assertStringNotContainsString('refresh-new', $body->getContent());
        // Token lưu dạng mã hoá
        $this->assertNotSame('access-new', DB::table('tiktok_connections')->value('access_token'));
        // state chỉ dùng 1 lần
        $this->sendCallback($owner, ['code' => 'ma', 'state' => $state])->assertJsonPath('data.reason', 'state_invalid');

        $this->actingAs($owner)->deleteJson($url)->assertNoContent();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/oauth/revoke/') && $r['token'] === 'access-new');
        $this->assertSame(0, TikTokConnection::query()->count());
    }

    public function test_callback_rejects_wrong_user_missing_scope_denied_and_taken_account(): void
    {
        $owner = $this->creator();
        $channel = $this->channelFor($owner);
        $other = $this->channelFor($owner);
        $this->connectionFor($other, ['open_id' => 'open-1']);

        $this->sendCallback($this->creator(), ['code' => 'ma', 'state' => $this->state($owner, $channel)])->assertJsonPath('data.reason', 'state_invalid');
        $this->sendCallback($owner, ['error' => 'access_denied', 'state' => $this->state($owner, $channel)])->assertJsonPath('data.reason', 'access_denied');

        Http::fake([self::API.'/oauth/token/' => Http::sequence()->push(self::token(['scope' => 'user.info.basic']))->push(self::token())
            ->push(['error' => 'invalid_grant', 'error_description' => 'x'])]);
        $this->sendCallback($owner, ['code' => 'ma', 'state' => $this->state($owner, $channel)])->assertJsonPath('data.reason', 'scope_missing');
        $this->sendCallback($owner, ['code' => 'ma', 'state' => $this->state($owner, $channel)])->assertJsonPath('data.reason', 'account_taken');
        $this->sendCallback($owner, ['code' => 'ma', 'state' => $this->state($owner, $channel)])->assertJsonPath('data.reason', 'server_error');
        // Không thu hồi token: kết nối của kênh kia vẫn dùng được
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/oauth/revoke/'));
        $this->assertNull($channel->tiktokConnection()->first());
    }

    public function test_sync_reads_pages_stores_daily_stats_and_matches_posts(): void
    {
        $owner = $this->creator();
        $channel = $this->channelFor($owner);
        $this->connectionFor($channel);
        $at = now()->subDay()->startOfMinute();
        $post = $this->publishedPost($channel, $at->copy()->addMinute());
        // Giờ + hashtag giống hệt bài TikTok 2 nhưng caption không có ID: bỏ qua, không đoán
        $noId = $this->publishedPost($channel, $at->copy()->addMinutes(2));

        Http::fake([
            self::API.'/video/list/*' => Http::sequence()
                ->push(self::ok(['videos' => [
                    self::video('3', $at->copy()->addMinutes(2), ['duration' => 12, 'video_description' => "Đồ [2026] đẹp\n[{$post->id}] Các nàng thích outfit nào nhất? #phoido"]),
                    self::video('2', $at->copy()->addMinutes(2)),
                ], 'cursor' => 111, 'has_more' => true]))
                ->push(self::ok(['videos' => [self::video('1', $at), self::video('0', now()->subDays(30))], 'cursor' => 99, 'has_more' => true]))
                ->push(self::ok(['videos' => [self::video('1', $at, ['view_count' => 180])], 'cursor' => 99, 'has_more' => false]))
                ->push(self::ok(['videos' => [self::video('1', $at, ['view_count' => 250])], 'cursor' => 99, 'has_more' => false])),
            // Hôm sau access token (24 giờ) hết hạn, A51 tự làm mới
            self::API.'/oauth/token/' => Http::response(self::token()),
            self::API.'/user/info/*' => Http::response(self::user()),
        ]);
        $sync = fn () => $this->actingAs($owner)->postJson("/api/v1/creator/channels/{$channel->id}/tiktok/sync")->assertOk();
        $sync()->assertJsonPath('data.username', 'batman')->assertJsonPath('data.stats', ['days' => 15, 'videos' => 3, 'matched' => 1]);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/video/list/') && ($r['cursor'] ?? null) === 111);

        // Bài cũ hơn 15 ngày không lưu, không đọc tiếp trang sau
        $this->assertSame(['1', '2', '3'], TikTokVideo::query()->orderBy('video_id')->pluck('video_id')->all());
        $this->assertSame([null, null, $post->id], TikTokVideo::query()->orderBy('video_id')->pluck('social_post_id')->all());
        $this->assertFalse(TikTokVideo::query()->where('social_post_id', $noId->id)->exists());
        $video = TikTokVideo::query()->where('video_id', '1')->firstOrFail();
        $this->assertSame('https://www.tiktok.com/@batman/video/1', $video->share_url);
        $this->assertSame($at->toDateTimeString(), $video->posted_at->toDateTimeString());

        // Đọc lại cùng ngày: ghi đè; hôm sau: thêm dòng mới
        $sync();
        $this->assertSame([180], $video->stats()->pluck('view_count')->all());
        $this->travel(1)->days();
        $sync();
        $this->assertSame([180, 250], $video->stats()->pluck('view_count')->all());
    }

    public function test_post_id_in_content_matches_directly(): void
    {
        $owner = $this->creator();
        $channel = $this->channelFor($owner);
        $this->connectionFor($channel);
        $at = now()->subDay()->startOfMinute();
        // Giờ lệch 3 tiếng, caption khác hẳn: vẫn gắn được nhờ #BM<id> (bài cũ: [ID])
        $post = $this->publishedPost($channel, $at->copy()->addHours(3));
        $old = $this->publishedPost($channel, $at->copy()->addHours(3));
        $other = $this->publishedPost($this->channelFor($owner), $at);
        $code = "BM{$post->id}";
        $this->assertSame([$code], $post->fill(['hashtags' => null])->tiktokHashtags());
        $this->assertSame(['a', 'b', $code], $post->fill(['hashtags' => ['a', 'b']])->tiktokHashtags());
        // TikTok giữ 5 hashtag: cắt còn 4 + mã bài
        $this->assertSame(['a', 'b', 'c', 'd', $code], $post->fill(['hashtags' => ['a', 'b', 'c', 'd', 'e', 'f']])->tiktokHashtags());
        // Vượt giới hạn TikTok: không thêm ID
        $long = str_repeat('a', 3999);
        $this->assertSame([], $post->fill(['content' => $long, 'hashtags' => []])->tiktokHashtags());

        Http::fake([self::API.'/video/list/*' => Http::response(self::ok(['videos' => [
            self::video('1', $at, ['video_description' => "Caption sửa tay #khac #bm{$post->id}"]),
            self::video('2', $at, ['video_description' => "Bài của kênh khác #BM{$other->id}"]),
            self::video('3', $at, ['video_description' => "[{$old->id}] Bài đăng kiểu cũ"]),
            self::video('4', $at, ['video_description' => "Không phải mã bài #BM{$post->id}x"]),
        ], 'has_more' => false])), self::API.'/user/info/*' => Http::response(self::user())]);
        $this->actingAs($owner)->postJson("/api/v1/creator/channels/{$channel->id}/tiktok/sync")->assertOk();
        $this->assertSame([$post->id, null, $old->id, null], TikTokVideo::query()->orderBy('video_id')->pluck('social_post_id')->all());
    }

    public function test_videos_lists_latest_stats_and_totals(): void
    {
        $owner = $this->creator();
        $channel = $this->channelFor($owner);
        $url = "/api/v1/creator/channels/{$channel->id}/tiktok/videos";
        $this->actingAs($owner)->getJson($url)->assertStatus(409)->assertJsonPath('code', 'TIKTOK_NOT_CONNECTED');
        $connection = $this->connectionFor($channel);
        $add = function (string $id, $at, array $views, array $attrs = []) use ($channel, $connection) {
            $video = TikTokVideo::query()->create(['channel_id' => $channel->id, 'open_id' => $connection->open_id, 'video_id' => $id, 'posted_at' => $at, ...$attrs]);
            foreach ($views as $daysAgo => $count) {
                $video->stats()->create(['read_on' => now()->subDays($daysAgo)->toDateString(), 'view_count' => $count,
                    'like_count' => 5, 'comment_count' => 2, 'share_count' => 1]);
            }

            return $video->id;
        };
        $old = $add('1', now()->subDays(3), [1 => 900, 0 => 1000]);
        // Hôm nay chưa đọc lại: lấy lần đọc gần nhất
        $new = $add('2', now()->subDays(2), [1 => 50], ['duration' => 12]);
        $add('3', now()->subDays(16), [0 => 7000]);
        $add('4', now()->subDay(), [0 => 7000], ['open_id' => 'tai-khoan-cu']);

        $this->actingAs($this->creator())->getJson($url)->assertNotFound();
        $body = $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('totals', ['views' => 1050, 'likes' => 10, 'comments' => 4, 'shares' => 2])
            ->assertJsonPath('data.0.is_photo', false)->assertJsonPath('data.1.is_photo', true);
        $this->assertSame([[$new, 50], [$old, 1000]], array_map(fn ($v) => [$v['id'], $v['views']], $body->json('data')));
        $sorted = $this->actingAs($owner)->getJson("{$url}?sort=views&per_page=1")->assertOk()->assertJsonPath('meta.last_page', 2);
        $this->assertSame([$old], array_column($sorted->json('data'), 'id'));
        $this->actingAs($owner)->getJson("{$url}?sort=x")->assertUnprocessable();
    }

    public function test_stats_days_is_configurable(): void
    {
        $owner = $this->creator();
        $channel = $this->channelFor($owner);
        $this->connectionFor($channel);
        Http::fake([self::API.'/video/list/*' => Http::response(self::ok(['videos' => [
            self::video('1', now()->subDays(14)), self::video('2', now()->subDays(16)),
        ], 'has_more' => false])), self::API.'/user/info/*' => Http::response(self::user())]);
        $sync = fn () => $this->actingAs($owner)->postJson("/api/v1/creator/channels/{$channel->id}/tiktok/sync")->assertOk()->json('data.stats');
        $this->assertSame(['days' => 15, 'videos' => 1, 'matched' => 0], $sync());
        config(['services.tiktok.stats_days' => 20]);
        $this->assertSame(['days' => 20, 'videos' => 2, 'matched' => 0], $sync());
    }

    public function test_refreshes_token_and_marks_expired_only_when_token_is_dead(): void
    {
        $owner = $this->creator();
        $channel = $this->channelFor($owner);
        $connection = $this->connectionFor($channel, ['access_token_expires_at' => now()->subHour()]);
        Http::fake([
            self::API.'/oauth/token/' => Http::sequence()->push(self::token())->push(['error' => 'invalid_client', 'error_description' => 'x'])
                ->push(['error' => 'invalid_grant', 'error_description' => 'x']),
            self::API.'/video/list/*' => Http::response(self::ok(['videos' => [], 'has_more' => false])),
            self::API.'/user/info/*' => Http::response(self::user()),
        ]);
        $url = "/api/v1/creator/channels/{$channel->id}/tiktok/sync";
        $this->actingAs($owner)->postJson($url)->assertOk();
        $this->assertSame(['access-new', 'refresh-new'], [$connection->refresh()->access_token, $connection->refresh_token]);

        $connection->update(['access_token_expires_at' => now()->subHour()]);
        $this->actingAs($owner)->postJson($url)->assertStatus(502)->assertJsonPath('code', 'TIKTOK_ERROR');
        $this->assertSame(TikTokConnectionStatus::Active, $connection->refresh()->status);

        $this->actingAs($owner)->postJson($url)->assertStatus(409)->assertJsonPath('code', 'TIKTOK_NOT_CONNECTED');
        $this->assertSame(TikTokConnectionStatus::Expired, $connection->refresh()->status);
        $this->actingAs($owner)->getJson("/api/v1/creator/channels/{$channel->id}/tiktok")->assertJsonPath('data.status', 'expired');
    }

    public function test_command_reads_each_channel_once_a_day_and_one_failure_does_not_stop_others(): void
    {
        $owner = $this->creator();
        $bad = $this->connectionFor($this->channelFor($owner), ['access_token' => 'bad']);
        $good = $this->connectionFor($this->channelFor($owner), ['access_token' => 'good']);
        $done = $this->connectionFor($this->channelFor($owner), ['access_token' => 'done', 'last_synced_at' => now()->startOfDay()->addHour()]);
        $this->connectionFor($this->channelFor($owner), ['access_token' => 'expired', 'status' => TikTokConnectionStatus::Expired]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/user/info/')) {
                return Http::response(self::user());
            }

            return $request->hasHeader('Authorization', 'Bearer bad') ? Http::response('', 500)
                : Http::response(self::ok(['videos' => [], 'has_more' => false]));
        });
        $this->artisan('tiktok:sync-stats')->assertSuccessful();
        $this->assertNull($bad->refresh()->last_synced_at);
        $this->assertTrue($good->refresh()->last_synced_at->isToday());
        Http::assertNotSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer done') || $r->hasHeader('Authorization', 'Bearer expired'));
        $this->assertSame(1, $done->refresh()->last_synced_at->hour);
    }
}
