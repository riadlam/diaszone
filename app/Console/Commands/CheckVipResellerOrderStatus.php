<?php

namespace App\Console\Commands;

use App\Services\VipResellerFulfillmentService;
use Illuminate\Console\Command;

class CheckVipResellerOrderStatus extends Command
{
    protected $signature = 'vipreseller:check-order-status {--limit=40}';

    protected $description = 'Poll VIP Reseller pending deliveries and complete ready sending orders (no re-place)';

    public function handle(VipResellerFulfillmentService $fulfillment): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $updated = $fulfillment->pollPendingStatuses($limit);
        $this->info("Updated {$updated} VIP status row(s).");

        // Completion safety net for VIP ML / digital once all units succeeded.
        // Never re-places provider orders — only flips sending → completed.
        $completed = $fulfillment->completeReadyVipSendingOrders(max(40, $limit * 2));
        $this->info("Completed {$completed} ready VIP sending order(s).");

        return self::SUCCESS;
    }
}
