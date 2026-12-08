<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Generation;
use App\Models\GenerationOutput;
use App\Models\ImageBatch;
use App\Models\Product;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Worker tạo video: GET /api/v1/video-images?count=N lấy ảnh ngẫu nhiên của 1 sản phẩm trong các lô của shop gắn với worker. */
class WorkerVideoImageTest extends TestCase
{
    private function product(User $owner, string $name = 'SP'): Product
    {
        return Product::query()->create(['user_id' => $owner->id, 'name' => $name]);
    }

    /** Lô 1 mẫu, $quantity ảnh đã tạo xong, gắn sản phẩm $product (null = lô tạo tay). */
    private function completedBatch(User $user, int $quantity, ?Product $product = null): ImageBatch
    {
        $id = $this->actingAs($user)->post('/api/v1/image-batches', [
            'items' => [[
                'creative_id' => $this->publishedCreative($this->creator())->id,
                'quantity' => $quantity,
                'inputs' => ['anh_san_pham' => UploadedFile::fake()->image('product.png', 64, 64), 'aspectRatio' => '1:1'],
            ]],
            'idempotency_key' => (string) Str::uuid(),
            'product_id' => $product?->id,
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $this->runWorker(array_fill(0, $quantity, null));

        return ImageBatch::query()->findOrFail($id);
    }

    /** @return array{0: Worker, 1: string} */
    private function videoWorker(?User $user): array
    {
        [$worker, $token] = Worker::register('video-'.Str::random(6), Worker::TYPE_PUBLISH);
        if ($user) {
            $worker->users()->attach($user->id);
            // Worker thuộc 1 kênh; ảnh đã tạo của shop (chưa gắn kênh) coi như tạo cho kênh này (bai-dang-theo-kenh.txt)
            $channel = $this->channelFor($user, $worker);
            Generation::query()->where('user_id', $user->id)->whereNull('channel_id')->update(['channel_id' => $channel->id]);
        }

        return [$worker, $token];
    }

    private function images(string $token, int $count)
    {
        return $this->withToken($token)->getJson("/api/v1/video-images?count={$count}");
    }

    private function admin(): User
    {
        $admin = $this->buyer();
        $admin->forceFill(['role' => 'admin'])->save();

        return $admin;
    }

    public function test_returns_exact_count_of_shop_images(): void
    {
        $shop = $this->buyer();
        $product = $this->product($shop);
        $this->completedBatch($shop, 2, $product);
        $this->completedBatch($shop, 1, $product);
        [, $token] = $this->videoWorker($shop);

        $data = $this->images($token, 3)->assertOk()
            ->assertJsonPath('data.account.id', $shop->id)
            ->assertJsonPath('data.product.id', $product->id)
            ->assertJsonCount(3, 'data.images')
            ->json('data.images');

        $this->assertCount(3, array_unique(array_column($data, 'id')));
        foreach ($data as $image) {
            $this->assertNotEmpty($image['url']);
        }
        // Ảnh dùng lại được: xin tiếp vẫn có
        $this->images($token, 2)->assertOk()->assertJsonCount(2, 'data.images');
    }

    public function test_disabled_images_are_not_sent_to_worker(): void
    {
        $shop = $this->buyer();
        $batch = $this->completedBatch($shop, 3, $this->product($shop));
        $image = $batch->images()->firstOrFail();
        $this->actingAs($shop)->postJson("/api/v1/generations/{$image->generation_id}/outputs/{$image->output_id}/disable")
            ->assertNoContent();
        [, $token] = $this->videoWorker($shop);

        $this->images($token, 3)->assertStatus(422)->assertJsonFragment(['available' => 2]);
        $ids = array_column($this->images($token, 2)->assertOk()->json('data.images'), 'id');
        $this->assertNotContains($image->output_id, $ids);

        // Lô vẫn hiển thị đủ ảnh, ảnh đã tắt có cờ disabled
        $this->actingAs($shop)->getJson("/api/v1/image-batches/{$batch->id}")->assertOk()
            ->assertJsonCount(3, 'data.images')
            ->assertJsonPath('data.images.0.disabled', true);
    }

    public function test_not_enough_images_reports_available(): void
    {
        $shop = $this->buyer();
        $this->completedBatch($shop, 2, $this->product($shop, 'A'));
        $this->completedBatch($shop, 1, $this->product($shop, 'B'));
        [, $token] = $this->videoWorker($shop);

        // Tổng 3 ảnh nhưng không sản phẩm nào đủ 3
        $this->images($token, 3)->assertStatus(422)->assertJsonFragment(['NOT_ENOUGH_IMAGES']);
        $this->images($token, 3)->assertJsonFragment(['available' => 2]);
    }

    public function test_only_images_of_assigned_shop(): void
    {
        $owner = $this->buyer();
        $other = $this->buyer();

        $product = $this->product($owner);
        $batches = [$this->completedBatch($owner, 1, $product), $this->completedBatch($owner, 1, $product)];
        $this->completedBatch($other, 2, $this->product($other));

        $expected = collect($batches)->flatMap(fn (ImageBatch $b) => $b->images()->pluck('output_id'))->sort()->values()->all();

        [, $token] = $this->videoWorker($owner);
        $ids = collect($this->images($token, 2)->assertOk()->json('data.images'))->pluck('id')->sort()->values()->all();
        $this->assertSame($expected, $ids);
        $this->images($token, 3)->assertStatus(422);
    }

    public function test_images_come_from_a_single_product(): void
    {
        $shop = $this->buyer();
        $a = $this->product($shop, 'A');
        $b = $this->product($shop, 'B');
        $idsOf = fn (Product $p) => GenerationOutput::query()
            ->whereHas('generation', fn ($q) => $q->where('product_id', $p->id))->pluck('id')->all();
        $this->completedBatch($shop, 2, $a);
        $this->completedBatch($shop, 2, $b);
        $this->completedBatch($shop, 1, $this->product($shop, 'C')); // không đủ 2 ảnh -> không bao giờ được chọn
        [, $token] = $this->videoWorker($shop);

        $seen = [];
        for ($i = 0; $i < 10; $i++) {
            $response = $this->images($token, 2)->assertOk();
            $productId = $response->json('data.product.id');
            $this->assertContains($productId, [$a->id, $b->id]);
            $expected = $idsOf($productId === $a->id ? $a : $b);
            foreach ($response->json('data.images') as $image) {
                $this->assertContains($image['id'], $expected);
            }
            $seen[$productId] = true;
        }
        $this->assertNotEmpty($seen);
    }

    public function test_batches_without_product_are_ignored(): void
    {
        $shop = $this->buyer();
        $this->completedBatch($shop, 3); // lô tạo tay
        [, $token] = $this->videoWorker($shop);

        $this->images($token, 1)->assertStatus(422)->assertJsonFragment(['available' => 0]);
    }

    public function test_worker_without_video_account_is_rejected(): void
    {
        [, $token] = $this->videoWorker(null);
        $this->images($token, 1)->assertStatus(409)->assertJsonFragment(['VIDEO_ACCOUNT_NOT_ASSIGNED']);
        $this->withoutToken()->getJson('/api/v1/video-images?count=1')->assertStatus(401);
    }

    public function test_count_is_validated(): void
    {
        [, $token] = $this->videoWorker($this->buyer());
        $this->images($token, 0)->assertStatus(422)->assertJsonValidationErrors('count');
        $this->withToken($token)->getJson('/api/v1/video-images')->assertStatus(422)->assertJsonValidationErrors('count');
        $this->images($token, 51)->assertStatus(422)->assertJsonValidationErrors('count');
    }

    public function test_worker_with_many_shops_must_choose_shop(): void
    {
        $shop = $this->creator();
        $shop2 = $this->creator();
        [$worker, $token] = $this->videoWorker($shop);
        $worker->users()->attach($shop2->id);

        $this->withToken($token)->getJson('/api/v1/video-images?count=1')->assertStatus(422)->assertJsonValidationErrors('user_id');
        $this->withToken($token)->getJson('/api/v1/video-images?count=1&user_id='.$this->creator()->id)
            ->assertStatus(422)->assertJsonValidationErrors('user_id');
        // Shop chưa có sản phẩm đủ ảnh: qua bước chọn shop, báo thiếu ảnh
        $this->withToken($token)->getJson("/api/v1/video-images?count=1&user_id={$shop->id}")->assertStatus(422)
            ->assertJsonPath('code', 'NOT_ENOUGH_IMAGES');
        // Worker không thuộc kênh nào của shop 2 (bai-dang-theo-kenh.txt)
        $this->withToken($token)->getJson("/api/v1/video-images?count=1&user_id={$shop2->id}")->assertStatus(409)
            ->assertJsonPath('code', 'WORKER_NO_CHANNEL');
    }

    public function test_only_images_of_worker_channel(): void
    {
        $shop = $this->buyer();
        $product = $this->product($shop);
        $this->completedBatch($shop, 2, $product);
        [$worker, $token] = $this->videoWorker($shop);
        $this->images($token, 2)->assertOk();

        // Ảnh chuyển sang kênh khác / bỏ kênh: worker không lấy được nữa
        $other = $this->channelFor($shop);
        Generation::query()->where('user_id', $shop->id)->update(['channel_id' => $other->id]);
        $this->images($token, 1)->assertStatus(422)->assertJsonFragment(['available' => 0]);
        Generation::query()->where('user_id', $shop->id)->update(['channel_id' => null]);
        $this->images($token, 1)->assertStatus(422)->assertJsonFragment(['available' => 0]);
    }
}
