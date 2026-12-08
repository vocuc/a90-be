<?php

namespace App\Services\Social;

use App\Enums\PlatformPublishStatus;
use App\Enums\SocialPlatform;
use App\Enums\SocialPostStatus;
use App\Exceptions\BusinessException;
use App\Models\Channel;
use App\Models\Generation;
use App\Models\GenerationOutput;
use App\Models\Product;
use App\Models\SocialPost;
use App\Models\User;
use App\Models\VideoTemplate;
use App\Models\Worker;
use App\Services\AuditLogger;
use App\Services\ShopImageLibrary;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bài đăng video có lịch (note/lap-lich-worker.txt ở repo frontend).
 * - Chủ shop bấm "Tạo video": chọn kênh (worker của kênh dựng + đăng; chỉ ảnh của kênh), nền tảng, số bài, giờ đăng bài đầu, khoảng cách tối thiểu / tối đa giữa 2 bài. Mỗi bài:
 *   template ngẫu nhiên (có số ảnh), sản phẩm ngẫu nhiên đủ ảnh, ảnh ngẫu nhiên của sản phẩm; AI viết tiêu đề / nội dung /
 *   hashtag (trừ phí từng bài, hết tiền thì dừng, bài đã tạo giữ nguyên). Giờ bài sau = bài trước + số phút ngẫu nhiên.
 * - Sửa mọi thứ khi worker chưa nhận (queued) hoặc bài lỗi (pending_review).
 * - Worker nhận / báo kết quả, "Đăng lại" / "Tạo lại": chung với bài ảnh (SocialPublishJobService,
 *   note/gop-luong-dang-bai.txt ở repo frontend).
 */
class VideoPostService
{
    public const MAX_COUNT = 50;

    /** Khoảng cách tối đa giữa 2 bài (phút): 1 ngày. */
    public const MAX_GAP_MINUTES = 1440;

    public const STOP_NO_TEMPLATE = 'no_template';

    public const STOP_NOT_ENOUGH_IMAGES = 'not_enough_images';

    public function __construct(
        private ShopImageLibrary $library,
        private SocialContentJobService $contentJobs,
        private SocialPostService $posts,
        private AuditLogger $audit,
    ) {}

    /**
     * Tạo tối đa $count bài video. Trả số bài đã tạo và lý do dừng sớm (null: tạo đủ).
     * Gửi lại cùng idempotency_key: trả kết quả lần trước, không tạo thêm.
     *
     * @param  string[]  $platforms
     * @return array{created: int, requested: int, stopped: ?string, post_ids: int[]}
     */
    public function autoCreate(User $user, Channel $channel, array $platforms, int $count, CarbonInterface $firstAt, int $gapMin, int $gapMax, string $idempotencyKey): array
    {
        $existing = SocialPost::query()
            ->where('user_id', $user->id)
            ->where('idempotency_key', 'like', self::keyPrefix($idempotencyKey).'%')
            ->orderBy('id')
            ->pluck('id');
        if ($existing->isNotEmpty()) {
            return ['created' => $existing->count(), 'requested' => $count, 'stopped' => null, 'post_ids' => $existing->all()];
        }

        $templates = VideoTemplate::query()->where('user_id', $user->id)->usable()->get();
        // Chỉ ảnh của kênh (bai-dang-theo-kenh.txt)
        $counts = $this->library->countsPerProduct($user->id, $channel->id);

        $ids = [];
        $stopped = null;
        $at = $firstAt->copy();
        for ($i = 0; $i < $count; $i++) {
            if ($templates->isEmpty()) {
                $stopped = self::STOP_NO_TEMPLATE;
                break;
            }
            $pick = $this->pickTemplateAndProduct($templates, $counts);
            if (! $pick) {
                $stopped = self::STOP_NOT_ENOUGH_IMAGES;
                break;
            }
            [$template, $productId] = $pick;
            $outputs = $this->library->productImagesForVideo($user->id, $productId, $template->image_count, $channel->id);

            if ($i > 0) {
                $at = $at->copy()->addMinutes(random_int($gapMin, $gapMax));
            }

            $ids[] = $this->createPost($user, $channel, $platforms, $template, $productId, $outputs, $at, self::keyPrefix($idempotencyKey).$i)->id;
        }

        $this->audit->log('video_post.auto_create', null, [
            'channel_id' => $channel->id, 'worker_id' => $channel->worker_id, 'platforms' => $platforms, 'requested' => $count, 'created' => count($ids), 'stopped' => $stopped,
        ], $user->id);

        return ['created' => count($ids), 'requested' => $count, 'stopped' => $stopped, 'post_ids' => $ids];
    }

