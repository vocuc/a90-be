<?php

namespace App\Console\Commands;

use App\Enums\TikTokConnectionStatus;
use App\Models\TikTokConnection;
use App\Services\TikTok\TikTokStatsService;
use Illuminate\Console\Command;
use Throwable;

/** Đọc số liệu TikTok của các kênh chưa đọc hôm nay. Chạy mỗi giờ: kênh lỗi thì giờ sau thử lại. */
class SyncTikTokStats extends Command
{
    protected $signature = 'tiktok:sync-stats';

    protected $description = 'Đọc số liệu bài TikTok của các kênh đã kết nối';

    public function handle(TikTokStatsService $stats): int
    {
        $connections = TikTokConnection::query()
            ->where('status', TikTokConnectionStatus::Active)
            ->where(fn ($q) => $q->whereNull('last_synced_at')->orWhere('last_synced_at', '<', now()->startOfDay()))
            ->orderBy('id')
            ->get();
        foreach ($connections as $connection) {
            try {
                $this->info("Kênh {$connection->channel_id}: {$stats->sync($connection)} bài.");
            } catch (Throwable $e) {
                // 1 kênh lỗi không chặn kênh khác
                report($e);
                $this->error("Kênh {$connection->channel_id}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
