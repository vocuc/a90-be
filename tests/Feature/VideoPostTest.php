<?php

namespace Tests\Feature;

use App\Enums\OutputStatus;
use App\Models\Channel;
use App\Models\Generation;
use App\Models\GenerationOutput;
use App\Models\ImageBatch;
use App\Models\Product;
use App\Models\SocialPost;
use App\Models\User;
use App\Models\VideoTemplate;
use App\Models\Worker;
use App\Services\Social\SocialContentWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Bài đăng video có lịch (note/lap-lich-worker.txt, note/gop-luong-dang-bai.txt ở repo frontend). */
class VideoPostTest extends TestCase
{
    public ?array $aiResult = ['title' => 'Video mới', 'content' => 'Nội dung video', 'hashtags' => []];

    public int $aiCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai90.social.ai_content' => true]);
        $this->app->instance(SocialContentWriter::class, new class($this) implements SocialContentWriter
        {
            public function __construct(private VideoPostTest $test) {}

            public function write(array $request, array $images): ?array
            {
                $this->test->aiCalls++;

                return $this->test->aiResult;
            }
        });
    }

    // ---- Helpers ----

    private function template(User $shop, int $imageCount, string $name = 'Mẫu'): VideoTemplate
    {
        return VideoTemplate::query()->create([
            'user_id' => $shop->id, 'name' => $name, 'video_url' => 'https://www.tiktok.com/@a/video/1', 'image_count' => $imageCount,
        ]);
    }

    /** Sản phẩm có $images ảnh đã tạo xong (1 lô gắn sản phẩm). */
    private function productWithImages(User $shop, int $images, string $name = 'SP'): Product
    {
        $product = Product::query()->create(['user_id' => $shop->id, 'name' => $name]);
        $id = $this->actingAs($shop)->post('/api/v1/image-batches', [
            'items' => [[
                'creative_id' => $this->publishedCreative($this->creator())->id,
                'quantity' => $images,
                'inputs' => ['anh_san_pham' => UploadedFile::fake()->image('p.png', 64, 64), 'aspectRatio' => '1:1'],
            ]],
            'idempotency_key' => (string) Str::uuid(),
            'product_id' => $product->id,
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->runWorker(array_fill(0, $images, null));
        // Ảnh tạo cho kênh mặc định của shop (a90-fe note/bai-dang-theo-kenh.txt)
        Generation::query()->where('product_id', $product->id)->update(['channel_id' => $this->shopChannel($shop)->id]);

        return $product;
    }

    /** @var array<int, array{0: Worker, 1: string}> worker của kênh mặc định chưa được worker() trả ra */
    private array $shopWorkers = [];

    /** Kênh mặc định của shop (kênh có worker đầu tiên; chưa có thì tạo kèm worker đăng bài). */
    private function shopChannel(User $shop): Channel
    {
        $channel = Channel::query()->where('user_id', $shop->id)->whereNotNull('worker_id')->orderBy('id')->first();
        if ($channel) {
            return $channel;
        }
        $this->shopWorkers[$shop->id] = $pair = $this->newWorker($shop, true);

        return Channel::query()->where('worker_id', $pair[0]->id)->firstOrFail();
    }

    private function channelIdOf(Worker $worker): int
    {
        return (int) Channel::query()->where('worker_id', $worker->id)->value('id');
    }

    /** Worker đăng bài gắn cho shop: [worker, token]. Kênh mặc định đã tạo trước thì trả worker của kênh đó. */
    private function worker(User $shop, bool $assigned = true): array
    {
        if ($assigned && isset($this->shopWorkers[$shop->id])) {
            $pair = $this->shopWorkers[$shop->id];
            unset($this->shopWorkers[$shop->id]);

            return $pair;
        }

        return $this->newWorker($shop, $assigned);
    }

    private function newWorker(User $shop, bool $assigned): array
    {
        [$worker, $token] = Worker::register('may-'.Str::random(5), Worker::TYPE_PUBLISH);
        if ($assigned) {
            $worker->users()->attach($shop->id);
            // Mọi bài thuộc 1 kênh: worker đăng bài phải thuộc 1 kênh của shop
            $this->channelFor($shop, $worker);
        }

        return [$worker, $token];
    }

    private function auto(User $shop, Worker $worker, array $extra = []): TestResponse
    {
        return $this->actingAs($shop)->postJson('/api/v1/social/video-posts/auto', [
            'channel_id' => $this->channelIdOf($worker),
            'count' => 3,
            'first_at' => now()->addHour()->toIso8601String(),
            'gap_min' => 40,
            'gap_max' => 60,
            'idempotency_key' => (string) Str::uuid(),
            ...$extra,
        ]);
    }

    private function nextJob(string $token): TestResponse
    {
        return $this->withToken($token)->getJson('/api/v1/worker-jobs');
    }

    private function submit(string $token, int $jobId, array $body = ['status' => 'completed']): TestResponse
    {
        return $this->withToken($token)->postJson("/api/v1/worker-jobs/{$jobId}", $body);
    }

    /** Tạo 1 lô phối đồ ($images ảnh) cho sản phẩm và coi như worker đã làm xong mọi ảnh. */
    private function outfitImages(User $shop, Product $product, int $images): void
    {
        $product->images()->create(['field_key' => 'anh_san_pham', 'path' => 'products/giay.png', 'position' => 1]);
        [$worker] = Worker::register('phoi-do-'.Str::random(6), Worker::TYPE_OUTFIT);
        $worker->users()->attach($shop->id);
        $this->actingAs($shop)->postJson('/api/v1/image-batches/auto', [
            'mode' => 'outfit', 'count' => 1, 'images_per_batch' => $images,
            'worker_id' => $worker->id, 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
        GenerationOutput::query()
            ->whereHas('generation', fn ($q) => $q->whereIn('kind', Generation::OUTFIT_KINDS))
            ->update(['status' => OutputStatus::Completed, 'image_path' => 'outputs/outfit.png']);
    }

    // ---- Tests ----

    public function test_video_only_uses_images_of_chosen_channel(): void
    {
        // a90-fe note/bai-dang-theo-kenh.txt: ảnh của kênh khác / chưa gắn kênh không dùng cho video
        $shop = $this->creator();
        $template = $this->template($shop, 2);
        $product = $this->productWithImages($shop, 2);
        [$worker] = $this->worker($shop);
        [$other] = $this->newWorker($shop, true);
        $otherId = $this->channelIdOf($other);

        // Ô chọn ảnh: kênh khác không thấy ảnh; thiếu channel_id -> 422
        $this->actingAs($shop)->getJson("/api/v1/social/video-posts/images?channel_id={$otherId}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/social/video-posts/images?product_id={$product->id}")->assertStatus(422)->assertJsonValidationErrors('channel_id');

        // Tự động ở kênh khác: không sản phẩm nào đủ ảnh của kênh
        $this->auto($shop, $other, ['count' => 1])->assertStatus(422)->assertJsonPath('code', 'VIDEO_NOT_ENOUGH_IMAGES');

        // Tạo tay ở kênh khác với ảnh kênh mặc định -> 422 từng ảnh
        $images = array_map(fn ($i) => ['generation_id' => $i['generation_id'], 'output_id' => $i['output_id']],
            $this->getJson("/api/v1/social/video-posts/images?channel_id={$this->channelIdOf($worker)}")->json('data'));
        $body = [
            'channel_id' => $otherId, 'platforms' => ['tiktok'], 'video_template_id' => $template->id,
            'images' => $images, 'scheduled_at' => now()->addHour()->toIso8601String(), 'idempotency_key' => (string) Str::uuid(),
        ];
        $this->postJson('/api/v1/social/video-posts', $body)->assertStatus(422)
            ->assertJsonValidationErrors(['images.0' => 'không thuộc kênh', 'images.1']);

        // Đúng kênh: tạo được; sửa sang kênh khác -> 422
        $id = $this->postJson('/api/v1/social/video-posts', ['channel_id' => $this->channelIdOf($worker)] + $body)->assertCreated()->json('data.id');
        $post = SocialPost::query()->findOrFail($id);
        $this->assertSame($this->channelIdOf($worker), $post->channel_id);
        $this->assertSame($worker->id, $post->worker_id);
        $this->putJson("/api/v1/social/video-posts/{$id}", $body)->assertStatus(422)
            ->assertJsonValidationErrors(['channel_id' => 'không đổi kênh được']);
    }

    public function test_outfit_images_are_not_used_for_video(): void
    {
        $shop = $this->creator();
        $product = $this->productWithImages($shop, 2);
        $this->outfitImages($shop, $product, 3);
        $outfit = GenerationOutput::query()->whereHas('generation', fn ($q) => $q->where('kind', Generation::KIND_OUTFIT))->firstOrFail();

        // Ô chọn ảnh: chỉ 2 ảnh creative, theo sản phẩm lẫn "Tất cả ảnh"
        $this->actingAs($shop)->getJson("/api/v1/social/video-posts/images?product_id={$product->id}&channel_id={$this->shopChannel($shop)->id}")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/social/video-posts/images?channel_id={$this->shopChannel($shop)->id}")->assertOk()->assertJsonCount(2, 'data');

        // Tự động: template 3 ảnh không đủ ảnh (ảnh phối đồ không tính)
        $this->template($shop, 3);
        [$worker] = $this->worker($shop);
        $this->auto($shop, $worker, ['count' => 1])->assertStatus(422)->assertJsonPath('code', 'VIDEO_NOT_ENOUGH_IMAGES');

        // Tạo tay gửi ảnh phối đồ -> 422
        $template = $this->template($shop, 1, 'Một ảnh');
        $this->postJson('/api/v1/social/video-posts', [
            'channel_id' => $this->channelIdOf($worker),
            'platforms' => ['tiktok'],
            'video_template_id' => $template->id,
            'images' => [['generation_id' => $outfit->generation_id, 'output_id' => $outfit->id]],
            'scheduled_at' => now()->addHour()->toIso8601String(),
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422)->assertJsonValidationErrors('images.0');
    }

    public function test_auto_creates_scheduled_video_posts_with_ai_content(): void
    {
        $shop = $this->creator();
        $template = $this->template($shop, 2, 'Mở hộp');
        $this->template($shop, 5, 'Quá nhiều ảnh'); // không sản phẩm nào đủ 5 ảnh -> không được chọn
        $product = $this->productWithImages($shop, 3);
        [$worker] = $this->worker($shop);
        $firstAt = now()->addHour()->startOfMinute();

        $data = $this->auto($shop, $worker, ['first_at' => $firstAt->toIso8601String()])->assertCreated()->json('data');
        $this->assertSame(3, $data['created']);
        $this->assertNull($data['stopped']);

        $posts = SocialPost::query()->whereIn('id', $data['post_ids'])->orderBy('id')->get();
        $this->assertTrue($posts[0]->scheduled_at->equalTo($firstAt));
        foreach ($posts as $i => $post) {
            $this->assertSame('video', $post->type);
            $this->assertSame('queued', $post->status->value);
            $this->assertSame('Video mới', $post->title);
            $this->assertSame($template->id, $post->video_template_id);
            $this->assertSame(2, $post->video_image_count);
            $this->assertSame($product->id, $post->product_id);
            $this->assertSame($worker->id, $post->worker_id);
            $this->assertSame(2, $post->images()->count());
            // Không chọn nền tảng: mặc định TikTok
            $this->assertSame(['tiktok'], $post->platforms);
            $this->assertSame('queued', $post->tiktok_status->value);
            if ($i > 0) {
                $gap = $posts[$i - 1]->scheduled_at->diffInMinutes($post->scheduled_at);
                $this->assertTrue($gap >= 40 && $gap <= 60, "Khoảng cách {$gap} phút");
            }
        }

        // Danh sách bài đăng chung, lọc được bài video
        $this->getJson('/api/v1/social/posts?type=video')->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.type', 'video')
            ->assertJsonPath('data.0.video.template.name', 'Mở hộp')
            ->assertJsonPath('data.0.video.worker.id', $worker->id)
            ->assertJsonPath('data.0.video.product.id', $product->id);
    }

    public function test_auto_uses_newest_unused_images_first_then_used_ones(): void
    {
        $shop = $this->creator();
        $this->template($shop, 2);
        $product = $this->productWithImages($shop, 5);
        [$worker] = $this->worker($shop);
        // Ảnh cũ nhất -> mới nhất
        $ids = GenerationOutput::query()->whereHas('generation', fn ($q) => $q->where('product_id', $product->id))
            ->orderBy('id')->pluck('id')->all();
        foreach ($ids as $i => $id) {
            GenerationOutput::query()->whereKey($id)->update(['created_at' => now()->subMinutes(10 - $i)]);
        }
        [$o1, $o2, $o3, $o4, $o5] = $ids;

        $data = $this->auto($shop, $worker, ['count' => 3])->assertCreated()->json('data');
        $images = fn (int $postId) => SocialPost::query()->find($postId)->images()->pluck('output_id')->all();

        $this->assertSame([$o5, $o4], $images($data['post_ids'][0]));
        $this->assertSame([$o3, $o2], $images($data['post_ids'][1]));
        // Còn 1 ảnh chưa dùng, thiếu 1 thì lấy ảnh đã dùng (ít lần, mới nhất)
        $this->assertSame([$o1, $o5], $images($data['post_ids'][2]));
    }

    public function test_auto_skips_inactive_products(): void
    {
        $shop = $this->creator();
        $this->template($shop, 1);
        $off = $this->productWithImages($shop, 3, 'Đã tắt');
        $off->update(['is_active' => false]);
        [$worker, $token] = $this->worker($shop);

        // Chỉ có sản phẩm đang tắt: không có sản phẩm nào để tạo
        $this->auto($shop, $worker)->assertStatus(422)->assertJsonPath('code', 'VIDEO_NOT_ENOUGH_IMAGES');
        $this->withToken($token)->getJson('/api/v1/video-images?count=1')->assertStatus(422)->assertJsonPath('code', 'NOT_ENOUGH_IMAGES');

        // Có thêm sản phẩm đang hoạt động: mọi bài đều dùng sản phẩm đó
        $on = $this->productWithImages($shop, 1, 'Đang bật');
        $data = $this->auto($shop, $worker)->assertCreated()->json('data');
        $this->assertSame(3, $data['created']);
        $this->assertSame([$on->id], SocialPost::query()->whereIn('id', $data['post_ids'])->distinct()->pluck('product_id')->all());
        $this->withToken($token)->getJson('/api/v1/video-images?count=1')->assertOk()->assertJsonPath('data.product.id', $on->id);
    }

    public function test_reports_reasons_when_nothing_can_be_created(): void
    {
        $shop = $this->creator();
        [$worker] = $this->worker($shop);

        $this->auto($shop, $worker)->assertStatus(422)->assertJsonPath('code', 'VIDEO_NO_TEMPLATE');
        $this->template($shop, 2);
        $this->auto($shop, $worker)->assertStatus(422)->assertJsonPath('code', 'VIDEO_NOT_ENOUGH_IMAGES');
        $this->productWithImages($shop, 2);
        $key = (string) Str::uuid();
        $created = $this->auto($shop, $worker, ['idempotency_key' => $key])->assertCreated()->json('data.created');
        $this->assertGreaterThan(0, $created);
        // Gửi lại cùng key: không tạo thêm
        $this->auto($shop, $worker, ['idempotency_key' => $key])->assertCreated()->assertJsonPath('data.created', $created);
        $this->assertSame($created, SocialPost::query()->where('type', 'video')->count());
    }

    public function test_time_with_offset_is_stored_correctly(): void
    {
        $shop = $this->creator();
        $this->template($shop, 1);
        $this->productWithImages($shop, 1);
        [$worker] = $this->worker($shop);

        $id = $this->auto($shop, $worker, ['count' => 1, 'first_at' => '2030-01-01T09:00:00+07:00'])->json('data.post_ids.0');

        $this->assertSame('2030-01-01 02:00:00', SocialPost::query()->findOrFail($id)->scheduled_at->utc()->format('Y-m-d H:i:s'));
        $this->getJson("/api/v1/social/posts/{$id}")->assertJsonPath('data.video.scheduled_at', '2030-01-01T02:00:00.000000Z');
    }

    public function test_worker_claims_only_due_posts_then_publishes(): void
    {
        $shop = $this->creator();
        $this->template($shop, 2);
        $this->productWithImages($shop, 2);
        [$worker, $token] = $this->worker($shop);
        [, $otherToken] = $this->worker($this->creator());
        $id = $this->auto($shop, $worker, ['count' => 1])->json('data.post_ids.0');

        // Chưa tới giờ
        $this->nextJob($token)->assertNoContent();

        $this->travel(2)->hours();
        $this->nextJob($otherToken)->assertNoContent();
        $job = $this->nextJob($token)->assertOk()
            ->assertJsonPath('data.type', 'publish')->assertJsonPath('data.request.type', 'video')
            ->assertJsonPath('data.request.platforms', ['tiktok'])
            ->assertJsonPath('data.request.post_id', $id)
            ->assertJsonPath('data.request.title', 'Video mới')
            ->assertJsonPath('data.request.template.image_count', 2)
            ->assertJsonCount(2, 'data.request.images')
            ->json('data');
        $this->getJson("/api/v1/social/posts/{$id}")->assertJsonPath('data.status', 'publishing');
        $this->nextJob($token)->assertNoContent();

        // Worker đã nhận: không sửa / xoá được
        $this->actingAs($shop)->deleteJson("/api/v1/social/posts/{$id}")->assertStatus(409);

        $this->submit($token, $job['id'], ['status' => 'completed', 'post_url' => 'https://www.tiktok.com/@shop/video/2'])->assertOk();
        $this->actingAs($shop)->getJson("/api/v1/social/posts/{$id}")
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.platforms.tiktok.status', 'published');
    }

    public function test_auto_posts_to_chosen_platforms_in_one_job(): void
    {
        $shop = $this->creator();
        $this->template($shop, 1);
        $this->productWithImages($shop, 1);
        [$worker, $token] = $this->worker($shop);
        $this->auto($shop, $worker, ['platforms' => ['youtube']])->assertStatus(422)->assertJsonValidationErrors('platforms.0');
        $id = $this->auto($shop, $worker, [
            'count' => 1, 'platforms' => ['tiktok', 'facebook'], 'first_at' => now()->subMinute()->toIso8601String(),
        ])->json('data.post_ids.0');

        $job = $this->nextJob($token)->assertOk()
            ->assertJsonPath('data.request.platforms', ['tiktok', 'facebook'])
            ->assertJsonMissingPath('data.request.account')
            ->json('data');
        $this->submit($token, $job['id'])->assertOk();
        $this->actingAs($shop)->getJson("/api/v1/social/posts/{$id}")
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.platforms.tiktok.status', 'published')
            ->assertJsonPath('data.platforms.facebook.status', 'published');
    }

    public function test_manual_create_one_post_with_chosen_template_product_images(): void
    {
        $shop = $this->creator();
        $template = $this->template($shop, 2, 'Thủ công');
        $off = $this->template($shop, 2, 'Đã tắt');
        $off->update(['is_enabled' => false]);
        $product = $this->productWithImages($shop, 3);
        [$worker, $token] = $this->worker($shop);
        $images = array_map(
            fn ($i) => ['generation_id' => $i['generation_id'], 'output_id' => $i['output_id']],
            $this->actingAs($shop)->getJson("/api/v1/social/video-posts/images?product_id={$product->id}&channel_id={$this->shopChannel($shop)->id}")->json('data'),
        );
        $body = [
            'channel_id' => $this->channelIdOf($worker),
            'platforms' => ['tiktok'],
            'video_template_id' => $template->id,
            'product_id' => $product->id,
            'images' => array_slice($images, 0, 2),
            'scheduled_at' => now()->subMinute()->toIso8601String(),
            'idempotency_key' => (string) Str::uuid(),
        ];

        // Sai số ảnh / template đã tắt / thiếu worker
        $this->postJson('/api/v1/social/video-posts', ['images' => $images] + $body)->assertStatus(422)->assertJsonValidationErrors('images');
        $this->postJson('/api/v1/social/video-posts', ['video_template_id' => $off->id] + $body)->assertStatus(422)->assertJsonValidationErrors('video_template_id');
        $this->postJson('/api/v1/social/video-posts', ['channel_id' => null] + $body)->assertStatus(422)->assertJsonValidationErrors('channel_id');
        $this->postJson('/api/v1/social/video-posts', ['platforms' => []] + $body)->assertStatus(422)->assertJsonValidationErrors('platforms');

        $id = $this->postJson('/api/v1/social/video-posts', $body)->assertCreated()
            ->assertJsonPath('data.type', 'video')
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.title', 'Video mới')
            ->assertJsonPath('data.video.template.id', $template->id)
            ->assertJsonPath('data.video.product.id', $product->id)
            ->assertJsonPath('data.image_count', 2)
            ->json('data.id');
        // Gửi lại cùng key: không tạo thêm
        $this->postJson('/api/v1/social/video-posts', $body)->assertCreated()->assertJsonPath('data.id', $id);

        $this->nextJob($token)->assertOk()->assertJsonPath('data.request.post_id', $id)->assertJsonCount(2, 'data.request.images');
        $this->assertSame(1, SocialPost::query()->where('type', 'video')->count());
    }

    public function test_failed_post_can_be_edited_and_retried(): void
    {
        $shop = $this->creator();
        $first = $this->template($shop, 2, 'A');
        $second = $this->template($shop, 1, 'B');
        $product = $this->productWithImages($shop, 3);
        [$worker, $token] = $this->worker($shop);
        $id = $this->auto($shop, $worker, ['count' => 1, 'first_at' => now()->subMinute()->toIso8601String()])->json('data.post_ids.0');
        $post = SocialPost::query()->findOrFail($id);
        $template = $post->video_template_id === $first->id ? $second : $first;

        $job = $this->nextJob($token)->json('data');
        $this->submit($token, $job['id'], ['status' => 'failed', 'error_code' => 'RENDER_FAILED'])->assertOk();
        $this->actingAs($shop)->getJson("/api/v1/social/posts/{$id}")
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.last_error.code', SocialPost::PUBLISH_FAILED);

        // Sửa: số ảnh phải bằng số ảnh template
        $images = $this->actingAs($shop)->getJson("/api/v1/social/video-posts/images?product_id={$product->id}&channel_id={$this->shopChannel($shop)->id}")->assertOk()->json('data');
        $body = [
            'channel_id' => $this->channelIdOf($worker),
            'platforms' => ['tiktok', 'instagram'],
            'video_template_id' => $template->id,
            'product_id' => $product->id,
            'images' => array_map(fn ($i) => ['generation_id' => $i['generation_id'], 'output_id' => $i['output_id']], $images),
            'scheduled_at' => now()->addDay()->toIso8601String(),
            'title' => 'Sửa tay',
            'hashtags' => ['giay'],
        ];
        $body['images'] = array_slice($body['images'], 0, $template->image_count + 1);
        $this->putJson("/api/v1/social/video-posts/{$id}", $body)->assertStatus(422)->assertJsonValidationErrors('images');
        $body['images'] = array_slice($body['images'], 0, $template->image_count);
        $this->putJson("/api/v1/social/video-posts/{$id}", $body)->assertOk()
            ->assertJsonPath('data.title', 'Sửa tay')
            ->assertJsonPath('data.hashtags', ['giay'])
            ->assertJsonPath('data.video.template.id', $template->id)
            ->assertJsonPath('data.image_count', $template->image_count)
            ->assertJsonPath('data.selected_platforms', ['tiktok', 'instagram'])
            ->assertJsonPath('data.status', 'pending_review');

        // Đăng lại: về chờ tới giờ (ngày mai)
        $this->postJson("/api/v1/social/video-posts/{$id}/retry")->assertOk()->assertJsonPath('data.status', 'queued')->assertJsonPath('data.last_error', null);
        $this->nextJob($token)->assertNoContent();
        $this->travel(2)->days();
        $this->nextJob($token)->assertOk()
            ->assertJsonPath('data.request.title', 'Sửa tay')
            ->assertJsonPath('data.request.platforms', ['tiktok', 'instagram']);
    }

    public function test_recreate_while_worker_silent_and_old_result_rejected(): void
    {
        $shop = $this->creator();
        $this->template($shop, 1);
        $this->productWithImages($shop, 1);
        [$worker, $token] = $this->worker($shop);
        $id = $this->auto($shop, $worker, ['count' => 1, 'first_at' => now()->subMinute()->toIso8601String()])->json('data.post_ids.0');
        $old = $this->nextJob($token)->json('data.id');

        // Không hết hạn: sweep không đụng tới
        $this->travel(3)->hours();
        $this->artisan('social:sweep')->assertSuccessful();
        $this->actingAs($shop)->getJson("/api/v1/social/posts/{$id}")->assertJsonPath('data.status', 'publishing');

        $this->postJson("/api/v1/social/video-posts/{$id}/retry")->assertOk()->assertJsonPath('data.status', 'queued');
        $this->submit($token, $old)->assertStatus(409)->assertJsonPath('code', 'JOB_NOT_ASSIGNED');
        $new = $this->nextJob($token)->assertOk()->json('data.id');
        $this->assertNotSame($old, $new);
    }

    public function test_queued_post_editable_and_deletable_and_rules(): void
    {
        $shop = $this->creator();
        $this->template($shop, 1);
        $this->productWithImages($shop, 1);
        [$worker] = $this->worker($shop);
        [, $unassignedToken] = $this->worker($shop, assigned: false);
        $id = $this->auto($shop, $worker, ['count' => 1, 'first_at' => now()->subMinute()->toIso8601String()])->json('data.post_ids.0');

        // Chưa lỗi / worker chưa nhận thì không "đăng lại"
        $this->postJson("/api/v1/social/video-posts/{$id}/retry")->assertStatus(409);

        // Worker không gắn shop: không nhận được bài nào
        $this->nextJob($unassignedToken)->assertNoContent();

        // Worker không gắn cho shop
        [$foreign] = $this->worker($this->creator());
        $this->actingAs($shop)->postJson('/api/v1/social/video-posts/auto', [
            'channel_id' => $this->channelIdOf($foreign), 'count' => 1, 'first_at' => now()->toIso8601String(), 'gap_min' => 50, 'gap_max' => 40,
            'idempotency_key' => 'k1',
        ])->assertStatus(422)->assertJsonValidationErrors('gap_max');
        $this->auto($shop, $foreign)->assertStatus(422)->assertJsonValidationErrors('channel_id');

        $this->deleteJson("/api/v1/social/posts/{$id}")->assertNoContent();

        // Chưa mở cửa hàng
        $this->actingAs($this->buyer())->postJson('/api/v1/social/video-posts/auto', [])->assertForbidden();
    }
}
