<?php

namespace App\Services\Channel;

use App\Models\Channel;
use App\Models\Generation;
use App\Models\GenerationOutput;
use App\Models\Product;
use App\Models\User;
use App\Services\MediaStorage;
use App\Services\StockBatchService;
use App\Support\ProductTags;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tag sản phẩm AI + danh mục sản phẩm cho lệnh /lap-ke-hoach (a90-fe note/xay-kenh-tiktok/chu-de-va-tag-san-pham.txt
 * mục 2, 5, 6). Skill /gan-tag-san-pham xem ảnh bìa 1 lần, gửi tag; lệnh lập kế hoạch chỉ đọc tag, không xem ảnh.
 */
class ProductTagService
{
    /** Ảnh tạo gần nhất của sản phẩm để chọn ngẫu nhiên 1 ảnh trả về. */
    public const RECENT_IMAGES = 10;

    public const LIST_MAX = 200;

    /** Skill chỉ xem ảnh sản phẩm có trường này (người dùng chốt 2026-11-21) = khung ảnh sản phẩm cố định. */
    public const TAG_FIELD_KEY = Product::MAIN_IMAGE_KEY;

    public function __construct(private MediaStorage $media) {}

    /**
     * Sản phẩm đang hoạt động ĐÃ GẮN TAG mà shop dùng được (của shop + được chia sẻ), khớp bộ lọc, có ảnh tạo (không
     * phải ảnh phối đồ) của shop CHO KÊNH NÀY (generations.channel_id, người dùng chốt 2026-12-02: kênh nào chỉ dùng ảnh
     * tạo cho kênh đó). Mỗi sản phẩm 1 ref ngẫu nhiên trong RECENT_IMAGES ảnh tạo gần nhất của kênh. Ít dùng trong kênh trước.
     * Sản phẩm chỉ có ảnh của kênh khác / ảnh không rõ kênh -> coi như chưa có ảnh (vào unbox_only nếu có ảnh khung).
     * unbox_only (người dùng chốt 2026-11-25): sản phẩm khớp bộ lọc CHƯA có ảnh tạo của shop nhưng có ảnh khung "Ảnh sản
     * phẩm" (nguyên liệu tạo ảnh, KHÔNG dùng đăng bài) -> lệnh chỉ được chọn cho bài đập hộp (product_batch: A51 tạo lô ảnh
     * mới), sản phẩm mới thêm vẫn lên kế hoạch được. Không có ref. Mới thêm trước.
     *
     * @param  array<string, string[]>  $filter  đã ProductTags::cleanFilter
     */
    public function catalog(Channel $channel, array $filter, int $limit): array
    {
        $shop = $channel->user()->firstOrFail();
        $products = Product::query()->accessibleBy($shop)->active()->whereNotNull('tags')->orderByDesc('id')->get()
            ->filter(fn (Product $p) => ProductTags::matches($p->tags, $filter))->keyBy('id');

        $outputs = $this->recentOutputs($shop->id, $products->keys()->all(), $channel->id);
        $usage = $this->usage($channel, $products->keys()->all());
        // Số lô kho sẵn sàng của sản phẩm cho kênh (a90-fe note/kho-nguyen-lieu.txt): bài unboxing ưu tiên sản phẩm còn kho
        $stock = app(StockBatchService::class)->counts($channel->id);

        $rows = $products->filter(fn (Product $p) => $outputs->has($p->id))->map(function (Product $p) use ($outputs, $usage, $stock) {
            $o = $outputs->get($p->id)->random();
            $use = $usage->get($p->id);

            return [
                'id' => $p->id,
                'label' => $p->ai_label ?: $p->name,
                'tags' => $p->tags,
                'used' => (int) ($use->total ?? 0),
                'last_used_at' => $use->last_at ?? null,
                'stock_ready' => $stock[$p->id] ?? 0,
                'ref' => ChannelPlanService::ref($o->generation_id, $o->id),
            ];
        })->sortBy([['used', 'asc'], ['last_used_at', 'asc']])->values();

        $unbox = $products->reject(fn (Product $p) => $outputs->has($p->id))
            ->filter(fn (Product $p) => $p->images()->where('field_key', self::TAG_FIELD_KEY)->exists())
            ->map(fn (Product $p) => ['id' => $p->id, 'label' => $p->ai_label ?: $p->name, 'tags' => $p->tags, 'stock_ready' => $stock[$p->id] ?? 0])
            ->values();

        return [
            'products' => $rows->take($limit)->all(),
            'unbox_only' => $unbox->take($limit)->all(),
            'total' => $rows->count(),
            'untagged' => $this->untaggedCount($shop),
        ];
    }

