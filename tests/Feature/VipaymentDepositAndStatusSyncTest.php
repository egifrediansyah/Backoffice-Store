<?php

namespace Tests\Feature;

use App\Jobs\ProcessVipaymentOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Jobs\SyncVipaymentOrderStatusJob;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\VipaymentService;
use App\Services\VipaymentStatusSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class VipaymentDepositAndStatusSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.vipayment.base_url', 'https://vip-reseller.co.id/api');
        config()->set('services.vipayment.api_id', 'VIP-TEST-001');
        config()->set('services.vipayment.api_key', 'test-vip-key');
        config()->set('services.vipayment.webhook_allowed_ips', []);
        Cache::forget('vipayment_balance');
    }

    public function test_admin_can_view_vipayment_balance_and_account_info(): void
    {
        Http::fake([
            'https://vip-reseller.co.id/api/profile' => Http::response([
                'result' => true,
                'data' => [
                    'full_name' => 'Owner Mystre',
                    'username' => 'mystre_vip',
                    'balance' => 350000,
                    'point' => 250,
                    'level' => 'Premium',
                ],
                'message' => 'Successfully got your account details.',
            ], 200),
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->get('/admin/deposit')
            ->assertOk()
            ->assertSee('Rp 350.000')
            ->assertSee('Owner Mystre')
            ->assertSee('mystre_vip')
            ->assertSee('Premium');

        $token = $admin->createToken('test')->plainTextToken;
        $this->withToken($token)
            ->getJson('/api/v1/backoffice/deposit')
            ->assertOk()
            ->assertJsonPath('balance.balance', 350000)
            ->assertJsonPath('supports_api_deposit', false);
    }

    public function test_admin_can_check_processing_order_status_and_sync_command_handles_failed(): void
    {
        Queue::fake();

        $product = Product::query()->create([
            'code' => 'MLWDP',
            'provider_code' => 'MLWDP-S1',
            'service_type' => 'game',
            'name' => '1x Weekly Diamond Pass',
            'category' => 'membership',
            'cost_price' => 31000,
            'sell_price' => 32700,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $successTrx = Transaction::query()->create([
            'invoice_no' => 'INV-20261208-SYNC1',
            'customer_phone' => '628111111111',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '716976258',
            'server_id' => '8857',
            'nickname' => 'Vesper',
            'sell_price' => 32700,
            'cost_price' => 31000,
            'payment_fee' => 0,
            'net_profit' => 1700,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_PROCESSING,
            'supplier_trx_id' => 'VP261208001',
            'supplier_provider' => 'vipayment',
            'paid_at' => now(),
        ]);

        $failedTrx = Transaction::query()->create([
            'invoice_no' => 'INV-20261208-SYNC2',
            'customer_phone' => '628222222222',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '12345678',
            'server_id' => '1234',
            'nickname' => 'Tester',
            'sell_price' => 32700,
            'cost_price' => 31000,
            'payment_fee' => 0,
            'net_profit' => 1700,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_PROCESSING,
            'supplier_trx_id' => 'VP261208002',
            'supplier_provider' => 'vipayment',
            'paid_at' => now(),
        ]);

        Http::fake(function ($request) {
            if (($request['trxid'] ?? '') === 'VP261208001') {
                return Http::response([
                    'result' => true,
                    'data' => [['trxid' => 'VP261208001', 'status' => 'success', 'note' => 'SN-WDP-VIP-99', 'price' => 30900]],
                ], 200);
            }

            return Http::response([
                'result' => true,
                'data' => [['trxid' => 'VP261208002', 'status' => 'error', 'note' => 'Zone tujuan salah.', 'price' => 31000]],
            ], 200);
        });

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post("/admin/transactions/{$successTrx->id}/check-status")
            ->assertRedirect()
            ->assertSessionHas('success');

        $successTrx->refresh();
        $this->assertSame(Transaction::ORDER_SUCCESS, $successTrx->order_status);
        $this->assertSame('SN-WDP-VIP-99', $successTrx->serial_number);
        $this->assertSame(1800, $successTrx->net_profit);

        $this->artisan('vipayment:sync-order-status')->assertExitCode(0);

        $failedTrx->refresh();
        $this->assertSame(Transaction::ORDER_FAILED, $failedTrx->order_status);
        $this->assertSame('Zone tujuan salah.', $failedTrx->fail_reason);

        Queue::assertPushed(SendWhatsappJob::class, 2);
        Queue::assertPushed(SendWhatsappJob::class, function (SendWhatsappJob $job) use ($failedTrx): bool {
            if ($job->phone !== $failedTrx->customer_phone) {
                return false;
            }

            $this->assertStringStartsWith('⚠️ *PESANAN MEMERLUKAN TINDAKAN*', $job->message);
            $this->assertStringContainsString("Invoice : {$failedTrx->invoice_no}\nNickname : Tester\nUser ID : 12345678 (1234)", $job->message);
            $this->assertStringContainsString('Total Bayar : *Rp32.700*', $job->message);
            $this->assertStringContainsString('2️⃣ *Refund 100%*', $job->message);
            $this->assertStringContainsString('Balas *2* untuk melanjutkan.', $job->message);
            $this->assertStringNotContainsString('1️⃣', $job->message);

            return true;
        });
    }

    public function test_sync_order_status_job_reschedules_when_pending_and_updates_when_done(): void
    {
        Queue::fake();

        $product = Product::query()->create([
            'code' => 'MLWDP',
            'provider_code' => 'MLWDP-S1',
            'service_type' => 'game',
            'name' => '1x Weekly Diamond Pass',
            'category' => 'membership',
            'cost_price' => 31000,
            'sell_price' => 32700,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $trx = Transaction::query()->create([
            'invoice_no' => 'INV-20261208-JOB1',
            'customer_phone' => '628111111111',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '716976258',
            'server_id' => '8857',
            'nickname' => 'Vesper',
            'sell_price' => 32700,
            'cost_price' => 31000,
            'payment_fee' => 0,
            'net_profit' => 1700,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_PROCESSING,
            'supplier_trx_id' => 'VP261208999',
            'supplier_provider' => 'vipayment',
            'paid_at' => now(),
        ]);

        Http::fakeSequence()
            ->push(['result' => true, 'data' => [['trxid' => 'VP261208999', 'status' => 'processing']]], 200)
            ->push(['result' => true, 'data' => [['trxid' => 'VP261208999', 'status' => 'success', 'note' => 'SN-JOB-OK', 'price' => 31000]]], 200);

        config()->set('queue.default', 'database');

        $job1 = new SyncVipaymentOrderStatusJob($trx->id, 1);
        $job1->handle(app(VipaymentStatusSyncService::class));

        Queue::assertPushed(SyncVipaymentOrderStatusJob::class, fn ($job): bool => $job->transactionId === $trx->id && $job->attempt === 2);

        $job2 = new SyncVipaymentOrderStatusJob($trx->id, 2);
        $job2->handle(app(VipaymentStatusSyncService::class));

        $trx->refresh();
        $this->assertSame(Transaction::ORDER_SUCCESS, $trx->order_status);
        $this->assertSame('SN-JOB-OK', $trx->serial_number);
        Queue::assertPushed(SendWhatsappJob::class, 1);
    }

    public function test_multi_quantity_and_vipayment_callbacks_with_ip_and_duplicate_guards(): void
    {
        Queue::fake();

        $product = Product::query()->create([
            'code' => 'MLWDP',
            'provider_code' => 'MLWDP-S1',
            'service_type' => 'game',
            'name' => 'Weekly Diamond Pass',
            'category' => 'membership',
            'cost_price' => 30000,
            'sell_price' => 32000,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $trx = Transaction::query()->create([
            'invoice_no' => 'INV-20261208-QTY2',
            'customer_phone' => '628123123123',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => '2x Weekly Diamond Pass',
            'quantity' => 2,
            'game_id' => '12345678',
            'server_id' => '2021',
            'nickname' => 'DuoBuyer',
            'sell_price' => 64000,
            'cost_price' => 60000,
            'payment_fee' => 0,
            'net_profit' => 4000,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_PENDING,
            'paid_at' => now(),
        ]);

        Http::fakeSequence()
            ->push(['result' => true, 'data' => ['trxid' => 'VP-U1', 'status' => 'success', 'note' => 'SN-U1', 'price' => 30000]], 200)
            ->push(['result' => true, 'data' => ['trxid' => 'VP-U2', 'status' => 'waiting', 'note' => '', 'price' => 30000]], 200);

        $job = new ProcessVipaymentOrderJob($trx->id);
        $job->handle(app(VipaymentService::class), app(VipaymentStatusSyncService::class));

        $trx->refresh();
        $this->assertSame(Transaction::ORDER_PROCESSING, $trx->order_status);
        $this->assertSame(Transaction::ORDER_SUCCESS, $trx->unit_results['1']['status']);
        $this->assertSame(Transaction::ORDER_PROCESSING, $trx->unit_results['2']['status']);
        Queue::assertNotPushed(SendWhatsappJob::class);

        $vipSign = md5('VIP-TEST-001'.'test-vip-key');

        config()->set('services.vipayment.webhook_allowed_ips', ['178.248.73.218']);
        $this->withHeaders(['X-Client-Signature' => $vipSign])
            ->postJson('/api/webhooks/vipayment', [
                'data' => ['trxid' => 'VP-U2', 'status' => 'success', 'note' => 'SN-U2', 'price' => 29900],
            ])->assertStatus(403);

        $this->withHeaders(['X-Client-Signature' => $vipSign])
            ->withServerVariables(['REMOTE_ADDR' => '178.248.73.218'])
            ->postJson('/api/webhooks/vipayment', [
                'data' => ['trxid' => 'VP-U2', 'status' => 'success', 'note' => 'SN-U2', 'price' => 29900],
            ])->assertOk();

        $trx->refresh();
        $this->assertSame(Transaction::ORDER_SUCCESS, $trx->order_status);
        $this->assertSame('SN-U1 | SN-U2', $trx->serial_number);
        $this->assertSame(59900, $trx->cost_price);
        $this->assertSame(4100, $trx->net_profit);
        Queue::assertPushed(SendWhatsappJob::class, 1);

        // Duplicate callback does NOT trigger a second receipt
        $this->withHeaders(['X-Client-Signature' => $vipSign])
            ->withServerVariables(['REMOTE_ADDR' => '178.248.73.218'])
            ->postJson('/api/webhooks/vipayment', [
                'data' => ['trxid' => 'VP-U2', 'status' => 'success', 'note' => 'SN-U2', 'price' => 29900],
            ])->assertOk();

        Queue::assertPushed(SendWhatsappJob::class, 1);
    }

    public function test_prepaid_order_and_switch_to_global_and_refund_flows(): void
    {
        Queue::fake();

        $prepaid = Product::query()->create([
            'code' => 'PLN20',
            'provider_code' => 'PLN20',
            'service_type' => 'prepaid',
            'operator_name' => 'PLN',
            'name' => 'Token PLN 20.000',
            'category' => 'ppob_ewallet',
            'cost_price' => 20300,
            'sell_price' => 22300,
            'is_active' => true,
            'show_in_bot' => false,
            'sort_order' => 1,
        ]);

        $prepaidTrx = Transaction::query()->create([
            'invoice_no' => 'INV-20261208-PLN1',
            'customer_phone' => '628111111111',
            'product_id' => $prepaid->id,
            'product_code' => $prepaid->code,
            'product_name' => $prepaid->name,
            'game_id' => '3335211111133',
            'server_id' => '',
            'sell_price' => 22300,
            'cost_price' => 20300,
            'payment_fee' => 0,
            'net_profit' => 2000,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_PENDING,
            'paid_at' => now(),
        ]);

        Http::fake([
            'https://vip-reseller.co.id/api/prepaid' => Http::response([
                'result' => true,
                'data' => ['trxid' => 'VP-PLN-1', 'status' => 'waiting', 'price' => 20300],
            ], 200),
        ]);

        (new ProcessVipaymentOrderJob($prepaidTrx->id))->handle(app(VipaymentService::class), app(VipaymentStatusSyncService::class));

        Http::assertSent(fn ($req): bool => str_ends_with($req->url(), '/prepaid')
            && $req['type'] === 'order'
            && $req['service'] === 'PLN20'
            && $req['data_no'] === '3335211111133');

        $vipSign = md5('VIP-TEST-001'.'test-vip-key');
        $this->withHeaders(['X-Client-Signature' => $vipSign])
            ->postJson('/api/webhooks/vipayment', [
                'result' => true,
                'data' => [['trxid' => 'VP-PLN-1', 'status' => 'success', 'note' => '1234-5678-9012-3456', 'price' => 20300]],
            ])->assertOk();

        $this->assertSame(Transaction::ORDER_SUCCESS, $prepaidTrx->fresh()->order_status);
        $this->assertSame('1234-5678-9012-3456', $prepaidTrx->fresh()->serial_number);

        // Refund guard: callback arriving for a REFUNDED transaction must not flip it to SUCCESS
        $refundedTrx = Transaction::query()->create([
            'invoice_no' => 'INV-20261208-REF1',
            'customer_phone' => '628999111222',
            'product_id' => $prepaid->id,
            'product_code' => $prepaid->code,
            'product_name' => $prepaid->name,
            'game_id' => '3335211111133',
            'server_id' => '',
            'sell_price' => 22300,
            'cost_price' => 20300,
            'payment_fee' => 0,
            'net_profit' => 0,
            'payment_status' => Transaction::PAY_REFUNDED,
            'order_status' => Transaction::ORDER_FAILED,
            'supplier_trx_id' => 'VP-REF-1',
            'supplier_provider' => 'vipayment',
        ]);

        $this->withHeaders(['X-Client-Signature' => $vipSign])
            ->postJson('/api/webhooks/vipayment', [
                'data' => ['trxid' => 'VP-REF-1', 'status' => 'success', 'note' => 'LATE-SN', 'price' => 20300],
            ])->assertOk();

        $this->assertSame(Transaction::PAY_REFUNDED, $refundedTrx->fresh()->payment_status);
        $this->assertSame(Transaction::ORDER_FAILED, $refundedTrx->fresh()->order_status);
    }
}
