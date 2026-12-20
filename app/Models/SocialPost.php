<?php

namespace App\Models;

use App\Enums\PlatformPublishStatus;
use App\Enums\SocialPlatform;
use App\Enums\SocialPostStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * Bài đăng: nội dung chung (tiêu đề, nội dung, hashtag, ảnh) đăng lên một hoặc nhiều nền tảng.
 * Trạng thái từng nền tảng: tiktok_status / facebook_status / instagram_status (null: không đăng lên nền tảng đó);
 * status là trạng thái chung, tính lại bằng syncStatus() mỗi khi trạng thái một nền tảng đổi.
 *
 * Mọi bài (ảnh / video, note/gop-luong-dang-bai.txt ở repo frontend) giao cho 1 worker (worker_id), đăng lên các nền tảng
 * đã chọn (platforms) khi tới giờ (scheduled_at). Bấm đăng -> các nền tảng queued (chờ tới giờ, còn sửa / xoá được);
 * worker nhận -> publishing; xong -> published; lỗi -> pending_review + last_error. Worker tự lo tài khoản đăng.
 * Bài video (type video, note/lap-lich-worker.txt): worker dựng video theo template từ ảnh của bài rồi đăng.
 */
class SocialPost extends Model
{
    /** Tạo từ nút "Tạo bài" của lô ảnh. */
    public const SOURCE_BATCH = 'batch';

    public const SOURCE_EXISTING = 'existing';

    /** Bài lookbook cũ (luồng lookbook đã gỡ, chờ thiết kế lại): ảnh upload thẳng, không qua lượt tạo ảnh của A51. */
    public const SOURCE_LOOKBOOK = 'lookbook';

    /** Bài video tạo bằng nút "Tạo video" ở trang Bài đăng. */
    public const SOURCE_VIDEO = 'video';

    /** Sinh từ kỳ kế hoạch của kênh (a90-fe note/xay-kenh-tiktok/dac-ta-giai-doan-1.txt mục 5.9). */
    public const SOURCE_PLAN = 'plan';

    public const TYPE_PHOTO = 'photo';

    public const TYPE_VIDEO = 'video';

    // Giới hạn chung lúc tạo / sửa bài (lớn nhất trong các nền tảng); giới hạn riêng: SocialPlatform, kiểm tra lúc bấm đăng
    public const MAX_IMAGES = 35;

    public const TITLE_MAX = 90;

    public const CONTENT_MAX = 4000;

    public const MAX_HASHTAGS = 10;

    /** TikTok tự xoá hashtag thừa quá số này (tính cả mã bài). */
    public const TIKTOK_MAX_HASHTAGS = 5;

    /** Hashtag mã bài: "#BM" + id bài */
    public const CODE_PREFIX = 'BM';

    public const DEFAULT_TITLE = 'Ảnh mới từ A51';

    /** Mã lỗi chung người dùng thấy khi có nền tảng đăng lỗi (last_error.code). */
    public const PUBLISH_FAILED = 'PUBLISH_FAILED';

    protected $table = 'social_posts';

    protected $guarded = ['id'];

    protected $attributes = [
        'title' => '',
        'type' => self::TYPE_PHOTO,
    ];

    protected function casts(): array
    {
        return [
            'status' => SocialPostStatus::class,
            'tiktok_status' => PlatformPublishStatus::class,
            'facebook_status' => PlatformPublishStatus::class,
            'instagram_status' => PlatformPublishStatus::class,
            'ai_content' => 'boolean',
            'hashtags' => 'array',
            'platforms' => 'array',
            'last_error' => 'array',
            // Bản chụp mẫu bìa (a90-fe note/mau-bia.txt): { template_id, name, layout, label, subtitle, accent, background: { generation_id, output_id } | null }
            'cover' => 'array',
            'published_at' => 'datetime',
            'scheduled_at' => 'datetime',
        ];
    }

    public function isVideo(): bool
    {
        return $this->type === self::TYPE_VIDEO;
    }

    /**
     * Trạng thái khi nội dung đã sẵn sàng: bài đã chọn sẵn worker + nền tảng (tạo video) chờ tới giờ cho worker nhận,
     * bài ảnh từ lô chờ chủ shop bấm đăng.
     */
    public function readyStatus(): SocialPostStatus
    {
        return $this->worker_id && $this->platforms ? SocialPostStatus::Queued : SocialPostStatus::PendingReview;
    }

