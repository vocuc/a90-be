<?php

namespace App\Services\Channel;

use App\Enums\SocialPostStatus;
use App\Exceptions\BusinessException;
use App\Models\ChannelTextTemplate;
use App\Models\ContentJob;
use App\Models\SocialPost;
use App\Models\SocialPostImage;
use App\Models\User;
use App\Models\Worker;
use App\Services\MediaStorage;
use App\Support\PostSamples;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Dựng nội dung bài ảnh bằng CONTENT-WORKER (a90-fe note/xay-kenh-tiktok/worker-content.txt, chốt 2026-11-21).
 * A51 KHÔNG dựng ảnh: chỉ giao nguyên liệu và nhận ảnh hoàn chỉnh.
 * - Bài ảnh có chữ hoặc dạng bài cần dựng (bìa ghép top_n): 1 job / bài, giao content-worker đầu tiên gắn với shop;
 *   bài ở generating ("Đang chuẩn bị ảnh") tới khi xong.
 * - Worker gửi ảnh hoàn chỉnh THEO THỨ TỰ SLIDE (files[0..]); số ảnh = số nguyên liệu, riêng dạng có bìa ghép = +1
 *   (ảnh đầu là bìa, A51 thêm thành slide 1). Mọi ảnh cùng cỡ (TikTok crop 3:4 nếu lệch).
 * - Xong -> bài về hàng chờ đăng (queued). Lỗi -> pending_review + last_error CONTENT_FAILED.
 * - Sửa chữ / làm lại -> job cũ superseded (worker cũ gửi kết quả -> 409), tạo job mới.
 */
class ContentJobService
{
    public const FAILED_CODE = 'CONTENT_FAILED';

    public const NO_WORKER_CODE = 'CONTENT_WORKER_REQUIRED';

    public function __construct(private MediaStorage $media) {}

    /** Shop có content-worker để dựng bài ảnh không (lập kế hoạch kiểm tra trước). */
    public static function hasWorker(int $userId): bool
    {
        return Worker::query()->assignedTo($userId, Worker::TYPE_CONTENT)->exists();
    }

    /** Bài ảnh cần content-worker dựng: có chữ trên ảnh, có mẫu bìa (a90-fe note/mau-bia.txt) hoặc dạng bài có bìa ghép. */
    public static function needsBuild(?string $sampleKey, bool $hasText, bool $hasCover = false): bool
    {
        return $hasText || $hasCover || (bool) (PostSamples::get((string) $sampleKey)['cover_collage'] ?? false);
    }

    /** Worker gửi thêm 1 ảnh bìa ở ĐẦU: bài có mẫu bìa, hoặc (bài cũ) dạng bài có bìa ghép. */
    public static function addsCover(SocialPost $post): bool
    {
        return ! empty($post->cover) || (bool) (PostSamples::get((string) $post->sample_key)['cover_collage'] ?? false);
    }

    /**
     * Giao (lại) việc dựng nội dung cho bài. Bài không cần dựng: chỉ bỏ job cũ, trả false.
     * Gọi trong transaction; bài phải đã có platforms đã queue.
     */
    public function queueForPost(SocialPost $post): bool
    {
        $post->contentJobs()->whereIn('status', [ContentJob::QUEUED, ContentJob::PROCESSING])
            ->update(['status' => ContentJob::SUPERSEDED, 'finished_at' => now()]);
        $this->removeWorkerSlides($post);

        $images = $post->images()->orderBy('position')->get();
        $hasText = $images->contains(fn (SocialPostImage $i) => trim((string) $i->overlay_text) !== '');
        $needs = ! $post->isVideo() && $images->isNotEmpty() && self::needsBuild($post->sample_key, $hasText, ! empty($post->cover));
        foreach ($images as $image) {
            $image->update(['overlay_path' => null, 'overlay_status' => $needs ? 'pending' : null]);
        }
        if (! $needs) {
            return false;
        }

        // Worker dựng (content / điều phối) của shop hoạt động gần nhất; worker khác của shop vẫn nhận được (claim)
        $workerId = Worker::query()->assignedTo($post->user_id, Worker::TYPE_CONTENT)
            ->orderByRaw('last_seen_at IS NULL')->orderByDesc('last_seen_at')->orderBy('id')->value('id');
        if (! $workerId) {
            $post->status = SocialPostStatus::PendingReview;
            $post->last_error = ['code' => self::NO_WORKER_CODE, 'message' => 'Shop chưa được gắn worker dựng nội dung.'];
            $post->save();

            return true;
        }
        $post->contentJobs()->create(['user_id' => $post->user_id, 'worker_id' => $workerId, 'sample_key' => $post->sample_key, 'status' => ContentJob::QUEUED]);
        $post->status = SocialPostStatus::Generating;
        $post->last_error = null;
        $post->save();

        return true;
    }