    /**
     * Các id trong $productIds đã có ảnh tạo (không phải ảnh phối đồ) của shop = dùng được cho bài cần ảnh có sẵn / phối đồ.
     * $channelId: chỉ tính ảnh tạo cho kênh đó (khớp catalog).
     */
    public function withShopImages(int $shopId, array $productIds, ?int $channelId = null): array
    {
        return $this->recentOutputs($shopId, $productIds, $channelId)->keys()->map(fn ($id) => (int) $id)->all();
    }

    /** Số sản phẩm đã / chưa gắn tag của shop (context nhắc chạy /gan-tag-san-pham). */
    public function counts(User $shop): array
    {
        $tagged = Product::query()->accessibleBy($shop)->active()->whereNotNull('tags')->count();

        return ['tagged' => $tagged, 'untagged' => $this->untaggedCount($shop)];
    }

    /**
     * Số sản phẩm đang hoạt động đã gắn tag theo từng giá trị tag: { kieu: { cao_got: 5, ... }, dip: {...}, ... } + tagged,
     * untagged (worker lập chủ đề đặt bộ lọc tag có sản phẩm thật).
     */
    public function summary(User $shop): array
    {
        $out = array_fill_keys(ProductTags::tagFields(), []);
        $products = Product::query()->accessibleBy($shop)->active()->whereNotNull('tags')->get(['id', 'tags']);
        foreach ($products as $p) {
            foreach (ProductTags::tagFields() as $field) {
                foreach ((array) ($p->tags[$field] ?? []) as $value) {
                    $out[$field][$value] = ($out[$field][$value] ?? 0) + 1;
                }
            }
        }

        return [
            'counts' => array_map(fn ($c) => (object) $c, $out),
            'tagged' => $products->count(),
            'untagged' => $this->untaggedCount($shop),
        ];
    }

    private function untaggedCount(User $shop): int
    {
        return Product::query()->ownedBy($shop)->active()->whereNull('tags')->whereHas('images', fn ($q) => $q->where('field_key', self::TAG_FIELD_KEY))->count();
    }

    /**
     * $channelId: chỉ ảnh tạo cho kênh đó (null = mọi ảnh của shop).
     *
     * @return Collection<int, Collection<int, GenerationOutput>> product_id -> tối đa RECENT_IMAGES ảnh mới nhất
     */
    private function recentOutputs(int $shopId, array $productIds, ?int $channelId = null): Collection
    {
        if (! $productIds) {
            return collect();
        }

        // generation_id -> product_id (ảnh tạo cho sản phẩm, không phải ảnh phối đồ)
        $generations = Generation::query()->where('user_id', $shopId)->whereIn('product_id', $productIds)
            ->where(fn ($q) => $q->whereNull('kind')->orWhereNotIn('kind', Generation::OUTFIT_KINDS))
            ->when($channelId, fn ($q) => $q->where('channel_id', $channelId))
            ->pluck('product_id', 'id');
        if ($generations->isEmpty()) {
            return collect();
        }

        return GenerationOutput::query()->usable()->whereIn('generation_id', $generations->keys()->all())
            ->orderByDesc('id')->get(['id', 'generation_id'])
            ->groupBy(fn (GenerationOutput $o) => $generations[$o->generation_id])
            ->map(fn (Collection $rows) => $rows->take(self::RECENT_IMAGES)->values());
    }

    /** product_id -> {total: số bài kênh có ảnh sản phẩm, last_at} */
    private function usage(Channel $channel, array $productIds): Collection
    {
        if (! $productIds) {
            return collect();
        }

        return DB::table('social_post_images')
            ->join('social_posts', 'social_posts.id', '=', 'social_post_images.social_post_id')
            ->join('generations', 'generations.id', '=', 'social_post_images.generation_id')
            ->where('social_posts.channel_id', $channel->id)
            ->whereIn('generations.product_id', $productIds)
            ->groupBy('generations.product_id')
            ->selectRaw('generations.product_id, COUNT(DISTINCT social_posts.id) AS total, MAX(social_posts.scheduled_at) AS last_at')
            ->get()
            ->keyBy('product_id');
    }

