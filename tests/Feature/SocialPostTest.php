<?php

namespace Tests\Feature;

use App\Enums\OutputStatus;
use App\Enums\SocialPostStatus;
use App\Jobs\CreateScheduledBatchPost;
use App\Jobs\WriteSocialPostContent;
use App\Models\AiCreative;
use App\Models\Channel;
use App\Models\Generation;
use App\Models\Hashtag;
use App\Models\ImageBatch;
use App\Models\SocialContentJob;
use App\Models\SocialPost;
use App\Models\SocialPublishJob;
use App\Models\User;
use App\Models\VideoTemplate;
use App\Models\Worker;
use App\Services\Social\SocialContentJobService;
use App\Services\Social\SocialContentWriter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SocialPostTest extends TestCase
{
    /** Kết quả AI giả trả về (null = AI lỗi) và các lần AI được gọi. */
    public ?array $aiResult = null;

    /** @var array<int, array{request: array, images: array}> */
    public array $aiCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai90.social.ai_content' => true]);
        $this->aiResult = [
            'title' => 'Lột xác ảnh sản phẩm',
            'content' => 'Ảnh đẹp mỗi ngày.',
            'hashtags' => [],
        ];

        $this->app->instance(SocialContentWriter::class, new class($this) implements SocialContentWriter
        {
            public function __construct(private SocialPostTest $test) {}

            public function write(array $request, array $images): ?array
            {
                $this->test->aiCalls[] = ['request' => $request, 'images' => $images];

                return $this->test->aiResult;
            }
        });
    }

    // ---- Helpers ----

    /** Ảnh đã tạo xong của người dùng: [generation_id, output_id]. */
    private function completedImage(User $user, ?AiCreative $creative = null): array
    {
        $creative ??= $this->publishedCreative($this->creator());
        $response = $this->generate($user, $creative)->assertStatus(202);
        $this->runWorker([null]);
        $generation = Generation::query()->with('outputs')->findOrFail($response->json('data.id'));
        // Bài theo kênh (bai-dang-theo-kenh.txt): ảnh tạo cho kênh của shop
        $generation->update(['channel_id' => $this->shopChannel($user)->id]);

        return ['generation_id' => $generation->id, 'output_id' => $generation->outputs[0]->id];
    }

    /** @var array<int, array{0: Worker, 1: string}> worker của kênh mặc định chưa được postWorker() trả ra */
    private array $shopWorkers = [];

    /** Kênh mặc định của shop (kênh có worker đầu tiên; chưa có thì tạo kèm worker đăng bài). */
    private function shopChannel(User $user): Channel
    {
        $channel = $user->channels()->whereNotNull('worker_id')->orderBy('id')->first();
        if ($channel) {
            return $channel;
        }
        $this->shopWorkers[$user->id] = $pair = $this->newPostWorker($user, 'shop-worker');

        return $user->channels()->where('worker_id', $pair[0]->id)->firstOrFail();
    }

    private function channelIdOf(Worker $worker): int
    {
        return (int) Channel::query()->where('worker_id', $worker->id)->value('id');
    }

    private function fromImages(User $user, array $images, array $extra = []): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/social/posts/from-images', array_merge([
            'channel_id' => $this->shopChannel($user)->id,
            'images' => $images,
            'idempotency_key' => (string) Str::uuid(),
        ], $extra));
    }

    private function getPost(User $user, int $id): TestResponse
    {
        return $this->actingAs($user)->getJson("/api/v1/social/posts/{$id}")->assertOk();
    }

    /** Kho hashtag của kênh (kênh đầu tiên của shop, chưa có thì tạo). @param  string[]  $hashtags */
    private function setShopHashtags(User $owner, array $hashtags): void
    {
        $channel = $owner->channels()->orderBy('id')->first() ?? $this->channelFor($owner);
        $channel->hashtags()->sync(Hashtag::syncPivot($hashtags));
    }

    /** Bài đang chờ duyệt từ 1 ảnh có sẵn (không bật AI). */
    private function pendingPost(User $user): SocialPost
    {
        $id = $this->fromImages($user, [$this->completedImage($user)])->assertCreated()->json('data.id');

        return SocialPost::query()->findOrFail($id);
    }

    private function publishBody(SocialPost $post, Worker $worker, array $extra = []): array
    {
        return array_merge([
            'channel_id' => $this->channelIdOf($worker),
            'title' => 'Tiêu đề đã sửa',
            'content' => 'Nội dung đã sửa',
            'hashtags' => ['a51', '#ChânDung'],
            'images' => $post->images()->get()->map(fn ($image) => ['image_id' => $image->id])->all(),
            'platforms' => ['tiktok'],
        ], $extra);
    }

    // ---- Tạo bài từ ảnh đã có ----

    public function test_post_with_ai_content_fills_content(): void
    {
        $user = $this->buyer();
        $first = $this->completedImage($user);
        $second = $this->completedImage($user);
        $this->setShopHashtags($user, ['a51', 'AnhSanPham', 'xuhuong', 'giay', 'dep', 'sale', 'moi']);
        $this->aiResult = [
            'title' => str_repeat('Tiêu đề dài ', 20),
            'content' => "Ảnh đẹp mỗi ngày #xuhuong\nThử ngay!",
            // Ngoài kho bị bỏ, khác hoa / thường lấy theo tên trong kho, tối đa 5
            'hashtags' => ['khongcotrongkho', '#a51', 'anhsanpham', 'giay', 'dep', 'sale', 'moi'],
        ];

        $id = $this->fromImages($user, [$second, $first], ['ai_content' => true])
            ->assertCreated()
            ->assertJsonPath('data.source', 'existing')
            ->assertJsonPath('data.ai_content', true)
            ->assertJsonPath('data.image_count', 2)
            ->assertJsonPath('data.images.0.output_id', $second['output_id'])
            ->json('data.id');


        // AI nhận ảnh, tên mẫu và kho hashtag của shop
        $this->assertCount(1, $this->aiCalls);
        $this->assertCount(2, $this->aiCalls[0]['images']);
        $this->assertSame('Ảnh sản phẩm studio', $this->aiCalls[0]['request']['creatives'][0]['title']);
        $this->assertContains('AnhSanPham', $this->aiCalls[0]['request']['hashtags']);
        $this->assertSame(5, $this->aiCalls[0]['request']['limits']['hashtags_max']);

        $post = $this->getPost($user, $id)
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.hashtags', ['a51', 'AnhSanPham', 'giay', 'dep', 'sale'])
            // AI chỉ viết tiêu đề + hashtag: nội dung AI lỡ trả về bị bỏ, để trống
            ->assertJsonPath('data.content', '')
            ->json('data');
        $this->assertLessThanOrEqual(90, mb_strlen($post['title']));
        $this->assertSame(OutputStatus::Completed, SocialContentJob::query()->sole()->status);
    }

    public function test_ai_content_without_shop_hashtags_adds_no_hashtags(): void
    {
        $user = $this->buyer();
        $this->aiResult = ['title' => 'Tiêu đề', 'content' => 'Nội dung', 'hashtags' => ['a51']];

        $id = $this->fromImages($user, [$this->completedImage($user)], ['ai_content' => true])->assertCreated()->json('data.id');

        $this->assertSame([], $this->aiCalls[0]['request']['hashtags']);
        $this->getPost($user, $id)->assertJsonPath('data.title', 'Tiêu đề')->assertJsonPath('data.hashtags', []);
    }

    public function test_ai_failure_falls_back_to_creative_info(): void
    {
        $user = $this->buyer();
        $creative = $this->publishedCreative($this->creator());
        $creative->hashtags()->attach(Hashtag::query()->create(['name' => 'MyPham', 'slug' => 'mypham'])->id, ['sort_order' => 1]);
        $image = $this->completedImage($user, $creative);
        $this->aiResult = null;

        $id = $this->fromImages($user, [$image], ['ai_content' => true])->assertCreated()->json('data.id');

        $this->getPost($user, $id)
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.title', 'Ảnh sản phẩm studio')
            ->assertJsonPath('data.content', '')
            ->assertJsonPath('data.hashtags', ['MyPham']);
        $this->assertSame(OutputStatus::Failed, SocialContentJob::query()->sole()->status);
    }

    public function test_stuck_ai_job_is_failed_by_sweep(): void
    {
        $user = $this->buyer();
        $image = $this->completedImage($user);
        Queue::fake();

        $id = $this->fromImages($user, [$image], ['ai_content' => true])->assertJsonPath('data.status', 'generating')->json('data.id');
        Queue::assertPushed(WriteSocialPostContent::class);

        $this->artisan('social:sweep')->assertSuccessful();
        $this->getPost($user, $id)->assertJsonPath('data.status', 'generating');

        $this->travel(config('ai90.social.ai_stuck_minutes') + 1)->minutes();
        $this->artisan('social:sweep')->assertSuccessful();

        $this->getPost($user, $id)->assertJsonPath('data.status', 'pending_review');
        $this->assertSame([], $this->aiCalls);
    }

    public function test_cannot_use_images_of_other_users_or_unfinished_images(): void
    {
        $owner = $this->buyer();
        $image = $this->completedImage($owner);
        $other = $this->buyer();

        $this->fromImages($other, [$image])->assertStatus(422)->assertJsonValidationErrors('images.0');
        $this->fromImages($owner, [['generation_id' => $image['generation_id'] + 99, 'output_id' => $image['output_id']]])
            ->assertStatus(422);

        $pending = $this->generate($owner, $this->publishedCreative($this->creator()))->json('data');
        $this->fromImages($owner, [['generation_id' => $pending['id'], 'output_id' => Generation::query()->find($pending['id'])->outputs[0]->id]])
            ->assertStatus(422);

        $this->fromImages($owner, array_fill(0, 36, $image))->assertStatus(422)->assertJsonValidationErrors('images');
        $this->assertSame(0, SocialPost::query()->count());
    }

    public function test_same_idempotency_key_returns_same_post(): void
    {
        $user = $this->buyer();
        $image = $this->completedImage($user);
        $body = ['channel_id' => $this->shopChannel($user)->id, 'images' => [$image], 'idempotency_key' => 'same-key', 'ai_content' => true];

        $first = $this->actingAs($user)->postJson('/api/v1/social/posts/from-images', $body)->assertCreated()->json('data.id');
        $second = $this->actingAs($user)->postJson('/api/v1/social/posts/from-images', $body)->assertCreated()->json('data.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, SocialContentJob::query()->count());
    }

    // ---- Không dùng AI viết nội dung ----

    public function test_without_ai_content_post_goes_to_review_with_manual_content(): void
    {
        $user = $this->buyer();

        $this->fromImages($user, [$this->completedImage($user)], [
            'title' => 'Tiêu đề tự nhập',
            'content' => 'Nội dung tự nhập',
            'hashtags' => ['#a51', 'A51', 'xuhuong'],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.ai_content', false)
            ->assertJsonPath('data.title', 'Tiêu đề tự nhập')
            ->assertJsonPath('data.content', 'Nội dung tự nhập')
            ->assertJsonPath('data.hashtags', ['a51', 'xuhuong']);

        $this->assertSame(0, SocialContentJob::query()->count());
    }

    public function test_without_ai_content_and_no_input_uses_creative_defaults(): void
    {
        $user = $this->buyer();
        $creative = $this->publishedCreative($this->creator());
        $creative->hashtags()->attach(Hashtag::query()->create(['name' => 'MyPham', 'slug' => 'mypham'])->id, ['sort_order' => 1]);
        $image = $this->completedImage($user, $creative);

        $this->fromImages($user, [$image])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.title', 'Ảnh sản phẩm studio')
            ->assertJsonPath('data.content', '')
            ->assertJsonPath('data.hashtags', ['MyPham']);
        $this->assertSame(0, SocialContentJob::query()->count());
    }

    public function test_ai_content_is_ignored_when_disabled_or_content_is_manual(): void
    {
        $user = $this->buyer();
        $image = $this->completedImage($user);

        $this->fromImages($user, [$image], ['ai_content' => true, 'title' => 'Tự viết'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.ai_content', false)
            ->assertJsonPath('data.title', 'Tự viết');

        config(['ai90.social.ai_content' => false]);
        $this->fromImages($user, [$image], ['ai_content' => true])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.ai_content', false);

        $this->assertSame(0, SocialContentJob::query()->count());
        $this->assertSame([], $this->aiCalls);
    }

    public function test_create_validates_manual_content(): void
    {
        $user = $this->buyer();

        $this->fromImages($user, [$this->completedImage($user)], [
            'title' => str_repeat('a', 91),
            'hashtags' => array_map(fn ($i) => "tag{$i}", range(1, 11)),
        ])->assertStatus(422)->assertJsonValidationErrors(['title', 'hashtags']);
        $this->assertSame(0, SocialPost::query()->count());
    }

    public function test_ai_follows_channel_settings_and_length_limits(): void
    {
        $owner = $this->creator();
        $this->shopChannel($owner)->update(['requirements' => 'Luôn xưng shop', 'title_max' => 20, 'content_max' => 60]);
        $this->aiResult = ['title' => str_repeat('Tiêu đề rất dài ', 5), 'content' => str_repeat('Nội dung dài. ', 20), 'hashtags' => []];

        $id = $this->fromImages($owner, [$this->completedImage($owner)], ['ai_content' => true])->json('data.id');

        $request = $this->aiCalls[0]['request'];
        $this->assertSame([], $request['samples'], 'Bài viết mẫu cũ đã bỏ');
        $this->assertSame('Luôn xưng shop', $request['requirements']);
        // Cấu hình tối đa theo kênh đã bỏ (2026-11-25): luôn mức hệ thống, cột cũ trong DB bị bỏ qua
        $this->assertSame(SocialPost::TITLE_MAX, $request['limits']['title_max']);
        $this->assertSame(SocialContentJobService::AI_CONTENT_MAX, $request['limits']['content_max']);

        $post = $this->getPost($owner, $id)->json('data');
        $this->assertLessThanOrEqual(SocialPost::TITLE_MAX, mb_strlen($post['title']));
        $this->assertSame('', $post['content']);
    }

    public function test_me_exposes_ai_content_setting(): void
    {
        $this->actingAs($this->buyer())->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.social_ai.enabled', true);
    }

    // ---- Đăng (giao cho worker, 1 job / bài chứa mọi nền tảng, note/gop-luong-dang-bai.txt) ----

    /** Worker đăng bài được admin gắn cho $user: [worker, token]. */
    private function postWorker(User $user, string $name = 'post-worker'): array
    {
        // Kênh mặc định đã tạo trước (ảnh / bài tạo trước khi test lấy worker): trả worker của kênh đó
        if (isset($this->shopWorkers[$user->id])) {
            $pair = $this->shopWorkers[$user->id];
            unset($this->shopWorkers[$user->id]);

            return $pair;
        }

        return $this->newPostWorker($user, $name);
    }

    private function newPostWorker(User $user, string $name): array
    {
        [$worker, $token] = Worker::register($name.'-'.Str::random(4), Worker::TYPE_PUBLISH);
        $worker->users()->attach($user->id);
        // Mọi bài thuộc 1 kênh: worker đăng bài phải thuộc 1 kênh của shop
        $this->channelFor($user, $worker);

        return [$worker, $token];
    }

    private function publish(User $user, SocialPost $post, array $body): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/v1/social/posts/{$post->id}/publish", $body);
    }

    private function claimPostJob(string $token): TestResponse
    {
        return $this->withToken($token)->getJson('/api/v1/worker-jobs');
    }

    private function submitPostJob(string $token, int $jobId, array $body = ['status' => 'completed']): TestResponse
    {
        return $this->withToken($token)->postJson("/api/v1/worker-jobs/{$jobId}", $body);
    }

    public function test_publish_assigns_worker_who_posts_all_platforms_in_one_job(): void
    {
        $user = $this->buyer();
        $post = $this->pendingPost($user);
        $extra = $this->completedImage($user);
        [$worker, $token] = $this->postWorker($user);
        [, $otherToken] = $this->postWorker($this->buyer(), 'other');

        $body = $this->publishBody($post, $worker, ['title' => '', 'platforms' => ['tiktok', 'facebook']]); // tiêu đề không bắt buộc
        $body['images'][] = $extra; // ảnh có sẵn thêm ở bước duyệt
        $this->publish($user, $post, $body)
            ->assertOk()
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.type', 'photo')
            ->assertJsonPath('data.worker.id', $worker->id)
            ->assertJsonPath('data.selected_platforms', ['tiktok', 'facebook'])
            ->assertJsonPath('data.platforms.tiktok.status', 'queued')
            ->assertJsonPath('data.platforms.facebook.status', 'queued')
            ->assertJsonMissingPath('data.platforms.instagram')
            ->assertJsonPath('data.hashtags', ['a51', 'ChânDung'])
            ->assertJsonPath('data.image_count', 2);
        // Không gửi giờ đăng: đăng ngay
        $this->assertTrue($post->fresh()->scheduled_at->lte(now()));

        // Chờ worker nhận: vẫn sửa được (bỏ Facebook)
        $this->publish($user, $post, ['platforms' => ['tiktok']] + $body)->assertOk()
            ->assertJsonPath('data.selected_platforms', ['tiktok'])
            ->assertJsonMissingPath('data.platforms.facebook');
        $this->publish($user, $post, $body)->assertOk();

        // Worker khác (shop khác) / worker chưa gắn shop: không thấy bài này
        $this->claimPostJob($otherToken)->assertNoContent();
        $this->claimPostJob(Worker::register('no-shop', Worker::TYPE_PUBLISH)[1])->assertNoContent();

        $job = $this->claimPostJob($token)->assertOk()
            ->assertJsonPath('data.type', 'publish')->assertJsonPath('data.request.type', 'photo')
            ->assertJsonPath('data.request.post_id', $post->id)
            ->assertJsonPath('data.request.platforms', ['tiktok', 'facebook'])
            // TikTok: nội dung mở đầu bằng [ID bài] để khớp số liệu
            ->assertJsonPath('data.request.content', "[{$post->id}] Nội dung đã sửa")
            ->assertJsonPath('data.request.description', "[{$post->id}] Nội dung đã sửa\n#a51 #ChânDung")
            ->assertJsonPath('data.request.template', null)
            ->assertJsonMissingPath('data.request.account')
            ->assertJsonCount(2, 'data.request.images')
            ->json('data');
        $this->claimPostJob($token)->assertNoContent();
        $this->assertSame(1, SocialPublishJob::query()->count());

        $this->actingAs($user)->getJson("/api/v1/social/posts/{$post->id}")
            ->assertJsonPath('data.status', 'publishing')
            ->assertJsonPath('data.platforms.tiktok.status', 'publishing')
            ->assertJsonPath('data.platforms.facebook.status', 'publishing');
        // Worker đã nhận: khoá
        $this->publish($user, $post, $body)->assertStatus(409)->assertJsonPath('code', 'POST_NOT_EDITABLE');
        $this->actingAs($user)->deleteJson("/api/v1/social/posts/{$post->id}")->assertStatus(409)->assertJsonPath('code', 'POST_NOT_DELETABLE');
        // Worker khác không báo kết quả hộ được
        $this->submitPostJob($otherToken, $job['id'])->assertStatus(409)->assertJsonPath('code', 'JOB_NOT_ASSIGNED');

        $this->submitPostJob($token, $job['id'], ['status' => 'completed', 'post_url' => 'https://www.tiktok.com/@shop/photo/1'])
            ->assertOk()->assertJsonPath('data.status', 'completed');
        $this->actingAs($user)->getJson("/api/v1/social/posts/{$post->id}")
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.platforms.tiktok.status', 'published')
            ->assertJsonPath('data.platforms.facebook.status', 'published')
            ->assertJsonPath('data.platforms.tiktok.post_url', 'https://www.tiktok.com/@shop/photo/1');
        $this->assertNotNull($post->fresh()->published_at);
        $this->actingAs($user)->deleteJson("/api/v1/social/posts/{$post->id}")->assertStatus(409)->assertJsonPath('code', 'POST_NOT_DELETABLE');
    }

    public function test_scheduled_post_waits_until_due(): void
    {
        $user = $this->buyer();
        $post = $this->pendingPost($user);
        [$worker, $token] = $this->postWorker($user);

        $this->publish($user, $post, $this->publishBody($post, $worker, ['scheduled_at' => '2030-01-01T09:00:00+07:00']))
            ->assertOk()->assertJsonPath('data.scheduled_at', '2030-01-01T02:00:00.000000Z');
        $this->claimPostJob($token)->assertNoContent();

        $this->travelTo('2030-01-01T02:01:00Z'); // UTC: app chạy giờ Asia/Ho_Chi_Minh (e505483), giờ đăng 09:00 +07 = 02:00Z
        $this->claimPostJob($token)->assertOk()->assertJsonPath('data.request.post_id', $post->id);
    }

    public function test_worker_failure_returns_post_to_review_then_retry(): void
    {
        $user = $this->buyer();
        $post = $this->pendingPost($user);
        [$worker, $token] = $this->postWorker($user);
        $this->publish($user, $post, $this->publishBody($post, $worker, ['platforms' => ['tiktok', 'instagram']]))->assertOk();

        $jobId = $this->claimPostJob($token)->json('data.id');
        $this->submitPostJob($token, $jobId, ['status' => 'failed', 'error_code' => 'TIKTOK_CAPTCHA', 'error_message' => 'Captcha'])->assertOk();

        $this->actingAs($user)->getJson("/api/v1/social/posts/{$post->id}")
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.title', 'Tiêu đề đã sửa')
            ->assertJsonPath('data.platforms.tiktok.status', 'failed')
            ->assertJsonPath('data.platforms.tiktok.error', 'Đăng thất bại, vui lòng thử lại.')
            ->assertJsonPath('data.last_error.code', 'PUBLISH_FAILED')
            ->assertJsonPath('data.last_error.platforms', ['tiktok', 'instagram']);
        // Mã lỗi chi tiết chỉ lưu ở job; không tự giao lại
        $this->assertSame('TIKTOK_CAPTCHA', SocialPublishJob::query()->find($jobId)->error_code);
        $this->claimPostJob($token)->assertNoContent();

        // Đăng lại: về chờ, worker nhận job mới
        $this->actingAs($user)->postJson("/api/v1/social/posts/{$post->id}/retry")
            ->assertOk()->assertJsonPath('data.status', 'queued')->assertJsonPath('data.last_error', null)
            ->assertJsonPath('data.platforms.instagram.status', 'queued');
        $this->assertNotSame($jobId, $this->claimPostJob($token)->assertOk()->json('data.id'));
    }

    public function test_recreate_while_worker_silent_rejects_old_result(): void
    {
        $user = $this->buyer();
        $post = $this->pendingPost($user);
        [$worker, $token] = $this->postWorker($user);
        $this->publish($user, $post, $this->publishBody($post, $worker))->assertOk();
        $old = $this->claimPostJob($token)->json('data.id');

        // Job không hết hạn: sweep không đụng tới
        $this->travel(2)->days();
        $this->artisan('social:sweep')->assertSuccessful();
        $this->assertSame(SocialPostStatus::Publishing, $post->fresh()->status);
        // Chưa lỗi / chưa nhận thì không "Tạo lại" được: chỉ bài đang đăng / lỗi
        $this->actingAs($user)->postJson("/api/v1/social/posts/{$this->pendingPost($user)->id}/retry")->assertStatus(409);

        $this->actingAs($user)->postJson("/api/v1/social/posts/{$post->id}/retry")->assertOk()->assertJsonPath('data.status', 'queued');
        $this->submitPostJob($token, $old)->assertStatus(409)->assertJsonPath('code', 'JOB_NOT_ASSIGNED');
        $new = $this->claimPostJob($token)->assertOk()->json('data.id');
        $this->assertNotSame($old, $new);
        $this->submitPostJob($token, $new)->assertOk();
        $this->assertSame(SocialPostStatus::Published, $post->fresh()->status);
    }

    public function test_publish_as_video_requires_template_and_enough_images(): void
    {
        $user = $this->buyer();
        $post = $this->pendingPost($user);
        [$worker, $token] = $this->postWorker($user);
        $template = VideoTemplate::query()->create([
            'user_id' => $user->id, 'name' => 'LensPop', 'video_url' => 'https://www.tiktok.com/@a/video/1', 'image_count' => 2,
        ]);

        $this->publish($user, $post, $this->publishBody($post, $worker, ['type' => 'video']))
            ->assertStatus(422)->assertJsonValidationErrors('video_template_id');
        // Bài mới có 1 ảnh, template cần 2
        $this->publish($user, $post, $this->publishBody($post, $worker, ['type' => 'video', 'video_template_id' => $template->id]))
            ->assertStatus(422)->assertJsonValidationErrors(['images' => 'Template "LensPop" cần đúng 2 ảnh, bài đang có 1 ảnh.']);

        $body = $this->publishBody($post, $worker, ['type' => 'video', 'video_template_id' => $template->id]);
        $body['images'][] = $this->completedImage($user);
        $this->publish($user, $post, $body)->assertOk()
            ->assertJsonPath('data.type', 'video')
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.video.template.name', 'LensPop')
            ->assertJsonPath('data.image_count', 2);

        $this->claimPostJob($token)->assertOk()
            ->assertJsonPath('data.type', 'publish')->assertJsonPath('data.request.type', 'video')
            ->assertJsonPath('data.request.template.name', 'LensPop')
            ->assertJsonPath('data.request.template.image_count', 2)
            ->assertJsonCount(2, 'data.request.images');
    }

    public function test_publish_validates_worker_platforms_and_limits(): void
    {
        $user = $this->buyer();
        $post = $this->pendingPost($user);
        [$worker] = $this->postWorker($user);
        [$foreign] = $this->postWorker($this->buyer(), 'foreign');

        $this->publish($user, $post, ['channel_id' => null] + $this->publishBody($post, $worker))
            ->assertStatus(422)->assertJsonValidationErrors(['channel_id' => 'Chọn kênh.']);
        $this->publish($user, $post, $this->publishBody($post, $foreign))->assertStatus(422)->assertJsonValidationErrors('channel_id');
        // Bài đã có kênh không đổi kênh (bai-dang-theo-kenh.txt 2.4)
        [$second] = $this->postWorker($user, 'second');
        $this->publish($user, $post, $this->publishBody($post, $second))->assertStatus(422)
            ->assertJsonValidationErrors(['channel_id' => 'không đổi kênh được']);
        $this->publish($user, $post, $this->publishBody($post, $worker, ['platforms' => []]))
            ->assertStatus(422)->assertJsonValidationErrors(['platforms' => 'Chọn ít nhất một nền tảng để đăng.']);
        $this->publish($user, $post, $this->publishBody($post, $worker, ['platforms' => ['youtube']]))
            ->assertStatus(422)->assertJsonValidationErrors('platforms.0');
        $this->publish($user, $post, $this->publishBody($post, $worker, [
            'title' => str_repeat('a', 91),
            'hashtags' => array_map(fn ($i) => "tag{$i}", range(1, 11)),
            'images' => [],
        ]))->assertStatus(422)->assertJsonValidationErrors(['title', 'hashtags', 'images']);
        $this->publish($user, $post, $this->publishBody($post, $worker, ['platforms' => ['tiktok', 'instagram'], 'content' => str_repeat('a', 2300)]))
            ->assertStatus(422)->assertJsonValidationErrors(['content' => 'Instagram: nội dung kèm hashtag tối đa 2200 ký tự.']);
        $this->assertSame(SocialPostStatus::PendingReview, $post->fresh()->status);
    }

    public function test_instagram_photo_limit(): void
    {
        config(['ai90.social.ai_content' => false]);
        RateLimiter::for('generations', fn () => Limit::none()); // tạo 11 ảnh liên tiếp
        $user = $this->buyer();
        [$worker] = $this->postWorker($user);
        $images = array_map(fn () => $this->completedImage($user), range(1, 11));
        $post = SocialPost::query()->findOrFail($this->fromImages($user, $images, ['title' => 'x'])->json('data.id'));

        $this->publish($user, $post, $this->publishBody($post, $worker, ['platforms' => ['instagram']]))
            ->assertStatus(422)->assertJsonValidationErrors(['images' => 'Instagram: tối đa 10 ảnh mỗi bài.']);
        // TikTok / Facebook nhận 11 ảnh
        $this->publish($user, $post, $this->publishBody($post, $worker, ['platforms' => ['tiktok', 'facebook']]))
            ->assertOk()->assertJsonPath('data.image_count', 11);
    }

    // ---- Xem / xoá ----

    public function test_list_and_show_only_own_posts(): void
    {
        $user = $this->buyer();
        $post = $this->pendingPost($user);
        $other = $this->buyer();

        $this->actingAs($user)->getJson('/api/v1/social/posts?status=pending_review')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $post->id)
            ->assertJsonPath('meta.total', 1);
        $this->actingAs($user)->getJson('/api/v1/social/posts?status=published')->assertJsonCount(0, 'data');

        $this->actingAs($other)->getJson('/api/v1/social/posts')->assertJsonCount(0, 'data');
        $this->actingAs($other)->getJson("/api/v1/social/posts/{$post->id}")->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/v1/social/posts/{$post->id}")->assertNotFound();
    }

    public function test_list_filters_by_worker(): void
    {
        $user = $this->buyer();
        [$workerA] = $this->postWorker($user, 'worker-a');
        [$workerB] = $this->postWorker($user, 'worker-b');
        $postA = $this->pendingPost($user);
        $postB = $this->pendingPost($user);
        $this->pendingPost($user)->update(['worker_id' => null]); // bài cũ chưa giao worker
        $postA->update(['worker_id' => $workerA->id]);
        $postB->update(['worker_id' => $workerB->id]);

        $this->actingAs($user)->getJson("/api/v1/social/posts?worker_id={$workerA->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $postA->id);
        $this->actingAs($user)->getJson('/api/v1/social/posts')->assertJsonCount(3, 'data');
        $this->actingAs($user)->getJson('/api/v1/social/posts?worker_id=abc')->assertUnprocessable();
    }

    public function test_delete_only_when_pending_review(): void
    {
        $user = $this->buyer();
        $image = $this->completedImage($user);
        Queue::fake();
        $generating = $this->fromImages($user, [$image], ['ai_content' => true])->json('data.id');

        $this->actingAs($user)->deleteJson("/api/v1/social/posts/{$generating}")
            ->assertStatus(409)->assertJsonPath('code', 'POST_NOT_DELETABLE');

        app(SocialContentJobService::class)->run(SocialContentJob::query()->sole()->id);
        $this->actingAs($user)->deleteJson("/api/v1/social/posts/{$generating}")->assertNoContent();
        $this->assertSame(0, SocialPost::query()->count());
        // Ảnh vẫn còn trong lịch sử tạo ảnh
        $this->assertSame(1, Generation::query()->where('user_id', $user->id)->count());
    }

    // ---- Lập lịch đăng bài nhiều lô (queue, 1 lô -> 1 bài, giờ dải đều) ----

    /** Lô 1 mẫu, $quantity ảnh đã tạo xong. */
    private function completedBatch(User $user, int $quantity = 1): ImageBatch
    {
        $id = $this->actingAs($user)->post('/api/v1/image-batches', [
            'items' => [[
                'creative_id' => $this->publishedCreative($this->creator())->id,
                'quantity' => $quantity,
                'inputs' => ['anh_san_pham' => UploadedFile::fake()->image('product.png', 64, 64), 'aspectRatio' => '1:1'],
            ]],
            'idempotency_key' => (string) Str::uuid(),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $this->runWorker(array_fill(0, $quantity, null));
        $batch = ImageBatch::query()->findOrFail($id);
        // Lô + ảnh của kênh mặc định của shop (bai-dang-theo-kenh.txt)
        $channelId = $this->shopChannel($user)->id;
        $batch->update(['channel_id' => $channelId]);
        Generation::query()->whereIn('id', $batch->images()->pluck('generation_id'))->update(['channel_id' => $channelId]);

        return $batch->fresh();
    }

    private function scheduleBatches(User $user, array $body): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/social/posts/schedule-batches', array_merge([
            'platforms' => ['tiktok'],
            'start_at' => '2030-01-01T09:00:00+07:00',
            'end_at' => '2030-01-01T11:00:00+07:00',
            'idempotency_key' => (string) Str::uuid(),
        ], $body));
    }

    public function test_schedule_batches_creates_queued_posts_spread_evenly(): void
    {
        $user = $this->buyer();
        $batches = [$this->completedBatch($user, 2), $this->completedBatch($user), $this->completedBatch($user)];
        [$worker, $token] = $this->postWorker($user);
        $body = [
            // Thứ tự gửi lên = thứ tự đăng
            'batch_ids' => [$batches[2]->id, $batches[0]->id, $batches[1]->id],
            'channel_id' => $this->channelIdOf($worker),
            'platforms' => ['tiktok', 'facebook'],
            'idempotency_key' => 'lich-1',
        ];

        $this->scheduleBatches($user, $body)
            ->assertStatus(202)
            ->assertJsonPath('data.queued', 3)
            ->assertJsonCount(3, 'data.schedule');

        $posts = SocialPost::query()->orderBy('scheduled_at')->get();
        $this->assertCount(3, $posts);
        $this->assertSame([$batches[2]->id, $batches[0]->id, $batches[1]->id], $posts->pluck('image_batch_id')->all());
        $this->assertSame(
            ['2030-01-01 02:00:00', '2030-01-01 03:00:00', '2030-01-01 04:00:00'],
            $posts->map(fn ($p) => $p->scheduled_at->utc()->format('Y-m-d H:i:s'))->all(),
        );
        foreach ($posts as $post) {
            $this->assertSame(SocialPostStatus::Queued, $post->status);
            $this->assertSame($worker->id, $post->worker_id);
            $this->assertSame(['tiktok', 'facebook'], $post->platforms);
            $this->assertNotSame('', $post->title);
        }
        $this->assertSame(2, $posts[1]->images()->count());

        // Gửi lại cùng key: không tạo trùng
        $this->scheduleBatches($user, $body)->assertStatus(202);
        $this->assertSame(3, SocialPost::query()->count());

        // Tới giờ worker nhận bài đầu
        $this->claimPostJob($token)->assertNoContent();
        $this->travelTo('2030-01-01T02:01:00Z'); // UTC: app chạy giờ Asia/Ho_Chi_Minh (e505483), giờ đăng 09:00 +07 = 02:00Z
        $this->claimPostJob($token)->assertOk()->assertJsonPath('data.request.post_id', $posts[0]->id);
    }

    public function test_schedule_batches_with_ai_content_waits_for_ai_then_queues(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user);
        [$worker] = $this->postWorker($user);

        $this->scheduleBatches($user, ['batch_ids' => [$batch->id], 'channel_id' => $this->channelIdOf($worker), 'ai_content' => true])
            ->assertStatus(202);

        $post = SocialPost::query()->sole();
        $this->assertTrue($post->ai_content);
        $this->assertSame(SocialPostStatus::Queued, $post->status);
        $this->assertSame('Lột xác ảnh sản phẩm', $post->title);
        $this->assertCount(1, $this->aiCalls);
        // 1 lô: đăng lúc bắt đầu
        $this->assertSame('2030-01-01 02:00:00', $post->scheduled_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_schedule_batches_only_queues_jobs(): void
    {
        Queue::fake();
        $user = $this->buyer();
        $batches = [$this->completedBatch($user), $this->completedBatch($user)];
        [$worker] = $this->postWorker($user);

        $this->scheduleBatches($user, ['batch_ids' => [$batches[0]->id, $batches[1]->id], 'channel_id' => $this->channelIdOf($worker)])
            ->assertStatus(202);

        Queue::assertPushed(CreateScheduledBatchPost::class, 2);
        $this->assertSame(0, SocialPost::query()->count());
    }

    public function test_post_only_uses_images_and_batches_of_its_channel(): void
    {
        // a90-fe note/bai-dang-theo-kenh.txt: ảnh / lô kênh khác hoặc chưa gắn kênh không dùng được
        $user = $this->buyer();
        $image = $this->completedImage($user);
        [$other] = $this->newPostWorker($user, 'kenh-2');
        $otherChannel = $this->channelIdOf($other);

        $this->fromImages($user, [$image], ['channel_id' => $otherChannel])
            ->assertStatus(422)->assertJsonValidationErrors(['images.0' => 'không thuộc kênh']);
        Generation::query()->whereKey($image['generation_id'])->update(['channel_id' => null]);
        $this->fromImages($user, [$image])->assertStatus(422)->assertJsonValidationErrors('images.0');
        $this->fromImages($user, [$image], ['channel_id' => 0])->assertStatus(422)->assertJsonValidationErrors('channel_id');

        // Kênh tắt / không có worker không chọn được
        Generation::query()->whereKey($image['generation_id'])->update(['channel_id' => $otherChannel]);
        Channel::query()->whereKey($otherChannel)->update(['is_active' => false]);
        $this->fromImages($user, [$image], ['channel_id' => $otherChannel])->assertStatus(422)->assertJsonValidationErrors('channel_id');
        Channel::query()->whereKey($otherChannel)->update(['is_active' => true]);
        $other->update(['is_active' => false]);
        $this->fromImages($user, [$image], ['channel_id' => $otherChannel])->assertStatus(422)->assertJsonValidationErrors('channel_id');
        $other->update(['is_active' => true]);

        // Đúng kênh: bài có kênh + worker của kênh ngay khi tạo
        $id = $this->fromImages($user, [$image], ['channel_id' => $otherChannel])->assertCreated()->json('data.id');
        $post = SocialPost::query()->findOrFail($id);
        $this->assertSame($otherChannel, $post->channel_id);
        $this->assertSame($other->id, $post->worker_id);

        // Lập lịch: lô kênh khác -> 422, không tạo bài
        $batch = $this->completedBatch($user);
        $this->scheduleBatches($user, ['batch_ids' => [$batch->id], 'channel_id' => $otherChannel])
            ->assertStatus(422)->assertJsonValidationErrors(['batch_ids' => 'không thuộc kênh']);
        $batch->update(['channel_id' => null]);
        $this->scheduleBatches($user, ['batch_ids' => [$batch->id], 'channel_id' => $this->shopChannel($user)->id])
            ->assertStatus(422)->assertJsonValidationErrors('batch_ids');
        $this->assertSame(1, SocialPost::query()->count());
    }

    public function test_schedule_batches_validates_input(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user);
        $otherBatch = $this->completedBatch($this->buyer());
        [$worker] = $this->postWorker($user);
        [$otherWorker] = $this->postWorker($this->buyer(), 'other');

        $this->scheduleBatches($user, ['batch_ids' => [$otherBatch->id], 'channel_id' => $this->channelIdOf($worker)])
            ->assertStatus(422)->assertJsonValidationErrors('batch_ids.0');
        $this->scheduleBatches($user, ['batch_ids' => [$batch->id], 'channel_id' => $this->channelIdOf($otherWorker)])
            ->assertStatus(422)->assertJsonValidationErrors('channel_id');
        $this->scheduleBatches($user, ['batch_ids' => [$batch->id], 'channel_id' => $this->channelIdOf($worker), 'end_at' => '2030-01-01T08:00:00+07:00'])
            ->assertStatus(422)->assertJsonValidationErrors('end_at');
        $this->scheduleBatches($user, ['batch_ids' => [$batch->id], 'channel_id' => $this->channelIdOf($worker), 'start_at' => '2020-01-01T08:00:00+07:00'])
            ->assertStatus(422)->assertJsonValidationErrors('start_at');
        $this->scheduleBatches($user, ['batch_ids' => [$batch->id], 'channel_id' => $this->channelIdOf($worker), 'platforms' => []])
            ->assertStatus(422)->assertJsonValidationErrors('platforms');

        // Lô chưa có ảnh nào xong
        $batch->images()->with('output')->get()->each(fn ($image) => $image->output->update(['disabled_at' => now()]));
        $this->scheduleBatches($user, ['batch_ids' => [$batch->id], 'channel_id' => $this->channelIdOf($worker)])
            ->assertStatus(422)->assertJsonValidationErrors('batch_ids');
        $this->assertSame(0, SocialPost::query()->count());
    }

    // ---- Mẫu bìa + bài tạo tay theo dạng bài (a90-fe note/mau-bia.txt) ----

    private function coverTemplate(User $user, array $extra = []): array
    {
        return $this->actingAs($user)->postJson('/api/v1/creator/cover-templates', array_merge([
            'name' => 'Tạp chí hồng', 'layout' => 'tap_chi', 'label' => 'TOP TUẦN NÀY', 'subtitle' => '{n} mẫu • kéo sang xem →',
            'accent' => '#ff5ca8', 'sample_keys' => ['anh_thuong', 'top_n'],
        ], $extra))->assertCreated()->json('data');
    }

    /** Content-worker gắn với shop: [worker, token]. */
    private function contentWorker(User $user): array
    {
        $pair = Worker::register('dung-'.Str::random(4), Worker::TYPE_CONTENT);
        $pair[0]->users()->attach($user->id);

        return $pair;
    }

    public function test_cover_templates_crud(): void
    {
        $user = $this->creator();
        $tpl = $this->coverTemplate($user);
        $this->assertSame('#FF5CA8', $tpl['accent']);
        $this->assertTrue($tpl['needs_background']);
        $this->assertSame(['anh_thuong', 'top_n'], $tpl['sample_keys']);

        // Bố cục không có ô nhãn / dòng phụ: bỏ; màu trống = màu mặc định của bố cục
        $grid = $this->coverTemplate($user, ['name' => 'Ghép', 'layout' => 'ghep_4', 'accent' => null]);
        $this->assertNull($grid['label']);
        $this->assertNull($grid['subtitle']);
        $this->assertSame('#FFFFFF', $grid['accent']);
        $this->assertFalse($grid['needs_background']);

        $this->actingAs($user)->postJson('/api/v1/creator/cover-templates', ['name' => 'X', 'layout' => 'khong_co'])
            ->assertStatus(422)->assertJsonValidationErrors('layout');
        $this->actingAs($user)->postJson('/api/v1/creator/cover-templates', ['name' => 'X', 'layout' => 'tap_chi', 'sample_keys' => ['lookbook']])
            ->assertStatus(422)->assertJsonValidationErrors('sample_keys.0');

        $this->actingAs($user)->putJson("/api/v1/creator/cover-templates/{$tpl['id']}", ['label' => 'MỚI VỀ', 'sample_keys' => ['top_n']])
            ->assertOk()->assertJsonPath('data.label', 'MỚI VỀ')->assertJsonPath('data.subtitle', '{n} mẫu • kéo sang xem →')
            ->assertJsonPath('data.sample_keys', ['top_n']);

        $index = $this->actingAs($user)->getJson('/api/v1/creator/cover-templates')->assertOk()->json('data');
        $this->assertCount(2, $index['templates']);
        $this->assertSame(['anh_thuong', 'top_n'], array_column($index['post_types'], 'key'));
        $this->assertSame('#{k} ', $index['post_types'][1]['text_prefix']);

        // Mẫu shop khác: không thấy
        $this->actingAs($this->creator())->putJson("/api/v1/creator/cover-templates/{$tpl['id']}", ['label' => 'x'])->assertNotFound();
        $this->actingAs($user)->deleteJson("/api/v1/creator/cover-templates/{$tpl['id']}")->assertNoContent();
        $this->assertCount(1, $this->actingAs($user)->getJson('/api/v1/creator/cover-templates')->json('data.templates'));
    }

    public function test_manual_post_with_cover_is_built_by_content_worker(): void
    {
        $user = $this->creator();
        [, $contentToken] = $this->contentWorker($user);
        $tpl = $this->coverTemplate($user);
        $a = $this->completedImage($user);
        $b = $this->completedImage($user);
        $bg = $this->completedImage($user);

        $id = $this->fromImages($user, [$a, [...$b, 'text' => 'Đi làm cả ngày']], [
            'hook' => 'Đi làm mang *giày gì*?',
            'cover' => ['template_id' => $tpl['id'], ...$bg],
        ])->assertCreated()->assertJsonPath('data.status', 'generating')->json('data.id');
        $post = SocialPost::query()->findOrFail($id);
        $this->assertNull($post->sample_key, 'Ảnh thường');
        $this->assertSame('Đi làm mang *giày gì*?', $post->hook);
        $this->assertSame('tap_chi', $post->cover['layout']);
        $this->assertSame($bg['output_id'], $post->cover['background']['output_id']);
        $this->assertSame([null, 'Đi làm cả ngày'], $post->images()->orderBy('position')->pluck('overlay_text')->all());

        // Sửa mẫu sau khi tạo: bài giữ bản chụp
        $this->actingAs($user)->putJson("/api/v1/creator/cover-templates/{$tpl['id']}", ['label' => 'ĐỔI'])->assertOk();

        $job = $this->withToken($contentToken)->getJson('/api/v1/worker-jobs')->assertOk()
            ->assertJsonPath('data.request.post_id', $id)
            ->assertJsonPath('data.request.cover_collage', false)
            ->assertJsonPath('data.request.cover.layout', 'tap_chi')
            ->assertJsonPath('data.request.cover.label', 'TOP TUẦN NÀY')
            ->assertJsonPath('data.request.cover.subtitle', '2 mẫu • kéo sang xem →')
            ->assertJsonPath('data.request.cover.accent', '#FF5CA8')
            ->assertJsonPath('data.request.cover.accent_opacity', 100)
            ->assertJsonPath('data.request.images.1.text', 'Đi làm cả ngày')
            ->json('data');
        $this->assertNotEmpty($job['request']['cover']['background']);
        $this->assertCount(2, $job['request']['images']);

        // Gửi lại số slide + 1 (bìa ở đầu)
        $files = fn (int $n) => array_map(fn ($i) => UploadedFile::fake()->image("c{$i}.jpg", 32, 32), range(1, $n));
        $this->withToken($contentToken)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed', 'files' => $files(2)],
            ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('code', 'CONTENT_FILES_COUNT');
        $this->withToken($contentToken)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed', 'files' => $files(3)],
            ['Accept' => 'application/json'])->assertOk();

        $post->refresh();
        $this->assertSame(SocialPostStatus::PendingReview, $post->status, 'Bài chưa chọn nền tảng: dựng xong -> chờ gửi');
        $this->assertNotSame('', $post->title, 'Tiêu đề mặc định');
        $images = $post->images()->orderBy('position')->get();
        $this->assertCount(3, $images);
        $this->assertTrue((bool) $images[0]->added_by_worker, 'Bìa ở đầu');
        $this->assertSame(3, $images->whereNotNull('overlay_path')->count());
    }

    public function test_manual_post_with_uploaded_cover_background(): void
    {
        $user = $this->creator();
        $other = $this->creator();
        [, $contentToken] = $this->contentWorker($user);
        $tpl = $this->coverTemplate($user);

        $this->actingAs($user)->post('/api/v1/social/cover-backgrounds', ['image' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')],
            ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('image');
        $path = $this->actingAs($user)->post('/api/v1/social/cover-backgrounds', ['image' => UploadedFile::fake()->image('nen.jpg', 600, 900)],
            ['Accept' => 'application/json'])->assertCreated()->assertJsonStructure(['data' => ['upload_path', 'url']])->json('data.upload_path');
        $this->assertStringStartsWith("cover-uploads/{$user->id}/", $path);
        $otherPath = $this->actingAs($other)->post('/api/v1/social/cover-backgrounds', ['image' => UploadedFile::fake()->image('x.jpg', 60, 90)],
            ['Accept' => 'application/json'])->assertCreated()->json('data.upload_path');

        // Đường dẫn của shop khác / không tồn tại: chặn
        foreach ([$otherPath, "cover-uploads/{$user->id}/khong-co.jpg", "cover-uploads/{$user->id}/../{$other->id}/x.jpg"] as $bad) {
            $this->fromImages($user, [$this->completedImage($user)], ['hook' => 'Hook', 'cover' => ['template_id' => $tpl['id'], 'upload_path' => $bad]])
                ->assertStatus(422)->assertJsonValidationErrors('cover.upload_path');
        }

        $id = $this->fromImages($user, [$this->completedImage($user)], ['hook' => 'Hook', 'cover' => ['template_id' => $tpl['id'], 'upload_path' => $path]])
            ->assertCreated()->json('data.id');
        $this->assertSame(['path' => $path], SocialPost::query()->findOrFail($id)->cover['background']);
        $bg = $this->withToken($contentToken)->getJson('/api/v1/worker-jobs')->assertOk()
            ->assertJsonPath('data.request.post_id', $id)->json('data.request.cover.background');
        $this->assertNotEmpty($bg);
    }

    public function test_cover_template_preview_background_is_not_used_by_posts(): void
    {
        $user = $this->creator();
        $other = $this->creator();
        $upload = fn (User $u) => $this->actingAs($u)->post('/api/v1/social/cover-backgrounds', ['image' => UploadedFile::fake()->image('n.jpg', 60, 90)],
            ['Accept' => 'application/json'])->assertCreated()->json('data.upload_path');
        $path = $upload($user);
        $otherPath = $upload($other);
        $tpl = $this->coverTemplate($user);

        $this->actingAs($user)->putJson("/api/v1/creator/cover-templates/{$tpl['id']}", ['background_path' => $otherPath])
            ->assertStatus(422)->assertJsonValidationErrors('background_path');
        $this->actingAs($user)->putJson("/api/v1/creator/cover-templates/{$tpl['id']}", ['background_path' => $path])
            ->assertOk()->assertJsonPath('data.background_path', $path);
        $this->assertNotEmpty($this->actingAs($user)->getJson('/api/v1/creator/cover-templates')->json('data.templates.0.background_url'));
        // Sửa chữ không gửi background_path: giữ ảnh
        $this->actingAs($user)->putJson("/api/v1/creator/cover-templates/{$tpl['id']}", ['label' => 'MỚI'])->assertJsonPath('data.background_path', $path);

        // Ảnh của mẫu chỉ để xem trước: bài vẫn bắt chọn nền riêng, bản chụp không chép ảnh mẫu
        $this->fromImages($user, [$this->completedImage($user)], ['hook' => 'Hook', 'cover' => ['template_id' => $tpl['id']]])
            ->assertStatus(422)->assertJsonValidationErrors('cover.output_id');
        $bg = $this->completedImage($user);
        $id = $this->fromImages($user, [$this->completedImage($user)], ['hook' => 'Hook', 'cover' => ['template_id' => $tpl['id'], ...$bg]])
            ->assertCreated()->json('data.id');
        $this->assertSame($bg['output_id'], SocialPost::query()->findOrFail($id)->cover['background']['output_id']);

        // Ghép 4 cũng có ảnh xem trước (ảnh đã ghép sẵn), worker vẫn ghép 4 ảnh của bài; gửi null: bỏ ảnh
        $this->actingAs($user)->putJson("/api/v1/creator/cover-templates/{$tpl['id']}", ['layout' => 'ghep_4'])->assertJsonPath('data.background_path', $path);
        $id = $this->fromImages($user, [$this->completedImage($user)], ['hook' => 'Hook', 'cover' => ['template_id' => $tpl['id']]])
            ->assertCreated()->json('data.id');
        $this->assertNull(SocialPost::query()->findOrFail($id)->cover['background']);
        $this->actingAs($user)->putJson("/api/v1/creator/cover-templates/{$tpl['id']}", ['background_path' => null])->assertJsonPath('data.background_path', null);
    }

    public function test_manual_post_with_cover_then_ai_writes_content(): void
    {
        $user = $this->creator();
        [, $contentToken] = $this->contentWorker($user);
        $this->actingAs($user)->postJson('/api/v1/creator/cover-templates', ['name' => 'x', 'layout' => 'ghep_4', 'accent_opacity' => 5])
            ->assertStatus(422)->assertJsonValidationErrors('accent_opacity');
        $this->actingAs($user)->postJson('/api/v1/creator/cover-templates', ['name' => 'x', 'layout' => 'ghep_4', 'text_color' => 'red'])
            ->assertStatus(422)->assertJsonValidationErrors('text_color');
        $this->actingAs($user)->postJson('/api/v1/creator/cover-templates', ['name' => 'x', 'layout' => 'ghep_4', 'text_scale' => 200])
            ->assertStatus(422)->assertJsonValidationErrors('text_scale');
        $tpl = $this->coverTemplate($user, ['layout' => 'ghep_4', 'accent_opacity' => 60, 'text_color' => '#ffffff', 'key_color' => '#FF5CA8', 'text_scale' => 120]);
        $this->assertSame(120, $tpl['text_scale']);
        $this->assertSame(100, $this->coverTemplate($user)['text_scale'], 'Không gửi = 100');
        $this->assertSame(60, $tpl['accent_opacity']);
        $this->assertSame('#FFFFFF', $tpl['text_color']);
        // Tạp chí: không có khung chữ, luôn 100; màu nhấn là accent nên bỏ key_color
        $magazine = $this->coverTemplate($user, ['accent_opacity' => 40, 'text_color' => '#FFEE00', 'key_color' => '#000000']);
        $this->assertSame(100, $magazine['accent_opacity']);
        $this->assertSame('#FFEE00', $magazine['text_color']);
        $this->assertNull($magazine['key_color']);
        $id = $this->fromImages($user, [$this->completedImage($user)], [
            'hook' => 'Giày đi Tết', 'cover' => ['template_id' => $tpl['id']], 'ai_content' => true,
        ])->assertCreated()->json('data.id');
        $this->assertSame([], $this->aiCalls, 'AI viết sau khi dựng xong');

        $job = $this->withToken($contentToken)->getJson('/api/v1/worker-jobs')->assertOk()
            ->assertJsonPath('data.request.cover.layout', 'ghep_4')->assertJsonPath('data.request.cover.background', null)
            ->assertJsonPath('data.request.cover.accent_opacity', 60)->assertJsonPath('data.request.cover.text_color', '#FFFFFF')
            ->assertJsonPath('data.request.cover.key_color', '#FF5CA8')->assertJsonPath('data.request.cover.text_scale', 120)->json('data');
        $this->withToken($contentToken)->post("/api/v1/worker-jobs/{$job['id']}", ['status' => 'completed',
            'files' => [UploadedFile::fake()->image('a.jpg', 32, 32), UploadedFile::fake()->image('b.jpg', 32, 32)]],
            ['Accept' => 'application/json'])->assertOk();

        $this->assertCount(1, $this->aiCalls);
        $post = SocialPost::query()->findOrFail($id);
        $this->assertSame(SocialPostStatus::PendingReview, $post->status);
        $this->assertSame('Lột xác ảnh sản phẩm', $post->title);
    }

    public function test_manual_post_with_cover_validates(): void
    {
        $user = $this->creator();
        $this->contentWorker($user);
        $tpl = $this->coverTemplate($user, ['sample_keys' => ['top_n']]);
        $a = $this->completedImage($user);
        $bg = $this->completedImage($user);
        $cover = ['template_id' => $tpl['id'], ...$bg];

        $this->fromImages($user, [$a], ['cover' => $cover])->assertStatus(422)->assertJsonValidationErrors('hook');
        $this->fromImages($user, [$a], ['hook' => 'H', 'cover' => $cover])
            ->assertStatus(422)->assertJsonValidationErrors('cover.template_id'); // mẫu chưa gắn "Ảnh thường"
        $this->fromImages($user, [$a], ['hook' => 'H', 'sample_key' => 'top_n', 'cover' => $cover])
            ->assertStatus(422)->assertJsonValidationErrors('images'); // Top N cần 7 - 9 ảnh
        $this->fromImages($user, [$a], ['hook' => 'H', 'sample_key' => 'lookbook', 'cover' => $cover])
            ->assertStatus(422)->assertJsonValidationErrors('sample_key');

        $this->actingAs($user)->putJson("/api/v1/creator/cover-templates/{$tpl['id']}", ['sample_keys' => ['anh_thuong']])->assertOk();
        $this->fromImages($user, [$a], ['hook' => 'H', 'cover' => ['template_id' => $tpl['id']]])
            ->assertStatus(422)->assertJsonValidationErrors('cover.output_id'); // tạp chí cần ảnh nền
        $this->fromImages($user, [$a], ['hook' => 'H', 'cover' => ['template_id' => $tpl['id'], ...$a]])
            ->assertStatus(422)->assertJsonValidationErrors('cover.output_id'); // nền trùng ảnh slide
        $this->assertSame(0, SocialPost::query()->count());
    }
}
