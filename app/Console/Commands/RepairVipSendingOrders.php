<?php

namespace App\Console\Commands;

use App\Models\DigiflazzStatus;
use App\Models\Order;
use App\Services\VipResellerFulfillmentService;
use App\Services\WheelQualificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RepairVipSendingOrders extends Command
{
    protected $signature = 'vipreseller:repair-sending {--dry-run : Report only, do not update}';

    protected $description = 'Complete paid VIP Reseller orders stuck on sending and credit missing wheel spins';

    public function handle(
        VipResellerFulfillmentService $fulfillment,
        WheelQualificationService $wheel
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $completed = 0;
        $spins = 0;
        $skipped = 0;

        $orders = Order::query()
            ->where('status', 'sending')
            ->with(['orderItems.diamondPack', 'diamondPack', 'vipResellerStatuses'])
            ->orderBy('id')
            ->get()
            ->filter(function (Order $order) {
                if ($order->vipreseller_pack_id) {
                    return true;
                }
                if ($order->orderItems->contains(fn ($item) => $item->vipreseller_pack_id)) {
                    return true;
                }
                if ($order->diamondPack?->usesVipReseller()) {
                    return true;
                }

                return $order->orderItems->contains(fn ($item) => $item->diamondPack?->usesVipReseller());
            });

        $this->info('VIP sending candidates: '.$orders->count().($dryRun ? ' (dry-run)' : ''));

        foreach ($orders as $order) {
            if (! $dryRun) {
                $this->relinkOrphanVipSuccesses($order);
                $order->load(['orderItems.diamondPack', 'diamondPack']);
            }

            $ready = $fulfillment->allVipItemsDelivered($order)
                || $order->allPackTopupsDelivered();

            if (! $ready) {
                $skipped++;
                $this->line("  skip #{$order->id} — deliveries incomplete");
                continue;
            }

            if (! $dryRun) {
                $order->status = 'completed';
                $order->save();

                try {
                    if ($order->seller_id && ! $order->seller_profit_paid) {
                        $order->creditSellerProfit();
                    }
                } catch (\Throwable $e) {
                    Log::warning('VIP repair: seller profit failed', [
                        'order_id' => $order->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $completed++;
            $this->info("  complete #{$order->id}");

            $statuses = DigiflazzStatus::query()
                ->where('order_id', $order->id)
                ->where(function ($q) {
                    $q->whereRaw("LOWER(status) IN ('success', 'sukses')")
                        ->orWhere('rc', '00');
                })
                ->get();

            foreach ($statuses as $status) {
                if ($dryRun) {
                    continue;
                }
                try {
                    if ($wheel->creditFromVipResellerStatus($status)
                        || $wheel->creditFromDigiflazzStatus($status)) {
                        $spins++;
                    }
                } catch (\Throwable $e) {
                    Log::warning('VIP repair: spin credit failed', [
                        'order_id' => $order->id,
                        'status_id' => $status->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $this->info("Done. completed={$completed} spins_credited={$spins} skipped={$skipped}");

        return self::SUCCESS;
    }

    /**
     * Attach orphan VIP success rows (null order_item_id) to the matching VIP line item.
     */
    private function relinkOrphanVipSuccesses(Order $order): void
    {
        $vipItems = $order->orderItems->filter(fn ($item) => $item->diamondPack?->usesVipReseller())->values();
        if ($vipItems->isEmpty() && $order->diamondPack?->usesVipReseller()) {
            // Legacy single-pack: only stamp diamond_pack_id / leave item null.
            DigiflazzStatus::query()
                ->where('order_id', $order->id)
                ->whereNull('order_item_id')
                ->whereNotNull('trxid')
                ->where(function ($q) {
                    $q->whereRaw("LOWER(status) IN ('success', 'sukses')")
                        ->orWhere('rc', '00');
                })
                ->update([
                    'diamond_pack_id' => $order->diamond_pack_id,
                    'buyer_sku_code' => $order->diamondPack->vip_reseller_code,
                ]);

            return;
        }

        if ($vipItems->isEmpty()) {
            return;
        }

        $orphans = DigiflazzStatus::query()
            ->where('order_id', $order->id)
            ->whereNull('order_item_id')
            ->whereNotNull('trxid')
            ->where(function ($q) {
                $q->whereRaw("LOWER(status) IN ('success', 'sukses')")
                    ->orWhere('rc', '00');
            })
            ->orderBy('id')
            ->get();

        foreach ($orphans as $orphan) {
            $target = null;
            if ($vipItems->count() === 1) {
                $target = $vipItems->first();
            } else {
                $target = $vipItems->first(function ($item) use ($orphan) {
                    $code = trim((string) ($item->diamondPack->vip_reseller_code ?? ''));

                    return ((int) $orphan->diamond_pack_id === (int) $item->diamond_pack_id)
                        || ($code !== '' && $orphan->buyer_sku_code === $code);
                }) ?? $vipItems->first(function ($item) use ($order) {
                    $need = max(1, (int) $item->quantity);
                    $have = $item->deliveredTopupsCount();

                    return $have < $need;
                });
            }

            if (! $target) {
                continue;
            }

            $orphan->forceFill([
                'order_item_id' => $target->id,
                'diamond_pack_id' => $target->diamond_pack_id,
                'buyer_sku_code' => $target->diamondPack->vip_reseller_code ?: $orphan->buyer_sku_code,
            ])->save();
        }
    }
}
