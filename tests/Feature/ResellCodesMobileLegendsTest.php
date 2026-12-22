<?php

namespace Tests\Feature;

use App\Models\DiamondPack;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\VipResellerStatus;
use App\Services\MlPackFulfillment;
use App\Services\ResellCodesService;
use App\Services\VipResellerFulfillmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ResellCodesMobileLegendsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ml_topup_provider' => 'resellcodes',
            'services.resell_codes.api_key' => 'rsc_live_test',
            'services.resell_codes.base_url' => 'https://resell.codes/api/v1',
            'services.resell_codes.ml_category' => 'mobile_legends_global',
        ]);
        Cache::flush();
    }

    private function makePack(array $overrides = []): DiamondPack
    {
        return DiamondPack::create(array_merge([
            'game_type' => 'mobilelegends',
            'name' => '257 Diamonds',
            'code' => 'mlbb-257',
            'vip_reseller_code' => 'MLGLOBAL25-S14',
            'resellcodes_offer_id' => '234_23_diamonds',
            'diamonds' => 234,
            'bonus_diamonds' => 23,
            'price' => 1.50,
            'price_dzd' => 180,
            'is_active' => true,
            'sort_order' => 1,
        ], $overrides));
    }

    private function makeOrder(DiamondPack $pack, int $qty = 1): array
    {
        $user = User::factory()->create(['status' => 'active']);
        $order = Order::create([
            'user_id' => $user->id,
            'order_number' => 'RC-'.uniqid(),
            'diamond_pack_id' => $pack->id,
            'quantity' => $qty,
            'original_price' => 180 * $qty,
            'final_price' => 180 * $qty,
            'status' => 'sending',
            'payment_method' => 'flexy',
            'user_id_ml' => '205762973',
            'zone_id_ml' => '4048',
        ]);
        $item = OrderItem::create([
            'order_id' => $order->id,
            'diamond_pack_id' => $pack->id,
            'quantity' => $qty,
            'unit_price_dzd' => 180,
            'subtotal_dzd' => 180 * $qty,
            'discount_amount_dzd' => 0,
            'total_dzd' => 180 * $qty,
        ]);

        return [$order->fresh(['orderItems.diamondPack', 'diamondPack']), $item];
    }

    public function test_provider_switch_decides_which_code_a_pack_needs(): void
    {
        $onlyOffer = $this->makePack(['vip_reseller_code' => null]);
        $onlyVip = $this->makePack(['code' => 'b', 'resellcodes_offer_id' => null]);

        $this->assertTrue($onlyOffer->usesVipReseller());
        $this->assertFalse($onlyVip->usesVipReseller(), 'no offer id → Digiflazz fallback');

        config(['services.ml_topup_provider' => 'vipreseller']);

        $this->assertFalse($onlyOffer->usesVipReseller());
        $this->assertTrue($onlyVip->usesVipReseller());
    }

    public function test_non_mobile_legends_packs_never_use_resell_codes(): void
    {
        $pack = $this->makePack(['game_type' => 'freefire']);

        $this->assertFalse($pack->usesVipReseller());
    }

    public function test_place_sends_offer_and_player_fields_and_records_a_waiting_row(): void
    {
        Http::fake([
            '*/top-ups/order' => Http::response([
                'object' => 'order', 'number' => 77, 'type' => 'game_topup', 'status' => 'processing',
                'offer_name' => '234 + 23 Diamonds', 'charged_usd' => '3.5302',
            ], 200),
        ]);
        $pack = $this->makePack();
        [$order, $item] = $this->makeOrder($pack);

        $result = app(MlPackFulfillment::class)->place($pack, $order, $item->id);

        $this->assertTrue($result['result']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/top-ups/order')
            && $request->hasHeader('Authorization', 'Bearer rsc_live_test')
            && $request['category_id'] === 'mobile_legends_global'
            && $request['offer_id'] === '234_23_diamonds'
            && $request['fields'] === ['player_id' => '205762973', 'server_id' => '4048']);

        $row = VipResellerStatus::query()->where('order_item_id', $item->id)->first();
        $this->assertSame('RC-77', $row->trxid);
        $this->assertSame('waiting', $row->status);
        $this->assertSame('resellcodes', $row->additional_data['source']);
        $this->assertSame('3.5302', $row->additional_data['cost_usd']);
    }

    public function test_rejected_order_releases_the_slot(): void
    {
        Http::fake([
            '*/top-ups/order' => Http::response(['error' => ['type' => 'invalid_request', 'message' => 'Insufficient balance.']], 402),
        ]);
        $pack = $this->makePack();
        [$order, $item] = $this->makeOrder($pack);

        $result = app(MlPackFulfillment::class)->place($pack, $order, $item->id);

        $this->assertFalse($result['result']);
        $this->assertSame('Insufficient balance.', $result['message']);
        $this->assertSame(0, VipResellerStatus::query()->where('order_id', $order->id)->count());
    }

    public function test_server_error_is_uncertain_and_keeps_the_slot_so_it_is_never_resent(): void
    {
        Http::fake(['*/top-ups/order' => Http::response('Bad gateway', 502)]);
        $pack = $this->makePack();
        [$order, $item] = $this->makeOrder($pack);
        $fulfillment = app(MlPackFulfillment::class);

        $first = $fulfillment->place($pack, $order, $item->id);
        $this->assertFalse($first['result']);
        $this->assertSame(1, VipResellerStatus::query()->where('order_id', $order->id)->count());

        // Even if Resell Codes would accept it now, a retry must not be sent.
        Http::fake(['*/top-ups/order' => Http::response(['number' => 78, 'status' => 'processing'], 200)]);
        $second = $fulfillment->place($pack, $order->fresh(), $item->id);

        Http::assertNothingSent(); // recording restarted with the new fake: the retry sent nothing
        $this->assertSame(0, VipResellerStatus::query()->whereNotNull('trxid')->count(), 'no second charge was made');
        $this->assertSame('All units already submitted to provider', $second['message'] ?? null);
    }

    public function test_poller_completes_the_order_when_resell_codes_reports_completed(): void
    {
        Http::fake([
            '*/orders/77' => Http::response(['number' => 77, 'status' => 'completed', 'charged_usd' => '3.5302'], 200),
            '*/me' => Http::response(['balance_usd' => '6.4698'], 200),
        ]);
        $pack = $this->makePack();
        [$order, $item] = $this->makeOrder($pack);
        VipResellerStatus::create([
            'order_id' => $order->id, 'order_item_id' => $item->id, 'diamond_pack_id' => $pack->id,
            'trxid' => 'RC-77', 'ref_id' => 'order-'.$order->id.'-item-'.$item->id.'-slot-0',
            'buyer_sku_code' => '234_23_diamonds', 'customer_no' => '205762973', 'status' => 'waiting',
            'additional_data' => ['provider' => 'vipreseller', 'source' => 'resellcodes'],
        ]);

        $updated = app(VipResellerFulfillmentService::class)->pollPendingStatuses();

        $this->assertSame(1, $updated);
        $row = VipResellerStatus::where('trxid', 'RC-77')->first();
        $this->assertSame('success', $row->status);
        $this->assertSame('6.4698', $row->additional_data['balance']);
        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_poller_fails_the_order_when_resell_codes_refunds(): void
    {
        Http::fake([
            '*/orders/79' => Http::response([
                'number' => 79, 'status' => 'refund', 'fail_code' => 'account_problem',
                'status_reason' => 'Player ID not found.',
            ], 200),
        ]);
        $pack = $this->makePack();
        [$order, $item] = $this->makeOrder($pack);
        VipResellerStatus::create([
            'order_id' => $order->id, 'order_item_id' => $item->id, 'diamond_pack_id' => $pack->id,
            'trxid' => 'RC-79', 'ref_id' => 'order-'.$order->id.'-item-'.$item->id.'-slot-0',
            'buyer_sku_code' => '234_23_diamonds', 'customer_no' => '205762973', 'status' => 'waiting',
            'additional_data' => ['provider' => 'vipreseller', 'source' => 'resellcodes'],
        ]);

        app(VipResellerFulfillmentService::class)->pollPendingStatuses();

        $this->assertSame('error', VipResellerStatus::where('trxid', 'RC-79')->value('status'));
        $this->assertSame('failed', $order->fresh()->status);
    }

    public function test_in_flight_resell_codes_rows_keep_polling_after_switching_back_to_vip(): void
    {
        config(['services.ml_topup_provider' => 'vipreseller']);
        Http::fake(['*/orders/80' => Http::response(['number' => 80, 'status' => 'processing'], 200)]);
        $pack = $this->makePack();
        [$order, $item] = $this->makeOrder($pack);
        VipResellerStatus::create([
            'order_id' => $order->id, 'order_item_id' => $item->id, 'diamond_pack_id' => $pack->id,
            'trxid' => 'RC-80', 'ref_id' => 'order-'.$order->id.'-item-'.$item->id.'-slot-0',
            'buyer_sku_code' => '234_23_diamonds', 'customer_no' => '205762973', 'status' => 'waiting',
        ]);

        app(VipResellerFulfillmentService::class)->pollPendingStatuses();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'resell.codes/api/v1/orders/80'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'vip-reseller'));
    }

    public function test_match_offer_picks_exact_pair_then_total_and_skips_first_top_up_bonus(): void
    {
        $offers = [
            ['offer_id' => '250_25_diamonds_first_top_up_bonus'],
            ['offer_id' => '234_23_diamonds'],
            ['offer_id' => '1084_diamonds'],
            ['offer_id' => '1007_156_diamonds'],
            ['offer_id' => '14_diamonds'],
            ['offer_id' => 'weekly_pass'],
        ];

        $this->assertSame('234_23_diamonds', ResellCodesService::matchOffer(234, 23, $offers));
        $this->assertSame('234_23_diamonds', ResellCodesService::matchOffer(257, 0, $offers), 'same total');
        $this->assertSame('1084_diamonds', ResellCodesService::matchOffer(1084, 0, $offers));
        $this->assertSame('14_diamonds', ResellCodesService::matchOffer(14, 0, $offers));
        $this->assertNull(ResellCodesService::matchOffer(250, 25, $offers), 'first top-up bonus is never auto-picked');
        $this->assertNull(ResellCodesService::matchOffer(86, 0, $offers));
    }

    public function test_auto_map_fills_only_unmapped_mobile_legends_packs(): void
    {
        Http::fake([
            '*/offers' => Http::response(['offers' => [
                ['offer_id' => '234_23_diamonds', 'name' => '234 + 23 Diamonds', 'price_usd' => '3.5302'],
                ['offer_id' => '14_diamonds', 'name' => '14 Diamonds', 'price_usd' => '0.2334'],
            ]], 200),
        ]);
        DiamondPack::query()->delete(); // drop any packs seeded by migrations
        $unmapped = $this->makePack(['code' => 'a', 'resellcodes_offer_id' => null]);
        $kept = $this->makePack(['code' => 'b', 'resellcodes_offer_id' => 'custom_offer']);
        $noMatch = $this->makePack(['code' => 'c', 'name' => '86', 'diamonds' => 86, 'bonus_diamonds' => 0, 'resellcodes_offer_id' => null]);

        $result = app(ResellCodesService::class)->autoMapPacks();

        $this->assertSame(1, $result['mapped']);
        $this->assertSame(['86'], $result['skipped']);
        $this->assertSame('234_23_diamonds', $unmapped->fresh()->resellcodes_offer_id);
        $this->assertSame('custom_offer', $kept->fresh()->resellcodes_offer_id);
        $this->assertNull($noMatch->fresh()->resellcodes_offer_id);
    }
}
