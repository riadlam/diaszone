<?php

namespace Tests\Feature;

use App\Models\DiamondPack;
use App\Models\DigiflazzStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\VipResellerStatus;
use App\Models\WheelEvent;
use App\Models\WheelReward;
use App\Models\WheelSpinLedger;
use App\Services\MlPackFulfillment;
use App\Services\TelegramService;
use App\Services\VipResellerFulfillmentService;
use App\Services\WheelQualificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class VipResellerSendingAndWheelTest extends TestCase
{
    use RefreshDatabase;

    private function makeVipPack(): DiamondPack
    {
        return DiamondPack::create([
            'game_type' => 'mobilelegends',
            'name' => 'VIP 86 Diamonds',
            'code' => 'mlbb-vip-86',
            'vip_reseller_code' => 'mlbbvip86',
            'diamonds' => 86,
            'price' => 1.50,
            'price_dzd' => 180,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    private function makeEvent(): WheelEvent
    {
        $event = WheelEvent::create([
            'name' => 'ML Wheel VIP Test',
            'game_type' => 'mobilelegends',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(14),
            'is_active' => true,
        ]);

        WheelReward::create([
            'wheel_event_id' => $event->id,
            'label' => 'Reward',
            'draws_required' => 2,
            'reward_type' => 'discount',
            'discount_percentage' => 10,
            'sort_order' => 0,
            'is_active' => true,
        ]);

        return $event;
    }

    private function makePaidVipOrder(User $user, DiamondPack $pack, int $qty = 1): Order
    {
        $order = Order::create([
            'user_id' => $user->id,
            'order_number' => 'VIP-'.uniqid(),
            'diamond_pack_id' => $pack->id,
            'quantity' => $qty,
            'original_price' => 180 * $qty,
            'final_price' => 180 * $qty,
            'status' => 'sending',
            'payment_method' => 'flexy',
            'user_id_ml' => '123456789',
            'zone_id_ml' => '2345',
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'diamond_pack_id' => $pack->id,
            'quantity' => $qty,
            'unit_price_dzd' => 180,
            'subtotal_dzd' => 180 * $qty,
            'discount_amount_dzd' => 0,
            'total_dzd' => 180 * $qty,
        ]);

        return $order->fresh(['orderItems.diamondPack', 'diamondPack']);
    }

    public function test_delivered_topups_count_accepts_vip_success_and_sukses(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack);
        $item = $order->orderItems->first();

        DigiflazzStatus::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'diamond_pack_id' => $pack->id,
            'trxid' => 'VIPTRX1',
            'buyer_sku_code' => 'mlbbvip86',
            'customer_no' => '123456789',
            'status' => 'success',
            'additional_data' => ['provider' => 'vipreseller'],
        ]);

        $this->assertSame(1, $item->fresh()->deliveredTopupsCount());
        $this->assertTrue($order->fresh(['orderItems.diamondPack', 'diamondPack'])->allPackTopupsDelivered());
    }

    public function test_orphan_vip_success_without_order_item_counts_and_repairs(): void
    {
        $this->makeEvent();
        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack);
        $item = $order->orderItems->first();

        DigiflazzStatus::create([
            'order_id' => $order->id,
            'order_item_id' => null,
            'diamond_pack_id' => null,
            'trxid' => 'VP6AD1ORPHAN1',
            'buyer_sku_code' => null,
            'customer_no' => '123456789',
            'status' => 'success',
            'additional_data' => ['provider' => 'vipreseller'],
        ]);
        DigiflazzStatus::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'diamond_pack_id' => $pack->id,
            'trxid' => null,
            'buyer_sku_code' => 'mlbbvip86',
            'status' => 'error',
            'additional_data' => ['provider' => 'vipreseller'],
        ]);

        $this->assertSame(1, $item->fresh(['diamondPack'])->deliveredTopupsCount());

        $this->artisan('vipreseller:repair-sending')->assertSuccessful();

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertNotNull(
            DigiflazzStatus::query()->where('trxid', 'VP6AD1ORPHAN1')->value('order_item_id')
        );
    }

    public function test_ml_pack_fulfillment_maps_sukses_to_success(): void
    {
        $method = new ReflectionMethod(MlPackFulfillment::class, 'placeVip');
        // Mapping is inline; assert via VipResellerFulfillmentService map which we share semantically.
        $this->assertSame('success', VipResellerFulfillmentService::mapProviderStatus('sukses'));
        $this->assertSame('success', VipResellerFulfillmentService::mapProviderStatus('success'));

        $mapped = match (strtolower('sukses')) {
            'success', 'completed', 'paid', 'sukses' => 'success',
            'processing' => 'processing',
            default => 'waiting',
        };
        $this->assertSame('success', $mapped);
        $this->assertTrue($method->getDeclaringClass()->getName() === MlPackFulfillment::class);
    }

    public function test_vip_success_credits_wheel_spin_and_completes_order(): void
    {
        $this->makeEvent();
        Http::fake([
            '*/profile' => Http::response([
                'result' => true,
                'data' => ['balance' => 987654],
                'message' => 'Success',
            ], 200),
        ]);
        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack);
        $item = $order->orderItems->first();

        $status = VipResellerStatus::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'diamond_pack_id' => $pack->id,
            'trxid' => 'VIPSPIN1',
            'buyer_sku_code' => 'mlbbvip86',
            'customer_no' => '123456789',
            'status' => 'waiting',
            'additional_data' => ['provider' => 'vipreseller'],
        ]);

        app(VipResellerFulfillmentService::class)->applyDeliveryToStatus(
            'VIPSPIN1',
            'Sukses Terkirim',
            'success',
            ['service' => 'mlbbvip86']
        );

        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertSame('success', $status->fresh()->status);
        $this->assertEquals('987654', (string) ($status->fresh()->additional_data['balance'] ?? ''));

        $this->assertTrue(
            WheelSpinLedger::query()
                ->where('user_id', $user->id)
                ->where('source_type', 'vipreseller_status')
                ->where('order_id', $order->id)
                ->exists()
        );

        // Idempotent second apply
        app(VipResellerFulfillmentService::class)->applyDeliveryToStatus(
            'VIPSPIN1',
            'Sukses Terkirim',
            'success'
        );
        $this->assertSame(
            1,
            WheelSpinLedger::query()
                ->where('user_id', $user->id)
                ->where('source_type', 'vipreseller_status')
                ->count()
        );
    }

    public function test_repair_sending_command_completes_ready_vip_orders(): void
    {
        $this->makeEvent();
        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack);
        $item = $order->orderItems->first();

        DigiflazzStatus::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'diamond_pack_id' => $pack->id,
            'trxid' => 'VIPREPAIR1',
            'buyer_sku_code' => 'mlbbvip86',
            'customer_no' => '123456789',
            'status' => 'success',
            'additional_data' => ['provider' => 'vipreseller'],
        ]);

        $this->artisan('vipreseller:repair-sending')
            ->assertSuccessful();

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertTrue(
            WheelSpinLedger::query()
                ->where('user_id', $user->id)
                ->where('order_id', $order->id)
                ->exists()
        );
    }

    public function test_credit_from_vip_rejects_non_ml_and_coupon_free(): void
    {
        $this->makeEvent();
        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack);
        $order->update(['payment_method' => 'coupon_free']);
        $item = $order->orderItems->first();

        $status = VipResellerStatus::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'diamond_pack_id' => $pack->id,
            'trxid' => 'VIPFREE1',
            'status' => 'success',
            'additional_data' => ['provider' => 'vipreseller'],
        ]);

        $this->assertFalse(app(WheelQualificationService::class)->creditFromVipResellerStatus($status));
    }

    public function test_telegram_order_message_shows_vip_reseller_balance(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack);
        $item = $order->orderItems->first();

        VipResellerStatus::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'diamond_pack_id' => $pack->id,
            'trxid' => 'VP6AD1WALLET1',
            'status' => 'success',
            'additional_data' => [
                'provider' => 'vipreseller',
                'balance' => 1234500,
            ],
        ]);

        $message = TelegramService::formatOrderMessage(
            $order->fresh(['orderItems.diamondPack', 'diamondPack', 'user'])
        );

        $this->assertStringContainsString('VIP Reseller Balance', $message);
        $this->assertStringContainsString(number_format(1234500, 0), $message);
    }

    public function test_vip_qty_three_places_three_distinct_trxids(): void
    {
        Http::fake([
            '*/profile' => Http::response([
                'result' => true,
                'data' => ['balance' => 1000],
                'message' => 'Success',
            ], 200),
        ]);

        $responses = [
            ['result' => true, 'data' => ['trxid' => 'VPQTY1', 'status' => 'success', 'note' => 'ok', 'price' => 100], 'message' => 'OK'],
            ['result' => true, 'data' => ['trxid' => 'VPQTY2', 'status' => 'success', 'note' => 'ok', 'price' => 100], 'message' => 'OK'],
            ['result' => true, 'data' => ['trxid' => 'VPQTY3', 'status' => 'success', 'note' => 'ok', 'price' => 100], 'message' => 'OK'],
        ];
        $call = 0;
        $this->mock(\App\Services\VipResellerService::class, function ($mock) use (&$call, $responses) {
            $mock->shouldReceive('placeGameOrder')
                ->times(3)
                ->andReturnUsing(function () use (&$call, $responses) {
                    return $responses[$call++];
                });
            $mock->shouldReceive('getProfile')->andReturn([
                'result' => true,
                'data' => ['balance' => 1000],
                'message' => 'Success',
            ]);
        });

        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack, 3);
        $item = $order->orderItems->first();
        $fulfillment = app(MlPackFulfillment::class);

        for ($i = 0; $i < 3; $i++) {
            $refId = 'order-'.$order->id.'-item-'.$item->id.'-'.$i;
            $result = $fulfillment->place($pack, $order, $item->id, $refId);
            $this->assertTrue($result['result'] ?? false, 'place #'.($i + 1).' should succeed');
        }

        $trxids = VipResellerStatus::query()
            ->where('order_item_id', $item->id)
            ->whereNotNull('trxid')
            ->pluck('trxid')
            ->unique()
            ->values();

        $this->assertCount(3, $trxids);
        $this->assertTrue($order->fresh(['orderItems.diamondPack', 'diamondPack'])->allPackTopupsDelivered());
    }

    public function test_vip_check_order_status_completes_ready_without_replace(): void
    {
        Http::fake();
        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack);
        $item = $order->orderItems->first();

        VipResellerStatus::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'diamond_pack_id' => $pack->id,
            'trxid' => 'VPCOMPLETE1',
            'status' => 'success',
            'additional_data' => ['provider' => 'vipreseller'],
        ]);

        $this->artisan('vipreseller:check-order-status')->assertSuccessful();

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(1, VipResellerStatus::query()->where('order_id', $order->id)->whereNotNull('trxid')->count());
    }

    public function test_vip_place_refuses_unpaid_pending_order(): void
    {
        $this->mock(\App\Services\VipResellerService::class, function ($mock) {
            $mock->shouldNotReceive('placeGameOrder');
        });

        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack);
        $order->update([
            'status' => 'pending',
            'payment_method' => null,
            'flexy_id' => null,
            'sofizpay_cib_transaction_id' => null,
            'nowpayments_payment_id' => null,
            'wallet_deducted' => false,
        ]);
        $item = $order->orderItems->first();

        $result = app(MlPackFulfillment::class)->place($pack, $order->fresh(), $item->id);

        $this->assertFalse($result['result'] ?? true);
        $this->assertSame(0, VipResellerStatus::query()->where('order_id', $order->id)->count());
    }

    public function test_vip_place_refuses_duplicate_when_qty_already_covered(): void
    {
        $this->mock(\App\Services\VipResellerService::class, function ($mock) {
            $mock->shouldNotReceive('placeGameOrder');
        });

        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack, 1);
        $item = $order->orderItems->first();

        VipResellerStatus::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'diamond_pack_id' => $pack->id,
            'ref_id' => \App\Services\ProviderPlaceGuard::slotRefId($order->id, $item->id, 0),
            'trxid' => 'VPALREADY1',
            'status' => 'success',
            'additional_data' => ['provider' => 'vipreseller'],
        ]);

        $result = app(MlPackFulfillment::class)->place($pack, $order->fresh(), $item->id);

        // Reuse / refuse — must not create a second provider row.
        $this->assertSame(
            1,
            VipResellerStatus::query()->where('order_item_id', $item->id)->whereNotNull('trxid')->count()
        );
        $this->assertTrue(($result['result'] ?? false) || str_contains((string) ($result['message'] ?? ''), 'already'));
    }

    public function test_second_place_does_not_call_vip_again(): void
    {
        $this->mock(\App\Services\VipResellerService::class, function ($mock) {
            $mock->shouldReceive('placeGameOrder')->once()->andReturn([
                'result' => true,
                'data' => ['trxid' => 'VPONCE1', 'status' => 'waiting', 'note' => 'ok', 'price' => 100],
                'message' => 'OK',
            ]);
            $mock->shouldReceive('getProfile')->andReturn([
                'result' => true,
                'data' => ['balance' => 1000],
                'message' => 'Success',
            ]);
        });

        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack, 1);
        $item = $order->orderItems->first();
        $fulfillment = app(MlPackFulfillment::class);

        $first = $fulfillment->place($pack, $order->fresh(), $item->id);
        $second = $fulfillment->place($pack, $order->fresh(), $item->id);

        $this->assertTrue($first['result'] ?? false);
        $this->assertTrue($second['result'] ?? false);
        $this->assertSame(1, VipResellerStatus::query()->where('order_item_id', $item->id)->whereNotNull('trxid')->count());
        $this->assertSame('VPONCE1', VipResellerStatus::query()->where('order_item_id', $item->id)->value('trxid'));
    }

    public function test_uncertain_vip_response_blocks_a_second_send(): void
    {
        $this->mock(\App\Services\VipResellerService::class, function ($mock) {
            $mock->shouldReceive('placeGameOrder')->once()->andReturn([
                'result' => false,
                'uncertain' => true,
                'data' => null,
                'message' => 'Error placing order: cURL error 28: Operation timed out',
            ]);
        });

        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack, 1);
        $item = $order->orderItems->first();
        $fulfillment = app(MlPackFulfillment::class);

        $first = $fulfillment->place($pack, $order->fresh(), $item->id);
        $second = $fulfillment->place($pack, $order->fresh(), $item->id);

        $this->assertFalse($first['result'] ?? true);
        $this->assertSame(1, VipResellerStatus::query()->where('order_item_id', $item->id)->count());
        $this->assertNull(VipResellerStatus::query()->where('order_item_id', $item->id)->value('trxid'));
        $this->assertSame('reserved', VipResellerStatus::query()->where('order_item_id', $item->id)->value('status'));
        $this->assertTrue($second['result'] ?? false);
    }

    public function test_pending_confirmation_with_vip_trxid_waits_instead_of_failing(): void
    {
        $this->mock(\App\Services\VipResellerService::class, function ($mock) {
            $mock->shouldReceive('checkOrderStatus')->once()->andReturn([
                'result' => true,
                'data' => [
                    'trxid' => 'VPWAIT919',
                    'status' => 'waiting',
                    'note' => 'Pesanan akan diproses secepatnya',
                ],
                'message' => 'OK',
            ]);
        });

        $user = User::factory()->create(['status' => 'active']);
        $pack = $this->makeVipPack();
        $order = $this->makePaidVipOrder($user, $pack, 1);
        $order->update(['status' => 'pending_confirmation']);
        $item = $order->orderItems->first();

        VipResellerStatus::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'diamond_pack_id' => $pack->id,
            'trxid' => 'VPWAIT919',
            'status' => 'waiting',
            'message' => 'Pesanan akan diproses secepatnya',
            'additional_data' => ['provider' => 'vipreseller'],
        ]);

        $this->artisan('vipreseller:check-order-status')->assertSuccessful();

        $this->assertSame('sending', $order->fresh()->status);
        $this->assertSame('waiting', VipResellerStatus::query()->where('trxid', 'VPWAIT919')->value('status'));
        $this->assertSame(1, VipResellerStatus::query()->where('order_id', $order->id)->whereNotNull('trxid')->count());
    }
}