    /**
     * Tab "Thủ công" của popup "Tạo video": chủ shop tự chọn kênh, template, sản phẩm, ảnh của kênh (đúng số ảnh template),
     * giờ đăng -> 1 bài. AI viết tiêu đề / nội dung / hashtag như tab tự động (trừ phí; không đủ tiền -> 402, không tạo).
     * Gửi lại cùng idempotency_key: trả bài đã tạo.
     *
     * @param  array{channel_id: int, platforms: string[], video_template_id: int, product_id: ?int, images: array<int, array{generation_id: int, output_id: int}>, scheduled_at: CarbonInterface, idempotency_key: string}  $data
     */
    public function manualCreate(User $user, array $data): SocialPost
    {
        $key = 'video-manual:'.$data['idempotency_key'];
        $existing = SocialPost::query()->where('user_id', $user->id)->where('idempotency_key', $key)->first();
        if ($existing) {
            return $existing;
        }

        [$channel, $template, $productId, $outputs] = $this->resolveSelection($user, $data);
        $post = $this->createPost($user, $channel, $data['platforms'], $template, $productId, $outputs, $data['scheduled_at'], $key);

        $this->audit->log('video_post.manual_create', $post, ['channel_id' => $channel->id, 'images' => $outputs->count()], $user->id);

        return $post;
    }

    /**
     * Kiểm tra lựa chọn của chủ shop (tạo thủ công / sửa): kênh (findChannel; bài đang sửa không đổi kênh), ảnh của kênh, template của shop đang hiện + đang bật
     * (template đã tắt chỉ giữ được nếu bài đang dùng sẵn: $currentTemplateId), sản phẩm của shop, ảnh của shop đúng số
     * ảnh template cần.
     *
     * @return array{0: Channel, 1: VideoTemplate, 2: ?int, 3: Collection<int, GenerationOutput>}
     */
    private function resolveSelection(User $user, array $data, ?int $currentTemplateId = null, ?SocialPost $post = null): array
    {
        $channel = $this->findChannel($user, (int) $data['channel_id'], $post);
        $template = $this->resolveTemplate($user, (int) $data['video_template_id'], $currentTemplateId);
        $productId = $this->resolveProductId($user, $data['product_id'] ?? null);
        if (count($data['images']) !== $template->image_count) {
            throw ValidationException::withMessages(['images' => "Template \"{$template->name}\" cần đúng {$template->image_count} ảnh."]);
        }
        $outputs = $this->posts->resolveOwnedOutputs($user, array_values($data['images']), 'images');
        // Ảnh phối đồ không dùng làm video (yêu cầu người dùng 2026-11-15), giống ShopImageLibrary
        $outfit = $outputs->filter(fn (GenerationOutput $o) => $o->generation()->value('kind') !== Generation::KIND_CREATIVE);
        if ($outfit->isNotEmpty()) {
            throw ValidationException::withMessages($outfit->keys()->mapWithKeys(
                fn ($i) => ["images.{$i}" => 'Ảnh phối đồ không dùng để tạo video.'],
            )->all());
        }
        $this->posts->assertInChannel($outputs, $channel, 'images');

        return [$channel, $template, $productId, $outputs];
    }

    /**
     * Template của shop đang hiện + có số ảnh + đang bật (template đã tắt chỉ giữ được nếu bài đang dùng sẵn:
     * $currentTemplateId). Không hợp lệ -> 422 video_template_id.
     */
    public function resolveTemplate(User $user, int $templateId, ?int $currentTemplateId = null): VideoTemplate
    {
        if (! $templateId) {
            throw ValidationException::withMessages(['video_template_id' => 'Chọn video template.']);
        }
        $template = VideoTemplate::query()->where('user_id', $user->id)->visible()->find($templateId)
            ?? throw ValidationException::withMessages(['video_template_id' => 'Template không tồn tại.']);
        if (! $template->image_count) {
            throw ValidationException::withMessages(['video_template_id' => 'Template chưa có số ảnh, hãy sửa template trước.']);
        }
        if (! $template->is_enabled && $template->id !== $currentTemplateId) {
            throw ValidationException::withMessages(['video_template_id' => 'Template đã tắt, bật lại ở Quản lý video template.']);
        }

        return $template;
    }

