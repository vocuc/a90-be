<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OutputStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\AddressJob;
use App\Models\ChannelTextTemplate;
use App\Models\Generation;
use App\Models\GenerationOutput;
use App\Models\ImageBatch;
use App\Models\ContentJob;
use App\Models\ImageBatchImage;
use App\Models\ImageJob;
use App\Models\PlanJob;
use App\Models\Product;
use App\Models\ShippingOrder;
use App\Models\SocialPublishJob;
use App\Models\TagJob;
use App\Models\TopicJob;
use App\Models\Worker;
use App\Models\WorkerJob;
use App\Services\Channel\ContentJobService;
use App\Services\Channel\PlanJobService;
use App\Services\Channel\TagJobService;
use App\Services\Channel\TopicJobService;
use App\Services\MediaStorage;
use App\Services\Shipping\AddressJobService;
use App\Services\ShopImageLibrary;
use App\Services\Social\SocialPublishJobService;
use App\Services\WorkerJobService;
use App\Support\ProductTags;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * API CHUNG cho mọi worker (a90-fe note/gop-viec-worker.txt, chốt 2026-11-21): mọi việc lưu ở worker_jobs, phân biệt
 * bằng type = loại worker (image, outfit, content, publish). Worker nhận việc đúng loại của mình rồi trả kết quả.
 * Thay các API cũ /v1/jobs, /v1/content-jobs, /v1/post-jobs (đã bỏ).
 */
class WorkerJobController extends Controller
{
    public function __construct(
        private WorkerJobService $images,
        private ContentJobService $content,
        private SocialPublishJobService $publish,
        private TopicJobService $topics,
        private TagJobService $tags,
        private PlanJobService $plans,
        private AddressJobService $addresses,
    ) {}

    /**
     * GET /api/v1/worker-jobs: việc kế tiếp đúng loại của worker. 204: không có việc.
     * 200 { data: { id (mã việc worker_jobs), type: image|outfit|content|publish, ...dữ liệu theo loại } }
     *   image:   { output_id, request (dữ liệu gửi model), logo }
     *   outfit:  { output_id, kind, batch, product, history_images, use_product, first_image, logo, user_id }
     *   content: { request: { post_id, sample_key, sample_name, cover_collage, hook, images } }
     *   publish: { request: { type: photo|video, platforms, ... } }
     *   topic:   { request: { count, note, today, channel, persona, post_samples, holidays, existing_topics, tag_options,
     *              product_tags } } (worker lập chủ đề, skill Claude /lap-chu-de)
     *   tag:     { request: { products: [{ id, name, prompt_note, cover: { image_id, thumb_url }, ai_label, tags,
     *              tag_sources }], tag_options, label_max } } (worker gắn tag, skill Claude /gan-tag-san-pham)
     *   plan:    { request: { channel_id, channel_name, note } } (điều phối chạy skill Claude /lap-ke-hoach <id kênh>)
     *   address: { request: { order_id, address_type, images (url ảnh chat) } } (điều phối chạy skill Claude /doc-don-ghn)
     */
    public function next(Request $request, MediaStorage $media): JsonResponse|Response
    {
        $worker = $this->worker($request);
        // ?types=content,tag: worker điều phối chỉ hỏi loại máy còn chỗ trống (a90-fe note/worker-dieu-phoi.txt)
        $types = $worker->jobTypes();
        if ($request->filled('types')) {
            $types = array_values(array_intersect(array_map('trim', explode(',', (string) $request->query('types'))), $types));
        }
        foreach ($types as $type) {
            if ($data = $this->claimType($worker, $type, $media)) {
                return response()->json(['data' => $data]);
            }
        }

        return response()->noContent();
    }

