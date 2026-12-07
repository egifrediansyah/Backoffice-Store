<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsappJob;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TokovoucherProductSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.tokovoucher.base_url', 'https://api.tokovoucher.net');
        config()->set('services.tokovoucher.member_code', 'M-TEST-001');
        config()->set('services.tokovoucher.secret', 'test-secret');
        config()->set('services.tokovoucher.signature_default', 'test-default-sig');
    }

    public function test_admin_can_sync_popular_mlbb_products_from_tokovoucher(): void
    {
        Product::query()->create([
            'code' => 'WDP',
            'provider_code' => 'MLBB-WDP',
            'name' => 'Dummy WDP',
            'category' => 'membership',
            'cost_price' => 25000,
            'sell_price' => 27000,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Http::fake([
            'https://api.tokovoucher.net/member/produk/full*' => Http::response([
                'status' => 1,
                'data' => [
                    'operator' => [
                        ['id' => 2, 'nama' => 'Mobile Legends', 'status' => 1],
                        ['id' => 257, 'nama' => 'Mobile Legend Kios Pintar', 'status' => 0],
                    ],
                    'jenis' => [
                        ['id' => 20, 'nama' => 'Mobile Legends ID', 'operator_id' => 2, 'status' => 1],
                        ['id' => 229, 'nama' => 'Mobile Legends Weekly Pass ID', 'operator_id' => 2, 'status' => 1],
                        ['id' => 21, 'nama' => 'Mobile Legends MY', 'operator_id' => 2, 'status' => 1],
                        ['id' => 947, 'nama' => 'Mobile Legends (Cek Username)', 'operator_id' => 2, 'status' => 1],
                    ],
                    'produk' => [
                        ['kode_produk' => 'CEKML', 'nama' => 'Cek ID Mobile Legend', 'price' => 5, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 947],
                        ['kode_produk' => 'MLA86', 'nama' => '86 Diamonds (78 + 8 Bonus)', 'price' => 25759, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 20],
                        ['kode_produk' => 'MLAWP1', 'nama' => '1x Weekly Diamond Pass', 'price' => 31314, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 229],
                        ['kode_produk' => 'GPMBL14', 'nama' => '14 Diamonds MY', 'price' => 4297, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 21],
                        ['kode_produk' => 'MLBB5_INACTIVE', 'nama' => '5 Diamonds', 'price' => 1600, 'status' => 0, 'operator_id' => 2, 'jenis_id' => 20],
                    ],
                ],
            ], 200),
            'https://api.tokovoucher.net/member?*' => Http::response([
                'status' => 1,
                'data' => ['saldo' => 500000, 'nama' => 'Test Member'],
            ], 200),
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post('/admin/products/sync-tokovoucher', [
                'scope' => 'popular',
                'margin_mode' => 'flat',
                'margin' => 2000,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('products', [
            'code' => 'MLA86',
            'provider_code' => 'MLA86',
            'category' => 'diamond',
            'cost_price' => 25759,
            'sell_price' => 27759,
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('products', [
            'code' => 'MLAWP1',
            'provider_code' => 'MLAWP1',
            'category' => 'membership',
            'cost_price' => 31314,
            'sell_price' => 33314,
            'is_active' => true,
        ]);

        $this->assertDatabaseMissing('products', ['code' => 'CEKML']);
        $this->assertDatabaseMissing('products', ['code' => 'GPMBL14']);
        $this->assertDatabaseMissing('products', ['code' => 'MLBB5_INACTIVE']);

        $this->actingAs($admin)
            ->get('/admin/products')
            ->assertOk()
            ->assertSee('Rp 500.000')
            ->assertSee('25.759');

        $mla86 = Product::query()->where('code', 'MLA86')->firstOrFail();
        $this->actingAs($admin)
            ->put("/admin/products/{$mla86->id}", [
                'provider_code' => 'MLA86',
                'name' => '86 Diamonds',
                'sell_price' => '28.000',
                'is_active' => 1,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('products', [
            'id' => $mla86->id,
            'cost_price' => 25759,
            'sell_price' => 28000,
        ]);
    }

    public function test_artisan_command_updates_existing_products_without_adding_new_ones(): void
    {
        Product::query()->create([
            'code' => 'MLA86',
            'provider_code' => 'MLA86',
            'name' => '86 Diamonds',
            'category' => 'diamond',
            'cost_price' => 25000,
            'sell_price' => 27000,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Product::query()->create([
            'code' => 'MLBB10',
            'provider_code' => 'MLBB10',
            'name' => '10 Diamonds',
            'category' => 'diamond',
            'cost_price' => 3000,
            'sell_price' => 3800,
            'is_active' => false,
            'disabled_by_admin' => true,
            'sort_order' => 2,
        ]);

        Http::fake([
            'https://api.tokovoucher.net/member/produk/full*' => Http::response([
                'status' => 1,
                'data' => [
                    'operator' => [['id' => 2, 'nama' => 'Mobile Legends', 'status' => 1]],
                    'jenis' => [['id' => 20, 'nama' => 'Mobile Legends ID', 'operator_id' => 2, 'status' => 1]],
                    'produk' => [
                        ['kode_produk' => 'MLA86', 'nama' => '86 Diamonds Updated', 'price' => 26000, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 20],
                        ['kode_produk' => 'MLBB10', 'nama' => '10 Diamonds', 'price' => 3200, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 20],
                        ['kode_produk' => 'MLA172', 'nama' => '172 Diamonds', 'price' => 50000, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 20],
                    ],
                ],
            ], 200),
        ]);

        $this->artisan('tokovoucher:sync-products', [
            '--scope' => 'existing_only',
            '--margin' => 2500,
            '--overwrite-sell-price' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('products', [
            'code' => 'MLA86',
            'name' => '86 Diamonds Updated',
            'cost_price' => 26000,
            'sell_price' => 28500,
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('products', [
            'code' => 'MLBB10',
            'cost_price' => 3200,
            'is_active' => false,
        ]);

        $this->assertDatabaseMissing('products', ['code' => 'MLA172']);
    }

    public function test_tokovoucher_product_sync_is_scheduled_every_fifteen_minutes(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('tokovoucher:sync-products --scope=existing_only --overwrite-sell-price')
            ->assertSuccessful();
    }

    public function test_tiered_selling_price_calculation_and_rounding(): void
    {
        // < 10.000 => +500, ceil to 100
        $this->assertSame(2200, Product::calculateSellingPrice(1629)); // 1629 + 500 = 2129 -> 2200
        // 10.000 - 49.999 => +1300, ceil to 100
        $this->assertSame(26300, Product::calculateSellingPrice(24957)); // 24957 + 1300 = 26257 -> 26300
        $this->assertSame(32700, Product::calculateSellingPrice(31314)); // 31314 + 1300 = 32614 -> 32700
        // 50.000 - 149.999 => +2000, ceil to 100
        $this->assertSame(91700, Product::calculateSellingPrice(89697)); // 89697 + 2000 = 91697 -> 91700
        // >= 150.000 => +2%, ceil to 100
        $this->assertSame(162400, Product::calculateSellingPrice(159178)); // 159178 + 3184 = 162362 -> 162400
    }

    public function test_best_seller_scope_keeps_only_curated_store_products_active(): void
    {
        Product::query()->create([
            'code' => 'MLA343',
            'provider_code' => 'MLA343',
            'name' => '343 Diamonds',
            'category' => 'diamond',
            'cost_price' => 100381,
            'sell_price' => 102381,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Http::fake([
            'https://api.tokovoucher.net/member/produk/full*' => Http::response([
                'status' => 1,
                'data' => [
                    'operator' => [['id' => 2, 'nama' => 'Mobile Legends', 'status' => 1]],
                    'jenis' => [
                        ['id' => 4, 'nama' => 'Mobile Legends New ID', 'operator_id' => 2, 'status' => 1],
                        ['id' => 229, 'nama' => 'Mobile Legends Weekly Pass ID', 'operator_id' => 2, 'status' => 1],
                        ['id' => 876, 'nama' => 'Mobile Legends Global', 'operator_id' => 2, 'status' => 1],
                    ],
                    'produk' => [
                        ['kode_produk' => 'MLBB5', 'nama' => '5 Diamonds (5 + 0 Bonus)', 'price' => 1629, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 4],
                        ['kode_produk' => 'MLBB85', 'nama' => '85 Diamonds (77 + 8 Bonus)', 'price' => 24957, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 4],
                        ['kode_produk' => 'MLAWP1', 'nama' => '1x Weekly Diamond Pass', 'price' => 31314, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 229],
                        ['kode_produk' => 'MLBBGLOWDP', 'nama' => 'Weekly Diamond Pass', 'price' => 30467, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 876],
                        ['kode_produk' => 'MLA343', 'nama' => '343 Diamonds', 'price' => 100381, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 4],
                    ],
                ],
            ], 200),
        ]);

        $this->artisan('tokovoucher:sync-products', [
            '--scope' => 'best_seller',
            '--overwrite-sell-price' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('products', ['code' => 'MLBB5', 'region' => 'ID', 'sell_price' => 2200, 'is_active' => true]);
        $this->assertDatabaseHas('products', ['code' => 'MLBB85', 'region' => 'ID', 'sell_price' => 26300, 'is_active' => true]);
        $this->assertDatabaseHas('products', ['code' => 'MLAWP1', 'region' => 'ID', 'sell_price' => 32700, 'is_active' => true]);
        $this->assertDatabaseHas('products', ['code' => 'MLBBGLOWDP', 'region' => 'GLOBAL', 'sell_price' => 31800, 'is_active' => true]);
        $this->assertDatabaseHas('products', ['code' => 'MLA343', 'is_active' => false]);
    }

    public function test_existing_only_sync_auto_pauses_on_supplier_outage_and_recovers_when_restored(): void
    {
        Queue::fake();
        config()->set('services.whatsapp.admin_phones', ['628990001112']);

        Product::query()->create([
            'code' => 'MLBBGLOWDP',
            'provider_code' => 'MLBBGLOWDP',
            'name' => 'Weekly Diamond Pass',
            'category' => 'membership',
            'region' => 'GLOBAL',
            'cost_price' => 30240,
            'sell_price' => 31600,
            'is_active' => true,
            'disabled_by_admin' => false,
            'sort_order' => 1,
        ]);

        // 1. TokoVoucher sets status=0 (Gangguan) -> auto-pauses product and notifies admin
        Http::fakeSequence()
            ->push([
                'status' => 1,
                'data' => [
                    'operator' => [['id' => 2, 'nama' => 'Mobile Legends', 'status' => 1]],
                    'jenis' => [['id' => 876, 'nama' => 'Mobile Legends Global', 'operator_id' => 2, 'status' => 1]],
                    'produk' => [
                        ['kode_produk' => 'MLBBGLOWDP', 'nama' => 'Weekly Diamond Pass', 'price' => 30240, 'status' => 0, 'operator_id' => 2, 'jenis_id' => 876],
                    ],
                ],
            ], 200)
            ->push([
                'status' => 1,
                'data' => [
                    'operator' => [['id' => 2, 'nama' => 'Mobile Legends', 'status' => 1]],
                    'jenis' => [['id' => 876, 'nama' => 'Mobile Legends Global', 'operator_id' => 2, 'status' => 1]],
                    'produk' => [
                        ['kode_produk' => 'MLBBGLOWDP', 'nama' => 'Weekly Diamond Pass', 'price' => 30240, 'status' => 1, 'operator_id' => 2, 'jenis_id' => 876],
                    ],
                ],
            ], 200);

        $this->artisan('tokovoucher:sync-products', ['--scope' => 'existing_only'])->assertSuccessful();

        $this->assertDatabaseHas('products', [
            'code' => 'MLBBGLOWDP',
            'is_active' => false,
            'disabled_by_admin' => false,
            'supplier_active' => false,
        ]);
        Queue::assertPushed(SendWhatsappJob::class, fn ($job): bool => str_contains($job->message, 'GANGGUAN DI TOKOVOUCHER')
            && str_contains($job->message, 'MLBBGLOWDP'));

        // 2. TokoVoucher recovers status=1 -> auto-recovers back to active
        $this->artisan('tokovoucher:sync-products', ['--scope' => 'existing_only'])->assertSuccessful();

        $this->assertDatabaseHas('products', [
            'code' => 'MLBBGLOWDP',
            'is_active' => true,
            'disabled_by_admin' => false,
            'supplier_active' => true,
        ]);
        Queue::assertPushed(SendWhatsappJob::class, fn ($job): bool => str_contains($job->message, 'TOKOVOUCHER PULIH')
            && str_contains($job->message, 'MLBBGLOWDP'));
    }

    public function test_admin_products_displays_supplier_status_column_and_filters_supplier_down(): void
    {
        Http::fake([
            '*' => Http::response(['status' => 1, 'data' => ['saldo' => 500000]], 200),
        ]);

        Product::query()->create([
            'code' => 'ACTIVE1',
            'provider_code' => 'MLBBACTIVE1',
            'name' => 'Active Product',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 10000,
            'sell_price' => 11000,
            'is_active' => true,
            'disabled_by_admin' => false,
            'supplier_active' => true,
            'sort_order' => 1,
        ]);

        Product::query()->create([
            'code' => 'DOWN1',
            'provider_code' => 'MLBBDOWN1',
            'name' => 'Down Product',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 10000,
            'sell_price' => 11000,
            'is_active' => false,
            'disabled_by_admin' => false,
            'supplier_active' => false,
            'sort_order' => 2,
        ]);

        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->get('/admin/products')
            ->assertOk()
            ->assertSee('Status Supplier')
            ->assertSee('ACTIVE1')
            ->assertSee('DOWN1')
            ->assertSee('Gangguan');

        $this->actingAs($admin)
            ->get('/admin/products?status=supplier_down')
            ->assertOk()
            ->assertSee('DOWN1')
            ->assertDontSee('ACTIVE1');
    }
}