    /** Bài đang chờ tới giờ (worker chưa nhận) hoặc chờ gửi: còn sửa / đăng lại / xoá được. */
    public function isEditable(): bool
    {
        return $this->status === SocialPostStatus::PendingReview || $this->status === SocialPostStatus::Queued;
    }

    /** @return SocialPlatform[] nền tảng đã chọn */
    public function selectedPlatforms(): array
    {
        return array_map(fn (string $value) => SocialPlatform::from($value), $this->platforms ?? []);
    }

    /**
     * Đưa các nền tảng đã chọn (platforms) vào hàng chờ: nền tảng đã đăng xong giữ nguyên, nền tảng đã chọn -> queued,
     * nền tảng bỏ chọn -> null. Không tính lại status (gọi syncStatus() nếu cần), không lưu.
     */
    public function queuePlatforms(): void
    {
        $selected = $this->platforms ?? [];
        foreach (SocialPlatform::cases() as $platform) {
            if ($this->platformStatus($platform) === PlatformPublishStatus::Published) {
                continue;
            }
            $this->{$platform->statusColumn()} = in_array($platform->value, $selected, true) ? PlatformPublishStatus::Queued : null;
        }
    }

    /**
     * Hashtag theo quy tắc của Creative: bỏ "#", chỉ chữ / số / "_", bỏ trùng (so theo slug), tối đa 10.
     *
     * @param  array<int, mixed>  $tags
     * @return string[]
     */
    public static function normalizeHashtags(array $tags): array
    {
        $result = [];
        foreach ($tags as $tag) {
            if (! is_string($tag)) {
                continue;
            }
            $name = Hashtag::cleanName($tag);
            $slug = Hashtag::slugFor($name);
            if ($slug === '' || mb_strlen($name) > 50 || ! preg_match(Hashtag::PATTERN, $name) || isset($result[$slug])) {
                continue;
            }
            $result[$slug] = $name;
        }

        return array_slice(array_values($result), 0, self::MAX_HASHTAGS);
    }

    /** Mô tả điền vào ô nội dung của nền tảng: nội dung + dòng hashtag. */
    public static function description(?string $content, array $hashtags): string
    {
        $tags = implode(' ', array_map(fn ($tag) => '#'.$tag, $hashtags));

        return trim(trim((string) $content)."\n".$tags);
    }

    /** Hashtag mã bài A51, vd "BM12345" (không có "#"). */
    public function codeHashtag(): string
    {
        return self::CODE_PREFIX.$this->id;
    }

    /**
     * Hashtag GỬI WORKER đăng TikTok: hashtag của bài + mã bài "#BM<id>" đứng cuối (người dùng chốt 2026-12-20, thay "[ID]" đầu
     * nội dung) để khớp bài TikTok với bài A51 khi đọc số liệu. TikTok chỉ giữ 5 hashtag nên bài có nhiều hơn 4 thì cắt còn 4.
     * Hashtag lưu trong A51 giữ nguyên. Thêm mã mà vượt giới hạn TikTok thì gửi như cũ (bài đó không khớp được).
     *
     * @return string[]
     */
    public function tiktokHashtags(): array
    {
        $hashtags = $this->hashtags ?? [];
        $tagged = [...array_slice($hashtags, 0, self::TIKTOK_MAX_HASHTAGS - 1), $this->codeHashtag()];

        return mb_strlen(self::description($this->content, $tagged)) > SocialPlatform::Tiktok->descriptionMax() ? $hashtags : $tagged;
    }

    public function platformStatus(SocialPlatform $platform): ?PlatformPublishStatus
    {
        return $this->{$platform->statusColumn()};
    }

    /**
     * Các nền tảng bài đã chọn đăng (cột trạng thái khác null).
     *
     * @return array<string, PlatformPublishStatus> platform => trạng thái
     */
    public function platformStatuses(): array
    {
        $result = [];
        foreach (SocialPlatform::cases() as $platform) {
            if ($status = $this->platformStatus($platform)) {
                $result[$platform->value] = $status;
            }
        }

        return $result;
    }

    /** Đổi trạng thái 1 nền tảng, tính lại trạng thái chung rồi lưu. Gọi trong transaction đã khoá dòng bài. */
    public function setPlatformStatus(SocialPlatform $platform, PlatformPublishStatus $status): void
    {
        $this->{$platform->statusColumn()} = $status;
        $this->syncStatus();
        $this->save();
    }

