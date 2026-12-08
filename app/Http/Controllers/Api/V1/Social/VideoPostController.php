<?php

namespace App\Http\Controllers\Api\V1\Social;

use App\Enums\SocialPlatform;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Resources\SocialPostResource;
use App\Models\GenerationOutput;
use App\Models\Hashtag;
use App\Models\Product;
use App\Models\SocialPost;
use App\Models\VideoTemplate;
use App\Services\MediaStorage;
use App\Services\ShopImageLibrary;
use App\Services\Social\SocialContentJobService;
use App\Services\Social\SocialPublishJobService;
use App\Services\Social\VideoPostService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Bài đăng video có lịch của chủ shop (note/lap-lich-worker.txt ở repo frontend), cần hồ sơ người bán.
 * Danh sách / xem / xoá bài dùng chung API bài đăng (/social/posts).
 */
class VideoPostController extends Controller
{
    public function __construct(private VideoPostService $videos) {}

    /**
     * "Tạo video": channel_id (chỉ ảnh của kênh, worker của kênh dựng + đăng), platforms (mặc định ['tiktok']), count, first_at (giờ đăng bài đầu), gap_min / gap_max (phút giữa 2 bài liên tiếp).
     * 201 { data: { created, requested, stopped: null|no_template|not_enough_images, post_ids } }.
     * Không tạo được bài nào: 422 VIDEO_NO_TEMPLATE / VIDEO_NOT_ENOUGH_IMAGES.
     */
    public function auto(Request $request): JsonResponse
    {
        $data = $request->validate([
            'channel_id' => ['required', 'integer'],
            'platforms' => ['nullable', 'array', 'min:1'],
            'platforms.*' => ['string', 'distinct', Rule::enum(SocialPlatform::class)],
            'count' => ['required', 'integer', 'min:1', 'max:'.VideoPostService::MAX_COUNT],
            'first_at' => ['required', 'date'],
            'gap_min' => ['required', 'integer', 'min:0', 'max:'.VideoPostService::MAX_GAP_MINUTES],
            'gap_max' => ['required', 'integer', 'gte:gap_min', 'max:'.VideoPostService::MAX_GAP_MINUTES],
            'idempotency_key' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9-]+$/'],
        ], [
            ...PostController::platformMessages(),
            'channel_id.required' => 'Chọn kênh.',
            'count.max' => 'Mỗi lần tạo tối đa '.VideoPostService::MAX_COUNT.' bài.',
            'gap_max.gte' => 'Khoảng cách tối đa phải lớn hơn hoặc bằng tối thiểu.',
            'gap_min.max' => 'Khoảng cách tối đa '.VideoPostService::MAX_GAP_MINUTES.' phút.',
            'gap_max.max' => 'Khoảng cách tối đa '.VideoPostService::MAX_GAP_MINUTES.' phút.',
        ]);

        $user = $request->user();
        $channel = $this->videos->findChannel($user, (int) $data['channel_id']);
        $result = $this->videos->autoCreate(
            $user, $channel, $data['platforms'] ?? [SocialPlatform::Tiktok->value], (int) $data['count'], Carbon::parse($data['first_at'])->setTimezone(config('app.timezone')),
            (int) $data['gap_min'], (int) $data['gap_max'], $data['idempotency_key'],
        );

        if ($result['created'] === 0) {
            throw match ($result['stopped']) {
                VideoPostService::STOP_NO_TEMPLATE => new BusinessException('VIDEO_NO_TEMPLATE', 'Chưa có video template nào có số ảnh. Hãy thêm template hoặc điền số ảnh cho template.', 422),
                default => new BusinessException('VIDEO_NOT_ENOUGH_IMAGES', 'Không sản phẩm nào có đủ ảnh của kênh "'.$channel->name.'" cho các template. Hãy tạo thêm ảnh cho sản phẩm ở kênh này.', 422),
            };
        }

