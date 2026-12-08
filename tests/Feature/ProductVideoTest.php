<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVideo;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Video tài nguyên của sản phẩm (trang Tài nguyên sản phẩm, tab Video): chủ shop tự tải lên, lọc theo kênh, xoá. */
class ProductVideoTest extends TestCase
{
    private function product(User $owner): Product
    {
        $id = $this->actingAs($owner)->post('/api/v1/creator/products', [
            'name' => 'Giày batman',
            'images' => [['file' => UploadedFile::fake()->image('giay.png', 32, 32), 'field_key' => 'anh_san_pham']],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        return Product::query()->findOrFail($id);
    }

    private function upload(User $user, Product $product, array $extra = [])
    {
        return $this->actingAs($user)->post("/api/v1/creator/products/{$product->id}/videos", [
            'video' => UploadedFile::fake()->create('unbox.mp4', 1024, 'video/mp4'),
            ...$extra,
        ], ['Accept' => 'application/json']);
    }

    public function test_upload_list_by_channel_and_delete(): void
    {
        $owner = $this->creator();
        $product = $this->product($owner);
        $channel = $this->channelFor($owner);

        $first = $this->upload($owner, $product, [
            'channel_id' => $channel->id,
            'duration' => 12.6,
            'thumb' => UploadedFile::fake()->image('thumb.jpg', 64, 112),
        ])->assertCreated()->json('data');
        $this->assertSame(['shop', $channel->id, 13, 'unbox.mp4'], [$first['source'], $first['channel']['id'], $first['duration_seconds'], $first['original_name']]);
        $this->assertNotNull($first['url']);
        $this->assertNotNull($first['thumb_url']);
        $this->upload($owner, $product)->assertCreated()->assertJsonPath('data.channel', null);

        $list = fn (string $q = '') => $this->actingAs($owner)->getJson("/api/v1/creator/products/{$product->id}/videos{$q}")->assertOk();
        $list()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
        $list("?channel={$channel->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first['id']);
        $list('?channel=none')->assertJsonCount(1, 'data');

        // Sai định dạng / kênh của người khác -> 422
        $this->actingAs($owner)->post("/api/v1/creator/products/{$product->id}/videos", [
            'video' => UploadedFile::fake()->create('a.avi', 10, 'video/x-msvideo'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('video');
        $this->upload($owner, $product, ['channel_id' => $this->channelFor($this->creator())->id])->assertUnprocessable();

        // Người khác: không thấy sản phẩm (chưa chia sẻ)
        $this->actingAs($this->creator())->getJson("/api/v1/creator/products/{$product->id}/videos")->assertNotFound();

        $path = ProductVideo::query()->findOrFail($first['id'])->path;
        Storage::disk('media')->assertExists($path);
        $this->actingAs($owner)->deleteJson("/api/v1/creator/products/{$product->id}/videos/{$first['id']}")->assertNoContent();
        Storage::disk('media')->assertMissing($path);
        $list()->assertJsonCount(1, 'data');

        // Xoá sản phẩm -> xoá video + dọn file video / ảnh bìa
        $left = $this->upload($owner, $product, ['thumb' => UploadedFile::fake()->image('t.jpg', 64, 112)])->assertCreated()->json('data.id');
        $files = ProductVideo::query()->where('product_id', $product->id)->get()
            ->flatMap(fn (ProductVideo $v) => [$v->path, $v->thumb_path])->filter()->values();
        $this->assertCount(3, $files);
        $this->actingAs($owner)->deleteJson("/api/v1/creator/products/{$product->id}")->assertNoContent();
        $this->assertFalse(ProductVideo::query()->whereKey($left)->exists());
        foreach ($files as $path) {
            Storage::disk('media')->assertMissing($path);
        }
    }
}
