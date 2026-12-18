<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\ChannelReview;
use App\Models\SocialPost;
use App\Models\TikTokConnection;
use App\Models\TikTokVideo;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Số liệu TikTok Studio + phân tích (a90-fe note/so-lieu-tiktok-studio.txt). */
class ChannelStudioStatsTest extends TestCase
{
    private User $shop;

    private Channel $channel;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->creator();
        $this->channel = $this->channelFor($this->shop);
        [$worker, $this->token] = Worker::register('dieu-phoi', Worker::TYPE_DISPATCH);
        $worker->users()->attach($this->shop->id);
        $this->travelTo(now()->setTime(6, 0));
    }

    private function connect(array $attrs = []): TikTokConnection
    {
        return TikTokConnection::query()->create(['channel_id' => $this->channel->id, 'open_id' => 'open-1', 'username' => 'batman',
            'access_token' => 'a', 'refresh_token' => 'r', 'status' => 'active', 'connected_at' => now(), ...$attrs]);
    }

    private function send(array $body, ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)
            ->postJson("/api/v1/channel-plan/channels/{$this->channel->id}/studio-stats", ['username' => 'batman', ...$body]);
    }

    private static function video(string $id, int $daysAgo, int $views, array $extra = []): array
    {
        return ['video_id' => $id, 'posted_at' => now()->subDays($daysAgo)->timestamp, 'caption' => '#giaynu', 'duration' => 0,
            'share_url' => "https://www.tiktok.com/@batman/photo/{$id}", 'views' => $views, 'likes' => 3, 'comments' => 1, 'shares' => 0, 'saves' => 2, ...$extra];
    }

    private function makePost(array $attrs): SocialPost
    {
        return SocialPost::query()->create(['user_id' => $this->shop->id, 'channel_id' => $this->channel->id, 'source' => SocialPost::SOURCE_PLAN,
            'status' => 'published', 'platforms' => ['tiktok'], 'published_at' => now()->subDays(5), 'content' => '', 'hashtags' => [],
            'idempotency_key' => (string) str()->uuid(), ...$attrs]);
    }

    public function test_only_dispatch_worker_of_the_shop_and_right_account(): void
    {
        $this->send(['videos' => []])->assertStatus(409)->assertJsonPath('code', 'TIKTOK_NOT_CONNECTED');
        $this->connect();
        [, $other] = Worker::register('khac', Worker::TYPE_DISPATCH);
        $this->send([], $other)->assertNotFound();
        [$publish, $publishToken] = Worker::register('dang', Worker::TYPE_PUBLISH);
        $publish->users()->attach($this->shop->id);
        $this->send([], $publishToken)->assertForbidden();
        // Trình duyệt đăng nhập nhầm kênh: không ghi gì
        $this->send(['username' => 'kenhkhac', 'videos' => [self::video('11111', 1, 5)]])->assertStatus(409)->assertJsonPath('code', 'TIKTOK_WRONG_ACCOUNT');
        $this->assertSame(0, TikTokVideo::query()->count());
        $this->send(['videos' => [self::video('11111', 1, 5, ['insight' => ['finish_rate' => 2]])]])->assertUnprocessable();
    }

    public function test_store_keeps_known_values_and_matches_posts(): void
    {
        $this->connect();
        $post = $this->makePost([]);
        $video = fn (int $views, ?array $insight) => self::video('11111', 5, $views, ['caption' => "[{$post->id}] #giaynu", 'insight' => $insight]);
        $this->send([
            'videos' => [$video(100, ['avg_watch' => 4.2, 'sources' => ['Search' => 0.5, 'For You' => 0.5], 'photo_retention' => [1, 0.2]])],
            'days' => [['date' => '2026-12-01', 'views' => 900, 'followers' => 10], ['date' => '2026-12-02', 'views' => null]],
        ])->assertOk()->assertJsonPath('data', ['videos' => 1, 'insights' => 1, 'days' => 2, 'need_insight' => []]);

        // Đọc lại: view ghi đè; số TikTok chưa trả giữ lần trước
        $this->send(['videos' => [$video(150, ['avg_watch' => 4.5, 'sources' => null])], 'days' => [['date' => '2026-12-01', 'views' => 950, 'followers' => null]]])->assertOk();
        $this->send(['videos' => [$video(160, null)]])->assertOk()->assertJsonPath('data.insights', 0);
        $model = TikTokVideo::query()->with('insight')->sole();
        $this->assertSame($post->id, $model->social_post_id);
        $this->assertSame([[160, 2]], $model->stats()->get()->map(fn ($s) => [$s->view_count, $s->save_count])->all());
        $this->assertSame([4.5, 0.5, 0.2], [$model->insight->avg_watch, $model->insight->sources['Search'], $model->insight->photo_retention[1]]);
        $this->assertSame([[950, 10]], DB::table('tiktok_channel_stats')->get()->map(fn ($d) => [(int) $d->views, (int) $d->followers])->all());

        $this->actingAs($this->shop)->getJson("/api/v1/creator/channels/{$this->channel->id}/tiktok/videos")->assertOk()
            ->assertJsonPath('data.0.saves', 2)->assertJsonPath('data.0.avg_watch', 4.5)->assertJsonPath('data.0.search_rate', 0.5);
    }

    public function test_analysis_groups_posts_and_search_terms(): void
    {
        $this->connect();
        $top = $this->makePost(['sample_key' => 'top_n', 'cover' => ['name' => 'Bìa đỏ']]);
        $box = $this->makePost(['sample_key' => 'unboxing']);
        $insight = fn (float $search, array $terms = []) => ['avg_watch' => 5, 'finish_rate' => 0.1, 'photo_retention' => [1, 0.4],
            'sources' => ['Search' => $search, 'For You' => 1 - $search], 'search_terms' => $terms];
        $this->send(['videos' => [
            self::video('11111', 5, 2000, ['caption' => "[{$top->id}]", 'insight' => $insight(0.5, [['term' => 'Dép nữ', 'share' => 0.4]])]),
            self::video('22222', 5, 100, ['caption' => "[{$box->id}]", 'insight' => $insight(0.5, [['term' => 'dép nữ', 'share' => 0.2]])]),
            self::video('33333', 5, 300), // không khớp bài A51
            self::video('44444', 1, 9000), // chưa đủ 2 ngày
            self::video('55555', 20, 9000),
        ]])->assertOk();

        $url = "/api/v1/creator/channels/{$this->channel->id}/tiktok/analysis";
        $this->actingAs($this->creator())->getJson($url)->assertNotFound();
        $data = $this->actingAs($this->shop)->getJson("{$url}?days=15")->assertOk()
            ->assertJsonPath('data.summary.posts', 3)->assertJsonPath('data.summary.median_views', 300)
            ->assertJsonPath('data.summary.hits', 1)->assertJsonPath('data.summary.swipe_rate', 0.4)
            ->assertJsonPath('data.matched', 2)->assertJsonPath('data.groups.sample.0.median_views', 2000)
            ->assertJsonPath('data.groups.cover.0.label', 'Bìa đỏ')->assertJsonPath('data.sources.Search', 0.5)->json('data');
        $this->assertCount(2, $data['groups']['sample']);
        // 2000 x 0.5 x 0.4 + 100 x 0.5 x 0.2
        $this->assertSame([['term' => 'dép nữ', 'views' => 410, 'posts' => 2]], $data['search_terms']);
        $this->getJson("{$url}?days=60")->assertJsonPath('data.summary.posts', 4);
        $this->getJson("{$url}?days=9")->assertUnprocessable();
    }

    public function test_need_insight_lists_posts_at_reading_age_once_per_stage(): void
    {
        $this->connect();
        $videos = [self::video('11111', 2, 5), self::video('22222', 5, 5), self::video('33333', 12, 5), self::video('44444', 15, 5)];
        $this->assertSame(['22222', '44444'], $this->send(['videos' => $videos])->assertOk()->json('data.need_insight'));
        $videos[1]['insight'] = ['avg_watch' => 3];
        $this->assertSame(['44444'], $this->send(['videos' => [$videos[1]]])->json('data.need_insight'));
        // Bài đã đọc lúc 4 ngày: tới 14 ngày đọc lại
        $this->travel(10)->days();
        $this->assertSame(['22222'], $this->send([])->json('data.need_insight'));
    }

    public function test_review_scores_groups_and_approval_changes_lineup(): void
    {
        $this->connect();
        $lineup = $this->channel->lineups()->create(['items' => [['sample_key' => 'top_n', 'percent' => 50, 'reason' => null],
            ['sample_key' => 'unboxing', 'percent' => 50, 'reason' => null]], 'status' => 'approved', 'approved_at' => now()]);
        $add = function (string $sample, int $n, int $views, string $hook) {
            foreach (range(1, $n) as $i) {
                $post = $this->makePost(['sample_key' => $sample, 'hook' => $hook]);
                $video = TikTokVideo::query()->create(['channel_id' => $this->channel->id, 'open_id' => 'open-1', 'video_id' => (string) (70000 + $post->id),
                    'posted_at' => now()->subDays(6), 'social_post_id' => $post->id]);
                $video->stats()->create(['read_on' => now()->subDays(5)->toDateString(), 'view_count' => 1]); // mới 1 ngày tuổi: không dùng
                $video->stats()->create(['read_on' => now()->subDay()->toDateString(), 'view_count' => $views]);
            }
        };
        $add('top_n', 20, 400, 'Top 5 đôi đẹp');
        $add('unboxing', 20, 100, 'Đập hộp');
        $add('lookbook', 3, 9000, '');

        $api = "/api/v1/channel-plan/channels/{$this->channel->id}";
        $hooks = $this->withToken($this->token)->getJson("{$api}/hooks")->assertOk()->assertJsonCount(40, 'data.posts')->json('data.posts');
        $items = array_map(fn ($p) => ['post_id' => $p['id'], 'type' => $p['sample_key'] === 'top_n' ? 'danh_sach' : 'khac'], $hooks);
        $this->putJson("{$api}/hooks", ['items' => [['post_id' => 1, 'type' => 'la']]])->assertUnprocessable();
        $this->putJson("{$api}/hooks", ['items' => $items])->assertOk()->assertJsonPath('data.saved', 40);
        $this->getJson("{$api}/hooks")->assertJsonCount(0, 'data.posts');
        $first = $this->postJson("{$api}/reviews")->assertCreated()->json('data.id');
        $id = $this->postJson("{$api}/reviews")->assertCreated()->assertJsonPath('data.matched', 43)->json('data.id');

        $url = "/api/v1/creator/channels/{$this->channel->id}/tiktok";
        $data = $this->actingAs($this->shop)->getJson("{$url}/review")->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'pending')->json('data');
        // Mức thường 400: lookbook ít bài, top_n ngang mức, unboxing 0.25
        $this->assertSame(['lookbook' => 'few', 'top_n' => 'keep', 'unboxing' => 'down'], array_column($data['samples'], 'verdict', 'key'));
        $this->assertSame(['danh_sach' => 'keep', 'khac' => 'down'], array_column($data['hooks'], 'verdict', 'key'));
        $this->assertSame([[50, 59], [50, 41]], array_map(fn ($i) => [$i['from'], $i['to']], $data['lineup']['items']));

        // Kỳ cũ đã bị kỳ mới thay
        $this->postJson("{$url}/reviews/{$first}/approve")->assertStatus(409);
        $this->actingAs($this->creator())->postJson("{$url}/reviews/{$id}/approve")->assertNotFound();
        $this->actingAs($this->shop)->postJson("{$url}/reviews/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame([59, 41], array_column($this->channel->approvedLineup()->items, 'percent'));
        $this->assertNotSame($lineup->id, $this->channel->approvedLineup()->id);
        $this->withToken($this->token)->getJson("{$api}/context?redo_only=1")->assertOk()->assertJsonPath('data.review.hooks.1.verdict', 'down');
    }

    public function test_approve_rejects_when_lineup_was_edited_after_review(): void
    {
        $this->connect();
        $this->channel->lineups()->create(['items' => [['sample_key' => 'top_n', 'percent' => 100]], 'status' => 'approved', 'approved_at' => now()]);
        $review = ChannelReview::query()->create(['channel_id' => $this->channel->id, 'data' => ['lineup' => ['id' => 0, 'items' => []]]]);
        $url = "/api/v1/creator/channels/{$this->channel->id}/tiktok/reviews/{$review->id}";
        $this->actingAs($this->shop)->postJson("{$url}/approve")->assertStatus(409)->assertJsonPath('code', 'LINEUP_CHANGED');
        $this->postJson("{$url}/dismiss")->assertOk()->assertJsonPath('data.status', 'dismissed');
    }
    public function test_post_labels_only_posts_of_the_channel(): void
    {
        $topic = $this->channel->topics()->create(['name' => 'Giày đi chơi Tết', 'source' => 'ai', 'status' => 'active']);
        $mine = $this->makePost(['sample_key' => 'top_n', 'hook' => 'Top 6 đôi giày đi chúc Tết', 'hook_type' => 'danh_sach',
            'title' => 'Chốt số mấy?', 'topic_id' => $topic->id]);
        $plain = $this->makePost(['sample_key' => null, 'hook' => '']);
        $other = $this->channelFor($this->shop);
        $foreign = $this->makePost(['channel_id' => $other->id, 'sample_key' => 'top_n', 'hook' => 'Kênh khác']);

        $api = "/api/v1/channel-plan/channels/{$this->channel->id}/post-labels";
        $this->withToken($this->token)->getJson($api)->assertUnprocessable();
        $res = $this->getJson($api.'?'.http_build_query(['ids' => [$mine->id, $plain->id, $foreign->id, 999999]]))->assertOk();
        $this->assertSame([$mine->id, $plain->id], array_column($res->json('data'), 'id'));
        $res->assertJsonPath('data.0.sample_key', 'top_n')->assertJsonPath('data.0.hook_type', 'danh_sach')
            ->assertJsonPath('data.0.topic', 'Giày đi chơi Tết')->assertJsonPath('data.0.hook', 'Top 6 đôi giày đi chúc Tết')
            ->assertJsonPath('data.1.sample_name', null)->assertJsonPath('data.1.hook_type_name', null);
        $this->assertNotNull($res->json('data.0.sample_name'));
        $this->assertNotNull($res->json('data.0.hook_type_name'));

        [, $stranger] = Worker::register('dieu-phoi-khac', Worker::TYPE_DISPATCH);
        $this->withToken($stranger)->getJson($api.'?ids[]='.$mine->id)->assertNotFound();
    }
}