    private function claimType(Worker $worker, string $type, MediaStorage $media): ?array
    {
        return match ($type) {
            Worker::TYPE_IMAGE, Worker::TYPE_OUTFIT => $this->nextImage($worker, $media),
            Worker::TYPE_CONTENT => ($job = $this->content->claim($worker))
                ? ['id' => $job->id, 'type' => WorkerJob::TYPE_CONTENT, 'request' => $this->content->request($job)] : null,
            Worker::TYPE_PUBLISH => ($job = $this->publish->claim($worker))
                ? ['id' => $job->id, 'type' => WorkerJob::TYPE_PUBLISH, 'request' => $this->publish->request($job)] : null,
            Worker::TYPE_TOPIC => ($job = $this->topics->claim($worker))
                ? ['id' => $job->id, 'type' => WorkerJob::TYPE_TOPIC, 'request' => $this->topics->request($job)] : null,
            Worker::TYPE_TAG => ($job = $this->tags->claim($worker))
                ? ['id' => $job->id, 'type' => WorkerJob::TYPE_TAG, 'request' => $this->tags->request($job)] : null,
            Worker::TYPE_PLAN => ($job = $this->plans->claim($worker))
                ? ['id' => $job->id, 'type' => WorkerJob::TYPE_PLAN, 'request' => $this->plans->request($job)] : null,
            Worker::TYPE_ADDRESS => ($job = $this->addresses->claim($worker))
                ? ['id' => $job->id, 'type' => WorkerJob::TYPE_ADDRESS, 'request' => $this->addresses->request($job)] : null,
            default => throw new BusinessException('WRONG_WORKER_TYPE', 'Loại worker không nhận việc.', 403),
        };
    }

    private function nextImage(Worker $worker, MediaStorage $media): ?array
    {
        $job = $this->images->claim($worker);
        if (! $job) {
            return null;
        }
        $output = $job->output;
        $generation = $output->generation()->with(['model', 'creative.config', 'user.creatorProfile'])->firstOrFail();
        if ($generation->isOutfit()) {
            return [...$this->outfitJob($output, $generation, $media), 'id' => $job->id, 'type' => WorkerJob::TYPE_OUTFIT, 'output_id' => $output->id];
        }

        // request: dữ liệu gửi tới model. logo: worker chèn vào ảnh trước khi gửi kết quả (để ngoài request vì worker
        // dán nguyên request cho model). Phải trả kết quả trong ai90.worker.lease_minutes, quá hạn việc giao worker khác.
        return [
            'id' => $job->id,
            'type' => WorkerJob::TYPE_IMAGE,
            'output_id' => $output->id,
            'request' => $this->request($generation, $media),
            'logo' => $this->logo($generation, $media),
        ];
    }