    /** Sản phẩm của shop (để lấy ảnh theo sản phẩm), null: không theo sản phẩm. */
    public function resolveProductId(User $user, mixed $productId): ?int
    {
        $productId = $productId ? (int) $productId : null;
        if ($productId && ! Product::query()->accessibleBy($user)->whereKey($productId)->exists()) {
            throw ValidationException::withMessages(['product_id' => 'Sản phẩm không tồn tại.']);
        }

        return $productId;
    }

    /**
     * Sửa bài video khi worker chưa nhận (queued) hoặc bài lỗi chờ đăng lại (pending_review). Số ảnh phải bằng số ảnh
     * template cần. Bài đang chờ tới giờ: nền tảng mới chọn vào hàng chờ. Bài lỗi: không đổi trạng thái, vẫn chờ chủ shop
     * bấm "Đăng lại" (đăng lên các nền tảng đã chọn).
     *
     * @param  array{channel_id: int, platforms: string[], video_template_id: int, product_id: ?int, images: array<int, array{generation_id: int, output_id: int}>, title?: ?string, content?: ?string, hashtags?: ?array, scheduled_at: string}  $data
     */
    public function update(User $user, SocialPost $post, array $data): SocialPost
    {
        $this->assertVideo($post);
        [$channel, $template, $productId, $outputs] = $this->resolveSelection($user, $data, $post->video_template_id, $post);

        return DB::transaction(function () use ($user, $post, $data, $channel, $template, $productId, $outputs) {
            $post = SocialPost::query()->lockForUpdate()->findOrFail($post->id);
            $this->assertEditable($post);

            $post->fill([
                'channel_id' => $channel->id,
                'worker_id' => $channel->worker_id,
                ...self::templateSnapshot($template),
                'product_id' => $productId,
                'scheduled_at' => $data['scheduled_at'],
                'title' => trim((string) ($data['title'] ?? '')),
                'content' => $data['content'] ?? '',
                'hashtags' => SocialPost::normalizeHashtags($data['hashtags'] ?? []),
                'platforms' => self::platformValues($post, $data['platforms']),
            ]);
            if ($post->status === SocialPostStatus::Queued) {
                $post->queuePlatforms();
            }
            $post->save();
            $post->images()->delete();
            foreach ($outputs->values() as $i => $output) {
                $post->images()->create(['generation_id' => $output->generation_id, 'output_id' => $output->id, 'position' => $i + 1]);
            }

            $this->audit->log('video_post.update', $post, ['images' => $outputs->count()], $user->id);

            return $post;
        });
    }

    /**
     * Kênh chọn khi tạo / sửa bài (a90-fe note/bai-dang-theo-kenh.txt, 2026-12-08): kênh của shop đang bật, có worker đăng
     * bài đang bật được gắn cho shop. Bài sẽ giao worker của kênh. $post: bài đang sửa - đã có kênh thì không đổi kênh.
     * Sai -> 422 channel_id.
     */
    public function findChannel(User $user, int $channelId, ?SocialPost $post = null): Channel
    {
        if ($post?->channel_id && $post->channel_id !== $channelId) {
            $name = Channel::query()->whereKey($post->channel_id)->value('name') ?? '#'.$post->channel_id;
            throw ValidationException::withMessages(['channel_id' => "Bài thuộc kênh \"{$name}\", không đổi kênh được."]);
        }
        $channel = Channel::query()->where('user_id', $user->id)->find($channelId)
            ?? throw ValidationException::withMessages(['channel_id' => 'Chọn kênh.']);
        if (! $channel->is_active) {
            throw ValidationException::withMessages(['channel_id' => "Kênh \"{$channel->name}\" đang tắt."]);
        }
        if (! $channel->canPost()) {
            throw ValidationException::withMessages(['channel_id' => 'Kênh chưa có worker đăng bài hoặc worker đang tắt.']);
        }

        return $channel;
    }

