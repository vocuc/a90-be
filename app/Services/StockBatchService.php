<?php

namespace App\Services;

use App\Enums\OutputStatus;
use App\Exceptions\BusinessException;
use App\Models\Channel;
use App\Models\ImageBatch;
use App\Models\ImageBatchImage;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Kho nguyên liệu (a90-fe note/kho-nguyen-lieu.txt, chốt 2026-12-08): mỗi sản phẩm x kênh đang hoạt động giữ sẵn K lô tự
 * động (K = KHO_SO_LO trong .env worker tạo ảnh). Worker rảnh gọi fill -> tạo 1 lô cho cặp thiếu nhiều nhất; đủ thì thôi.
 * Bài unboxing lúc duyệt kỳ lấy lô ready (take), lô đã dùng không dùng lại. Lô có ảnh lỗi ra khỏi kho tới khi tạo lại xong hết ảnh lỗi.
 */
class StockBatchService
{
    /** Chặn K quá lớn (worker gửi nhầm). */
    public const MAX_TARGET = 20;

    /** Số cặp thử tối đa mỗi lần fill (cặp không tạo được lô thì thử cặp kế). */
    private const MAX_TRIES = 5;

    public function __construct(private AutoBatchService $auto) {}

    /**
     * Tạo 1 lô kho cho cặp sản phẩm x kênh thiếu nhiều nhất (ít lô waiting + ready nhất, cùng số thì sản phẩm cũ trước)
     * trong các shop gắn với worker (bỏ shop tạm dừng worker). null = mọi cặp đã đủ $target / không ghép được gì.
     */
    public function fill(Worker $worker, int $target): ?ImageBatch
    {
        $worker->assertType(Worker::TYPE_IMAGE);
        $target = max(1, min($target, self::MAX_TARGET));

        $lock = Cache::lock('stock-fill', 120);
        $lock->block(30);
        try {
            $users = User::query()
                ->whereIn('id', DB::table('worker_user')->select('user_id')->where('worker_id', $worker->id))
                ->whereNotIn('id', User::workersPausedIds())
                ->orderBy('id')->get();

            $candidates = [];
            foreach ($users as $user) {
                $channels = Channel::query()->where('user_id', $user->id)->where('is_active', true)->orderBy('id')->get();
                foreach ($channels as $channel) {
                    $counts = $this->counts($channel->id, ImageBatch::STOCK_COUNTED);
                    foreach ($this->auto->pairableProducts($user, $channel->id) as $productId) {
                        $have = $counts[$productId] ?? 0;
                        if ($have < $target) {
                            $candidates[] = ['have' => $have, 'product_id' => $productId, 'channel' => $channel, 'user' => $user];
                        }
                    }
                }
            }
            usort($candidates, fn ($a, $b) => [$a['have'], $a['product_id'], $a['channel']->id] <=> [$b['have'], $b['product_id'], $b['channel']->id]);

            foreach (array_slice($candidates, 0, self::MAX_TRIES) as $c) {
                try {
                    $result = $this->auto->create($c['user'], 1, (bool) $c['user']->logoPath(),
                        'stock-'.$c['channel']->id.'-'.$c['product_id'].'-'.Str::uuid(), null, null, [$c['product_id']], $c['channel']->id);
                } catch (BusinessException) {
                    continue;
                }
                if ($batch = $result['batches'][0] ?? null) {
                    $batch->update(['stock_state' => ImageBatch::STOCK_WAITING, 'stock_by_worker' => true]);
                    $this->refresh($batch->id);

                    return $batch->refresh();
                }
            }

            return null;
        } finally {
            $lock->release();
        }
    }

    /**
     * Lô chủ shop bấm "Tạo tự động" (chốt 2026-12-08) cũng vào kho của kênh đã chọn: chỉ lô có kênh, chưa là lô kho, chưa
     * gắn bài (gửi lại cùng idempotency key trả lô cũ -> không đổi trạng thái lần nữa).
     *
     * @param  ImageBatch[]  $batches
     */
    public function addCreated(array $batches): void
    {
        foreach ($batches as $batch) {
            $marked = ImageBatch::query()->whereKey($batch->id)->whereNotNull('channel_id')->whereNull('stock_state')
                ->whereDoesntHave('posts')
                ->update(['stock_state' => ImageBatch::STOCK_WAITING]);
            if ($marked) {
                $this->refresh($batch->id);
            }
        }
    }

    /**
     * Lấy lô kho ready cũ nhất của sản phẩm cho kênh (mọi ảnh đã xong) và đánh dấu đã dùng. Gọi trong transaction duyệt kỳ /
     * làm lại bài. null = kho hết.
     */
    public function take(Channel $channel, int $productId): ?ImageBatch
    {
        $batch = ImageBatch::query()
            ->where('user_id', $channel->user_id)
            ->where('channel_id', $channel->id)
            ->where('stock_state', ImageBatch::STOCK_READY)
            ->ofProduct($productId)
            ->whereDoesntHave('images', fn ($q) => $q->whereHas('output', fn ($o) => $o->where('status', '!=', OutputStatus::Completed)))
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
        $batch?->update(['stock_state' => ImageBatch::STOCK_USED, 'stock_used_at' => now()]);

        return $batch;
    }

    /** Một ảnh vừa chốt (xong / lỗi / huỷ): cập nhật trạng thái các lô kho đang vẽ chứa ảnh đó. */
    public function outputFinished(int $outputId): void
    {
        $batchIds = ImageBatchImage::query()->where('output_id', $outputId)->pluck('image_batch_id');
        foreach ($batchIds as $batchId) {
            $this->refresh((int) $batchId);
        }
    }

    /**
     * Lô kho waiting / failed: có ảnh lỗi -> failed; mọi ảnh xong -> ready (lô lỗi chủ shop tạo lại hết ảnh lỗi thì về
     * kho, người dùng chốt 2026-12-12). Lô failed đang tạo lại vẫn failed (vẽ như lô thường, chưa tính vào kho).
     * Trạng thái khác không đổi.
     */
    public function refresh(int $batchId): void
    {
        DB::transaction(function () use ($batchId) {
            $batch = ImageBatch::query()->lockForUpdate()->find($batchId);
            if (! $batch || ! in_array($batch->stock_state, [ImageBatch::STOCK_WAITING, ImageBatch::STOCK_FAILED], true)) {
                return;
            }
            $statuses = DB::table('image_batch_images')
                ->join('generation_outputs', 'generation_outputs.id', '=', 'image_batch_images.output_id')
                ->where('image_batch_images.image_batch_id', $batchId)
                ->pluck('generation_outputs.status');
            if ($statuses->contains(OutputStatus::Failed->value)) {
                $batch->update(['stock_state' => ImageBatch::STOCK_FAILED]);
            } elseif ($statuses->isNotEmpty() && $statuses->every(fn ($s) => $s === OutputStatus::Completed->value)) {
                $batch->update(['stock_state' => ImageBatch::STOCK_READY]);
            }
        });
    }

    /**
     * Số lô kho của kênh theo sản phẩm [product_id => số lô] với các trạng thái $states (mặc định: ready).
     *
     * @param  string[]  $states
     * @return array<int, int>
     */
    public function counts(int $channelId, array $states = [ImageBatch::STOCK_READY]): array
    {
        return ImageBatch::query()
            ->select('image_batches.id')
            ->withProductId()
            ->where('channel_id', $channelId)
            ->whereIn('stock_state', $states)
            ->get()
            ->filter(fn ($b) => $b->product_id)
            ->countBy(fn ($b) => (int) $b->product_id)
            ->all();
    }
}
