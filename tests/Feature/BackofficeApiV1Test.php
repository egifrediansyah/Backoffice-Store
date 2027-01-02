<?php

namespace Tests\Feature;

use App\Models\BotSession;
use App\Models\ChatLog;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BackofficeApiV1Test extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_delete_keeps_products_with_transactions(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_OWNER]);
        [$used, $unused] = array_map(fn (string $code): Product => Product::query()->create([
            'code' => $code,
            'provider_code' => $code,
            'name' => $code,
            'category' => 'diamond',
            'cost_price' => 1000,
            'sell_price' => 1500,
        ]), ['USED', 'UNUSED']);
        Transaction::query()->create([
            'invoice_no' => 'INV-DEL-1',
            'customer_phone' => '620000000000',
            'product_id' => $used->id,
            'product_code' => $used->code,
            'product_name' => $used->name,
            'game_id' => '1',
            'server_id' => '1',
            'sell_price' => 1500,
            'cost_price' => 1000,
            'payment_status' => Transaction::PAY_UNPAID,
            'order_status' => Transaction::ORDER_PENDING,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/backoffice/products/bulk-action', [
                'action' => 'delete',
                'product_ids' => [$used->id, $unused->id],
            ])
            ->assertOk()
            ->assertJsonPath('affected', 1);

        $this->assertModelExists($used);
        $this->assertModelMissing($unused);
    }

    public function test_sanctum_auth_and_role_permissions_on_v1_api(): void
    {
        $owner = User::factory()->create([
            'email' => 'owner@mystre.test',
            'password' => 'secret123',
            'role' => User::ROLE_OWNER,
        ]);

        $operator = User::factory()->withRole(
            User::ROLE_OPERATOR,
            User::ROLE_PRESETS[User::ROLE_OPERATOR],
        )->create([
            'email' => 'operator@mystre.test',
            'password' => 'secret123',
        ]);

        $inactive = User::factory()->create([
            'email' => 'off@mystre.test',
            'password' => 'secret123',
            'is_active' => false,
        ]);

        // 1. Inactive user cannot log in
        $this->postJson('/api/v1/backoffice/auth/login', [
            'email' => $inactive->email,
            'password' => 'secret123',
        ])->assertStatus(403);

        // 2. Owner logs in and receives token + UserResource
        $loginRes = $this->postJson('/api/v1/backoffice/auth/login', [
            'email' => $owner->email,
            'password' => 'secret123',
            'device_name' => 'pixel-test',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('user.is_owner', true);

        $ownerToken = (string) $loginRes->json('token');
        $this->assertNotEmpty($ownerToken);

        // 3. Operator logs in -> dashboard hides revenue/accumulation, and /users + /reports return 403 JSON
        $opLogin = $this->postJson('/api/v1/backoffice/auth/login', [
            'email' => $operator->email,
            'password' => 'secret123',
        ])->assertOk();

        $opToken = (string) $opLogin->json('token');

        $this->withToken($opToken)
            ->getJson('/api/v1/backoffice/dashboard')
            ->assertOk()
            ->assertJsonPath('is_owner', false)
            ->assertJsonMissingPath('stats.today_revenue')
            ->assertJsonMissingPath('stats.month_revenue');

        $this->withToken($opToken)
            ->getJson('/api/v1/backoffice/users')
            ->assertForbidden();

        $this->withToken($opToken)
            ->getJson('/api/v1/backoffice/reports')
            ->assertForbidden();

        // 4. Owner sees monthly accumulation & revenue on dashboard + logout revokes token
        $this->app['auth']->forgetGuards();

        $this->withToken($ownerToken)
            ->getJson('/api/v1/backoffice/dashboard')
            ->assertOk()
            ->assertJsonPath('is_owner', true)
            ->assertJsonStructure(['stats' => ['today_revenue', 'today_profit', 'month_revenue', 'month_profit']]);

        $this->withToken($ownerToken)
            ->postJson('/api/v1/backoffice/auth/logout')
            ->assertOk();
    }

    public function test_product_classification_updates_preserve_pricing_and_legacy_clients(): void
    {
        $product = Product::query()->create([
            'code' => 'CLASSIFICATION-TEST',
            'provider_code' => 'CLASSIFICATION-TEST',
            'name' => 'Fixture product',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 1000,
            'sell_price' => 1500,
            'markup_percent' => 50,
        ]);
        $url = route('api.v1.backoffice.products.update', $product);
        $viewer = User::factory()->withRole(User::ROLE_OPERATOR, ['products.view'])->create();
        $this->actingAs($viewer, 'sanctum')->getJson(route('api.v1.backoffice.products.index'))
            ->assertOk()->assertJsonPath('can_edit_product_classification', true);
        $this->putJson($url, ['category' => 'membership'])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]), 'sanctum');
        $this->putJson($url, ['category' => 'diamond', 'region' => 'id'])->assertOk();
        $this->assertFalse($product->fresh()->has_custom_category);
        $this->assertFalse($product->fresh()->has_custom_region);

        $this->putJson($url, ['category' => 'membership', 'region' => 'my'])
            ->assertOk()->assertJsonPath('data.category', 'membership')->assertJsonPath('data.region', 'MY');
        $this->putJson($url, ['category' => 'unknown-category', 'region' => 'not-valid'])
            ->assertUnprocessable()->assertJsonValidationErrors(['category', 'region']);
        $this->putJson($url, ['show_in_bot' => false])->assertOk();

        $product->refresh();
        $this->assertSame('membership', $product->category);
        $this->assertSame('MY', $product->region);
        $this->assertTrue($product->has_custom_category);
        $this->assertTrue($product->has_custom_region);
        $this->assertSame(1500, $product->sell_price);
        $this->assertEquals(50, $product->markup_percent);
        $this->assertFalse($product->has_manual_price);
    }

    public function test_v1_transactions_inbox_and_products_resources(): void
    {
        Queue::fake();

        $owner = User::factory()->create(['role' => User::ROLE_OWNER]);
        $operator = User::factory()->withRole(
            User::ROLE_OPERATOR,
            User::ROLE_PRESETS[User::ROLE_OPERATOR],
        )->create();

        $product = Product::query()->create([
            'code' => 'PMI60',
            'provider_code' => 'PMI60',
            'operator_name' => 'PUBG Mobile',
            'name' => '60 UC',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 17000,
            'sell_price' => 18500,
            'is_active' => true,
            'show_in_bot' => true,
            'sort_order' => 1,
        ]);

        $trx = Transaction::query()->create([
            'invoice_no' => 'INV-20261207-API001',
            'customer_phone' => '62895404008743',
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'game_id' => '5123456789',
            'server_id' => '',
            'sell_price' => 18500,
            'cost_price' => 17000,
            'payment_fee' => 0,
            'net_profit' => 1500,
            'payment_status' => Transaction::PAY_UNPAID,
            'order_status' => Transaction::ORDER_PENDING,
        ]);

        BotSession::query()->create([
            'phone' => '62895404008743',
            'customer_name' => 'Egi',
            'state' => BotSession::STATE_IDLE,
        ]);

        ChatLog::query()->create([
            'phone' => '62895404008743',
            'direction' => 'IN',
            'sender_type' => 'USER',
            'message' => 'bukti bayar',
            'media_url' => '/storage/chat-media/20261207/sample.jpg',
        ]);

        $ownerToken = $owner->createToken('owner-app')->plainTextToken;
        $opToken = $operator->createToken('op-app')->plainTextToken;

        // 1. Operator can view transactions & confirm payment, WITHOUT seeing cost_price/net_profit
        $this->withToken($opToken)
            ->getJson('/api/v1/backoffice/transactions')
            ->assertOk()
            ->assertJsonPath('data.0.invoice_no', 'INV-20261207-API001')
            ->assertJsonPath('data.0.account_label', '5123456789')
            ->assertJsonMissingPath('data.0.net_profit');

        $this->withToken($opToken)
            ->postJson("/api/v1/backoffice/transactions/{$trx->id}/confirm-payment")
            ->assertOk()
            ->assertJsonPath('data.payment_status', Transaction::PAY_PAID);

        // 2. Owner sees net_profit in TransactionResource & can update product show_in_bot
        $this->app['auth']->forgetGuards();

        $this->withToken($ownerToken)
            ->getJson("/api/v1/backoffice/transactions/{$trx->id}")
            ->assertOk()
            ->assertJsonPath('data.net_profit', 1500);

        $this->withToken($ownerToken)
            ->putJson("/api/v1/backoffice/products/{$product->id}", ['show_in_bot' => false])
            ->assertOk()
            ->assertJsonPath('data.show_in_bot', false);

        // 3. Inbox returns ChatLogResource with resolved media_type = image
        $this->app['auth']->forgetGuards();

        $this->withToken($opToken)
            ->getJson('/api/v1/backoffice/inbox/62895404008743')
            ->assertOk()
            ->assertJsonPath('messages.0.media_type', 'image')
            ->assertJsonPath('session.phone', '62895404008743');
    }
}
