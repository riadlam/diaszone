<?php

namespace App\Services;

use App\Models\DiamondPack;
use App\Models\Order;
use App\Models\VipResellerStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class MlPackFulfillment
{
    public function __construct(protected VipResellerService $vip) {}

    /**
     * Top up one Mobile Legends unit. VIP when the pack code is set, otherwise Digiflazz.
     *
     * @return array{result: bool, data: mixed, message: string, provider?: string}
     */
    public function place(DiamondPack $pack, Order $order, ?int $orderItemId = null, ?string $refId = null): array
    {
        // Free Fire, PUBG, and every other Digiflazz game must never hit VIP Reseller.
        // Only Mobile Legends packs with an explicit vip_reseller_code use VIP.
        if (! $pack->usesVipReseller()) {
            $digiflazz = app(DigiflazzService::class);

            if ($refId) {
                return $digiflazz->placeOrderWithRefId($pack, $order, $refId, $orderItemId);
            }

            return $digiflazz->placeOrder($pack, $order, $orderItemId);
        }

        return $this->placeVip($pack, $order, $orderItemId, $refId);
    }

    /**
     * @return array{result: bool, data: mixed, message: string, provider: string}
     */
    protected function placeVip(DiamondPack $pack, Order $order, ?int $orderItemId, ?string $refId): array
    {
        // The code the active provider needs: a Resell Codes offer id or a VIP service code.
        $service = ResellCodesService::isMobileLegendsProvider()
            ? trim((string) $pack->resellcodes_offer_id)
            : trim((string) $pack->vip_reseller_code);

        // Normalize to deterministic slot ref (never trust random / missing refs for VIP).
        $guard = ProviderPlaceGuard::beforePlace($order, $orderItemId, null);
        if (! ($guard['ok'] ?? false)) {
            if (! empty($guard['existing'])) {
                return $this->reusePayload(
                    VipResellerStatus::query()->find($guard['existing']->id) ?? $guard['existing'],
                    $pack,
                    $order,
                    $orderItemId,
                    $service
                );
            }

            $blocked = (string) ($guard['message'] ?? 'VIP place blocked');
            if (str_contains(strtolower($blocked), 'already')) {
                return [
                    'result' => true,
                    'provider' => 'vipreseller',
                    'data' => ['status' => 'waiting'],
                    'message' => $blocked,
                ];
            }

            return [
                'result' => false,
                'provider' => 'vipreseller',
                'data' => null,
                'message' => $blocked,
            ];
        }

        $refId = $guard['ref_id'];

        // Exact same slot already placed (idempotent retry).
        $byRef = VipResellerStatus::query()
            ->where('ref_id', $refId)
            ->where(function ($q) {
                $q->whereNotNull('trxid')
                    ->orWhereRaw("LOWER(status) = 'reserved'");
            })
            ->latest('id')
            ->first();

        if ($byRef && ProviderPlaceGuard::rowBlocksDuplicate($byRef)) {
            return $this->reusePayload($byRef, $pack, $order, $orderItemId, $service);
        }

        // One in-flight confirm per line. A second Telegram Accept tap returns
        // here instead of calling VIP Reseller again.
        $lock = Cache::lock('vip-place-'.$order->id.'-'.($orderItemId ?? 'x'), 150);
        if (! $lock->get()) {
            $existing = VipResellerStatus::query()->where('ref_id', $refId)->first();
            Log::warning('ML VIP place: concurrent confirm blocked', [
                'order_id' => $order->id,
                'order_item_id' => $orderItemId,
                'ref_id' => $refId,
            ]);
            if ($existing && ProviderPlaceGuard::rowBlocksDuplicate($existing)) {
                return $this->reusePayload($existing, $pack, $order, $orderItemId, $service);
            }

            return [
                'result' => false,
                'provider' => 'vipreseller',
                'data' => null,
                'message' => 'VIP place already in progress — no duplicate charge',
            ];
        }

        try {
            return $this->placeVipClaimed($pack, $order, $orderItemId, $service, (string) $refId);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{result: bool, data: mixed, message: string, provider: string}
     */
    protected function placeVipClaimed(
        DiamondPack $pack,
        Order $order,
        ?int $orderItemId,
        string $service,
        string $refId
    ): array {
        // Commit the slot before the HTTP call. VIP Reseller has no client ref,
        // so a rolled-back insert after a successful charge would send it twice.
        // 'provider' stays 'vipreseller' = the reseller pipeline marker the rest of the app
        // keys on; 'source' says which API actually delivers it.
        $source = ResellCodesService::isMobileLegendsProvider() ? 'resellcodes' : 'vipreseller';

        $reserved = ProviderPlaceGuard::claimReserved([
            'order_id' => $order->id,
            'order_item_id' => $orderItemId,
            'diamond_pack_id' => $pack->id,
            'ref_id' => $refId,
            'buyer_sku_code' => $service,
            'customer_no' => $order->user_id_ml,
            'status' => 'reserved',
            'message' => 'Slot reserved — placing '.($source === 'resellcodes' ? 'Resell Codes' : 'VIP').' order',
            'additional_data' => [
                'provider' => 'vipreseller',
                'source' => $source,
                'service' => $service,
                'reserved' => true,
            ],
        ]);

        if (! $reserved->wasRecentlyCreated) {
            Log::warning('ML VIP place: slot already claimed — refuse duplicate', [
                'order_id' => $order->id,
                'ref_id' => $refId,
                'existing_status' => $reserved->status,
                'existing_trxid' => $reserved->trxid,
            ]);

            return $this->reusePayload($reserved, $pack, $order, $orderItemId, $service);
        }

        $result = $source === 'resellcodes'
            ? app(ResellCodesService::class)->placeTopUp(
                $service,
                (string) $order->user_id_ml,
                (string) $order->zone_id_ml
            )
            : $this->vip->placeGameOrder(
                $service,
                (string) $order->user_id_ml,
                (string) $order->zone_id_ml
            );

        $apiData = is_array($result['data'] ?? null) ? $result['data'] : [];
        $trxid = $apiData['trxid'] ?? null;
        $uncertain = ProviderPlaceGuard::responseIsUncertain(
            $result['message'] ?? null,
            (bool) ($result['uncertain'] ?? false)
        );
        $mapped = 'error';
        if (($result['result'] ?? false) === true && ! empty($trxid)) {
            $mapped = match (strtolower((string) ($apiData['status'] ?? 'waiting'))) {
                'success', 'completed', 'paid', 'sukses' => 'success',
                'processing' => 'processing',
                default => 'waiting',
            };
        }

        // A timeout can mean VIP already charged. Keep the slot so Accept cannot send again.
        if ($uncertain && empty($trxid)) {
            Log::warning('ML VIP place uncertain — keeping slot, will not retry', [
                'order_id' => $order->id,
                'order_item_id' => $orderItemId,
                'ref_id' => $refId,
                'message' => $result['message'] ?? null,
            ]);
            $reserved->message = 'Uncertain VIP response — not retrying automatically: '.($result['message'] ?? '');
            $reserved->save();
            $result['provider'] = 'vipreseller';
            $result['ref_id'] = $refId;

            return $result;
        }

        // Provider explicitly rejected — release the slot so a later intentional retry can use it.
        if ($mapped === 'error' || empty($trxid)) {
            Log::warning('ML VIP place failed after reservation — releasing slot', [
                'order_id' => $order->id,
                'order_item_id' => $orderItemId,
                'ref_id' => $refId,
                'message' => $result['message'] ?? null,
            ]);
            try {
                $reserved->delete();
            } catch (\Throwable $e) {
                $reserved->status = 'error';
                $reserved->message = $result['message'] ?? 'VIP place failed';
                $reserved->save();
            }

            $result['provider'] = 'vipreseller';

            return $result;
        }

        $rawPrice = $apiData['price'] ?? null;
        $reserved->fill([
            'trxid' => $trxid,
            'status' => $mapped,
            'message' => $apiData['note'] ?? ($result['message'] ?? null),
            'price' => is_numeric($rawPrice) ? (int) $rawPrice : null,
            'event' => 'create',
            'additional_data' => [
                'provider' => 'vipreseller',
                'source' => $source,
                'service' => $service,
                'zone' => $apiData['zone'] ?? $order->zone_id_ml,
                'data_no' => $apiData['data'] ?? $order->user_id_ml,
                'price' => $rawPrice,
                'cost_usd' => $apiData['cost_usd'] ?? null,
                'full_response' => $result,
            ],
        ]);

        try {
            $reserved->save();
        } catch (QueryException $e) {
            // Rare: trxid unique collision — keep reservation linked, reuse by trxid.
            Log::warning('ML VIP place: trxid collision after charge', [
                'order_id' => $order->id,
                'trxid' => $trxid,
                'ref_id' => $refId,
                'error' => $e->getMessage(),
            ]);
            $byTrx = VipResellerStatus::query()->where('trxid', $trxid)->first();
            if ($byTrx) {
                $byTrx->fill([
                    'order_id' => $order->id,
                    'order_item_id' => $orderItemId,
                    'diamond_pack_id' => $pack->id,
                    'ref_id' => $refId,
                    'buyer_sku_code' => $service,
                ])->save();
                try {
                    $reserved->delete();
                } catch (\Throwable $ignore) {
                }
                $reserved = $byTrx;
            }
        }

        if ($mapped === 'success') {
            try {
                app(VipResellerFulfillmentService::class)->attachWalletBalance($reserved);
                $reserved->refresh();
            } catch (\Throwable $e) {
                Log::warning('ML VIP place: wallet balance failed', [
                    'order_id' => $order->id,
                    'trxid' => $trxid,
                    'error' => $e->getMessage(),
                ]);
            }

            try {
                app(WheelQualificationService::class)->creditFromVipResellerStatus($reserved);
            } catch (\Throwable $e) {
                Log::warning('ML VIP place: wheel spin credit failed', [
                    'order_id' => $order->id,
                    'trxid' => $trxid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('ML pack routed to VIP Reseller', [
            'order_id' => $order->id,
            'order_item_id' => $orderItemId,
            'service' => $service,
            'ref_id' => $refId,
            'trxid' => $trxid,
            'status' => $mapped,
        ]);

        $result['provider'] = 'vipreseller';
        $result['ref_id'] = $refId;

        return $result;
    }

    /**
     * True when at least one line still has to go through Digiflazz.
     */
    public function orderNeedsDigiflazz(Order $order): bool
    {
        $order->loadMissing('orderItems.diamondPack', 'diamondPack');

        if ($order->orderItems->isNotEmpty()) {
            return $order->orderItems->contains(
                fn ($item) => $item->diamondPack && ! $item->diamondPack->usesVipReseller()
            );
        }

        return ! ($order->diamondPack?->usesVipReseller() ?? false);
    }

    /**
     * In-flight or successful VIP units (must have a provider trxid).
     */
    public function countVipUnitsPlaced(Order $order, ?int $orderItemId, string $service): int
    {
        return ProviderPlaceGuard::submittedCount($order, $orderItemId);
    }

    /**
     * @return array{result: bool, data: array<string, mixed>, message: string, provider: string}
     */
    protected function reusePayload(
        VipResellerStatus|\App\Models\DigiflazzStatus $existing,
        DiamondPack $pack,
        Order $order,
        ?int $orderItemId,
        string $service
    ): array {
        if ($existing instanceof VipResellerStatus || $existing instanceof \App\Models\DigiflazzStatus) {
            $existing->fill([
                'order_id' => $order->id,
                'order_item_id' => $orderItemId ?? $existing->order_item_id,
                'diamond_pack_id' => $pack->id,
                'buyer_sku_code' => $service ?: $existing->buyer_sku_code,
            ]);
            try {
                $existing->save();
            } catch (\Throwable $e) {
                // ignore link failures on reuse
            }
        }

        Log::info('ML VIP top-up reused existing transaction (no new provider charge)', [
            'order_id' => $order->id,
            'order_item_id' => $orderItemId,
            'trxid' => $existing->trxid ?? null,
            'ref_id' => $existing->ref_id ?? null,
            'status' => $existing->status ?? null,
        ]);

        return [
            'result' => true,
            'provider' => 'vipreseller',
            'data' => [
                'trxid' => $existing->trxid ?? null,
                'status' => $existing->status ?? 'waiting',
                'note' => $existing->message ?? null,
                'data' => $order->user_id_ml,
                'zone' => $order->zone_id_ml,
                'service' => $service,
            ],
            'message' => ($existing->message ?? null) ?: 'Order already placed — no duplicate charge',
        ];
    }
}
