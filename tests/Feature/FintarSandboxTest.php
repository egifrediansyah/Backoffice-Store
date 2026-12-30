<?php

namespace Tests\Feature;

use App\Jobs\ProcessVipaymentOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Models\AppSetting;
use App\Models\BotSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class FintarSandboxTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '628111111111';

    private const CHECKOUT_URL = 'https://app.fintar.id/p/fake-token';

    private const CHECKOUT_ID = 'payreq_demo';

    private const WEBHOOK = '/api/webhooks/fintar-sandbox';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.driver' => 'baileys',
            'services.baileys.webhook_secret' => 'fake-gateway-secret',
            'services.baileys.bot_phone' => '',
            'services.fintar_sandbox.enabled' => true,
            'services.fintar_sandbox.phone' => '08111111111',
            'services.fintar_sandbox.api_key' => 'ft_test_fixture',
            'services.fintar_sandbox.webhook_secret' => 'fake-fintar-secret',
        ]);

        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_demo_checkout_and_signed_confirmation_do_not_create_a_real_order(): void
    {
        $ref = $this->startCheckout();

        Queue::assertPushed(SendWhatsappJob::class, fn ($job) => $job->phone === self::PHONE
            && str_contains($job->message, self::CHECKOUT_URL)
            && str_contains($job->message, '123456789'));

        $event = $this->paidEvent($ref);
        $this->sendEvent($event, rotated: true)->assertNoContent();
        $this->sendEvent($event)->assertNoContent();
        $this->sendEvent(array_replace($event, ['id' => 'evt_second']))->assertNoContent();

        Queue::assertPushed(SendWhatsappJob::class, 4);
        Queue::assertPushed(SendWhatsappJob::class, fn ($job) => $job->phone === self::PHONE
            && str_contains($job->message, 'Pembayaran diterima')
            && str_contains($job->message, 'tidak ada top-up sungguhan'));
        Queue::assertNotPushed(ProcessVipaymentOrderJob::class);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_only_a_current_signed_sandbox_event_for_the_known_checkout_confirms(): void
    {
        $event = $this->paidEvent($this->startCheckout());

        $this->sendEvent($event, secret: 'wrong-secret')->assertForbidden();
        $this->sendEvent($event, offset: -301)->assertForbidden();
        $this->sendEvent($event, offset: 301)->assertForbidden();
        $this->sendEvent(array_replace($event, ['livemode' => true]))->assertNoContent();
        $this->sendEvent(array_replace($event, ['livemode' => 'false']))->assertNoContent();
        $this->sendEvent(array_replace($event, ['type' => 'payment.expired']))->assertNoContent();

        foreach ([
            'external_id' => 'demo-'.Str::uuid(),
            'payment_request_id' => 'payreq_other',
            'amount' => 20000,
            'currency' => 'USD',
            'status' => 'pending',
        ] as $field => $value) {
            $mismatch = $event;
            $mismatch['data'][$field] = $value;
            $this->sendEvent($mismatch)->assertNoContent();
        }

        config(['services.fintar_sandbox.phone' => '628222222222']);
        $this->sendEvent($event)->assertNoContent();
        Queue::assertPushed(SendWhatsappJob::class, 3);
        Queue::assertNotPushed(ProcessVipaymentOrderJob::class);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_demo_is_disabled_or_blocked_for_other_or_unauthenticated_senders(): void
    {
        $this->sendCommand(['from' => '628222222222'])->assertOk();
        $this->sendCommand(secret: 'wrong')->assertForbidden();

        config(['services.baileys.webhook_secret' => '']);
        $this->sendCommand()->assertOk();
        config(['services.baileys.webhook_secret' => 'fake-gateway-secret', 'services.whatsapp.driver' => 'starsender']);
        $this->sendCommand()->assertOk();
        config(['services.whatsapp.driver' => 'baileys', 'services.fintar_sandbox.enabled' => false]);
        $this->sendCommand()->assertOk();
        $this->postJson(self::WEBHOOK)->assertNotFound();
        config(['services.fintar_sandbox.enabled' => true, 'services.fintar_sandbox.api_key' => 'ft_live_fixture']);
        $this->sendCommand()->assertOk();
        $this->postJson(self::WEBHOOK)->assertNotFound();

        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_demo_respects_bot_pause_and_maintenance(): void
    {
        BotSession::query()->create(['phone' => self::PHONE, 'state' => BotSession::STATE_IDLE, 'is_bot_paused' => true, 'paused_at' => now()]);
        $this->sendCommand()->assertOk();
        Queue::assertNothingPushed();

        BotSession::query()->where('phone', self::PHONE)->update(['is_bot_paused' => false]);
        AppSetting::setMany(['bot_maintenance_mode' => '1']);
        $this->sendCommand()->assertOk();

        Http::assertNothingSent();
        Queue::assertPushed(SendWhatsappJob::class, 1);
    }

    public function test_checkout_link_is_not_shared_for_live_responses_or_non_fintar_urls(): void
    {
        $overrides = [['livemode' => true], ['checkout_url' => 'https://example.com/p/fake-token']];
        Http::fake(['https://api.fintar.id/v1/transactions' => function (Request $request) use (&$overrides) {
            return Http::response(array_replace($this->checkoutResponse($request), array_shift($overrides)));
        }]);

        $this->completeDemo();
        $this->completeDemo();

        Queue::assertPushed(SendWhatsappJob::class, 6);
        Queue::assertNotPushed(SendWhatsappJob::class, fn ($job) => str_contains($job->message, 'https://'));
    }

    public function test_demo_requires_a_package_and_exact_dummy_details(): void
    {
        $this->sendCommand()->assertOk();
        $this->sendCommand(['message' => '9'])->assertOk();
        $this->sendCommand(['message' => '2'])->assertOk();
        $this->sendCommand(['message' => '987654321 9999'])->assertOk();
        $this->sendCommand(['message' => '123456789 1234'], secret: 'wrong')->assertForbidden();
        Http::assertNothingSent();

        Http::fake(['https://api.fintar.id/v1/transactions' => fn (Request $request) => Http::response($this->checkoutResponse($request), 201)]);
        $this->sendCommand(['message' => '123456789 1234'])->assertOk();
        Http::assertSentCount(1);
        [$request] = Http::recorded()->first();
        $this->assertSame(['name' => 'MLBB 86 Diamond (Demo)', 'price' => 20000, 'quantity' => 1], $request['order_items'][0]);
        $this->assertSame(BotSession::STATE_IDLE, BotSession::query()->where('phone', self::PHONE)->value('state'));

        $event = $this->paidEvent($request['external_id']);
        $this->sendEvent($event)->assertNoContent();
        Queue::assertNotPushed(SendWhatsappJob::class, fn ($job) => str_contains($job->message, 'Pembayaran diterima'));

        $event['data']['amount'] = 20000;
        $this->sendEvent($event)->assertNoContent();
        Queue::assertPushed(SendWhatsappJob::class, fn ($job) => str_contains($job->message, 'Pembayaran diterima'));
        Queue::assertNotPushed(ProcessVipaymentOrderJob::class);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_demo_can_be_cancelled_and_expires_without_a_checkout(): void
    {
        $this->sendCommand()->assertOk();
        $this->sendCommand(['message' => '1'])->assertOk();
        $this->sendCommand(['message' => 'batal demo'])->assertOk();
        $this->sendCommand(['message' => '123456789 1234'])->assertOk();
        Queue::assertPushed(SendWhatsappJob::class, fn ($job) => $job->message === 'Demo Fintar dibatalkan.');

        $this->sendCommand()->assertOk();
        $this->sendCommand(['message' => '1'])->assertOk();
        $this->travel(11)->minutes();
        $this->sendCommand(['message' => '123456789 1234'])->assertOk();

        Http::assertNothingSent();
        Queue::assertNotPushed(ProcessVipaymentOrderJob::class);
        $this->assertDatabaseCount('transactions', 0);
    }

    private function completeDemo(): void
    {
        $this->sendCommand()->assertOk();
        $this->sendCommand(['message' => '1'])->assertOk();
        $this->sendCommand(['message' => '123456789 1234'])->assertOk();
    }

    private function startCheckout(): string
    {
        Http::fake(['https://api.fintar.id/v1/transactions' => fn (Request $request) => Http::response($this->checkoutResponse($request), 201)]);

        $this->completeDemo();

        Http::assertSentCount(1);
        [$request] = Http::recorded()->first();
        $reference = $request['external_id'];
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer ft_test_fixture'));
        $this->assertTrue($request->hasHeader('Idempotency-Key', $reference));
        $this->assertSame(10000, $request['order_items'][0]['price']);

        return $reference;
    }

    private function checkoutResponse(Request $request): array
    {
        return [
            'id' => self::CHECKOUT_ID,
            'external_id' => $request['external_id'],
            'amount' => $request['order_items'][0]['price'],
            'status' => 'pending',
            'livemode' => false,
            'checkout_url' => self::CHECKOUT_URL,
        ];
    }

    private function sendCommand(array $overrides = [], string $secret = 'fake-gateway-secret'): TestResponse
    {
        return $this->postJson('/api/webhooks/baileys', $overrides + [
            'from' => self::PHONE.'@s.whatsapp.net',
            'id' => (string) Str::uuid(),
            'message' => 'demo fintar',
        ], ['X-Webhook-Secret' => $secret]);
    }

    private function paidEvent(string $ref): array
    {
        return [
            'id' => 'evt_demo',
            'type' => 'payment.paid',
            'livemode' => false,
            'data' => [
                'external_id' => $ref,
                'payment_request_id' => self::CHECKOUT_ID,
                'amount' => 10000,
                'currency' => 'IDR',
                'status' => 'succeeded',
            ],
        ];
    }

    private function sendEvent(array $event, string $secret = 'fake-fintar-secret', int $offset = 0, bool $rotated = false): TestResponse
    {
        $body = json_encode($event, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $timestamp = now()->timestamp + $offset;
        $digest = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        return $this->call('POST', self::WEBHOOK, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_FINTAR_SIGNATURE_V1' => 't='.$timestamp.($rotated ? ',v1=invalid' : '').',v1='.$digest,
        ], $body);
    }
}