    /**
     * Worker nhận 1 job (cũ nhất trước): job giao cho mình, hoặc job của shop được gắn cho mình (worker dựng nào của shop
     * cũng nhận được - job từng gắn cứng worker cũ đã tắt / máy không chạy thì kẹt "Đang chuẩn bị", sửa 2026-11-21).
     * Nhận rồi job chuyển sang worker này. Job nhận rồi im lặng quá LEASE_MINUTES được giao lại.
     */
    public function claim(Worker $worker): ?ContentJob
    {
        return DB::transaction(function () use ($worker) {
            $job = ContentJob::query()
                // Tài khoản tạm dừng worker: không giao việc mới
                ->whereNotIn('user_id', User::workersPausedIds())
                ->where(fn ($q) => $q->where('worker_id', $worker->id)
                    ->orWhereIn('user_id', DB::table('worker_user')->select('user_id')->where('worker_id', $worker->id)))
                ->where(fn ($q) => $q->where('status', ContentJob::QUEUED)
                    ->orWhere(fn ($q) => $q->where('status', ContentJob::PROCESSING)
                        ->where('claimed_at', '<', now()->subMinutes(ContentJob::LEASE_MINUTES))))
                ->orderBy('id')
                ->lock('for update skip locked')
                ->first();
            if (! $job) {
                return null;
            }
            $job->update(['status' => ContentJob::PROCESSING, 'worker_id' => $worker->id, 'claimed_at' => now(), 'attempts' => $job->attempts + 1,
                'lease_expires_at' => now()->addMinutes(ContentJob::LEASE_MINUTES)]);

            return $job;
        });
    }

