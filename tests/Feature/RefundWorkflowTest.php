<?php

namespace Tests\Feature;

use App\Jobs\ProcessVipaymentOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Models\BotSession;
use App\Models\ChatLog;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WebhookLog;
use App\Services\VipaymentService;
use App\Services\VipaymentStatusSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RefundWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const Destination = ['provider' => 'DANA', 'account_number' => '081234567890', 'account_holder' => 'Budi'];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'services.whatsapp.driver' => 'starsender',
            'services.starsender.webhook_secret' => '',
            'services.starsender.bot_phone' => '628999999999',
            'services.whatsapp.admin_phones' => [],
        ]);

        Queue::fake();
    }

    public function test_bot_requires_complete_data_and_records_it_only_for_the_selected_invoice_and_phone(): void
    {
        $transaction = $this->failedTransaction('TARGET');
        $other = $this->failedTransaction('OTHER');
        $phone = $transaction->customer_phone;
        app(VipaymentStatusSyncService::class)->dispatchFailureNotification($transaction);
        $this->sendMessage($phone, '2');
        $this->sendMessage($phone, '081234567890');
        $this->sendMessage($phone, 'DANA | 081234567890 |');
        $this->assertSame(BotSession::STATE_AWAITING_REFUND_ACCOUNT, BotSession::query()->where('phone', $phone)->firstOrFail()->state);
        $this->assertNull($transaction->fresh()->refundDestination());

        $message = 'DANA | 081234567890 | Budi';
        $this->sendMessage($phone, $message, $other->invoice_no);
        $this->sendMessage('628113334445', $message, $transaction->invoice_no);
        $this->assertNull($transaction->fresh()->refundDestination());
        $this->assertNull($other->fresh()->refundDestination());

        $this->sendMessage($phone, $message, $transaction->invoice_no);
        $this->sendMessage($phone, 'BCA | 081234567891 | Dedi', $transaction->invoice_no);
        $transaction->refresh();

        $this->assertSame(self::Destination, $transaction->refundDestination());
        $this->assertStringNotContainsString('081234567890', $transaction->getRawOriginal('refund_destination'));
        $this->assertArrayNotHasKey('refund_destination', $transaction->toArray());
        $this->assertSame('Supplier gagal', $transaction->fail_reason);
        $this->assertSame(Transaction::PAY_PAID, $transaction->payment_status);
        $this->assertNull($other->fresh()->refundDestination());
        $this->assertSame('[Data tujuan refund disembunyikan]', ChatLog::query()->latest('id')->firstOrFail()->message);
        $this->assertStringNotContainsString('081234567891', json_encode(WebhookLog::query()->latest('id')->firstOrFail()->payload));
        Queue::assertNotPushed(SendWhatsappJob::class, fn (SendWhatsappJob $job): bool => str_contains($job->message, 'REFUND BERHASIL'));
    }

    public function test_backoffice_requires_destination_and_exposes_it_only_to_authorized_operators(): void
    {
        $transaction = $this->failedTransaction('ADMIN');
        $owner = User::factory()->create(['role' => User::ROLE_OWNER]);
        $viewer = User::factory()->create(['role' => User::ROLE_CS, 'permissions' => ['transactions.view']]);
        $web = route('admin.transactions.show', $transaction);
        $api = route('api.v1.backoffice.transactions.show', $transaction);
        $refund = route('api.v1.backoffice.transactions.refund', $transaction);

        $this->actingAs($owner)->from($web)->post(route('admin.transactions.refund', $transaction))->assertRedirect($web)->assertSessionHas('error');
        $this->actingAs($owner, 'sanctum')->getJson($api)->assertOk()->assertJsonPath('can_confirm_refund', false);
        $this->postJson($refund)->assertUnprocessable();
        Queue::assertNothingPushed();

        $transaction->update(['refund_destination' => self::Destination]);
        $this->getJson($api)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('refund_destination.account_number', '081234567890')
            ->assertJsonPath('can_confirm_refund', true);
        $this->getJson(route('api.v1.backoffice.transactions.index'))->assertOk()->assertDontSee('081234567890');
        $this->postJson(route('api.v1.backoffice.transactions.retry', $transaction))->assertUnprocessable();
        Queue::assertNotPushed(ProcessVipaymentOrderJob::class);
        Http::fake();
        (new ProcessVipaymentOrderJob($transaction->id))->handle(app(VipaymentService::class), app(VipaymentStatusSyncService::class));
        Http::assertNothingSent();

        $this->actingAs($viewer, 'web')->get($web)->assertOk()->assertDontSee('081234567890');
        $this->actingAs($viewer, 'sanctum')->getJson($api)->assertOk()->assertJsonMissingPath('refund_destination')->assertJsonMissingPath('can_confirm_refund');
        $this->postJson($refund)->assertForbidden();
        $this->actingAs($owner, 'web')->get($web)->assertOk()->assertSee('081234567890')->assertSee('Konfirmasi Transfer Refund');

        $this->from($web)->post(route('admin.transactions.refund', $transaction))->assertRedirect($web)->assertSessionHas('success');
        $this->actingAs($owner, 'sanctum')->postJson($refund)->assertUnprocessable();
        $this->getJson($api)->assertOk()->assertJsonPath('can_confirm_refund', false);
        $transaction->refresh();
        $this->assertSame(Transaction::PAY_REFUNDED, $transaction->payment_status);
        $this->assertNotNull($transaction->refunded_at);
        $this->assertSame(0, $transaction->net_profit);
        $this->assertSame('Supplier gagal', $transaction->fail_reason);
        Queue::assertPushed(SendWhatsappJob::class, 1);
        Queue::assertPushed(SendWhatsappJob::class, fn (SendWhatsappJob $job): bool => $job->phone === $transaction->customer_phone
            && $job->senderType === 'ADMIN'
            && str_contains($job->message, '💸 *REFUND BERHASIL*')
            && str_contains($job->message, $transaction->invoice_no)
            && str_contains($job->message, 'Rp49.416')
            && str_contains($job->message, 'DANA')
            && str_contains($job->message, 'Budi')
            && str_contains($job->message, '••••••••7890')
            && ! str_contains($job->message, '081234567890'));
    }

    public function test_partial_success_cannot_be_confirmed_as_a_full_refund(): void
    {
        $transaction = $this->failedTransaction('PARTIAL');
        $transaction->update([
            'refund_destination' => self::Destination,
            'quantity' => 2,
            'unit_results' => [
                1 => ['status' => Transaction::ORDER_SUCCESS],
                2 => ['status' => Transaction::ORDER_FAILED],
            ],
        ]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]), 'sanctum')
            ->getJson(route('api.v1.backoffice.transactions.show', $transaction))
            ->assertOk()->assertJsonPath('can_confirm_refund', false);
        $this->postJson(route('api.v1.backoffice.transactions.refund', $transaction))->assertUnprocessable();
        $this->assertSame(Transaction::PAY_PAID, $transaction->fresh()->payment_status);
        Queue::assertNothingPushed();
    }

    public function test_legacy_refund_instructions_are_safe_and_permission_gated_in_v1(): void
    {
        Http::fake();
        $transaction = $this->failedTransaction('LEGACY');
        $transaction->update(['fail_reason' => 'Purchase limit | pembeli minta refund: BANK UJI 0000000000 a.n. Fixture']);
        $detail = route('api.v1.backoffice.transactions.show', $transaction);
        $instructions = route('api.v1.backoffice.transactions.refund-instructions', $transaction);
        $viewer = User::factory()->create(['role' => User::ROLE_CS, 'permissions' => ['transactions.view']]);
        $owner = User::factory()->create(['role' => User::ROLE_OWNER]);

        $this->actingAs($viewer, 'sanctum')->getJson($detail)->assertOk()
            ->assertJsonPath('data.fail_reason', 'Purchase limit')
            ->assertJsonPath('data.has_legacy_refund_request', true)
            ->assertJsonMissingPath('legacy_refund_destination')
            ->assertJsonMissingPath('can_send_refund_instructions')
            ->assertDontSee('0000000000');
        $this->postJson($instructions)->assertForbidden();

        $this->actingAs($owner, 'sanctum')->getJson(route('api.v1.backoffice.transactions.index'))->assertOk()
            ->assertJsonPath('data.0.fail_reason', 'Purchase limit')
            ->assertJsonPath('data.0.refund_status_label', 'Pembeli meminta pengembalian dana. Belum tercatat sebagai selesai.')
            ->assertDontSee('0000000000');
        $this->getJson($detail)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('can_send_refund_instructions', true)->assertJsonPath('can_confirm_refund', false)
            ->assertJsonPath('legacy_refund_destination.Nomor rekening / HP', '0000000000');
        $this->postJson(route('api.v1.backoffice.transactions.retry', $transaction))->assertUnprocessable();
        $this->postJson(route('api.v1.backoffice.transactions.switch-retry', $transaction), ['product_id' => $transaction->product_id])->assertUnprocessable();
        $this->postJson(route('api.v1.backoffice.transactions.refund', $transaction))->assertUnprocessable();
        $web = route('admin.transactions.show', $transaction);
        $this->actingAs($owner, 'web')->from($web)->post(route('admin.transactions.retry', $transaction))
            ->assertRedirect($web)->assertSessionHas('error');
        $this->assertTrue($transaction->fresh()->hasLegacyRefundRequest());
        $this->actingAs($owner, 'sanctum');
        (new ProcessVipaymentOrderJob($transaction->id))->handle(app(VipaymentService::class), app(VipaymentStatusSyncService::class));
        Http::assertNothingSent();
        Queue::assertNothingPushed();

        $this->postJson($instructions)->assertOk();
        Queue::assertPushed(SendWhatsappJob::class, fn (SendWhatsappJob $job): bool => $job->phone === $transaction->customer_phone
            && $job->senderType === 'ADMIN' && str_contains($job->message, 'Refund 100%')
            && ! str_contains($job->message, '0000000000'));
        $transaction->update(['refund_destination' => self::Destination]);
        $this->postJson($instructions)->assertUnprocessable();
        $this->assertSame(Transaction::PAY_PAID, $transaction->fresh()->payment_status);
    }

    private function failedTransaction(string $suffix): Transaction
    {
        $product = Product::query()->create([
            'code' => 'DIAMOND-'.$suffix,
            'provider_code' => 'DIAMOND-'.$suffix,
            'name' => 'Diamond',
            'category' => 'diamond',
            'cost_price' => 45000,
            'sell_price' => 49416,
        ]);

        return Transaction::query()->create([
            'invoice_no' => 'INV-20270102-'.$suffix,
            'customer_phone' => '628111111111',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '12345678',
            'server_id' => '1234',
            'sell_price' => 49416,
            'cost_price' => 45000,
            'net_profit' => 4416,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_FAILED,
            'fail_reason' => 'Supplier gagal',
        ]);
    }

    private function sendMessage(string $phone, string $message, string $quotedMessage = ''): void
    {
        $this->postJson('/api/webhooks/starsender', [
            'from' => $phone,
            'message' => $message,
            'quoted_message' => $quotedMessage,
        ])->assertOk();
    }
}
