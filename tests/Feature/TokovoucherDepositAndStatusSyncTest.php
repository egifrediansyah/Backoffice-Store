<?php

namespace Tests\Feature;

use App\Jobs\ProcessTokovoucherOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Jobs\SyncTokovoucherOrderStatusJob;
use App\Models\BotSession;
use App\Models\Product;
use App\Models\TokovoucherDeposit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TokovoucherService;
use App\Services\TokovoucherStatusSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TokovoucherDepositAndStatusSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.tokovoucher.base_url', 'https://api.tokovoucher.net');
        config()->set('services.tokovoucher.member_code', 'M-TEST-001');
        config()->set('services.tokovoucher.secret', 'test-secret');
        config()->set('services.tokovoucher.signature_default', 'test-default-sig');
        Cache::forget('tokovoucher_balance');
    }

    public function test_admin_can_view_deposit_page_with_live_balance(): void
    {
        Http::fake([
            'https://api.tokovoucher.net/member?*' => Http::response([
                'status' => 1,
                'data' => [
                    'saldo' => 125000,
                    'nama' => 'Toko Test',
                ],
            ], 200),
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->get('/admin/deposit')
            ->assertOk()
            ->assertSee('Rp 125.000')
            ->assertSee('Toko Test');
    }

    public function test_admin_can_create_qris_deposit_ticket_with_formatted_nominal(): void
    {
        Http::fake([
            'https://api.tokovoucher.net/v1/deposit*' => Http::response([
                'status' => 1,
                'rc' => 200,
                'message' => 'Success Create Topup',
                'data' => [
                    'status' => 'pending',
                    'metode' => 'QRIS',
                    'pay' => 'https://cdn.tokovoucher.net/qr/sample.png',
                    'pay_name' => 'TOKOVOUCHER ID',
                    'nominal' => 50000,
                    'total_transfer' => 50123,
                    'kode_unik' => 123,
                    'biaya_admin' => 0,
                    'created' => '2026-12-04 16:00:00',
                    'expired_at' => '2026-12-04 18:00:00',
                ],
            ], 200),
            'https://api.tokovoucher.net/member?*' => Http::response([
                'status' => 1,
                'data' => ['saldo' => 68771, 'nama' => 'MYSTRE'],
            ], 200),
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post('/admin/deposit', [
                'kode' => 'qris',
                'nominal' => '50.000',
            ])
            ->assertRedirect('/admin/deposit')
            ->assertSessionHas('success');

        $this->assertDatabaseHas('tokovoucher_deposits', [
            'kode' => 'qris',
            'metode' => 'QRIS',
            'nominal' => 50000,
            'kode_unik' => 123,
            'total_transfer' => 50123,
            'pay' => 'https://cdn.tokovoucher.net/qr/sample.png',
            'pay_name' => 'TOKOVOUCHER ID',
        ]);

        $this->actingAs($admin)
            ->get('/admin/deposit')
            ->assertOk()
            ->assertSee('https://cdn.tokovoucher.net/qr/sample.png')
            ->assertSee('Rp 50.123');
    }

    public function test_admin_can_create_deposit_with_custom_kode_and_bank_va(): void
    {
        Http::fake([
            'https://api.tokovoucher.net/v1/deposit*' => Http::response([
                'status' => 1,
                'rc' => 200,
                'message' => 'Success Create Topup',
                'data' => [
                    'status' => 'pending',
                    'metode' => 'VA MANDIRI',
                    'pay' => '88001234567890',
                    'pay_name' => 'PT TOKOVOUCHER',
                    'nominal' => 100000,
                    'total_transfer' => 102500,
                    'kode_unik' => 0,
                    'biaya_admin' => 2500,
                    'created' => '2026-12-04 16:00:00',
                    'expired_at' => '2026-12-04 20:00:00',
                ],
            ], 200),
            'https://api.tokovoucher.net/member?*' => Http::response([
                'status' => 1,
                'data' => ['saldo' => 68771],
            ], 200),
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post('/admin/deposit', [
                'kode' => 'custom',
                'custom_kode' => 'VA_MANDIRI',
                'nominal' => 100000,
            ])
            ->assertRedirect('/admin/deposit')
            ->assertSessionHas('success');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v1/deposit')
            && $request['kode'] === 'va_mandiri'
            && (int) $request['nominal'] === 100000);

        $deposit = TokovoucherDeposit::query()->first();
        $this->assertNotNull($deposit);
        $this->assertFalse($deposit->isQrUrl());
        $this->assertSame('88001234567890', $deposit->pay);
    }

    public function test_admin_sees_error_when_tokovoucher_deposit_fails(): void
    {
        Http::fake([
            'https://api.tokovoucher.net/v1/deposit*' => Http::response([
                'status' => 0,
                'rc' => 500,
                'error_msg' => 'Nominal minimal Rp 10.000',
            ], 200),
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->from('/admin/deposit')
            ->post('/admin/deposit', [
                'kode' => 'bca',
                'nominal' => 5000,
            ])
            ->assertRedirect('/admin/deposit')
            ->assertSessionHas('error', 'Nominal minimal Rp 10.000');

        $this->assertDatabaseCount('tokovoucher_deposits', 0);
    }

    public function test_admin_can_check_processing_order_status_and_sync_command_handles_failed(): void
    {
        Queue::fake();

        $product = Product::query()->create([
            'code' => 'MLAWP1',
            'provider_code' => 'MLAWP1',
            'name' => '1x Weekly Diamond Pass',
            'category' => 'membership',
            'cost_price' => 31314,
            'sell_price' => 32700,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $successTrx = Transaction::query()->create([
            'invoice_no' => 'INV-20261204-SYNC1',
            'customer_phone' => '628111111111',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '716976258',
            'server_id' => '8857',
            'nickname' => 'Vesper',
            'sell_price' => 32700,
            'cost_price' => 31314,
            'payment_fee' => 0,
            'net_profit' => 1386,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_PROCESSING,
            'supplier_trx_id' => 'T261204001',
            'paid_at' => now(),
        ]);

        $failedTrx = Transaction::query()->create([
            'invoice_no' => 'INV-20261204-SYNC2',
            'customer_phone' => '628222222222',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '12345678',
            'server_id' => '1234',
            'nickname' => 'Tester',
            'sell_price' => 32700,
            'cost_price' => 31314,
            'payment_fee' => 0,
            'net_profit' => 1386,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_PROCESSING,
            'supplier_trx_id' => 'T261204002',
            'paid_at' => now(),
        ]);

        Http::fake(function ($request) {
            if ($request['ref_id'] === 'INV-20261204-SYNC1') {
                return Http::response([
                    'status' => 'sukses',
                    'trx_id' => 'T261204001',
                    'sn' => 'SN-WDP-OK-99',
                    'price' => 31300,
                    'message' => 'Transaksi Sukses',
                ], 200);
            }

            return Http::response([
                'status' => 'gagal',
                'trx_id' => 'T261204002',
                'sn' => 'Tujuan tidak valid',
                'message' => 'Transaksi Gagal',
            ], 200);
        });

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post("/admin/transactions/{$successTrx->id}/check-status")
            ->assertRedirect()
            ->assertSessionHas('success');

        $successTrx->refresh();
        $this->assertSame(Transaction::ORDER_SUCCESS, $successTrx->order_status);
        $this->assertSame('SN-WDP-OK-99', $successTrx->serial_number);
        $this->assertSame(1400, $successTrx->net_profit);

        $this->artisan('tokovoucher:sync-order-status')
            ->assertExitCode(0);

        $failedTrx->refresh();
        $this->assertSame(Transaction::ORDER_FAILED, $failedTrx->order_status);
        $this->assertSame('Tujuan tidak valid', $failedTrx->fail_reason);

        Queue::assertPushed(SendWhatsappJob::class, 2);
    }

    public function test_sync_order_status_job_reschedules_when_pending_and_updates_when_done(): void
    {
        Queue::fake();

        $product = Product::query()->create([
            'code' => 'MLAWP1',
            'provider_code' => 'MLAWP1',
            'name' => '1x Weekly Diamond Pass',
            'category' => 'membership',
            'cost_price' => 31314,
            'sell_price' => 32700,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $trx = Transaction::query()->create([
            'invoice_no' => 'INV-20261204-JOB1',
            'customer_phone' => '628111111111',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '716976258',
            'server_id' => '8857',
            'nickname' => 'Vesper',
            'sell_price' => 32700,
            'cost_price' => 31314,
            'payment_fee' => 0,
            'net_profit' => 1386,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_PROCESSING,
            'supplier_trx_id' => 'T261204999',
            'paid_at' => now(),
        ]);

        Http::fakeSequence()
            ->push(['status' => 'pending', 'trx_id' => 'T261204999'], 200)
            ->push(['status' => 'sukses', 'trx_id' => 'T261204999', 'sn' => 'SN-JOB-OK', 'price' => 31314], 200);

        config()->set('queue.default', 'database');

        $job1 = new SyncTokovoucherOrderStatusJob($trx->id, 1);
        $job1->handle(app(TokovoucherStatusSyncService::class));

        Queue::assertPushed(SyncTokovoucherOrderStatusJob::class, fn ($job): bool => $job->transactionId === $trx->id && $job->attempt === 2);

        $job2 = new SyncTokovoucherOrderStatusJob($trx->id, 2);
        $job2->handle(app(TokovoucherStatusSyncService::class));

        $trx->refresh();
        $this->assertSame(Transaction::ORDER_SUCCESS, $trx->order_status);
        $this->assertSame('SN-JOB-OK', $trx->serial_number);
        Queue::assertPushed(SendWhatsappJob::class, 1);
    }

    public function test_admin_live_state_returns_counts_and_signatures(): void
    {
        $product = Product::query()->create([
            'code' => 'MLAWP1',
            'provider_code' => 'MLAWP1',
            'name' => '1x Weekly Diamond Pass',
            'category' => 'membership',
            'cost_price' => 31314,
            'sell_price' => 32700,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Transaction::query()->create([
            'invoice_no' => 'INV-20261204-LIVE1',
            'customer_phone' => '628111111111',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '716976258',
            'server_id' => '8857',
            'sell_price' => 32700,
            'cost_price' => 31314,
            'payment_fee' => 0,
            'net_profit' => 1386,
            'payment_status' => Transaction::PAY_UNPAID,
            'order_status' => Transaction::ORDER_PENDING,
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->getJson('/admin/live-state')
            ->assertOk()
            ->assertJsonStructure([
                'transactions_sig',
                'transactions_count',
                'chats_sig',
                'incoming_chat_max_id',
                'products_sig',
                'webhooks_sig',
                'deposits_sig',
                'unpaid_count',
                'processing_count',
                'failed_count',
                'paused_chats',
                'latest_trx',
                'latest_chat',
            ])
            ->assertJson([
                'transactions_count' => 1,
                'unpaid_count' => 1,
                'processing_count' => 0,
                'latest_trx' => [
                    'invoice_no' => 'INV-20261204-LIVE1',
                    'product_code' => 'MLAWP1',
                    'payment_status' => Transaction::PAY_UNPAID,
                    'order_status' => Transaction::ORDER_PENDING,
                ],
            ]);

        $this->actingAs($admin)
            ->get('/admin/transactions')
            ->assertOk()
            ->assertDontSee('live-toggle-btn', false)
            ->assertSee('id="live-toast"', false)
            ->assertSee('id="test-sound-chat"', false)
            ->assertSee('id="test-sound-trx"', false);
    }

    public function test_admin_can_send_failure_options_switch_to_global_and_mark_refund(): void
    {
        Queue::fake();

        $idProduct = Product::query()->create([
            'code' => 'MLAWP1',
            'provider_code' => 'MLAWP1',
            'name' => '1x Weekly Diamond Pass',
            'category' => 'membership',
            'region' => 'ID',
            'cost_price' => 31314,
            'sell_price' => 32700,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $globalProduct = Product::query()->create([
            'code' => 'MLBBGLOWDP',
            'provider_code' => 'MLBBGLOWDP',
            'name' => 'Weekly Diamond Pass',
            'category' => 'membership',
            'region' => 'GLOBAL',
            'cost_price' => 30467,
            'sell_price' => 31800,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $trx = Transaction::query()->create([
            'invoice_no' => 'INV-20261204-FAIL1',
            'customer_phone' => '6285817461238',
            'product_id' => $idProduct->id,
            'product_code' => $idProduct->code,
            'product_name' => $idProduct->name,
            'game_id' => '868120799',
            'server_id' => '12447',
            'nickname' => 'Nipp',
            'sell_price' => 32700,
            'cost_price' => 31314,
            'payment_fee' => 0,
            'net_profit' => 1386,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_FAILED,
            'fail_reason' => 'CROSS_BORDER_RESTRICTED',
            'paid_at' => now(),
        ]);

        $admin = User::factory()->create();

        // 1. Send Global / Refund options to WA (includes Global preview product name)
        $this->actingAs($admin)
            ->post("/admin/transactions/{$trx->id}/send-failure-options")
            ->assertRedirect()
            ->assertSessionHas('success');

        Queue::assertPushed(SendWhatsappJob::class, fn ($job): bool => $job->phone === '6285817461238'
            && str_contains($job->message, 'Weekly Diamond Pass (GLOBAL)')
            && str_contains($job->message, 'lanjut global')
            && str_contains($job->message, 'refund 100%'));

        // 2. Switch failed PAID order to Global SKU & re-process
        $this->actingAs($admin)
            ->post("/admin/transactions/{$trx->id}/switch-retry", [
                'product_id' => $globalProduct->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $trx->refresh();
        $this->assertSame($globalProduct->id, $trx->product_id);
        $this->assertSame('MLBBGLOWDP', $trx->product_code);
        $this->assertSame('INV-20261204-FAIL1-R1', $trx->supplier_ref_id);
        $this->assertNull($trx->supplier_trx_id);
        $this->assertSame(30467, $trx->cost_price);
        $this->assertSame(32700 - 30467, $trx->net_profit);
        $this->assertSame(Transaction::ORDER_PENDING, $trx->order_status);
        Queue::assertPushed(ProcessTokovoucherOrderJob::class, fn ($job): bool => $job->transactionId === $trx->id);

        // Verify syncTransaction polls using supplier_ref_id when set
        Http::fake([
            'https://api.tokovoucher.net/v1/transaksi/status*' => Http::response([
                'status' => 'sukses',
                'trx_id' => 'T261204-RETRY-OK',
                'sn' => 'SN-GLOBAL-OK',
                'price' => 30467,
            ], 200),
        ]);
        $trx->update(['order_status' => Transaction::ORDER_PROCESSING]);
        $syncRes = app(TokovoucherStatusSyncService::class)->syncTransaction($trx->fresh());
        $this->assertTrue($syncRes['ok']);
        $this->assertSame(Transaction::ORDER_SUCCESS, $trx->fresh()->order_status);
        $this->assertSame('SN-GLOBAL-OK', $trx->fresh()->serial_number);
        Http::assertSent(fn ($request): bool => $request['ref_id'] === 'INV-20261204-FAIL1-R1');

        // 3. Switching to a VN/overpriced SKU is blocked by loss protection guard and excluded from dropdown
        $vnExpensive = Product::query()->create([
            'code' => 'MLVNWDPX5',
            'provider_code' => 'MLVNWDPX5',
            'name' => 'Weekly Diamond Pass x5',
            'category' => 'membership',
            'region' => 'VN',
            'cost_price' => 163119,
            'sell_price' => 166400,
            'is_active' => true,
            'sort_order' => 3,
        ]);

        $this->actingAs($admin)
            ->get('/admin/transactions')
            ->assertOk()
            ->assertSee('MLBBGLOWDP')
            ->assertDontSee('MLVNWDPX5');

        $trx->update(['order_status' => Transaction::ORDER_FAILED]);
        $this->actingAs($admin)
            ->post("/admin/transactions/{$trx->id}/switch-retry", [
                'product_id' => $vnExpensive->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        // 4. Customer replying "1" in WA automatically switches failed order to MLBBGLOWDP and dispatches processing
        app(TokovoucherStatusSyncService::class)->dispatchFailureNotification($trx->fresh());
        $this->assertSame(BotSession::STATE_FAILED_ORDER_CHOICE, BotSession::query()->where('phone', '6285817461238')->firstOrFail()->state);

        $this->postJson('/api/webhooks/baileys', [
            'id' => 'CHOICE-1',
            'from' => '6285817461238',
            'message' => '1',
        ])->assertOk();

        $trx->refresh();
        $this->assertSame('MLBBGLOWDP', $trx->product_code);
        $this->assertSame(Transaction::ORDER_PENDING, $trx->order_status);
        $this->assertSame(BotSession::STATE_IDLE, BotSession::query()->where('phone', '6285817461238')->firstOrFail()->state);

        // 5. Customer replying "2" when failed asks for e-wallet/bank account first (without pausing bot)
        $trx->update(['order_status' => Transaction::ORDER_FAILED, 'fail_reason' => 'CROSS_BORDER_RESTRICTED']);
        app(TokovoucherStatusSyncService::class)->dispatchFailureNotification($trx->fresh());

        $this->postJson('/api/webhooks/baileys', [
            'id' => 'CHOICE-2',
            'from' => '6285817461238',
            'message' => '2',
        ])->assertOk();

        $session = BotSession::query()->where('phone', '6285817461238')->firstOrFail();
        $this->assertFalse($session->is_bot_paused);
        $this->assertSame(BotSession::STATE_AWAITING_REFUND_ACCOUNT, $session->state);

        // Customer then provides e-wallet account -> captured in fail_reason and session returns to IDLE
        $this->postJson('/api/webhooks/baileys', [
            'id' => 'CHOICE-2-ACC',
            'from' => '6285817461238',
            'message' => 'DANA 085817461238 a.n Nipp',
        ])->assertOk();

        $this->assertSame(BotSession::STATE_IDLE, $session->fresh()->state);
        $this->assertStringContainsString('DANA 085817461238', (string) $trx->fresh()->fail_reason);

        // Replying "refund" directly in FAILED_ORDER_CHOICE is handled by failed-order choice (not hijacked by admin intent)
        $trx->update(['order_status' => Transaction::ORDER_FAILED, 'fail_reason' => 'CROSS_BORDER_RESTRICTED']);
        app(TokovoucherStatusSyncService::class)->dispatchFailureNotification($trx->fresh());
        $this->postJson('/api/webhooks/baileys', [
            'id' => 'CHOICE-REFUND-WORD',
            'from' => '6285817461238',
            'message' => 'refund',
        ])->assertOk();
        $this->assertSame(BotSession::STATE_AWAITING_REFUND_ACCOUNT, $session->fresh()->state);

        // When admin replies manually via HP/WA Web (Baileys fromMe manual reply), bot pauses automatically
        $this->postJson('/api/webhooks/baileys', [
            'id' => 'ADMIN-WA-MANUAL-1',
            'from' => '6285817461238',
            'message' => 'Oke kak, proses refund ya',
            'fromMe' => true,
            'isManualAdminReply' => true,
        ])->assertOk()->assertJson(['manual_admin_reply' => true, 'bot_resumed' => false]);

        $this->assertTrue($session->fresh()->is_bot_paused);

        // When admin sends #selesai from HP/WA Web, bot resumes automatically
        $this->postJson('/api/webhooks/baileys', [
            'id' => 'ADMIN-WA-RESUME-1',
            'from' => '6285817461238',
            'message' => 'Sudah dikirim ya kak #selesai',
            'fromMe' => true,
            'isManualAdminReply' => true,
        ])->assertOk()->assertJson(['manual_admin_reply' => true, 'bot_resumed' => true]);

        $this->assertFalse($session->fresh()->is_bot_paused);

        // 6. Refund action marks REFUNDED and notifies buyer
        $this->actingAs($admin)
            ->post("/admin/transactions/{$trx->id}/refund")
            ->assertRedirect()
            ->assertSessionHas('success');

        $trx->refresh();
        $this->assertSame(Transaction::PAY_REFUNDED, $trx->payment_status);
        $this->assertSame(0, $trx->net_profit);
        Queue::assertPushed(SendWhatsappJob::class, fn ($job): bool => $job->phone === '6285817461238'
            && str_contains($job->message, 'REFUND DIPROSES'));
    }

    public function test_multi_quantity_transaction_dispatches_and_aggregates_unit_callbacks(): void
    {
        Queue::fake();

        $product = Product::query()->create([
            'code' => 'MLAWP1',
            'provider_code' => 'MLAWP1',
            'name' => 'Weekly Diamond Pass',
            'category' => 'membership',
            'cost_price' => 30000,
            'sell_price' => 32000,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $trx = Transaction::query()->create([
            'invoice_no' => 'INV-20261204-QTY2',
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

        Http::fake([
            'https://api.tokovoucher.net/v1/transaksi*' => function ($request) {
                if ($request['ref_id'] === 'INV-20261204-QTY2-U1') {
                    return Http::response([
                        'status' => 'sukses',
                        'trx_id' => 'TV-U1',
                        'sn' => 'SN-U1',
                        'price' => 30000,
                    ], 200);
                }

                return Http::response([
                    'status' => 'pending',
                    'trx_id' => 'TV-U2',
                    'price' => 30000,
                    'sn' => '',
                ], 200);
            },
        ]);

        $job = new ProcessTokovoucherOrderJob($trx->id);
        $job->handle(app(TokovoucherService::class), app(TokovoucherStatusSyncService::class));

        $trx->refresh();
        $this->assertSame(Transaction::ORDER_PROCESSING, $trx->order_status);
        $this->assertSame(Transaction::ORDER_SUCCESS, $trx->unit_results['1']['status']);
        $this->assertSame(Transaction::ORDER_PROCESSING, $trx->unit_results['2']['status']);
        Queue::assertNotPushed(SendWhatsappJob::class);

        // Callback for unit 2 arrives -> entire 2x transaction becomes SUCCESS and notifies buyer once
        $tvSign = md5('M-TEST-001:test-secret:INV-20261204-QTY2-U2');
        $this->withHeaders(['X-TokoVoucher-Authorization' => $tvSign])
            ->postJson('/api/webhooks/tokovoucher', [
                'ref_id' => 'INV-20261204-QTY2-U2',
                'trx_id' => 'TV-U2',
                'status' => 'sukses',
                'sn' => 'SN-U2',
                'price' => 29900,
            ])->assertOk();

        $trx->refresh();
        $this->assertSame(Transaction::ORDER_SUCCESS, $trx->order_status);
        $this->assertSame('SN-U1 | SN-U2', $trx->serial_number);
        $this->assertSame(59900, $trx->cost_price);
        $this->assertSame(4100, $trx->net_profit);
        Queue::assertPushed(SendWhatsappJob::class, 1);
    }

    public function test_failed_first_topup_offers_regular_diamond_instead_of_global(): void
    {
        Queue::fake();

        $ftProduct = Product::query()->create([
            'code' => 'MLFT100',
            'provider_code' => 'MLFT100',
            'name' => '[First Top Up] - 100 (50+50) Diamonds',
            'category' => 'first_topup',
            'region' => 'ID',
            'cost_price' => 16449,
            'sell_price' => 17800,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Product::query()->create([
            'code' => 'MLBB59',
            'provider_code' => 'MLBB59',
            'name' => '59 Diamonds (53 + 6 Bonus)',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 17361,
            'sell_price' => 18700,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        Product::query()->create([
            'code' => 'MLBBGLO86',
            'provider_code' => 'MLBBGLO86',
            'name' => '86 Diamonds',
            'category' => 'diamond',
            'region' => 'GLOBAL',
            'cost_price' => 15000,
            'sell_price' => 17000,
            'is_active' => true,
            'sort_order' => 3,
        ]);

        $trx = Transaction::query()->create([
            'invoice_no' => 'INV-20261204-FTFAIL1',
            'customer_phone' => '628555111222',
            'product_id' => $ftProduct->id,
            'product_code' => 'MLFT100',
            'product_name' => $ftProduct->name,
            'game_id' => '12345678',
            'server_id' => '2021',
            'nickname' => 'UsedFT',
            'sell_price' => 17800,
            'cost_price' => 16449,
            'payment_fee' => 0,
            'net_profit' => 1351,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_FAILED,
            'fail_reason' => 'DOUBLE_DIAMOND_LIMIT',
            'paid_at' => now(),
        ]);

        app(TokovoucherStatusSyncService::class)->dispatchFailureNotification($trx);

        Queue::assertPushed(SendWhatsappJob::class, fn ($job): bool => $job->phone === '628555111222'
            && str_contains($job->message, '59 Diamonds')
            && str_contains($job->message, 'kuota First Top Up')
            && ! str_contains($job->message, 'lanjut global'));

        $this->postJson('/api/webhooks/baileys', [
            'id' => 'FT-SWITCH-1',
            'from' => '628555111222',
            'message' => '1',
        ])->assertOk();

        $trx->refresh();
        $this->assertSame('MLBB59', $trx->product_code);
        $this->assertSame(Transaction::ORDER_PENDING, $trx->order_status);
        Queue::assertPushed(ProcessTokovoucherOrderJob::class, fn ($job): bool => $job->transactionId === $trx->id);
    }
}
