<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\VipResellerPack;
use App\Models\VipResellerStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VipResellerFulfillmentService
{
    public function __construct(
        private VipResellerService $vip
    ) {}

    /**
     * Parse VIP success note into profile + login link.
     * Example: "t.nakahara - Sukses Terkirim | https://www.netflix.com/account?nftoken=..."
     *
     * @return array{profile: ?string, link: ?string, raw: ?string}
     */
    public static function parseDeliveryNote(?string $note): array
    {
        $raw = trim((string) $note);
        if ($raw === '') {
            return ['profile' => null, 'link' => null, 'raw' => null];
        }

        $profile = null;
        $link = null;

        if (str_contains($raw, ' | ')) {
            [$left, $right] = explode(' | ', $raw, 2);
            $profile = trim((string) preg_replace('/\s*-\s*Sukses Terkirim.*$/iu', '', $left));
            $right = trim($right);
            if (preg_match('#https?://\S+#', $right, $m)) {
                $link = rtrim($m[0], ".,;)]}\"'");
            }
        } elseif (preg_match('#https?://\S+#', $raw, $m)) {
            $link = rtrim($m[0], ".,;)]}\"'");
        }

        if ($profile === '') {
            $profile = null;
        }

        return [
            'profile' => $profile,
            'link' => $link,
            'raw' => $raw,
        ];
    }

    public static function mapProviderStatus(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'waiting', 'processing', 'pending' => 'waiting',
            'success', 'completed', 'paid', 'sukses' => 'success',
            'error', 'failed', 'canceled', 'cancelled' => 'error',
            default => 'waiting',
        };
    }

    /**
     * Place VIP orders for all VIP line items on a paid order. Leaves order as sending.
     *
     * @return array{success: bool, message: string}
     */
    public function fulfillPaidOrder(Order $order): array
    {
        $lock = Cache::lock('vip-fulfill-'.$order->id, 180);
        if (! $lock->get()) {
            Log::warning('VIP fulfill: concurrent confirm blocked', ['order_id' => $order->id]);

            return [
                'success' => true,
                'status' => 'waiting',
                'message' => 'VIP fulfillment already running — no duplicate charge',
            ];
        }

        try {
            return DB::transaction(function () use ($order) {
            $orderLocked = Order::query()->where('id', $order->id)->lockForUpdate()->first();
            if (! $orderLocked) {
                return ['success' => false, 'message' => 'Failed to lock order'];
            }

            if (! ProviderPlaceGuard::orderMayReceiveProviderTopup($orderLocked)) {
                Log::warning('VIP fulfill: blocked unpaid / ineligible order', [
                    'order_id' => $orderLocked->id,
                    'status' => $orderLocked->status,
                    'payment_method' => $orderLocked->payment_method,
                ]);

                return ['success' => false, 'message' => 'Order is not paid or not eligible for VIP top-up'];
            }

            $orderLocked->load(['orderItems.vipResellerPack', 'vipResellerPack']);

            $email = trim((string) ($orderLocked->customer_email ?? ''));
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Log::error('VIP fulfill: missing customer_email', ['order_id' => $orderLocked->id]);

                return ['success' => false, 'message' => 'Customer email is required for this product'];
            }

            $items = $orderLocked->orderItems->filter(fn (OrderItem $item) => $item->vipreseller_pack_id);
            if ($items->isEmpty() && $orderLocked->vipreseller_pack_id) {
                // Legacy single-pack order without items
                $pack = $orderLocked->vipResellerPack;
                if ($pack) {
                    $ok = $this->placeForItem($orderLocked, null, $pack, $email, 1);
                    if (! $ok['success']) {
                        return $ok;
                    }
                }
            }

            foreach ($items as $orderItem) {
                $pack = $orderItem->vipResellerPack;
                if (! $pack || ! $pack->is_active) {
                    return ['success' => false, 'message' => 'VIP pack not found or inactive'];
                }

                $qty = max(1, (int) ($orderItem->quantity ?? 1));
                // Reserved slots count too, so a second Accept cannot send another unit.
                $existing = ProviderPlaceGuard::submittedCount($orderLocked, $orderItem->id);

                $needed = max(0, $qty - $existing);
                for ($i = 0; $i < $needed; $i++) {
                    $ok = $this->placeForItem($orderLocked, $orderItem, $pack, $email, 1);
                    if (! $ok['success']) {
                        return $ok;
                    }
                }
            }

            if ($orderLocked->status !== 'sending') {
                $orderLocked->status = 'sending';
                $orderLocked->save();
            }

            return [
                'success' => true,
                'message' => 'VIP order submitted; waiting for delivery',
                'status' => 'waiting',
            ];
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{success: bool, message: string}
     */
    private function placeForItem(
        Order $order,
        ?OrderItem $orderItem,
        VipResellerPack $pack,
        string $email,
        int $quantity
    ): array {
        for ($n = 0; $n < $quantity; $n++) {
            $slot = ProviderPlaceGuard::nextFreeSlot($order, $orderItem?->id);
            if ($slot === null) {
                return ['success' => true, 'message' => 'Already submitted — no duplicate charge'];
            }

            $refId = ProviderPlaceGuard::slotRefId((int) $order->id, $orderItem?->id, $slot);
            $reserved = ProviderPlaceGuard::claimReserved([
                'order_id' => $order->id,
                'order_item_id' => $orderItem?->id,
                'ref_id' => $refId,
                'buyer_sku_code' => $pack->code,
                'customer_no' => $email,
                'data' => $email,
                'status' => 'reserved',
                'message' => 'Slot reserved — placing VIP service order',
                'event' => 'create',
                'additional_data' => [
                    'provider' => 'vipreseller',
                    'service' => $pack->name,
                    'vipreseller_pack_id' => $pack->id,
                    'reserved' => true,
                ],
            ]);

            if (! $reserved->wasRecentlyCreated) {
                Log::warning('VIP placeServiceOrder: slot already claimed — refuse duplicate', [
                    'order_id' => $order->id,
                    'ref_id' => $refId,
                    'trxid' => $reserved->trxid,
                ]);

                return ['success' => true, 'message' => 'Already submitted — no duplicate charge'];
            }

            $result = $this->vip->placeServiceOrder($pack->code, $email, null);
            $data = is_array($result['data'] ?? null) ? $result['data'] : [];
            $trxid = (string) ($data['trxid'] ?? '');
            $uncertain = ProviderPlaceGuard::responseIsUncertain(
                $result['message'] ?? null,
                (bool) ($result['uncertain'] ?? false)
            );

            if ($uncertain && $trxid === '') {
                $reserved->message = 'Uncertain VIP response — not retrying automatically: '.($result['message'] ?? '');
                $reserved->save();
                Log::warning('VIP placeServiceOrder uncertain — keeping slot', [
                    'order_id' => $order->id,
                    'ref_id' => $refId,
                    'message' => $result['message'] ?? null,
                ]);

                return [
                    'success' => false,
                    'message' => 'VIP response uncertain — will not send again automatically',
                ];
            }

            if (! ($result['result'] ?? false) || $trxid === '') {
                Log::error('VIP placeServiceOrder failed', [
                    'order_id' => $order->id,
                    'pack_code' => $pack->code,
                    'message' => $result['message'] ?? null,
                ]);
                try {
                    $reserved->delete();
                } catch (\Throwable $e) {
                    $reserved->status = 'error';
                    $reserved->message = (string) ($result['message'] ?? 'VIP place failed');
                    $reserved->save();
                }

                return [
                    'success' => false,
                    'message' => $trxid === '' && ($result['result'] ?? false)
                        ? 'VIP order missing trxid'
                        : (string) ($result['message'] ?? 'Failed to place VIP order'),
                ];
            }

            $mapped = self::mapProviderStatus($data['status'] ?? 'waiting');
            $note = (string) ($data['note'] ?? $result['message'] ?? '');

            $reserved->fill([
                'trxid' => $trxid,
                'order_id' => $order->id,
                'order_item_id' => $orderItem?->id,
                'buyer_sku_code' => $pack->code,
                'customer_no' => $email,
                'data' => $email,
                'zone' => (string) ($data['zone'] ?? ''),
                'status' => $mapped,
                'note' => $note,
                'message' => $note,
                'price' => isset($data['price']) ? (float) $data['price'] : null,
                'sn' => null,
                'event' => 'create',
                'additional_data' => [
                    'service' => $data['service'] ?? $pack->name,
                    'vipreseller_pack_id' => $pack->id,
                    'provider' => 'vipreseller',
                ],
            ])->save();

            if ($mapped === 'success') {
                $this->applyDeliveryToStatus($trxid, $note, $mapped);
            }
        }

        return ['success' => true, 'message' => 'OK'];
    }

    public function applyStatusPayload(string $trxid, array $row): void
    {
        $mapped = self::mapProviderStatus($row['status'] ?? null);
        $note = (string) ($row['note'] ?? $row['message'] ?? '');
        $this->applyDeliveryToStatus($trxid, $note, $mapped, $row);
    }

    public function applyDeliveryToStatus(
        string $trxid,
        string $note,
        string $mappedStatus,
        array $extra = []
    ): void {
        $status = VipResellerStatus::query()->where('trxid', $trxid)->first();
        if (! $status) {
            $status = new VipResellerStatus(['trxid' => $trxid]);
        }

        $parsed = self::parseDeliveryNote($note);
        $additional = $status->additional_data ?? [];
        $additional['provider'] = 'vipreseller';
        if ($parsed['profile']) {
            $additional['delivery_profile'] = $parsed['profile'];
        }
        if ($parsed['link']) {
            $additional['delivery_link'] = $parsed['link'];
        }
        if (! empty($extra['service'])) {
            $additional['service'] = $extra['service'];
        }
        if (! empty($extra['cost_usd'])) {
            $additional['cost_usd'] = $extra['cost_usd'];
        }
        if (! empty($extra['fail_code'])) {
            $additional['fail_code'] = $extra['fail_code'];
        }

        $status->status = $mappedStatus;
        $status->note = $note;
        $status->message = $note;
        if (isset($extra['price'])) {
            $status->price = (float) $extra['price'];
        }
        if (isset($extra['data'])) {
            $status->customer_no = (string) $extra['data'];
            $status->data = (string) $extra['data'];
        }
        // Store login URL in sn for easy admin/API access (Digiflazz pattern).
        if ($mappedStatus === 'success' && $parsed['link']) {
            $status->sn = $parsed['link'];
        }
        $status->additional_data = $additional;
        $status->save();

        if ($mappedStatus === 'success') {
            $this->attachWalletBalance($status);
            $status->refresh();
        }

        $order = $status->order;
        if (! $order && $status->customer_no) {
            $order = Order::query()
                ->where('customer_email', $status->customer_no)
                ->whereIn('status', ['sending', 'completed'])
                ->whereNotNull('vipreseller_pack_id')
                ->latest()
                ->first();
            if ($order) {
                $status->order_id = $order->id;
                $status->save();
            }
        }

        if (! $order) {
            return;
        }

        if (! $status->order_item_id) {
            $itemId = $order->orderItems()->value('id');
            if ($itemId) {
                $status->order_item_id = $itemId;
                $status->save();
            }
        }

        if ($mappedStatus === 'waiting' && $order->status !== 'completed') {
            $wasWaiting = $order->status === 'sending';
            if (! $wasWaiting) {
                $order->status = 'sending';
                $order->save();
            }
            if (! $wasWaiting) {
                $this->refreshOrderTelegram($order);
            }
        }

        if ($mappedStatus === 'success') {
            try {
                app(WheelQualificationService::class)->creditFromVipResellerStatus($status);
            } catch (\Throwable $e) {
                Log::warning('VIP fulfill: wheel spin credit failed', [
                    'order_id' => $order->id,
                    'trxid' => $trxid,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($order->status !== 'completed' && $this->allVipItemsDelivered($order)) {
                $order->status = 'completed';
                $order->save();

                if ($order->tlg_message_id) {
                    try {
                        $order->load(['orderItems.diamondPack', 'orderItems.vipResellerPack', 'diamondPack', 'user']);
                        $updatedMessage = TelegramService::formatOrderMessage($order);
                        $updatedMessage = str_replace('🆕 <b>New Order Created</b>', '✅ <b>Order Confirmed & Completed</b>', $updatedMessage);
                        TelegramService::editMessageText($order->tlg_message_id, $updatedMessage);
                    } catch (\Throwable $e) {
                        Log::warning('VIP fulfill: telegram update failed', [
                            'order_id' => $order->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        if ($mappedStatus === 'error') {
            $otherLive = VipResellerStatus::query()
                ->where('order_id', $order->id)
                ->where('id', '!=', $status->id)
                ->whereNotNull('trxid')
                ->whereRaw("LOWER(COALESCE(status, '')) IN ('waiting', 'processing', 'pending')")
                ->exists();
            if ($otherLive) {
                return;
            }
            $order->notes = trim(($order->notes ? $order->notes."\n" : '').'VIP error: '.$note);
            if ($order->status === 'completed') {
                $order->status = 'sending';
            } elseif (! in_array($order->status, ['cancelled', 'refunded'], true)) {
                $order->loadMissing('orderItems.diamondPack', 'diamondPack');
                if (! $order->allPackTopupsDelivered()) {
                    $order->status = 'failed';
                }
            }
            $order->save();
            $this->refreshOrderTelegram($order);
        }
    }

    /**
     * VIP already has this order in flight. Do not call it a failure or place it again.
     */
    public function hasOpenVipDelivery(Order $order): bool
    {
        return VipResellerStatus::query()
            ->where('order_id', $order->id)
            ->whereRaw("LOWER(COALESCE(status, '')) IN ('waiting', 'processing', 'pending', 'reserved')")
            ->where(function ($q) {
                $q->whereNotNull('trxid')->orWhereNotNull('ref_id');
            })
            ->exists();
    }

    public function refreshOrderTelegram(Order $order): void
    {
        if (! $order->tlg_message_id) {
            return;
        }

        try {
            $order->load([
                'diamondPack',
                'user',
                'vipResellerStatuses',
                'orderItems.diamondPack',
                'orderItems.vipResellerPack',
            ]);
            $message = TelegramService::formatOrderMessage($order);
            $removeKeyboard = in_array($order->status, ['sending', 'completed', 'failed', 'cancelled'], true);
            TelegramService::editMessageText((int) $order->tlg_message_id, $message, $removeKeyboard);
        } catch (\Throwable $e) {
            Log::warning('VIP telegram refresh failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function allVipItemsDelivered(Order $order): bool
    {
        $order->loadMissing('orderItems.diamondPack', 'orderItems.vipResellerPack', 'diamondPack');

        $digitalItems = $order->orderItems->filter(fn (OrderItem $item) => $item->vipreseller_pack_id);
        $diamondItems = $order->orderItems->filter(fn (OrderItem $item) => $item->diamond_pack_id);

        if ($digitalItems->isNotEmpty()) {
            foreach ($digitalItems as $item) {
                $need = max(1, (int) ($item->quantity ?? 1));
                $got = VipResellerStatus::query()
                    ->where('order_item_id', $item->id)
                    ->where('status', 'success')
                    ->count();
                if ($got < $need) {
                    return false;
                }
            }

            if ($diamondItems->isEmpty() && ! $order->diamond_pack_id) {
                return true;
            }
        }

        // Mobile Legends diamond packs (VIP, Digiflazz, or mixed) wait for every quantity.
        if ($diamondItems->isNotEmpty() || $order->diamondPack) {
            return $order->allPackTopupsDelivered();
        }

        $success = VipResellerStatus::query()
            ->where('order_id', $order->id)
            ->where('status', 'success')
            ->count();

        return $success >= 1;
    }

    /**
     * Complete paid VIP (or mixed) orders stuck on sending once every required
     * delivery is present. Does NOT re-place / re-send provider orders.
     */
    public function completeReadyVipSendingOrders(int $limit = 80): int
    {
        $completed = 0;

        $orders = Order::query()
            ->where('status', 'sending')
            ->with(['orderItems.diamondPack', 'diamondPack', 'user'])
            ->orderBy('id')
            ->limit($limit)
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

        foreach ($orders as $order) {
            $ready = $this->allVipItemsDelivered($order) || $order->allPackTopupsDelivered();
            if (! $ready) {
                continue;
            }

            $order->status = 'completed';
            $order->save();
            $completed++;

            try {
                if ($order->seller_id && ! $order->seller_profit_paid) {
                    $order->creditSellerProfit();
                }
            } catch (\Throwable $e) {
                Log::warning('VIP completeReady: seller profit failed', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $successes = VipResellerStatus::query()
                ->where('order_id', $order->id)
                ->where(function ($q) {
                    $q->whereRaw("LOWER(status) IN ('success', 'sukses')")
                        ->orWhere('rc', '00');
                })
                ->get();

            foreach ($successes as $status) {
                try {
                    app(WheelQualificationService::class)->creditFromVipResellerStatus($status);
                } catch (\Throwable $e) {
                    Log::warning('VIP completeReady: spin credit failed', [
                        'order_id' => $order->id,
                        'status_id' => $status->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($order->tlg_message_id) {
                try {
                    $order->load(['orderItems.diamondPack', 'orderItems.vipResellerPack', 'diamondPack', 'user']);
                    $updatedMessage = TelegramService::formatOrderMessage($order);
                    $updatedMessage = str_replace(
                        '🆕 <b>New Order Created</b>',
                        '✅ <b>Order Confirmed & Completed</b>',
                        $updatedMessage
                    );
                    TelegramService::editMessageText($order->tlg_message_id, $updatedMessage);
                } catch (\Throwable $e) {
                    Log::warning('VIP completeReady: telegram update failed', [
                        'order_id' => $order->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $completed;
    }

    /**
     * Fetch VIP Reseller wallet balance via /profile and store on the status
     * so Telegram order text can show it (same pattern as Digiflazz cek-saldo).
     */
    public function attachWalletBalance(VipResellerStatus $status): ?string
    {
        try {
            // Resell Codes rows record the Resell Codes balance (USD), not the VIP wallet.
            if (ResellCodesService::isResellCodesTrxid((string) $status->trxid)) {
                $rcBalance = app(ResellCodesService::class)->getBalance();
                if ($rcBalance === null) {
                    return null;
                }
                $status->balance = $rcBalance;
                $additional = $status->additional_data ?? [];
                $additional['balance'] = $rcBalance;
                $additional['balance_currency'] = 'USD';
                $status->additional_data = $additional;
                $status->save();

                return $rcBalance;
            }

            $profileResult = $this->vip->getProfile();
            if (($profileResult['result'] ?? false) !== true) {
                Log::warning('VIP wallet: profile fetch failed', [
                    'status_id' => $status->id,
                    'order_id' => $status->order_id,
                    'message' => $profileResult['message'] ?? null,
                ]);

                return null;
            }

            $balance = $profileResult['data']['balance'] ?? null;
            if ($balance === null || $balance === '') {
                return null;
            }

            $balance = (string) $balance;
            $status->balance = $balance;
            $additional = $status->additional_data ?? [];
            $additional['balance'] = $balance;
            $additional['provider'] = $additional['provider'] ?? 'vipreseller';
            $status->additional_data = $additional;
            $status->save();

            Log::info('VIP wallet balance saved', [
                'status_id' => $status->id,
                'order_id' => $status->order_id,
                'balance' => $balance,
            ]);

            return $balance;
        } catch (\Throwable $e) {
            Log::warning('VIP wallet: balance attach failed', [
                'status_id' => $status->id,
                'order_id' => $status->order_id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Poll pending VIP statuses from the provider API.
     */
    public function pollPendingStatuses(int $limit = 40): int
    {
        $rows = VipResellerStatus::query()
            ->whereIn('status', ['waiting', 'processing', 'pending'])
            ->whereNotNull('trxid')
            ->whereHas('order', fn ($q) => $q->whereIn('status', ['sending', 'pending_confirmation']))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $updated = 0;
        foreach ($rows as $row) {
            $order = $row->order;
            if ($order && $order->status === 'pending_confirmation') {
                $order->status = 'sending';
                $order->save();
                $this->refreshOrderTelegram($order);
            }

            if ($order && ! $row->order_item_id) {
                $itemId = $order->orderItems()->value('id');
                if ($itemId) {
                    $row->order_item_id = $itemId;
                    $row->save();
                }
            }

            // Rows keep the provider they were placed with, even after ML_TOPUP_PROVIDER is switched.
            $resp = ResellCodesService::isResellCodesTrxid((string) $row->trxid)
                ? app(ResellCodesService::class)->checkOrderStatus((string) $row->trxid)
                : $this->vip->checkOrderStatus((string) $row->trxid);
            if (! ($resp['result'] ?? false)) {
                continue;
            }

            $data = $resp['data'] ?? null;
            // Status API returns a list
            if (is_array($data) && array_is_list($data)) {
                foreach ($data as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $trx = (string) ($entry['trxid'] ?? $row->trxid);
                    $this->applyStatusPayload($trx, $entry);
                    $updated++;
                }
            } elseif (is_array($data)) {
                $this->applyStatusPayload((string) ($data['trxid'] ?? $row->trxid), $data);
                $updated++;
            }
        }

        return $updated;
    }
}
