<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\VipaymentCatalogManagerService;
use App\Services\VipaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VipaymentProductManagerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.vipayment.base_url', 'https://vip-reseller.co.id/api');
        config()->set('services.vipayment.api_id', 'VIP-SECRET-ID');
        config()->set('services.vipayment.api_key', 'VIP-SUPER-SECRET-KEY');
        config()->set('services.vipayment.price_tier', 'auto');
        Cache::forget(VipaymentCatalogManagerService::SNAPSHOT_CACHE_KEY);
        Cache::forget('vipayment_balance');
        Cache::forget('vipayment_account_level');
    }

    public function test_web_region_filter_limits_bulk_selection_across_pages(): void
    {
        Http::preventStrayRequests();
        $baseItem = [
            'service_type' => 'game',
            'operator_name' => 'Mobile Legends',
            'jenis_name' => 'Mobile Legends',
            'name' => '5 Diamonds',
            'region' => 'ID',
            'cost_price' => 1000,
            'available' => true,
        ];
        $philippines = array_map(fn (int $i): array => [...$baseItem, 'provider_code' => "MLPH{$i}-S13"], range(1, 11));
        Cache::put(VipaymentCatalogManagerService::SNAPSHOT_CACHE_KEY, [
            'fetched_at' => now()->toIso8601String(),
            'tier' => 'basic',
            'items' => [
                ...$philippines,
                [...$baseItem, 'provider_code' => 'MLPH15-S13', 'available' => false],
                [...$baseItem, 'provider_code' => 'MLA5-S13'],
                [...$baseItem, 'provider_code' => 'ML5_0-S1A'],
                [...$baseItem, 'provider_code' => 'ML5ID', 'jenis_name' => 'Mobile Legends Indonesia'],
                [...$baseItem, 'provider_code' => 'FF5', 'operator_name' => 'Free Fire', 'region' => 'GLOBAL'],
            ],
        ]);

        $this->actingAs(User::factory()->create());
        $this->get('/admin/products')->assertOk()->assertSee('id="vpm-region"', false);

        $filters = [
            'brand' => 'Mobile Legends',
            'catalog_region' => 'Filipina (PH)',
            'search' => '5 Diamonds',
            'available' => 'available',
            'import_status' => 'unimported',
            'per_page' => 10,
            'page' => 2,
        ];
        $this->getJson('/admin/products/vipayment/items?'.http_build_query($filters))
            ->assertOk()
            ->assertJsonPath('meta.total', 11)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.catalog_region', 'Filipina (PH)')
            ->assertJsonPath('items.0.region', 'ID')
            ->assertJsonPath('filtered_keys', array_map(fn (array $item): string => 'game:'.$item['provider_code'], $philippines))
            ->assertJsonPath('catalog_regions', ['Filipina (PH)', 'Indonesia (ID)', 'Region belum diketahui', 'Varian A (region belum diketahui)']);

        $this->getJson('/admin/products/vipayment/items?'.http_build_query(['catalog_region' => 'Varian A (region belum diketahui)']))
            ->assertOk()
            ->assertJsonPath('filtered_keys', ['game:MLA5-S13']);

        $legacy = app(VipaymentCatalogManagerService::class)->queryItems($filters);
        $this->assertArrayNotHasKey('catalog_regions', $legacy);
        $this->assertArrayNotHasKey('catalog_region', $legacy['items'][0]);
        $this->assertSame(14, $legacy['meta']['total']);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_web_variant_filter_uses_supplier_labels_without_changing_regions(): void
    {
        Http::preventStrayRequests();
        $base = [
            'service_type' => 'game',
            'operator_name' => 'Mobile Legends',
            'jenis_name' => 'Mobile Legends',
            'name' => '5 Diamonds',
            'region' => 'ID',
            'cost_price' => 1000,
            'available' => true,
        ];
        Cache::put(VipaymentCatalogManagerService::SNAPSHOT_CACHE_KEY, [
            'fetched_at' => now()->toIso8601String(),
            'tier' => 'basic',
            'items' => [
                [...$base, 'provider_code' => 'MLA5-S13'],
                [...$base, 'provider_code' => 'ML5B', 'jenis_name' => 'Mobile Legends B'],
                [...$base, 'provider_code' => 'MLPH5', 'region' => 'PH'],
                [...$base, 'provider_code' => 'FF5', 'operator_name' => 'Free Fire', 'jenis_name' => 'Free Fire'],
            ],
        ]);
        $this->actingAs(User::factory()->create());
        $url = '/admin/products/vipayment/items';

        $this->getJson($url.'?catalog_variant=A')->assertOk()
            ->assertJsonPath('catalog_variants', ['A', 'B'])
            ->assertJsonPath('filtered_keys', ['game:MLA5-S13']);
        $this->getJson($url.'?catalog_variant=B')->assertOk()
            ->assertJsonPath('filtered_keys', ['game:ML5B'])
            ->assertJsonPath('items.0.region', 'ID')
            ->assertJsonPath('items.0.catalog_region', 'Region belum diketahui');
        $this->getJson($url.'?brand=Free%20Fire')->assertOk()
            ->assertJsonPath('catalog_variants', [])
            ->assertJsonPath('filtered_keys', ['game:FF5']);
        $this->getJson($url.'?catalog_variant=Z')->assertOk()
            ->assertJsonPath('filtered_keys', []);

        $legacy = app(VipaymentCatalogManagerService::class)->queryItems(['catalog_variant' => 'B'], includeCatalogRegions: true);
        $this->assertArrayNotHasKey('catalog_variants', $legacy);
        $this->assertSame(4, $legacy['meta']['total']);
    }

    public function test_ace_racer_catalog_region_override_is_scoped_to_s17_and_s48(): void
    {
        Http::preventStrayRequests();
        Cache::put('vipayment_balance', ['ok' => true, 'balance' => 0]);
        Cache::put('vipayment_account_level', 'Basic');
        $baseItem = [
            'service_type' => 'game',
            'operator_id' => null,
            'operator_name' => 'Ace Racer',
            'jenis_name' => 'Ace Racer',
            'name' => '60 + 5 Tokens',
            'region' => 'ID',
            'cost_price' => 1000,
            'available' => true,
        ];
        Cache::put(VipaymentCatalogManagerService::SNAPSHOT_CACHE_KEY, [
            'fetched_at' => now()->toIso8601String(),
            'tier' => 'basic',
            'items' => [
                [...$baseItem, 'provider_code' => 'ACE60-S17'],
                [...$baseItem, 'provider_code' => 'ACE250-S48'],
                [...$baseItem, 'provider_code' => 'ACE680-S49'],
                [...$baseItem, 'provider_code' => 'ACE680-S17', 'region' => 'PH'],
                [...$baseItem, 'provider_code' => 'ACE90-S48', 'operator_name' => 'Other Game'],
            ],
        ]);
        $owner = User::factory()->create();
        $this->actingAs($owner)->getJson('/admin/products/vipayment/items?'.http_build_query([
            'brand' => 'Ace Racer',
            'catalog_region' => 'Indonesia (ID)',
        ]))->assertOk()->assertJsonPath('filtered_keys', ['game:ACE60-S17', 'game:ACE250-S48']);

        $url = '/api/v1/backoffice/products/vipayment';
        $catalog = $this->withToken($owner->createToken('test')->plainTextToken)
            ->getJson($url.'?include_catalog_regions=1')->assertOk()->json('catalog.items');
        $byCode = collect($catalog)->keyBy('provider_code');
        $this->assertSame('Indonesia (ID)', $byCode['ACE60-S17']['catalog_region']);
        $this->assertSame('Indonesia (ID)', $byCode['ACE250-S48']['catalog_region']);
        $this->assertSame('Region belum diketahui', $byCode['ACE680-S49']['catalog_region']);
        $this->assertSame('Region belum diketahui', $byCode['ACE90-S48']['catalog_region']);
        $this->assertSame('Filipina (PH)', $byCode['ACE680-S17']['catalog_region']);
        $this->assertSame('PH', $byCode['ACE680-S17']['region']);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('catalog.items.0.catalog_region');
        $this->assertDatabaseCount('products', 0);
    }

    public function test_v1_opt_in_import_reviews_pricing_without_breaking_legacy_clients(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://vip-reseller.co.id/api/profile' => Http::response(['result' => true, 'data' => ['balance' => 0, 'level' => 'Basic']])]);
        Cache::put('vipayment_balance', ['ok' => true, 'balance' => 0]);
        $snapshot = [
            'fetched_at' => now()->toIso8601String(),
            'tier' => 'basic',
            'items' => array_map(fn (string $code): array => [
                'provider_code' => $code,
                'service_type' => 'game',
                'operator_id' => null,
                'operator_name' => 'Mobile Legends',
                'jenis_name' => 'Mobile Legends',
                'name' => '5 Diamonds',
                'category' => 'diamond',
                'region' => 'ID',
                'cost_price' => 1676,
                'available' => true,
            ], ['MLPH1', 'MLA1', 'ML2']),
        ];
        Cache::put(VipaymentCatalogManagerService::SNAPSHOT_CACHE_KEY, $snapshot);
        $url = '/api/v1/backoffice/products/vipayment';
        $viewer = User::factory()->withRole(User::ROLE_OPERATOR, ['products.view'])->create();
        $owner = User::factory()->create();
        $this->withToken($viewer->createToken('test')->plainTextToken)
            ->getJson($url.'?include_catalog_regions=1')->assertOk()
            ->assertJsonPath('catalog.items.0.catalog_region', 'Filipina (PH)')
            ->assertJsonPath('catalog.items.0.region', 'ID')
            ->assertJsonPath('catalog.items.1.catalog_region', 'Varian A (region belum diketahui)');
        $this->getJson($url)->assertOk()->assertJsonMissingPath('catalog.items.0.catalog_region');
        $this->postJson($url.'/preview', ['review_import' => true])->assertForbidden();
        $this->postJson($url.'/execute', ['review_import' => true])->assertForbidden();
        auth()->forgetGuards();
        $this->withToken($owner->createToken('test')->plainTextToken);
        $payload = [
            'mode' => 'import_selected', 'review_import' => true, 'selected_keys' => ['game:MLPH1'],
            'margin_mode' => 'percent', 'margin_value' => 3, 'rounding_mode' => 'ceil_100',
            'publication' => 'draft',
        ];
        $this->postJson($url.'/preview', [...$payload, 'selected_keys' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('selected_keys');
        $this->postJson($url.'/preview', [...$payload, 'margin_value' => 1.234])
            ->assertUnprocessable()->assertJsonValidationErrors('margin_value');
        $this->postJson($url.'/execute', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('price_preview_token');
        $preview = $this->postJson($url.'/preview', $payload)->assertOk()
            ->assertJsonPath('pricing.cost', 1676)->assertJsonPath('pricing.sell', 1800)
            ->assertJsonPath('pricing.gross_profit', 124);
        $this->assertDatabaseCount('products', 0);
        $snapshot['items'][0]['available'] = false;
        Cache::put(VipaymentCatalogManagerService::SNAPSHOT_CACHE_KEY, $snapshot);
        $this->postJson($url.'/execute', [...$payload, 'price_preview_token' => $preview->json('price_preview_token')])
            ->assertUnprocessable();
        $this->assertDatabaseCount('products', 0);
        $token = $this->postJson($url.'/preview', $payload)->assertOk()->json('price_preview_token');
        $this->postJson($url.'/execute', [...$payload, 'price_preview_token' => $token, 'include_catalog_regions' => true])
            ->assertOk()->assertJsonPath('added', 1)->assertJsonPath('catalog.items.0.catalog_region', 'Filipina (PH)');
        $this->assertDatabaseHas('products', ['provider_code' => 'MLPH1', 'markup_percent' => 3, 'markup_rounding' => 'ceil_100']);

        $legacy = ['mode' => 'import_selected', 'selected_keys' => ['game:ML2'], 'margin_mode' => 'percent', 'margin_value' => 5];
        $this->postJson($url.'/preview', $legacy)->assertOk()->assertJsonMissingPath('pricing');
        $this->postJson($url.'/execute', $legacy)->assertOk()->assertJsonPath('added', 1);
        $this->assertDatabaseHas('products', ['provider_code' => 'ML2', 'markup_percent' => null]);
        $this->assertDatabaseMissing('products', ['provider_code' => 'MLA1']);
        $snapshot['items'][0]['cost_price'] = 10000;
        Cache::put(VipaymentCatalogManagerService::SNAPSHOT_CACHE_KEY, $snapshot);
        $this->postJson($url.'/execute', ['mode' => 'update_cost_existing'])->assertOk();
        $this->assertDatabaseHas('products', ['provider_code' => 'MLPH1', 'cost_price' => 10000, 'sell_price' => 10300]);
    }

    public function test_fetch_catalog_caches_without_writing_db_and_never_exposes_credentials(): void
    {
        Http::fake([
            'https://vip-reseller.co.id/api/profile' => Http::response([
                'result' => true,
                'data' => ['balance' => 250000, 'level' => 'Basic', 'username' => 'mystre'],
            ], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => [
                    ['code' => 'ML86-S1', 'game' => 'Mobile Legends A', 'name' => '86 Diamonds', 'price' => ['basic' => 25000], 'status' => 'available'],
                    ['code' => 'FF70-S1', 'game' => 'Free Fire', 'name' => '70 Diamonds', 'price' => ['basic' => 9000], 'status' => 'empty'],
                    ...array_map(fn (int $i): array => [
                        'code' => 'ML-FIXTURE-'.$i, 'game' => 'Mobile Legends A', 'name' => ($i + 100).' Diamonds',
                        'price' => ['basic' => 30000], 'status' => 'available',
                    ], range(1, 9)),
                ],
            ], 200),
            'https://vip-reseller.co.id/api/prepaid' => Http::response([
                'result' => true,
                'data' => [
                    ['brand' => 'PLN', 'code' => 'PLN20', 'name' => 'Token 20k', 'price' => ['basic' => 20100], 'status' => 'available', 'category' => 'PLN', 'type' => 'pln-token'],
                ],
            ], 200),
        ]);

        $admin = User::factory()->create();

        $res = $this->actingAs($admin)
            ->postJson('/admin/products/vipayment/fetch')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('catalog.summary.total_remote', 12)
            ->assertJsonPath('catalog.summary.total_brands', 3)
            ->assertJsonPath('catalog.summary.total_available', 11)
            ->assertJsonPath('catalog.summary.total_unavailable', 1)
            ->assertJsonPath('catalog.summary.total_imported', 0)
            ->assertJsonPath('catalog.summary.total_unimported', 12);

        // Fetch MUST NOT auto-insert into products table
        $this->assertDatabaseCount('products', 0);

        // Credentials must never appear in response body or rendered page
        $this->assertStringNotContainsString('VIP-SUPER-SECRET-KEY', $res->getContent());
        $this->assertStringNotContainsString('VIP-SECRET-ID', $res->getContent());

        $page = $this->actingAs($admin)->get('/admin/products')->assertOk();
        $page->assertSee('id="admin-mobile-menu"', false);
        $page->assertSee('id="vpm-select-filtered"', false);
        $page->assertSee('id="vpm-select-page"', false);
        $page->assertSee('id="vpm-add-selected"', false);
        $page->assertSee('id="vpm-refresh-btn"', false);
        $page->assertSee('id="vpm-brand" role="combobox"', false);
        $page->assertSee('id="vpm-brand-options" role="listbox"', false);
        $page->assertSee('id="vpm-stock"', false);
        $page->assertSee('id="vpm-sort"', false);
        $page->assertSee('id="vpm-reset"', false);
        $page->assertSee('Tambah satu produk');
        $page->assertSee('id="produk-toko"', false);
        $page->assertSee('<dialog id="vpm-confirm-modal"', false);
        $page->assertDontSee('VIP-SUPER-SECRET-KEY');
        $page->assertDontSee('VIP-SECRET-ID');

        $keys = $this->getJson('/admin/products/vipayment/items?available=available&per_page=10')
            ->assertOk()
            ->assertJsonCount(10, 'items')
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(11, 'filtered_keys')
            ->json('filtered_keys');

        $this->getJson('/admin/products/vipayment/items?brand=Mobile%20Legends&search=Diamonds&available=available&sort_by=cost_price&sort_dir=asc')
            ->assertOk()
            ->assertJsonPath('meta.total', 10)
            ->assertJsonPath('items.0.provider_code', 'ML86-S1')
            ->assertJsonPath('items.0.cost_price', 25000);
        $this->getJson('/admin/products/vipayment/items?brand=Mobile%20Legends&search=Diamonds&available=available&sort_by=cost_price&sort_dir=desc')
            ->assertOk()
            ->assertJsonPath('meta.total', 10)
            ->assertJsonPath('items.0.cost_price', 30000)
            ->assertJsonPath('items.9.provider_code', 'ML86-S1');
        $this->getJson('/admin/products/vipayment/items?available=empty')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.provider_code', 'FF70-S1');

        $this->postJson('/admin/products/vipayment/preview', [
            'mode' => 'import_selected',
            'selected_keys' => $keys,
        ])->assertOk()->assertJsonPath('summary.to_create', 11);
        $this->postJson('/admin/products/vipayment/execute', [
            'mode' => 'import_selected',
            'selected_keys' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('selected_keys');
        $this->postJson('/admin/products/vipayment/preview', [
            'mode' => 'import_selected',
            'selected_keys' => ['game:ML86-S1'],
        ])->assertOk()->assertJsonPath('summary.to_create', 1);
        $this->assertDatabaseCount('products', 0);

        $this->actingAs($admin)->get('/admin/products/vipayment')->assertRedirect('/admin/products');

        // Permission guard: CS user without products.manage cannot fetch or execute
        $cs = User::factory()->withRole(User::ROLE_CS, ['dashboard', 'products.view'])->create();
        $this->actingAs($cs)->get('/admin/products')->assertOk()
            ->assertSee('Mode lihat saja')
            ->assertDontSee('id="bulk-import-all"', false)
            ->assertDontSee('id="vpm-select-page"', false)
            ->assertDontSee('id="vpm-refresh-btn"', false)
            ->assertDontSee('<dialog id="vpm-confirm-modal"', false);
        $this->actingAs($cs)->postJson('/admin/products/vipayment/fetch')->assertForbidden();
        $this->actingAs($cs)->postJson('/admin/products/vipayment/execute', ['mode' => 'sync_all_existing'])->assertForbidden();

        // API v1 Backoffice VIPayment Manager endpoints (for Flutter app)
        $this->app['auth']->forgetGuards();
        $ownerToken = $admin->createToken('flutter-test')->plainTextToken;
        $this->withToken($ownerToken)
            ->getJson('/api/v1/backoffice/products/vipayment')
            ->assertOk()
            ->assertJsonPath('catalog.summary.total_remote', 12);

        $this->withToken($ownerToken)
            ->postJson('/api/v1/backoffice/products/vipayment/execute', [
                'mode' => 'import_selected',
                'selected_keys' => ['game:ML86-S1'],
                'publication' => 'web_and_bot',
                'margin_mode' => 'tiered',
            ])
            ->assertOk()
            ->assertJsonPath('added', 1);

        $this->assertDatabaseHas('products', [
            'provider_code' => 'ML86-S1',
            'show_in_web' => true,
            'show_in_bot' => true,
            'is_active' => true,
        ]);
        $this->assertSame(1, Product::botActiveGames()->count());

        $this->actingAs($admin)->postJson('/admin/products/vipayment/execute', [
            'mode' => 'import_selected',
            'selected_keys' => $keys,
            'publication' => 'web_only',
            'margin_mode' => 'tiered',
        ])->assertOk()->assertJsonPath('added', 10)->assertJsonPath('skipped', 1)->assertJsonPath('failed', 0);
        $this->assertDatabaseCount('products', 11);
        $this->assertDatabaseHas('products', ['provider_code' => 'ML86-S1', 'show_in_bot' => true]);
        $this->assertDatabaseHas('products', ['provider_code' => 'ML-FIXTURE-1', 'sell_price' => 31300, 'show_in_bot' => false]);
        $this->assertDatabaseMissing('products', ['provider_code' => 'FF70-S1']);
        $this->postJson('/admin/products/vipayment/execute', [
            'mode' => 'import_selected',
            'selected_keys' => $keys,
        ])->assertOk()->assertJsonPath('added', 0)->assertJsonPath('skipped', 11);
    }

    public function test_profile_uses_derived_signature_and_reports_access_denied(): void
    {
        config()->set('services.vipayment.api_id', ' VIP-SECRET-ID ');
        config()->set('services.vipayment.api_key', ' VIP-SUPER-SECRET-KEY ');
        Http::preventStrayRequests();
        Http::fake([
            'https://vip-reseller.co.id/api/profile' => Http::sequence()
                ->push(['result' => false, 'message' => 'is not permitted'])
                ->push('Forbidden', 403)
                ->push(['result' => true, 'data' => ['balance' => 1000]], 200),
        ]);

        $vipayment = app(VipaymentService::class);
        foreach (range(1, 2) as $attempt) {
            $result = $vipayment->profile();
            $this->assertFalse($result['ok']);
            $this->assertStringContainsString('whitelist IP publik server', $result['message']);
            $this->assertStringNotContainsString('VIP-SUPER-SECRET-KEY', $result['message']);
        }
        $this->assertTrue($vipayment->profile()['ok']);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://vip-reseller.co.id/api/profile'
            && $request['key'] === 'VIP-SUPER-SECRET-KEY'
            && $request['sign'] === md5('VIP-SECRET-ID'.'VIP-SUPER-SECRET-KEY'));
    }

    public function test_import_selected_with_margin_rounding_publication_modes_and_duplicate_prevention(): void
    {
        Http::fake([
            'https://vip-reseller.co.id/api/profile' => Http::response(['result' => true, 'data' => ['balance' => 100000, 'level' => 'Basic']], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => [
                    ['code' => 'ML86-S1', 'game' => 'Mobile Legends A', 'name' => '86 Diamonds', 'price' => ['basic' => 25123], 'status' => 'available'],
                    ['code' => 'FF70-S1', 'game' => 'Free Fire', 'name' => '70 Diamonds', 'price' => ['basic' => 9100], 'status' => 'available'],
                    ['code' => 'PUBG60', 'game' => 'PUBG Mobile', 'name' => '60 UC', 'price' => ['basic' => 15000], 'status' => 'available'],
                    ['code' => 'VAL475', 'game' => 'Valorant', 'name' => '475 VP', 'price' => ['basic' => 50000], 'status' => 'empty'],
                ],
            ], 200),
            'https://vip-reseller.co.id/api/prepaid' => Http::response(['result' => true, 'data' => []], 200),
        ]);

        $admin = User::factory()->create();
        $this->actingAs($admin)->postJson('/admin/products/vipayment/fetch')->assertOk();

        // 1. Preview import_selected with percent margin (10%) + ceil_500 + web_only
        $this->actingAs($admin)
            ->postJson('/admin/products/vipayment/preview', [
                'mode' => 'import_selected',
                'selected_keys' => ['game:ML86-S1'],
                'publication' => 'web_only',
                'margin_mode' => 'percent',
                'margin_value' => 10,
                'rounding_mode' => 'ceil_500',
            ])
            ->assertOk()
            ->assertJsonPath('summary.to_create', 1)
            ->assertJsonPath('summary.publication_label', 'Web Saja')
            ->assertJsonPath('pricing.sell', 28000);

        // Execute import -> 25123 + 10% (2512) = 27635 -> ceil_500 = 28000
        $this->actingAs($admin)
            ->postJson('/admin/products/vipayment/execute', [
                'mode' => 'import_selected',
                'selected_keys' => ['game:ML86-S1'],
                'publication' => 'web_only',
                'margin_mode' => 'percent',
                'margin_value' => 10,
                'rounding_mode' => 'ceil_500',
            ])
            ->assertOk()
            ->assertJsonPath('added', 1)
            ->assertJsonPath('failed', 0);

        $this->assertDatabaseHas('products', [
            'provider_code' => 'ML86-S1',
            'sell_price' => 28000,
            'show_in_web' => true,
            'show_in_bot' => false,
            'is_active' => true,
        ]);

        // Re-running import_selected on already-imported key MUST skip without creating duplicates
        $this->actingAs($admin)
            ->postJson('/admin/products/vipayment/execute', [
                'mode' => 'import_selected',
                'selected_keys' => ['game:ML86-S1'],
                'publication' => 'web_and_bot',
            ])
            ->assertOk()
            ->assertJsonPath('added', 0)
            ->assertJsonPath('skipped', 1);

        $this->assertSame(1, Product::query()->where('provider_code', 'ML86-S1')->count());
        $this->assertDatabaseCount('products', 1);

        // 2. Test bot_only, web_and_bot, and draft publication modes
        $this->actingAs($admin)->postJson('/admin/products/vipayment/execute', [
            'mode' => 'import_selected',
            'selected_keys' => ['game:FF70-S1'],
            'publication' => 'bot_only',
            'margin_mode' => 'flat',
            'margin_value' => 1000,
            'rounding_mode' => 'none',
        ])->assertOk()->assertJsonPath('added', 1);

        $this->assertDatabaseHas('products', [
            'provider_code' => 'FF70-S1',
            'sell_price' => 10100,
            'show_in_web' => false,
            'show_in_bot' => true,
            'is_active' => true,
        ]);

        $this->actingAs($admin)->postJson('/admin/products/vipayment/execute', [
            'mode' => 'import_selected',
            'selected_keys' => ['game:PUBG60'],
            'publication' => 'web_and_bot',
            'margin_mode' => 'manual',
            'manual_prices' => ['game:PUBG60' => 17777],
        ])->assertOk()->assertJsonPath('added', 1);

        $this->assertDatabaseHas('products', [
            'provider_code' => 'PUBG60',
            'sell_price' => 17777,
            'has_manual_price' => true,
            'show_in_web' => true,
            'show_in_bot' => true,
        ]);

        $this->actingAs($admin)->postJson('/admin/products/vipayment/execute', [
            'mode' => 'import_selected',
            'selected_keys' => ['game:VAL475'],
            'publication' => 'draft',
            'margin_mode' => 'tiered',
            'rounding_mode' => 'ceil_1000',
        ])->assertOk()->assertJsonPath('added', 1);

        $this->assertDatabaseHas('products', [
            'provider_code' => 'VAL475',
            'sell_price' => 52000,
            'is_active' => false,
            'disabled_by_admin' => true,
            'show_in_web' => false,
            'show_in_bot' => false,
        ]);
    }

    public function test_web_bulk_markup_review_persists_per_item_and_updates_after_cost_changes(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://vip-reseller.co.id/api/profile' => Http::response(['result' => true, 'data' => ['balance' => 100000, 'level' => 'Basic']]),
            'https://vip-reseller.co.id/api/game-feature' => Http::response(['result' => true, 'data' => [
                ['code' => 'ML86-S1', 'game' => 'Mobile Legends A', 'name' => '86 Diamonds', 'price' => ['basic' => 20000], 'status' => 'available'],
                ['code' => 'ML172-S1', 'game' => 'Mobile Legends A', 'name' => '172 Diamonds', 'price' => ['basic' => 40000], 'status' => 'available'],
                ['code' => 'ML5-S1', 'game' => 'Mobile Legends A', 'name' => '5 Diamonds', 'price' => ['basic' => 1000], 'status' => 'available'],
            ]]),
            'https://vip-reseller.co.id/api/prepaid' => Http::response(['result' => true, 'data' => []]),
        ]);
        $this->actingAs(User::factory()->create())->postJson('/admin/products/vipayment/fetch')->assertOk();
        $payload = [
            'mode' => 'import_selected',
            'selected_keys' => ['game:ML86-S1', 'game:ML172-S1'],
            'margin_mode' => 'percent',
            'margin_value' => 3.25,
        ];

        foreach ([null, 0, -3, 0.001, 100.01, 'invalid'] as $invalid) {
            $this->postJson('/admin/products/vipayment/preview', [...$payload, 'margin_value' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('margin_value');
        }
        $this->postJson('/admin/products/vipayment/execute', [...$payload, 'margin_value' => 101])
            ->assertUnprocessable()->assertJsonValidationErrors('margin_value');

        $preview = $this->postJson('/admin/products/vipayment/preview', $payload)->assertOk()
            ->assertJsonPath('pricing.cost', 60000)
            ->assertJsonPath('pricing.sell', 62000)
            ->assertJsonPath('pricing.gross_profit', 2000);
        $this->assertDatabaseCount('products', 0);
        $token = $preview->json('price_preview_token');
        $this->postJson('/admin/products/vipayment/execute', [...$payload, 'price_preview_token' => str_repeat('0', 64)])
            ->assertUnprocessable();
        $this->assertDatabaseCount('products', 0);
        $this->postJson('/admin/products/vipayment/execute', [...$payload, 'price_preview_token' => $token])
            ->assertOk()->assertJsonPath('added', 2);
        $this->assertDatabaseHas('products', ['provider_code' => 'ML86-S1', 'sell_price' => 20700, 'markup_percent' => 3.25, 'markup_rounding' => 'ceil_100', 'has_manual_price' => false]);
        $this->assertDatabaseHas('products', ['provider_code' => 'ML172-S1', 'sell_price' => 41300, 'markup_percent' => 3.25]);

        $this->postJson('/admin/products/vipayment/execute', [...$payload, 'margin_value' => 5])
            ->assertOk()->assertJsonPath('added', 0)->assertJsonPath('skipped', 2);
        $this->postJson('/admin/products/vipayment/execute', [
            'mode' => 'import_selected', 'selected_keys' => ['game:ML5-S1'],
            'margin_mode' => 'manual', 'manual_prices' => ['game:ML5-S1' => 1100],
        ])->assertOk()->assertJsonPath('added', 1);

        $snapshot = Cache::get(VipaymentCatalogManagerService::SNAPSHOT_CACHE_KEY);
        foreach ($snapshot['items'] as &$item) {
            $item['cost_price'] += 10000;
        }
        unset($item);
        Cache::put(VipaymentCatalogManagerService::SNAPSHOT_CACHE_KEY, $snapshot);

        $this->postJson('/admin/products/vipayment/execute', ['mode' => VipaymentCatalogManagerService::MODE_UPDATE_COST, 'selected_keys' => ['game:ML86-S1']])->assertOk();
        $this->assertDatabaseHas('products', ['provider_code' => 'ML86-S1', 'cost_price' => 30000, 'sell_price' => 31000, 'markup_percent' => 3.25]);
        $this->postJson('/admin/products/vipayment/execute', ['mode' => 'sync_all_existing'])->assertOk();
        $this->assertDatabaseHas('products', ['provider_code' => 'ML172-S1', 'cost_price' => 50000, 'sell_price' => 51700, 'markup_percent' => 3.25]);
        $this->assertDatabaseHas('products', ['provider_code' => 'ML5-S1', 'cost_price' => 11000, 'sell_price' => 1100, 'markup_percent' => null, 'has_manual_price' => true]);
    }

    public function test_modes_update_cost_sell_availability_protect_manual_and_custom_data(): void
    {
        $manualProd = Product::query()->create([
            'code' => 'ML86-S1',
            'provider_code' => 'ML86-S1',
            'service_type' => 'game',
            'operator_name' => 'Mobile Legends',
            'name' => '86 DM Paket Spesial',
            'has_custom_name' => true,
            'image_url' => 'https://cdn.example/ml.png',
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 24000,
            'sell_price' => 29999,
            'has_manual_price' => true,
            'is_active' => true,
            'disabled_by_admin' => false,
            'supplier_active' => true,
            'show_in_bot' => true,
            'show_in_web' => true,
            'sort_order' => 1,
        ]);

        $autoProd = Product::query()->create([
            'code' => 'ML172-S1',
            'provider_code' => 'ML172-S1',
            'service_type' => 'game',
            'operator_name' => 'Mobile Legends',
            'name' => '172 Diamonds',
            'has_custom_name' => false,
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 48000,
            'sell_price' => 49500,
            'has_manual_price' => false,
            'is_active' => true,
            'disabled_by_admin' => false,
            'supplier_active' => true,
            'show_in_bot' => false,
            'show_in_web' => true,
            'sort_order' => 2,
        ]);

        Http::fake([
            'https://vip-reseller.co.id/api/profile' => Http::response(['result' => true, 'data' => ['balance' => 100000, 'level' => 'Basic']], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => [
                    ['code' => 'ML86-S1', 'game' => 'Mobile Legends A', 'name' => '86 Diamonds API', 'price' => ['basic' => 25500], 'status' => 'empty'],
                    ['code' => 'ML172-S1', 'game' => 'Mobile Legends A', 'name' => '172 Diamonds API', 'price' => ['basic' => 50000], 'status' => 'available'],
                ],
            ], 200),
            'https://vip-reseller.co.id/api/prepaid' => Http::response(['result' => true, 'data' => []], 200),
        ]);

        $admin = User::factory()->create();
        $this->actingAs($admin)->postJson('/admin/products/vipayment/fetch')->assertOk();

        // Mode 2: update_cost_existing
        $this->actingAs($admin)->postJson('/admin/products/vipayment/execute', [
            'mode' => 'update_cost_existing',
            'selected_keys' => ['game:ML86-S1'],
        ])->assertOk()->assertJsonPath('updated', 1)->assertJsonPath('price_changed', 0);

        $manualProd->refresh();
        $this->assertSame(25500, $manualProd->cost_price);
        $this->assertSame(29999, $manualProd->sell_price);

        // Mode 3: update_sell_price -> protects manualProd, updates autoProd
        $this->actingAs($admin)->postJson('/admin/products/vipayment/preview', [
            'mode' => 'update_sell_price',
            'margin_mode' => 'tiered',
            'rounding_mode' => 'ceil_100',
            'overwrite_manual_price' => false,
        ])->assertOk()->assertJsonPath('summary.protected_manual_prices', 1)->assertJsonPath('summary.to_update', 1);

        $this->actingAs($admin)->postJson('/admin/products/vipayment/execute', [
            'mode' => 'update_sell_price',
            'margin_mode' => 'tiered',
            'rounding_mode' => 'ceil_100',
            'overwrite_manual_price' => false,
        ])->assertOk()->assertJsonPath('updated', 1)->assertJsonPath('price_changed', 1);

        $this->assertSame(29999, $manualProd->fresh()->sell_price);
        $this->assertSame(52000, $autoProd->fresh()->sell_price);

        // Mode 4: update_availability
        $this->actingAs($admin)->postJson('/admin/products/vipayment/execute', [
            'mode' => 'update_availability',
            'selected_keys' => ['game:ML86-S1'],
        ])->assertOk()->assertJsonPath('updated', 1);

        $this->assertFalse($manualProd->fresh()->supplier_active);
        $this->assertFalse($manualProd->fresh()->is_active);
        $this->assertSame('86 DM Paket Spesial', $manualProd->fresh()->name);
        $this->assertSame('https://cdn.example/ml.png', $manualProd->fresh()->image_url);
    }

    public function test_modes_sync_brand_and_sync_all_existing_with_audit_and_loss_warning(): void
    {
        $manualProd = Product::query()->create([
            'code' => 'ML86-S1',
            'provider_code' => 'ML86-S1',
            'service_type' => 'game',
            'operator_name' => 'Mobile Legends',
            'name' => '86 DM Custom',
            'has_custom_name' => true,
            'category' => 'diamond',
            'region' => 'ID',
            'cost_price' => 24000,
            'sell_price' => 29999,
            'has_manual_price' => true,
            'is_active' => true,
            'disabled_by_admin' => false,
            'supplier_active' => true,
            'show_in_bot' => true,
            'show_in_web' => true,
            'sort_order' => 1,
        ]);

        $trx = Transaction::query()->create([
            'invoice_no' => 'INV-HIST-M1',
            'customer_phone' => '628111222333',
            'product_id' => $manualProd->id,
            'product_code' => $manualProd->code,
            'product_name' => $manualProd->name,
            'game_id' => '12345678',
            'server_id' => '2021',
            'sell_price' => 29999,
            'cost_price' => 24000,
            'payment_fee' => 0,
            'net_profit' => 5999,
            'payment_status' => Transaction::PAY_PAID,
            'order_status' => Transaction::ORDER_SUCCESS,
        ]);

        Http::fake([
            'https://vip-reseller.co.id/api/profile' => Http::response(['result' => true, 'data' => ['balance' => 100000, 'level' => 'Basic']], 200),
            'https://vip-reseller.co.id/api/game-feature' => Http::response([
                'result' => true,
                'data' => [
                    ['code' => 'ML86-S1', 'game' => 'Mobile Legends A', 'name' => '86 Diamonds API', 'price' => ['basic' => 25500], 'status' => 'available'],
                    ['code' => 'FF5-S1', 'game' => 'Free Fire', 'name' => '5 Diamonds FF', 'price' => ['basic' => 900], 'status' => 'available'],
                    ['code' => 'FF999-S1', 'game' => 'Free Fire', 'name' => '999 Diamonds Event', 'price' => ['basic' => 130000], 'status' => 'available'],
                ],
            ], 200),
            'https://vip-reseller.co.id/api/prepaid' => Http::response(['result' => true, 'data' => []], 200),
        ]);

        $admin = User::factory()->create();
        $this->actingAs($admin)->postJson('/admin/products/vipayment/fetch')->assertOk();

        // Preview loss warning when flat margin = 0 and rounding = none -> sell_price == cost_price
        $this->actingAs($admin)->postJson('/admin/products/vipayment/preview', [
            'mode' => 'import_selected',
            'selected_keys' => ['game:FF5-S1'],
            'margin_mode' => 'flat',
            'margin_value' => 0,
            'rounding_mode' => 'none',
        ])->assertOk()->assertJsonPath('summary.loss_warnings', 1);

        // Mode 5: sync_brand with only_popular=1 -> imports FF5-S1 (popular) and skips FF999-S1
        $this->actingAs($admin)->postJson('/admin/products/vipayment/execute', [
            'mode' => 'sync_brand',
            'brand' => 'Free Fire',
            'include_new' => true,
            'only_popular' => true,
            'publication' => 'web_only',
            'margin_mode' => 'flat',
            'margin_value' => 500,
        ])->assertOk()->assertJsonPath('added', 1);

        $this->assertDatabaseHas('products', ['provider_code' => 'FF5-S1', 'sell_price' => 1400, 'show_in_web' => true, 'show_in_bot' => false]);
        $this->assertDatabaseMissing('products', ['provider_code' => 'FF999-S1']);

        // Mode 6: sync_all_existing with overwrite_manual_price=1 -> updates manualProd price, preserves internal ID & transaction
        $this->actingAs($admin)->postJson('/admin/products/vipayment/execute', [
            'mode' => 'sync_all_existing',
            'update_sell_price' => true,
            'overwrite_manual_price' => true,
            'margin_mode' => 'flat',
            'margin_value' => 3000,
            'rounding_mode' => 'none',
        ])->assertOk();

        $this->assertSame(28500, $manualProd->fresh()->sell_price);
        $this->assertSame('86 DM Custom', $manualProd->fresh()->name);
        $this->assertSame($manualProd->id, $trx->fresh()->product_id);
        $this->assertDatabaseHas('activity_logs', ['action' => 'product.manager_sync']);
        $this->assertGreaterThanOrEqual(2, ActivityLog::query()->where('action', 'product.manager_sync')->count());
    }
}
