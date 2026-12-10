<?php

namespace App\Services\Social;

use App\Enums\OutputStatus;
use App\Enums\PlatformPublishStatus;
use App\Enums\SocialPlatform;
use App\Enums\SocialPostStatus;
use App\Exceptions\BusinessException;
use App\Models\Channel;
use App\Models\GenerationOutput;
use App\Models\ContentJob;
use App\Models\ImageBatch;
use App\Models\ImageBatchImage;
use App\Models\SocialPost;
use App\Models\SocialPostImage;
use App\Models\User;
use App\Models\Worker;
use App\Services\AuditLogger;
use App\Services\Channel\ContentJobService;
use App\Support\PostSamples;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bài đăng (TikTok / Facebook / Instagram): tạo bài từ ảnh có sẵn (của một lô hoặc lịch sử tạo ảnh), xoá bài. Xem note/nghiep-vu-dang-bai-tiktik.txt.
 * Tạo ảnh / tạo lại ảnh nằm ở lô ảnh (ImageBatchService).
 */
class SocialPostService
{
    /** Bài kế hoạch đi theo lô mà lô còn ảnh lỗi (bài chờ duyệt, không tự đăng). */
    public const BATCH_FAILED_CODE = 'BATCH_IMAGES_FAILED';

    public function __construct(
        private AuditLogger $audit,
        private SocialContentJobService $contentJobs,
    ) {}

