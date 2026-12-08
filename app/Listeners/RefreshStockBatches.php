<?php

namespace App\Listeners;

use App\Events\GenerationOutputFinished;
use App\Services\StockBatchService;

/** Lô kho đang vẽ: mọi ảnh xong -> sẵn sàng; có ảnh lỗi -> ra khỏi kho (a90-fe note/kho-nguyen-lieu.txt). */
class RefreshStockBatches
{
    public function __construct(private StockBatchService $stock) {}

    public function handle(GenerationOutputFinished $event): void
    {
        $this->stock->outputFinished($event->outputId);
    }
}
