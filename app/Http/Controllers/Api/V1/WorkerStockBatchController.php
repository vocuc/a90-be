<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Worker;
use App\Services\StockBatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Kho nguyên liệu (a90-fe note/kho-nguyen-lieu.txt): worker tạo ảnh RẢNH (GET /worker-jobs trả 204) gọi
 *   POST /api/v1/stock-batches/fill { target: K }   (K = KHO_SO_LO trong .env worker, 1..20)
 * -> 201 { data: { batch_id, product_id, channel_id } }: đã tạo 1 lô kho, worker nhận việc như thường để vẽ.
 * -> 204: mọi sản phẩm x kênh đang hoạt động của các shop gắn với worker đã đủ K lô (hoặc không ghép được gì).
 * Worker không phải loại tạo ảnh -> 409 WORKER_TYPE_MISMATCH.
 */
class WorkerStockBatchController extends Controller
{
    public function fill(Request $request, StockBatchService $stock): JsonResponse|Response
    {
        /** @var Worker $worker */
        $worker = $request->attributes->get('worker');
        $data = $request->validate(['target' => ['required', 'integer', 'min:1', 'max:'.StockBatchService::MAX_TARGET]]);

        $batch = $stock->fill($worker, (int) $data['target']);
        if (! $batch) {
            return response()->noContent();
        }
        $batch = $batch->newQuery()->withProductId()->findOrFail($batch->id);

        return response()->json(['data' => [
            'batch_id' => $batch->id,
            'product_id' => $batch->product_id ? (int) $batch->product_id : null,
            'channel_id' => $batch->channel_id,
        ]], 201);
    }
}
