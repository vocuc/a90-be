<?php

namespace App\Console\Commands;

use App\Services\Shipping\ShippingOrderService;
use Illuminate\Console\Command;

class SyncShippingOrders extends Command
{
    protected $signature = 'shipping:sync-statuses';

    protected $description = 'Tự cập nhật đơn GHN chưa xong của các shop đã 2 giờ chưa cập nhật';

    public function handle(ShippingOrderService $orders): int
    {
        $this->info("Đã xếp hàng cập nhật đơn GHN của {$orders->autoSyncStatuses()} shop.");

        return self::SUCCESS;
    }
}
