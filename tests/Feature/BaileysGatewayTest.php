<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsappJob;
use App\Models\AppSetting;
use App\Models\BotSession;
use App\Models\ChatLog;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BaileysGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.driver', 'baileys');
        config()->set('services.baileys.base_url', 'http://127.0.0.1:3100');
        config()->set('services.baileys.secret', 'gw-secret-test');
        config()->set('services.baileys.webhook_secret', 'wh-secret-test');
        config()->set('services.baileys.bot_phone', '62895636353198');
        config()->set('services.gemini.enabled', false);
    }

    public function test_baileys_driver_sends_text_and_media_via_bridge_and_logs_chat(): void
    {
        Http::fake([
            'http://127.0.0.1:3100/send' => Http::response([
                'success' => true,
                'message' => 'Success sent message',
                'data' => ['id' => 'BAE5001', 'jid' => '628123456789@s.whatsapp.net'],
            ], 200),
        ]);

        SendWhatsappJob::dispatchSync('08123456789', 'Halo dari Baileys!');
        SendWhatsappJob::dispatchSync('08123456789', 'Scan QR ya', 'https://example.com/qris.jpg', 'BOT');

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => $request->header('X-Gateway-Secret')[0] === 'gw-secret-test'
            && $request['messageType'] === 'media'
            && $request['file'] === 'https://example.com/qris.jpg');

        $this->assertDatabaseHas('chat_logs', [
            'phone' => '628123456789',
            'direction' => 'OUT',
            'message' => 'Halo dari Baileys!',
            'external_message_id' => 'BAE5001',
        ]);
    }

    public function test_baileys_webhook_processes_incoming_message_and_replies_via_baileys(): void
    {
        Product::query()->create([
            'code' => 'MLAWP1',
            'provider_code' => 'MLAWP1',
            'name' => '1x Weekly Diamond Pass',
            'category' => 'membership',
            'cost_price' => 31314,
            'sell_price' => 32700,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Http::fake([
            'http://127.0.0.1:3100/send' => Http::response([
                'success' => true,
                'data' => ['id' => 'BAE-REPLY-1'],
            ], 200),
        ]);

        $this->withHeader('X-Webhook-Secret', 'wh-secret-test')
            ->postJson('/api/webhooks/baileys', [
                'id' => 'IN-BAE-1',
                'from' => '6289911223344',
                'message' => 'menu',
                'pushName' => 'Andi',
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->assertDatabaseHas('webhook_logs', [
            'source' => 'baileys',
            'reference' => '6289911223344',
        ]);

        $this->assertDatabaseHas('chat_logs', [
            'phone' => '6289911223344',
            'direction' => 'OUT',
            'external_message_id' => 'BAE-REPLY-1',
        ]);
    }

    public function test_unmatched_media_is_logged_and_alerts_admin_without_replying_to_senders(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        AppSetting::setMany(['admin_whatsapp_phones' => '628111111111']);

        $firstSender = '628222222222';
        $secondSender = '628333333333';
        $sendMedia = function (string $id, string $phone): void {
            $this->postJson('/api/webhooks/baileys', [
                'id' => $id,
                'from' => $phone,
                'file' => 'baileys://media/'.$id,
            ], ['X-Webhook-Secret' => 'wh-secret-test'])->assertOk();
        };

        $sendMedia('MEDIA-1', $firstSender);
        $sendMedia('MEDIA-2', $firstSender);
        $sendMedia('MEDIA-3', $secondSender);

        Queue::assertNotPushed(SendWhatsappJob::class, fn ($job) => in_array($job->phone, [$firstSender, $secondSender], true));
        Queue::assertPushed(SendWhatsappJob::class, 3);
        $this->assertCount(3, Queue::pushed(SendWhatsappJob::class, fn ($job) => $job->phone === '628111111111'));
        $this->assertDatabaseHas('chat_logs', [
            'external_message_id' => 'MEDIA-2',
            'direction' => 'IN',
            'media_url' => 'baileys://media/MEDIA-2',
        ]);

        Http::assertNothingSent();
    }

    public function test_baileys_webhook_rejects_invalid_secret_and_ignores_group_or_from_me(): void
    {
        $this->postJson('/api/webhooks/baileys', [
            'id' => 'BAD-1',
            'from' => '628111111111',
            'message' => 'halo',
        ])->assertStatus(403);

        $this->withHeader('X-Webhook-Secret', 'wh-secret-test')
            ->postJson('/api/webhooks/baileys', [
                'id' => 'GRP-1',
                'from' => '120363000000@g.us',
                'message' => 'menu',
                'isGroup' => true,
            ])
            ->assertOk()
            ->assertJson(['ignored' => true]);

        $this->withHeader('X-Webhook-Secret', 'wh-secret-test')
            ->postJson('/api/webhooks/baileys', [
                'id' => 'SELF-1',
                'from' => '628111111111',
                'message' => 'menu',
                'fromMe' => true,
            ])
            ->assertOk()
            ->assertJson(['ignored' => true]);

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'SS-DUP-1',
            'from' => '628111111111',
            'message' => 'menu',
        ])
            ->assertOk()
            ->assertJson(['ignored' => true]);
    }

    public function test_admin_whatsapp_gateway_page_displays_qr_and_controls(): void
    {
        Http::fake([
            'http://127.0.0.1:3100/status' => Http::response([
                'ok' => true,
                'status' => 'qr',
                'phone' => null,
                'name' => null,
                'qr_data_url' => 'data:image/png;base64,SAMPLEQR',
                'last_error' => null,
                'webhook_url' => 'http://mlbb-wa-topup.test/api/webhooks/baileys',
            ], 200),
            'http://127.0.0.1:3100/restart' => Http::response([
                'success' => true,
                'message' => 'Koneksi Baileys dimulai ulang.',
            ], 200),
            'http://127.0.0.1:3100/logout' => Http::response([
                'success' => true,
                'message' => 'Sesi WhatsApp di-reset, QR baru sedang dibuat.',
            ], 200),
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->get('/admin/whatsapp')
            ->assertOk()
            ->assertSee('MENUNGGU SCAN QR')
            ->assertSee('data:image/png;base64,SAMPLEQR');

        $this->actingAs($admin)
            ->post('/admin/whatsapp/restart')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($admin)
            ->post('/admin/whatsapp/logout')
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_live_inbox_shows_latest_messages_when_chat_exceeds_100_rows(): void
    {
        $phone = '62895404008743';
        BotSession::query()->create([
            'phone' => $phone,
            'customer_name' => 'Pembeli Ramai',
            'state' => BotSession::STATE_IDLE,
        ]);

        for ($i = 1; $i <= 105; $i++) {
            ChatLog::query()->create([
                'phone' => $phone,
                'direction' => 'IN',
                'sender_type' => 'USER',
                'message' => "Pesan ke-{$i}",
            ]);
        }

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->get('/admin/inbox?phone='.$phone)
            ->assertOk()
            ->assertSee('data-live-zone="inbox-messages"', false)
            ->assertSee('Pesan ke-105');
    }

    public function test_incoming_baileys_image_is_saved_and_displayed_in_live_inbox(): void
    {
        Storage::fake('public');
        config()->set('services.baileys.webhook_secret', 'wh-secret-test');
        config()->set('services.whatsapp.driver', 'baileys');

        $phone = '62895404008743';
        $pngBase64 = base64_encode('fake-png-bytes');

        $this->withHeader('X-Webhook-Secret', 'wh-secret-test')
            ->postJson('/api/webhooks/baileys', [
                'id' => 'IMG-1',
                'from' => $phone,
                'message' => 'bukti tf min',
                'media_base64' => $pngBase64,
                'media_mime' => 'image/png',
            ])
            ->assertOk();

        $chat = ChatLog::query()->where('phone', $phone)->where('direction', 'IN')->latest('id')->firstOrFail();
        $this->assertStringStartsWith('/storage/chat-media/', (string) $chat->media_url);
        $this->assertStringEndsWith('.png', (string) $chat->media_url);

        $storedRelativePath = ltrim(str_replace('/storage/', '', (string) $chat->media_url), '/');
        Storage::disk('public')->assertExists($storedRelativePath);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->get('/admin/inbox?phone='.$phone)
            ->assertOk()
            ->assertSee($chat->media_url)
            ->assertSee('<img src="'.$chat->media_url.'"', false);
    }

    public function test_chat_media_prune_command_deletes_old_files_and_compresses_large_images(): void
    {
        Storage::fake('public');
        config()->set('services.baileys.webhook_secret', 'wh-secret-test');
        config()->set('services.whatsapp.driver', 'baileys');

        $phone = '62895404008743';

        // 1. Real oversized PNG (1600x900) gets downscaled & JPEG-compressed when received
        if (function_exists('imagecreatetruecolor')) {
            $img = imagecreatetruecolor(1600, 900);
            ob_start();
            imagepng($img, null, 0);
            $rawPng = (string) ob_get_clean();
            imagedestroy($img);

            $this->withHeader('X-Webhook-Secret', 'wh-secret-test')
                ->postJson('/api/webhooks/baileys', [
                    'id' => 'IMG-BIG-1',
                    'from' => $phone,
                    'message' => 'screenshot hd',
                    'media_base64' => base64_encode($rawPng),
                    'media_mime' => 'image/png',
                ])
                ->assertOk();

            $freshChat = ChatLog::query()->where('external_message_id', 'IMG-BIG-1')->firstOrFail();
            $this->assertStringEndsWith('.jpg', (string) $freshChat->media_url);
            $freshPath = ltrim(str_replace('/storage/', '', (string) $freshChat->media_url), '/');
            $this->assertLessThan(strlen($rawPng), Storage::disk('public')->size($freshPath));
        }

        // 2. Old file (>30 days) gets pruned while recent file stays intact
        $oldDate = now()->subDays(35);
        $oldPath = 'chat-media/'.$oldDate->format('Ymd').'/oldproof123456.jpg';
        Storage::disk('public')->put($oldPath, 'old-image-bytes');

        $oldChat = ChatLog::query()->create([
            'phone' => $phone,
            'direction' => 'IN',
            'sender_type' => 'USER',
            'message' => 'bukti bulan lalu',
            'media_url' => '/storage/'.$oldPath,
        ]);
        $oldChat->forceFill(['created_at' => $oldDate])->save();

        $recentPath = 'chat-media/'.now()->format('Ymd').'/recentproof123.jpg';
        Storage::disk('public')->put($recentPath, 'recent-image-bytes');

        $this->artisan('chat-media:prune', ['--days' => 30])
            ->assertSuccessful();

        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($recentPath);
        $this->assertSame('pruned://expired', $oldChat->fresh()->media_url);

        $admin = User::factory()->create();
        $this->actingAs($admin)
            ->get('/admin/inbox?phone='.$phone)
            ->assertOk()
            ->assertSee('Gambar lama sudah dibersihkan otomatis');
    }
}
