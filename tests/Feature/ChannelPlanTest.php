<?php

namespace Tests\Feature;

use App\Enums\SocialPostStatus;
use App\Models\Channel;
use App\Models\ContentPlan;
use App\Models\ContentPlanItem;
use App\Models\Generation;
use App\Models\GenerationOutput;
use App\Models\Hashtag;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SocialPost;
use App\Models\ContentJob;
use App\Models\User;
use App\Models\Worker;
use App\Services\Channel\ChannelPlanService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Kế hoạch nội dung của kênh + lệnh /lap-ke-hoach (a90-fe note/xay-kenh-tiktok/dac-ta-giai-doan-1.txt mục 5.4 - 5.11). */
class ChannelPlanTest extends TestCase
{
    private string $planToken;

    private Worker $planWorker;

    private User $shop;

    private Channel $channel;

    private string $workerToken;

    private string $contentToken;

    protected function setUp(): void
    {
        parent::setUp();
        // Test luồng chung với cả bài viết mẫu chưa làm xong (closeup, this_or_that...): bật hết
        config(['ai90.post_samples_enabled' => ['*']]);

        $this->shop = $this->creator();
        // Lệnh /lap-ke-hoach dùng token worker Điều phối được gắn shop (bỏ token admin, 2026-11-25)
        [$this->planWorker, $this->planToken] = Worker::register('dieu-phoi-'.Str::random(4), Worker::TYPE_DISPATCH);
        $this->planWorker->users()->attach($this->shop->id);
        [$worker, $this->workerToken] = Worker::register('dang-'.Str::random(4), Worker::TYPE_PUBLISH);
        $worker->users()->attach($this->shop->id);
        // Content-worker dựng bài ảnh có chữ (a90-fe note/xay-kenh-tiktok/worker-content.txt)
        [$content, $this->contentToken] = Worker::register('dung-'.Str::random(4), Worker::TYPE_CONTENT);
        $content->users()->attach($this->shop->id);
        $this->channel = $this->channelFor($this->shop, $worker, [
            'persona' => ['age_range' => '18-25'],
            'plan_days' => 2,
            'posts_per_day' => 2,
            'time_slots' => [['start' => '11:00', 'end' => '13:00'], ['start' => '19:00', 'end' => '22:00']],
        ]);
        $this->channel->hashtags()->sync(Hashtag::syncPivot(['giaytet2027', 'tet2027']));
        // Lệnh chỉ dùng chủ đề CÓ SẴN của kênh (worker lập chủ đề / chủ shop tạo)
        foreach ([...array_map(fn ($i) => "Chủ đề slot {$i}", range(0, 9)), 'Mùng 1 đi chúc Tết', 'Đi chơi Tết', '3 ngày Tết', 'Đi chúc Tết'] as $name) {
            $this->channel->topics()->create(['name' => $name, 'source' => 'ai', 'status' => 'active']);
        }
        $this->travelTo(CarbonImmutable::parse('2026-11-20 08:00:00'));
    }

    // ---- Helpers ----

    private function api(string $method, string $uri, array $body = []): TestResponse
    {
        return $this->withToken($this->planToken)->json($method, "/api/v1/channel-plan/{$uri}", $body);
    }

    public function test_plan_token_creates_topics(): void
    {
        // Lệnh /lap-ke-hoach tạo chủ đề theo yêu cầu người dùng (2026-11-24): trùng tên bỏ qua
        $this->channel->topics()->create(['name' => 'Hẹn hò', 'status' => 'paused', 'source' => 'owner']);
        $data = $this->api('POST', "channels/{$this->channel->id}/topics", ['topics' => [
            ['name' => 'Đi sinh nhật', 'note' => 'Tiệc sinh nhật bạn bè'],
            ['name' => 'Phối đồ với cao gót'],
            ['name' => 'Du lịch Tà Xùa'],
            ['name' => 'Hẹn hò'],
        ]])->assertCreated()->json('data');

        $this->assertSame(['Đi sinh nhật', 'Phối đồ với cao gót', 'Du lịch Tà Xùa'], array_column($data['created'], 'name'));
        $this->assertSame(['Hẹn hò'], array_column($data['skipped'], 'name'));
        $topic = $this->channel->topics()->where('name', 'Đi sinh nhật')->firstOrFail();
        $this->assertSame(['active', 'ai', 'Tiệc sinh nhật bạn bè'], [$topic->status, $topic->source, $topic->note]);

        $this->api('POST', "channels/{$this->channel->id}/topics", ['topics' => []])->assertUnprocessable();
    }

    public function test_research_updates_topics_and_hashtags(): void
    {
        $this->channel->topics()->create(['name' => 'Giày Tết', 'note' => 'cũ', 'status' => 'active', 'source' => 'owner']);
        $url = "channels/{$this->channel->id}/research";
        $data = $this->api('PUT', $url, [
            'topics' => [
                ['name' => 'Dép quai ngang', 'note' => 'Đi chơi'],
                ['name' => 'Giày Tết', 'note' => 'máy ghi đè'],
                ['name' => 'Đi chơi Tết', 'status' => 'paused'],
                ['name' => 'Không có', 'status' => 'paused'],
            ],
            'hashtags_add' => ['depquaingang', '#Tet2027'],
            'hashtags_remove' => ['giaytet2027', 'khongco'],
        ])->assertOk()->json('data');

        $this->assertSame(['Dép quai ngang'], $data['created']);
        $this->assertSame(['Đi chơi Tết'], $data['updated']);
        $this->assertSame(['Giày Tết', 'Không có'], array_column($data['skipped'], 'name'));
        $this->assertSame([['depquaingang'], ['giaytet2027']], [$data['hashtags_added'], $data['hashtags_removed']]);
        $this->assertSame(['tet2027', 'depquaingang'], $this->channel->hashtags()->pluck('name')->all());
        $this->assertSame(['cũ', 'active'], array_values($this->channel->topics()->where('name', 'Giày Tết')->first()->only(['note', 'status'])));
        $this->assertSame('paused', $this->channel->topics()->where('name', 'Đi chơi Tết')->value('status'));

        // Không gửi note thì giữ ghi chú cũ; không gửi status thì không bật lại chủ đề đã tắt
        $this->api('PUT', $url, ['topics' => [['name' => 'Dép quai ngang', 'status' => 'paused']]])->assertOk();
        $this->assertSame(['Đi chơi', 'paused'], array_values($this->channel->topics()->where('name', 'Dép quai ngang')->first()->only(['note', 'status'])));

        $this->api('PUT', $url, ['topics' => [['name' => 'Dép quai ngang', 'note' => 'Đi biển']]])->assertOk();
        $this->assertSame(['Đi biển', 'paused'], array_values($this->channel->topics()->where('name', 'Dép quai ngang')->first()->only(['note', 'status'])));

        // Worker không được gắn shop này
        $this->planWorker->users()->detach();
        $this->api('PUT', $url, ['hashtags_add' => ['abc']])->assertNotFound();
    }

    /** $count ảnh sản phẩm xong của shop: refs. */
    private function images(int $count, string $kind = Generation::KIND_CREATIVE): array
    {
        $response = $this->generate($this->shop, $this->publishedCreative($this->creator()), $count)->assertStatus(202);
        $this->runWorker(array_fill(0, $count, null));
        $generation = Generation::query()->with('outputs')->findOrFail($response->json('data.id'));
        $generation->update(['kind' => $kind, 'channel_id' => $this->channel->id]);
        // Ảnh tạo xong qua API của shop (không dùng actingAs cho API lệnh)
        $this->app['auth']->forgetGuards();

        return $generation->outputs->map(fn (GenerationOutput $o) => ChannelPlanService::ref($generation->id, $o->id))->all();
    }