        return response()->json(['data' => $result], 201);
    }

    /**
     * Tab "Thủ công" của "Tạo video": channel_id (ảnh phải của kênh), video_template_id, product_id?, images[{generation_id, output_id}] (đúng số
     * ảnh template), scheduled_at, idempotency_key -> 201 { data: SocialPost }. AI viết nội dung (trừ phí, thiếu -> 402).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...self::selectionRules(),
            'idempotency_key' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9-]+$/'],
        ], self::selectionMessages());
        $data['scheduled_at'] = Carbon::parse($data['scheduled_at'])->setTimezone(config('app.timezone'));

        return $this->resource($this->videos->manualCreate($request->user(), $data))->response()->setStatusCode(201);
    }

    /** Sửa bài video (popup "Sửa"): mọi thứ, khi worker chưa nhận hoặc bài lỗi. */
    public function update(Request $request, int $post): SocialPostResource
    {
        $post = $this->findVideo($request, $post);
        $data = $request->validate([
            ...self::selectionRules(),
            'title' => ['nullable', 'string', 'max:'.SocialPost::TITLE_MAX],
            'content' => ['nullable', 'string', 'max:'.SocialPost::CONTENT_MAX],
            'hashtags' => ['nullable', 'array', 'max:'.SocialPost::MAX_HASHTAGS],
            'hashtags.*' => ['string', 'max:50', 'regex:'.Hashtag::PATTERN],
        ], [
            ...self::selectionMessages(),
            'hashtags.max' => 'Tối đa '.SocialPost::MAX_HASHTAGS.' hashtag.',
        ]);
        $data['scheduled_at'] = Carbon::parse($data['scheduled_at'])->setTimezone(config('app.timezone'));

        return $this->resource($this->videos->update($request->user(), $post, $data));
    }

    /** "Đăng lại" (bài lỗi) / "Tạo lại" (worker im lặng): bài về chờ tới giờ. Như POST /social/posts/{id}/retry. */
    public function retry(Request $request, int $post, SocialPublishJobService $publisher): SocialPostResource
    {
        return $this->resource($publisher->retry($request->user(), $this->findVideo($request, $post)));
    }

    /**
     * Ảnh chọn cho bài trong popup Sửa: channel_id (bắt buộc, chỉ ảnh của kênh - note/bai-dang-theo-kenh.txt ở repo
     * frontend); product_id -> ảnh của sản phẩm; không gửi -> mọi ảnh đã tạo cho kênh. Mới nhất trước. { data: [{ generation_id, output_id, thumb_url, image_url }], meta }.
     */
    public function images(Request $request, ShopImageLibrary $library, MediaStorage $media): JsonResponse
    {
        $data = $request->validate([
            'channel_id' => ['required', 'integer', Rule::exists('channels', 'id')->where('user_id', $request->user()->id)],
            'product_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:60'],
        ], ['channel_id.required' => 'Chọn kênh.', 'channel_id.exists' => 'Kênh không tồn tại.']);
        $channelId = (int) $data['channel_id'];
        $userId = $request->user()->id;
        if ($productId = $data['product_id'] ?? null) {
            Product::query()->accessibleBy($request->user())->findOrFail($productId);
        }

        $page = ($productId ? $library->productImages($userId, (int) $productId, $channelId) : $library->allImages($userId, $channelId))
            ->latest('id')
            ->paginate($data['per_page'] ?? 40, ['id', 'generation_id', 'image_path', 'thumb_path']);

        return response()->json([
            'data' => collect($page->items())->map(fn (GenerationOutput $o) => [
                'generation_id' => $o->generation_id,
                'output_id' => $o->id,
                'thumb_url' => $media->url($o->thumbPathOrOriginal()),
                'image_url' => $media->url($o->image_path),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Template dùng được cho bài video (có số ảnh), để popup Sửa chọn. */
    public function templates(Request $request): JsonResponse
    {
        return response()->json(['data' => VideoTemplate::query()
            ->where('user_id', $request->user()->id)
            ->usable()
            ->orderBy('name')
            ->get(['id', 'name', 'video_url', 'image_count'])]);
    }

    /** Kênh, nền tảng, template, sản phẩm, ảnh, giờ đăng: dùng chung cho tạo thủ công và sửa. */
    private static function selectionRules(): array
    {
        return [
            'channel_id' => ['required', 'integer'],
            ...PostController::platformRules(),
            'video_template_id' => ['required', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'images' => ['required', 'array', 'min:1', 'max:'.SocialPost::MAX_IMAGES],
            'images.*.generation_id' => ['required', 'integer'],
            'images.*.output_id' => ['required', 'integer', 'distinct'],
            'scheduled_at' => ['required', 'date'],
        ];
    }

    private static function selectionMessages(): array
    {
        return [
            ...PostController::platformMessages(),
            'channel_id.required' => 'Chọn kênh.',
            'video_template_id.required' => 'Chọn template.',
            'images.required' => 'Chọn ảnh cho bài.',
            'images.*.output_id.distinct' => 'Ảnh bị chọn trùng.',
            'scheduled_at.required' => 'Chọn giờ đăng.',
        ];
    }

    private function findVideo(Request $request, int $id): SocialPost
    {
        return SocialPost::query()
            ->where('user_id', $request->user()->id)
            ->where('type', SocialPost::TYPE_VIDEO)
            ->findOrFail($id);
    }

    private function resource(SocialPost $post): SocialPostResource
    {
        return new SocialPostResource($post->fresh(SocialPostResource::RELATIONS));
    }
}