    /**
     * NGUYÊN LIỆU gửi worker: dạng bài, hook, ảnh gốc theo thứ tự slide (+ chữ, template chữ, loại ảnh, sản phẩm).
     * Link ảnh ký số tạo lúc nhận.
     */
    public function request(ContentJob $job): array
    {
        $post = $job->post()->with(['images.output.generation.product'])->firstOrFail();
        $sample = PostSamples::get((string) $post->sample_key);
        // Bài "Outfit - theo sản phẩm" (2026-11-24): mỗi slide = ảnh outfit (2/3 trái) + 3 ảnh lịch sử tạo ảnh mới nhất của
        // sản phẩm (cột phải) + mã "MS<số thứ tự>" (bỏ id outfit 2026-12-05)
        $batch = $post->imageBatch()->first();
        // "Chọn giày theo Gu" kiểu mới (2026-12-21): images = 1 ảnh bìa 4 cô, shoe_pages = 4 trang giày worker dựng thêm SAU bìa
        $shoePages = $this->shoePages($post, $batch);
        // "1 đôi – nhiều cách phối" (2026-12-11): cùng 1 sản phẩm, không cột ảnh sản phẩm / mã; mỗi ảnh 1 nhãn (label)
        $oneShoe = $batch?->outfit_mode === \App\Models\ImageBatch::OUTFIT_MODE_ONE_SHOE;
        $byProduct = ! $oneShoe && ! $shoePages && \App\Models\ImageBatch::isProductMode($batch?->outfit_mode);
        $labels = $oneShoe ? array_values($batch->outfit_labels ?? []) : [];
        $library = app(\App\Services\ShopImageLibrary::class);

        return [
            'post_id' => $post->id,
            'sample_key' => $job->sample_key ?? $post->sample_key,
            'sample_name' => $sample['name'] ?? null,
            // true: worker phải gửi thêm 1 ảnh bìa ghép ở ĐẦU (số ảnh gửi = số nguyên liệu + 1). Bài có mẫu bìa: false,
            // bìa theo cover.layout
            'cover_collage' => empty($post->cover) && (bool) ($sample['cover_collage'] ?? false),
            // true (bài "Chọn giày theo Gu", 2026-12-02): worker thêm 1 SLIDE SẢN PHẨM ngay trước mỗi ảnh ->
            // gửi lại (bìa) + 2 x số ảnh: [bìa, sản phẩm 1, outfit 1, sản phẩm 2, outfit 2...]
            'product_slides' => self::pairsSlides($batch),
            // Có shoe_pages: worker gửi lại [bìa in hook từ images[0], trang giày 1..n], không thêm bìa nào khác
            ...($shoePages ? ['shoe_pages' => array_map(fn ($p) => Arr::except($p, 'generation_id'), $shoePages)] : []),
            'hook' => $post->hook,
            // Bìa lô "Outfit - theo sản phẩm" (2026-11-24): { background: 1 ảnh lịch sử tạo ảnh của sản phẩm (ngẫu nhiên trong
            // ảnh mới nhất) | null = dùng ảnh outfit đầu } -> in hook phía trên kiểu bìa tạp chí
            // Bài có mẫu bìa (a90-fe note/mau-bia.txt): { layout, label, subtitle ({n} đã thay), accent, background: link | null }
            'cover' => $this->templateCover($post) ?? $this->productBatchCover($post),
            'images' => $post->images->sortBy('position')->values()->map(function (SocialPostImage $i, int $k) use ($byProduct, $library, $post, $oneShoe, $labels) {
                $generation = $i->output?->generation;

                return [
                    'image_id' => $i->id,
                    'url' => $this->media->url($i->imagePath()),
                    'kind' => $generation ? ($generation->isOutfit() ? 'outfit' : 'product') : 'upload',
                    'product' => $generation?->product ? ['id' => $generation->product->id, 'name' => $generation->product->name,
                        // nhãn AI (skill gắn tag) ngắn gọn để in "Phối cùng ..." (bài Chọn giày theo Gu)
                        'label' => $generation->product->ai_label ?: $generation->product->name] : null,
                    // Tên outfit OOTD worker phối đồ đã vẽ (null = ảnh cũ / không phải ảnh outfit)
                    'outfit_title' => $generation?->outfit_title,
                    'text' => trim((string) $i->overlay_text) ?: null,
                    // Nhãn ảnh outfit thứ k (bài "1 đôi – nhiều cách phối"): content-worker in "01" + nhãn góc trên trái
                    ...($oneShoe ? ['label' => $labels[$k] ?? null] : []),
                    // Bỏ template chữ 2026-12-03: content-worker in theo kiểu cố định của dạng bài
                    ...($byProduct ? [
                        // tối đa PRODUCT_HISTORY ảnh TẠO CHO KÊNH CỦA BÀI (2026-12-02), thiếu = ô trống
                        'product_images' => $generation?->product_id
                            ? $library->productImages($post->user_id, $generation->product_id, $post->channel_id)->orderByDesc('id')->limit(self::PRODUCT_HISTORY)
                                ->get()->map(fn ($o) => $this->media->url($o->image_path))->values()->all()
                            : [],
                        // Mã = MS + số thứ tự ảnh trong bài (2026-12-05, bỏ id outfit OOTD)
                        'code' => 'MS'.($k + 1),
                    ] : []),
                ];
            })->all(),
        ];
    }

    /**
     * Lô bài "Chọn giày theo Gu" KIỂU CŨ (mode style, bài lên lịch trước 2026-12-21): worker thêm slide sản phẩm trước mỗi
     * ảnh. Xét theo LÔ, không theo bài viết mẫu, để bài cũ dựng / dựng lại vẫn đúng kiểu cũ.
     */
    private static function pairsSlides(?\App\Models\ImageBatch $batch): bool
    {
        return $batch?->outfit_mode === \App\Models\ImageBatch::OUTFIT_MODE_STYLE;
    }