    /**
     * Template ngẫu nhiên (trong các template có sản phẩm đủ ảnh) và sản phẩm ngẫu nhiên đủ ảnh cho template đó.
     *
     * @param  Collection<int, VideoTemplate>  $templates
     * @param  Collection<int, int>  $counts  product_id => số ảnh
     * @return array{0: VideoTemplate, 1: int}|null
     */
    private function pickTemplateAndProduct(Collection $templates, Collection $counts): ?array
    {
        foreach ($templates->shuffle() as $template) {
            $products = $counts->filter(fn (int $total) => $total >= $template->image_count)->keys();
            if ($products->isNotEmpty()) {
                return [$template, (int) $products->random()];
            }
        }

        return null;
    }

    /**
     * @param  string[]  $platforms
     * @param  Collection<int, GenerationOutput>  $outputs
     */
    private function createPost(User $user, Channel $channel, array $platforms, VideoTemplate $template, ?int $productId, Collection $outputs, CarbonInterface $at, string $key): SocialPost
    {
        $ai = SocialContentJobService::enabled();

        return DB::transaction(function () use ($user, $channel, $platforms, $template, $productId, $outputs, $at, $key, $ai) {
            $post = new SocialPost([
                'user_id' => $user->id,
                'type' => SocialPost::TYPE_VIDEO,
                'status' => SocialPostStatus::Generating,
                'source' => SocialPost::SOURCE_VIDEO,
                'ai_content' => $ai,
                'channel_id' => $channel->id,
                'worker_id' => $channel->worker_id,
                ...self::templateSnapshot($template),
                'product_id' => $productId,
                'scheduled_at' => $at,
                'platforms' => array_values(array_unique($platforms)),
                'idempotency_key' => $key,
            ]);
            // Nền tảng chờ sẵn; AI viết xong bài sang queued (SocialPost::readyStatus) cho worker nhận khi tới giờ
            $post->queuePlatforms();
            $post->save();
            foreach ($outputs->values() as $i => $output) {
                $post->images()->create(['generation_id' => $output->generation_id, 'output_id' => $output->id, 'position' => $i + 1]);
            }

            // AI viết: trừ phí ngay (không đủ -> 402, rollback bài này); tắt AI: nội dung mặc định từ mẫu, chờ tới giờ
            $ai
                ? $this->contentJobs->queue($post)
                : $post->update([...$post->defaultContent(), 'status' => SocialPostStatus::Queued]);

            return $post;
        });
    }

    /** Bản chụp template lúc chọn (template bị sửa / xoá sau đó bài vẫn giữ). null: bài ảnh, xoá hết. */
    public static function templateSnapshot(?VideoTemplate $template): array
    {
        return [
            'video_template_id' => $template?->id,
            'video_template_name' => $template?->name,
            'video_template_url' => $template?->video_url,
            'video_image_count' => $template?->image_count,
        ];
    }

    /**
     * Nền tảng đã chọn khi sửa bài; nền tảng đã đăng xong không chọn lại được.
     *
     * @param  string[]  $requested
     * @return string[]
     */
    private static function platformValues(SocialPost $post, array $requested): array
    {
        $values = array_values(array_unique($requested));
        $done = array_filter($values, fn (string $v) => $post->platformStatus(SocialPlatform::from($v)) === PlatformPublishStatus::Published);
        if ($done) {
            throw ValidationException::withMessages([
                'platforms' => 'Bài đã đăng lên '.implode(', ', array_map(fn ($v) => SocialPlatform::from($v)->label(), $done)).', không đăng lại.',
            ]);
        }

        return $values;
    }

    private static function keyPrefix(string $idempotencyKey): string
    {
        return 'video:'.$idempotencyKey.':';
    }

    private function assertVideo(SocialPost $post): void
    {
        if (! $post->isVideo()) {
            throw new BusinessException('NOT_VIDEO_POST', 'Đây không phải bài video.', 409);
        }
    }

    private function assertEditable(SocialPost $post): void
    {
        if (! in_array($post->status, [SocialPostStatus::Queued, SocialPostStatus::PendingReview], true)) {
            throw new BusinessException('POST_NOT_EDITABLE', match ($post->status) {
                SocialPostStatus::Generating => 'AI đang viết nội dung, vui lòng chờ xong rồi sửa.',
                SocialPostStatus::Publishing => 'Worker đã nhận bài, không sửa được nữa.',
                default => 'Bài đã đăng xong, không sửa được.',
            }, 409);
        }
    }
}
