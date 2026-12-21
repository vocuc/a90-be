<?php

namespace App\Models;

use App\Enums\OutputStatus;
use App\Services\ImageBatchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Lô ảnh: tạo một lần từ nhiều mẫu, sau đó chỉ tạo lại / sửa nguyên liệu / xoá từng ảnh. */
class ImageBatch extends Model
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_AUTO = 'auto';

    /** Lô phối đồ "1 đôi giày – nhiều cách phối" (worker loại outfit). */
    public const SOURCE_OUTFIT = 'outfit';

    /**
     * outfit_mode của lô phối đồ bài "Outfit - theo sản phẩm" (2026-11-24): worker phối đồ chọn outfit OOTD cùng loại giày
     * với sản phẩm (tags.kieu) và vẽ bằng Google Flow, giày đúng theo ảnh sản phẩm. null = lô thường.
     */
    public const OUTFIT_MODE_PRODUCT = 'product';

    /**
     * Lô bài "Chọn giày theo Gu" (shoe_by_style, 2026-12-02): như OUTFIT_MODE_PRODUCT (mỗi ảnh 1 sản phẩm, outfit cùng nhóm
     * loại giày, Flow vẽ đúng giày) nhưng worker ưu tiên outfit ĐÚNG hashtag gu (outfit_tags) trước khi xét đúng loại giày.
     * Từ 2026-12-21 bài mới dùng OUTFIT_MODE_STYLE_COVER; mode này giữ cho bài đã lên lịch trước đó.
     */
    public const OUTFIT_MODE_STYLE = 'style';

    /**
     * Lô bài "Chọn giày theo Gu" kiểu mới (2026-12-21): lô chỉ có 1 ảnh = bìa 4 cô, mỗi cô đi 1 đôi (ChatGPT vẽ theo ảnh
     * giày thật, worker tự soi giày). outfit_spec giữ gu, bối cảnh, 4 đôi; 4 trang giày do content-worker dựng.
     */
    public const OUTFIT_MODE_STYLE_COVER = 'style_cover';

    /**
     * Lô bài "1 đôi – nhiều cách phối" (one_shoe_many_styles, 2026-12-11): MỌI ảnh outfit cùng 1 sản phẩm, ảnh k tìm outfit
     * theo hashtag outfit_tags[k] (1 nhãn gu / sự kiện / món đồ mỗi ảnh, chữ = outfit_labels[k] do content-worker in),
     * Flow vẽ đúng đôi giày. Worker phối đồ KHÔNG in chữ.
     */
    public const OUTFIT_MODE_ONE_SHOE = 'one_shoe';

    /** Các outfit_mode mỗi ảnh outfit gắn 1 sản phẩm (lô không có ảnh bìa, bìa do content-worker dựng). */
    public const PRODUCT_MODES = [self::OUTFIT_MODE_PRODUCT, self::OUTFIT_MODE_STYLE, self::OUTFIT_MODE_ONE_SHOE,
        self::OUTFIT_MODE_STYLE_COVER];

    /** Lô kho (stock_state, a90-fe note/kho-nguyen-lieu.txt): đang vẽ / xong hết chưa dùng / đã gắn bài / có ảnh lỗi. */
    public const STOCK_WAITING = 'waiting';

    public const STOCK_READY = 'ready';

    public const STOCK_USED = 'used';

    public const STOCK_FAILED = 'failed';

    /** Lô kho đang tính vào số lô giữ sẵn của sản phẩm x kênh. */
    public const STOCK_COUNTED = [self::STOCK_WAITING, self::STOCK_READY];

    public static function isProductMode(?string $mode): bool
    {
        return in_array($mode, self::PRODUCT_MODES, true);
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['hook_locked' => 'boolean', 'outfit_tags' => 'array', 'outfit_labels' => 'array', 'outfit_picks' => 'array', 'outfit_spec' => 'array', 'stock_used_at' => 'datetime', 'stock_by_worker' => 'boolean'];
    }

    /** Lô có ảnh gắn sản phẩm $productId (sản phẩm chỉ lưu ở generations.product_id). */
    public function scopeOfProduct(Builder $query, int $productId): Builder
    {
        return $query->whereExists(fn ($q) => $q->from('image_batch_images')
            ->join('generations', 'generations.id', '=', 'image_batch_images.generation_id')
            ->whereColumn('image_batch_images.image_batch_id', 'image_batches.id')
            ->where('generations.product_id', $productId));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Ảnh theo thứ tự tạo, ảnh đầu là ảnh bìa. */
    public function images(): HasMany
    {
        return $this->hasMany(ImageBatchImage::class)->orderBy('position')->orderBy('id');
    }

    /** Ảnh bìa: ảnh đã xong đứng đầu (dùng cho danh sách, không load hết ảnh). */
    public function coverImage(): HasOne
    {
        return $this->hasOne(ImageBatchImage::class)->ofMany(['position' => 'min'], fn (Builder $q) => $q
            ->whereHas('output', fn (Builder $o) => $o->where('status', OutputStatus::Completed)));
    }

    /**
     * Cột ảo product_id: sản phẩm của lô = generations.product_id của ảnh đầu tiên có gắn sản phẩm (lô không lưu sản phẩm).
     * Phải gọi trước khi eager load quan hệ product.
     */
    public function scopeWithProductId(Builder $query): Builder
    {
        return $query->addSelect(['product_id' => Generation::query()
            ->select('generations.product_id')
            ->join('image_batch_images', 'image_batch_images.generation_id', '=', 'generations.id')
            ->whereColumn('image_batch_images.image_batch_id', 'image_batches.id')
            ->where('generations.product_id', '>', 0)
            ->orderBy('image_batch_images.position')
            ->limit(1),
        ]);
    }

    /** Số ảnh / đang tạo / lỗi / số bài đăng + ảnh bìa cho danh sách lô. */
    public function scopeWithSummary(Builder $query): Builder
    {
        return $query
            ->withProductId()
            ->with(['coverImage.output', 'product.coverImage', 'group', 'channel:id,name'])
            ->withCount([
                'images',
                'images as generating_count' => fn (Builder $q) => $q->whereHas('output', fn (Builder $o) => $o->whereIn('status', ImageBatchService::BUSY)),
                'images as queued_count' => fn (Builder $q) => $q->whereHas('output', fn (Builder $o) => $o->where('status', OutputStatus::Queued)),
                'images as failed_count' => fn (Builder $q) => $q->whereHas('output', fn (Builder $o) => $o->where('status', OutputStatus::Failed)),
                'posts',
            ]);
    }

    /** Lọc theo kênh: id kênh = lô tạo cho kênh đó; 'none' = lô không theo kênh; null = không lọc. */
    public function scopeForChannel(Builder $query, ?string $channel): Builder
    {
        return $query
            ->when($channel === 'none', fn ($q) => $q->whereNull('channel_id'))
            ->when($channel !== null && $channel !== 'none', fn ($q) => $q->where('channel_id', (int) $channel));
    }

    /** Kênh ảnh / lô được tạo cho (2026-11-26); null = không rõ kênh. */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** Sản phẩm của lô theo cột ảo product_id (cần scope withProductId); null khi ảnh không gắn sản phẩm / sản phẩm đã xoá. */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Lô tạo tự động (source = auto): nhóm creative đã dùng, null khi lô tạo tay hoặc nhóm đã xoá. */
    public function group(): BelongsTo
    {
        return $this->belongsTo(CreativeGroup::class, 'creative_group_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(SocialPost::class, 'image_batch_id');
    }
}
