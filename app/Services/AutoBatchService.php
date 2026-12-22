<?php

namespace App\Services;

use App\Enums\CreativeStatus;
use App\Enums\OutputStatus;
use App\Exceptions\BusinessException;
use App\Models\AiCreative;
use App\Models\CreativeGroup;
use App\Models\ImageBatch;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Tạo lô tự động (note/auto-tao-lo.txt ở repo frontend): người dùng bấm "Tạo tự động" với số lô, mỗi lô = 1 sản phẩm
 * x các creative của 1 nhóm (mỗi creative 1 ảnh), ảnh sản phẩm điền vào trường ảnh có key = field_key.
 *
 * Không xét hashtag: mọi sản phẩm ghép được với mọi nhóm. Theo kênh: nhóm dùng chung (channel_id null) + nhóm riêng của
 * kênh đang tạo; không theo kênh thì chỉ nhóm dùng chung.
 *
 * Chọn (xem AutoBatchPlanner): sản phẩm ít ảnh đã tạo nhất trước, mỗi sản phẩm ghép nhóm có ít lượt tạo nhất với sản phẩm
 * đó; bằng nhau thì ngẫu nhiên. Không lặp sản phẩm / nhóm nên số lô tối đa bằng min(số sản phẩm, số nhóm).
 * Nhóm không có creative nào dùng được với sản phẩm thì bỏ qua.
 * Số lô tự động đã tạo của từng sản phẩm lưu ở auto_batch_product_counts (chỉ để hiển thị, không ảnh hưởng cách chọn).
 */
class AutoBatchService
{
    /** Số lô tối đa mỗi lần bấm: chặn kỹ thuật (một request tạo tuần tự từng lô), người dùng bấm nhiều lần được. */
    public const MAX_COUNT = 100;

    public const STOP_NO_VALID_PAIR = 'no_valid_pair';

    public const MAX_SEED = 2147483647;

    public function __construct(private ImageBatchService $batches) {}

    /**
     * Xem trước $count lô sẽ tạo (cùng quy tắc, không tạo, không xét số dư). Không gửi seed thì random seed mới;
     * gửi seed trả về khi tạo thật để ra đúng các lô đã xem. $productIds: chỉ dùng các sản phẩm này (người dùng chọn tay),
     * null = mọi sản phẩm. $channelId: tạo cho kênh nào -> nhóm dùng chung + nhóm riêng của kênh đó; null = chỉ nhóm dùng chung.
     *
     * @param  int[]|null  $productIds
     * @return array{plans: array<int, array{product: Product, group: CreativeGroup, items: array}>, seed: int}
     */
    public function preview(User $user, int $count, ?int $seed = null, ?array $productIds = null, ?int $channelId = null): array
    {
        $seed ??= random_int(1, self::MAX_SEED);

        return ['plans' => $this->planner($user, $productIds, $channelId)->plan($count, $seed), 'seed' => $seed];
    }

    /**
     * Tạo tối đa $count lô. Mỗi lô có idempotency_key riêng "auto:{key}:{n}": gửi lại cùng key thì trả đúng các lô
     * đã tạo, không tạo lại lần nữa. Không gửi seed thì seed lấy từ idempotency key (gửi lại vẫn chọn như lần đầu).
     *
     * $productIds, $channelId: như preview.
     *
     * @param  int[]|null  $productIds
     * @return array{batches: ImageBatch[], stopped: ?string}
     */
    public function create(User $user, int $count, bool $insertLogo, string $idempotencyKey, ?int $seed = null, ?int $workerId = null, ?array $productIds = null, ?int $channelId = null, bool $includeInactive = false): array
    {
        // Hai request cùng lúc của một người dùng (vd. gửi lại cùng idempotency key) không tạo trùng lô
        $lock = Cache::lock("auto-batch:{$user->id}", 120);
        $lock->block(30);

        try {
            $plans = $this->planner($user, $productIds, $channelId, $includeInactive)->plan($count, $seed ?? crc32($idempotencyKey) % self::MAX_SEED);
            $created = [];
            $stopped = null;

            for ($n = 0; $n < $count; $n++) {
                $key = "auto:{$idempotencyKey}:{$n}";
                if ($existing = ImageBatch::query()->where('user_id', $user->id)->where('idempotency_key', $key)->first()) {
                    $created[] = $existing;

                    continue;
                }

                $plan = $plans[$n] ?? null;
                if (! $plan) {
                    $stopped = self::STOP_NO_VALID_PAIR;
                    break;
                }

                $created[] = DB::transaction(function () use ($user, $plan, $key, $insertLogo, $workerId, $channelId) {
                    // Sản phẩm chỉ lưu ở generations.product_id của các ảnh, không lưu ở lô
                    $batch = $this->batches->create($user, $plan['items'], $key, $insertLogo, [
                        'source' => ImageBatch::SOURCE_AUTO,
                        'creative_group_id' => $plan['group']->id,
                    ], $workerId, $plan['product']->id, $channelId);
                    DB::table('auto_batch_product_counts')->upsert(
                        ['user_id' => $user->id, 'product_id' => $plan['product']->id, 'count' => 1],
                        ['user_id', 'product_id'],
                        ['count' => DB::raw('count + 1')],
                    );

                    return $batch;
                });
            }

            if (! $created) {
                throw new BusinessException('AUTO_NOTHING_TO_CREATE', 'Chưa có sản phẩm và nhóm creative Đang bán nào dùng được để tạo lô.', 422);
            }

            return ['batches' => $created, 'stopped' => $stopped];
        } finally {
            $lock->release();
        }
    }

