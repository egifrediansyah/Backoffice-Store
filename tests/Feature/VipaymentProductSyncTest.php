<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsappJob;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class VipaymentProductSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.vipayment.base_url', 'https://vip-reseller.co.id/api');
        config()->set('services.vipayment.api_id', 'VIP-TEST-001');
        config()->set('services.vipayment.api_key', 'test-vip-key');
        config()->set('services.vipayment.price_tier', 'auto');
        Cache::forget('vipayment_balance');
        Cache::forget('vipayment_account_level');
    }

    public function test_admin_can_sync_popular_mlbb_and_prepaid_products_using_account_tier(): void
    {
        Http::fake([
            'https://vip-reseller.co.id/api/profile' => Http::response([
                'result' => true,
                'data' => [
                    'full_name' => 'VIP Owner',
                    'username' => 'mystre',
                    'balance' => 500000,
                    'point' => 100,
                    'level' => 'Premium',
                ],
                'message' => 'Successfully got your account details.',
            ], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => [
                    [
                        'code' => 'ML86-S1',
                        'game' => 'Mobile Legends A',
                        'name' => '86 Diamonds (78 + 8 Bonus)',
                        'price' => ['basic' => 26000, 'premium' => 25500, 'special' => 25000],
                        'status' => 'available',
                    ],
                    [
                        'code' => 'MLWDP-S1',
                        'game' => 'Mobile Legends A',
                        'name' => 'Weekly Diamond Pass',
                        'price' => ['basic' => 31500, 'premium' => 31000, 'special' => 30500],
                        'status' => 'available',
                    ],
                    [
                        'code' => 'MLGLO86',
                        'game' => 'Mobile Legends Global',
                        'name' => '86 Diamonds Global',
                        'price' => ['basic' => 25000, 'premium' => 24500, 'special' => 24000],
                        'status' => 'available',
                    ],
                    [
                        'code' => 'MLGIFT269',
                        'game' => 'Mobile Legends Gift',
                        'name' => 'SKIN 269 Diamonds',
                        'price' => ['basic' => 37660, 'premium' => 36584, 'special' => 36315],
                        'status' => 'available',
                    ],
                    [
                        'code' => 'ML5_EMPTY',
                        'game' => 'Mobile Legends A',
                        'name' => '5 Diamonds',
                        'price' => ['basic' => 1600, 'premium' => 1550, 'special' => 1500],
                        'status' => 'empty',
                    ],
                ],
                'message' => 'Daftar layanan berhasil didapatkan.',
            ], 200),
            'https://vip-reseller.co.id/api/prepaid' => Http::response([
                'result' => true,
                'data' => [
                    [
                        'brand' => 'PLN',
                        'code' => 'PLN20',
                        'name' => 'Token PLN 20.000',
                        'price' => ['basic' => 20500, 'premium' => 20300, 'special' => 20100],
                        'status' => 'available',
                        'category' => 'PLN',
                        'type' => 'pln-token',
                    ],
                ],
            ], 200),
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post('/admin/products/sync-vipayment', [
                'scope' => 'popular',
                'margin_mode' => 'flat',
                'margin' => 2000,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('products', [
            'code' => 'ML86-S1',
            'provider_code' => 'ML86-S1',
            'service_type' => 'game',
            'category' => 'diamond',
            'cost_price' => 25500,
            'sell_price' => 27500,
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('products', [
            'code' => 'MLWDP-S1',
            'category' => 'membership',
            'cost_price' => 31000,
            'sell_price' => 33000,
            'is_active' => true,
        ]);

        $this->assertDatabaseMissing('products', ['code' => 'MLGLO86']);
        $this->assertDatabaseMissing('products', ['code' => 'MLGIFT269']);
        $this->assertDatabaseMissing('products', ['code' => 'ML5_EMPTY']);

        $this->actingAs($admin)
            ->post('/admin/products/sync-vipayment', [
                'scope' => 'all_catalog',
                'margin_mode' => 'tiered',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('products', ['code' => 'MLGLO86', 'region' => 'GLOBAL', 'service_type' => 'game', 'is_active' => true]);
        $this->assertDatabaseHas('products', ['code' => 'PLN20', 'service_type' => 'prepaid', 'category' => 'ppob_ewallet', 'cost_price' => 20300, 'show_in_bot' => false, 'is_active' => true]);
    }

    public function test_artisan_command_updates_existing_products_and_auto_pauses_outages(): void
    {
        Queue::fake();
        config()->set('services.whatsapp.admin_phones', ['628990001112']);

        Product::query()->create([
            'code' => 'ML86-S1',
            'provider_code' => 'ML86-S1',
            'service_type' => 'game',
            'name' => '86 Diamonds',
            'category' => 'diamond',
            'cost_price' => 25000,
            'sell_price' => 27000,
            'is_active' => true,
            'disabled_by_admin' => false,
            'supplier_active' => true,
            'sort_order' => 1,
        ]);

        Product::query()->create([
            'code' => 'LEGACY-TV',
            'provider_code' => 'MLA_OLD_SKU',
            'service_type' => 'game',
            'name' => 'Old SKU',
            'category' => 'diamond',
            'cost_price' => 10000,
            'sell_price' => 11000,
            'is_active' => true,
            'disabled_by_admin' => false,
            'supplier_active' => true,
            'sort_order' => 2,
        ]);

        Http::fakeSequence()
            ->push(['result' => true, 'data' => ['level' => 'Basic', 'balance' => 500000]], 200)
            ->push([
                'result' => true,
                'data' => [
                    ['code' => 'ML86-S1', 'game' => 'Mobile Legends A', 'name' => '86 Diamonds Updated', 'price' => ['basic' => 26000], 'status' => 'empty'],
                    ['code' => 'ML172-S1', 'game' => 'Mobile Legends A', 'name' => '172 Diamonds', 'price' => ['basic' => 50000], 'status' => 'available'],
                ],
            ], 200)
            ->push(['result' => true, 'data' => []], 200)
            ->push([
                'result' => true,
                'data' => [
                    ['code' => 'ML86-S1', 'game' => 'Mobile Legends A', 'name' => '86 Diamonds Updated', 'price' => ['basic' => 26000], 'status' => 'available'],
                ],
            ], 200)
            ->push(['result' => true, 'data' => []], 200);

        $this->artisan('vipayment:sync-products', [
            '--scope' => 'existing_only',
            '--margin' => 2500,
            '--overwrite-sell-price' => true,
            '--deactivate-unmatched' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('products', [
            'code' => 'ML86-S1',
            'name' => '86 Diamonds Updated',
            'cost_price' => 26000,
            'sell_price' => 28500,
            'is_active' => false,
            'supplier_active' => false,
        ]);

        $this->assertDatabaseHas('products', [
            'code' => 'LEGACY-TV',
            'is_active' => false,
            'supplier_active' => false,
        ]);

        $this->assertDatabaseMissing('products', ['code' => 'ML172-S1']);
        Queue::assertPushed(SendWhatsappJob::class, fn ($job): bool => str_contains($job->message, 'GANGGUAN DI VIPAYMENT'));

        $this->artisan('vipayment:sync-products', ['--scope' => 'existing_only'])->assertSuccessful();

        $this->assertDatabaseHas('products', [
            'code' => 'ML86-S1',
            'is_active' => true,
            'supplier_active' => true,
        ]);
        Queue::assertPushed(SendWhatsappJob::class, fn ($job): bool => str_contains($job->message, 'VIPAYMENT PULIH'));
    }

    public function test_existing_only_sync_preserves_markup_rule_and_manual_overrides(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://vip-reseller.co.id/api/profile' => Http::response(['result' => true, 'data' => ['level' => 'Basic', 'balance' => 500000]]),
            'https://vip-reseller.co.id/api/game-feature' => Http::response(['result' => true, 'data' => [
                ['code' => 'ML86-S1', 'game' => 'Mobile Legends A', 'name' => '86 Diamonds', 'price' => ['basic' => 26000], 'status' => 'available'],
                ['code' => 'ML172-S1', 'game' => 'Mobile Legends A', 'name' => '172 Diamonds', 'price' => ['basic' => 50000], 'status' => 'available'],
            ]]),
            'https://vip-reseller.co.id/api/prepaid' => Http::response(['result' => true, 'data' => []]),
        ]);
        $markup = Product::query()->create([
            'code' => 'ML86-S1', 'provider_code' => 'ML86-S1', 'service_type' => 'game',
            'name' => '86 Diamonds', 'category' => 'membership', 'cost_price' => 25000, 'sell_price' => 26000,
            'markup_percent' => 3, 'markup_rounding' => 'ceil_500',
        ]);
        $manual = Product::query()->create([
            'code' => 'ML172-S1', 'provider_code' => 'ML172-S1', 'service_type' => 'game',
            'name' => '172 Diamonds', 'category' => 'first_topup', 'cost_price' => 45000, 'sell_price' => 47123,
            'has_manual_price' => true,
            'has_custom_category' => true,
            'region' => 'MY',
            'has_custom_region' => true,
        ]);

        $this->artisan('vipayment:sync-products', ['--scope' => 'existing_only', '--overwrite-sell-price' => true])->assertSuccessful();
        $this->assertDatabaseHas('products', [
            'id' => $markup->id, 'cost_price' => 26000, 'sell_price' => 27000, 'markup_percent' => 3,
            'category' => 'diamond', 'has_custom_category' => false,
        ]);
        $this->assertDatabaseHas('products', [
            'id' => $manual->id, 'cost_price' => 50000, 'sell_price' => 47123, 'has_manual_price' => true,
            'category' => 'first_topup', 'has_custom_category' => true,
            'region' => 'MY', 'has_custom_region' => true,
        ]);
    }

    public function test_vipayment_sync_commands_are_scheduled(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('vipayment:sync-products --scope=existing_only --overwrite-sell-price')
            ->expectsOutputToContain('vipayment:sync-order-status')
            ->assertSuccessful();
    }
}