    /**
     * Sản phẩm của shop cần gắn tag: đang hoạt động, có ảnh trường TAG_FIELD_KEY, chưa có tag hoặc ảnh đó đã đổi so với
     * lúc gắn ($all: mọi sản phẩm có ảnh trường đó). cover = ảnh trường TAG_FIELD_KEY (ảnh skill xem).
     */
    public function untagged(User $shop, bool $all, ?array $ids = null): array
    {
        return $this->taggable($shop, $ids)->get()
            ->each(fn (Product $p) => $p->setRelation('coverImage', $p->images->first()))
            ->filter(fn (Product $p) => $all || ! $p->tags || $p->tagged_image_id !== $p->coverImage->id)
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'prompt_note' => $p->prompt_note,
                'cover' => ['image_id' => $p->coverImage->id, 'thumb_url' => $this->media->url($p->coverImage->thumbPathOrOriginal())],
                'ai_label' => $p->ai_label,
                'tags' => $p->tags,
                'tag_sources' => $p->tag_sources,
            ])->values()->all();
    }

    /** Sản phẩm của shop gắn tag được (có ảnh trường TAG_FIELD_KEY), kèm đúng ảnh đó; $ids: chỉ các sản phẩm này. */
    public function taggable(User $shop, ?array $ids = null)
    {
        return Product::query()->ownedBy($shop)
            ->when($ids !== null, fn ($q) => $q->whereKey($ids), fn ($q) => $q->active())
            ->with(['images' => fn ($q) => $q->where('field_key', self::TAG_FIELD_KEY)])
            ->whereHas('images', fn ($q) => $q->where('field_key', self::TAG_FIELD_KEY))
            ->orderByDesc('id');
    }

    /**
     * Skill gửi tag AI cho nhiều sản phẩm của shop. Mỗi dòng {id, image_id (ảnh trường anh_san_pham đã xem), ai_label, tags} đủ trường.
     * Trường chủ shop đã sửa giữ nguyên (skipped). Dòng lỗi không lưu, dòng khác vẫn lưu.
     *
     * @return array{updated: int[], skipped: array<int, string[]>, errors: array<int, array{id: mixed, errors: string[]}>}
     */
    public function saveAi(User $shop, array $items): array
    {
        $products = Product::query()->ownedBy($shop)->with(['images' => fn ($q) => $q->select('id', 'product_id')->where('field_key', self::TAG_FIELD_KEY)])
            ->whereKey(collect($items)->pluck('id')->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->all())
            ->get()->keyBy('id');
        $updated = [];
        $skipped = [];
        $errors = [];
        foreach ($items as $row) {
            $id = $row['id'] ?? null;
            $product = is_numeric($id) ? $products->get((int) $id) : null;
            if (! $product) {
                $errors[] = ['id' => $id, 'errors' => ['Sản phẩm không thuộc shop.']];

                continue;
            }
            $rowErrors = [];
            $label = ProductTags::cleanLabel($row['ai_label'] ?? null);
            if ($label === null || mb_strlen($label) > ProductTags::LABEL_MAX) {
                $rowErrors[] = 'ai_label bắt buộc, tối đa '.ProductTags::LABEL_MAX.' ký tự, không emoji.';
            }
            $raw = is_array($row['tags'] ?? null) ? $row['tags'] : [];
            [$tags, $tagErrors] = ProductTags::clean(array_intersect_key($raw, array_flip(ProductTags::tagFields())), ProductTags::tagFields());
            array_push($rowErrors, ...$tagErrors);
            foreach (array_diff(array_keys($raw), ProductTags::tagFields()) as $extra) {
                $rowErrors[] = "Không có trường tag \"{$extra}\".";
            }
            $imageId = (int) ($row['image_id'] ?? 0);
            if (! $product->images->contains('id', $imageId)) {
                $rowErrors[] = 'image_id phải là ảnh trường '.self::TAG_FIELD_KEY.' của sản phẩm (ảnh đã xem).';
            }
            if ($rowErrors) {
                $errors[] = ['id' => $product->id, 'errors' => $rowErrors];

                continue;
            }
            $skip = ProductTags::apply($product, ['ai_label' => $label, ...$tags], ProductTags::SOURCE_AI);
            $product->tagged_at = now();
            $product->tagged_image_id = $imageId;
            $product->save();
            $updated[] = $product->id;
            if ($skip) {
                $skipped[$product->id] = $skip;
            }
        }

        return ['updated' => $updated, 'skipped' => (object) $skipped, 'errors' => $errors];
    }
}