    /**
     * Trạng thái chung từ các nền tảng đã chọn: còn nền tảng đang đăng -> publishing, còn chờ -> queued,
     * xong hết -> published, xong hết nhưng có nền tảng lỗi -> pending_review (khoá mở, đăng lại các nền tảng lỗi).
     * Mã lỗi chi tiết chỉ lưu ở job cho admin; người dùng thấy thông báo chung kèm tên nền tảng lỗi.
     */
    public function syncStatus(): void
    {
        $statuses = collect($this->platformStatuses());
        if ($statuses->isEmpty()) {
            return;
        }

        if ($statuses->contains(PlatformPublishStatus::Publishing)) {
            $this->status = SocialPostStatus::Publishing;
        } elseif ($statuses->contains(PlatformPublishStatus::Queued)) {
            $this->status = SocialPostStatus::Queued;
        } elseif ($statuses->every(fn ($status) => $status === PlatformPublishStatus::Published)) {
            $this->status = SocialPostStatus::Published;
            $this->published_at ??= now();
            $this->last_error = null;
        } else {
            $failed = $statuses->filter(fn ($status) => $status === PlatformPublishStatus::Failed)->keys();
            $labels = $failed->map(fn ($platform) => SocialPlatform::from($platform)->label())->implode(', ');
            $this->status = SocialPostStatus::PendingReview;
            $this->last_error = [
                'code' => self::PUBLISH_FAILED,
                'message' => "Đăng lên {$labels} thất bại, vui lòng thử lại.",
                'platforms' => $failed->values()->all(),
            ];
        }
    }

    /** Người dùng đã tự nhập tiêu đề / nội dung / hashtag khi tạo bài. */
    public function hasManualContent(): bool
    {
        return $this->title !== '' || trim((string) $this->content) !== '' || ! empty($this->hashtags);
    }

    /**
     * Nội dung mặc định từ các mẫu của bài: tên mẫu đầu tiên + hashtag các mẫu. Người dùng sửa ở bước duyệt.
     *
     * @return array{title: string, content: string, hashtags: string[]}
     */
    public function defaultContent(): array
    {
        $creatives = Generation::query()
            ->whereIn('id', $this->images()->pluck('generation_id'))
            ->with('creative.hashtags')
            ->get()
            ->pluck('creative')
            ->filter()
            ->unique('id')
            ->values();

        return [
            'title' => $creatives->isNotEmpty() ? Str::limit($creatives->first()->title, self::TITLE_MAX, '') : self::DEFAULT_TITLE,
            'content' => '',
            'hashtags' => self::normalizeHashtags($creatives->flatMap(fn ($c) => $c->hashtags->pluck('name'))->all()),
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Ảnh theo thứ tự, ảnh đầu là ảnh bìa. */
    public function images(): HasMany
    {
        return $this->hasMany(SocialPostImage::class, 'social_post_id')->orderBy('position')->orderBy('id');
    }

    public function contentJob(): HasOne
    {
        return $this->hasOne(SocialContentJob::class, 'social_post_id');
    }

    public function publishJobs(): HasMany
    {
        return $this->hasMany(SocialPublishJob::class, 'social_post_id');
    }

    public function imageBatch(): BelongsTo
    {
        return $this->belongsTo(ImageBatch::class, 'image_batch_id');
    }

    /** Worker được giao đăng bài (ảnh / video). */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** Chủ đề của bài (bài kênh lập bằng /lap-ke-hoach; bài cũ null). */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(ChannelTopic::class, 'topic_id');
    }

    public function planItem(): BelongsTo
    {
        return $this->belongsTo(ContentPlanItem::class, 'plan_item_id');
    }

    public function contentJobs(): HasMany
    {
        return $this->hasMany(ContentJob::class, 'social_post_id');
    }

    /**
     * Mọi bài thuộc 1 kênh (a90-fe note/xay-kenh-tiktok/dac-ta-giai-doan-1.txt mục 5.2): giao bài cho worker nào thì bài
     * thuộc kênh của worker đó. Nay người dùng chọn kênh (VideoPostService::findChannel), bài lấy worker của kênh.
     */
    protected static function booted(): void
    {
        static::saving(function (SocialPost $post) {
            if ($post->worker_id && ($post->isDirty('worker_id') || ! $post->channel_id)) {
                $channelId = Channel::query()->where('worker_id', $post->worker_id)->value('id');
                if ($channelId) {
                    $post->channel_id = $channelId;
                }
            }
        });
    }

    /** Bài video: sản phẩm lấy ảnh (null khi chủ shop chọn ảnh ngoài sản phẩm hoặc sản phẩm đã xoá). */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