    /**
     * 4 trang giày của lô OUTFIT_MODE_STYLE_COVER: [{ number, product_id, name, reason, image: link, generation_id }]; lô khác -> [].
     * Ảnh đã chốt lúc lập kế hoạch mà nay bị tắt / xoá -> ảnh mới nhất của sản phẩm cho kênh; hết ảnh thì báo lỗi dựng.
     */
    private function shoePages(SocialPost $post, ?\App\Models\ImageBatch $batch): array
    {
        if ($batch?->outfit_mode !== \App\Models\ImageBatch::OUTFIT_MODE_STYLE_COVER) {
            return [];
        }
        $library = app(\App\Services\ShopImageLibrary::class);

        return array_map(function (array $shoe, int $k) use ($post, $library) {
            $photos = $library->productImages($post->user_id, (int) $shoe['product_id'], $post->channel_id);
            $photo = (clone $photos)->whereKey((int) ($shoe['output_id'] ?? 0))->first() ?? $photos->orderByDesc('id')->first();

            return ['number' => $k + 1, 'product_id' => (int) $shoe['product_id'], 'name' => $shoe['name'], 'reason' => $shoe['reason'],
                'image' => $photo ? $this->media->url($photo->image_path) : null, 'generation_id' => $photo?->generation_id];
        }, array_values($batch->outfit_spec['shoes'] ?? []), array_keys(array_values($batch->outfit_spec['shoes'] ?? [])));
    }

    /**
     * Bài "1 đôi – nhiều cách phối" (2026-12-11): chèn khối "Cách phối" (nhãn + tên outfit từng ảnh, bỏ phần giày gốc) vào
     * nội dung bài khi dựng xong (App\Support\StylingCaption). Dựng lại thì thay khối cũ.
     *
     * @param  \Illuminate\Support\Collection<int, SocialPostImage>  $images  ảnh outfit theo thứ tự (không gồm bìa)
     */
    private function addStylingCaption(SocialPost $post, \Illuminate\Support\Collection $images): void
    {
        $batch = $post->imageBatch()->first(['id', 'outfit_mode', 'outfit_labels']);
        if ($batch?->outfit_mode !== \App\Models\ImageBatch::OUTFIT_MODE_ONE_SHOE) {
            return;
        }
        $labels = array_values($batch->outfit_labels ?? []);
        $images->loadMissing('output.generation');
        $looks = $images->values()->map(fn (SocialPostImage $i, int $k) => [
            'label' => $labels[$k] ?? null, 'title' => $i->output?->generation?->outfit_title,
        ])->all();
        $content = \App\Support\StylingCaption::apply((string) $post->content, \App\Support\StylingCaption::block($looks));
        if ($content !== (string) $post->content) {
            $post->content = $content;
            $post->save();
        }
    }

    /**
     * Bìa theo mẫu bìa (bản chụp social_posts.cover). Nền: ảnh chủ shop / lệnh chọn; bài lô "Outfit - theo sản phẩm" /
     * "Chọn giày theo Gu" thì A51 chọn như cũ (ảnh lịch sử tạo ảnh của sản phẩm đầu). {n} = số slide sau bìa.
     */
    private function templateCover(SocialPost $post): ?array
    {
        $cover = $post->cover;
        if (! $cover) {
            return null;
        }
        $outputId = $cover['background']['output_id'] ?? null;
        $output = $outputId ? \App\Models\GenerationOutput::query()->find($outputId) : null;
        $uploaded = $cover['background']['path'] ?? null;
        $background = $uploaded ? $this->media->url($uploaded)
            : ($output?->image_path ? $this->media->url($output->image_path) : ($this->productBatchCover($post)['background'] ?? null));
        $n = $post->images()->where('added_by_worker', false)->count();

        return [
            'layout' => $cover['layout'],
            'label' => $cover['label'] ?? null,
            'subtitle' => isset($cover['subtitle']) ? str_replace('{n}', (string) $n, $cover['subtitle']) : null,
            'accent' => $cover['accent'] ?? null,
            // Độ đậm khung chữ (%), bản chụp cũ không có = 100
            'accent_opacity' => (int) ($cover['accent_opacity'] ?? 100),
            // Màu chữ thường / màu nhấn cụm *...* (bố cục có khung), null = tự động
            'text_color' => $cover['text_color'] ?? null,
            'key_color' => $cover['key_color'] ?? null,
            // Cỡ chữ hook (% cỡ gốc), bản chụp cũ không có = 100
            'text_scale' => (int) ($cover['text_scale'] ?? 100),
            'background' => $background,
        ];
    }