    private function approveSetup(): void
    {
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [
            ['sample_key' => 'closeup', 'percent' => 60, 'reason' => 'bán hàng'],
            ['sample_key' => 'this_or_that', 'percent' => 40],
        ]])->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
    }

    private function context(): array
    {
        return $this->api('GET', "channels/{$this->channel->id}/context")->assertOk()->json('data');
    }

    private function item(int $slot, array $refs, array $extra = []): array
    {
        return array_merge([
            'slot_index' => $slot,
            'sample_key' => 'closeup',
            // Mọi bài cần chủ đề; mỗi slot 1 chủ đề để không vướng luật lặp 14 ngày
            'topic' => ['name' => "Chủ đề slot {$slot}"],
            'hook' => 'Đập hộp đôi sandal đi chúc Tết',
            'images' => [['ref' => $refs[0], 'text' => 'Đập hộp đi chúc Tết 🧧'], ['ref' => $refs[1]]],
            'title' => 'Đập hộp sandal trắng',
            'content' => '',
            'hashtags' => ['#GiàyTết2027', 'ngoaikho', 'ootd', 'SaleTet2027'],
        ], $extra);
    }

    // ---- Token ----

    public function test_only_dispatch_worker_of_the_shop_can_use_plan_api(): void
    {
        $url = "/api/v1/channel-plan/channels/{$this->channel->id}/context";
        // Token đăng nhập người dùng / token admin cũ (channel-plan) / worker loại khác: không dùng được
        $this->withToken($this->shop->createToken('api', ['*'])->plainTextToken)->getJson($url)->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->app['auth']->forgetGuards();
        $this->withToken($admin->createToken('plan:old', ['channel-plan'])->plainTextToken)->getJson($url)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->workerToken)->getJson($url)->assertForbidden();

        // Worker điều phối của shop khác: không thấy kênh / bài / sản phẩm của shop này
        $other = $this->creator();
        [$otherWorker, $otherToken] = Worker::register('dieu-phoi-khac', Worker::TYPE_DISPATCH);
        $otherWorker->users()->attach($other->id);
        $this->withToken($otherToken)->getJson($url)->assertNotFound();
        $this->withToken($otherToken)->getJson("/api/v1/channel-plan/channels/{$this->channel->id}/products")->assertNotFound();
        $this->withToken($otherToken)->getJson("/api/v1/channel-plan/shops/{$this->shop->id}/products/untagged")->assertNotFound();

        // Worker điều phối bị tắt: không dùng được; token worker không phải token đăng nhập
        $this->api('GET', "channels/{$this->channel->id}/context")->assertOk();
        $this->withToken($this->planToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->planWorker->update(['is_active' => false]);
        $this->api('GET', "channels/{$this->channel->id}/context")->assertForbidden();
    }

    // ---- Context, tuyến, template ----

    public function test_context_reports_missing_then_holds_slots(): void
    {
        $context = $this->context();
        $this->assertSame(['lineup'], $context['missing']);
        $this->assertNull($context['plan'], 'Thiếu tuyến: chưa giữ slot');

        $this->approveSetup();
        $context = $this->context();
        $this->assertSame([], $context['missing']);
        $plan = $context['plan'];
        $this->assertSame('2026-11-20', $plan['start_date']);
        $this->assertCount(4, $plan['slots'], '2 ngày x 2 bài');
        foreach ($plan['slots'] as $slot) {
            $time = CarbonImmutable::parse($slot['at'])->format('H:i');
            $this->assertTrue(($time >= '11:00' && $time <= '13:00') || ($time >= '19:00' && $time <= '22:00'), "Slot {$time} nằm trong khung giờ");
        }
        $this->assertSame($plan['id'], $this->context()['plan']['id'], 'Gọi lại dùng lại kỳ đang giữ slot');
        $this->assertContains('closeup', array_column($context['post_samples'], 'key'));
        $this->assertNotContains('top_n', array_column($context['post_samples'], 'key'), 'Chỉ gửi đủ chi tiết bài viết mẫu của tuyến');
    }

    public function test_lineup_normalized_and_auto_approve_switches(): void
    {
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [
            ['sample_key' => 'closeup', 'percent' => 1],
            ['sample_key' => 'top_n', 'percent' => 1],
            ['sample_key' => 'khong_co', 'percent' => 5],
            ['sample_key' => 'top_n', 'percent' => 9],
        ]])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.items', [
                ['sample_key' => 'closeup', 'percent' => 50, 'reason' => null],
                ['sample_key' => 'top_n', 'percent' => 50, 'reason' => null],
            ]);

        $this->channel->update(['auto_approve_lineup' => true, 'auto_approve_templates' => true]);
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'pov', 'percent' => 100]]])
            ->assertJsonPath('data.status', 'approved');
        // Bỏ template chữ 2026-12-03: lệnh không còn API lưu template
        $this->api('POST', "channels/{$this->channel->id}/text-templates", ['templates' => []])->assertNotFound();

        $this->api('PUT', "channels/{$this->channel->id}/persona", ['persona' => ['tone' => 'xưng shop', 'x' => 'bỏ']])
            ->assertOk()->assertJsonPath('data.persona', ['tone' => 'xưng shop']);
    }

    // ---- Nhận bài, duyệt, chèn chữ, đăng ----

    public function test_submit_validates_items_then_approve_creates_posts_and_overlay_flow(): void
    {
        $refs = $this->images(4);
        $outfits = $this->images(1, Generation::KIND_OUTFIT);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];

        $result = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $this->item(0, $refs),
            // Trùng y hệt bài 0
            $this->item(1, $refs),
            // Không thuộc tuyến
            $this->item(2, $refs, ['sample_key' => 'top_n']),
            // Ảnh phối đồ ở slide cần ảnh sản phẩm + chữ ở slide giữa không được phép
            $this->item(3, $refs, ['hook' => 'Hook khác', 'images' => [['ref' => $outfits[0]], ['ref' => $refs[2], 'text' => 'x'], ['ref' => $refs[3]]]]),
            // Slot không có
            $this->item(99, $refs),
        ]])->assertOk()->json('data');

        $this->assertSame([0], $result['accepted']);
        $this->assertSame([1, 2, 3, 99], array_column($result['rejected'], 'slot_index'));
        $this->assertStringContainsString('Trùng', $result['rejected'][0]['errors'][0]);
        $this->assertSame('draft', $result['plan']['status']);

        // Gửi bổ sung slot 1 với hook khác: được nhận
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$this->item(1, $refs, ['hook' => 'Mở hộp quà Tết'])]])
            ->assertOk()->assertJsonPath('data.accepted', [1]);

        // Chủ shop duyệt
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $posts = SocialPost::query()->where('channel_id', $this->channel->id)->orderBy('scheduled_at')->get();
        $this->assertCount(2, $posts);
        $post = $posts[0];
        $this->assertSame(SocialPostStatus::Generating, $post->status, 'Chờ content-worker dựng');
        $this->assertSame('closeup', $post->sample_key);
        $this->assertSame(['giaytet2027', 'ngoaikho'], $post->hashtags, 'Giữ hashtag ngoài kho, bỏ hashtag chung / bán hàng');
        $this->assertSame(SocialPost::SOURCE_PLAN, $post->source);

        // Worker đăng bài KHÔNG còn chèn chữ; content-worker nhận nguyên liệu (bài chưa tới giờ vẫn nhận)
        $this->withToken($this->workerToken)->getJson('/api/v1/worker-jobs')->assertNoContent();
        $job = $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->assertOk()
            ->assertJsonPath('data.request.post_id', $post->id)
            ->assertJsonPath('data.request.sample_key', 'closeup')
            ->assertJsonPath('data.request.cover_collage', false)
            ->assertJsonPath('data.request.images.0.text', 'Đập hộp đi chúc Tết 🧧')
            ->assertJsonPath('data.request.images.0.kind', 'product')
            ->assertJsonMissingPath('data.request.images.0.text_template') // bỏ template chữ 2026-12-03
            ->json('data');
        $n = count($job['request']['images']);
        // Thiếu ảnh / lệch cỡ: từ chối
        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$job['id']}", [
            'status' => 'completed', 'files' => [UploadedFile::fake()->image('a.jpg', 32, 32)],
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('code', 'CONTENT_FILES_COUNT');
        $bad = array_map(fn ($i) => UploadedFile::fake()->image("b{$i}.jpg", 32, $i ? 40 : 32), range(0, $n - 1));
        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed', 'files' => $bad],
            ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('code', 'CONTENT_SIZE_MISMATCH');
        $files = array_map(fn ($i) => UploadedFile::fake()->image("c{$i}.jpg", 32, 32), range(0, $n - 1));
        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed', 'files' => $files],
            ['Accept' => 'application/json'])->assertOk();
        $post->refresh();
        $this->assertSame(SocialPostStatus::Queued, $post->status);
        $overlayPath = $post->images()->orderBy('position')->first()->overlay_path;
        $this->assertNotNull($overlayPath);
        $this->assertSame($n, $post->images()->whereNotNull('overlay_path')->count(), 'Mọi slide dùng ảnh worker dựng');

        // Bài thứ 2 cũng có chữ -> job tiếp theo, lỗi -> chờ xử lý
        $job2 = $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$job2['id']}", [
            'status' => 'failed', 'error_code' => 'FONT_MISSING', 'error_message' => 'thiếu font',
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(SocialPostStatus::PendingReview, $posts[1]->fresh()->status);
        $this->assertSame('CONTENT_FAILED', $posts[1]->fresh()->last_error['code']);

        $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->assertNoContent();
        $this->withToken($this->workerToken)->getJson('/api/v1/worker-jobs')->assertNoContent();
        $this->travelTo($post->scheduled_at->addMinute());
        $this->withToken($this->workerToken)->getJson('/api/v1/worker-jobs')->assertOk()
            ->assertJsonPath('data.type', 'publish')->assertJsonPath('data.request.type', 'photo')
            ->assertJsonPath('data.request.post_id', $post->id)
            ->assertJsonPath('data.request.images.0', "https://media.test/{$overlayPath}");
    }

    public function test_owner_edits_hook_only_and_redoes_draft_item(): void
    {
        $refs = $this->images(2);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $this->item(0, $refs), $this->item(1, $refs, ['hook' => 'Hook 1']),
        ]])->assertOk()->assertJsonPath('data.accepted', [0, 1]);
        $item = ContentPlanItem::query()->where('plan_id', $planId)->where('slot_index', 0)->firstOrFail();
        $base = "/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/items/{$item->id}";

        // Nút Sửa: chỉ gửi hook + tiêu đề -> ảnh, chữ trên ảnh, chủ đề, hashtag giữ nguyên
        $this->actingAs($this->shop)->putJson($base, ['hook' => 'Hook mới cho bài 0', 'title' => 'Tiêu đề mới'])->assertOk()
            ->assertJsonPath('data.hook', 'Hook mới cho bài 0')
            ->assertJsonPath('data.title', 'Tiêu đề mới')
            ->assertJsonPath('data.images.0.text', 'Đập hộp đi chúc Tết 🧧')
            ->assertJsonPath('data.topic', 'Chủ đề slot 0')
            ->assertJsonPath('data.hashtags', ['giaytet2027', 'ngoaikho'])
            ->assertJsonPath('data.hook_from_title', false);
        // Trùng y hệt bài 1 (cùng ảnh + hook) -> 422
        $this->putJson($base, ['hook' => 'Hook 1'])->assertUnprocessable();

        // Nút Làm lại: chưa gắn worker điều phối -> chỉ đánh dấu (tạm gỡ worker điều phối của lệnh)
        $this->planWorker->users()->detach($this->shop->id);
        $this->postJson("{$base}/redo")->assertOk()->assertJsonPath('data.redo_queued', false);
        $this->assertNotNull($item->fresh()->redo_requested_at);
        $this->deleteJson("{$base}/redo")->assertOk()->assertJsonPath('data.redo_requested_at', null);
        $this->planWorker->users()->attach($this->shop->id);
        $this->postJson("{$base}/redo")->assertOk()->assertJsonPath('data.redo_queued', true);
        $this->assertTrue(\App\Models\PlanJob::query()->where('channel_id', $this->channel->id)->latest('id')->firstOrFail()->payload['redo']);
        $this->app['auth']->forgetGuards();

        // Lệnh làm lại: context có bài, gửi bài mới -> bài thay nội dung, xoá cờ
        $requests = $this->api('GET', "channels/{$this->channel->id}/context?redo_only=1")->assertOk()->json('data.item_redo_requests');
        $this->assertSame([$item->id], array_column($requests, 'item_id'));
        $this->assertSame('Hook mới cho bài 0', $requests[0]['hook']);
        $this->api('POST', "plan-items/{$item->id}/redo", $this->item(0, $refs, ['hook' => 'Hook làm lại', 'topic_id' => null, 'topic' => null]))
            ->assertOk()->assertJsonPath('data.hook', 'Hook làm lại');
        $item->refresh();
        $this->assertNull($item->redo_requested_at);
        $this->assertNull($item->topic_id, 'Lệnh làm lại không gửi chủ đề = bài không chủ đề');
        $this->assertSame([], $this->api('GET', "channels/{$this->channel->id}/context?redo_only=1")->json('data.item_redo_requests'));

        // Nút "AI viết lại cả kỳ": đánh dấu mọi bài chưa duyệt, bỏ đánh dấu được
        $planUrl = "/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/redo";
        $this->actingAs($this->shop)->postJson($planUrl)->assertOk()->assertJsonPath('data.items', 2)->assertJsonPath('data.redo_queued', true);
        $this->app['auth']->forgetGuards();
        $this->assertCount(2, $this->api('GET', "channels/{$this->channel->id}/context?redo_only=1")->assertOk()->json('data.item_redo_requests'));
        $this->actingAs($this->shop)->deleteJson($planUrl)->assertOk()->assertJsonPath('data.redo_queued', false);
        $this->assertSame(0, ContentPlanItem::query()->where('plan_id', $planId)->whereNotNull('redo_requested_at')->count());

        // Kỳ đã duyệt: không làm lại / không sửa được nữa
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $this->postJson("{$base}/redo")->assertStatus(409);
        $this->postJson($planUrl)->assertStatus(409);
        $this->app['auth']->forgetGuards();
        $this->api('POST', "plan-items/{$item->id}/redo", $this->item(0, $refs, ['hook' => 'Hook nữa']))->assertStatus(409);
    }

    public function test_fill_after_raising_posts_per_day_finds_free_times_or_says_no_room(): void
    {
        // Người dùng 2026-11-25: tăng số bài / ngày (15 -> 20) rồi "Tạo bổ sung" bị báo "đã qua giờ đăng" dù còn khung giờ
        $refs = $this->images(2);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $this->item(0, $refs), $this->item(1, $refs, ['hook' => 'Hook 1']),
            $this->item(2, $refs, ['hook' => 'Hook 2']), $this->item(3, $refs, ['hook' => 'Hook 3']),
        ]])->assertOk()->assertJsonPath('data.accepted', [0, 1, 2, 3]);
        $plan = ContentPlan::query()->findOrFail($planId);
        $service = app(ChannelPlanService::class);

        // 2 -> 8 bài / ngày: thêm 6 bài mỗi ngày, mọi bài trong khung giờ và cách nhau >= MIN_GAP_MINUTES
        $this->channel->update(['posts_per_day' => 8]);
        $missing = $service->missingSlots($plan);
        $this->assertCount(12, $missing);
        $all = collect([...$plan->slots, ...$missing])->map(fn ($s) => CarbonImmutable::parse($s['at']))
            ->groupBy(fn ($at) => $at->toDateString());
        foreach ($all as $times) {
            $sorted = $times->sort()->values();
            for ($i = 1; $i < $sorted->count(); $i++) {
                $this->assertGreaterThanOrEqual(ChannelPlanService::MIN_GAP_MINUTES, $sorted[$i - 1]->diffInMinutes($sorted[$i]));
            }
            foreach ($sorted as $at) {
                $hm = $at->format('H:i');
                $this->assertTrue(($hm >= '11:00' && $hm <= '13:00') || ($hm >= '19:00' && $hm <= '22:00'), "{$hm} trong khung giờ");
            }
        }

        // Khung giờ chỉ 1 phút: không còn chỗ -> báo đúng lý do, không phải "đã qua giờ đăng"
        $this->channel->update(['posts_per_day' => 20, 'time_slots' => [['start' => '23:00', 'end' => '23:01']]]);
        $this->assertStringContainsString('Khung giờ đăng không còn chỗ', $service->fillBlockedReason($plan->fresh()));
    }

    public function test_cancel_plan_while_redo_job_queued(): void
    {
        // Lỗi production 2026-11-25: việc làm lại (plan_id null) đang chờ -> huỷ kỳ bị 500 (MySQL 1292 khi so 'null' với số)
        $refs = $this->images(2);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$this->item(0, $refs)]])->assertOk();
        $job = fn (?int $plan, bool $redo) => \App\Models\PlanJob::query()->create(['user_id' => $this->shop->id,
            'channel_id' => $this->channel->id, 'status' => 'queued', 'payload' => ['note' => null, 'plan_id' => $plan, 'redo' => $redo]]);
        $redo = $job(null, true);
        $fill = $job($planId, false);
        $base = "/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}";

        $this->actingAs($this->shop)->postJson("{$base}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('superseded', $fill->fresh()->status, 'Việc bổ sung của kỳ bị huỷ theo');
        // Kênh không còn bài nào chờ làm lại -> việc làm lại đang chờ cũng bị huỷ (không hiện "Đang chờ worker nhận việc")
        $this->assertSame('superseded', $redo->fresh()->status);

        // Việc làm lại kẹt từ trước (kỳ đã huỷ trước bản sửa): mở tab Kế hoạch là tự dọn
        $stale = $job(null, true);
        $this->getJson("/api/v1/creator/channels/{$this->channel->id}/plan-job")->assertOk()->assertJsonPath('data.job.status', 'superseded');
        $this->assertSame('superseded', $stale->fresh()->status);

        // Còn bài đăng chờ làm lại thì việc làm lại giữ nguyên
        $kept = $job(null, true);
        SocialPost::query()->create(['user_id' => $this->shop->id, 'worker_id' => $this->channel->worker_id, 'channel_id' => $this->channel->id,
            'type' => 'photo', 'source' => SocialPost::SOURCE_EXISTING, 'idempotency_key' => (string) Str::uuid(), 'platforms' => ['tiktok'],
            'status' => SocialPostStatus::PendingReview, 'scheduled_at' => now()->addDay(), 'redo_requested_at' => now()]);
        $this->getJson("/api/v1/creator/channels/{$this->channel->id}/plan-job")->assertOk();
        $this->assertSame('queued', $kept->fresh()->status);
    }

    public function test_fill_missing_slots_of_approved_plan(): void
    {
        $refs = $this->images(2);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $this->item(0, $refs), $this->item(1, $refs, ['hook' => 'Hook 1']),
        ]])->assertOk();
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $plans = $this->actingAs($this->shop)->getJson("/api/v1/creator/channels/{$this->channel->id}/plans")->assertOk()->json('data');
        $this->assertSame(2, $plans[0]['missing_slots']);
        // Chủ shop huỷ 1 bài -> slot đó cũng thiếu
        $cancelId = ContentPlanItem::query()->where('plan_id', $planId)->where('slot_index', 1)->value('id');
        $cancelPost = ContentPlanItem::query()->find($cancelId)->social_post_id;
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/items/{$cancelId}/cancel")
            ->assertOk()->assertJsonPath('data.deleted', true);
        // Nút X xoá hẳn bài khỏi kỳ + bài đăng của nó
        $this->assertNull(ContentPlanItem::query()->find($cancelId));
        $this->assertNull(SocialPost::query()->find($cancelPost));
        $this->app['auth']->forgetGuards();

        // Context chế độ bổ sung: chỉ slot thiếu + bài đang có của kỳ, không tạo kỳ preparing
        $fill = $this->api('GET', "channels/{$this->channel->id}/context?fill_plan={$planId}")->assertOk()->json('data.plan');
        $this->assertTrue($fill['fill']);
        $this->assertSame('approved', $fill['status']);
        $this->assertSame([1, 2, 3], array_column($fill['slots'], 'index'));
        $this->assertSame([0], array_column($fill['items'], 'slot_index'));
        $this->assertSame(0, ContentPlan::query()->where('status', ContentPlan::PREPARING)->count());

        $res = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $this->item(0, $refs, ['hook' => 'Hook 0b']),
            $this->item(1, $refs, ['hook' => 'Hook bổ sung 1']),
            $this->item(2, $refs, ['hook' => 'Hook bổ sung 2']),
        ]])->assertOk()->json('data');
        $this->assertSame([1, 2], $res['accepted']);
        $this->assertSame('approved', $res['plan']['status']);
        $this->assertStringContainsString('đã có bài', implode(' ', $res['rejected'][0]['errors']));
        // Kỳ đã duyệt: bài bổ sung thành bài đăng ngay; dòng cũ đã huỷ của slot 1 được thay
        $items = ContentPlanItem::query()->where('plan_id', $planId)->orderBy('slot_index')->get();
        $this->assertSame([0, 1, 2], $items->pluck('slot_index')->all());
        $this->assertSame(['posted', 'posted', 'posted'], $items->pluck('status')->all());
        $this->assertSame(3, SocialPost::query()->where('channel_id', $this->channel->id)->count());

        // Chủ shop sửa cấu hình 2 -> 3 bài / ngày: mỗi ngày của kỳ thiếu thêm 1 giờ đăng mới (trong khung giờ, cách bài khác)
        $this->channel->update(['posts_per_day' => 3]);
        $missing = $this->actingAs($this->shop)->getJson("/api/v1/creator/channels/{$this->channel->id}/plans")->json('data.0.missing_slots');
        $this->assertSame(3, $missing); // slot 3 cũ + 2 giờ mới
        $this->app['auth']->forgetGuards();
        $fill2 = $this->api('GET', "channels/{$this->channel->id}/context?fill_plan={$planId}")->assertOk()->json('data.plan');
        $this->assertCount(3, $fill2['slots']);
        $new = collect($fill2['slots'])->where('index', '>', 3)->values();
        $this->assertCount(2, $new);
        $res2 = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $this->item($new[0]['index'], $refs, ['hook' => 'Hook giờ mới', 'topic' => ['name' => 'Đi chơi Tết']]),
        ]])->assertOk()->json('data');
        $this->assertSame([$new[0]['index']], $res2['accepted']);
        $this->channel->update(['posts_per_day' => 2]);

        // Slot đã qua giờ không bổ sung được
        $this->travelTo(CarbonImmutable::parse($fill['slots'][2]['at'])->addMinute());
        $late = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$this->item(3, $refs, ['hook' => 'Trễ'])]])
            ->assertOk()->json('data.rejected');
        $this->assertStringContainsString('qua giờ', implode(' ', $late[0]['errors']));
    }

    public function test_dispatcher_of_shop_takes_content_job_pinned_to_old_worker(): void
    {
        // Việc dựng gắn worker "Dựng nội dung" cũ (máy đã tắt): worker điều phối của shop vẫn nhận, việc chuyển sang nó
        $refs = $this->images(2);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$this->item(0, $refs)]])->assertOk();
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $job = ContentJob::query()->firstOrFail();
        [$dispatcher, $token] = Worker::register('dieu-phoi-'.Str::random(4), Worker::TYPE_DISPATCH);
        $dispatcher->users()->attach($this->shop->id);
        $this->assertNotSame($dispatcher->id, $job->worker_id);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/worker-jobs?types=content')->assertOk()
            ->assertJsonPath('data.id', $job->id)->assertJsonPath('data.type', 'content');
        $this->assertSame($dispatcher->id, $job->fresh()->worker_id);
        // Worker cũ không gửi kết quả được nữa
        $this->app['auth']->forgetGuards();
        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$job->id}", [
            'status' => 'completed', 'files' => [UploadedFile::fake()->image('o.jpg', 8, 8), UploadedFile::fake()->image('p.jpg', 8, 8)],
        ], ['Accept' => 'application/json'])->assertStatus(409);
    }

    public function test_redo_button_queues_plan_job_for_dispatcher(): void
    {
        $refs = $this->images(2);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $this->item(0, $refs), $this->item(1, $refs, ['hook' => 'Hook 1']),
        ]])->assertOk();
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        [$a, $b] = SocialPost::query()->where('channel_id', $this->channel->id)->orderBy('id')->pluck('id')->all();

        // Chưa gắn worker điều phối: chỉ đánh dấu, không tạo việc (tạm gỡ worker điều phối của lệnh)
        $this->planWorker->users()->detach($this->shop->id);
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channel-posts/{$a}/redo")->assertOk();
        $this->assertSame(0, \App\Models\PlanJob::query()->count());
        $this->actingAs($this->shop)->deleteJson("/api/v1/creator/channel-posts/{$a}/redo")->assertOk();

        $this->planWorker->users()->attach($this->shop->id);
        $token = $this->planToken;
        // Bấm "Làm lại" 2 bài liền: 1 việc làm lại (việc đang chờ dùng chung)
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channel-posts/{$a}/redo")->assertOk();
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channel-posts/{$b}/redo")->assertOk();
        $this->assertSame(1, \App\Models\PlanJob::query()->count());
        $this->actingAs($this->shop)->getJson("/api/v1/creator/channels/{$this->channel->id}/plan-job")
            ->assertJsonPath('data.job.redo', true)->assertJsonPath('data.job.status', 'queued');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/worker-jobs?types=plan')->assertOk()
            ->assertJsonPath('data.type', 'plan')->assertJsonPath('data.request.redo', true);
        // Context chế độ làm lại: không giữ slot kỳ mới, có 2 bài cần làm lại
        $this->app['auth']->forgetGuards();
        $context = $this->api('GET', "channels/{$this->channel->id}/context?redo_only=1")->assertOk()->json('data');
        $this->assertNull($context['plan']);
        $this->assertCount(2, $context['redo_requests']);
        $this->assertSame(0, ContentPlan::query()->where('status', ContentPlan::PREPARING)->count());
    }

    public function test_edit_overlay_text_supersedes_old_job(): void
    {
        $refs = $this->images(2);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$this->item(0, $refs)]])->assertOk();
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $post = SocialPost::query()->where('channel_id', $this->channel->id)->firstOrFail();

        $old = $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->json('data');
        $imageId = $old['request']['images'][0]['image_id'];
        $this->actingAs($this->shop)->putJson("/api/v1/creator/channel-posts/{$post->id}/overlays", [
            'overlays' => [['image_id' => $imageId, 'text' => 'Chữ mới']],
        ])->assertOk()->assertJsonPath('data.images.0.overlay_text', 'Chữ mới');

        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$old['id']}", [
            'status' => 'completed', 'files' => [UploadedFile::fake()->image('o.jpg', 8, 8), UploadedFile::fake()->image('p.jpg', 8, 8)],
        ], ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('code', 'JOB_NOT_ASSIGNED');
        $this->assertSame(ContentJob::SUPERSEDED, ContentJob::query()->find($old['id'])->status);
        $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')
            ->assertJsonPath('data.request.images.0.text', 'Chữ mới');
    }

    public function test_redo_request_then_command_redo_and_cancel_plan(): void
    {
        $refs = $this->images(4);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $this->item(0, $refs, ['images' => [['ref' => $refs[0]], ['ref' => $refs[1]]]]),
        ]])->assertOk();
        $this->channel->update(['auto_approve_plan' => true]);
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $this->item(1, $refs, ['hook' => 'Hook 2', 'images' => [['ref' => $refs[2]], ['ref' => $refs[3]]]]),
        ]])->assertOk()->assertJsonPath('data.plan.status', 'approved');
        $post = SocialPost::query()->where('channel_id', $this->channel->id)->orderBy('scheduled_at')->firstOrFail();
        $this->assertSame(SocialPostStatus::Queued, $post->status, 'Không có chữ: vào hàng chờ đăng ngay');

        $this->actingAs($this->shop)->postJson("/api/v1/creator/channel-posts/{$post->id}/redo")->assertOk();
        $this->assertSame(SocialPostStatus::PendingReview, $post->fresh()->status, 'Chờ làm lại: worker không nhận');
        $this->app['auth']->forgetGuards();
        $context = $this->context();
        $this->assertSame($post->id, $context['redo_requests'][0]['post_id']);
        $lastPost = SocialPost::query()->where('channel_id', $this->channel->id)->max('scheduled_at');
        $this->assertSame(CarbonImmutable::parse($lastPost)->addDay()->toDateString(), $context['plan']['start_date'], 'Kỳ tiếp theo bắt đầu sau ngày cuối có bài');

        $this->api('POST', "posts/{$post->id}/redo", [
            'sample_key' => 'this_or_that', 'topic' => ['name' => 'Mùng 1 đi chúc Tết'], 'hook' => 'Mùng 1 chọn A hay B?',
            'images' => [['ref' => $refs[1], 'text' => 'A hay B?'], ['ref' => $refs[0]]],
            'title' => 'A hay B', 'hashtags' => ['tet2027'],
        ])->assertOk();
        $post->refresh();
        $this->assertNull($post->redo_requested_at);
        $this->assertSame('this_or_that', $post->sample_key);
        $this->assertSame(SocialPostStatus::Generating, $post->status, 'Có chữ: chờ chèn lại');

        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(0, SocialPost::query()->where('channel_id', $this->channel->id)->count());
    }

    public function test_rewrite_content_redo_keeps_images_and_only_changes_text(): void
    {
        // "Viết lại bằng AI" (2026-11-25): tạo việc cho lệnh lập kế hoạch, chế độ content = chỉ viết lại chữ, giữ ảnh
        $refs = $this->images(2);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];
        $this->channel->update(['auto_approve_plan' => true]);
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $this->item(0, $refs, ['images' => [['ref' => $refs[0]], ['ref' => $refs[1]]]]),
        ]])->assertOk();
        $post = SocialPost::query()->where('channel_id', $this->channel->id)->firstOrFail();
        $imagesBefore = $post->images()->orderBy('position')->pluck('output_id')->all();
        $this->assertSame(SocialPostStatus::Queued, $post->status);

        $this->actingAs($this->shop)->postJson("/api/v1/creator/channel-posts/{$post->id}/redo", ['mode' => 'other'])->assertStatus(422);
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channel-posts/{$post->id}/redo", ['mode' => 'content'])
            ->assertOk()->assertJsonPath('data.redo_mode', 'content');
        $this->assertSame(SocialPostStatus::PendingReview, $post->fresh()->status, 'Chờ viết lại: worker không nhận');
        $this->app['auth']->forgetGuards();
        $request = $this->context()['redo_requests'][0];
        $this->assertSame(['content', false], [$request['mode'], $request['hook_fixed']]);
        $this->assertArrayHasKey('content', $request);

        // Lệnh gửi chữ mới: bỏ qua mọi trường ảnh / dạng bài, ảnh giữ nguyên
        $this->api('POST', "posts/{$post->id}/redo", ['hook' => '', 'title' => 'Tiêu đề mới'])->assertStatus(422);
        $this->api('POST', "posts/{$post->id}/redo", [
            'sample_key' => 'this_or_that', 'images' => [['ref' => $refs[1]]],
            'hook' => 'Hook viết lại', 'title' => 'Tiêu đề viết lại', 'content' => 'Caption mới', 'hashtags' => ['tet2027'],
        ])->assertOk();
        $post->refresh();
        $this->assertSame(['Hook viết lại', 'Tiêu đề viết lại', 'Caption mới'], [$post->hook, $post->title, $post->content]);
        $this->assertSame('closeup', $post->sample_key, 'Dạng bài giữ nguyên');
        $this->assertSame($imagesBefore, $post->images()->orderBy('position')->pluck('output_id')->all(), 'Ảnh giữ nguyên');
        $this->assertNull($post->redo_requested_at);
        $this->assertNull($post->redo_mode);
        $this->assertSame(SocialPostStatus::Queued, $post->status, 'Không có chữ trên ảnh: về hàng chờ đăng');
        $this->assertSame('Hook viết lại', ContentPlanItem::query()->whereKey($post->plan_item_id)->value('hook'));

        // Chủ shop sửa tay ở trang bài đăng (tiêu đề / caption / hashtag / thứ tự ảnh / chữ trên ảnh) -> bài trong kỳ đổi theo
        $images = $post->images()->orderBy('position')->get();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->shop)->postJson("/api/v1/social/posts/{$post->id}/publish", [
            'channel_id' => $this->channel->id, 'type' => 'photo', 'platforms' => ['tiktok'],
            'title' => 'Tiêu đề chủ shop sửa', 'content' => 'Caption chủ shop sửa', 'hashtags' => ['tet2027'],
            'scheduled_at' => $post->scheduled_at->toIso8601String(),
            'images' => $images->reverse()->map(fn ($i) => ['generation_id' => $i->generation_id, 'output_id' => $i->output_id])->values()->all(),
        ])->assertOk();
        $item = ContentPlanItem::query()->findOrFail($post->plan_item_id);
        $this->assertSame(['Tiêu đề chủ shop sửa', 'Caption chủ shop sửa', ['tet2027']], [$item->title, $item->content, $item->hashtags]);
        $this->assertSame($images->reverse()->pluck('output_id')->values()->all(), array_column($item->images, 'output_id'), 'Thứ tự ảnh theo bài');
        $first = $post->images()->orderBy('position')->firstOrFail();
        $this->actingAs($this->shop)->putJson("/api/v1/creator/channel-posts/{$post->id}/overlays", [
            'overlays' => [['image_id' => $first->id, 'text' => 'Chữ chủ shop sửa']],
        ])->assertOk();
        $this->assertSame('Chữ chủ shop sửa', ContentPlanItem::query()->findOrFail($post->plan_item_id)->images[0]['text']);

        // Bỏ yêu cầu: xoá cả kiểu làm lại
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channel-posts/{$post->id}/redo", ['mode' => 'content'])->assertOk();
        $this->actingAs($this->shop)->deleteJson("/api/v1/creator/channel-posts/{$post->id}/redo")->assertOk();
        $this->assertNull($post->fresh()->redo_mode);

        // Bài cũ chưa thuộc kênh: gửi kèm kênh đang chọn -> bài thuộc kênh đó (worker của kênh), rồi mới chờ viết lại
        $manual = SocialPost::query()->create(['user_id' => $this->shop->id, 'type' => 'photo', 'status' => SocialPostStatus::PendingReview,
            'source' => SocialPost::SOURCE_EXISTING, 'title' => 'Bài tay', 'content' => '', 'idempotency_key' => (string) Str::uuid()]);
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channel-posts/{$manual->id}/redo", ['mode' => 'content'])
            ->assertStatus(409)->assertJsonPath('code', 'POST_NO_CHANNEL');
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channel-posts/{$manual->id}/redo", ['mode' => 'content', 'channel_id' => $this->channel->id])
            ->assertOk()->assertJsonPath('data.redo_mode', 'content');
        $manual->refresh();
        $this->assertSame([$this->channel->id, SocialPostStatus::PendingReview], [$manual->channel_id, $manual->status]);
        $this->app['auth']->forgetGuards();
        $this->api('POST', "posts/{$manual->id}/redo", ['hook' => 'Hook tay', 'title' => 'Tiêu đề AI', 'content' => 'Caption AI', 'hashtags' => []])->assertOk();
        $this->assertSame(['Tiêu đề AI', SocialPostStatus::PendingReview], [$manual->fresh()->title, $manual->fresh()->status], 'Bài chưa gửi: vẫn chờ gửi, không tự đăng');
    }

    public function test_lookbook_creates_outfit_batch_and_post_waits_for_images(): void
    {
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'lookbook', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        $planId = $this->context()['plan']['id'];
        $lookbook = ['slot_index' => 0, 'sample_key' => 'lookbook', 'topic' => ['name' => 'Đi chơi Tết'], 'hook' => '5 outfit đi chơi Tết',
            'outfit' => ['count' => 5, 'tags' => ['Đi chơi', 'tet', 'tet']],
            'title' => 'Bạn chọn outfit số mấy?', 'hashtags' => ['tet2027']];

        // Chưa gắn worker phối đồ / số ảnh sai: từ chối
        $rejected = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            $lookbook, [...$lookbook, 'slot_index' => 1, 'hook' => 'khác', 'outfit' => ['count' => 20]],
            [...$lookbook, 'slot_index' => 2, 'hook' => 'khác nữa', 'outfit' => ['count' => 5]],
        ]])->json('data.rejected');
        $this->assertStringContainsString('outfit.tags', implode(' ', $rejected[2]['errors']), 'Thiếu hashtag chủ đề');
        $this->assertStringContainsString('worker phối đồ', implode(' ', $rejected[0]['errors']));
        $this->assertStringContainsString('outfit.count', implode(' ', $rejected[1]['errors']));

        [$outfitWorker] = Worker::register('phoi-do-'.Str::random(4), Worker::TYPE_OUTFIT);
        $outfitWorker->users()->attach($this->shop->id);
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$lookbook]])
            ->assertOk()->assertJsonPath('data.accepted', [0]);
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();

        $post = SocialPost::query()->where('channel_id', $this->channel->id)->firstOrFail();
        $this->assertSame(SocialPostStatus::Generating, $post->status, 'Chờ lô phối đồ tạo ảnh');
        $this->assertNotNull($post->image_batch_id);
        $this->assertSame(5, $post->images()->count());
        $kinds = Generation::query()->whereIn('id', $post->images()->pluck('generation_id'))->orderBy('id')->pluck('kind')->all();
        $this->assertSame([Generation::KIND_OUTFIT_COVER, ...array_fill(0, 4, Generation::KIND_OUTFIT)], $kinds);
        $this->assertSame(0, ContentJob::query()->count(), 'Không giao content-worker: worker phối đồ in hook lên bìa');

        // Lô có sẵn hook (chủ đề của bài) + hashtag chủ đề, khoá không cho worker đổi
        $batch = \App\Models\ImageBatch::query()->findOrFail($post->image_batch_id);
        $this->assertSame('5 outfit đi chơi Tết', $batch->title);
        $this->assertTrue($batch->hook_locked);
        $this->assertSame(['dichoi', 'tet'], $batch->outfit_tags);
        // Bỏ template chữ 2026-12-03: lô không gắn template, worker phối đồ in theo kiểu cố định
        $this->assertNull($batch->text_template_id);

        // Worker phối đồ nhận job: thấy hook cố định + hashtag; gửi title khác thì A51 giữ nguyên hook
        $outfitToken = $outfitWorker->regenerateToken();
        $job = $this->withToken($outfitToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
        $this->assertTrue($job['batch']['hook_locked']);
        $this->assertSame('5 outfit đi chơi Tết', $job['batch']['title']);
        $this->assertSame(['dichoi', 'tet'], $job['batch']['outfit_tags']);
        $this->assertArrayNotHasKey('text_template', $job['batch']);
        $this->withToken($outfitToken)->post("/api/v1/worker-jobs/{$job['id']}", [
            'status' => 'completed', 'title' => 'Hook khác do worker tự đặt',
            'image' => UploadedFile::fake()->image('o.png', 32, 32),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('5 outfit đi chơi Tết', $batch->fresh()->title);
        // Worker đăng bài chưa nhận được gì cho tới khi ảnh xong
        $this->withToken($this->workerToken)->getJson('/api/v1/worker-jobs')->assertNoContent();
    }

    public function test_lookbook_outfit_texts_are_optional_and_sent_per_image(): void
    {
        // Gộp outfit_by_day vào lookbook (2026-11-24): chữ từng ảnh outfit = outfit.texts tuỳ chọn ("" = ảnh không chữ)
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'lookbook', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        [$outfitWorker] = Worker::register('phoi-do-'.Str::random(4), Worker::TYPE_OUTFIT);
        $outfitWorker->users()->attach($this->shop->id);
        $planId = $this->context()['plan']['id'];
        $byDay = ['slot_index' => 0, 'sample_key' => 'lookbook', 'topic' => ['name' => '3 ngày Tết'], 'hook' => '3 ngày Tết mặc gì cho xinh?',
            'outfit' => ['count' => 4, 'tags' => ['maudo'], 'texts' => ['Mùng 1: Áo dài đỏ 🧧', 'Mùng 2:  Váy len', 'Mùng 3: Đầm xoè']],
            'title' => 'Lưu lại kẻo Tết đứng trước tủ đồ', 'hashtags' => ['tet2027']];

        // Sai số phần tử / trùng chữ: từ chối; không gửi texts / chỉ có chữ rỗng: được (ảnh không chữ)
        $plain = [...$byDay, 'topic' => ['name' => 'Chủ đề slot 3'], 'hook' => 'Không chữ', 'outfit' => ['count' => 4, 'tags' => ['maudo']]];
        $res = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            [...$byDay, 'slot_index' => 1, 'hook' => 'khác', 'outfit' => [...$byDay['outfit'], 'texts' => ['Mùng 1: x']]],
            [...$byDay, 'slot_index' => 2, 'hook' => 'khác nữa', 'outfit' => [...$byDay['outfit'], 'texts' => ['A', 'a', 'B']]],
            [...$plain, 'slot_index' => 3],
        ]])->json('data');
        $this->assertStringContainsString('đúng 3 phần tử', implode(' ', $res['rejected'][0]['errors']));
        $this->assertStringContainsString('trùng', implode(' ', $res['rejected'][1]['errors']));
        $this->assertSame([3], $res['accepted']);

        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$byDay]])
            ->assertOk()->assertJsonPath('data.accepted', [0]);
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();

        $post = SocialPost::query()->where('channel_id', $this->channel->id)->where('hook', '3 ngày Tết mặc gì cho xinh?')->firstOrFail();
        $this->assertSame(SocialPostStatus::Generating, $post->status);
        $this->assertSame(4, $post->images()->count());
        $batch = \App\Models\ImageBatch::query()->findOrFail($post->image_batch_id);
        $labels = ['Mùng 1: Áo dài đỏ', 'Mùng 2: Váy len', 'Mùng 3: Đầm xoè'];
        $this->assertSame($labels, $batch->outfit_labels, 'Bỏ emoji, gộp khoảng trắng');
        $this->assertSame('3 ngày Tết mặc gì cho xinh?', $batch->title);

        $plainBatch = \App\Models\ImageBatch::query()->findOrFail(SocialPost::query()->where('hook', 'Không chữ')->value('image_batch_id'));
        $this->assertNull($plainBatch->outfit_labels, 'Không gửi texts = ảnh không chữ');

        // Job ảnh outfit: chữ của đúng ảnh đó (ảnh vị trí 2 = outfit 1 = phần tử 0)
        $image = $batch->images()->where('position', 3)->firstOrFail();
        $info = (fn ($i) => $this->batchInfo($i))->call(app(\App\Http\Controllers\Api\V1\WorkerJobController::class), $image);
        $this->assertSame([2, 'Mùng 2: Váy len'], [$info['outfit_index'], $info['text']]);
        $this->assertSame($labels, $info['outfit_labels']);
    }

    /** Lệnh tự chọn bộ đồ OOTD cho từng ảnh (outfit.picks, 2026-12-17): lưu theo bài -> lô -> đúng ảnh worker nhận. */
    public function test_planner_picks_outfits_and_worker_receives_them_per_image(): void
    {
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'one_shoe_many_looks', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        [$outfitWorker] = Worker::register('phoi-do-'.Str::random(4), Worker::TYPE_OUTFIT);
        $outfitWorker->users()->attach($this->shop->id);
        $gen = fn (array $refs) => (int) preg_replace('/^g(\d+)-o\d+$/', '$1', $refs[0]);
        $ids = collect(['giaycaogot', 'giaybupbe', 'giaysandal', 'giaythethao'])->map(function ($k, $n) use ($gen) {
            $p = \App\Models\Product::query()->create(['user_id' => $this->shop->id, 'name' => "SP {$n}", 'tags' => ['kieu' => $k]]);
            \App\Models\ProductImage::query()->create(['product_id' => $p->id, 'path' => "products/{$n}.png", 'field_key' => 'anh_san_pham', 'position' => 1]);
            Generation::query()->whereKey($gen($this->images(1)))->update(['product_id' => $p->id]);

            return $p->id;
        })->all();
        // Đã vẽ: bộ 700 hôm nay cho sản phẩm 1, bộ 701 cách đây 20 ngày
        $g = $gen($this->images(1));
        Generation::query()->whereKey($g)->update(['product_id' => $ids[0], 'outfit_id' => 700]);
        $g = $gen($this->images(1));
        Generation::query()->whereKey($g)->update(['product_id' => $ids[0], 'outfit_id' => 701, 'created_at' => now()->subDays(20)]);

        $context = $this->context();
        $this->assertTrue($context['outfit_picks']);
        $this->assertSame([700], $context['used_outfits']['recent']);
        $this->assertSame([700, 701], $context['used_outfits']['by_product'][$ids[0]]);

        $planId = $context['plan']['id'];
        $pick = fn (int ...$outfits) => array_map(fn ($id) => ['id' => $id, 'title' => "Bộ {$id}"], $outfits);
        $picks = [$pick(11, 12), $pick(21, 22, 23), $pick(31), $pick(41)];
        $item = ['slot_index' => 0, 'sample_key' => 'one_shoe_many_looks', 'hook' => 'Mặc quần ống rộng đi giày gì?',
            'outfit' => ['count' => 5, 'tags' => ['basic', 'quanongrong'], 'product_ids' => $ids, 'picks' => $picks], 'title' => 'Bạn chốt số mấy?', 'hashtags' => [],
            'cover_template_id' => $this->coverTemplate('tap_chi', ['one_shoe_many_looks'])->id];
        $errors = fn (array $p) => implode(' ', $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items",
            ['items' => [[...$item, 'outfit' => [...$item['outfit'], 'picks' => $p]]]])->json('data.rejected.0.errors') ?? []);
        $this->assertStringContainsString('đúng 4 phần tử', $errors([$pick(11)]));
        $this->assertStringContainsString('lặp bộ đồ', $errors([$pick(11, 12), $pick(12), $pick(31), $pick(41)]));
        $this->assertStringContainsString('#1 cần 1-3', $errors([$pick(1, 2, 3, 4), $pick(21), $pick(31), $pick(41)]));

        $res = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$item]])->assertOk();
        $this->assertSame([0], $res->json('data.accepted'), json_encode($res->json('data.rejected'), JSON_UNESCAPED_UNICODE));
        $this->assertSame([700, 11, 21, 31, 41], $this->context()['used_outfits']['recent'], 'Bộ chính của bài đã lập cũng tính là đã dùng');

        // Chủ shop sửa riêng hook: bộ đồ giữ nguyên
        $itemId = \App\Models\ContentPlanItem::query()->where('plan_id', $planId)->value('id');
        $this->actingAs($this->shop)->putJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/items/{$itemId}", ['hook' => 'Quần ống rộng đi giày gì?'])
            ->assertOk()->assertJsonPath('data.outfit.picks', $picks);

        $this->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $batch = \App\Models\ImageBatch::query()->findOrFail(SocialPost::query()->where('channel_id', $this->channel->id)->firstOrFail()->image_batch_id);
        $this->assertSame([[11, 12], [21, 22, 23], [31], [41]], $batch->outfit_picks);
        $token = $outfitWorker->regenerateToken();
        $seen = [];
        for ($i = 0; $i < 4; $i++) {
            $job = $this->withToken($token)->getJson('/api/v1/worker-jobs')->assertOk()->json('data.batch');
            $seen[$job['position']] = $job['outfit_picks'];
        }
        ksort($seen);
        $this->assertSame([1 => [11, 12], 2 => [21, 22, 23], 3 => [31], 4 => [41]], $seen);
    }

    public function test_one_shoe_many_looks_uses_one_product_per_outfit_with_history_column(): void
    {
        // Bài "Outfit - theo sản phẩm" (sửa lại 2026-11-24): 4-6 sản phẩm / bài, mỗi ảnh outfit 1 sản phẩm (Flow vẽ đúng giày);
        // content-worker ghép slide: ảnh outfit + 3 ảnh lịch sử tạo ảnh mới nhất của sản phẩm + "#k"; bìa từ sản phẩm đầu
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'one_shoe_many_looks', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        [$outfitWorker] = Worker::register('phoi-do-'.Str::random(4), Worker::TYPE_OUTFIT);
        $outfitWorker->users()->attach($this->shop->id);
        $kieu = ['giaycaogot', 'giaybupbe', 'giaysandal', 'giaythethao'];
        $shoes = collect($kieu)->map(function ($k, $n) {
            $p = \App\Models\Product::query()->create(['user_id' => $this->shop->id, 'name' => "SP {$n}", 'tags' => ['kieu' => $k]]);
            \App\Models\ProductImage::query()->create(['product_id' => $p->id, 'path' => "products/{$n}.png", 'field_key' => 'anh_san_pham', 'position' => 1]);

            return $p;
        });
        $noKieu = \App\Models\Product::query()->create(['user_id' => $this->shop->id, 'name' => 'Chưa gắn kiểu', 'tags' => ['got' => 'cao']]);
        \App\Models\ProductImage::query()->create(['product_id' => $noKieu->id, 'path' => 'products/x.png', 'field_key' => 'anh_san_pham', 'position' => 1]);
        // Lịch sử tạo ảnh: sản phẩm đầu 4 ảnh (lấy 3 mới nhất), sản phẩm 2 có 1 ảnh, 3-4 chưa có (thêm sau, xem dưới)
        $gen = fn (array $refs) => (int) preg_replace('/^g(\d+)-o\d+$/', '$1', $refs[0]);
        $firstGen = $gen($this->images(4));
        Generation::query()->whereKey($firstGen)->update(['product_id' => $shoes[0]->id]);
        Generation::query()->whereKey($gen($this->images(1)))->update(['product_id' => $shoes[1]->id]);
        $ids = $shoes->pluck('id')->all();
        $planId = $this->context()['plan']['id'];
        $tpl = $this->coverTemplate('tap_chi', ['one_shoe_many_looks']);
        $item = ['slot_index' => 0, 'sample_key' => 'one_shoe_many_looks', 'hook' => 'Đi làm mặc gì đi giày gì?',
            'outfit' => ['count' => 5, 'tags' => ['thanhlich'], 'product_ids' => $ids], 'title' => 'Bạn chốt mã số mấy?', 'hashtags' => [],
            'cover_template_id' => $tpl->id];

        $rejected = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            [...$item, 'slot_index' => 1, 'hook' => 'ít sản phẩm', 'outfit' => [...$item['outfit'], 'count' => 4, 'product_ids' => array_slice($ids, 0, 3)]],
            [...$item, 'slot_index' => 2, 'hook' => 'chưa có kiểu', 'outfit' => [...$item['outfit'], 'product_ids' => [...array_slice($ids, 0, 3), $noKieu->id]]],
            [...$item, 'slot_index' => 3, 'hook' => 'sai count', 'outfit' => [...$item['outfit'], 'count' => 6]],
        ]])->json('data.rejected');
        $this->assertStringContainsString('4-6 sản phẩm', implode(' ', $rejected[0]['errors']));
        $this->assertStringContainsString('chưa có tag kieu', implode(' ', $rejected[1]['errors']));
        $this->assertStringContainsString('số sản phẩm + 1', implode(' ', $rejected[2]['errors']));

        // Sản phẩm 3, 4 chưa có ảnh tạo của shop -> chỉ dùng cho bài đập hộp (người dùng chốt 2026-11-25)
        $rejected = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$item]])->assertOk()->json('data.rejected');
        $errors = implode(' ', $rejected[0]['errors']);
        $this->assertStringContainsString("Sản phẩm {$ids[2]} chưa có ảnh tạo của shop", $errors);
        $this->assertStringContainsString("Sản phẩm {$ids[3]} chưa có ảnh tạo của shop", $errors);
        $this->assertStringNotContainsString("Sản phẩm {$ids[0]} chưa có ảnh", $errors);
        Generation::query()->whereKey($gen($this->images(1)))->update(['product_id' => $shoes[2]->id]);
        Generation::query()->whereKey($gen($this->images(1)))->update(['product_id' => $shoes[3]->id]);

        $res = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$item]])->assertOk();
        $this->assertSame([0], $res->json('data.accepted'), json_encode($res->json('data.rejected'), JSON_UNESCAPED_UNICODE));
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();

        $post = SocialPost::query()->where('channel_id', $this->channel->id)->firstOrFail();
        $this->assertSame(4, $post->images()->count(), 'Lô không có bìa: 4 ảnh outfit');
        $batch = \App\Models\ImageBatch::query()->findOrFail($post->image_batch_id);
        $this->assertSame(\App\Models\ImageBatch::OUTFIT_MODE_PRODUCT, $batch->outfit_mode);
        $perImage = $batch->images()->orderBy('position')->get()->map(fn ($i) => Generation::query()->whereKey($i->generation_id)->value('product_id'))->all();
        $this->assertSame($ids, $perImage, 'Mỗi ảnh outfit 1 sản phẩm theo thứ tự');

        // Ảnh tạo cho kênh khác / không rõ kênh (mới hơn) của sản phẩm 1, 2: không vào cột ảnh sản phẩm, không làm nền bìa (2026-12-02)
        $offChannel = [];
        foreach ([0, 1] as $n) {
            $g = $gen($this->images(2));
            Generation::query()->whereKey($g)->update(['product_id' => $shoes[$n]->id, 'channel_id' => null]);
            $offChannel = [...$offChannel, ...GenerationOutput::query()->where('generation_id', $g)->pluck('id')->all()];
        }

        // Worker phối đồ: mỗi job mang loại giày của đúng sản phẩm ảnh đó
        $token = $outfitWorker->regenerateToken();
        $types = [];
        for ($i = 0; $i < 4; $i++) {
            $job = $this->withToken($token)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
            $this->assertSame('product', $job['batch']['outfit_mode']);
            $types[] = $job['product']['shoe_type']['tag'];
            // Worker gửi kèm id outfit OOTD đã vẽ (2026-12-02); sản phẩm cuối giả lập worker cũ không gửi id
            $pos = array_search($job['product']['id'], $ids, true);
            $this->withToken($token)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed',
                'image' => UploadedFile::fake()->image("o{$i}.png", 30, 40), ...($pos < 3 ? ['outfit_id' => 9000 + $pos] : [])],
                ['Accept' => 'application/json'])->assertOk();
        }
        $this->assertEqualsCanonicalizing($kieu, $types);

        // Content-worker: mỗi ảnh có 3 ảnh lịch sử mới nhất của sản phẩm (thiếu = ít hơn) + mã "#k"; bìa từ sản phẩm đầu
        $this->app['auth']->forgetGuards();
        $content = $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
        $req = $content['request'];
        $this->assertFalse($req['cover_collage'], 'Bìa theo mẫu');
        $this->assertSame('tap_chi', $req['cover']['layout']);
        // Mã = MS + id outfit OOTD; ảnh chưa có id outfit -> MS<thứ tự>
        $this->assertSame(['MS1', 'MS2', 'MS3', 'MS4'], array_column($req['images'], 'code'));
        $this->assertSame([3, 1, 1, 1], array_map(fn ($i) => count($i['product_images']), $req['images']));
        $this->assertSame($ids, array_column(array_column($req['images'], 'product'), 'id'));
        $firstHistory = GenerationOutput::query()->where('generation_id', $firstGen)->pluck('id')->all();
        $urls = fn (array $outputIds) => GenerationOutput::query()->whereKey($outputIds)->get()
            ->map(fn ($o) => app(\App\Services\MediaStorage::class)->url($o->image_path))->all();
        $this->assertContains($req['cover']['background'], $urls($firstHistory), 'Bìa từ ảnh lịch sử của sản phẩm đầu');
        $this->assertNotContains($req['cover']['background'], $urls($offChannel), 'Bìa chỉ từ ảnh của kênh');
        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$content['id']}", ['status' => 'completed',
            'files' => array_map(fn ($k) => UploadedFile::fake()->image("s{$k}.jpg", 30, 40), range(0, 4))], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(5, $post->fresh()->images()->count());

        // Tab Kế hoạch: bài lô phối đồ không có ảnh lúc lập kỳ -> tạo xong thì hiện ảnh thật của bài đăng (post_images)
        $this->app['auth']->forgetGuards();
        $row = $this->actingAs($this->shop)->getJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}")->assertOk()->json('data');
        $this->assertSame([], $row['items'][0]['images']);
        $this->assertCount(5, $row['items'][0]['post_images']);
        $this->assertNotNull($row['items'][0]['post_images'][0]['thumb_url']);

        // /posts lọc theo kênh + ngày đăng + trạng thái (tab Lịch đăng gộp vào /posts, 2026-11-25)
        $day = $post->fresh()->scheduled_at->toDateString();
        $list = fn (array $q) => $this->actingAs($this->shop)->getJson('/api/v1/social/posts?'.http_build_query($q))->assertOk()->json('data');
        $found = $list(['channel_id' => $this->channel->id, 'date' => $day]);
        $this->assertSame([$post->id], array_column($found, 'id'));
        $this->assertSame(['id' => $this->channel->id, 'name' => $this->channel->name], $found[0]['channel']);
        $this->assertSame([], $list(['channel_id' => $this->channel->id, 'date' => now()->subYear()->toDateString()]));
        $this->assertSame([], $list(['channel_id' => $this->channel->id + 999]));
        $this->assertSame([$post->id], array_column($list(['channel_id' => $this->channel->id, 'status' => $post->fresh()->status->value]), 'id'));
        $this->actingAs($this->shop)->getJson('/api/v1/social/posts?date=25-11-2026')->assertStatus(422);
        // Khối "Nội dung kênh" ở /posts/:id
        $one = $this->actingAs($this->shop)->getJson("/api/v1/creator/channel-posts/{$post->id}")->assertOk()->json('data');
        $this->assertSame([$post->id, $this->channel->id, 5], [$one['id'], $one['channel']['id'], count($one['images'])]);
        $this->actingAs($this->creator())->getJson("/api/v1/creator/channel-posts/{$post->id}")->assertNotFound();
    }

    /** Kênh chỉ có tuyến "Chọn giày theo Gu", worker phối đồ + 5 sản phẩm có ảnh của kênh. @return array{0: Worker, 1: int[]} */
    private function styleChannel(): array
    {
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'shoe_by_style', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        // Không cần template chữ (content-worker dựng theo mẫu cố định, 2026-12-02): kênh không có template nào
        [$outfitWorker] = Worker::register('phoi-do-'.Str::random(4), Worker::TYPE_OUTFIT);
        $outfitWorker->users()->attach($this->shop->id);
        $gen = fn (array $refs) => (int) preg_replace('/^g(\d+)-o\d+$/', '$1', $refs[0]);
        $shoes = collect(['giaycaogot', 'giaysandal', 'giaymule', 'giayslingback', 'giaybupbe'])->map(function ($k, $n) use ($gen) {
            $p = \App\Models\Product::query()->create(['user_id' => $this->shop->id, 'name' => "SP {$n}", 'ai_label' => "Nhãn {$n}",
                'tags' => ['kieu' => $k, 'phong_cach' => ['sexy']]]);
            \App\Models\ProductImage::query()->create(['product_id' => $p->id, 'path' => "products/{$n}.png", 'field_key' => 'anh_san_pham', 'position' => 1]);
            Generation::query()->whereKey($gen($this->images(1)))->update(['product_id' => $p->id]);

            return $p;
        });
        $ids = $shoes->pluck('id')->all();

        return [$outfitWorker, $ids];
    }

    private function styleItem(array $ids, array $outfit = []): array
    {
        return ['slot_index' => 0, 'sample_key' => 'shoe_by_style', 'hook' => '*Váy đi tiệc* mang giày gì?', 'title' => 'Bạn hợp gu nào?', 'hashtags' => [],
            'cover_template_id' => $this->coverTemplate('tap_chi', ['shoe_by_style'])->id,
            'outfit' => ['gu' => 'sang chảnh, váy tiệc', 'scene' => 'sân thượng nhà hàng buổi tối',
                'shoes' => array_map(fn ($id, $n) => ['product_id' => $id, 'name' => "Màu {$n}", 'reason' => "Lý do {$n}", 'look' => "Váy {$n}"],
                    array_slice($ids, 0, 4), range(1, 4)), ...$outfit]];
    }

    public function test_shoe_by_style_draws_one_cover_and_builds_four_shoe_pages(): void
    {
        [$outfitWorker, $ids] = $this->styleChannel();
        $planId = $this->context()['plan']['id'];
        $item = $this->styleItem($ids);
        $errors = fn (array $outfit) => implode(' ', $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items",
            ['items' => [[...$item, 'slot_index' => 1, 'outfit' => [...$item['outfit'], ...$outfit]]]])->json('data.rejected.0.errors') ?? []);
        $shoes = $item['outfit']['shoes'];
        $this->assertStringContainsString('ĐÚNG 4 đôi', $errors(['shoes' => array_slice($shoes, 0, 3)]));
        $this->assertStringContainsString('trùng sản phẩm', $errors(['shoes' => [$shoes[0], $shoes[1], $shoes[2], [...$shoes[3], 'product_id' => $ids[0]]]]));
        $this->assertStringContainsString('phải khác nhau', $errors(['shoes' => [$shoes[0], $shoes[1], $shoes[2], [...$shoes[3], 'name' => 'màu 1']]]));
        $this->assertStringContainsString('reason bắt buộc', $errors(['shoes' => [[...$shoes[0], 'reason' => str_repeat('a', 51)], ...array_slice($shoes, 1)]]));
        $this->assertStringContainsString('outfit.scene bắt buộc', $errors(['scene' => '']));
        $long = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [[...$item, 'slot_index' => 1,
            'hook' => '*Áo len mỏng phối chân váy dài* đi làm mùa đông thì mang giày gì?']]])->json('data.rejected.0.errors');
        $this->assertStringContainsString('Hook bài này tối đa', implode(' ', $long ?? []));
        $this->assertStringContainsString('ref không phải ảnh', $errors(['shoes' => [[...$shoes[0], 'ref' => 'g999999-o999999'], ...array_slice($shoes, 1)]]));
        $this->assertStringContainsString('ĐÚNG 4 đôi', $errors(['shoes' => 'sai']));

        $res = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$item]])->assertOk();
        $this->assertSame([0], $res->json('data.accepted'), json_encode($res->json('data.rejected'), JSON_UNESCAPED_UNICODE));
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $post = SocialPost::query()->where('channel_id', $this->channel->id)->firstOrFail();
        $this->assertSame(1, $post->images()->count(), 'Lô chỉ có 1 ảnh = bìa');

        $token = $outfitWorker->regenerateToken();
        $job = $this->withToken($token)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
        $this->assertSame('style_cover', $job['batch']['outfit_mode']);
        $this->assertSame('sân thượng nhà hàng buổi tối', $job['batch']['style_cover']['scene']);
        $this->assertSame(array_slice($ids, 0, 4), array_column($job['batch']['style_cover']['shoes'], 'product_id'));
        $this->assertSame(['Váy 1', 'Váy 2', 'Váy 3', 'Váy 4'], array_column($job['batch']['style_cover']['shoes'], 'look'));
        $this->assertStringContainsString('products/3.png', $job['batch']['style_cover']['shoes'][3]['image_url']);
        $this->withToken($token)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed', 'image' => UploadedFile::fake()->image('b.png', 30, 40)],
            ['Accept' => 'application/json'])->assertOk();
        $this->withToken($token)->getJson('/api/v1/worker-jobs')->assertNoContent();

        $this->app['auth']->forgetGuards();
        $content = $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
        $req = $content['request'];
        $this->assertFalse($req['product_slides']);
        $this->assertCount(1, $req['images']);
        $this->assertSame([1, 2, 3, 4], array_column($req['shoe_pages'], 'number'));
        $this->assertSame(['Màu 1', 'Màu 2', 'Màu 3', 'Màu 4'], array_column($req['shoe_pages'], 'name'));
        $this->assertNotContains(null, array_column($req['shoe_pages'], 'image'));
        $this->assertArrayNotHasKey('generation_id', $req['shoe_pages'][0]);

        $send = fn (int $n) => $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$content['id']}", ['status' => 'completed',
            'files' => array_map(fn ($k) => UploadedFile::fake()->image("s{$k}.jpg", 30, 40), range(1, $n))], ['Accept' => 'application/json']);
        $send(6)->assertStatus(422)->assertJsonPath('code', 'CONTENT_FILES_COUNT');
        $send(5)->assertOk();
        $slides = $post->fresh()->images()->orderBy('position')->get();
        $this->assertSame([false, true, true, true, true], $slides->pluck('added_by_worker')->map(fn ($v) => (bool) $v)->all());
        $this->assertTrue($slides->every(fn ($s) => $s->overlay_status === 'done' && $s->overlay_path));
        // Cả 4 đôi được đếm là đã dùng, đôi thứ 5 thì chưa
        $used = collect($this->api('GET', "channels/{$this->channel->id}/products")->assertOk()->json('data.products'))->pluck('used', 'id');
        $this->assertSame([1, 1, 1, 1, 0], array_map(fn ($id) => $used[$id], $ids));

        // Dựng lại (sửa chữ): bỏ 4 trang giày cũ, chỉ còn ảnh bìa gốc
        app(\App\Services\Channel\ContentJobService::class)->queueForPost($post->fresh());
        $this->assertSame(1, $post->fresh()->images()->count());
    }

    public function test_old_shoe_by_style_plan_item_still_builds_nine_slides(): void
    {
        // Bài lên lịch TRƯỚC 2026-12-21 (outfit mode style): vẫn vẽ 4 ảnh outfit + dựng [bìa, sản phẩm 1, outfit 1, ...] như cũ
        [$outfitWorker, $ids] = $this->styleChannel();
        $planId = $this->context()['plan']['id'];
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$this->styleItem($ids)]])->assertOk();
        \App\Models\ContentPlanItem::query()->where('plan_id', $planId)->firstOrFail()->update(['outfit' => ['count' => 5, 'product_id' => $ids[0],
            'tags' => ['sexy'], 'mode' => 'style', 'product_ids' => array_slice($ids, 0, 4)]]);
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();

        $post = SocialPost::query()->where('channel_id', $this->channel->id)->firstOrFail();
        $this->assertSame(4, $post->images()->count(), 'Lô không có bìa: 4 ảnh outfit');
        $this->assertNull(\App\Models\ImageBatch::query()->findOrFail($post->image_batch_id)->text_template_id, 'Không dùng template chữ');
        $this->assertSame(\App\Models\ImageBatch::OUTFIT_MODE_STYLE, \App\Models\ImageBatch::query()->findOrFail($post->image_batch_id)->outfit_mode);

        // Worker phối đồ: job mang mode style + loại giày, gửi kèm id + tên outfit OOTD
        $token = $outfitWorker->regenerateToken();
        for ($i = 0; $i < 4; $i++) {
            $job = $this->withToken($token)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
            $this->assertSame('style', $job['batch']['outfit_mode']);
            $this->assertSame(['sexy'], $job['batch']['outfit_tags']);
            $pos = array_search($job['product']['id'], $ids, true);
            $this->withToken($token)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed',
                'image' => UploadedFile::fake()->image("o{$i}.png", 30, 40), 'outfit_id' => 8000 + $pos, 'outfit_title' => "  Outfit   số {$pos} "],
                ['Accept' => 'application/json'])->assertOk();
        }

        $this->app['auth']->forgetGuards();
        $content = $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
        $req = $content['request'];
        $this->assertSame('shoe_by_style', $req['sample_key']);
        $this->assertFalse($req['cover_collage'], 'Bìa theo mẫu');
        $this->assertSame('tap_chi', $req['cover']['layout']);
        $this->assertTrue($req['product_slides']);
        $this->assertSame(['MS1', 'MS2', 'MS3', 'MS4'], array_column($req['images'], 'code'));
        $this->assertSame(['Outfit số 0', 'Outfit số 1', 'Outfit số 2', 'Outfit số 3'], array_column($req['images'], 'outfit_title'));
        $this->assertSame(['Nhãn 0', 'Nhãn 1', 'Nhãn 2', 'Nhãn 3'], array_column(array_column($req['images'], 'product'), 'label'));
        $this->assertSame([1, 1, 1, 1], array_map(fn ($i) => count($i['product_images']), $req['images']));
        $this->assertNotNull($req['cover']['background']);

        // Gửi thiếu slide sản phẩm -> 422; đủ 1 + 2 x 4 = 9 -> thứ tự [bìa, sp, outfit, sp, outfit...]
        $send = fn (int $n) => $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$content['id']}", ['status' => 'completed',
            'files' => array_map(fn ($k) => UploadedFile::fake()->image("s{$k}.jpg", 30, 40), range(1, $n))], ['Accept' => 'application/json']);
        $send(5)->assertStatus(422)->assertJsonPath('code', 'CONTENT_FILES_COUNT');
        $send(9)->assertOk();
        $slides = $post->fresh()->images()->orderBy('position')->get();
        $this->assertSame(range(1, 9), $slides->pluck('position')->all());
        $this->assertSame([true, true, false, true, false, true, false, true, false], $slides->pluck('added_by_worker')->map(fn ($v) => (bool) $v)->all());
        $this->assertTrue($slides->every(fn ($s) => $s->overlay_status === 'done' && $s->overlay_path));
    }

    public function test_one_shoe_many_styles_uses_one_product_and_look_tags(): void
    {
        // "1 đôi – nhiều cách phối" (2026-12-11): 1 sản phẩm, 3-4 nhãn theo 1 trục; lô mode one_shoe, ảnh k tìm outfit theo
        // hashtag nhãn k, worker phối đồ không in chữ; content-worker nhận label từng ảnh, gửi lại bìa + N ảnh
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'one_shoe_many_styles', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        [$outfitWorker] = Worker::register('phoi-do-'.Str::random(4), Worker::TYPE_OUTFIT);
        $outfitWorker->users()->attach($this->shop->id);
        $p = \App\Models\Product::query()->create(['user_id' => $this->shop->id, 'name' => 'Mule trắng', 'tags' => ['kieu' => 'giaycaogot']]);
        \App\Models\ProductImage::query()->create(['product_id' => $p->id, 'path' => 'products/m.png', 'field_key' => 'anh_san_pham', 'position' => 1]);
        Generation::query()->whereKey((int) preg_replace('/^g(\d+)-o\d+$/', '$1', $this->images(1)[0]))->update(['product_id' => $p->id]);
        $planId = $this->context()['plan']['id'];
        $tpl = $this->coverTemplate('tap_chi', ['one_shoe_many_styles']);
        $looks = [['text' => 'Tiểu thư', 'tag' => 'tieuthu'], ['text' => 'Sang chảnh', 'tag' => 'sangchanh'],
            ['text' => 'Trẻ trung', 'tag' => 'tretrung'], ['text' => 'Năng động', 'tag' => 'nangdong']];
        $item = ['slot_index' => 0, 'sample_key' => 'one_shoe_many_styles', 'hook' => '1 đôi giày *4 gu* khác nhau',
            'outfit' => ['count' => 5, 'product_id' => $p->id, 'axis' => 'gu', 'looks' => $looks],
            'title' => 'Bạn hợp gu nào?', 'content' => "1 đôi mà 4 gu khác nhau nè\n\nBạn hợp gu nào? Comment cho shop biết nhé",
            'hashtags' => [], 'cover_template_id' => $tpl->id];

        $errors = fn (array $outfit) => implode(' ', $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items",
            ['items' => [[...$item, 'slot_index' => 1, 'outfit' => [...$item['outfit'], ...$outfit]]]])->json('data.rejected.0.errors') ?? []);
        $this->assertStringContainsString('không thuộc trục gu', $errors(['looks' => [...array_slice($looks, 0, 3), ['text' => 'Đi làm', 'tag' => 'dilam']]]));
        $this->assertStringContainsString('3-4 nhãn', $errors(['count' => 3, 'looks' => array_slice($looks, 0, 2)]));
        $this->assertStringContainsString('không được trùng', $errors(['looks' => [...array_slice($looks, 0, 3), $looks[0]]]));
        $this->assertStringContainsString('outfit.axis', $errors(['axis' => 'mau']));
        $this->assertStringContainsString('số nhãn + 1', $errors(['count' => 4]));
        $this->assertStringContainsString('mẫu bìa', implode(' ', $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items",
            ['items' => [[...$item, 'slot_index' => 1, 'cover_template_id' => null]]])->json('data.rejected.0.errors') ?? []));

        $res = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$item]])->assertOk();
        $this->assertSame([0], $res->json('data.accepted'), json_encode($res->json('data.rejected'), JSON_UNESCAPED_UNICODE));
        // Sản phẩm bị dừng sau khi đã vào kỳ: vẫn duyệt được, vẫn làm tiếp (người dùng chốt 2026-12-22)
        $p->update(['is_active' => false]);
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();

        $post = SocialPost::query()->where('channel_id', $this->channel->id)->firstOrFail();
        $batch = \App\Models\ImageBatch::query()->findOrFail($post->image_batch_id);
        $this->assertSame(4, $post->images()->count(), 'Lô không có bìa: 4 ảnh outfit');
        $this->assertSame(\App\Models\ImageBatch::OUTFIT_MODE_ONE_SHOE, $batch->outfit_mode);
        $this->assertSame(['tieuthu', 'sangchanh', 'tretrung', 'nangdong'], $batch->outfit_tags);
        $this->assertSame([$p->id], $post->images()->with('output.generation')->get()->map(fn ($i) => $i->output->generation->product_id)->unique()->values()->all());

        $token = $outfitWorker->regenerateToken();
        $seen = [];
        for ($i = 0; $i < 4; $i++) {
            $job = $this->withToken($token)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
            $this->assertSame('one_shoe', $job['batch']['outfit_mode']);
            $this->assertSame('', $job['batch']['text'], 'Worker phối đồ không in chữ');
            $this->assertSame($p->id, $job['product']['id']);
            $seen[$idx = $job['batch']['outfit_index']] = [$job['batch']['look_tag'], $job['batch']['look_label']];
            $this->withToken($token)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed',
                'image' => UploadedFile::fake()->image("o{$i}.png", 30, 40), 'outfit_id' => 9000 + $i,
                'outfit_title' => "Áo look {$idx} + chân váy mini + giày búp bê trắng"],
                ['Accept' => 'application/json'])->assertOk();
        }
        ksort($seen);
        $this->assertSame([1 => ['tieuthu', 'Tiểu thư'], 2 => ['sangchanh', 'Sang chảnh'], 3 => ['tretrung', 'Trẻ trung'], 4 => ['nangdong', 'Năng động']], $seen);

        $this->app['auth']->forgetGuards();
        $content = $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
        $req = $content['request'];
        $this->assertSame('one_shoe_many_styles', $req['sample_key']);
        $this->assertSame('tap_chi', $req['cover']['layout']);
        $this->assertNotNull($req['cover']['background']);
        $this->assertFalse($req['product_slides']);
        $this->assertSame(['Tiểu thư', 'Sang chảnh', 'Trẻ trung', 'Năng động'], array_column($req['images'], 'label'));
        $this->assertArrayNotHasKey('product_images', $req['images'][0]);
        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$content['id']}", ['status' => 'completed',
            'files' => array_map(fn ($k) => UploadedFile::fake()->image("s{$k}.jpg", 30, 40), range(1, 5))], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(5, $post->fresh()->images()->count());
        // Caption liệt kê cách phối từng ảnh (2026-12-11), bỏ phần giày gốc, chèn trước đoạn cuối (câu kêu gọi)
        $this->assertSame("1 đôi mà 4 gu khác nhau nè\n\nCách phối:\n01 Tiểu thư: Áo look 1 + chân váy mini\n"
            ."02 Sang chảnh: Áo look 2 + chân váy mini\n03 Trẻ trung: Áo look 3 + chân váy mini\n04 Năng động: Áo look 4 + chân váy mini"
            ."\n\nBạn hợp gu nào? Comment cho shop biết nhé", $post->fresh()->content);
    }

    public function test_only_ready_post_samples_are_usable(): void
    {
        config(['ai90.post_samples_enabled' => null]); // mặc định: PostSamples::READY
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [
            ['sample_key' => 'lookbook', 'percent' => 50], ['sample_key' => 'closeup', 'percent' => 50],
        ]])->assertStatus(422)->assertJsonPath('code', 'SAMPLE_NOT_READY');

        // Tuyến cũ (đã duyệt trước khi chặn) chỉ có bài chưa xong -> coi như thiếu tuyến
        $this->channel->lineups()->create(['items' => [['sample_key' => 'closeup', 'percent' => 100, 'reason' => null]],
            'status' => 'approved', 'approved_at' => now()]);
        $this->assertContains('lineup', $this->channel->fresh()->missing());

        $samples = collect($this->actingAs($this->shop)->getJson('/api/v1/creator/channels/post-samples')->assertOk()->json('data'))->keyBy('key');
        $this->assertTrue($samples['lookbook']['enabled']);
        $this->assertFalse($samples['closeup']['enabled']);
        $this->assertSame(['top_n', 'lookbook', 'one_shoe_many_looks'], \App\Models\ChannelTextTemplate::sampleKeyOptions());
    }

    public function test_unboxing_creates_auto_batch_on_approve(): void
    {
        // Kiểu bài chủ shop hay đăng: bài kế hoạch chỉ ghi sản phẩm, duyệt kỳ -> lô tự động (sản phẩm x 1 nhóm Creative)
        $creative = $this->publishedCreative($this->shop);
        $creative->hashtags()->sync(Hashtag::syncPivot(['giay']));
        $productId = $this->actingAs($this->shop)->post('/api/v1/creator/products', [
            'name' => 'Cao gót đỏ', 'hashtags' => ['giay'],
            'images' => [['file' => UploadedFile::fake()->image('p.png', 32, 32), 'field_key' => 'anh_san_pham']],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        // Sản phẩm cũ chỉ có ảnh key khác (form mới bắt buộc khung anh_san_pham nên tạo thẳng trong DB)
        $lonely = Product::query()->create(['user_id' => $this->shop->id, 'name' => 'Không ghép được'])->id;
        ProductImage::query()->create(['product_id' => $lonely, 'path' => 'products/q.png', 'field_key' => 'khac', 'position' => 0]);
        $groupId = $this->actingAs($this->shop)->postJson('/api/v1/creator/creative-groups', ['name' => 'Studio', 'creative_ids' => [$creative->id]])
            ->assertCreated()->json('data.id');
        $this->app['auth']->forgetGuards();

        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'unboxing', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        // Tuyến chỉ có bài không chữ: không cần template chữ; unboxing không gắn được template chữ
        $context = $this->context();
        $this->assertNotContains('text_templates', $context['missing']);
        $this->assertFalse($context['channel']['image_worker']);
        $this->assertNotContains('unboxing', \App\Models\ChannelTextTemplate::sampleKeyOptions());
        $planId = $context['plan']['id'];
        $base = ['sample_key' => 'unboxing', 'topic' => ['name' => 'Đi chúc Tết'], 'hook' => 'Đôi cao gót đỏ đi chúc Tết',
            'title' => 'Tết này diện đôi đỏ là chuẩn', 'hashtags' => ['tet2027']];

        $rejected = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            [...$base, 'slot_index' => 0, 'product_batch' => ['product_id' => $productId]],
        ]])->assertOk()->json('data.rejected');
        $this->assertStringContainsString('worker tạo ảnh', implode(' ', $rejected[0]['errors']));
        [$imageWorker] = Worker::register('anh-'.Str::random(4), Worker::TYPE_IMAGE);
        $imageWorker->users()->attach($this->shop->id);

        // Nhóm Creative riêng của kênh khác: không dùng cho kênh này
        \App\Models\CreativeGroup::query()->whereKey($groupId)->update(['channel_id' => $this->channelFor($this->shop)->id]);
        $rejected = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            [...$base, 'slot_index' => 0, 'product_batch' => ['product_id' => $productId]],
        ]])->assertOk()->json('data.rejected');
        $this->assertStringContainsString('dùng cho kênh này', implode(' ', $rejected[0]['errors']));
        // Nhóm riêng của chính kênh này thì dùng được
        \App\Models\CreativeGroup::query()->whereKey($groupId)->update(['channel_id' => $this->channel->id]);

        $res = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            [...$base, 'slot_index' => 0, 'product_batch' => ['product_id' => $productId]],
            [...$base, 'slot_index' => 1, 'hook' => 'Hook khác', 'product_batch' => ['product_id' => $lonely]],
            [...$base, 'slot_index' => 2, 'hook' => 'Hook khác 2'],
            [...$base, 'slot_index' => 3, 'hook' => 'Hook khác 3', 'product_batch' => ['product_id' => $productId], 'images' => [['ref' => 'g1-o1']]],
        ]])->assertOk()->json('data');
        $this->assertSame([0], $res['accepted']);
        $errors = collect($res['rejected'])->keyBy('slot_index')->map(fn ($r) => implode(' ', $r['errors']));
        $this->assertStringContainsString('không ghép được với nhóm Creative', $errors[1]);
        $this->assertStringContainsString('product_batch.product_id', $errors[2]);
        $this->assertStringContainsString('không chọn ảnh có sẵn', $errors[3]);

        $item = $this->actingAs($this->shop)->getJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}")->assertOk()->json('data.items.0');
        $this->assertSame('Cao gót đỏ', $item['product_batch']['product_name']);
        // Chủ shop sửa caption không gửi sản phẩm: giữ sản phẩm, không báo trùng với chính nó
        $this->actingAs($this->shop)->putJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/items/{$item['id']}", [
            'sample_key' => 'unboxing', 'hook' => $item['hook'], 'title' => 'Tiêu đề mới', 'hashtags' => ['tet2027'],
        ])->assertOk()->assertJsonPath('data.product_batch.product_id', $productId);

        // Sản phẩm bị dừng sau khi đã vào kỳ: vẫn duyệt được, vẫn tạo lô (người dùng chốt 2026-12-22)
        Product::query()->whereKey($productId)->update(['is_active' => false]);
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $post = SocialPost::query()->where('plan_item_id', $item['id'])->firstOrFail();
        $this->assertSame(SocialPostStatus::Generating, $post->status);
        $this->assertNotNull($post->image_batch_id);
        $this->assertSame('auto', \App\Models\ImageBatch::query()->find($post->image_batch_id)->source);
        $this->assertSame(1, $post->images()->count());
        $this->assertNull($post->images()->first()->overlay_text);
        $this->assertSame('Tiêu đề mới', $post->title);

        // Lô xong -> bài sẵn sàng đăng (vào hàng chờ)
        $this->runWorker([null]);
        $this->assertSame(SocialPostStatus::Queued, $post->fresh()->status);

        // Chủ shop bấm "Tạo lại" ảnh ở trang Lô ảnh -> bài về chờ, ảnh của bài theo ảnh mới của lô
        $batchImage = \App\Models\ImageBatchImage::query()->where('image_batch_id', $post->image_batch_id)->firstOrFail();
        $regen = fn (string $key) => $this->actingAs($this->shop)
            ->postJson("/api/v1/image-batches/{$post->image_batch_id}/images/{$batchImage->id}/regenerate", ['idempotency_key' => $key]);
        $regen('r1')->assertStatus(202);
        $post->refresh();
        $this->assertSame(SocialPostStatus::Generating, $post->status);
        $this->assertSame($batchImage->fresh()->output_id, $post->images()->value('output_id'));

        // Ảnh mới lỗi -> bài chưa đăng, chờ duyệt kèm lý do
        $this->runWorker(['MODEL_ERROR']);
        $post->refresh();
        $this->assertSame(SocialPostStatus::PendingReview, $post->status);
        $this->assertSame('BATCH_IMAGES_FAILED', $post->last_error['code']);

        // Tạo lại lần nữa thành công -> bài lại vào hàng chờ đăng
        $regen('r2')->assertStatus(202);
        $this->runWorker([null]);
        $post->refresh();
        $this->assertSame(SocialPostStatus::Queued, $post->status);
        $this->assertNull($post->last_error);
        $this->assertSame('Tiêu đề mới', $post->title);
    }

    public function test_unboxing_takes_ready_stock_batch_and_redo_keeps_it(): void
    {
        // Kho nguyên liệu (a90-fe note/kho-nguyen-lieu.txt): worker tạo ảnh rảnh tạo sẵn lô cho sản phẩm x kênh đang hoạt động
        $creative = $this->publishedCreative($this->shop);
        $productId = $this->actingAs($this->shop)->post('/api/v1/creator/products', [
            'name' => 'Cao gót đỏ',
            'images' => [['file' => UploadedFile::fake()->image('p.png', 32, 32), 'field_key' => 'anh_san_pham']],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $this->actingAs($this->shop)->postJson('/api/v1/creator/creative-groups', ['name' => 'Studio', 'creative_ids' => [$creative->id]])
            ->assertCreated();
        $this->app['auth']->forgetGuards();
        // Kênh đang tắt: không tạo kho
        $this->channelFor($this->shop, null, ['is_active' => false]);
        [$imageWorker, $imageToken] = Worker::register('anh-'.Str::random(4), Worker::TYPE_IMAGE);
        $imageWorker->users()->attach($this->shop->id);
        $fill = fn (int $target = 1) => $this->withToken($imageToken)->postJson('/api/v1/stock-batches/fill', ['target' => $target]);

        // Worker sai loại -> 409; K = 1: tạo 1 lô rồi đủ -> 204
        $this->withToken($this->workerToken)->postJson('/api/v1/stock-batches/fill', ['target' => 1])->assertStatus(409);
        $data = $fill()->assertCreated()->json('data');
        $this->assertSame([$productId, $this->channel->id], [$data['product_id'], $data['channel_id']]);
        $stockId = $data['batch_id'];
        $this->assertSame(\App\Models\ImageBatch::STOCK_WAITING, \App\Models\ImageBatch::query()->find($stockId)->stock_state);
        $fill()->assertNoContent();

        // Ảnh lô thường tạo SAU vẫn được giao trước ảnh lô kho
        $manual = $this->generate($this->shop, $creative, 1)->assertStatus(202)->json('data.id');
        $this->app['auth']->forgetGuards();
        $first = $this->withToken($imageToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
        $this->assertSame($manual, GenerationOutput::query()->findOrFail($first['output_id'])->generation_id);
        $this->completeJob($imageToken, $first['id'])->assertOk();
        $job = $this->withToken($imageToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data.id');
        $this->completeJob($imageToken, $job)->assertOk();
        $this->assertSame(\App\Models\ImageBatch::STOCK_READY, \App\Models\ImageBatch::query()->find($stockId)->stock_state);
        // Lệnh lập kế hoạch thấy số lô kho sẵn sàng
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'unboxing', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        Product::query()->findOrFail($productId)->update(['tags' => ['kieu' => ['cao_got']]]);
        $products = $this->api('GET', "channels/{$this->channel->id}/products")->assertOk()->json('data');
        $this->assertSame(1, collect([...$products['products'], ...$products['unbox_only']])->firstWhere('id', $productId)['stock_ready'] ?? null);

        // Duyệt kỳ: bài lấy lô kho -> vào hàng chờ đăng ngay, lô đã dùng
        $planId = $this->context()['plan']['id'];
        $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [[
            'slot_index' => 0, 'sample_key' => 'unboxing', 'topic' => ['name' => 'Đi chúc Tết'],
            'title' => 'Tết này diện đôi đỏ là chuẩn', 'hashtags' => ['tet2027'], 'product_batch' => ['product_id' => $productId],
        ]]])->assertOk()->assertJsonPath('data.accepted', [0]);
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $this->app['auth']->forgetGuards();
        $post = SocialPost::query()->where('channel_id', $this->channel->id)->where('sample_key', 'unboxing')->firstOrFail();
        $this->assertSame($stockId, $post->image_batch_id);
        $this->assertSame(SocialPostStatus::Queued, $post->status);
        $stock = \App\Models\ImageBatch::query()->find($stockId);
        $this->assertSame(\App\Models\ImageBatch::STOCK_USED, $stock->stock_state);
        $this->assertNotNull($stock->stock_used_at);
        $this->actingAs($this->shop)->getJson('/api/v1/image-batches?stock=1')->assertOk()
            ->assertJsonPath('data.0.stock.state', 'used')->assertJsonPath('data.0.stock.post_id', $post->id);
        $this->app['auth']->forgetGuards();

        // Lô đã dùng không tính nữa -> worker tạo lô mới; lô có ảnh lỗi ra khỏi kho -> tạo bù
        $next = $fill()->assertCreated()->json('data.batch_id');
        $this->assertNotSame($stockId, $next);
        $job = $this->withToken($imageToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data.id');
        $this->failJob($imageToken, $job, 'MODEL_ERROR')->assertOk();
        $this->assertSame(\App\Models\ImageBatch::STOCK_FAILED, \App\Models\ImageBatch::query()->find($next)->stock_state);
        $fill()->assertCreated();
        $fill()->assertNoContent();

        // Chủ shop tạo lại ảnh lỗi: đang vẽ vẫn failed, xong hết thì lô về kho (ready)
        $failedImage = \App\Models\ImageBatch::query()->findOrFail($next)->images()
            ->whereHas('output', fn ($q) => $q->where('status', \App\Enums\OutputStatus::Failed))->firstOrFail();
        $this->actingAs($this->shop)->postJson("/api/v1/image-batches/{$next}/images/{$failedImage->id}/regenerate", ['idempotency_key' => 'stock-retry'])
            ->assertStatus(202);
        $this->app['auth']->forgetGuards();
        $this->assertSame(\App\Models\ImageBatch::STOCK_FAILED, \App\Models\ImageBatch::query()->find($next)->stock_state);
        $retryOutput = $failedImage->refresh()->output_id;
        $job = \App\Models\ImageJob::query()->where('generation_output_id', $retryOutput)->value('id');
        do {
            $claimed = $this->withToken($imageToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data.id');
            $this->completeJob($imageToken, $claimed)->assertOk();
        } while ($claimed !== $job);
        $this->assertSame(\App\Models\ImageBatch::STOCK_READY, \App\Models\ImageBatch::query()->find($next)->stock_state);

        // Làm lại bài (cùng sản phẩm): chỉ viết lại nội dung, giữ lô, bài vẫn sẵn sàng đăng
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channel-posts/{$post->id}/redo")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->api('POST', "posts/{$post->id}/redo", [
            'sample_key' => 'unboxing', 'topic' => ['name' => 'Đi chúc Tết'], 'title' => 'Tiêu đề làm lại',
            'hashtags' => ['tet2027'], 'product_batch' => ['product_id' => $productId],
        ])->assertOk();
        $post->refresh();
        $this->assertSame([$stockId, 'Tiêu đề làm lại', SocialPostStatus::Queued], [$post->image_batch_id, $post->title, $post->status]);
    }

    public function test_owner_auto_batches_with_channel_go_to_stock_and_keep_normal_priority(): void
    {
        // Chủ shop bấm "Tạo tự động" có chọn kênh -> lô vào kho của kênh (chốt 2026-12-08), vẽ như thường
        $creative = $this->publishedCreative($this->shop);
        $this->actingAs($this->shop)->post('/api/v1/creator/products', [
            'name' => 'Cao gót đỏ',
            'images' => [['file' => UploadedFile::fake()->image('p.png', 32, 32), 'field_key' => 'anh_san_pham']],
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($this->shop)->postJson('/api/v1/creator/creative-groups', ['name' => 'Studio', 'creative_ids' => [$creative->id]])
            ->assertCreated();
        [$imageWorker, $imageToken] = Worker::register('anh-'.Str::random(4), Worker::TYPE_IMAGE);
        $imageWorker->users()->attach($this->shop->id);
        $auto = fn (array $extra = []) => $this->actingAs($this->shop)->postJson('/api/v1/image-batches/auto',
            ['count' => 1, 'idempotency_key' => (string) Str::uuid(), ...$extra])->assertCreated()->json('data.batches.0.id');

        $owned = $auto(['channel_id' => $this->channel->id]);
        $noChannel = $auto();
        $this->app['auth']->forgetGuards();
        $batch = \App\Models\ImageBatch::query()->find($owned);
        $this->assertSame([\App\Models\ImageBatch::STOCK_WAITING, false], [$batch->stock_state, $batch->stock_by_worker]);
        $this->assertNull(\App\Models\ImageBatch::query()->find($noChannel)->stock_state);

        // Lô chủ shop bấm được tính vào K: K = 1 đã đủ; K = 2 -> worker tạo thêm 1 lô (vẽ sau cùng)
        $fill = fn (int $target) => $this->withToken($imageToken)->postJson('/api/v1/stock-batches/fill', ['target' => $target]);
        $fill(1)->assertNoContent();
        $byWorker = $fill(2)->assertCreated()->json('data.batch_id');
        $this->assertTrue(\App\Models\ImageBatch::query()->find($byWorker)->stock_by_worker);

        $order = [];
        foreach (range(1, 3) as $_) {
            $job = $this->withToken($imageToken)->getJson('/api/v1/worker-jobs')->assertOk()->json('data');
            $order[] = \App\Models\ImageBatchImage::query()->where('output_id', $job['output_id'])->value('image_batch_id');
            $this->completeJob($imageToken, $job['id'])->assertOk();
        }
        $this->assertSame([$owned, $noChannel, $byWorker], $order);
        $this->assertSame(\App\Models\ImageBatch::STOCK_READY, \App\Models\ImageBatch::query()->find($owned)->stock_state);
    }

    /** Mẫu bìa của shop gắn dạng bài (lập kế hoạch bắt buộc có mẫu với CoverTemplate::PLAN_REQUIRED_SAMPLES, 2026-12-11). */
    private function coverTemplate(string $layout, array $sampleKeys): \App\Models\CoverTemplate
    {
        return \App\Models\CoverTemplate::query()->create(['user_id' => $this->shop->id, 'name' => "Mẫu {$layout}", 'layout' => $layout,
            'accent' => '#FFFFFF', 'sample_keys' => $sampleKeys]);
    }

    public function test_plan_requires_cover_templates(): void
    {
        // Tuyến có dạng bài cần bìa mà shop chưa có mẫu gắn dạng đó: không lập kế hoạch, bài gửi lên thiếu mẫu bị từ chối
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'top_n', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        $this->coverTemplate('ghep_4', ['anh_thuong']);
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plan-jobs", [])
            ->assertStatus(409)->assertJsonPath('code', 'COVER_TEMPLATES_REQUIRED');

        $refs = [...$this->images(1), ...$this->images(1), ...$this->images(1), ...$this->images(1), ...$this->images(1), ...$this->images(1)];
        $planId = $this->context()['plan']['id'];
        $top = ['slot_index' => 0, 'sample_key' => 'top_n', 'hook' => 'Top 6 đôi giày đi chúc Tết', 'title' => 'Bạn chốt số mấy?', 'hashtags' => [],
            'images' => array_map(fn ($r, $k) => ['ref' => $r, 'text' => '#'.($k + 1).' mẫu'], $refs, array_keys($refs))];
        $rejected = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$top]])->json('data.rejected');
        $this->assertStringContainsString('chưa có mẫu bìa', implode(' ', $rejected[0]['errors']));

        $tpl = $this->coverTemplate('ghep_4', ['top_n']);
        $rejected = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$top]])->json('data.rejected');
        $this->assertStringContainsString('bắt buộc có mẫu bìa', implode(' ', $rejected[0]['errors']));
        $r = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [[...$top, 'cover_template_id' => $tpl->id]]])->assertOk();
        $this->assertSame([0], $r->json('data.accepted'), json_encode($r->json('data.rejected'), JSON_UNESCAPED_UNICODE));
    }

    public function test_top_n_gets_collage_cover_from_content_worker(): void
    {
        // Mỗi ảnh 1 mẫu khác nhau (creative khác nhau)
        $refs = [...$this->images(1), ...$this->images(1), ...$this->images(1), ...$this->images(1), ...$this->images(1), ...$this->images(1)];
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'top_n', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        $tpl = $this->coverTemplate('ghep_4', ['top_n']);
        $planId = $this->context()['plan']['id'];
        $ranked = fn (array $texts) => array_map(fn ($r, $t) => ['ref' => $r, 'text' => $t], array_slice($refs, 0, count($texts)), $texts);
        $top = ['slot_index' => 0, 'sample_key' => 'top_n', 'topic' => ['name' => 'Đi chúc Tết'], 'hook' => 'Top 6 đôi giày đi chúc Tết',
            'images' => $ranked(['#1 Cao gót, sang', '#2 Búp bê, êm', '#3 Sandal, mát', '#4 Sneaker, năng động', '#5 Boot, ấm', '#6 Mule, tiện']), 'title' => 'Bạn chốt số mấy?', 'hashtags' => ['tet2027'],
            'cover_template_id' => $tpl->id];

        $rejected = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            [...$top, 'slot_index' => 1, 'hook' => 'Top 7 đôi'],
            [...$top, 'slot_index' => 2, 'hook' => 'Top 6 khác', 'images' => $ranked(['#1 a', '3 b', '#2 c', '#4 d', '#5 e', '#6 f'])],
            [...$top, 'slot_index' => 3, 'hook' => 'Top 5 đôi', 'images' => $ranked(['#1 a', '#2 b', '#3 c', '#4 d', '#5 e'])],
        ]])->json('data.rejected');
        $this->assertStringContainsString('Top 7', implode(' ', $rejected[0]['errors']));
        $this->assertStringContainsString('#2', implode(' ', $rejected[1]['errors']));
        $this->assertStringContainsString('6-8 ảnh', implode(' ', $rejected[2]['errors']), 'Tối thiểu Top 6 (bìa ghép 6 ảnh)');

        $r = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [$top]])->assertOk();
        $this->assertSame([0], $r->json('data.accepted'), json_encode($r->json('data.rejected'), JSON_UNESCAPED_UNICODE));
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $post = SocialPost::query()->where('channel_id', $this->channel->id)->firstOrFail();
        $this->assertSame(6, $post->images()->count(), 'A51 không thêm bìa');

        $job = $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->assertOk()
            ->assertJsonPath('data.request.cover_collage', false)
            ->assertJsonPath('data.request.cover.layout', 'ghep_4')
            ->assertJsonPath('data.request.hook', 'Top 6 đôi giày đi chúc Tết')
            ->json('data');
        $this->assertCount(6, $job['request']['images']);
        // Thiếu bìa: từ chối; đủ 6 + 1 bìa: bìa thành slide 1
        $make = fn ($k) => array_map(fn ($i) => UploadedFile::fake()->image("t{$i}.jpg", 30, 40), range(1, $k));
        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed', 'files' => $make(6)],
            ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('code', 'CONTENT_FILES_COUNT');
        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed', 'files' => $make(7)],
            ['Accept' => 'application/json'])->assertOk();
        $images = $post->images()->orderBy('position')->get();
        $this->assertCount(7, $images);
        $this->assertTrue((bool) $images[0]->added_by_worker);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $images->pluck('position')->all());
        $this->assertSame(SocialPostStatus::Queued, $post->fresh()->status);

        // Sửa chữ -> bỏ bìa cũ, giao job mới với 6 ảnh nguyên liệu
        $this->actingAs($this->shop)->putJson("/api/v1/creator/channel-posts/{$post->id}/overlays", [
            'overlays' => [['image_id' => $images[1]->id, 'text' => '#1 Cao gót mới']],
        ])->assertOk();
        $this->assertSame(6, $post->images()->count());
        $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->assertOk()
            ->assertJsonPath('data.request.images.0.text', '#1 Cao gót mới');
    }

    public function test_top_n_with_cover_template(): void
    {
        // Mẫu bìa của shop (a90-fe note/mau-bia.txt): lệnh chọn mẫu tạp chí + ảnh nền riêng, content-worker vẽ bìa theo mẫu
        $refs = [...$this->images(1), ...$this->images(1), ...$this->images(1), ...$this->images(1), ...$this->images(1), ...$this->images(1)];
        $bg = $this->images(1)[0];
        $tpl = \App\Models\CoverTemplate::query()->create(['user_id' => $this->shop->id, 'name' => 'Tạp chí đỏ', 'layout' => 'tap_chi',
            'label' => 'TOP TUẦN', 'subtitle' => '{n} mẫu • kéo sang xem →', 'accent' => '#E53935', 'sample_keys' => ['top_n']]);
        \App\Models\CoverTemplate::query()->create(['user_id' => $this->shop->id, 'name' => 'Chưa gắn', 'layout' => 'ghep_4', 'accent' => '#FFFFFF', 'sample_keys' => []]);
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'top_n', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        $context = $this->context();
        $this->assertSame([$tpl->id], array_column($context['cover_templates'], 'id'), 'Chỉ mẫu đã gắn dạng bài');
        $planId = $context['plan']['id'];
        $texts = ['#1 Cao gót, sang', '#2 Búp bê, êm', '#3 Sandal, mát', '#4 Sneaker, năng động', '#5 Boot, ấm', '#6 Mule, tiện'];
        $top = ['slot_index' => 0, 'sample_key' => 'top_n', 'topic' => ['name' => 'Đi chúc Tết'], 'hook' => 'Top 6 đôi giày đi chúc Tết',
            'images' => array_map(fn ($r, $t) => ['ref' => $r, 'text' => $t], $refs, $texts), 'title' => 'Bạn chốt số mấy?', 'hashtags' => ['tet2027'],
            'cover_template_id' => $tpl->id];

        $rejected = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            [...$top, 'slot_index' => 1],
            [...$top, 'slot_index' => 2, 'cover_image' => $refs[0]],
        ]])->json('data.rejected');
        $this->assertStringContainsString('cover_image', implode(' ', $rejected[0]['errors']), 'Mẫu tạp chí cần ảnh nền');
        $this->assertStringContainsString('ảnh riêng', implode(' ', $rejected[1]['errors']));

        $r = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [[...$top, 'cover_image' => $bg]]])->assertOk();
        $this->assertSame([0], $r->json('data.accepted'), json_encode($r->json('data.rejected'), JSON_UNESCAPED_UNICODE));
        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $post = SocialPost::query()->where('channel_id', $this->channel->id)->firstOrFail();
        $this->assertSame('tap_chi', $post->cover['layout']);

        $job = $this->withToken($this->contentToken)->getJson('/api/v1/worker-jobs')->assertOk()
            ->assertJsonPath('data.request.cover_collage', false)
            ->assertJsonPath('data.request.cover.layout', 'tap_chi')
            ->assertJsonPath('data.request.cover.subtitle', '6 mẫu • kéo sang xem →')
            ->json('data');
        $this->assertNotEmpty($job['request']['cover']['background']);
        $make = fn ($k) => array_map(fn ($i) => UploadedFile::fake()->image("t{$i}.jpg", 30, 40), range(1, $k));
        $this->withToken($this->contentToken)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed', 'files' => $make(7)],
            ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(7, $post->images()->count());
        $this->assertSame(SocialPostStatus::Queued, $post->fresh()->status);
    }

    public function test_photo_post_with_text_needs_content_worker(): void
    {
        $refs = $this->images(2);
        $this->approveSetup();
        $planId = $this->context()['plan']['id'];
        // Worker điều phối cũng dựng nội dung: shop gọi được API lập kế hoạch thì luôn có content-worker -> kiểm tra ở service
        Worker::query()->where('type', Worker::TYPE_CONTENT)->delete();
        $this->planWorker->users()->detach($this->shop->id);
        $service = app(\App\Services\Channel\ChannelPlanService::class);
        $this->assertFalse($service->context($this->channel->fresh())['channel']['content_worker']);
        $result = $service->submitItems($this->channel->fresh(), \App\Models\ContentPlan::query()->findOrFail($planId), [$this->item(0, $refs)]);
        $this->assertStringContainsString('content-worker', implode(' ', $result['rejected'][0]['errors']));
    }

    public function test_video_type_01_picks_template_and_product_images(): void
    {
        // Bài video giữ luồng "Tạo video": lệnh chọn sản phẩm, A51 chọn template + ảnh của sản phẩm, worker dựng video
        // Tuyến chỉ có bài video -> 100% giờ đăng là video (không còn ô "% bài video")
        $refs = $this->images(3);
        $product = \App\Models\Product::query()->create(['user_id' => $this->shop->id, 'name' => 'Cao gót đỏ']);
        $empty = \App\Models\Product::query()->create(['user_id' => $this->shop->id, 'name' => 'Chưa có ảnh']);
        Generation::query()->whereKey((int) explode('-', substr($refs[0], 1))[0])->update(['product_id' => $product->id]);
        \App\Models\VideoTemplate::query()->create(['user_id' => $this->shop->id, 'name' => 'Mẫu 3 ảnh',
            'video_url' => 'https://www.tiktok.com/@a/video/1', 'image_count' => 3]);
        $this->api('POST', "channels/{$this->channel->id}/lineups", ['items' => [['sample_key' => 'video_type_01', 'percent' => 100]]])->assertCreated();
        $this->channel->lineups()->update(['status' => 'approved', 'approved_at' => now()]);
        $context = $this->context();
        $this->assertSame([], array_values(array_diff($context['missing'], ['persona'])));
        $planId = $context['plan']['id'];
        $this->assertSame(['video'], array_values(array_unique(array_column($context['plan']['slots'], 'format'))));
        // Không gửi hook: A51 lấy tiêu đề làm hook (bài không chữ trên video)
        $base = ['sample_key' => 'video_type_01', 'title' => 'Đi tiệc là phải đỏ', 'hashtags' => ['tet2027']];

        // Chỉ ảnh tạo cho kênh của kỳ (2026-12-08): ảnh không gắn kênh / kênh khác không tính -> không đủ ảnh
        $generationId = (int) explode('-', substr($refs[0], 1))[0];
        Generation::query()->whereKey($generationId)->update(['channel_id' => null]);
        $res = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            [...$base, 'slot_index' => 0, 'topic' => ['name' => 'Chủ đề slot 0'], 'product_id' => $product->id],
        ]])->assertOk()->json('data');
        $this->assertSame([], $res['accepted']);
        $this->assertStringContainsString('mới có 0 ảnh tạo cho kênh này', implode(' ', $res['rejected'][0]['errors']));
        Generation::query()->whereKey($generationId)->update(['channel_id' => $this->channel->id]);

        $res = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            [...$base, 'slot_index' => 0, 'topic' => ['name' => 'Chủ đề slot 0'], 'product_id' => $product->id],
            [...$base, 'slot_index' => 1, 'topic' => ['name' => 'Chủ đề slot 1'], 'title' => 'Tiêu đề 2', 'product_id' => $empty->id],
            [...$base, 'slot_index' => 2, 'topic' => ['name' => 'Chủ đề slot 2'], 'title' => '', 'product_id' => $product->id],
        ]])->assertOk()->json('data');
        $this->assertSame([0], $res['accepted']);
        $this->assertStringContainsString('dùng tiêu đề làm hook', implode(' ', $res['rejected'][1]['errors']));
        $this->assertStringContainsString('không đủ cho video template', implode(' ', $res['rejected'][0]['errors']));

        // Mỗi sản phẩm chỉ 1 bài / kỳ (2026-11-25): bài video thứ 2 cùng sản phẩm, khác chủ đề / tiêu đề -> bị từ chối
        $res = $this->api('POST', "channels/{$this->channel->id}/plans/{$planId}/items", ['items' => [
            [...$base, 'slot_index' => 1, 'topic' => ['name' => 'Chủ đề slot 1'], 'title' => 'Làm phù dâu diện mule', 'product_id' => $product->id],
        ]])->assertOk()->json('data');
        $this->assertSame([], $res['accepted']);
        $this->assertStringContainsString('đã có bài khác trong kỳ này', implode(' ', $res['rejected'][0]['errors']));
        $this->assertSame([$product->id], $this->api('GET', "channels/{$this->channel->id}/context?fill_plan={$planId}")->json('data.plan.used_products'));

        $item = ContentPlanItem::query()->where('plan_id', $planId)->firstOrFail();
        $this->assertSame('Đi tiệc là phải đỏ', $item->hook);
        $this->assertCount(3, $item->images);
        $this->assertNotNull($item->video_template_id);

        $this->actingAs($this->shop)->postJson("/api/v1/creator/channels/{$this->channel->id}/plans/{$planId}/approve")->assertOk();
        $post = SocialPost::query()->where('plan_item_id', $item->id)->firstOrFail();
        $this->assertSame('video', $post->type);
        $this->assertSame('Mẫu 3 ảnh', $post->video_template_name);
        $this->assertSame($product->id, $post->product_id);
        $this->assertSame(3, $post->images()->count());
        $this->assertSame(SocialPostStatus::Queued, $post->status);
        $this->assertNotContains('video_type_01', \App\Models\ChannelTextTemplate::sampleKeyOptions());
    }

    public function test_slots_spread_video_and_skip_past_times(): void
    {
        // % video theo tuyến: Video - Type 01 chiếm 50% tuyến -> 50% giờ đăng là video
        $this->channel->update(['plan_days' => 1, 'posts_per_day' => 4]);
        $this->channel->lineups()->create(['status' => 'approved', 'approved_at' => now(), 'items' => [
            ['sample_key' => 'video_type_01', 'percent' => 50, 'reason' => null], ['sample_key' => 'closeup', 'percent' => 50, 'reason' => null],
        ]]);
        $this->assertSame(50, $this->channel->fresh()->videoPercent());
        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00'));
        $slots = app(ChannelPlanService::class)->computeSlots($this->channel->fresh(), CarbonImmutable::parse('2026-11-20'));

        foreach ($slots as $slot) {
            $this->assertTrue(CarbonImmutable::parse($slot['at'])->gte(now()->addMinutes(ChannelPlanService::LEAD_MINUTES)));
        }
        $this->assertLessThanOrEqual(4, count($slots));
        $this->assertGreaterThanOrEqual(2, count($slots), 'Khung tối còn nguyên 2 bài');

        $evening = collect($slots)->map(fn ($s) => CarbonImmutable::parse($s['at']))->filter(fn ($t) => $t->hour >= 19)->values();
        $this->assertCount(2, $evening);
        $this->assertGreaterThanOrEqual(ChannelPlanService::MIN_GAP_MINUTES, $evening[0]->diffInMinutes($evening[1]));
        $this->assertSame((int) round(count($slots) / 2), collect($slots)->where('format', 'video')->count());
    }

    public function test_near_midnight_plan_starts_tomorrow_and_empty_held_plan_is_replaced(): void
    {
        // Việc plan #2233 (2026-11-29 23:48): 23:48 + 30 phút = "00:18" < "13:00" -> tưởng hôm nay còn khung -> kỳ 0 slot
        $this->approveSetup();
        $this->channel->update(['plan_days' => 1]);
        $empty = $this->channel->plans()->create(['start_date' => '2026-11-20', 'days' => 1, 'status' => ContentPlan::PREPARING, 'slots' => []]);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 23:48:00'));

        $this->assertSame('2026-11-21', app(ChannelPlanService::class)->startDate($this->channel->fresh())->toDateString());
        $plan = $this->context()['plan'];
        $this->assertNotSame($empty->id, $plan['id'], 'Kỳ giữ slot rỗng không được dùng lại');
        $this->assertSame(ContentPlan::CANCELLED, $empty->fresh()->status);
        $this->assertSame('2026-11-21', $plan['start_date']);
        $this->assertCount(2, $plan['slots']);
    }
}
