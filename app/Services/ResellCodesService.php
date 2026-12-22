<?php

namespace App\Services;

use App\Models\DiamondPack;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Resell Codes API v1 client (Mobile Legends top-ups by player ID).
 *
 * Results are shaped like VipResellerService so the existing ML fulfilment,
 * status table, polling, Telegram and lucky-wheel code can be reused as is.
 *
 * Resell Codes has no client reference id, so a request that may have been
 * charged (timeout, 5xx, unreadable body) is flagged `uncertain` and must never
 * be retried automatically — the caller keeps the slot reserved.
 */
class ResellCodesService
{
    /** Prefix on digiflazz_statuses.trxid so Resell Codes rows never collide with VIP ids. */
    public const TRXID_PREFIX = 'RC-';

    protected ?string $apiKey;

    protected string $baseUrl;

    protected string $mlCategory;

    public function __construct()
    {
        $this->apiKey = config('services.resell_codes.api_key') ?: env('RESELL_CODES_API_KEY');
        $this->baseUrl = rtrim((string) (config('services.resell_codes.base_url') ?: 'https://resell.codes/api/v1'), '/');
        $this->mlCategory = (string) (config('services.resell_codes.ml_category') ?: 'mobile_legends_global');
    }

    /** True when Mobile Legends diamonds are delivered through Resell Codes. */
    public static function isMobileLegendsProvider(): bool
    {
        return strtolower(trim((string) config('services.ml_topup_provider', 'vipreseller'))) === 'resellcodes';
    }

    public static function isResellCodesTrxid(?string $trxid): bool
    {
        return is_string($trxid) && str_starts_with($trxid, self::TRXID_PREFIX);
    }

    public static function orderNumberFromTrxid(string $trxid): string
    {
        return substr($trxid, strlen(self::TRXID_PREFIX));
    }

    /**
     * Place one Mobile Legends top-up. Your balance is charged immediately.
     *
     * @return array{result: bool, data: mixed, message: string, uncertain?: bool}
     */
    public function placeTopUp(string $offerId, string $playerId, string $serverId): array
    {
        if (empty($this->apiKey)) {
            return $this->failure('Resell Codes API key is not configured.');
        }

        $payload = [
            'category_id' => $this->mlCategory,
            'offer_id' => $offerId,
            'fields' => [
                'player_id' => $playerId,
                'server_id' => $serverId,
            ],
        ];

        Log::info('Resell Codes top-up request', [
            'category_id' => $this->mlCategory,
            'offer_id' => $offerId,
            'player_id' => $playerId,
            'server_id' => $serverId,
        ]);

        try {
            $response = $this->client()->post($this->baseUrl.'/top-ups/order', $payload);
        } catch (\Throwable $e) {
            // The request may have reached Resell Codes and been charged.
            Log::error('Resell Codes top-up exception', ['error' => $e->getMessage(), 'offer_id' => $offerId]);

            return $this->failure('Error placing order: '.$e->getMessage(), uncertain: true);
        }

        $body = $response->json();
        Log::info('Resell Codes top-up response', [
            'http_status' => $response->status(),
            'body' => is_array($body) ? $body : $response->body(),
        ]);

        // Rejected before anything was charged: 4xx carries a JSON error object.
        if ($response->status() >= 400 && $response->status() < 500 && is_array($body) && isset($body['error'])) {
            $message = (string) ($body['error']['message'] ?? $body['error']['type'] ?? 'Resell Codes rejected the order.');

            return $this->failure($message, $response->status(), $body);
        }

        $number = is_array($body) ? ($body['number'] ?? null) : null;
        if (! $response->successful() || $number === null) {
            // 5xx or an unreadable success: it may still have been charged.
            return $this->failure(
                'Uncertain Resell Codes response (HTTP '.$response->status().')',
                $response->status(),
                is_array($body) ? $body : null,
                uncertain: true
            );
        }

        $status = strtolower((string) ($body['status'] ?? 'processing'));
        if (in_array($status, ['failed', 'refund'], true)) {
            return $this->failure(
                (string) ($body['status_reason'] ?? $body['fail_code'] ?? 'Resell Codes could not deliver the order.'),
                $response->status(),
                $body
            );
        }

        return [
            'result' => true,
            'provider' => 'resellcodes',
            'data' => [
                'trxid' => self::TRXID_PREFIX.$number,
                'status' => self::mapStatus($status),
                'note' => $body['status_reason'] ?? 'Resell Codes order #'.$number,
                'price' => null, // status table stores integer IDR; USD cost goes in additional_data
                'cost_usd' => $body['charged_usd'] ?? null,
                'data' => $playerId,
                'zone' => $serverId,
                'service' => $body['offer_name'] ?? $offerId,
                'resellcodes_order' => $number,
            ],
            'message' => 'Order placed with Resell Codes (#'.$number.')',
        ];
    }

    /**
     * Current state of one order, in the shape the VIP poller expects.
     *
     * @return array{result: bool, data: mixed, message: string}
     */
    public function checkOrderStatus(string $trxid): array
    {
        $number = self::orderNumberFromTrxid($trxid);
        if ($number === '' || empty($this->apiKey)) {
            return ['result' => false, 'data' => null, 'message' => 'Missing Resell Codes order number or API key.'];
        }

        try {
            $response = $this->client()->get($this->baseUrl.'/orders/'.rawurlencode($number));
        } catch (\Throwable $e) {
            Log::warning('Resell Codes status check error', ['trxid' => $trxid, 'error' => $e->getMessage()]);

            return ['result' => false, 'data' => null, 'message' => 'Error checking status: '.$e->getMessage()];
        }

        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ! isset($body['status'])) {
            return ['result' => false, 'data' => null, 'message' => 'Failed to check status (HTTP '.$response->status().').'];
        }

