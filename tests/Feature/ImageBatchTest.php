<?php

namespace Tests\Feature;

use App\Models\AiCreative;
use App\Models\Generation;
use App\Models\GenerationOutput;
use App\Models\ImageBatch;
use App\Models\SocialPost;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ImageBatchTest extends TestCase
{
    // ---- Helpers ----

    /** @param  array<int, array{0: AiCreative, 1: int}>  $items  [mẫu, số ảnh] */
    private function createBatch(User $user, array $items, array $extra = []): TestResponse
    {
        return $this->actingAs($user)->post('/api/v1/image-batches', array_merge([
            'items' => array_map(fn (array $item) => [
                'creative_id' => $item[0]->id,
                'quantity' => $item[1],
                'inputs' => ['anh_san_pham' => UploadedFile::fake()->image('product.png', 64, 64), 'aspectRatio' => '1:1'],
            ], $items),
            'idempotency_key' => (string) Str::uuid(),
        ], $extra), ['Accept' => 'application/json']);
    }

    /** Lô 1 mẫu, ảnh đã tạo xong. */
    private function completedBatch(User $user, int $quantity = 1): ImageBatch
    {
        $id = $this->createBatch($user, [[$this->publishedCreative($this->creator()), $quantity]])->assertCreated()->json('data.id');
        $this->runWorker(array_fill(0, $quantity, null));

        return ImageBatch::query()->findOrFail($id);
    }

    // ---- Tạo lô ----

    public function test_create_splits_quantity_over_max_outputs(): void
    {
        $a = $this->publishedCreative($this->creator()); // max_outputs = 5
        $b = $this->publishedCreative($this->creator());
        $user = $this->buyer();

        $this->createBatch($user, [[$a, 7], [$b, 1]])
            ->assertCreated()
            ->assertJsonPath('data.status', 'generating')
            ->assertJsonPath('data.image_count', 8)
            ->assertJsonPath('data.generating_count', 8)
            ->assertJsonPath('data.images.0.status', 'queued')
            ->assertJsonPath('data.post_count', 0);

        // 7 ảnh mẫu A = 5 + 2, dùng chung ảnh đầu vào
        $generations = Generation::query()->where('creative_id', $a->id)->orderBy('id')->get();
        $this->assertSame([5, 2], $generations->pluck('quantity')->all());
        $this->assertSame($generations[0]->input_paths, $generations[1]->input_paths);

        $this->runWorker([...array_fill(0, 7, null), 'CONTENT_BLOCKED']);
        $this->actingAs($user)->getJson('/api/v1/image-batches')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.image_count', 8)
            ->assertJsonPath('data.0.failed_count', 1)
            ->assertJsonMissingPath('data.0.images');
        $this->assertNotNull($this->actingAs($user)->getJson('/api/v1/image-batches')->json('data.0.cover_url'));
    }

    public function test_same_creative_only_once_per_batch(): void
    {
        $creative = $this->publishedCreative($this->creator());
        $user = $this->buyer();

        $this->createBatch($user, [[$creative, 1], [$creative, 2]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.1.creative_id');
        $this->assertSame(0, ImageBatch::query()->count());
    }

    public function test_inputs_are_validated_per_item(): void
    {
        $user = $this->buyer();
        $a = $this->publishedCreative($this->creator());
        $b = $this->publishedCreative($this->creator());

        $this->actingAs($user)->post('/api/v1/image-batches', [
            'items' => [
                ['creative_id' => $a->id, 'quantity' => 1, 'inputs' => ['anh_san_pham' => UploadedFile::fake()->image('a.png'), 'aspectRatio' => '1:1']],
                ['creative_id' => $b->id, 'quantity' => 1, 'inputs' => ['aspectRatio' => '1:1']],
            ],
            'idempotency_key' => 'k1',
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.1.inputs.anh_san_pham')
            ->assertJsonMissingValidationErrors('items.0.inputs.anh_san_pham');

        $this->actingAs($user)->postJson('/api/v1/image-batches', [
            'items' => [['creative_id' => 999999, 'quantity' => 1]], 'idempotency_key' => 'k2',
        ])->assertStatus(404)->assertJsonPath('code', 'CREATIVE_NOT_AVAILABLE');

    }

    public function test_same_idempotency_key_returns_same_batch(): void
    {
        $creative = $this->publishedCreative($this->creator());
        $user = $this->buyer();

        $first = $this->createBatch($user, [[$creative, 1]], ['idempotency_key' => 'same'])->json('data.id');
        $second = $this->createBatch($user, [[$creative, 1]], ['idempotency_key' => 'same'])->json('data.id');

        $this->assertSame($first, $second);
    }

    // ---- Logo shop (note/logo-tao-anh.txt) ----

    public function test_insert_logo_requires_shop_with_avatar(): void
    {
        $creative = $this->publishedCreative($this->creator());

        $this->createBatch($this->buyer(), [[$creative, 1]], ['insert_logo' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.insert_logo.0', 'Bạn phải tạo shop để sử dụng tính năng này.');

        $this->createBatch($this->creator(), [[$creative, 1]], ['insert_logo' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.insert_logo.0', 'Shop chưa có logo. Hãy thêm ảnh đại diện shop để dùng tính năng này.');

        $this->assertSame(0, ImageBatch::query()->count());
    }

    public function test_worker_gets_current_shop_logo_outside_request_and_regenerate_keeps_it(): void
    {
        $user = $this->creator();
        $user->creatorProfile->update(['avatar_path' => 'avatars/logo-1.png']);
        $creative = $this->publishedCreative($this->creator());
        $batchId = $this->createBatch($user, [[$creative, 1]], ['insert_logo' => 1])->assertCreated()->json('data.id');
        $token = $this->workerToken();

        $job = $this->claimJob($token)->assertOk()->json('data');
        $this->assertSame(['url' => 'https://media.test/avatars/logo-1.png'], $job['logo']);
        $this->assertArrayNotHasKey('logo', $job['request']);
        $this->completeJob($token, $job['id'])->assertOk();

        // Đổi ảnh đại diện shop: ảnh tạo lại dùng logo mới
        $user->creatorProfile->update(['avatar_path' => 'avatars/logo-2.png']);
        $image = ImageBatch::query()->findOrFail($batchId)->images()->firstOrFail();
        $this->actingAs($user)->postJson("/api/v1/image-batches/{$batchId}/images/{$image->id}/regenerate", ['idempotency_key' => 'regen-logo'])
            ->assertStatus(202);

        $this->assertSame(['url' => 'https://media.test/avatars/logo-2.png'], $this->claimJob($token)->assertOk()->json('data.logo'));
    }

    public function test_batch_without_insert_logo_sends_no_logo(): void
    {
        $user = $this->creator();
        $user->creatorProfile->update(['avatar_path' => 'avatars/logo-1.png']);
        $this->createBatch($user, [[$this->publishedCreative($this->creator()), 1]], ['insert_logo' => 0])->assertCreated();

        $this->assertNull($this->claimJob($this->workerToken())->assertOk()->json('data.logo'));
    }

    // ---- Tạo lại / sửa nguyên liệu ----

    public function test_regenerate_replaces_image_in_same_position(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user, 2);
        $image = $batch->images()->get()[1];

        $new = $this->actingAs($user)->postJson("/api/v1/image-batches/{$batch->id}/images/{$image->id}/regenerate", [
            'idempotency_key' => 'regen-1',
        ])->assertStatus(202)
            ->assertJsonPath('data.id', $image->id)
            ->assertJsonPath('data.position', 2)
            ->assertJsonPath('data.status', 'queued')
            ->json('data');

        $this->assertNotSame($image->output_id, $new['output_id']);
        $this->assertSame($image->generation_id, Generation::query()->find($new['generation_id'])->parent_generation_id);
        // Ảnh cũ bị tắt trong lịch sử tạo ảnh (2026-12-04), ảnh khác của lô và ảnh mới thì không
        $this->assertNotNull(GenerationOutput::query()->find($image->output_id)->disabled_at);
        $this->assertNull(GenerationOutput::query()->find($batch->images()->get()[0]->output_id)->disabled_at);
        $this->assertNull(GenerationOutput::query()->find($new['output_id'])->disabled_at);

        // Đang tạo lại: chưa tạo lại / xoá lô được
        $this->actingAs($user)->postJson("/api/v1/image-batches/{$batch->id}/images/{$image->id}/regenerate", ['idempotency_key' => 'regen-2'])
            ->assertStatus(409)->assertJsonPath('code', 'IMAGE_NOT_READY');
        $this->actingAs($user)->deleteJson("/api/v1/image-batches/{$batch->id}")
            ->assertStatus(409)->assertJsonPath('code', 'BATCH_NOT_DELETABLE');

        $this->runWorker([null]);
        $this->actingAs($user)->getJson("/api/v1/image-batches/{$batch->id}")
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.images.1.status', 'completed')
            ->assertJsonPath('data.images.1.output_id', $new['output_id']);
    }

    public function test_edit_inputs_keeps_old_file_and_changes_aspect_ratio(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user);
        $image = $batch->images()->first();
        $oldGeneration = Generation::query()->find($image->generation_id);

        $inputs = $this->actingAs($user)->getJson("/api/v1/image-batches/{$batch->id}/images/{$image->id}/inputs")
            ->assertOk()
            ->assertJsonPath('data.creative.title', 'Ảnh sản phẩm studio')
            ->assertJsonPath('data.inputs.aspectRatio', '1:1')
            ->json('data.inputs');
        $fileId = $inputs['anh_san_pham'][0]['file_id'];
        $this->assertStringStartsWith('f_', $fileId);

        $new = $this->actingAs($user)->post("/api/v1/image-batches/{$batch->id}/images/{$image->id}/regenerate", [
            'inputs' => ['aspectRatio' => '4:5'],
            'keep_files' => ['anh_san_pham' => [$fileId]],
            'idempotency_key' => 'edit-1',
        ], ['Accept' => 'application/json'])->assertStatus(202)->json('data');

        $generation = Generation::query()->find($new['generation_id']);
        $this->assertSame('4:5', $generation->aspect_ratio);
        $this->assertSame($oldGeneration->input_paths['anh_san_pham'], $generation->input_paths['anh_san_pham']);

        // file_id sai -> lỗi theo trường
        $this->actingAs($user)->post("/api/v1/image-batches/{$batch->id}/images/{$image->id}/regenerate", [
            'inputs' => ['aspectRatio' => '1:1'],
            'keep_files' => ['anh_san_pham' => ['f_wrong']],
            'idempotency_key' => 'edit-2',
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('keep_files.anh_san_pham');
    }

    public function test_image_inputs_null_when_input_file_was_deleted(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user);
        $image = $batch->images()->first();
        Storage::disk('media')->delete(Generation::query()->find($image->generation_id)->input_paths['anh_san_pham']);

        $this->actingAs($user)->getJson("/api/v1/image-batches/{$batch->id}/images/{$image->id}/inputs")
            ->assertOk()
            ->assertJsonPath('data.inputs', null);
    }

    // ---- Cắt ảnh ----

    public function test_crop_overwrites_original_image(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user);
        $image = $batch->images()->with('output')->first();
        $oldPath = $image->output->image_path;

        $data = $this->actingAs($user)->post("/api/v1/image-batches/{$batch->id}/images/{$image->id}/crop", [
            'image' => UploadedFile::fake()->image('crop.jpg', 300, 400),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.id', $image->id)
            ->assertJsonPath('data.output_id', $image->output_id)
            ->assertJsonPath('data.status', 'completed')
            ->json('data');

        $output = $image->output->fresh();
        $this->assertNotSame($oldPath, $output->image_path);
        $this->assertStringContainsString($output->image_path, $data['image_url']);
        $this->assertNotNull($output->thumb_path);
        Storage::disk('media')->assertExists($output->image_path);
        Storage::disk('media')->assertMissing($oldPath);
    }

    public function test_uploading_new_image_re_enables_disabled_image(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user);
        $image = $batch->images()->first();
        $this->actingAs($user)->postJson("/api/v1/generations/{$image->generation_id}/outputs/{$image->output_id}/disable")
            ->assertNoContent();

        $this->actingAs($user)->post("/api/v1/image-batches/{$batch->id}/images/{$image->id}/crop", [
            'image' => UploadedFile::fake()->image('new.jpg', 300, 400),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.disabled', false);

        $this->assertNull($image->output()->first()->disabled_at);
    }

    public function test_uploading_image_replaces_failed_image(): void
    {
        $user = $this->buyer();
        $id = $this->createBatch($user, [[$this->publishedCreative($this->creator()), 1]])->assertCreated()->json('data.id');
        $batch = ImageBatch::query()->findOrFail($id);
        $image = $batch->images()->first();
        app(\App\Services\GenerationFinalizer::class)->fail($image->output_id, 'MODEL_ERROR', 'Lỗi tạo ảnh');

        $this->actingAs($user)->post("/api/v1/image-batches/{$batch->id}/images/{$image->id}/crop", [
            'image' => UploadedFile::fake()->image('new.jpg', 300, 400),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $generation = Generation::query()->findOrFail($image->generation_id);
        $this->assertSame(1, $generation->success_count);
        $this->assertSame(0, $generation->failed_count);
        $this->assertSame('completed', $generation->status->value);
        $this->assertNull($image->output()->first()->error_code);
    }

    public function test_crop_rejects_busy_image_and_other_users(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user);
        $image = $batch->images()->first();
        $url = "/api/v1/image-batches/{$batch->id}/images/{$image->id}/crop";
        $file = fn () => ['image' => UploadedFile::fake()->image('crop.jpg', 30, 40)];

        $this->actingAs($this->buyer())->post($url, $file(), ['Accept' => 'application/json'])->assertNotFound();
        $this->actingAs($user)->post($url, [], ['Accept' => 'application/json'])->assertJsonValidationErrors('image');

        $this->actingAs($user)->postJson("/api/v1/image-batches/{$batch->id}/images/{$image->id}/regenerate", ['idempotency_key' => 'r1'])
            ->assertStatus(202);
        $this->actingAs($user)->post($url, $file(), ['Accept' => 'application/json'])
            ->assertStatus(409)->assertJsonPath('code', 'IMAGE_NOT_READY');
    }

    // ---- Xoá ----

    public function test_delete_image_keeps_at_least_one(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user, 2);
        [$first, $second] = $batch->images()->get()->all();

        $this->actingAs($user)->deleteJson("/api/v1/image-batches/{$batch->id}/images/{$first->id}")->assertNoContent();
        $this->actingAs($user)->deleteJson("/api/v1/image-batches/{$batch->id}/images/{$second->id}")
            ->assertStatus(409)->assertJsonPath('code', 'BATCH_LAST_IMAGE');
        // Ảnh vẫn còn trong lịch sử tạo ảnh
        $this->assertSame(2, Generation::query()->first()->outputs()->count());
    }

    public function test_delete_batch_keeps_posts_and_history(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user);
        $image = $batch->images()->first();
        $postId = $this->postFromBatch($user, $batch, [$image])->assertCreated()->json('data.id');

        // Còn bài CHƯA ĐĂNG dùng lô (2026-11-24): không xoá được (cả xoá nhiều lô: bỏ qua), huỷ bài / bài đã đăng mới xoá
        $this->actingAs($user)->deleteJson("/api/v1/image-batches/{$batch->id}")
            ->assertStatus(409)->assertJsonPath('code', 'BATCH_HAS_POSTS');
        $this->actingAs($user)->postJson('/api/v1/image-batches/bulk-delete', ['batch_ids' => [$batch->id]])
            ->assertOk()->assertJsonPath('data.deleted', 0)->assertJsonPath('data.skipped', 1);
        SocialPost::query()->whereKey($postId)->update(['status' => 'published']);

        $this->actingAs($user)->deleteJson("/api/v1/image-batches/{$batch->id}")->assertNoContent();

        $this->assertSame(0, ImageBatch::query()->count());
        $this->assertNull(SocialPost::query()->find($postId)->image_batch_id);
        $this->assertSame(1, Generation::query()->count());
    }

    // ---- Hủy ảnh đang chờ ----

    public function test_cancel_fails_queued_images_but_keeps_processing_and_done(): void
    {
        $user = $this->buyer();
        $creative = $this->publishedCreative($this->creator());
        $batchId = $this->createBatch($user, [[$creative, 4]])->assertCreated()->json('data.id');

        // Ảnh 1 xong, ảnh 2 worker đang tạo, ảnh 3-4 còn chờ
        $token = $this->workerToken();
        $done = $this->claimJob($token)->json('data.id');
        $this->completeJob($token, $done)->assertOk();
        $processing = $this->claimJob($token)->json('data.id');
        $this->flushHeaders();

        $this->actingAs($user)->getJson('/api/v1/image-batches')->assertJsonPath('data.0.queued_count', 2);
        $this->actingAs($user)->postJson("/api/v1/image-batches/{$batchId}/cancel")
            ->assertOk()
            ->assertJsonPath('meta.cancelled', 2)
            ->assertJsonPath('data.queued_count', 0)
            ->assertJsonPath('data.images.0.status', 'completed')
            ->assertJsonPath('data.images.1.status', 'processing')
            ->assertJsonPath('data.images.2.status', 'failed')
            ->assertJsonPath('data.images.3.status', 'failed')
            ->assertJsonPath('data.failed_count', 2);

        // Worker không nhận được ảnh đã hủy; ảnh đang tạo vẫn trả kết quả bình thường
        $this->claimJob($token)->assertNoContent();
        $this->completeJob($token, $processing)->assertOk();
        $this->flushHeaders();

        // Bấm lại: không còn ảnh chờ, không hoàn thêm
        $this->actingAs($user)->postJson("/api/v1/image-batches/{$batchId}/cancel")->assertOk()->assertJsonPath('meta.cancelled', 0);

        $this->actingAs($this->buyer())->postJson("/api/v1/image-batches/{$batchId}/cancel")->assertNotFound();
    }

    // ---- Tạo bài đăng từ lô ----

    private function postFromBatch(User $user, ImageBatch $batch, array $images): TestResponse
    {
        // Bài theo kênh (a90-fe note/bai-dang-theo-kenh.txt): lô + ảnh gắn kênh có worker đăng bài
        if (! $batch->channel_id) {
            [$worker] = Worker::register('dang-'.Str::random(5), Worker::TYPE_PUBLISH);
            $worker->users()->attach($user->id);
            $channel = $this->channelFor($user, $worker);
            $batch->update(['channel_id' => $channel->id]);
            \App\Models\Generation::query()->whereIn('id', $batch->images()->pluck('generation_id'))->update(['channel_id' => $channel->id]);
        }

        return $this->actingAs($user)->postJson('/api/v1/social/posts/from-images', [
            'channel_id' => $batch->channel_id,
            'images' => array_map(fn ($image) => ['generation_id' => $image->generation_id, 'output_id' => $image->output_id], $images),
            'image_batch_id' => $batch->id,
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    public function test_batch_can_be_posted_many_times_and_posts_are_independent(): void
    {
        $user = $this->buyer();
        $batch = $this->completedBatch($user, 2);
        $images = $batch->images()->get();

        $this->postFromBatch($user, $batch, [$images[1]])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.source', 'batch')
            ->assertJsonPath('data.image_batch_id', $batch->id)
            ->assertJsonPath('data.image_count', 1)
            ->assertJsonPath('data.images.0.output_id', $images[1]->output_id);
        $this->postFromBatch($user, $batch, $images->all())->assertCreated()->assertJsonPath('data.image_count', 2);

        $this->actingAs($user)->getJson("/api/v1/image-batches/{$batch->id}")->assertJsonPath('data.post_count', 2);

        // Tạo lại ảnh trong lô: bài đã tạo giữ ảnh cũ
        $this->actingAs($user)->postJson("/api/v1/image-batches/{$batch->id}/images/{$images[1]->id}/regenerate", ['idempotency_key' => 'r1'])
            ->assertStatus(202);
        $this->assertSame($images[1]->output_id, SocialPost::query()->orderBy('id')->first()->images()->first()->output_id);
    }

    public function test_cannot_use_batch_of_other_user(): void
    {
        $owner = $this->buyer();
        $batch = $this->completedBatch($owner);
        $other = $this->buyer();
        $image = $batch->images()->first();

        $this->postFromBatch($other, $batch, [$image])->assertStatus(422)->assertJsonValidationErrors('image_batch_id');
        $this->actingAs($other)->getJson("/api/v1/image-batches/{$batch->id}")->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/v1/image-batches/{$batch->id}")->assertNotFound();
        $this->actingAs($other)->getJson('/api/v1/image-batches')->assertJsonCount(0, 'data');
    }

    public function test_bulk_delete_batches_keeps_history_and_skips_generating(): void
    {
        $user = $this->buyer();
        $creative = $this->publishedCreative($this->creator());
        [$a, $b] = [$this->completedBatch($user), $this->completedBatch($user)];
        $other = $this->completedBatch($this->buyer());
        // Lô còn ảnh đang tạo (worker chưa nhận): bỏ qua
        $generatingId = $this->createBatch($user, [[$creative, 1]])->assertCreated()->json('data.id');
        $generations = Generation::query()->count();

        // Theo danh sách: lô của người khác không bị xoá
        $this->actingAs($user)->postJson('/api/v1/image-batches/bulk-delete', ['batch_ids' => [$a->id, $other->id]])
            ->assertOk()->assertJsonPath('data.deleted', 1)->assertJsonPath('data.skipped', 0);
        $this->assertModelMissing($a);
        $this->assertModelExists($other);

        // Tất cả lô của mình
        $this->actingAs($user)->postJson('/api/v1/image-batches/bulk-delete', ['all' => true])
            ->assertOk()->assertJsonPath('data.deleted', 1)->assertJsonPath('data.skipped', 1);
        $this->assertModelMissing($b);
        $this->assertNotNull(ImageBatch::query()->find($generatingId));
        $this->assertModelExists($other);

        // Ảnh vẫn còn trong lịch sử tạo ảnh
        $this->assertSame($generations, Generation::query()->count());

        $this->actingAs($user)->postJson('/api/v1/image-batches/bulk-delete', [])->assertStatus(422)->assertJsonValidationErrors('batch_ids');
    }

    public function test_list_and_delete_all_filter_by_channel(): void
    {
        $user = $this->buyer();
        $channel = $this->channelFor($user);
        $other = $this->channelFor($user);
        [$a, $b, $none] = [$this->completedBatch($user), $this->completedBatch($user), $this->completedBatch($user)];
        $a->update(['channel_id' => $channel->id]);
        $b->update(['channel_id' => $other->id]);

        $ids = fn (string $query) => $this->actingAs($user)->getJson('/api/v1/image-batches'.$query)->assertOk()->json('data.*.id');
        $this->assertSame([$a->id], $ids("?channel={$channel->id}"));
        $this->assertSame([$none->id], $ids('?channel=none'));
        $this->assertCount(3, $ids(''));
        $this->actingAs($user)->getJson('/api/v1/image-batches?channel=abc')->assertStatus(422);

        // Xoá tất cả khi đang lọc: chỉ lô của kênh đó
        $this->actingAs($user)->postJson('/api/v1/image-batches/bulk-delete', ['all' => true, 'channel' => (string) $channel->id])
            ->assertOk()->assertJsonPath('data.deleted', 1);
        $this->assertModelMissing($a);
        $this->assertModelExists($b);
        $this->assertModelExists($none);
    }
}