    /**
     * Tạo bài từ ảnh của một lô hoặc ảnh đã có trên A51. Ảnh đã xong nên bài sang bước nội dung ngay.
     * Bài và lô độc lập: tạo lại / xoá ảnh trong lô sau đó không đổi bài.
     * $aiContent: người dùng bật "AI viết nội dung" (chỉ có tác dụng khi bật ai90.social.ai_content và không tự nhập
     * nội dung): giao AI viết khi ảnh xong.
     *
     * @param  array<int, array{generation_id: int, output_id: int}>  $refs
     * @param  array{title?: ?string, content?: ?string, hashtags?: ?array}  $content  người dùng tự nhập (không bắt buộc)
     */
    public function createFromImages(User $user, Channel $channel, array $refs, string $idempotencyKey, array $content = [], ?int $batchId = null, bool $aiContent = false, ?array $build = null): SocialPost
    {
        $source = $batchId ? SocialPost::SOURCE_BATCH : SocialPost::SOURCE_EXISTING;
        if ($existing = $this->findExisting($user, $idempotencyKey, $source)) {
            return $existing;
        }

        // Bài theo kênh (a90-fe note/bai-dang-theo-kenh.txt): lô và mọi ảnh phải của kênh đã chọn
        if ($batchId && (int) ImageBatch::query()->whereKey($batchId)->value('channel_id') !== $channel->id) {
            throw ValidationException::withMessages(['channel_id' => "Lô không thuộc kênh \"{$channel->name}\"."]);
        }
        $outputs = $this->resolveOwnedOutputs($user, $refs, 'images');
        $this->assertInChannel($outputs, $channel, 'images');
        // Bài dựng theo dạng bài + mẫu bìa (a90-fe note/mau-bia.txt): content-worker dựng ảnh rồi mới sang bước nội dung
        $build = $build !== null ? $this->resolveBuild($user, $channel, $outputs, $build) : null;

        try {
            $manual = self::manualContent($content);
            $aiContent = $aiContent && SocialContentJobService::enabled() && $manual['title'] === '' && trim((string) $manual['content']) === '' && ! $manual['hashtags'];
            $post = DB::transaction(function () use ($user, $channel, $outputs, $idempotencyKey, $manual, $source, $batchId, $aiContent, $build) {
                $post = SocialPost::query()->create([
                    'user_id' => $user->id,
                    'channel_id' => $channel->id,
                    'worker_id' => $channel->worker_id,
                    'status' => SocialPostStatus::Generating,
                    'source' => $source,
                    'ai_content' => $aiContent,
                    'image_batch_id' => $batchId,
                    'idempotency_key' => $idempotencyKey,
                    ...($build ? ['sample_key' => $build['sample_key'], 'hook' => $build['hook'], 'cover' => $build['cover']] : []),
                    ...$manual,
                ]);
                foreach ($outputs->values() as $i => $output) {
                    $post->images()->create(['generation_id' => $output->generation_id, 'output_id' => $output->id, 'position' => $i + 1,
                        'overlay_text' => $build['texts'][$i] ?? null]);
                }
                if (! $build || ! app(ContentJobService::class)->queueForPost($post)) {
                    $this->imagesReady($post);
                }

                $this->audit->log('social_post.create', $post, ['source' => $source, 'channel_id' => $channel->id, 'image_batch_id' => $batchId, 'images' => $outputs->count(), 'ai_content' => $aiContent], $user->id);

                return $post;
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->findExisting($user, $idempotencyKey, $source) ?? throw $e;
        }

        return $post;
    }

    /**
     * "Lập lịch đăng bài" nhiều lô (chạy trong queue job CreateScheduledBatchPost): 1 lô -> 1 bài ảnh gồm các ảnh đã xong
     * của lô (theo thứ tự trong lô, tối đa số ảnh mà nền tảng chặt nhất cho phép), giao worker, giờ đăng đã chia sẵn.
     * Nền tảng chờ sẵn; AI viết xong (hoặc không bật AI) bài sang queued cho worker nhận khi tới giờ.
     * Gọi lặp cùng $idempotencyKey (queue thử lại): trả bài đã tạo. Lô không còn / không có ảnh dùng được: null.
     *
     * @param  string[]  $platforms
     */
    public function createScheduledFromBatch(User $user, int $batchId, Worker $worker, array $platforms, CarbonInterface $scheduledAt, bool $aiContent, string $idempotencyKey): ?SocialPost
    {
        if ($existing = $this->findExisting($user, $idempotencyKey, SocialPost::SOURCE_BATCH)) {
            return $existing;
        }

        $batch = ImageBatch::query()->where('user_id', $user->id)->find($batchId);
        if (! $batch) {
            return null;
        }
        $platforms = array_values(array_unique($platforms));
        $maxImages = min(SocialPost::MAX_IMAGES, ...array_map(fn (string $p) => SocialPlatform::from($p)->maxImages(), $platforms));
        // Chỉ ảnh của kênh của worker (bai-dang-theo-kenh.txt; lô đã kiểm tra đúng kênh lúc lập lịch)
        $channelId = Channel::query()->where('user_id', $user->id)->where('worker_id', $worker->id)->value('id');
        $outputs = $batch->images()->with('output.generation:id,channel_id')->get()
            ->map(fn ($image) => $image->output)
            ->filter(fn (?GenerationOutput $output) => $output?->isUsable() && $channelId && $output->generation?->channel_id === $channelId)
            ->take($maxImages)
            ->values();
        if ($outputs->isEmpty()) {
            return null;
        }

        $aiContent = $aiContent && SocialContentJobService::enabled();

        try {
            return DB::transaction(function () use ($user, $batch, $worker, $channelId, $platforms, $scheduledAt, $aiContent, $idempotencyKey, $outputs) {
                $post = new SocialPost([
                    'user_id' => $user->id,
                    'status' => SocialPostStatus::Generating,
                    'source' => SocialPost::SOURCE_BATCH,
                    'ai_content' => $aiContent,
                    'image_batch_id' => $batch->id,
                    'channel_id' => $channelId,
                    'worker_id' => $worker->id,
                    'scheduled_at' => $scheduledAt,
                    'platforms' => $platforms,
                    'idempotency_key' => $idempotencyKey,
                ]);
                $post->queuePlatforms();
                $post->save();
                foreach ($outputs as $i => $output) {
                    $post->images()->create(['generation_id' => $output->generation_id, 'output_id' => $output->id, 'position' => $i + 1]);
                }
                $this->imagesReady($post);

                $this->audit->log('social_post.schedule_batch', $post, [
                    'image_batch_id' => $batch->id, 'worker_id' => $worker->id, 'platforms' => $platforms,
                    'images' => $outputs->count(), 'ai_content' => $aiContent,
                ], $user->id);

                return $post;
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->findExisting($user, $idempotencyKey, SocialPost::SOURCE_BATCH) ?? throw $e;
        }
    }

    /** Một ảnh vừa xong: bài đang generating có đủ ảnh xong thì sang bước nội dung. */
    public function outputFinished(int $outputId): void
    {
        $postIds = SocialPostImage::query()
            ->where('output_id', $outputId)
            ->whereHas('post', fn ($q) => $q->where('status', SocialPostStatus::Generating))
            ->pluck('social_post_id');

        foreach ($postIds as $postId) {
            $this->advanceIfReady($postId);
        }
    }

    /** Idempotent: gọi lặp (listener, lệnh sweep) không tạo job thứ 2. */
    public function advanceIfReady(int $postId): void
    {
        DB::transaction(function () use ($postId) {
            $post = SocialPost::query()->lockForUpdate()->find($postId);
            if (! $post || $post->status !== SocialPostStatus::Generating) {
                return;
            }
            // Bài đang chờ content-worker dựng (chèn chữ / bìa ghép): content-worker xong mới sang bước sau
            if ($post->contentJobs()->whereIn('status', [ContentJob::QUEUED, ContentJob::PROCESSING])->exists()) {
                return;
            }

            $pending = $post->images()
                ->whereHas('output', fn ($q) => $q->whereIn('status', [OutputStatus::Queued, OutputStatus::Processing]))
                ->exists();
            if (! $pending) {
                $this->imagesReady($post);
            }
        });
    }

    /**
     * Dạng bài cho bài tạo tay (a90-fe note/mau-bia.txt mục 2): bài viết mẫu ĐÃ BẬT lấy ảnh có sẵn của kênh, dạng ảnh
     * (hiện chỉ top_n). "Ảnh thường" = sample_key null, không nằm ở đây.
     *
     * @return array<string, array> key => bài viết mẫu
     */
    public static function manualSamples(): array
    {
        return array_filter(PostSamples::enabled(), fn ($s) => ($s['image_source'] ?? PostSamples::SOURCE_LIBRARY) === PostSamples::SOURCE_LIBRARY
            && in_array('photo', $s['formats'], true));
    }

    /**
     * Kiểm tra phần dựng của bài tạo tay: { sample_key: ?string, hook, texts: [?string], cover: { template_id, generation_id?, output_id? } }
     * -> { sample_key, hook, texts, cover: bản chụp mẫu bìa }. Ảnh nền bìa là 1 ảnh RIÊNG của kênh, không trùng ảnh slide.
     *
     * @param  Collection<int, GenerationOutput>  $outputs  ảnh slide (đã kiểm tra thuộc kênh)
     */
    private function resolveBuild(User $user, Channel $channel, Collection $outputs, array $build): array
    {
        $sampleKey = ($build['sample_key'] ?? null) ?: null;
        $errors = [];
        $sample = null;
        if ($sampleKey !== null) {
            $sample = self::manualSamples()[$sampleKey] ?? null;
            if (! $sample) {
                throw ValidationException::withMessages(['sample_key' => 'Dạng bài không dùng được cho bài tạo tay.']);
            }
        }
        // Bìa chiếm 1 slide: số ảnh slide tối đa MAX_IMAGES - 1
        $min = $sample['slides']['min'] ?? 1;
        $max = min($sample['slides']['max'] ?? SocialPost::MAX_IMAGES, SocialPost::MAX_IMAGES - 1);
        if ($outputs->count() < $min || $outputs->count() > $max) {
            $errors['images'] = ($sample ? "Dạng \"{$sample['name']}\" cần " : 'Bài cần ').($min === $max ? $min : "{$min} - {$max}").' ảnh (chưa tính bìa).';
        }
        $hook = trim((string) ($build['hook'] ?? ''));
        if ($hook === '' || mb_strlen($hook) > 200) {
            $errors['hook'] = 'Hook bắt buộc, tối đa 200 ký tự.';
        }

        $template = $user->coverTemplates()->find((int) ($build['cover']['template_id'] ?? 0));
        if (! $template) {
            $errors['cover.template_id'] = 'Chọn mẫu bìa.';
        } elseif (! $template->usableFor($sampleKey)) {
            $errors['cover.template_id'] = "Mẫu bìa \"{$template->name}\" chưa gắn dạng bài này.";
        }
        $background = null;
        $upload = trim((string) ($build['cover']['upload_path'] ?? ''));
        if ($template?->needsBackground() && $upload !== '') {
            // Ảnh tải từ máy: chỉ nhận đường dẫn trong thư mục của chính shop, file phải còn trên disk
            if (! self::ownsCoverUpload($user, $upload)) {
                $errors['cover.upload_path'] = 'Ảnh nền tải lên không hợp lệ, tải lại.';
            } else {
                $background = ['path' => $upload];
            }
        } elseif ($template?->needsBackground()) {
            $ref = ['generation_id' => (int) ($build['cover']['generation_id'] ?? 0), 'output_id' => (int) ($build['cover']['output_id'] ?? 0)];
            if (! $ref['output_id']) {
                $errors['cover.output_id'] = 'Mẫu bìa này cần chọn 1 ảnh nền.';
            } elseif ($outputs->contains(fn (GenerationOutput $o) => $o->id === $ref['output_id'])) {
                $errors['cover.output_id'] = 'Ảnh nền bìa phải là ảnh riêng, không trùng ảnh trong bài.';
            } else {
                $bg = $this->resolveOwnedOutputs($user, [$ref], 'cover');
                $this->assertInChannel($bg, $channel, 'cover');
                $background = $ref;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $texts = [];
        foreach ($outputs->keys() as $i) {
            $text = trim((string) ($build['texts'][$i] ?? ''));
            $texts[$i] = $text !== '' ? \Illuminate\Support\Str::limit($text, 150, '') : null;
        }

        return ['sample_key' => $sampleKey, 'hook' => $hook, 'texts' => $texts, 'cover' => $template->snapshot($background)];
    }

    /**
     * Content-worker dựng xong bài tạo tay chưa chọn nền tảng (ContentJobService::complete): sang bước nội dung như ảnh
     * vừa xong (AI viết nếu bật, không thì "Chờ gửi"). Gọi trong transaction, bài đã khoá.
     */
    /** Thư mục ảnh nền bìa chủ shop tải từ máy. */
    public static function coverUploadDir(User $user): string
    {
        return 'cover-uploads/'.$user->id;
    }

    /** Đường dẫn ảnh tải lên nằm trong thư mục của chính shop và còn trên disk. */
    public static function ownsCoverUpload(User $user, string $path): bool
    {
        return str_starts_with($path, self::coverUploadDir($user).'/') && ! str_contains($path, '..')
            && app(\App\Services\MediaStorage::class)->disk()->exists($path);
    }

    public function contentBuilt(SocialPost $post): void
    {
        $this->imagesReady($post);
    }

    /**
     * Ảnh của bài đã xong: bài bật AI viết nội dung thì giao AI viết,
     * không thì sang bước sau ngay (chưa nhập gì: lấy tên mẫu + hashtag của mẫu): đã giao worker + nền tảng (lập lịch
     * nhiều lô) thì chờ tới giờ, không thì chờ duyệt.
     */
    private function imagesReady(SocialPost $post): void
    {
        // AI viết khi bài chưa có nội dung (ảnh tạo lại của bài đã có nội dung: giữ nội dung)
        if ($post->ai_content && ! $post->hasManualContent()) {
            $this->contentJobs->queue($post);

            return;
        }

        $manual = $post->hasManualContent();
        // Bài kế hoạch đi theo lô (unboxing / lô phối đồ): lô còn ảnh lỗi thì chưa đăng, chờ chủ shop tạo lại ở trang lô
        $failed = $this->followsBatch($post)
            ? $post->images()->whereHas('output', fn ($q) => $q->where('status', OutputStatus::Failed))->count() : 0;

        $post->update([
            ...($manual ? [] : $post->defaultContent()),
            'status' => $failed ? SocialPostStatus::PendingReview : $post->readyStatus(),
            'last_error' => $failed ? ['code' => self::BATCH_FAILED_CODE,
                'message' => "Lô ảnh còn {$failed} ảnh lỗi: tạo lại ở trang Lô ảnh, lô xong bài tự vào hàng chờ đăng."] : $post->last_error,
        ]);
        if ($failed) {
            return;
        }
        // Bài kế hoạch có chữ / bìa ghép (vd ảnh vừa tạo lại): giao content-worker dựng lại trên ảnh mới
        if ($post->sample_key && $post->platforms) {
            app(ContentJobService::class)->queueForPost($post);
        }
    }

    /** Bài kế hoạch có ảnh lấy từ lô (unboxing / lô phối đồ): ảnh bài luôn theo ảnh của lô, tới khi worker nhận đăng. */
    public function followsBatch(SocialPost $post): bool
    {
        return $post->source === SocialPost::SOURCE_PLAN && $post->image_batch_id !== null;
    }

    /**
     * Lô vừa đổi ảnh ở trang Lô ảnh (tạo lại, sửa nguyên liệu, cắt / tải ảnh, xoá ảnh): bài kế hoạch đi theo lô (chưa được
     * worker nhận đăng) chép lại ảnh của lô theo thứ tự rồi về "Đang chuẩn bị"; lô xong hết (không ảnh lỗi) thì bài tự vào
     * hàng chờ đăng (advanceIfReady). Gọi trong transaction của thao tác trên lô.
     */
    public function followBatch(int $batchId): void
    {
        $posts = SocialPost::query()->where('image_batch_id', $batchId)->where('source', SocialPost::SOURCE_PLAN)
            ->whereIn('status', [SocialPostStatus::Generating, SocialPostStatus::PendingReview, SocialPostStatus::Queued])
            ->lockForUpdate()->get();
        if ($posts->isEmpty()) {
            return;
        }
        $images = ImageBatchImage::query()->where('image_batch_id', $batchId)->orderBy('position')->get();
        foreach ($posts as $post) {
            $post->images()->delete();
            foreach ($images->values() as $i => $image) {
                $post->images()->create(['generation_id' => $image->generation_id, 'output_id' => $image->output_id, 'position' => $i + 1]);
            }
            $post->contentJobs()->whereIn('status', [ContentJob::QUEUED, ContentJob::PROCESSING])
                ->update(['status' => ContentJob::SUPERSEDED, 'finished_at' => now()]);
            $post->update(['status' => SocialPostStatus::Generating, 'last_error' => null]);
            $this->audit->log('social_post.follow_batch', $post, ['image_batch_id' => $batchId, 'images' => $images->count()]);
            $this->advanceIfReady($post->id);
        }
    }

    /** @param  array{title?: ?string, content?: ?string, hashtags?: ?array}  $content */
    private static function manualContent(array $content): array
    {
        return [
            'title' => trim((string) ($content['title'] ?? '')),
            'content' => $content['content'] ?? null,
            'hashtags' => SocialPost::normalizeHashtags($content['hashtags'] ?? []) ?: null,
        ];
    }

    /**
     * Xoá bài khi đang chờ gửi hoặc chờ tới giờ (worker chưa nhận) và chưa đăng xong nền tảng nào. Đang tạo nội dung /
     * đang đăng / đã đăng: không xoá được (note/gop-luong-dang-bai.txt ở repo frontend).
     */
    public function delete(User $user, SocialPost $post): void
    {
        DB::transaction(function () use ($user, $post) {
            $post = SocialPost::query()->lockForUpdate()->findOrFail($post->id);
            $published = collect($post->platformStatuses())->filter(fn ($status) => $status === PlatformPublishStatus::Published)->keys();
            $deletable = $post->isEditable();
            if (! $deletable || $published->isNotEmpty()) {
                throw new BusinessException('POST_NOT_DELETABLE', match ($post->status) {
                    SocialPostStatus::Generating => 'Bài đang được tạo nội dung, vui lòng chờ xong rồi xoá.',
                    SocialPostStatus::Publishing => 'Worker đang đăng bài, không xoá được.',
                    default => 'Bài đã đăng lên '.$published->map(fn ($p) => SocialPlatform::from($p)->label())->implode(', ').', không xoá được trên A51.',
                }, 409);
            }

            $this->audit->log('social_post.delete', $post, ['images' => $post->images()->count()], $user->id);
            $post->delete();
        });
    }

    /**
     * Ảnh "đã có": output thuộc generation của chính người dùng, đã xong và còn ảnh. Giữ thứ tự gửi lên.
     *
     * @param  array<int, array{generation_id: int, output_id: int}>  $refs
     * @return Collection<int, GenerationOutput>
     */
    public function resolveOwnedOutputs(User $user, array $refs, string $field): Collection
    {
        $outputs = GenerationOutput::query()
            ->whereIn('id', array_map(fn ($ref) => (int) $ref['output_id'], $refs))
            ->whereHas('generation', fn ($q) => $q->where('user_id', $user->id))
            ->get()
            ->keyBy('id');

        $errors = [];
        $result = collect();
        foreach ($refs as $i => $ref) {
            $output = $outputs->get((int) $ref['output_id']);
            if (! $output || $output->generation_id !== (int) $ref['generation_id'] || ! $output->isUsable()) {
                $errors["{$field}.{$i}"] = 'Ảnh không hợp lệ hoặc không thuộc tài khoản của bạn.';

                continue;
            }
            $result->put($i, $output);
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $result;
    }

    /**
     * Ảnh của bài phải là ảnh tạo cho kênh của bài (generations.channel_id; a90-fe note/bai-dang-theo-kenh.txt). Ảnh chưa
     * gắn kênh cũng không được. Sai -> 422 "{field}.{i}": "Ảnh #n không thuộc kênh ...".
     *
     * @param  Collection<int, GenerationOutput>  $outputs  khoá = vị trí trong danh sách gửi lên
     */
    public function assertInChannel(Collection $outputs, Channel $channel, string $field): void
    {
        $channels = \App\Models\Generation::query()->whereIn('id', $outputs->pluck('generation_id')->unique())->pluck('channel_id', 'id');
        $errors = [];
        foreach ($outputs as $i => $output) {
            if ((int) $channels->get($output->generation_id) !== $channel->id) {
                $errors["{$field}.{$i}"] = 'Ảnh #'.($i + 1)." không thuộc kênh \"{$channel->name}\".";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function findExisting(User $user, string $idempotencyKey, string $source): ?SocialPost
    {
        $existing = SocialPost::query()
            ->where('user_id', $user->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing && $existing->source !== $source) {
            throw BusinessException::idempotencyConflict();
        }

        return $existing;
    }
}