    /**
     * POST /api/v1/worker-jobs/{id}: status=completed|failed (+ error_code, error_message khi failed) và kết quả theo loại:
     *   image / outfit: file image (+ title: hook bìa lô phối đồ)
     *   content: files[0..n-1] (ảnh hoàn chỉnh theo thứ tự slide; cover_collage thì thêm bìa ở đầu)
     *   publish: post_url
     *   topic: topics [{ name, tags }] -> data.result { created, skipped, errors }
     *   tag: items [{ id, image_id, ai_label, tags }] -> data.result { updated, skipped (trường chủ shop giữ), errors }
     *   plan: summary (báo cáo cuối của Claude) -> data.result { summary, plan_id, plan_status }
     *   address: order { to_name, to_phone, street, ward, district, province, raw_address, cod_amount,
     *            low_confidence_fields }, location { address_type, province_id, district_id, ward_code, street } | null
     *            -> data.result { has_ward }
     * 409 JOB_NOT_ASSIGNED: việc không còn của worker (quá hạn, bị thay, sai loại).
     */
    public function submit(Request $request, int $id): JsonResponse
    {
        $worker = $this->worker($request);
        $job = WorkerJob::query()->findOrFail($id);
        if (! $worker->hasType($job->type)) {
            throw new BusinessException('JOB_NOT_ASSIGNED', 'Job không còn được giao cho worker này.', 409);
        }
        $base = [
            'status' => ['required', 'in:completed,failed'],
            'error_code' => ['required_if:status,failed', 'nullable', 'string', 'max:50', 'regex:/^[A-Z0-9_]+$/'],
            'error_message' => ['nullable', 'string', 'max:490'],
        ];

        if ($job->type === WorkerJob::TYPE_ADDRESS) {
            $data = $request->validate([...$base,
                'order' => ['required_if:status,completed', 'nullable', 'array'],
                ...array_fill_keys(array_map(fn ($f) => "order.{$f}", ['to_name', 'to_phone', 'street', 'ward', 'district', 'province', 'raw_address']),
                    ['nullable', 'string', 'max:2000']),
                'order.cod_amount' => ['nullable', 'integer'],
                'order.low_confidence_fields' => ['nullable', 'array'],
                'order.low_confidence_fields.*' => ['string', 'max:50'],
                'location' => ['nullable', 'array'],
                'location.address_type' => ['required_with:location', 'in:'.implode(',', ShippingOrder::ADDRESS_TYPES)],
                'location.province_id' => ['nullable', 'integer'],
                'location.district_id' => ['nullable', 'integer'],
                'location.ward_code' => ['nullable', 'string', 'max:20'],
                'location.street' => ['nullable', 'string', 'max:500'],
            ]);
            if ($data['status'] === 'completed') {
                $result = $this->addresses->complete($worker, $id, $data['order'], $data['location'] ?? null);

                return response()->json(['data' => ['id' => $id, 'type' => $job->type, 'status' => WorkerJob::COMPLETED, 'result' => $result]]);
            }
            $this->addresses->fail($worker, $id, $data['error_code'], $data['error_message'] ?? null);
        } elseif ($job->type === WorkerJob::TYPE_PLAN) {
            $data = $request->validate([...$base, 'summary' => ['nullable', 'string', 'max:20000']]);
            if ($data['status'] === 'completed') {
                $result = $this->plans->complete($worker, $id, $data['summary'] ?? null);

                return response()->json(['data' => ['id' => $id, 'type' => $job->type, 'status' => WorkerJob::COMPLETED, 'result' => $result]]);
            }
            $this->plans->fail($worker, $id, $data['error_code'], $data['error_message'] ?? null);
        } elseif ($job->type === WorkerJob::TYPE_TAG) {
            $data = $request->validate([...$base, 'items' => ['nullable', 'array', 'max:'.TagJob::MAX_PRODUCTS]]);
            if ($data['status'] === 'completed') {
                $result = $this->tags->complete($worker, $id, $data['items'] ?? []);

                return response()->json(['data' => ['id' => $id, 'type' => $job->type, 'status' => WorkerJob::COMPLETED, 'result' => $result]]);
            }
            $this->tags->fail($worker, $id, $data['error_code'], $data['error_message'] ?? null);
        } elseif ($job->type === WorkerJob::TYPE_TOPIC) {
            $data = $request->validate([...$base,
                'topics' => ['nullable', 'array', 'max:'.(TopicJob::COUNT_MAX * 2)],
            ]);
            if ($data['status'] === 'completed') {
                $result = $this->topics->complete($worker, $id, $data['topics'] ?? []);

                return response()->json(['data' => ['id' => $id, 'type' => $job->type, 'status' => WorkerJob::COMPLETED, 'result' => $result]]);
            }
            $this->topics->fail($worker, $id, $data['error_code'], $data['error_message'] ?? null);
        } elseif ($job->type === WorkerJob::TYPE_CONTENT) {
            $data = $request->validate([...$base,
                'files' => ['required_if:status,completed', 'array', 'max:20'],
                'files.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
            ]);
            $data['status'] === 'completed'
                ? $this->content->complete($worker, $id, $request->file('files', []))
                : $this->content->fail($worker, $id, $data['error_code'], $data['error_message'] ?? null);
        } elseif ($job->type === WorkerJob::TYPE_PUBLISH) {
            $data = $request->validate([...$base, 'post_url' => ['nullable', 'string', 'max:500', 'url:http,https']]);
            $publishJob = SocialPublishJob::query()->findOrFail($id);
            $data['status'] === 'completed'
                ? $this->publish->complete($worker, $publishJob, $data['post_url'] ?? null)
                : $this->publish->fail($worker, $publishJob, $data['error_code'], $data['error_message'] ?? null);
        } else {
            $data = $request->validate([...$base,
                'image' => ['required_if:status,completed', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('ai90.worker.output_max_size_kb')],
                // Ảnh bìa lô phối đồ: hook bìa -> tiêu đề lô (ảnh outfit sau chọn outfit theo tiêu đề này)
                'title' => ['nullable', 'string', 'max:255'],
                // Ảnh outfit lô phối đồ (2026-12-02): id + tên outfit OOTD đã vẽ -> bài "Outfit - theo sản phẩm" in mã
                // MS<outfit_id>, bài "Chọn giày theo Gu" in tên outfit lên slide sản phẩm
                'outfit_id' => ['nullable', 'integer', 'min:1'],
                'outfit_title' => ['nullable', 'string', 'max:255'],
            ]);
            $imageJob = ImageJob::query()->findOrFail($id);
            if ($data['status'] === 'completed') {
                $this->images->complete($worker, $imageJob, $data['image']);
                $this->saveBatchTitle($imageJob->output()->firstOrFail(), $data['title'] ?? null);
                $this->saveOutfit($imageJob->output()->firstOrFail(), $data['outfit_id'] ?? null, $data['outfit_title'] ?? null);
            } else {
                $this->images->fail($worker, $imageJob, $data['error_code'], $data['error_message'] ?? null);
            }
        }

        return response()->json(['data' => ['id' => $id, 'type' => $job->type, 'status' => WorkerJob::query()->whereKey($id)->value('status')]]);
    }

