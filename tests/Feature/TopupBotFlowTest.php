<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsappJob;
use App\Models\BotSession;
use App\Models\ChatLog;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TopupBotFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.name', 'MYSTRÉ Store');
        config()->set('services.whatsapp.driver', 'starsender');
        config()->set('services.payment.driver', 'tripay');
        config()->set('services.payment.manual_unique_code', false);
        config()->set('services.starsender.base_url', 'https://api.starsender.online');
        config()->set('services.starsender.api_key', 'test-ss-key');
        config()->set('services.starsender.bot_phone', '628999999999');

        config()->set('services.tripay.base_url', 'https://tripay.co.id/api-sandbox');
        config()->set('services.tripay.api_key', 'test-tripay-key');
        config()->set('services.tripay.private_key', 'test-tripay-private');
        config()->set('services.tripay.merchant_code', 'T12345');

        config()->set('services.vipayment.base_url', 'https://vip-reseller.co.id/api');
        config()->set('services.vipayment.api_id', 'VIP-TEST-001');
        config()->set('services.vipayment.api_key', 'test-vip-key');
        config()->set('services.vipayment.price_tier', 'basic');
        config()->set('services.vipayment.webhook_allowed_ips', []);
        config()->set('services.vipayment.check_nickname', true);
        config()->set('services.vipayment.use_region_api', false);
        config()->set('services.vipayment.check_region', false);
        config()->set('services.gemini.enabled', false);

        Product::query()->create([
            'code' => 'WDP',
            'provider_code' => 'MLBB-WDP',
            'name' => 'Weekly Diamond Pass',
            'category' => 'membership',
            'cost_price' => 25500,
            'sell_price' => 27500,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    public function test_payment_information_reply_shows_qris_steps_and_duplicate_payment_warning(): void
    {
        Queue::fake([SendWhatsappJob::class]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'payment-info',
            'from' => '081234567890',
            'message' => 'metode pembayaran',
            'pushName' => 'Pembeli',
        ])->assertOk();

        Queue::assertPushed(SendWhatsappJob::class, function (SendWhatsappJob $job): bool {
            $message = $job->message;

            return str_starts_with($message, '💳 *METODE PEMBAYARAN*')
                && str_contains($message, '📌 *CARA PEMBAYARAN*')
                && str_contains($message, '③ Masukkan nominal sesuai tagihan, termasuk kode unik.')
                && str_contains($message, '• Jika pembayaran belum terverifikasi, jangan melakukan pembayaran ulang.')
                && str_ends_with($message, 'Ketik *menu* untuk mulai memilih paket top up favoritmu. 💎');
        });
    }

    public function test_guided_whatsapp_order_to_vipayment_completion_flow(): void
    {
        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true, 'data' => ['id' => 'msg-out-1']], 200),
            'https://tripay.co.id/api-sandbox/transaction/create' => Http::response([
                'success' => true,
                'data' => [
                    'reference' => 'DEV-T12345-999',
                    'qr_url' => 'https://tripay.co.id/qr/DEV-T12345-999.png',
                    'checkout_url' => 'https://tripay.co.id/checkout/DEV-T12345-999',
                    'expired_time' => now()->addMinutes(15)->timestamp,
                    'total_fee' => 500,
                ],
            ], 200),
            'https://vip-reseller.co.id/api/game-feature' => function ($request) {
                $type = $request['type'] ?? '';
                if ($type === 'get-nickname') {
                    return Http::response([
                        'result' => true,
                        'data' => 'ProPlayerML',
                        'message' => 'Success.',
                    ], 200);
                }

                if ($type === 'service-stock') {
                    return Http::response([
                        'result' => true,
                        'data' => ['code' => 'MLBB-WDP', 'status' => 'available'],
                    ], 200);
                }

                return Http::response([
                    'result' => true,
                    'data' => [
                        'trxid' => 'VP-888111',
                        'data' => '12345678',
                        'zone' => '2021',
                        'service' => 'Weekly Diamond Pass',
                        'status' => 'waiting',
                        'note' => '',
                        'balance' => 100000,
                        'price' => 25500,
                    ],
                    'message' => 'Pesanan berhasil, pesanan akan diproses.',
                ], 200);
            },
        ]);

        // 1. User says "menu" -> bot asks User ID & Server ID first before showing pricelist
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'in-1',
            'from' => '081234567890',
            'message' => 'menu',
            'pushName' => 'Egi',
        ])->assertOk();

        $session = BotSession::query()->where('phone', '6281234567890')->firstOrFail();
        $this->assertSame(BotSession::STATE_AWAITING_CHECK_ID, $session->state);

        // 2. User sends MLBB ID & Server -> bot verifies nickname & shows pricelist
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'in-2',
            'from' => '6281234567890',
            'message' => '12345678(2021)',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(BotSession::STATE_SELECT_PRODUCT, $session->state);
        $this->assertSame('12345678', $session->context['verified_account']['game_id']);
        $this->assertSame('2021', $session->context['verified_account']['server_id']);
        $this->assertSame('ProPlayerML', $session->context['verified_account']['nickname']);

        // 3. User chooses product "WDP" -> skips asking ID again and goes straight to confirmation
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'in-3',
            'from' => '6281234567890',
            'message' => 'WDP',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(BotSession::STATE_CONFIRM_ORDER, $session->state);
        $this->assertSame('12345678', $session->context['game_id']);
        $this->assertSame('2021', $session->context['server_id']);
        $this->assertSame('ProPlayerML', $session->context['nickname']);

        $confirmation = ChatLog::query()->where('phone', $session->phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString("👤 *Informasi Akun*\nNickname : ProPlayerML\nUser ID : 12345678 (2021)", $confirmation);
        $this->assertStringContainsString("🛒 *Detail Pesanan*\nItem : Weekly Diamond Pass\nTotal Bayar : *Rp27.500*", $confirmation);
        $this->assertStringContainsString('✅ Balas *YA* untuk bayar via QRIS.', $confirmation);
        $this->assertStringContainsString('• *tidak / ganti paket* — Pilih ulang paket', $confirmation);
        $this->assertStringEndsWith('*MYSTRÉ Store* — _Your Gaming Partner_', $confirmation);

        // 4. User confirms with "YA"
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'in-4',
            'from' => '6281234567890',
            'message' => 'YA',
        ])->assertOk();

        $trx = Transaction::query()->firstOrFail();
        $this->assertSame('UNPAID', $trx->payment_status);
        $this->assertSame('PENDING', $trx->order_status);
        $this->assertSame('DEV-T12345-999', $trx->tripay_reference);
        $this->assertSame(BotSession::STATE_IDLE, $session->fresh()->state);

        // 5. Tripay callback with invalid signature returns 403
        $tripayPayload = json_encode([
            'merchant_ref' => $trx->invoice_no,
            'reference' => 'DEV-T12345-999',
            'status' => 'PAID',
            'total_fee' => 500,
        ]);

        $this->call('POST', '/api/webhooks/tripay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CALLBACK_EVENT' => 'payment_status',
            'HTTP_X_CALLBACK_SIGNATURE' => 'wrong-signature',
        ], $tripayPayload)->assertStatus(403);

        // 6. Valid Tripay callback triggers VIPayment order once
        $validSig = hash_hmac('sha256', $tripayPayload, 'test-tripay-private');
        $this->call('POST', '/api/webhooks/tripay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CALLBACK_EVENT' => 'payment_status',
            'HTTP_X_CALLBACK_SIGNATURE' => $validSig,
        ], $tripayPayload)->assertOk();

        $trx->refresh();
        $this->assertSame('PAID', $trx->payment_status);
        $this->assertSame('PROCESSING', $trx->order_status);
        $this->assertSame('VP-888111', $trx->supplier_trx_id);
        $this->assertSame(1500, $trx->net_profit); // 27500 - 25500 - 500

        // 7. Invalid VIPayment callback signature returns 403
        $this->withHeaders(['X-Client-Signature' => 'wrong-signature'])
            ->postJson('/api/webhooks/vipayment', [
                'data' => [
                    'trxid' => 'VP-888111',
                    'status' => 'success',
                    'note' => 'SN-MLBB-777',
                ],
            ])->assertStatus(403);

        // 8. Valid VIPayment callback marks order SUCCESS
        $vipSign = md5('VIP-TEST-001'.'test-vip-key');
        $this->withHeaders(['X-Client-Signature' => $vipSign])
            ->postJson('/api/webhooks/vipayment', [
                'data' => [
                    'trxid' => 'VP-888111',
                    'status' => 'success',
                    'note' => 'SN-MLBB-777',
                    'price' => 25500,
                ],
            ])->assertOk();

        $trx->refresh();
        $this->assertSame('SUCCESS', $trx->order_status);
        $this->assertSame('SN-MLBB-777', $trx->serial_number);
        $this->assertGreaterThanOrEqual(4, ChatLog::query()->where('phone', '6281234567890')->where('direction', 'OUT')->count());
    }

    public function test_fast_track_command_and_admin_pause(): void
    {
        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
        ]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'fast-1',
            'from' => '628111222333',
            'message' => 'ML 87654321 5001 WDP',
        ])->assertOk();

        $session = BotSession::query()->where('phone', '628111222333')->firstOrFail();
        $this->assertSame(BotSession::STATE_CONFIRM_ORDER, $session->state);
        $this->assertSame('87654321', $session->context['game_id']);
        $this->assertSame('5001', $session->context['server_id']);

        // User asks for CS/admin -> bot replies without internal panel text and stays active until admin actually replies
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'fast-2',
            'from' => '628111222333',
            'message' => 'admin',
        ])->assertOk();

        $adminReplyMsg = ChatLog::query()->where('phone', '628111222333')->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringNotContainsString('panel Live Inbox', $adminReplyMsg);
        $this->assertFalse($session->fresh()->is_bot_paused);

        // User sends "terimakasih" while waiting for admin -> bot can still reply politely
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'fast-2b',
            'from' => '628111222333',
            'message' => 'terimakasih',
        ])->assertOk();

        // Admin sends a manual reply from Live Inbox -> now bot pauses automatically
        $adminUser = User::factory()->create();
        $this->actingAs($adminUser)
            ->post('/admin/inbox/628111222333/reply', ['message' => 'Halo kak, saya admin bantu ya'])
            ->assertRedirect();

        $this->assertTrue($session->fresh()->is_bot_paused);

        $outCountBefore = ChatLog::query()->where('phone', '628111222333')->where('direction', 'OUT')->count();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'fast-3',
            'from' => '628111222333',
            'message' => 'halo min mau tanya',
        ])->assertOk();

        $outCountAfter = ChatLog::query()->where('phone', '628111222333')->where('direction', 'OUT')->count();
        $this->assertSame($outCountBefore, $outCountAfter);
    }

    public function test_admin_backoffice_routes_and_inbox_reply(): void
    {
        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
        ]);

        $this->get('/admin')->assertRedirect('/login');

        $admin = User::factory()->create();
        BotSession::query()->create(['phone' => '628555666777', 'state' => BotSession::STATE_IDLE]);

        $this->actingAs($admin)->get('/admin')->assertOk();
        $this->actingAs($admin)->get('/admin/transactions')->assertOk();
        $this->actingAs($admin)->get('/admin/transactions?tab=needs_action')->assertOk();
        $this->actingAs($admin)->get('/admin/products')->assertOk();
        $this->actingAs($admin)->get('/admin/products?region=ID&category=diamond&status=active')->assertOk();
        $this->actingAs($admin)->get('/admin/webhooks')->assertOk();
        $this->actingAs($admin)->get('/admin/webhooks?source=gopay_merchant')->assertOk();
        $this->actingAs($admin)->get('/admin/inbox')->assertOk();

        $this->actingAs($admin)
            ->post('/admin/inbox/628555666777/reply', ['message' => 'Halo kak, ada yang bisa dibantu?'])
            ->assertRedirect();

        $this->assertDatabaseHas('chat_logs', [
            'phone' => '628555666777',
            'direction' => 'OUT',
            'sender_type' => 'ADMIN',
            'message' => 'Halo kak, ada yang bisa dibantu?',
        ]);
    }

    public function test_whatsapp_category_shortcuts_follow_visible_products_for_the_account_region(): void
    {
        Http::fake(['https://api.starsender.online/api/send' => Http::response(['status' => true])]);

        Product::query()->where('code', 'WDP')->update(['show_in_bot' => false]);
        $product = Product::query()->create([
            'code' => 'ML-VOUCHER',
            'provider_code' => 'ML-VOUCHER',
            'name' => 'Paket Khusus',
            'category' => 'paket_khusus',
            'region' => 'ID',
            'cost_price' => 10000,
            'sell_price' => 12000,
            'is_active' => true,
            'show_in_bot' => true,
        ]);
        $product->replicate()->fill([
            'code' => 'ML-FT-INACTIVE-ID',
            'provider_code' => 'ML-FT-INACTIVE-ID',
            'category' => 'first_topup',
            'is_active' => false,
        ])->save();
        $product->replicate()->fill([
            'code' => 'ML-FT-MY',
            'provider_code' => 'ML-FT-MY',
            'category' => 'first_topup',
            'region' => 'MY',
        ])->save();
        $phone = '628777888999';

        foreach (['halo', 'format'] as $message) {
            $this->postJson('/api/webhooks/starsender', [
                'id' => 'category-guide-'.$message,
                'from' => $phone,
                'message' => $message,
            ])->assertOk();

            $reply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
            $this->assertStringContainsString('*paket khusus*', $reply);
            $this->assertStringNotContainsString('*membership*', $reply);
            $this->assertStringNotContainsString('*first topup*', $reply);
        }

        $session = BotSession::query()->where('phone', $phone)->firstOrFail();
        $session->update(['context' => ['verified_account' => [
            'game_id' => '12345678',
            'server_id' => '2021',
            'nickname' => 'Player',
            'country' => 'Indonesia',
            'region' => 'ID',
        ]]]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'category-shortcut',
            'from' => $phone,
            'message' => 'paket khusus',
        ])->assertOk();

        $this->assertSame('paket_khusus', $session->fresh()->context['menu_category']);
        $reply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('Paket Khusus', $reply);
    }

    public function test_pricelist_category_search_pagination_and_format_commands(): void
    {
        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
            'https://vip-reseller.co.id/api/game-feature' => fn ($request) => ($request['type'] ?? '') === 'get-nickname'
                ? Http::response(['result' => true, 'data' => 'ProPlayer'])
                : Http::response(['result' => false]),
        ]);

        for ($i = 1; $i <= 24; $i++) {
            Product::query()->create([
                'code' => "DM{$i}",
                'provider_code' => "MLA{$i}",
                'name' => "{$i}0 Diamonds",
                'category' => 'diamond',
                'cost_price' => 1000 * $i,
                'sell_price' => 2000 * $i,
                'is_active' => true,
                'sort_order' => $i + 1,
            ]);
        }

        $phone = '628777888999';

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-0',
            'from' => $phone,
            'message' => 'halo',
            'pushName' => 'Budi',
        ])->assertOk();

        $welcomeMsg = ChatLog::query()
            ->where('phone', $phone)
            ->where('direction', 'OUT')
            ->latest('id')
            ->firstOrFail()
            ->message;
        $this->assertStringStartsWith("🎮 *MYSTRÉ STORE*\n━━━━━━━━━━━━━━━━━━\n\n👋 Halo Budi! Selamat datang di MYSTRÉ Store.", $welcomeMsg);
        $this->assertStringContainsString('🍁 *DAFTAR HARGA*', $welcomeMsg);
        $this->assertStringContainsString('• *membership*', $welcomeMsg);
        $this->assertStringNotContainsString('*first topup*', $welcomeMsg);
        $this->assertStringContainsString('🛒 *CARA ORDER*', $welcomeMsg);
        $this->assertStringContainsString('📌 *PERINTAH CEPAT*', $welcomeMsg);
        $this->assertStringContainsString('💎 Ketik *menu* untuk mulai order!', $welcomeMsg);
        $this->assertStringEndsWith('*MYSTRÉ Store* — _Your Gaming Partner_', $welcomeMsg);
        $this->assertSame(BotSession::STATE_IDLE, BotSession::query()->where('phone', $phone)->firstOrFail()->state);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-0b',
            'from' => $phone,
            'message' => 'min mau tanya dulu',
        ])->assertOk();

        $casualMsg = ChatLog::query()
            ->where('phone', $phone)
            ->where('direction', 'OUT')
            ->latest('id')
            ->firstOrFail()
            ->message;
        $this->assertStringContainsString('Selamat datang di MYSTRÉ Store', $casualMsg);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-1',
            'from' => $phone,
            'message' => 'pricelist',
        ])->assertOk();

        $this->assertSame(BotSession::STATE_AWAITING_CHECK_ID, BotSession::query()->where('phone', $phone)->firstOrFail()->state);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-1b',
            'from' => $phone,
            'message' => '12345678 2021',
        ])->assertOk();

        $pricelistMsg = ChatLog::query()
            ->where('phone', $phone)
            ->where('direction', 'OUT')
            ->latest('id')
            ->firstOrFail()
            ->message;
        $this->assertStringContainsString('🎮 *MYSTRÉ STORE*', $pricelistMsg);
        $this->assertStringContainsString("🍁 *MEMBERSHIP & PASS*\n━━━━━━━━━━━━━━━━━━\n01. Weekly Diamond Pass — Rp27.500", $pricelistMsg);
        $this->assertStringContainsString("💎 *DIAMOND MOBILE LEGENDS*\n━━━━━━━━━━━━━━━━━━\n02. 10 💎 — Rp2.000", $pricelistMsg);
        $this->assertStringContainsString('*next* / *pricelist 2*', $pricelistMsg);
        $this->assertStringContainsString('📌 *Menu Lainnya*', $pricelistMsg);
        $this->assertStringContainsString('Kategori: *diamond / membership*', $pricelistMsg);
        $this->assertStringNotContainsString('first topup', $pricelistMsg);
        $this->assertStringEndsWith('*MYSTRÉ Store* — _Your Gaming Partner_', $pricelistMsg);

        $session = BotSession::query()->where('phone', $phone)->firstOrFail();
        $this->assertSame(1, $session->context['menu_page']);
        $this->assertCount(20, $session->context['menu_map']);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-2',
            'from' => $phone,
            'message' => 'next',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(2, $session->context['menu_page']);
        $this->assertCount(5, $session->context['menu_map']);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-3',
            'from' => $phone,
            'message' => 'membership',
        ])->assertOk();

        $session->refresh();
        $this->assertSame('membership', $session->context['menu_category']);
        $this->assertCount(1, $session->context['menu_map']);

        $firstTopUp = Product::query()->create([
            'code' => 'MLFT100',
            'provider_code' => 'MLFT100',
            'name' => '50 + 50 Bonus First Topup',
            'has_custom_name' => true,
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 16449,
            'sell_price' => 17800,
            'is_active' => true,
            'sort_order' => 30,
        ]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]))
            ->put(route('admin.products.update', $firstTopUp), [
                'provider_code' => $firstTopUp->provider_code,
                'name' => $firstTopUp->name,
                'category' => 'first_topup',
                'sell_price' => $firstTopUp->sell_price,
                'is_active' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('products', [
            'id' => $firstTopUp->id,
            'category' => 'first_topup',
            'has_custom_category' => true,
            'has_custom_name' => true,
            'name' => '50 + 50 Bonus First Topup',
            'sell_price' => 17800,
            'region' => 'ID',
        ]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-3-dm',
            'from' => $phone,
            'message' => 'diamond',
        ])->assertOk();
        $diamondOnlyMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringNotContainsString('50 + 50 Bonus First Topup', $diamondOnlyMsg);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-3-ft',
            'from' => $phone,
            'message' => 'first topup',
        ])->assertOk();
        $this->assertSame('first_topup', $session->fresh()->context['menu_category']);
        $ftMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('50 + 50 Bonus First Topup', $ftMsg);
        $this->assertSame([$firstTopUp->id], array_values($session->fresh()->context['menu_map']));

        $newPhone = '628777888998';
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-ft-new',
            'from' => $newPhone,
            'message' => 'first topup',
        ])->assertOk();
        $newSession = BotSession::query()->where('phone', $newPhone)->firstOrFail();
        $this->assertSame(BotSession::STATE_AWAITING_CHECK_ID, $newSession->state);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-ft-new-id',
            'from' => $newPhone,
            'message' => '12345678 2021',
        ])->assertOk();
        $newSession->refresh();
        $this->assertSame('first_topup', $newSession->context['menu_category']);
        $this->assertSame([$firstTopUp->id], array_values($newSession->context['menu_map']));

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-ft-new-menu',
            'from' => $newPhone,
            'message' => 'pricelist',
        ])->assertOk();
        $fullMenu = ChatLog::query()->where('phone', $newPhone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString("🎁 *FIRST TOP UP (1x/Akun)*\n━━━━━━━━━━━━━━━━━━\n02. 50 + 50 Bonus First Topup — Rp17.800", $fullMenu);
        $this->assertStringContainsString("💎 *DIAMOND MOBILE LEGENDS*\n━━━━━━━━━━━━━━━━━━\n03. 10 💎 — Rp2.000", $fullMenu);

        // Selecting First Top Up shows BangJeff-style warning and rejects 2x quantity
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-3-ft-2x',
            'from' => $phone,
            'message' => '1 x2',
        ])->assertOk();
        $ftQtyBlockMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('hanya berlaku *1x per akun*', $ftQtyBlockMsg);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-3-ft-1',
            'from' => $phone,
            'message' => '1',
        ])->assertOk();
        $ftWarnMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('PERHATIAN FIRST TOP UP', $ftWarnMsg);
        $this->assertStringContainsString('tempat lain / in-game', $ftWarnMsg);
        $this->assertStringContainsString('Total Bayar : *Rp17.800*', $ftWarnMsg);
        $this->assertStringContainsString('Balasan *OK* atau *SAYA MENGERTI*', $ftWarnMsg);

        // Selecting First Top Up again after already succeeding on this account in our store is blocked automatically
        $ftProduct = Product::query()->where('code', 'MLFT100')->firstOrFail();
        Transaction::query()->create([
            'invoice_no' => 'INV-20261204-FTUSED',
            'customer_phone' => $phone,
            'product_id' => $ftProduct->id,
            'product_code' => 'MLFT100',
            'product_name' => $ftProduct->name,
            'game_id' => '12345678',
            'server_id' => '2021',
            'nickname' => 'ProPlayer',
            'sell_price' => 17800,
            'cost_price' => 16449,
            'payment_fee' => 0,
            'net_profit' => 1351,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_SUCCESS,
        ]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-3-ft-back',
            'from' => $phone,
            'message' => 'first topup',
        ])->assertOk();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-3-ft-repeat',
            'from' => $phone,
            'message' => 'MLFT100',
        ])->assertOk();
        $ftRepeatBlockMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('FIRST TOP UP SUDAH PERNAH DIBELI', $ftRepeatBlockMsg);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-3b',
            'from' => $phone,
            'message' => 'halo ka',
            'pushName' => 'Budi',
        ])->assertOk();

        $greetingWhileSelecting = ChatLog::query()
            ->where('phone', $phone)
            ->where('direction', 'OUT')
            ->latest('id')
            ->firstOrFail()
            ->message;
        $this->assertStringContainsString('Halo Budi!', $greetingWhileSelecting);
        $this->assertSame(BotSession::STATE_IDLE, $session->fresh()->state);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-4',
            'from' => $phone,
            'message' => 'cari 120',
        ])->assertOk();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-4b',
            'from' => $phone,
            'message' => '12345678 2021',
        ])->assertOk();

        $lastSearchMsg = ChatLog::query()
            ->where('phone', $phone)
            ->where('direction', 'OUT')
            ->latest('id')
            ->firstOrFail()
            ->message;
        $this->assertStringContainsString('120 Diamonds', $lastSearchMsg);
        $this->assertStringNotContainsString('DM12', $lastSearchMsg);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pl-5',
            'from' => $phone,
            'message' => 'format',
        ])->assertOk();

        $lastFormatMsg = ChatLog::query()
            ->where('phone', $phone)
            ->where('direction', 'OUT')
            ->latest('id')
            ->firstOrFail()
            ->message;
        $this->assertStringContainsString('PANDUAN FORMAT MYSTRÉ Store', $lastFormatMsg);

        Http::assertSent(function ($request): bool {
            if ($request->url() !== 'https://api.starsender.online/api/send') {
                return false;
            }

            return ! array_key_exists('schedule', $request->data()) && is_int($request['delay']);
        });
    }

    public function test_cekid_command_checks_nickname_via_vipayment_get_nickname(): void
    {
        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
            'https://vip-reseller.co.id/api/game-feature' => function ($request) {
                if (($request['target'] ?? '') === '99999999') {
                    return Http::response([
                        'result' => false,
                        'message' => 'Akun tidak ditemukan',
                    ], 200);
                }

                return Http::response([
                    'result' => true,
                    'data' => 'Itacimo',
                    'message' => 'Success.',
                ], 200);
            },
        ]);

        $phone = '628333444555';

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'cek-0',
            'from' => $phone,
            'message' => 'cek user id bisa ?',
        ])->assertOk();

        $hintMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('User ID & Server ID', $hintMsg);
        $this->assertSame(BotSession::STATE_AWAITING_CHECK_ID, BotSession::query()->where('phone', $phone)->firstOrFail()->state);

        // User directly sends ID & Server without repeating "cekid"
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'cek-0b',
            'from' => $phone,
            'message' => '716976258 (8857)',
        ])->assertOk();

        $directCheckMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('Itacimo', $directCheckMsg);
        $this->assertSame(BotSession::STATE_IDLE, BotSession::query()->where('phone', $phone)->firstOrFail()->state);

        // User asks "cek user ku bisa ?" without saying "id"
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'cek-0d',
            'from' => $phone,
            'message' => 'cek user ku bisa ?',
        ])->assertOk();

        $this->assertSame(BotSession::STATE_AWAITING_CHECK_ID, BotSession::query()->where('phone', $phone)->firstOrFail()->state);

        // User sends raw ID & Server while IDLE -> auto checks nickname
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'cek-0c',
            'from' => $phone,
            'message' => '716976258 (8857)',
        ])->assertOk();

        $idleCheckMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('Itacimo', $idleCheckMsg);
        $this->assertSame(BotSession::STATE_IDLE, BotSession::query()->where('phone', $phone)->firstOrFail()->state);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'cek-1',
            'from' => $phone,
            'message' => 'cekid 12345678 2021',
        ])->assertOk();

        $foundMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('Itacimo', $foundMsg);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'cek-2',
            'from' => $phone,
            'message' => 'cekid 99999999(9999)',
        ])->assertOk();

        $notFoundMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('tidak ditemukan', $notFoundMsg);
    }

    public function test_natural_indonesian_conversation_and_flexible_inputs(): void
    {
        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => 'SultanML',
                'message' => 'Success.',
            ], 200),
        ]);

        Product::query()->create([
            'code' => 'MLA86',
            'provider_code' => 'MLA86',
            'name' => '86 Diamonds (78 + 8 Bonus)',
            'category' => 'diamond',
            'cost_price' => 25759,
            'sell_price' => 27759,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $phone = '628998877665';

        // 1. Combined greeting + natural product price question -> prompts for ID first
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-1',
            'from' => $phone,
            'message' => 'halo kak wdp brp?',
        ])->assertOk();

        $this->assertSame(BotSession::STATE_AWAITING_CHECK_ID, BotSession::query()->where('phone', $phone)->firstOrFail()->state);

        // User sends ID -> verifies nickname and automatically displays WDP price
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-1b',
            'from' => $phone,
            'message' => 'id 12345678 server 2021',
        ])->assertOk();

        $wdpMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('Weekly Diamond Pass', $wdpMsg);

        // 2. Natural diamond query with dm suffix (verified_account already stored -> direct results)
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-2',
            'from' => $phone,
            'message' => 'ada 86 dm ga min?',
        ])->assertOk();

        $dmMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('86 Diamonds', $dmMsg);
        $this->assertStringNotContainsString('Bonus)', $dmMsg);

        // 3. Natural selection ("nomor 1") -> straight to CONFIRM_ORDER since account is verified, then cancel ("gajadi kak")
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-3',
            'from' => $phone,
            'message' => 'nomor 1',
        ])->assertOk();
        $session = BotSession::query()->where('phone', $phone)->firstOrFail();
        $this->assertSame(BotSession::STATE_CONFIRM_ORDER, $session->state);
        $this->assertSame('SultanML', $session->context['nickname']);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-5',
            'from' => $phone,
            'message' => 'gajadi kak',
        ])->assertOk();
        $this->assertSame(BotSession::STATE_IDLE, $session->fresh()->state);

        // 4. Natural check-id phrase with embedded ID & server
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-6',
            'from' => $phone,
            'message' => 'halo min tolong cekin id 12345678 server 2021',
        ])->assertOk();

        $checkIdMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('SultanML', $checkIdMsg);

        // 5. Latest order status check without invoice number
        Transaction::query()->create([
            'invoice_no' => 'INV-20261204-NLP001',
            'customer_phone' => $phone,
            'product_id' => Product::query()->firstOrFail()->id,
            'product_code' => 'MLA86',
            'product_name' => '86 Diamonds',
            'game_id' => '12345678',
            'server_id' => '2021',
            'nickname' => 'SultanML',
            'sell_price' => 27759,
            'cost_price' => 25759,
            'payment_fee' => 0,
            'net_profit' => 2000,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_SUCCESS,
        ]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-7',
            'from' => $phone,
            'message' => 'pesanan ku udah masuk belum?',
        ])->assertOk();

        $statusMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('INV-20261204-NLP001', $statusMsg);

        // 6. Polite thanks & complaint escalation to admin
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-8',
            'from' => $phone,
            'message' => 'makasih kak',
        ])->assertOk();

        $thanksMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('Sama-sama', $thanksMsg);

        // Payment & process FAQ
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-8b',
            'from' => $phone,
            'message' => 'bayar pake dana bisa?',
        ])->assertOk();
        $payMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('QRIS', $payMsg);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-8c',
            'from' => $phone,
            'message' => 'prosesnya berapa lama?',
        ])->assertOk();
        $procMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('24 jam', $procMsg);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'nlp-9',
            'from' => $phone,
            'message' => 'diamond belum masuk juga nih',
        ])->assertOk();
        $csForwardMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('Admin/CS', $csForwardMsg);
        $this->assertStringNotContainsString('panel Live Inbox', $csForwardMsg);
        $this->assertFalse($session->fresh()->is_bot_paused);
    }

    public function test_gemini_ai_fallback_handles_arbitrary_freeform_messages(): void
    {
        config()->set('services.gemini.enabled', true);
        config()->set('services.gemini.api_key', 'test-gemini-key');
        config()->set('services.gemini.model', 'gemini-3.5-flash-lite');

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => 'AiCheckedNick',
                'message' => 'Success.',
            ], 200),
            'https://generativelanguage.googleapis.com/v1beta/models/*' => function ($request) {
                $userText = (string) data_get($request->data(), 'contents.0.parts.0.text', '');

                if (str_contains($userText, 'paling mahal')) {
                    return Http::response([
                        'candidates' => [[
                            'content' => [
                                'parts' => [[
                                    'text' => json_encode([
                                        'intent' => 'diamond',
                                        'sort' => 'desc',
                                        'keyword' => null,
                                        'user_id' => null,
                                        'server_id' => null,
                                        'reply' => null,
                                    ]),
                                ]],
                            ],
                        ]],
                    ], 200);
                }

                if (str_contains($userText, 'liatin akun')) {
                    return Http::response([
                        'candidates' => [[
                            'content' => [
                                'parts' => [[
                                    'text' => json_encode([
                                        'intent' => 'check_id',
                                        'keyword' => null,
                                        'user_id' => '716976258',
                                        'server_id' => '8857',
                                        'reply' => null,
                                    ]),
                                ]],
                            ],
                        ]],
                    ], 200);
                }

                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'intent' => 'reply',
                                    'keyword' => null,
                                    'user_id' => null,
                                    'server_id' => null,
                                    'reply' => 'Bisa dong kak, tinggal ketik *menu* lalu pilih paketnya ya!',
                                ]),
                            ]],
                        ],
                    ]],
                ], 200);
            },
        ]);

        $phone = '628121212121';

        // Freeform slang phrase not matched by regex -> Gemini parses check_id
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'ai-1',
            'from' => $phone,
            'message' => 'tolong liatin akun ml temenku 716976258 di zona 8857 dong',
        ])->assertOk();

        $nickMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('AiCheckedNick', $nickMsg);

        // General freeform question -> Gemini returns friendly reply
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'ai-2',
            'from' => $phone,
            'message' => 'kalo beliin buat temen beda kota tetep masuk ga?',
        ])->assertOk();

        $replyMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('ketik *menu*', $replyMsg);

        // Unmatched fuzzy product question ("mau beli diamond paling murah yang mana") falls through to Gemini instead of "tidak ditemukan"
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'ai-3',
            'from' => $phone,
            'message' => 'mau beli diamond paling murah yang mana',
        ])->assertOk();

        $cheapestReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringNotContainsString('tidak ditemukan', $cheapestReply);

        // Most expensive query -> Gemini returns sort=desc and shows highest priced products first
        Product::query()->create([
            'code' => 'M-SULTAN',
            'provider_code' => 'MLA65999',
            'name' => '65999 M-CASH',
            'category' => 'diamond',
            'cost_price' => 11000000,
            'sell_price' => 11109012,
            'is_active' => true,
            'sort_order' => 99,
        ]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'ai-4',
            'from' => $phone,
            'message' => 'kalau paling mahal berapa ?',
        ])->assertOk();

        $expensiveReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('(Tertinggi)', $expensiveReply);
        $this->assertStringContainsString('*1.* 65999 M-CASH', $expensiveReply);
    }

    public function test_manual_qris_order_proof_upload_and_admin_confirm_flow(): void
    {
        config()->set('services.payment.driver', 'manual_qris');
        config()->set('services.payment.manual_qr_url', 'https://mystre.test/images/qris-mystre.jpg');

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true, 'data' => ['id' => 'ss-manual-1']], 200),
            'https://vip-reseller.co.id/api/game-feature' => function ($request) {
                if (($request['type'] ?? '') === 'get-nickname') {
                    return Http::response([
                        'result' => true,
                        'data' => 'ManualBuyer',
                        'message' => 'Success.',
                    ], 200);
                }

                if (($request['type'] ?? '') === 'service-stock') {
                    return Http::response([
                        'result' => true,
                        'data' => ['code' => 'MLBB-WDP', 'status' => 'available'],
                    ], 200);
                }

                return Http::response([
                    'result' => true,
                    'data' => [
                        'trxid' => 'VP-MANUAL-1',
                        'status' => 'waiting',
                        'note' => '',
                        'price' => 25500,
                    ],
                ], 200);
            },
        ]);

        $phone = '628222333444';

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'mq-1',
            'from' => $phone,
            'message' => 'ML 12345678 2021 WDP',
        ])->assertOk();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'mq-2',
            'from' => $phone,
            'message' => 'YA',
        ])->assertOk();

        $trx = Transaction::query()->where('customer_phone', $phone)->firstOrFail();
        $this->assertSame(Transaction::PAY_UNPAID, $trx->payment_status);
        $this->assertSame('MANUAL-'.$trx->invoice_no, $trx->tripay_reference);
        $this->assertSame('https://mystre.test/images/qris-mystre.jpg', $trx->tripay_qr_url);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.starsender.online/api/send'
            && ($request['messageType'] ?? '') === 'media'
            && ($request['file'] ?? '') === 'https://mystre.test/images/qris-mystre.jpg');

        // Buyer uploads screenshot proof without caption OR says "sudah bayar kak"
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'mq-3',
            'from' => $phone,
            'message' => '',
            'file' => 'https://api.starsender.online/media/proof.jpg',
        ])->assertOk();

        $proofReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString($trx->invoice_no, $proofReply);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'mq-4',
            'from' => $phone,
            'message' => 'sudah bayar kak',
        ])->assertOk();

        $claimReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString($trx->invoice_no, $claimReply);

        // Admin confirms payment from backoffice -> triggers VIPayment order
        $admin = User::factory()->create();
        $this->actingAs($admin)
            ->post("/admin/transactions/{$trx->id}/confirm-payment")
            ->assertRedirect()
            ->assertSessionHas('success');

        $trx->refresh();
        $this->assertSame(Transaction::PAY_PAID, $trx->payment_status);
        $this->assertSame(Transaction::ORDER_PROCESSING, $trx->order_status);
        $this->assertSame('VP-MANUAL-1', $trx->supplier_trx_id);
        $this->assertSame(2000, $trx->net_profit);
    }

    public function test_bot_requires_id_check_before_menu_and_falls_back_to_global_pricelist_for_india(): void
    {
        config()->set('services.vipayment.check_region', true);
        config()->set('services.vipayment.region_checker_url', 'https://api.isan.eu.org/nickname/ml');

        Product::query()->create([
            'code' => 'MLBBGLOWDP',
            'provider_code' => 'MLBBGLOWDP',
            'name' => '1x Weekly Diamond Pass (Event Topup 100)',
            'category' => 'membership',
            'region' => 'GLOBAL',
            'cost_price' => 30467,
            'sell_price' => 31800,
            'is_active' => true,
            'sort_order' => 21,
        ]);

        Http::fake([
            'https://api.isan.eu.org/nickname/ml*' => function ($request) {
                if ((string) $request['id'] === '868120799') {
                    return Http::response([
                        'success' => true,
                        'game' => 'Mobile Legends: Bang Bang',
                        'id' => 868120799,
                        'server' => 12447,
                        'name' => 'Nipp',
                        'country' => 'India',
                    ], 200);
                }

                return Http::response([
                    'success' => true,
                    'game' => 'Mobile Legends: Bang Bang',
                    'id' => 716976258,
                    'server' => 8857,
                    'name' => 'Vesper',
                    'country' => 'Indonesia',
                ], 200);
            },
            'https://api.starsender.online/api/send' => Http::response([
                'success' => true,
                'data' => ['id' => 'SS-REG-1'],
            ], 200),
        ]);

        $phone = '6285817461238';

        // 1. User says "menu" -> bot asks to check User ID first
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'reg-1',
            'from' => $phone,
            'message' => 'menu',
        ])->assertOk();

        $session = BotSession::query()->where('phone', $phone)->firstOrFail();
        $this->assertSame(BotSession::STATE_AWAITING_CHECK_ID, $session->state);

        // 2. User enters India account -> India has no dedicated jenis, so bot automatically shows GLOBAL pricelist
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'reg-2',
            'from' => $phone,
            'message' => '868120799 12447',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(BotSession::STATE_SELECT_PRODUCT, $session->state);
        $this->assertSame('GLOBAL', $session->context['verified_account']['region']);

        $globalMenuMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString("👤 *Informasi Akun*\nNickname : Nipp\nUser ID : 868120799 (12447)\nRegion : India", $globalMenuMsg);
        $this->assertStringNotContainsString('Jalur Pricelist', $globalMenuMsg);
        $this->assertStringContainsString("01. Weekly Diamond Pass — Rp31.800\n_Event Topup 100_", $globalMenuMsg);

        // 3. Picking package "01" uses verified account and confirms GLOBAL SKU directly
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'reg-3',
            'from' => $phone,
            'message' => '01',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(BotSession::STATE_CONFIRM_ORDER, $session->state);
        $this->assertSame('Nipp', $session->context['nickname']);
        $this->assertSame(Product::query()->where('code', 'MLBBGLOWDP')->value('id'), $session->context['product_id']);

        // 4. User sends "ganti id" -> checks Indonesian ID -> switches to ID pricelist
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'reg-4',
            'from' => $phone,
            'message' => 'ganti id',
        ])->assertOk();

        $this->assertSame(BotSession::STATE_AWAITING_CHECK_ID, $session->fresh()->state);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'reg-5',
            'from' => $phone,
            'message' => '716976258 8857',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(BotSession::STATE_SELECT_PRODUCT, $session->state);
        $this->assertSame('ID', $session->context['verified_account']['region']);

        $idMenuMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString("Nickname : Vesper\nUser ID : 716976258 (8857)\nRegion : Indonesia", $idMenuMsg);
        $this->assertStringContainsString('01. Weekly Diamond Pass — Rp27.500', $idMenuMsg);

        // 5. Fast-track with mismatched region SKU (WDP is ID, account is India) warns user & offers GLOBAL menu
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'reg-6',
            'from' => $phone,
            'message' => 'ml 868120799 12447 WDP',
        ])->assertOk();

        $mismatchMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('REGION PRODUK TIDAK COCOK', $mismatchMsg);
        $this->assertStringContainsString('GLOBAL', $mismatchMsg);
    }

    public function test_quantity_repeat_order_rejection_expiry_admin_alerts_and_auto_resume(): void
    {
        config()->set('services.payment.driver', 'manual_qris');
        config()->set('services.payment.manual_qr_url', 'https://mystre.test/images/qris-mystre.jpg');
        config()->set('services.whatsapp.admin_phones', ['628990001112']);
        config()->set('services.whatsapp.bot_auto_resume_minutes', 60);

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true, 'data' => ['id' => 'ss-enh-1']], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => 'RepeatNick',
                'message' => 'Success.',
            ], 200),
        ]);

        $phone = '628444555666';

        // 1. Verify ID via menu -> select "1 x2" -> reject with "tidak" -> goes back to SELECT_PRODUCT -> select "1 x2" -> confirm "YA"
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'enh-1',
            'from' => $phone,
            'message' => 'menu',
        ])->assertOk();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'enh-2',
            'from' => $phone,
            'message' => '12345678 2021',
        ])->assertOk();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'enh-3',
            'from' => $phone,
            'message' => '1 x2',
        ])->assertOk();

        $session = BotSession::query()->where('phone', $phone)->firstOrFail();
        $this->assertSame(BotSession::STATE_CONFIRM_ORDER, $session->state);
        $this->assertSame(2, $session->context['quantity']);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'enh-4',
            'from' => $phone,
            'message' => 'tidak',
        ])->assertOk();

        $this->assertSame(BotSession::STATE_SELECT_PRODUCT, $session->fresh()->state);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'enh-5',
            'from' => $phone,
            'message' => '1 x2',
        ])->assertOk();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'enh-6',
            'from' => $phone,
            'message' => 'YA',
        ])->assertOk();

        $trx = Transaction::query()->where('customer_phone', $phone)->firstOrFail();
        $this->assertSame(2, $trx->quantity);
        $this->assertSame('2x Weekly Diamond Pass', $trx->product_name);
        $this->assertSame(55000, $trx->sell_price);

        // Verified account is preserved after order creation -> "beli lagi" goes straight to CONFIRM_ORDER,
        // and duplicate active UNPAID invoice reminds existing invoice instead of creating a duplicate
        $session->refresh();
        $this->assertNotNull($session->context['verified_account'] ?? null);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'enh-7',
            'from' => $phone,
            'message' => 'beli lagi',
        ])->assertOk();
        $this->assertSame(BotSession::STATE_CONFIRM_ORDER, $session->fresh()->state);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'enh-8',
            'from' => $phone,
            'message' => 'YA',
        ])->assertOk();
        $this->assertSame(1, Transaction::query()->where('customer_phone', $phone)->count());

        // 2. Claiming payment sends alert to admin WA phone
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'enh-9',
            'from' => $phone,
            'message' => 'sudah bayar kak',
        ])->assertOk();

        $adminAlert = ChatLog::query()->where('phone', '628990001112')->where('direction', 'OUT')->latest('id')->first();
        $this->assertNotNull($adminAlert);
        $this->assertStringContainsString($trx->invoice_no, $adminAlert->message);

        // 3. Expired invoice command marks past-due UNPAID as EXPIRED
        $trx->update(['payment_expired_at' => now()->subMinutes(5)]);
        $this->artisan('transactions:expire-unpaid')->assertExitCode(0);
        $this->assertSame(Transaction::PAY_EXPIRED, $trx->fresh()->payment_status);

        // 4. Paused bot auto-resumes after bot_auto_resume_minutes elapses
        $session->update(['is_bot_paused' => true, 'paused_at' => now()->subMinutes(90)]);
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'enh-10',
            'from' => $phone,
            'message' => 'halo min',
        ])->assertOk();
        $this->assertFalse($session->fresh()->is_bot_paused);
    }

    public function test_gopay_merchant_unique_code_and_mutation_webhook_auto_approves(): void
    {
        config()->set('services.payment.driver', 'manual_qris');
        config()->set('services.payment.manual_qr_url', 'https://mystre.test/images/qris-mystre.jpg');
        config()->set('services.payment.manual_unique_code', true);
        config()->set('services.payment.manual_unique_code_max', 99);
        config()->set('services.payment.mutation_secret', 'secret-gopay-mutasi');
        config()->set('services.whatsapp.admin_phones', ['628990001112']);

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true, 'data' => ['id' => 'ss-gp-1']], 200),
            'https://vip-reseller.co.id/api/game-feature' => function ($request) {
                if (($request['type'] ?? '') === 'get-nickname') {
                    return Http::response([
                        'result' => true,
                        'data' => 'GopayBuyer',
                        'message' => 'Success.',
                    ], 200);
                }

                if (($request['type'] ?? '') === 'service-stock') {
                    return Http::response([
                        'result' => true,
                        'data' => ['code' => 'MLBB-WDP', 'status' => 'available'],
                    ], 200);
                }

                return Http::response([
                    'result' => true,
                    'data' => [
                        'trxid' => 'VP-GP-AUTO-1',
                        'status' => 'waiting',
                        'note' => '',
                        'price' => 25500,
                    ],
                ], 200);
            },
        ]);

        // Two buyers order the same product -> get distinct unique_code & total sell_price
        foreach (['628111000111', '628111000222'] as $idx => $buyerPhone) {
            $this->postJson('/api/webhooks/starsender', [
                'id' => "gp-order-{$idx}",
                'from' => $buyerPhone,
                'message' => 'ML 12345678 2021 WDP',
            ])->assertOk();

            $this->postJson('/api/webhooks/starsender', [
                'id' => "gp-confirm-{$idx}",
                'from' => $buyerPhone,
                'message' => 'YA',
            ])->assertOk();
        }

        $trx1 = Transaction::query()->where('customer_phone', '628111000111')->firstOrFail();
        $trx2 = Transaction::query()->where('customer_phone', '628111000222')->firstOrFail();

        $this->assertGreaterThan(0, $trx1->unique_code);
        $this->assertGreaterThan(0, $trx2->unique_code);
        $this->assertNotSame($trx1->sell_price, $trx2->sell_price);
        $this->assertSame(27500 + $trx1->unique_code, $trx1->sell_price);

        $invoiceLog = ChatLog::query()->where('phone', '628111000111')->where('direction', 'OUT')->latest('id')->firstOrFail();
        $this->assertStringContainsString('Kode Unik', $invoiceLog->message);

        // Unauthorized secret is rejected
        $this->withHeaders(['X-Webhook-Secret' => 'wrong-secret'])
            ->postJson('/api/webhooks/qris-mutation', [
                'message' => 'Kamu menerima pembayaran QRIS sebesar Rp '.number_format($trx1->sell_price, 0, ',', '.'),
            ])->assertStatus(403);

        // Non-inbound payout notification is ignored safely
        $this->withHeaders(['X-Webhook-Secret' => 'secret-gopay-mutasi'])
            ->postJson('/api/webhooks/qris-mutation', [
                'title' => 'Pencairan dana',
                'message' => 'Pencairan dana Rp '.number_format($trx1->sell_price, 0, ',', '.').' ke rekening bank selesai',
                'source' => 'gopay_merchant',
            ])->assertOk()->assertJson(['ignored' => true, 'reason' => 'non_inbound']);

        $this->assertSame(Transaction::PAY_UNPAID, $trx1->fresh()->payment_status);

        // Valid GoPay Merchant notification matches trx1 and auto-approves + dispatches VIPayment
        $formattedAmount = number_format($trx1->sell_price, 0, ',', '.');
        $this->withHeaders(['X-Webhook-Secret' => 'secret-gopay-mutasi'])
            ->postJson('/api/webhooks/qris-mutation', [
                'title' => 'Pembayaran QRIS diterima',
                'message' => "Kamu menerima pembayaran QRIS sebesar Rp {$formattedAmount} di toko MYSTRE",
                'source' => 'gopay_merchant',
            ])->assertOk()->assertJson([
                'ok' => true,
                'matched' => true,
                'invoice_no' => $trx1->invoice_no,
                'amount' => $trx1->sell_price,
            ]);

        $trx1->refresh();
        $this->assertSame(Transaction::PAY_PAID, $trx1->payment_status);
        $this->assertSame(Transaction::ORDER_PROCESSING, $trx1->order_status);
        $this->assertSame('VP-GP-AUTO-1', $trx1->supplier_trx_id);
        $this->assertSame(2000 + $trx1->unique_code, $trx1->net_profit);
        $this->assertSame(Transaction::PAY_UNPAID, $trx2->fresh()->payment_status);

        // Buyer transferred base amount without unique code -> detects candidate & alerts admin without auto-approving
        $this->withHeaders(['X-Webhook-Secret' => 'secret-gopay-mutasi'])
            ->postJson('/api/webhooks/qris-mutation', [
                'title' => 'Pembayaran QRIS diterima',
                'message' => 'Kamu menerima pembayaran QRIS sebesar Rp 27.500',
                'source' => 'gopay_merchant',
            ])->assertOk()->assertJson([
                'ok' => true,
                'matched' => false,
                'possible_missing_unique_code' => $trx2->invoice_no,
                'amount' => 27500,
            ]);

        $missingCodeAlert = ChatLog::query()->where('phone', '628990001112')->where('direction', 'OUT')->latest('id')->firstOrFail();
        $this->assertStringContainsString('TRANSFER TANPA KODE UNIK', $missingCodeAlert->message);

        // Late payment on recently EXPIRED transaction with unique_code alerts admin instead of dropping silently
        $trx2->update(['payment_status' => Transaction::PAY_EXPIRED]);
        $formattedAmount2 = number_format($trx2->sell_price, 0, ',', '.');
        $this->withHeaders(['X-Webhook-Secret' => 'secret-gopay-mutasi'])
            ->postJson('/api/webhooks/qris-mutation', [
                'title' => 'Pembayaran QRIS diterima',
                'message' => "Rp{$formattedAmount2} diterima via QRIS",
                'source' => 'gopay_merchant',
            ])->assertOk()->assertJson([
                'ok' => true,
                'matched' => false,
                'expired_match' => $trx2->invoice_no,
            ]);

        $adminAlert = ChatLog::query()->where('phone', '628990001112')->where('direction', 'OUT')->latest('id')->firstOrFail();
        $this->assertStringContainsString($trx2->invoice_no, $adminAlert->message);
    }

    public function test_repeated_payment_claims_escalate_and_avoid_spam_loop(): void
    {
        config()->set('services.payment.driver', 'manual_qris');
        config()->set('services.payment.manual_qr_url', 'https://mystre.test/images/qris-mystre.jpg');
        config()->set('services.payment.manual_unique_code', true);
        config()->set('services.whatsapp.admin_phones', ['628990001112']);

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true, 'data' => ['id' => 'ss-claim-1']], 200),
        ]);

        $product = Product::query()->firstOrFail();
        $phone = '628777111222';
        $trx = Transaction::query()->create([
            'invoice_no' => 'INV-20261206-CLAIM1',
            'customer_phone' => $phone,
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '12345678',
            'server_id' => '2021',
            'nickname' => 'ClaimUser',
            'sell_price' => 27545,
            'unique_code' => 45,
            'cost_price' => 25500,
            'payment_fee' => 0,
            'net_profit' => 2045,
            'payment_status' => Transaction::PAY_UNPAID,
            'order_status' => Transaction::ORDER_PENDING,
            'payment_expired_at' => now()->addMinutes(15),
        ]);

        // Claim #1: polite mutasi + unique code reminder
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'clm-1',
            'from' => $phone,
            'message' => 'sudah bayar',
        ])->assertOk();
        $reply1 = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertSame(
            "🙏 *Terima kasih!*\n\n"
            ."Konfirmasi pembayaran untuk invoice *INV-20261206-CLAIM1* telah kami terima.\n\n"
            ."Saat ini, sistem belum mendeteksi pembayaran dengan nominal *Rp27.545* (termasuk kode unik 45).\n\n"
            ."⏳ Jika saldo sudah terpotong, mohon tunggu 1–2 menit. Apabila pembayaran belum terverifikasi, admin akan membantu melakukan pengecekan.\n\n"
            .'Terima kasih atas kesabaran Anda!',
            $reply1,
        );

        // Claim #2: explicitly states mutasi is not yet detected & asks for transfer proof
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'clm-2',
            'from' => $phone,
            'message' => 'ko belum masuk aku sudah bayar',
        ])->assertOk();
        $reply2 = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('belum terdeteksi masuk', $reply2);
        $this->assertStringContainsString('foto bukti transfer', $reply2);

        // Claim #3: escalates to priority manual check & notifies admin
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'clm-3',
            'from' => $phone,
            'message' => 'aku sudah bayar woi',
        ])->assertOk();
        $reply3 = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('prioritas', $reply3);

        $adminEsc = ChatLog::query()->where('phone', '628990001112')->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('ESKALASI KLAIM BAYAR', $adminEsc);

        // Claim #4 without media: stays silent (no repetitive bot spam loop)
        $outCountBefore = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->count();
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'clm-4',
            'from' => $phone,
            'message' => 'sudah bayar nih',
        ])->assertOk();
        $this->assertSame($outCountBefore, ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->count());
        $this->assertSame(Transaction::PAY_UNPAID, $trx->fresh()->payment_status);
    }

    public function test_order_is_blocked_before_qris_when_product_is_gangguan_at_vipayment(): void
    {
        config()->set('services.whatsapp.admin_phones', ['628990001112']);

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true, 'data' => ['id' => 'ss-gng-1']], 200),
            'https://vip-reseller.co.id/api/game-feature' => function ($request) {
                if (($request['type'] ?? '') === 'get-nickname') {
                    return Http::response([
                        'result' => true,
                        'data' => 'LiveCheckerNick',
                        'message' => 'Success.',
                    ], 200);
                }

                if (($request['type'] ?? '') === 'service-stock') {
                    return Http::response([
                        'result' => true,
                        'data' => [
                            'code' => 'MLBB-WDP',
                            'status' => 'empty',
                        ],
                    ], 200);
                }

                return Http::response([
                    'result' => true,
                    'data' => [
                        ['code' => 'MLBB-WDP', 'game' => 'Mobile Legends A', 'name' => 'Weekly Diamond Pass', 'price' => ['basic' => 25500], 'status' => 'empty'],
                    ],
                ], 200);
            },
        ]);

        $phone = '628555444333';

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'gng-1',
            'from' => $phone,
            'message' => 'ML 12345678 2021 WDP',
        ])->assertOk();

        // Product should NOT have created any transaction or entered CONFIRM_ORDER, and is auto-disabled locally
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseHas('products', [
            'code' => 'WDP',
            'is_active' => false,
            'disabled_by_admin' => false,
            'supplier_active' => false,
        ]);

        $buyerReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('gangguan di server supplier', $buyerReply);

        $adminAlert = ChatLog::query()->where('phone', '628990001112')->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('PRODUK GANGGUAN SAAT ORDER', $adminAlert);
    }

    public function test_id_check_is_cached_and_rate_limited_without_bot_text(): void
    {
        config()->set('services.vipayment.check_region', true);
        config()->set('services.vipayment.region_checker_url', 'https://api.isan.eu.org/nickname/ml');
        config()->set('services.whatsapp.id_check_max_attempts', 5);
        config()->set('services.whatsapp.id_check_decay_minutes', 15);
        config()->set('services.vipayment.nickname_cache_minutes', 60);

        $lookupHits = 0;

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
            'https://api.isan.eu.org/nickname/ml*' => function ($request) use (&$lookupHits) {
                $lookupHits++;
                $id = (string) $request['id'];

                return Http::response([
                    'success' => true,
                    'game' => 'Mobile Legends: Bang Bang',
                    'id' => $id,
                    'server' => (string) $request['server'],
                    'name' => 'Player'.$id,
                    'country' => 'Indonesia',
                ], 200);
            },
        ]);

        $phone = '628777888999';

        // Welcome & ID prompt copywriting must not expose the word "Bot"
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'rl-welcome',
            'from' => $phone,
            'message' => 'halo',
        ])->assertOk();

        $welcomeReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertDoesNotMatchRegularExpression('/\bbot\b/i', $welcomeReply);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'rl-menu',
            'from' => $phone,
            'message' => 'menu',
        ])->assertOk();

        $promptReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertDoesNotMatchRegularExpression('/\bbot\b/i', $promptReply);

        // Checking the same ID twice hits cache (only 1 external lookup, counts once toward quota)
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'rl-id-1a',
            'from' => $phone,
            'message' => 'cekid 11111111 2001',
        ])->assertOk();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'rl-id-1b',
            'from' => $phone,
            'message' => 'cekid 11111111 2001',
        ])->assertOk();

        $this->assertSame(1, $lookupHits);

        // Check 4 more distinct IDs (total 5 unique IDs)
        foreach ([2, 3, 4, 5] as $idx) {
            $this->postJson('/api/webhooks/starsender', [
                'id' => "rl-id-{$idx}",
                'from' => $phone,
                'message' => "cekid {$idx}{$idx}{$idx}{$idx}{$idx}{$idx}{$idx}{$idx} 200{$idx}",
            ])->assertOk();

            $reply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
            $this->assertStringContainsString('AKUN MLBB DITEMUKAN', $reply);
        }

        $this->assertSame(5, $lookupHits);

        // 6th distinct ID within window is rate-limited without hitting external lookup API
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'rl-id-6',
            'from' => $phone,
            'message' => 'cekid 66666666 2006',
        ])->assertOk();

        $blockedReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('Batas Cek Akun Sementara Tercapai', $blockedReply);
        $this->assertDoesNotMatchRegularExpression('/\bbot\b/i', $blockedReply);
        $this->assertSame(5, $lookupHits);

        // Standalone cekid must not burn VIPayment fallback if region checker is temporarily down
        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
            'https://api.isan.eu.org/nickname/ml*' => Http::response([], 500),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => 'ShouldNotCall',
            ], 200),
        ]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'rl-other-phone',
            'from' => '628777888000',
            'message' => 'cekid 77777777 2007',
        ])->assertOk();

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'vip-reseller.co.id'));
    }

    public function test_admin_transaction_tracking_shows_clear_diagnosis_and_detail_logs(): void
    {
        $product = Product::query()->create([
            'code' => 'MLBB59',
            'provider_code' => 'MLBB59',
            'name' => '59 Diamonds',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 17500,
            'sell_price' => 19000,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $failedSaldoTrx = Transaction::query()->create([
            'invoice_no' => 'INV-20261207-DIAG01',
            'customer_phone' => '628111222333',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'quantity' => 2,
            'game_id' => '716976258',
            'server_id' => '8857',
            'nickname' => 'Vesper',
            'sell_price' => 38000,
            'cost_price' => 35000,
            'payment_fee' => 0,
            'net_profit' => 3000,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_FAILED,
            'paid_at' => now()->subMinutes(10),
            'supplier_ref_id' => 'INV-20261207-DIAG01',
            'supplier_trx_id' => 'TV-DIAG-99',
            'fail_reason' => 'Saldo tidak cukup untuk transaksi ini',
            'unit_results' => [
                ['unit' => 1, 'ref_id' => 'INV-20261207-DIAG01-U1', 'trx_id' => 'TV-DIAG-98', 'status' => 'SUCCESS', 'sn' => 'SN-OK-1'],
                ['unit' => 2, 'ref_id' => 'INV-20261207-DIAG01-U2', 'trx_id' => 'TV-DIAG-99', 'status' => 'FAILED', 'sn' => 'Saldo tidak cukup'],
            ],
        ]);

        WebhookLog::query()->create([
            'source' => 'vipayment',
            'event' => 'error',
            'reference' => 'VP-DIAG-99',
            'payload' => ['data' => ['trxid' => 'VP-DIAG-99', 'status' => 'error', 'note' => 'Saldo tidak cukup']],
            'http_status' => 200,
            'notes' => 'Callback gagal INV-20261207-DIAG01',
        ]);

        ChatLog::query()->create([
            'phone' => '628111222333',
            'direction' => 'IN',
            'sender_type' => 'CUSTOMER',
            'message' => 'kok belum masuk min?',
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->get('/admin/transactions?search=TV-DIAG-99')
            ->assertOk()
            ->assertSee('Perlu Tindakan Segera')
            ->assertSee('INV-20261207-DIAG01')
            ->assertSee('Saldo VIPayment Tidak Cukup')
            ->assertSee('1/2 sukses');

        $this->actingAs($admin)
            ->get("/admin/transactions/{$failedSaldoTrx->id}")
            ->assertOk()
            ->assertSee('Saldo VIPayment Tidak Cukup')
            ->assertSee('Linimasa Transaksi')
            ->assertSee('Detail Eksekusi Per Unit')
            ->assertSee('SN-OK-1')
            ->assertSee('Callback gagal INV-20261207-DIAG01')
            ->assertSee('kok belum masuk min?');
    }

    public function test_payment_claim_and_media_proof_recheck_gopay_logs_and_handle_quoted_expired_invoice(): void
    {
        Storage::fake('public');

        config()->set('services.payment.driver', 'manual_qris');
        config()->set('services.payment.manual_unique_code', true);
        config()->set('services.whatsapp.admin_phones', ['628990001112']);

        $product = Product::query()->create([
            'code' => 'MLBB59',
            'provider_code' => 'MLBB59',
            'name' => '59 Diamonds',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 17500,
            'sell_price' => 18500,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => [
                    'trxid' => 'VP-REC-1',
                    'status' => 'success',
                    'note' => '59DM-OK',
                    'price' => 17500,
                ],
            ], 200),
        ]);

        // 1. Expired invoice WITH unique code, but a GoPay mutation log with EXACT amount exists -> auto-approves on "sudah bayar"
        $phoneAuto = '628123400011';
        $expiredWithMutation = Transaction::query()->create([
            'invoice_no' => 'INV-20261207-REC001',
            'customer_phone' => $phoneAuto,
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '716976258',
            'server_id' => '8857',
            'nickname' => 'Vesper',
            'sell_price' => 18728,
            'unique_code' => 228,
            'cost_price' => 17500,
            'payment_fee' => 0,
            'net_profit' => 1228,
            'payment_status' => Transaction::PAY_EXPIRED,
            'order_status' => Transaction::ORDER_PENDING,
            'payment_expired_at' => now()->subMinutes(5),
        ]);

        WebhookLog::query()->create([
            'source' => 'gopay_merchant',
            'event' => 'payment_notification',
            'reference' => null,
            'payload' => [
                'title' => 'Pembayaran QRIS diterima',
                'message' => 'Anda menerima pembayaran QRIS sebesar Rp18.728 melalui GoPay Merchant.',
            ],
            'http_status' => 200,
            'notes' => 'No matching active UNPAID invoice for Rp 18728',
        ]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'rec-claim-1',
            'from' => $phoneAuto,
            'message' => 'sudah bayar',
        ])->assertOk();

        $expiredWithMutation->refresh();
        $this->assertSame(Transaction::PAY_PAID, $expiredWithMutation->payment_status);
        $this->assertSame(Transaction::ORDER_SUCCESS, $expiredWithMutation->order_status);

        $buyerReplyAuto = ChatLog::query()->where('phone', $phoneAuto)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('TOPUP BERHASIL', $buyerReplyAuto);

        // 2. Photo sent with quoted expired invoice & no matching mutation log -> stores image, explains clearly & alerts admin
        $phonePhoto = '628123400022';
        $expiredNoMatch = Transaction::query()->create([
            'invoice_no' => 'INV-20261206-OLDEXP',
            'customer_phone' => $phonePhoto,
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '716976258',
            'server_id' => '8857',
            'nickname' => 'Vesper',
            'sell_price' => 18728,
            'unique_code' => 228,
            'cost_price' => 17500,
            'payment_fee' => 0,
            'net_profit' => 1228,
            'payment_status' => Transaction::PAY_EXPIRED,
            'order_status' => Transaction::ORDER_PENDING,
            'payment_expired_at' => now()->subDays(2),
        ]);
        $expiredNoMatch->timestamps = false;
        $expiredNoMatch->update(['updated_at' => now()->subDays(2)]);

        $tinyPngBase64 = base64_encode('fake-png-receipt-content');

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'rec-photo-1',
            'from' => $phonePhoto,
            'message' => '',
            'quoted_message' => 'UPDATE STATUS INV-20261206-OLDEXP',
            'media_base64' => $tinyPngBase64,
            'media_mime' => 'image/png',
        ])->assertOk();

        $storedLog = ChatLog::query()->where('phone', $phonePhoto)->where('direction', 'IN')->latest('id')->firstOrFail();
        $this->assertStringStartsWith('/storage/chat-media/', (string) $storedLog->media_url);

        $photoReply = ChatLog::query()->where('phone', $phonePhoto)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('INV-20261206-OLDEXP', $photoReply);
        $this->assertStringContainsString('EXPIRED', $photoReply);

        $adminAlert = ChatLog::query()->where('phone', '628990001112')->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('BUKTI PADA INVOICE EXPIRED', $adminAlert);
        $this->assertStringContainsString('INV-20261206-OLDEXP', $adminAlert);
    }

    public function test_tripay_payment_claim_rechecks_transaction_detail_api(): void
    {
        config()->set('services.payment.driver', 'tripay');
        config()->set('services.tripay.base_url', 'https://tripay.co.id/api-sandbox');
        config()->set('services.tripay.api_key', 'test-api-key');

        $product = Product::query()->create([
            'code' => 'MLBB59',
            'provider_code' => 'MLBB59',
            'name' => '59 Diamonds',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 17500,
            'sell_price' => 19000,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
            'https://tripay.co.id/api-sandbox/transaction/detail*' => Http::response([
                'success' => true,
                'data' => [
                    'reference' => 'DEV-T12345',
                    'status' => 'PAID',
                ],
            ], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => [
                    'trxid' => 'VP-TRIPAY-1',
                    'status' => 'success',
                    'note' => '59DM-TRIPAY-OK',
                    'price' => 17500,
                ],
            ], 200),
        ]);

        $phone = '628123400033';
        $trx = Transaction::query()->create([
            'invoice_no' => 'INV-20261207-TRI01',
            'customer_phone' => $phone,
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '716976258',
            'server_id' => '8857',
            'nickname' => 'Vesper',
            'sell_price' => 19000,
            'cost_price' => 17500,
            'payment_fee' => 0,
            'net_profit' => 1500,
            'payment_status' => Transaction::PAY_UNPAID,
            'order_status' => Transaction::ORDER_PENDING,
            'tripay_reference' => 'DEV-T12345',
            'payment_expired_at' => now()->addMinutes(10),
        ]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'tri-claim-1',
            'from' => $phone,
            'message' => 'sudah bayar',
        ])->assertOk();

        $trx->refresh();
        $this->assertSame(Transaction::PAY_PAID, $trx->payment_status);
        $this->assertSame(Transaction::ORDER_SUCCESS, $trx->order_status);
    }

    public function test_natural_payment_claim_phrasing_multi_amounts_and_admin_followup_phrase(): void
    {
        config()->set('services.payment.driver', 'manual_qris');
        config()->set('services.whatsapp.admin_phones', ['628990001112']);

        $product = Product::query()->create([
            'code' => 'MLBB5',
            'provider_code' => 'MLBB5',
            'name' => '5 Diamonds',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 1500,
            'sell_price' => 2200,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
        ]);

        $phone = '62895404008743';

        Transaction::query()->create([
            'invoice_no' => 'INV-20261206-V1PLSP',
            'customer_phone' => $phone,
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '716976258',
            'server_id' => '8857',
            'nickname' => 'Vesper',
            'sell_price' => 2448,
            'unique_code' => 248,
            'cost_price' => 1500,
            'payment_fee' => 0,
            'net_profit' => 948,
            'payment_status' => Transaction::PAY_EXPIRED,
            'order_status' => Transaction::ORDER_PENDING,
            'payment_expired_at' => now()->subDay(),
        ]);

        Transaction::query()->create([
            'invoice_no' => 'INV-20261206-MYQ31B',
            'customer_phone' => $phone,
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '716976258',
            'server_id' => '8857',
            'nickname' => 'Vesper',
            'sell_price' => 18728,
            'unique_code' => 28,
            'cost_price' => 17000,
            'payment_fee' => 0,
            'net_profit' => 1728,
            'payment_status' => Transaction::PAY_EXPIRED,
            'order_status' => Transaction::ORDER_PENDING,
            'payment_expired_at' => now()->subDay(),
        ]);

        // 1. "gimana admin ? sudah di cek ?" escalates to Admin/CS instead of repeating EXPIRED status
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'adm-follow-1',
            'from' => $phone,
            'message' => 'gimana admin ? sudah di cek ?',
        ])->assertOk();

        $adminFollowReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('teruskan ke Admin/CS', $adminFollowReply);

        // 2. "nominal 2.448 dan 18.728 sudah ku payment" matches BOTH invoices & sends clear result
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'multi-pay-1',
            'from' => $phone,
            'message' => 'nominal 2.448 dan 18.728 sudah ku payment',
        ])->assertOk();

        $multiPayReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('INV-20261206-V1PLSP', $multiPayReply);
        $this->assertStringContainsString('INV-20261206-MYQ31B', $multiPayReply);
        $this->assertStringContainsString('HASIL CEK KLAIM PEMBAYARAN', $multiPayReply);

        $adminAlert = ChatLog::query()->where('phone', '628990001112')->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('KLAIM BAYAR MULTI-NOMINAL', $adminAlert);
    }

    public function test_multi_game_picker_auto_enables_for_multiple_games_and_auto_disables_when_only_one_game_is_active(): void
    {
        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
        ]);

        // Set up PUBG Mobile and Free Fire alongside default Mobile Legends WDP
        Product::query()->create([
            'code' => 'PMI60',
            'provider_code' => 'PMI60',
            'operator_name' => 'PUBG Mobile',
            'jenis_name' => 'PUBG Mobile ID',
            'name' => '60 UC',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 17120,
            'sell_price' => 18500,
            'is_active' => true,
            'show_in_bot' => true,
            'sort_order' => 10,
        ]);

        Product::query()->create([
            'code' => 'FF70',
            'provider_code' => 'FF70',
            'operator_name' => 'Free Fire',
            'jenis_name' => 'Free Fire',
            'name' => '70 Diamonds',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 9000,
            'sell_price' => 10000,
            'is_active' => true,
            'show_in_bot' => true,
            'sort_order' => 20,
        ]);

        $phone = '6281200001111';

        // 1. Multiple games active -> "menu" automatically presents Game Selection Menu
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'mg-1',
            'from' => $phone,
            'message' => 'menu',
        ])->assertOk();

        $session = BotSession::query()->where('phone', $phone)->firstOrFail();
        $this->assertSame(BotSession::STATE_SELECT_GAME, $session->state);

        $reply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('PILIH GAME TOPUP', $reply);
        $this->assertStringContainsString('Mobile Legends', $reply);
        $this->assertStringContainsString('PUBG Mobile', $reply);
        $this->assertStringContainsString('Free Fire', $reply);

        // 2. Disable PUBG & FF from Bot WA -> only Mobile Legends remains -> "menu" skips game picker automatically
        Product::query()->whereIn('operator_name', ['PUBG Mobile', 'Free Fire'])->update(['show_in_bot' => false]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'mg-2',
            'from' => $phone,
            'message' => 'menu',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(BotSession::STATE_AWAITING_CHECK_ID, $session->state);

        $mlOnlyReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringNotContainsString('PILIH GAME TOPUP', $mlOnlyReply);

        // 3. Switch only PUBG Mobile active in Bot WA -> "menu" goes straight to PUBG pricelist without picker
        Product::query()->where('code', 'WDP')->update(['show_in_bot' => false]);
        Product::query()->where('code', 'PMI60')->update(['show_in_bot' => true]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'mg-3',
            'from' => $phone,
            'message' => 'menu',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(BotSession::STATE_SELECT_PRODUCT, $session->state);

        $pubgOnlyReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringNotContainsString('PILIH GAME TOPUP', $pubgOnlyReply);
        $this->assertStringContainsString('PUBG MOBILE', $pubgOnlyReply);
        $this->assertStringContainsString('60 UC', $pubgOnlyReply);
    }

    public function test_pubg_mobile_single_player_id_full_order_and_vipayment_dispatch(): void
    {
        $vipCalls = [];

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
            'https://tripay.co.id/api-sandbox/transaction/create' => Http::response([
                'success' => true,
                'data' => [
                    'reference' => 'DEV-PUBG-777',
                    'qr_url' => 'https://tripay.co.id/qr/DEV-PUBG-777.png',
                    'checkout_url' => 'https://tripay.co.id/checkout/DEV-PUBG-777',
                    'expired_time' => now()->addMinutes(15)->timestamp,
                    'total_fee' => 300,
                ],
            ], 200),
            'https://vip-reseller.co.id/api/game-feature' => function ($request) use (&$vipCalls) {
                if (($request['type'] ?? '') === 'service-stock') {
                    return Http::response([
                        'result' => true,
                        'data' => ['code' => 'PMI60', 'status' => 'available'],
                    ], 200);
                }

                $vipCalls[] = $request->data();

                return Http::response([
                    'result' => true,
                    'data' => [
                        'trxid' => 'VP-PUBG-1',
                        'status' => 'waiting',
                        'note' => '',
                        'price' => 17120,
                    ],
                    'message' => 'Pesanan berhasil, pesanan akan diproses.',
                ], 200);
            },
        ]);

        Product::query()->create([
            'code' => 'PMI60',
            'provider_code' => 'PMI60',
            'operator_name' => 'PUBG Mobile',
            'jenis_name' => 'PUBG Mobile ID',
            'name' => '60 UC',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 17120,
            'sell_price' => 18500,
            'is_active' => true,
            'show_in_bot' => true,
            'sort_order' => 10,
        ]);

        $phone = '62895404008743';

        // 1. User types "menu" -> selects "2" (PUBG Mobile)
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pubg-1',
            'from' => $phone,
            'message' => 'menu',
        ])->assertOk();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pubg-2',
            'from' => $phone,
            'message' => '2',
        ])->assertOk();

        $session = BotSession::query()->where('phone', $phone)->firstOrFail();
        $this->assertSame(BotSession::STATE_SELECT_PRODUCT, $session->state);
        $this->assertSame('PUBG Mobile', $session->context['selected_game']);

        // 2. Select item "1" -> asks Player ID (not Server ID)
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pubg-3',
            'from' => $phone,
            'message' => '1',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(BotSession::STATE_AWAITING_GAME_ID, $session->state);
        $askIdReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('Player ID', $askIdReply);

        // 3. Send single Player ID without Server ID
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pubg-4',
            'from' => $phone,
            'message' => '5123456789',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(BotSession::STATE_CONFIRM_ORDER, $session->state);
        $this->assertSame('5123456789', $session->context['game_id']);
        $this->assertSame('', $session->context['server_id']);

        $confirmMsg = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('PUBG Mobile', $confirmMsg);
        $this->assertStringContainsString('5123456789', $confirmMsg);
        $this->assertStringNotContainsString('5123456789 ()', $confirmMsg);

        // 4. Confirm order with "YA"
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'pubg-5',
            'from' => $phone,
            'message' => 'YA',
        ])->assertOk();

        $trx = Transaction::query()->firstOrFail();
        $this->assertSame('PMI60', $trx->product_code);
        $this->assertSame('5123456789', $trx->game_id);
        $this->assertSame('', $trx->server_id);
        $this->assertSame('UNPAID', $trx->payment_status);

        // 5. Tripay callback dispatches VIPayment without get-nickname or empty data_zone param
        $tripayPayload = json_encode([
            'merchant_ref' => $trx->invoice_no,
            'reference' => 'DEV-PUBG-777',
            'status' => 'PAID',
            'total_fee' => 300,
        ]);
        $validSig = hash_hmac('sha256', $tripayPayload, 'test-tripay-private');

        $this->call('POST', '/api/webhooks/tripay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CALLBACK_EVENT' => 'payment_status',
            'HTTP_X_CALLBACK_SIGNATURE' => $validSig,
        ], $tripayPayload)->assertOk();

        $this->assertCount(1, $vipCalls);
        $this->assertSame('order', $vipCalls[0]['type']);
        $this->assertSame('PMI60', $vipCalls[0]['service']);
        $this->assertSame('5123456789', $vipCalls[0]['data_no']);
        $this->assertArrayNotHasKey('data_zone', $vipCalls[0]);
    }

    public function test_arbitrary_new_game_and_token_search_work_without_code_changes(): void
    {
        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
        ]);

        Product::query()->create([
            'code' => 'PMI325',
            'provider_code' => 'PMI325',
            'operator_name' => 'PUBG Mobile',
            'jenis_name' => 'PUBG Mobile ID',
            'name' => '325 (300+25) UC',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 86000,
            'sell_price' => 88000,
            'is_active' => true,
            'show_in_bot' => true,
            'sort_order' => 10,
        ]);

        Product::query()->create([
            'code' => 'VAL125',
            'provider_code' => 'VAL125',
            'operator_name' => 'Valorant',
            'jenis_name' => 'Valorant Point',
            'name' => '125 Points',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 14000,
            'sell_price' => 15500,
            'is_active' => true,
            'show_in_bot' => true,
            'sort_order' => 11,
        ]);

        $phone = '6285511223344';

        // 1. Multi-token search "cari 325 uc" finds "325 (300+25) UC" without requiring MLBB ID verification
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'newgame-1',
            'from' => $phone,
            'message' => 'cari 325 uc',
        ])->assertOk();

        $searchReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('325 (300+25) UC', $searchReply);

        // 2. Direct shortcut for arbitrary game "valorant" opens Valorant menu and accepts Riot ID format
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'newgame-2',
            'from' => $phone,
            'message' => 'valorant',
        ])->assertOk();

        $valoMenu = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('125 Points', $valoMenu);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'newgame-3',
            'from' => $phone,
            'message' => '1',
        ])->assertOk();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'newgame-4',
            'from' => $phone,
            'message' => 'ProPlayer#ID1',
        ])->assertOk();

        $session = BotSession::query()->where('phone', $phone)->firstOrFail();
        $this->assertSame(BotSession::STATE_CONFIRM_ORDER, $session->state);
        $this->assertSame('ProPlayer#ID1', $session->context['game_id']);
        $this->assertSame('', $session->context['server_id']);
    }

    public function test_bot_redirects_to_maintenance_message_when_all_bot_products_are_disabled(): void
    {
        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
        ]);

        Product::query()->update(['show_in_bot' => false]);

        $phone = '6281999888777';

        // 1. Greeting and menu both redirect to configured maintenance text instead of fake game menus
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'empty-1',
            'from' => $phone,
            'message' => 'p',
        ])->assertOk();

        $greetingReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('sedang dalam pemeliharaan', $greetingReply);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'empty-2',
            'from' => $phone,
            'message' => 'menu',
        ])->assertOk();

        $menuReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('sedang dalam pemeliharaan', $menuReply);

        // 2. Customer asking for CS/admin still goes through cleanly
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'empty-3',
            'from' => $phone,
            'message' => 'admin',
        ])->assertOk();

        $adminReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('teruskan ke Admin/CS', $adminReply);
    }
}
