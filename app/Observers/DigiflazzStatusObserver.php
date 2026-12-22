<?php

namespace App\Observers;

use App\Models\DigiflazzStatus;
use App\Services\WheelQualificationService;
use Illuminate\Support\Facades\Log;

class DigiflazzStatusObserver
{
    /**
     * Credit a wheel spin whenever a delivery is recorded as successful, no
     * matter which flow wrote it (checkout response, webhook, status cron or a
     * manual admin retry). Crediting is idempotent per delivery.
     */
    public function saved(DigiflazzStatus $status): void
    {
        try {
            $wheel = app(WheelQualificationService::class);
            $order = $status->order_id
                ? \App\Models\Order::with(['diamondPack', 'orderItems.diamondPack'])->find($status->order_id)
                : null;

            // VIP Reseller rows live in digiflazz_statuses — credit once via VIP key.
            if ($order && $this->looksLikeVip($status, $order)) {
                $wheel->creditFromVipResellerStatus($status);

                return;
            }

            $wheel->creditFromDigiflazzStatus($status);
        } catch (\Throwable $e) {
            Log::warning('DigiflazzStatusObserver: wheel spin credit failed', [
                'digiflazz_status_id' => $status->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function looksLikeVip(DigiflazzStatus $status, \App\Models\Order $order): bool
    {
        $provider = strtolower((string) data_get($status->additional_data, 'provider', ''));
        if ($provider === 'vipreseller') {
            return true;
        }

        if (is_string($status->trxid) && str_starts_with(strtoupper($status->trxid), 'VP')) {
            return true;
        }

        if ($status->diamond_pack_id) {
            $pack = $status->diamondPack ?? \App\Models\DiamondPack::query()->find($status->diamond_pack_id);
            if ($pack?->usesVipReseller()) {
                return true;
            }
        }

        if ($status->order_item_id) {
            $item = $order->orderItems->firstWhere('id', $status->order_item_id);

            return (bool) $item?->diamondPack?->usesVipReseller();
        }

        return (bool) $order->diamondPack?->usesVipReseller();
    }
}