    /**
     * GET /api/v1/worker-jobs/{id}/areas?address_type=old|new&province_id=&district_id=: danh mục GHN cho việc address đang
     * làm. Không province_id -> tỉnh; old + province_id -> quận; old + district_id hoặc new + province_id -> phường.
     */
    public function areas(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'address_type' => ['required', 'in:'.implode(',', ShippingOrder::ADDRESS_TYPES)],
            'province_id' => ['nullable', 'integer'],
            'district_id' => ['nullable', 'integer'],
        ]);

        return response()->json(['data' => $this->addresses->areas($this->worker($request), $id, $data['address_type'],
            isset($data['province_id']) ? (int) $data['province_id'] : null, isset($data['district_id']) ? (int) $data['district_id'] : null)]);
    }

    /**
     * GET /api/v1/worker-jobs/{id}/batch: lô của việc ảnh lô phối đồ worker đang / đã làm: id, title (hook bìa; null khi
     * bìa chưa xong / lỗi), position, total. Ảnh outfit đọc tiêu đề lô để chọn outfit đúng chủ đề.
     */
    public function batch(Request $request, int $id): JsonResponse
    {
        $job = ImageJob::query()->whereKey($id)->where('worker_id', $this->worker($request)->id)->firstOrFail();
        $image = ImageBatchImage::query()->where('output_id', $job->generation_output_id)->firstOrFail();

        return response()->json(['data' => $this->batchInfo($image)]);
    }

    /**
     * POST /api/v1/worker-jobs/{id}/extend: gia hạn việc đang làm (mọi loại; đăng bài không có hạn -> giữ nguyên).
     * 409 JOB_NOT_ASSIGNED: việc không còn của worker.
     */
    public function extend(Request $request, int $id): JsonResponse
    {
        $worker = $this->worker($request);
        $job = WorkerJob::query()->findOrFail($id);
        if (in_array($job->type, [WorkerJob::TYPE_IMAGE, WorkerJob::TYPE_OUTFIT], true)) {
            $job = $this->images->extend($worker, ImageJob::query()->findOrFail($id));
        } else {
            $job = DB::transaction(function () use ($worker, $id) {
                $locked = WorkerJob::query()->lockForUpdate()->findOrFail($id);
                if ($locked->status !== WorkerJob::PROCESSING || $locked->worker_id !== $worker->id || ! $worker->hasType($locked->type)) {
                    throw new BusinessException('JOB_NOT_ASSIGNED', 'Job không còn được giao cho worker này.', 409);
                }
                $minutes = match ($locked->type) {
                    WorkerJob::TYPE_CONTENT => ContentJob::LEASE_MINUTES,
                    WorkerJob::TYPE_TOPIC => TopicJob::LEASE_MINUTES,
                    WorkerJob::TYPE_TAG => TagJob::LEASE_MINUTES,
                    WorkerJob::TYPE_PLAN => PlanJob::LEASE_MINUTES,
                    WorkerJob::TYPE_ADDRESS => AddressJob::LEASE_MINUTES,
                    default => null,
                };
                if ($minutes) {
                    // Dựng nội dung tính hạn theo claimed_at (ContentJobService::claim)
                    $locked->update(['lease_expires_at' => now()->addMinutes($minutes), 'claimed_at' => now()]);
                }

                return $locked;
            });
        }

        return response()->json(['data' => ['id' => $job->id, 'lease_expires_at' => $job->lease_expires_at?->toIso8601String()]]);
    }


    /**
     * Logo = ảnh đại diện HIỆN TẠI của shop chủ generation; null khi không chèn
     * hoặc không còn logo.
     */
    private function logo(Generation $generation, MediaStorage $media): ?array
    {
        $path = $generation->insert_logo ? $generation->user?->logoPath() : null;

        return $path ? ['url' => $media->url($path)] : null;
    }

    /**
     * Yêu cầu gửi tới model dạng phẳng: mỗi ảnh đầu vào một khoá camelCase (anh_san_pham -> anhSanPham),
     * gồm cả ảnh nguyên liệu ẩn của Creator, kèm prompt đã ghép, tỉ lệ khung hình và tên model.
     */
    private function request(Generation $generation, MediaStorage $media): array
    {
        $paths = [...($generation->asset_paths ?? []), ...($generation->input_paths ?? [])];
        // Cột JSON của MySQL không giữ thứ tự khoá -> xếp lại theo thứ tự trường trong form
        $order = array_flip(array_column($generation->creative->config?->input_schema ?? [], 'key'));
        uksort($paths, fn ($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        $images = [];
        foreach ($paths as $key => $path) {
            $images[Str::camel($key)] = $media->url($path);
        }

        return [
            ...$images,
            'prompt' => $generation->prompt_snapshot,
            'aspectRatio' => $generation->aspect_ratio,
            'modelDisplayName' => $generation->model->name,
        ];
    }

    /**
     * Ảnh xong kèm title -> tiêu đề lô (bỏ dấu * tô màu từ khoá). Được đặt tiêu đề: ảnh bìa, và ảnh outfit ĐẦU TIÊN
     * (vị trí 2) của lô không dùng sản phẩm (ảnh này làm trước bìa, 2026-11-16). Ảnh khác: bỏ qua title.
     */
    /** Ghi id + tên outfit OOTD vào generation của ảnh outfit (bỏ qua ảnh không phải outfit). */
    private function saveOutfit(GenerationOutput $output, ?int $outfitId, ?string $title): void
    {
        if (! $outfitId) {
            return;
        }
        $title = trim(preg_replace('/\s+/u', ' ', (string) $title));
        Generation::query()->whereKey($output->generation_id)->whereIn('kind', Generation::OUTFIT_KINDS)
            ->update(['outfit_id' => $outfitId, 'outfit_title' => $title !== '' ? $title : null]);
    }

    private function saveBatchTitle(GenerationOutput $output, ?string $title): void
    {
        $title = trim(str_replace('*', '', (string) $title));
        $generation = $output->generation;
        if ($title === '' || ! $generation || ! in_array($generation->kind, Generation::OUTFIT_KINDS, true)) {
            return;
        }
        $image = ImageBatchImage::query()->where('output_id', $output->id)->first();
        if (! $image) {
            return;
        }
        $firstOutfit = $generation->kind === Generation::KIND_OUTFIT && $image->position === 2 && (int) $generation->product_id === 0;
        if ($generation->kind === Generation::KIND_OUTFIT_COVER || $firstOutfit) {
            // Lô có hook cố định (bài kế hoạch lookbook): giữ nguyên tiêu đề, không để worker ghi đè
            ImageBatch::query()->whereKey($image->image_batch_id)->where('hook_locked', false)->update(['title' => $title]);
        }
    }

    /**
     * Ảnh bìa lô không dùng sản phẩm: ảnh outfit đầu tiên (vị trí 2) đã xong của lô -> worker dựng bìa từ ảnh này + tiêu đề
     * lô theo mẫu bìa. Chưa xong / lỗi / không phải bìa lô không sản phẩm -> null (worker tự vẽ bìa như cũ).
     */
    private function firstImage(?ImageBatchImage $image, Generation $generation, MediaStorage $media): ?array
    {
        if (! $image || $generation->kind !== Generation::KIND_OUTFIT_COVER || (int) $generation->product_id > 0) {
            return null;
        }
        $first = ImageBatchImage::query()->where('image_batch_id', $image->image_batch_id)->where('position', 2)
            ->with('output')->first()?->output;
        if (! $first || $first->status !== OutputStatus::Completed || ! $first->image_path) {
            return null;
        }

        return ['id' => $first->id, 'url' => $media->url($first->image_path)];
    }

    /** Ảnh outfit thứ mấy của lô (lô theo sản phẩm không có bìa trong lô: vị trí 1 = outfit 1) + chữ in lên ảnh đó. */
    private function outfitText(?ImageBatch $batch, int $position): array
    {
        $index = $position - (ImageBatch::isProductMode($batch?->outfit_mode) ? 1 : 2);
        // "1 đôi – nhiều cách phối" (2026-12-11): ảnh k tìm outfit theo hashtag outfit_tags[k] (look_tag); chữ do
        // content-worker in -> worker phối đồ nhận text rỗng
        if ($batch?->outfit_mode === ImageBatch::OUTFIT_MODE_ONE_SHOE) {
            return ['outfit_index' => max(1, $index + 1), 'text' => '', 'look_tag' => $index >= 0 ? ($batch->outfit_tags[$index] ?? null) : null,
                'look_label' => $index >= 0 ? ($batch->outfit_labels[$index] ?? null) : null];
        }

        return ['outfit_index' => max(1, $index + 1), 'text' => $index >= 0 ? (string) ($batch?->outfit_labels[$index] ?? '') : ''];
    }

    /** @return int[] */
    private function outfitPicks(?ImageBatch $batch, int $position): array
    {
        $index = $position - (ImageBatch::isProductMode($batch?->outfit_mode) ? 1 : 2);

        return $index >= 0 ? array_map('intval', $batch?->outfit_picks[$index] ?? []) : [];
    }

    /** { gu, scene, shoes: [{ product_id, label, tags, look, image_url }] } theo thứ tự trên bìa; image_url = ảnh giày thật. */
    private function styleCover(ImageBatch $batch): array
    {
        $spec = $batch->outfit_spec ?? [];
        $products = Product::query()->with('images')->whereKey(array_column($spec['shoes'] ?? [], 'product_id'))->get()->keyBy('id');

        return [
            'gu' => $spec['gu'] ?? '',
            'scene' => $spec['scene'] ?? '',
            'shoes' => array_map(function (array $shoe) use ($products) {
                $product = $products->get((int) $shoe['product_id']);
                $photo = $product?->images->firstWhere('field_key', Product::MAIN_IMAGE_KEY) ?? $product?->images->first();

                return ['product_id' => (int) $shoe['product_id'], 'label' => $product?->ai_label ?: $product?->name, 'tags' => $product?->tags,
                    'look' => $shoe['look'], 'image_url' => $photo ? app(MediaStorage::class)->url($photo->path) : null];
            }, $spec['shoes'] ?? []),
        ];
    }

    private function batchInfo(ImageBatchImage $image): array
    {
        $batch = ImageBatch::query()->find($image->image_batch_id);

        return [
            'id' => $image->image_batch_id,
            'title' => $batch?->title,
            // true: lô có sẵn hook (bài kế hoạch lookbook) -> worker KHÔNG tạo hook, dùng title làm hook bìa;
            // outfit_tags: hashtag chủ đề để tìm outfit trên OOTD (a90-fe note/xay-kenh-tiktok/bai-viet-mau/lookbook.txt)
            'hook_locked' => (bool) $batch?->hook_locked,
            'outfit_tags' => $batch?->outfit_tags ?? [],
            // Chữ từng ảnh outfit (outfit.texts của bài, 2026-11-24): phần tử 0 = ảnh outfit đầu tiên; worker in theo
            // kiểu chữ cố định. outfit_index = thứ tự ảnh outfit (1..), text = chữ của ảnh này ("" = không chữ)
            'outfit_labels' => $batch?->outfit_labels ?? [],
            ...$this->outfitText($batch, $image->position),
            // Bộ đồ OOTD lệnh lập kế hoạch đã chọn cho ảnh này [id chính, id dự phòng...] (2026-12-17): worker CHỈ vẽ các bộ này;
            // rỗng = worker tự chọn theo hashtag (lô cũ / lô tạo tay / ảnh bìa)
            'outfit_picks' => $this->outfitPicks($batch, $image->position),
            // 'product' (bài "Outfit - theo sản phẩm", 2026-11-24): chọn outfit OOTD cùng loại giày với product.shoe_type, vẽ
            // bằng Google Flow (ảnh sản phẩm + ảnh gốc outfit), giày đúng theo ảnh sản phẩm; null = lô thường (ChatGPT)
            'outfit_mode' => $batch?->outfit_mode,
            // 'style_cover' (bài "Chọn giày theo Gu" kiểu mới, 2026-12-21): vẽ 1 ảnh bìa 4 cô theo khối này
            ...($batch?->outfit_mode === ImageBatch::OUTFIT_MODE_STYLE_COVER ? ['style_cover' => $this->styleCover($batch)] : []),
            'position' => $image->position,
            'total' => ImageBatchImage::query()->where('image_batch_id', $image->image_batch_id)->count(),
        ];
    }

    /**
     * Job lô phối đồ: worker (skill Claude) tự chọn / tạo outfit, tạo ảnh, in hook rồi gửi ảnh có hook.
     * product.images: mọi ảnh sản phẩm theo field_key; batch.position 1 = ảnh bìa.
     */
    private function outfitJob(GenerationOutput $output, Generation $generation, MediaStorage $media): array
    {
        $image = ImageBatchImage::query()->where('output_id', $output->id)->first();
        $product = Product::query()->with('images', 'hashtags')->find($generation->product_id);

        return [
            'id' => $output->id,
            'kind' => $generation->kind,
            // batch.title: tiêu đề lô = hook bìa (ảnh bìa làm trước); ảnh outfit chọn outfit theo chủ đề này
            'batch' => $image ? $this->batchInfo($image) : null,
            'user_id' => $generation->user_id,
            'product' => $product ? [
                'id' => $product->id,
                'name' => $product->name,
                'prompt_note' => $product->prompt_note,
                'hashtags' => $product->hashtags->pluck('name')->values(),
                // Tag AI (ProductTags): ai_label + tags; shoe_type = loại giày (tags.kieu, hashtag dùng chung với OOTD):
                // { tag, ten, nhom, cung_tag, cung_nhom } để worker chọn outfit cùng hashtag trước, cùng nhóm sau; null = chưa gắn
                'ai_label' => $product->ai_label,
                'tags' => $product->tags,
                'shoe_type' => ProductTags::shoeMatch($product->tags['kieu'] ?? null),
                'images' => $product->images->map(fn ($i) => ['field_key' => $i->field_key, 'url' => $media->url($i->path)])->values(),
            ] : null,
            // Ảnh trong lịch sử tạo ảnh của sản phẩm (ảnh creative đã xong, chưa tắt, mới nhất trước): worker chọn ảnh
            // chụp cận giày làm ảnh giày cho bìa + ChatGPT thay cho ảnh sản phẩm gốc (yêu cầu người dùng 2026-11-14)
            'history_images' => $product ? $this->historyImages($generation->user_id, $product->id, $media) : [],
            // false: lô không dùng ảnh sản phẩm (công tắc trên /batches/auto) -> worker vẽ theo ảnh gốc outfit + người mẫu,
            // ảnh bìa cũng vẽ mới (outfit khác các ảnh outfit của lô)
            'use_product' => (int) $generation->product_id > 0,
            // Bìa lô không dùng sản phẩm: ảnh outfit đầu tiên đã xong của lô (bìa = ảnh này + tiêu đề lô theo mẫu bìa)
            'first_image' => $this->firstImage($image, $generation, $media),
            'logo' => $this->logo($generation, $media),
        ];
    }

    public const HISTORY_IMAGES = 30;

    private function historyImages(int $userId, int $productId, MediaStorage $media): array
    {
        return app(ShopImageLibrary::class)->productImages($userId, $productId)
            ->whereHas('generation', fn ($q) => $q->where('kind', Generation::KIND_CREATIVE))
            ->with('generation.creative:id,title')
            ->orderByDesc('id')->limit(self::HISTORY_IMAGES)->get()
            ->map(fn (GenerationOutput $o) => [
                'id' => $o->id,
                'url' => $media->url($o->image_path),
                'creative' => $o->generation?->creative?->title,
            ])->values()->all();
    }

    private function worker(Request $request): Worker
    {
        return $request->attributes->get('worker');
    }
}