        $status = strtolower((string) $body['status']);
        $note = in_array($status, ['failed', 'refund'], true)
            ? trim(($body['fail_code'] ?? '').' '.($body['status_reason'] ?? ''))
            : ($body['status_reason'] ?? 'Resell Codes order #'.$number);

        return [
            'result' => true,
            'message' => 'OK',
            'data' => [
                'trxid' => $trxid,
                'status' => self::mapStatus($status),
                'note' => trim((string) $note),
                'cost_usd' => $body['charged_usd'] ?? null,
                'fail_code' => $body['fail_code'] ?? null,
                'service' => $body['offer_name'] ?? null,
            ],
        ];
    }

    /** Account balance in USD, or null when it cannot be read. */
    public function getBalance(): ?string
    {
        if (empty($this->apiKey)) {
            return null;
        }

        try {
            $response = $this->client()->get($this->baseUrl.'/me');
            $balance = $response->json('balance_usd');

            return $response->successful() && $balance !== null ? (string) $balance : null;
        } catch (\Throwable $e) {
            Log::warning('Resell Codes balance error', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Offers of the Mobile Legends category (cached; pass $fresh to refetch).
     *
     * @return list<array{offer_id: string, name: string, price_usd: string}>
     */
    public function getOffers(bool $fresh = false): array
    {
        $key = 'resellcodes-offers-'.$this->mlCategory;
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, 300, function (): array {
            try {
                $response = $this->client()->get($this->baseUrl.'/top-ups/categories/'.rawurlencode($this->mlCategory).'/offers');
                $offers = $response->successful() ? $response->json('offers') : null;

                return is_array($offers) ? array_values($offers) : [];
            } catch (\Throwable $e) {
                Log::warning('Resell Codes offers error', ['error' => $e->getMessage()]);

                return [];
            }
        });
    }

    /** Resell Codes status → the 'waiting' | 'success' | 'error' vocabulary used by the status table. */
    public static function mapStatus(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'completed' => 'success',
            'failed', 'refund' => 'error',
            default => 'waiting', // created, processing
        };
    }

    /**
     * Find the offer id that matches a pack's diamonds. First-top-up-bonus offers
     * are never picked automatically (they only work once per account).
     *
     * @param  list<array{offer_id: string, name: string}>  $offers
     */
    public static function matchOffer(int $diamonds, int $bonus, array $offers): ?string
    {
        $exact = null;
        $byTotal = null;

        foreach ($offers as $offer) {
            $id = (string) ($offer['offer_id'] ?? '');
            if ($id === '' || str_contains($id, 'first_top_up')) {
                continue;
            }

            if (preg_match('/^(\d+)_(\d+)_diamonds$/', $id, $m)) {
                if ((int) $m[1] === $diamonds && (int) $m[2] === $bonus) {
                    $exact ??= $id;
                } elseif ((int) $m[1] + (int) $m[2] === $diamonds + $bonus) {
                    $byTotal ??= $id;
                }
            } elseif (preg_match('/^(\d+)_diamonds$/', $id, $m)) {
                if ($bonus === 0 && (int) $m[1] === $diamonds) {
                    $exact ??= $id;
                } elseif ((int) $m[1] === $diamonds + $bonus) {
                    $byTotal ??= $id;
                }
            }
        }

        return $exact ?? $byTotal;
    }

    /**
     * Set resellcodes_offer_id on every Mobile Legends pack that has none yet.
     *
     * @return array{mapped: int, skipped: list<string>}
     */
    public function autoMapPacks(): array
    {
        $offers = $this->getOffers(fresh: true);
        $mapped = 0;
        $skipped = [];

        DiamondPack::query()
            ->where('game_type', 'mobilelegends')
            ->where(fn ($q) => $q->whereNull('resellcodes_offer_id')->orWhere('resellcodes_offer_id', ''))
            ->orderBy('sort_order')
            ->get()
            ->each(function (DiamondPack $pack) use ($offers, &$mapped, &$skipped): void {
                $offerId = self::matchOffer((int) $pack->diamonds, (int) $pack->bonus_diamonds, $offers);
                if ($offerId === null) {
                    $skipped[] = $pack->name;

                    return;
                }
                $pack->update(['resellcodes_offer_id' => $offerId]);
                $mapped++;
            });

        return ['mapped' => $mapped, 'skipped' => $skipped];
    }

    protected function client(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withToken((string) $this->apiKey)
            ->acceptJson()
            ->connectTimeout(8)
            ->timeout(45);
    }

    /**
     * @return array{result: false, data: null, message: string, uncertain?: bool}
     */
    protected function failure(string $message, ?int $httpStatus = null, ?array $body = null, bool $uncertain = false): array
    {
        $out = [
            'result' => false,
            'provider' => 'resellcodes',
            'data' => null,
            'message' => $message,
        ];
        if ($uncertain) {
            $out['uncertain'] = true;
        }
        if ($httpStatus !== null) {
            $out['provider_http_status'] = $httpStatus;
        }
        if ($body !== null) {
            $out['provider_body'] = json_encode($body);
        }

        return $out;
    }
}
