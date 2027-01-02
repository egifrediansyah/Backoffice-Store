<?php

namespace Tests\Feature;

use App\Models\ChatLog;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BackofficeFeaturesTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_permissions_and_owner_account_protection(): void
    {
        $owner = User::factory()->create([
            'name' => 'Pemilik Utama',
            'email' => 'owner@store.test',
            'role' => User::ROLE_OWNER,
        ]);

        // Owner can create a CS/Operator user with limited permissions
        $this->actingAs($owner)
            ->post('/admin/users', [
                'name' => 'CS Shift Pagi',
                'email' => 'cs@store.test',
                'password' => 'secret123',
                'role' => User::ROLE_CS,
                'permissions' => ['dashboard', 'transactions.view', 'inbox'],
            ])
            ->assertRedirect();

        /** @var User $csUser */
        $csUser = User::query()->where('email', 'cs@store.test')->firstOrFail();

        // CS user can view allowed pages
        $this->actingAs($csUser)->get('/admin')->assertOk();
        $this->actingAs($csUser)->get('/admin/transactions')->assertOk();
        $this->actingAs($csUser)->get('/admin/inbox')->assertOk();

        // CS user is blocked from restricted pages/actions (403)
        $this->actingAs($csUser)->get('/admin/users')->assertForbidden();
        $this->actingAs($csUser)->get('/admin/reports')->assertForbidden();
        $this->actingAs($csUser)->get('/admin/settings')->assertForbidden();
        $this->actingAs($csUser)->post('/admin/transactions/sync-processing')->assertForbidden();

        // Even an Admin with users.manage CANNOT alter or delete Owner account
        $adminUser = User::factory()->withRole(User::ROLE_ADMIN, array_merge(User::ROLE_PRESETS[User::ROLE_ADMIN], ['users.manage']))->create();

        $this->actingAs($adminUser)
            ->put("/admin/users/{$owner->id}", [
                'name' => 'Hijacked',
                'email' => 'owner@store.test',
                'role' => User::ROLE_CS,
            ])
            ->assertRedirect();

        $owner->refresh();
        $this->assertSame(User::ROLE_OWNER, $owner->role);
        $this->assertSame('Pemilik Utama', $owner->name);

        $this->actingAs($adminUser)
            ->delete("/admin/users/{$owner->id}")
            ->assertRedirect();

        $this->assertDatabaseHas('users', ['id' => $owner->id, 'role' => User::ROLE_OWNER]);

        // Disabled user cannot access admin panel or log in
        $csUser->update(['is_active' => false]);
        $this->actingAs($csUser)->get('/admin')->assertRedirect('/login');
    }

    public function test_monthly_reports_and_csv_export_and_audit_logs(): void
    {
        Queue::fake();

        $owner = User::factory()->create();

        $mlProduct = Product::query()->create([
            'code' => 'MLA86',
            'provider_code' => 'MLA86',
            'operator_name' => 'Mobile Legends',
            'name' => '86 Diamonds',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 25000,
            'sell_price' => 27000,
            'is_active' => true,
            'show_in_bot' => true,
            'sort_order' => 1,
        ]);

        $ffProduct = Product::query()->create([
            'code' => 'FF70',
            'provider_code' => 'FF70',
            'operator_name' => 'Free Fire & FFMAX',
            'name' => '70 Diamonds',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 9000,
            'sell_price' => 10000,
            'is_active' => true,
            'show_in_bot' => false,
            'sort_order' => 2,
        ]);

        Transaction::query()->create([
            'invoice_no' => 'INV-REP-01',
            'customer_phone' => '628111111111',
            'product_id' => $mlProduct->id,
            'product_code' => $mlProduct->code,
            'product_name' => $mlProduct->name,
            'game_id' => '12345678',
            'server_id' => '2021',
            'sell_price' => 27000,
            'cost_price' => 25000,
            'payment_fee' => 0,
            'net_profit' => 2000,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_SUCCESS,
            'paid_at' => now(),
            'completed_at' => now(),
        ]);

        Transaction::query()->create([
            'invoice_no' => 'INV-REP-02',
            'customer_phone' => '628222222222',
            'product_id' => $ffProduct->id,
            'product_code' => $ffProduct->code,
            'product_name' => $ffProduct->name,
            'game_id' => '99887766',
            'server_id' => '-',
            'sell_price' => 10000,
            'cost_price' => 9000,
            'payment_fee' => 0,
            'net_profit' => 1000,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_SUCCESS,
            'paid_at' => now(),
            'completed_at' => now(),
        ]);

        $unpaidTrx = Transaction::query()->create([
            'invoice_no' => 'INV-REP-03',
            'customer_phone' => '628333333333',
            'product_id' => $mlProduct->id,
            'product_code' => $mlProduct->code,
            'product_name' => $mlProduct->name,
            'game_id' => '55555555',
            'server_id' => '2022',
            'sell_price' => 27000,
            'cost_price' => 25000,
            'payment_fee' => 0,
            'net_profit' => 2000,
            'payment_status' => Transaction::PAY_UNPAID,
            'order_status' => Transaction::ORDER_PENDING,
        ]);

        $year = now()->year;
        $month = now()->format('Y-m');

        $this->actingAs($owner)
            ->get("/admin/reports?year={$year}&month={$month}")
            ->assertOk()
            ->assertSee('37.000')
            ->assertSee('3.000')
            ->assertSee('Mobile Legends')
            ->assertSee('Free Fire &amp; FFMAX', false);

        $this->actingAs($owner)
            ->get("/admin/reports/export?year={$year}")
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        // Confirm payment creates Audit Log visible in /admin/audit-logs
        $this->actingAs($owner)
            ->post("/admin/transactions/{$unpaidTrx->id}/confirm-payment")
            ->assertRedirect();

        $this->actingAs($owner)
            ->get('/admin/audit-logs')
            ->assertOk()
            ->assertSee('transaction.confirm_payment')
            ->assertSee('INV-REP-03');
    }

    public function test_multi_game_sync_bulk_action_bot_isolation_and_settings(): void
    {
        config()->set('services.whatsapp.driver', 'starsender');
        config()->set('services.vipayment.check_nickname', false);
        config()->set('services.vipayment.base_url', 'https://vip-reseller.co.id/api');
        config()->set('services.vipayment.api_id', 'VIP-TEST-ID');
        config()->set('services.vipayment.api_key', 'VIP-TEST-KEY');

        Http::fake([
            'https://api.starsender.online/api/send' => Http::response(['status' => true], 200),
            'https://vip-reseller.co.id/api/profile' => Http::response([
                'result' => true,
                'data' => ['full_name' => 'Owner Store', 'username' => 'mystre', 'balance' => 500000, 'point' => 0, 'level' => 'Basic'],
                'message' => 'Success',
            ], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => [
                    ['code' => 'FF5', 'game' => 'Free Fire & FFMAX', 'name' => '5 Diamonds FF', 'price' => ['basic' => 900, 'premium' => 890, 'special' => 880], 'status' => 'available'],
                    ['code' => 'FF70', 'game' => 'Free Fire & FFMAX', 'name' => '70 Diamonds FF', 'price' => ['basic' => 9000, 'premium' => 8900, 'special' => 8800], 'status' => 'available'],
                    ['code' => 'MLA86', 'game' => 'Mobile Legends A', 'name' => '86 Diamonds', 'price' => ['basic' => 25000, 'premium' => 24800, 'special' => 24600], 'status' => 'available'],
                ],
                'message' => 'Success',
            ], 200),
            'https://vip-reseller.co.id/api/prepaid' => Http::response([
                'result' => true,
                'data' => [],
                'message' => 'Success',
            ], 200),
        ]);

        $owner = User::factory()->create();

        // 1. Sync specific operator (Free Fire & FFMAX)
        $this->actingAs($owner)
            ->post('/admin/products/sync-vipayment', [
                'scope' => 'operator',
                'operator_name' => 'Free Fire & FFMAX',
                'margin_mode' => 'tiered',
                'overwrite_sell_price' => 1,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('products', [
            'code' => 'FF70',
            'operator_name' => 'Free Fire & FFMAX',
            'show_in_bot' => false,
            'is_active' => true,
        ]);
        $this->assertDatabaseMissing('products', ['code' => 'MLA86']);

        // WA Bot fast-track must ignore show_in_bot=false products (FF70)
        $phone = '628444555666';
        $this->postJson('/api/webhooks/starsender', [
            'id' => 'ff-guard-1',
            'from' => $phone,
            'message' => 'ML 12345678 2021 FF70',
        ])->assertOk();

        $reply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('tidak ditemukan', $reply);

        // 2. Bulk action: deactivate FF5 & FF70
        $ffIds = Product::query()->where('operator_name', 'Free Fire & FFMAX')->pluck('id')->all();
        $this->actingAs($owner)
            ->post('/admin/products/bulk-action', [
                'action' => 'deactivate',
                'product_ids' => $ffIds,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('products', [
            'code' => 'FF70',
            'is_active' => false,
            'disabled_by_admin' => true,
        ]);

        // 3. Settings: enable maintenance mode from backoffice -> bot replies maintenance message
        $this->actingAs($owner)
            ->post('/admin/settings', [
                'store_name' => 'MYSTRÉ Pro',
                'bot_maintenance_mode' => 1,
                'bot_maintenance_message' => 'Sedang maintenance server 10 menit ya kak.',
                'admin_whatsapp_phones' => '628990001112',
                'bot_auto_resume_minutes' => 120,
                'id_check_max_attempts' => 5,
                'id_check_decay_minutes' => 15,
            ])
            ->assertRedirect();

        $this->postJson('/api/webhooks/starsender', [
            'id' => 'maint-1',
            'from' => $phone,
            'message' => 'menu',
        ])->assertOk();

        $maintReply = ChatLog::query()->where('phone', $phone)->where('direction', 'OUT')->latest('id')->firstOrFail()->message;
        $this->assertStringContainsString('Sedang maintenance server 10 menit', $maintReply);
    }

    public function test_auto_curate_and_only_popular_sync_activates_purchased_and_popular_items(): void
    {
        $owner = User::factory()->create();

        // Previously purchased niche SKU (normally non-popular, but user bought it!)
        $purchasedNiche = Product::query()->create([
            'code' => 'FF15_CUSTOM',
            'provider_code' => 'FF15_CUSTOM',
            'operator_name' => 'Free Fire & FFMAX',
            'name' => '15 Diamonds Promo',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 2500,
            'sell_price' => 3000,
            'is_active' => false,
            'disabled_by_admin' => true,
            'supplier_active' => true,
            'show_in_bot' => false,
            'sort_order' => 1,
        ]);

        Transaction::query()->create([
            'invoice_no' => 'INV-HIST-FF15',
            'customer_phone' => '628111111111',
            'product_id' => $purchasedNiche->id,
            'product_code' => $purchasedNiche->code,
            'product_name' => $purchasedNiche->name,
            'game_id' => '99887766',
            'server_id' => '-',
            'sell_price' => 3000,
            'cost_price' => 2500,
            'payment_fee' => 0,
            'net_profit' => 500,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_SUCCESS,
            'paid_at' => now()->subDays(2),
            'completed_at' => now()->subDays(2),
        ]);

        config()->set('services.vipayment.base_url', 'https://vip-reseller.co.id/api');
        config()->set('services.vipayment.api_id', 'VIP-TEST-ID');
        config()->set('services.vipayment.api_key', 'VIP-TEST-KEY');

        Http::fake([
            'https://vip-reseller.co.id/api/profile' => Http::response([
                'result' => true,
                'data' => ['full_name' => 'Owner Store', 'username' => 'mystre', 'balance' => 500000, 'point' => 0, 'level' => 'Basic'],
                'message' => 'Success',
            ], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => [
                    ['code' => 'FF70', 'game' => 'Free Fire & FFMAX', 'name' => '70 Diamonds FF', 'price' => ['basic' => 9000], 'status' => 'available'],
                    ['code' => 'FF15_CUSTOM', 'game' => 'Free Fire & FFMAX', 'name' => '15 Diamonds Promo', 'price' => ['basic' => 2500], 'status' => 'available'],
                    ['code' => 'FF999_BLOAT', 'game' => 'Free Fire & FFMAX', 'name' => '999 Diamonds Event Aneh', 'price' => ['basic' => 130000], 'status' => 'available'],
                    ['code' => 'PMI325', 'game' => 'PUBG Mobile', 'name' => '325 (300 + 25) UC', 'price' => ['basic' => 85982], 'status' => 'available'],
                ],
                'message' => 'Success',
            ], 200),
            'https://vip-reseller.co.id/api/prepaid' => Http::response([
                'result' => true,
                'data' => [],
                'message' => 'Success',
            ], 200),
        ]);

        // 1. Sync with only_popular=1 -> FF70 (popular preset) active, FF999_BLOAT stays inactive, FF15_CUSTOM stays manually disabled on re-sync
        $this->actingAs($owner)
            ->post('/admin/products/sync-vipayment', [
                'scope' => 'operator',
                'operator_name' => 'Free Fire & FFMAX',
                'only_popular' => 1,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('products', ['code' => 'FF70', 'is_active' => true, 'disabled_by_admin' => false]);
        $this->assertDatabaseHas('products', ['code' => 'FF999_BLOAT', 'is_active' => false, 'disabled_by_admin' => true]);
        $this->assertDatabaseHas('products', ['code' => 'FF15_CUSTOM', 'is_active' => false, 'disabled_by_admin' => true]);

        // PUBG Mobile with parenthesized UC format ("325 (300 + 25) UC") must also auto-curate to active
        $this->actingAs($owner)
            ->post('/admin/products/sync-vipayment', [
                'scope' => 'operator',
                'operator_name' => 'PUBG Mobile',
                'only_popular' => 1,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('products', ['code' => 'PMI325', 'is_active' => true, 'disabled_by_admin' => false]);

        // 2. Click 1-click Auto-Curate -> activates BOTH FF70 (popular) & FF15_CUSTOM (purchased history), keeps FF999_BLOAT off
        $this->actingAs($owner)
            ->post('/admin/products/auto-curate', ['operator' => 'Free Fire & FFMAX'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('products', ['code' => 'FF70', 'is_active' => true, 'disabled_by_admin' => false]);
        $this->assertDatabaseHas('products', ['code' => 'FF15_CUSTOM', 'is_active' => true, 'disabled_by_admin' => false]);
        $this->assertDatabaseHas('products', ['code' => 'FF999_BLOAT', 'is_active' => false, 'disabled_by_admin' => true]);

        // 3. Products page shows "Dibeli 1x" badge on purchased item
        $this->actingAs($owner)
            ->get('/admin/products?operator='.urlencode('Free Fire & FFMAX'))
            ->assertOk()
            ->assertSee('Dibeli 1x')
            ->assertDontSee('Auto-Centang Item Biasa Dibeli User');
    }

    public function test_updating_a_product_returns_to_the_filtered_store_table(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_OWNER]);
        $product = Product::query()->create([
            'code' => 'MLWDP',
            'provider_code' => 'MLWDP',
            'operator_name' => 'Mobile Legends',
            'name' => 'Weekly Diamond Pass',
            'category' => 'membership',
            'region' => 'ID',
            'cost_price' => 20000,
            'sell_price' => 22000,
            'is_active' => true,
        ]);
        $filteredUrl = route('admin.products.index', ['category' => 'membership', 'region' => 'ID']);

        Http::fake();
        $this->actingAs($owner)
            ->get($filteredUrl)
            ->assertOk()
            ->assertSee('name="category" aria-label="Kategori MLWDP"', false)
            ->assertSee('value="first_topup"', false)
            ->assertSee('aria-label="Region MLWDP"', false)
            ->assertSeeText('Edit Region & Kategori', false)
            ->assertSee('type="submit" form="product-'.$product->id.'"', false);

        $this->actingAs($owner)
            ->from($filteredUrl)
            ->put(route('admin.products.update', $product), [
                'provider_code' => $product->provider_code,
                'name' => $product->name,
                'sell_price' => 23000,
                'is_active' => true,
            ])
            ->assertRedirect($filteredUrl.'#produk-toko')
            ->assertSessionHas('success');

        $this->putJson(route('admin.products.update', $product), [
            'provider_code' => $product->provider_code,
            'name' => $product->name,
            'category' => 'invalid_category',
            'sell_price' => 23000,
            'is_active' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('category');

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'sell_price' => 23000,
            'category' => 'membership',
            'has_custom_category' => false,
            'region' => 'ID',
            'has_custom_region' => false,
        ]);

        $this->from($filteredUrl)->put(route('admin.products.update', $product), [
            'provider_code' => $product->provider_code,
            'name' => $product->name,
            'category' => 'first_topup',
            'region' => 'my',
            'sell_price' => 23000,
            'is_active' => true,
        ])->assertRedirect($filteredUrl.'#produk-toko');

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'region' => 'MY',
            'has_custom_region' => true,
            'category' => 'first_topup',
            'has_custom_category' => true,
        ]);
    }

    public function test_bulk_action_with_apply_filtered_updates_all_pages_for_a_game(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_OWNER]);

        for ($i = 1; $i <= 40; $i++) {
            Product::query()->create([
                'code' => "MLTEST{$i}",
                'provider_code' => "MLTEST{$i}",
                'operator_name' => 'Mobile Legends',
                'name' => "Diamond {$i}",
                'category' => 'diamond',
                'region' => 'ID',
                'cost_price' => 1000,
                'sell_price' => 1500,
                'is_active' => true,
                'show_in_bot' => true,
                'sort_order' => $i,
            ]);
        }

        Product::query()->create([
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

        // Hide ALL 40 Mobile Legends products across pages via apply_filtered=1, leaving PUBG Mobile untouched
        $filteredUrl = route('admin.products.index', ['operator' => 'Mobile Legends', 'page' => 2]);

        $this->actingAs($owner)
            ->from($filteredUrl)
            ->post('/admin/products/bulk-action', [
                'action' => 'hide_from_bot',
                'apply_filtered' => '1',
                'operator' => 'Mobile Legends',
            ])
            ->assertRedirect($filteredUrl.'#produk-toko')
            ->assertSessionHas('success');

        $this->assertSame(0, Product::query()->where('operator_name', 'Mobile Legends')->where('show_in_bot', true)->count());
        $this->assertDatabaseHas('products', ['code' => 'PMI60', 'show_in_bot' => true]);

        $protected = Product::query()->where('code', 'MLTEST1')->firstOrFail();
        $transaction = Transaction::query()->create([
            'invoice_no' => 'INV-BULK-DELETE',
            'customer_phone' => '628111111111',
            'product_id' => $protected->id,
            'product_code' => $protected->code,
            'product_name' => $protected->name,
            'game_id' => '12345678',
            'server_id' => '1234',
            'sell_price' => 1500,
            'cost_price' => 1000,
            'payment_fee' => 0,
            'net_profit' => 500,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_SUCCESS,
        ]);
        $selected = Product::query()->where('code', 'MLTEST2')->firstOrFail();
        $this->post('/admin/products/bulk-action', [
            'action' => 'delete',
            'product_ids' => [$selected->id],
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseMissing('products', ['id' => $selected->id]);
        $this->assertDatabaseCount('products', 40);

        $this->post('/admin/products/bulk-action', [
            'action' => 'delete',
            'apply_filtered' => '1',
            'operator' => 'Mobile Legends',
        ])->assertRedirect()->assertSessionHas('error', '38 produk dihapus dari toko. 1 produk dilewati untuk melindungi riwayat transaksi.');
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseHas('products', ['id' => $protected->id]);
        $this->assertSame($protected->id, $transaction->fresh()->product_id);
        $this->assertDatabaseHas('products', ['code' => 'PMI60']);

        $viewer = User::factory()->withRole(User::ROLE_CS, ['products.view'])->create();
        $this->actingAs($viewer)->post('/admin/products/bulk-action', [
            'action' => 'delete', 'apply_filtered' => '1',
        ])->assertForbidden();
        $this->assertDatabaseCount('products', 2);
    }

    public function test_dashboard_accumulation_and_revenue_cards_are_visible_only_to_owner(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_OWNER]);
        $admin = User::factory()->withRole(User::ROLE_ADMIN, User::ROLE_PRESETS[User::ROLE_ADMIN])->create();
        $operator = User::factory()->withRole(User::ROLE_OPERATOR, User::ROLE_PRESETS[User::ROLE_OPERATOR])->create();

        $this->actingAs($owner)
            ->get('/admin')
            ->assertOk()
            ->assertSee('Akumulasi Bulan Ini')
            ->assertSee('Omset Hari Ini')
            ->assertSee('Profit Bersih Hari Ini');

        foreach ([$admin, $operator] as $nonOwner) {
            $this->actingAs($nonOwner)
                ->get('/admin')
                ->assertOk()
                ->assertDontSee('Akumulasi Bulan Ini')
                ->assertDontSee('Omset Hari Ini')
                ->assertDontSee('Profit Bersih Hari Ini')
                ->assertSee('Order Sukses Hari Ini')
                ->assertSee('Perlu Tindakan Operator');
        }
    }
}