    public const COVER_HISTORY = 10;

    /** Số ảnh lịch sử tạo ảnh của sản phẩm ở cột phải mỗi slide bài "Outfit - theo sản phẩm". */
    public const PRODUCT_HISTORY = 3;

    private function productBatchCover(SocialPost $post): ?array
    {
        $batch = $post->imageBatch()->first();
        if (! $batch || ! \App\Models\ImageBatch::isProductMode($batch->outfit_mode)) {
            return null;
        }
        // Sản phẩm của ảnh outfit ĐẦU (bìa từ sản phẩm đầu, 2026-11-24); chỉ ảnh tạo cho kênh của bài (2026-12-02)
        $productId = (int) \App\Models\Generation::query()
            ->whereKey($batch->images()->orderBy('position')->value('generation_id'))->value('product_id');
        $output = $productId ? app(\App\Services\ShopImageLibrary::class)->productImages($post->user_id, $productId, $post->channel_id)
            ->orderByDesc('id')->limit(self::COVER_HISTORY)->get()->shuffle()->first() : null;

        return [
            'style' => 'magazine',
            'background' => $output ? $this->media->url($output->image_path) : null,
            'background_output_id' => $output?->id,
        ];
    }

    /**
     * Worker gửi ảnh HOÀN CHỈNH theo thứ tự slide. Đủ số ảnh + cùng cỡ -> lưu, bài về hàng chờ đăng.
     *
     * @param  array<int, UploadedFile>  $files  files[0..n-1]
     */
    public function complete(Worker $worker, int $jobId, array $files): void
    {
        $job = $this->assigned($worker, $jobId);
        $post = $job->post()->firstOrFail();
        $images = $post->images()->orderBy('position')->get();
        $batch = $post->imageBatch()->first();
        $pages = $this->shoePages($post, $batch);
        $cover = ! $pages && self::addsCover($post); // có trang giày: ảnh của lô chính là bìa
        $pairs = self::pairsSlides($batch);
        $need = $images->count() * ($pairs ? 2 : 1) + ($cover ? 1 : 0) + count($pages);
        ksort($files);
        $files = array_values($files);
        if (count($files) !== $need) {
            throw new BusinessException('CONTENT_FILES_COUNT', "Cần đúng {$need} ảnh theo thứ tự slide".($cover ? ' (bìa ghép ở đầu)' : '')
                .($pairs ? ' (slide sản phẩm trước mỗi ảnh)' : '').($pages ? ' (bìa rồi tới các trang giày)' : '').', nhận '.count($files).'.', 422);
        }
        $sizes = array_map(fn (UploadedFile $f) => @getimagesize($f->getRealPath()) ?: [0, 0], $files);
        foreach ($sizes as $i => $size) {
            if ($size[0] !== $sizes[0][0] || $size[1] !== $sizes[0][1]) {
                throw new BusinessException('CONTENT_SIZE_MISMATCH', 'Ảnh #'.($i + 1)." cỡ {$size[0]}x{$size[1]} khác ảnh đầu {$sizes[0][0]}x{$sizes[0][1]} (TikTok sẽ cắt 3:4).", 422);
            }
        }

        // Lưu file trước (ngoài transaction), sau đó mới đổi trạng thái
        $paths = array_map(fn (UploadedFile $f) => $this->media->storeUpload($f, "content/{$post->id}"), $files);

        DB::transaction(function () use ($worker, $jobId, $paths, $cover, $pairs, $pages, $images, $post) {
            $job = $this->assigned($worker, $jobId, lock: true);
            // Slide worker thêm (bìa ghép, slide sản phẩm): ảnh upload, đánh dấu added_by_worker để làm lại thì bỏ
            // generation_id (trang giày): để đếm sản phẩm này đã dùng trong bài (ProductTagService::usage)
            $added = fn (string $path, int $position, ?int $generationId = null) => $post->images()->create(['image_path' => $path,
                'position' => $position, 'generation_id' => $generationId, 'added_by_worker' => true, 'overlay_path' => $path, 'overlay_status' => 'done']);
            $position = 1;
            if ($cover) {
                $added(array_shift($paths), $position++);
            }
            foreach ($images->values() as $image) {
                if ($pairs) {
                    $added(array_shift($paths), $position++);
                }
                SocialPostImage::query()->whereKey($image->id)->update(['overlay_path' => array_shift($paths), 'overlay_status' => 'done',
                    'position' => $position++]);
            }
            foreach ($pages as $page) {
                $added(array_shift($paths), $position++, $page['generation_id']);
            }
            $job->update(['status' => ContentJob::COMPLETED, 'finished_at' => now(), 'error_code' => null, 'error_message' => null]);

            $post = SocialPost::query()->lockForUpdate()->findOrFail($job->social_post_id);
            $this->addStylingCaption($post, $images);
            if ($post->status === SocialPostStatus::Generating) {
                if ($post->platforms) {
                    $post->syncStatus();
                    $post->save();
                } else {
                    // Bài tạo tay chưa chọn nền tảng (a90-fe note/mau-bia.txt): AI viết nội dung (nếu bật) rồi "Chờ gửi"
                    app(\App\Services\Social\SocialPostService::class)->contentBuilt($post);
                }
            }
        });
    }

