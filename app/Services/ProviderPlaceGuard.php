<?php

namespace App\Services;

use App\Models\DigiflazzStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\VipResellerStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Defense-in-depth gates before Digiflazz / VIP Reseller provider charges.
 * Prevents unpaid fulfillment and duplicate top-ups that burn wallet balance.
 */
class ProviderPlaceGuard
{
    /**
     * Deterministic slot ref so retries hit the same provider idempotency key.
     * Format: order-{orderId}-item-{itemId|x}-slot-{n}
     */
    public static function slotRefId(int $orderId, ?int $orderItemId, int $slot): string
    {
        $itemPart = $orderItemId ? (string) $orderItemId : 'x';

        return 'order-'.$orderId.'-item-'.$itemPart.'-slot-'.$slot;
    }

    /**
     * True only when this order is allowed to hit a paid provider API.
     */
    public static function orderMayReceiveProviderTopup(Order $order): bool
    {
        $status = strtolower(trim((string) $order->status));

        if (in_array($status, ['cancelled', 'canceled', 'failed', 'refunded', 'expired'], true)) {
            return false;
        }

        // Normal paid fulfillment window.
        if (in_array($status, ['sending', 'completed'], true)) {
            return true;
        }

        // Free coupon: only with a coupon and zero (or near-zero) charge.
        $payment = strtolower(trim((string) $order->payment_method));
        if ($payment === 'coupon_free' || (float) ($order->final_price ?? 0) <= 0.00001) {
            return (bool) $order->coupon_id;
        }

        // Strong payment evidence (Flexy / Baridi / SofizPay / crypto / seller wallet).
        if ($order->flexy_id
            || $order->bmccp_id
            || $order->sofizpay_cib_transaction_id
            || $order->nowpayments_payment_id
            || $order->cryptopay_id
            || $order->wallet_deducted
            || $order->chargily_status_id
        ) {
            return true;
        }

        return false;
    }

    /**
     * How many in-flight / successful provider units already exist for this line.
     */
    public static function submittedCount(Order $order, ?int $orderItemId): int
    {
        $q = DigiflazzStatus::query()->submittedOrPending();

        if ($orderItemId) {
            $q->where('order_item_id', $orderItemId);
        } else {
            $q->where('order_id', $order->id)->whereNull('order_item_id');
        }

        return (int) $q->count();
    }

    /**
     * Required quantity for the line (or legacy order quantity).
     */
    public static function requiredQuantity(Order $order, ?int $orderItemId): int
    {
        if ($orderItemId) {
            return max(1, (int) (OrderItem::query()->where('id', $orderItemId)->value('quantity') ?? 1));
        }

        return max(1, (int) ($order->quantity ?? 1));
    }

    /**
     * Next free slot index, or null when the line is already fully covered.
     */
    public static function nextFreeSlot(Order $order, ?int $orderItemId): ?int
    {
        $required = self::requiredQuantity($order, $orderItemId);
        $submitted = self::submittedCount($order, $orderItemId);

        if ($submitted >= $required) {
            return null;
        }

        return $submitted;
    }

    /**
     * Pre-place check. Returns ok=false when unpaid or already fully placed.
     *
     * @return array{ok: bool, message: string, ref_id?: string, slot?: int, existing?: DigiflazzStatus}
     */
    public static function beforePlace(Order $order, ?int $orderItemId, ?string $refId = null): array
    {
        if (! self::orderMayReceiveProviderTopup($order)) {
            Log::warning('ProviderPlaceGuard: blocked unpaid / ineligible order', [
                'order_id' => $order->id,
                'status' => $order->status,
                'payment_method' => $order->payment_method,
            ]);

            return [
                'ok' => false,
                'message' => 'Order is not paid or not eligible for provider top-up',
            ];
        }

        $required = self::requiredQuantity($order, $orderItemId);
        $submitted = self::submittedCount($order, $orderItemId);

        if ($submitted >= $required) {
            Log::info('ProviderPlaceGuard: qty already covered — refuse new place', [
                'order_id' => $order->id,
                'order_item_id' => $orderItemId,
                'submitted' => $submitted,
                'required' => $required,
            ]);

            return [
                'ok' => false,
                'message' => 'All units already submitted to provider',
            ];
        }

        if ($refId) {
            $existing = DigiflazzStatus::query()
                ->where('ref_id', $refId)
                ->first();

            if ($existing && self::rowBlocksDuplicate($existing)) {
                return [
                    'ok' => false,
                    'message' => 'This slot was already submitted',
                    'ref_id' => $refId,
                    'existing' => $existing,
                ];
            }
        } else {
            $slot = $submitted;
            $refId = self::slotRefId((int) $order->id, $orderItemId, $slot);
            $existing = DigiflazzStatus::query()->where('ref_id', $refId)->first();
            if ($existing && self::rowBlocksDuplicate($existing)) {
                return [
                    'ok' => false,
                    'message' => 'This slot was already submitted',
                    'ref_id' => $refId,
                    'slot' => $slot,
                    'existing' => $existing,
                ];
            }
        }

        $slot = $slot ?? $submitted;

        return [
            'ok' => true,
            'message' => 'ok',
            'ref_id' => $refId,
            'slot' => $slot,
        ];
    }

    public static function rowBlocksDuplicate(Model $row): bool
    {
        $status = strtolower(trim((string) $row->status));
        if (in_array($status, ['sukses', 'success', 'pending', 'waiting', 'processing', 'reserved'], true)) {
            return true;
        }

        $rc = (string) ($row->rc ?? '');

        return in_array($rc, ['00', '03', '99'], true);
    }

    /**
     * Insert the slot row on the current connection before the VIP HTTP call.
     * A second connection cannot insert here: the confirm transaction already
     * holds the order row lock, and the foreign key would wait until it times out.
     */
    public static function claimReserved(array $attributes): VipResellerStatus
    {
        $refId = $attributes['ref_id'] ?? null;
        if ($refId) {
            $existing = VipResellerStatus::query()->where('ref_id', $refId)->first();
            if ($existing && self::rowBlocksDuplicate($existing)) {
                return $existing;
            }
        }

        try {
            return VipResellerStatus::query()->create($attributes);
        } catch (QueryException $e) {
            $existing = VipResellerStatus::query()
                ->where('ref_id', $attributes['ref_id'] ?? '')
                ->first();
            if ($existing) {
                return $existing;
            }

            throw $e;
        }
    }

    /**
     * True when the provider may have charged even though we got no trxid.
     */
    public static function responseIsUncertain(?string $message, bool $flag = false): bool
    {
        if ($flag) {
            return true;
        }

        $message = strtolower((string) $message);

        // A local database lock is not a provider charge.
        if (str_contains($message, 'lock wait')) {
            return false;
        }

        foreach (['timeout', 'timed out', 'curl', 'connection', 'uncertain', 'could not resolve', 'reset by peer'] as $needle) {
            if ($message !== '' && str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }
}