    /**
     * Id sản phẩm đang bật của shop ghép được với ít nhất 1 nhóm Creative dùng cho kênh (cùng luật preview), cũ trước.
     *
     * @return int[]
     */
    public function pairableProducts(User $user, ?int $channelId): array
    {
        $products = Product::query()->accessibleBy($user)->active()->with('images')->orderBy('id')->get();
        $groups = CreativeGroup::query()->where('user_id', $user->id)->forChannel($channelId)
            ->with(['creatives.config', 'creatives.model'])->orderBy('id')->get();
        if ($groups->isEmpty()) {
            return [];
        }

        return $products->filter(fn (Product $p) => $groups->contains(fn (CreativeGroup $g) => (bool) $this->items($user, $p, $g->creatives)))
            ->modelKeys();
    }

    /** @param  int[]|null  $productIds */
    private function planner(User $user, ?array $productIds = null, ?int $channelId = null, bool $includeInactive = false): AutoBatchPlanner
    {
        $products = Product::query()
            ->accessibleBy($user)
            // Sản phẩm đang tắt bị bỏ qua, kể cả khi người dùng chọn thủ công; trừ bài kỳ kế hoạch ($includeInactive,
            // sản phẩm đã chọn từ lúc lập kỳ vẫn làm tiếp dù sau đó bị dừng, người dùng chốt 2026-12-22)
            ->when(! $includeInactive, fn ($q) => $q->active())
            ->when($productIds !== null, fn ($q) => $q->whereKey($productIds))
            ->with('images')
            ->orderBy('id')
            ->get();
        $groups = CreativeGroup::query()
            ->where('user_id', $user->id)
            ->forChannel($channelId)
            ->with(['creatives.config', 'creatives.model'])
            ->orderBy('id')
            ->get();

        return new AutoBatchPlanner(
            $products,
            $groups,
            fn (Product $p, CreativeGroup $g) => $this->items($user, $p, $g->creatives),
            $this->generatedCounts($products->modelKeys()),
        );
    }

    /**
     * Lượt tạo [product_id][creative_id] => số ảnh của các sản phẩm (generations.product_id). Tính ảnh đã xong và
     * đang tạo (để bấm tạo tự động liên tiếp không chọn lại đúng sản phẩm / nhóm vừa tạo), không tính ảnh lỗi / đã tắt.
     *
     * @param  int[]  $productIds
     * @return array<int, array<int, int>>
     */
    private function generatedCounts(array $productIds): array
    {
        if (! $productIds) {
            return [];
        }

        $counts = [];
        DB::table('generation_outputs')
            ->join('generations', 'generations.id', '=', 'generation_outputs.generation_id')
            ->whereIn('generations.product_id', $productIds)
            ->where('generation_outputs.status', '!=', OutputStatus::Failed->value)
            ->whereNull('generation_outputs.disabled_at')
            ->groupBy('generations.product_id', 'generations.creative_id')
            ->selectRaw('generations.product_id, generations.creative_id, COUNT(*) AS total')
            ->get()
            ->each(function ($row) use (&$counts) {
                $counts[(int) $row->product_id][(int) $row->creative_id] = (int) $row->total;
            });

        return $counts;
    }

    /**
     * Creative dùng được của nhóm với sản phẩm, kèm nguyên liệu. Bỏ qua (không báo): không Đang bán / bị ẩn / không phải
     * của người dùng / model tạm tắt; không có trường ảnh nào trùng key; còn trường bắt buộc không có giá trị.
     *
     * @param  Collection<int, AiCreative>  $creatives
     * @return array<int, array{creative: AiCreative, input: GenerationInput, quantity: int, kept: array<string, string>}>
     */
    private function items(User $user, Product $product, Collection $creatives): array
    {
        $paths = $product->images->pluck('path', 'field_key')->all();
        $items = [];

        foreach ($creatives as $creative) {
            if ($creative->creator_id !== $user->id || $creative->status !== CreativeStatus::Published
                || $creative->hidden_at !== null || ! $creative->model?->is_active || ! $creative->config) {
                continue;
            }
            if ($item = $this->fill($creative, $paths)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** @param  array<string, string>  $paths  ảnh sản phẩm theo field_key */
    private function fill(AiCreative $creative, array $paths): ?array
    {
        $config = $creative->config;
        $kept = [];
        $values = [];

        foreach (CreativeTemplate::buyerFields($config->input_schema ?? []) as $field) {
            $key = $field['key'];
            if ($field['type'] === 'aspect_ratio') {
                continue;
            }
            if ($field['type'] === 'image') {
                if (isset($paths[$key])) {
                    $kept[$key] = $paths[$key];
                } elseif (! empty($field['required'])) {
                    return null;
                }

                continue;
            }
            // Trường khác: giá trị mặc định của Creator, không có thì để trống
            $default = $field['default_value'] ?? null;
            if ($default === null || $default === '' || $default === []) {
                if (! empty($field['required']) && $field['type'] !== 'toggle') {
                    return null;
                }

                continue;
            }
            $values[$key] = $field['type'] === 'toggle' ? filter_var($default, FILTER_VALIDATE_BOOLEAN) : $default;
        }

        if (! $kept) {
            return null;
        }
        $values[CreativeTemplate::ASPECT_KEY] = $config->default_aspect_ratio;

        return [
            'creative' => $creative,
            'input' => new GenerationInput([], $values, $config->default_aspect_ratio),
            'quantity' => 1,
            'kept' => $kept,
        ];
    }
}