    public function fail(Worker $worker, int $jobId, string $errorCode, ?string $errorMessage): void
    {
        DB::transaction(function () use ($worker, $jobId, $errorCode, $errorMessage) {
            $job = $this->assigned($worker, $jobId, lock: true);
            $job->update([
                'status' => ContentJob::FAILED,
                'finished_at' => now(),
                'error_code' => Str::limit($errorCode, 50, ''),
                'error_message' => $errorMessage ? Str::limit($errorMessage, 490) : null,
            ]);
            $post = SocialPost::query()->lockForUpdate()->findOrFail($job->social_post_id);
            $post->images()->where('overlay_status', 'pending')->update(['overlay_status' => 'failed']);
            if ($post->status === SocialPostStatus::Generating) {
                if (! $post->platforms && ! $post->hasManualContent()) {
                    $post->fill($post->defaultContent()); // bài tạo tay: dựng lỗi vẫn có tiêu đề mặc định để sửa / gửi
                }
                $post->status = SocialPostStatus::PendingReview;
                $post->last_error = ['code' => self::FAILED_CODE, 'message' => 'Dựng nội dung lỗi ('.$errorCode.'), sửa chữ hoặc bấm "Dựng lại".'];
                $post->save();
            }
        });
    }

    /** Bỏ các slide worker đã thêm (bìa ghép cũ) rồi đánh số lại vị trí 1..n. */
    private function removeWorkerSlides(SocialPost $post): void
    {
        if (! $post->images()->where('added_by_worker', true)->exists()) {
            return;
        }
        $post->images()->where('added_by_worker', true)->delete();
        foreach ($post->images()->orderBy('position')->get() as $n => $image) {
            $image->update(['position' => $n + 1]);
        }
    }

    /** Job đang processing được giao cho đúng worker; job đã bị thay (sửa chữ / làm lại) -> 409. */
    private function assigned(Worker $worker, int $jobId, bool $lock = false): ContentJob
    {
        $job = ContentJob::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($jobId);
        if (! $job || $job->worker_id !== $worker->id || $job->status !== ContentJob::PROCESSING) {
            throw new BusinessException('JOB_NOT_ASSIGNED', 'Job không còn được giao cho worker này.', 409);
        }

        return $job;
    }
}
