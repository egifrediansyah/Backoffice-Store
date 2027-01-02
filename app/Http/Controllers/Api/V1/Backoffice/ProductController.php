<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ProductResource;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Services\VipaymentCatalogManagerService;
use App\Services\VipaymentProductSyncService;
use App\Services\VipaymentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function index(Request $request, VipaymentProductSyncService $syncService): JsonResponse
    {
        $perPage = min(50, max(10, (int) $request->input('per_page', 30)));

        $products = $this->filteredQuery($request)
            ->orderByDesc('is_active')
            ->orderBy('operator_name')
            ->orderBy('region')
            ->orderBy('sort_order')
            ->orderBy('sell_price')
            ->paginate($perPage);

        $games = Product::query()
            ->selectRaw("COALESCE(NULLIF(TRIM(operator_name), ''), 'Mobile Legends') as brand, count(*) as total, sum(case when is_active then 1 else 0 end) as active_total, sum(case when is_active and show_in_bot then 1 else 0 end) as bot_total")
            ->groupBy('brand')
            ->orderByDesc('active_total')
            ->orderBy('brand')
            ->get();

        $regions = Product::query()
            ->selectRaw("UPPER(COALESCE(NULLIF(TRIM(region), ''), 'ID')) as region, count(*) as total, sum(case when is_active then 1 else 0 end) as active_total")
            ->groupBy('region')
            ->orderBy('region')
            ->get();

        $categories = Product::query()
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->values();

        return response()->json([
            'ok' => true,
            'data' => ProductResource::collection($products->getCollection()),
            'games' => $games,
            'regions' => $regions,
            'categories' => $categories,
            'can_edit_product_classification' => true,
            'remote_operators' => $syncService->availableRemoteOperators(),
            'meta' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', 'unique:products,code'],
            'provider_code' => ['required', 'string', 'max:64'],
            'operator_name' => ['nullable', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'in:diamond,membership,first_topup,voucher,pulsa_data,ppob_ewallet'],
            'region' => ['nullable', 'string', 'max:16'],
            'cost_price' => ['required', 'integer', 'min:0'],
            'sell_price' => ['nullable', 'integer', 'min:0'],
            'sort_order' => ['nullable', 'integer'],
            'show_in_bot' => ['nullable', 'boolean'],
            'show_in_web' => ['nullable', 'boolean'],
        ]);

        $operatorName = trim((string) ($data['operator_name'] ?? '')) ?: 'Mobile Legends';
        $sellPrice = $data['sell_price'] ?? Product::calculateSellingPrice((int) $data['cost_price']);
        $isMlbb = str_contains(mb_strtolower($operatorName), 'mobile legend');

        $created = Product::query()->create([
            'code' => strtoupper($data['code']),
            'provider_code' => $data['provider_code'],
            'operator_name' => $operatorName,
            'name' => $data['name'],
            'has_custom_name' => false,
            'category' => $data['category'],
            'region' => strtoupper(trim((string) ($data['region'] ?? 'ID'))),
            'cost_price' => $data['cost_price'],
            'sell_price' => $sellPrice,
            'has_manual_price' => isset($data['sell_price']),
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => true,
            'disabled_by_admin' => false,
            'supplier_active' => true,
            'show_in_bot' => $request->has('show_in_bot') ? $request->boolean('show_in_bot') : $isMlbb,
            'show_in_web' => $request->has('show_in_web') ? $request->boolean('show_in_web') : true,
        ]);

        ActivityLog::record(
            'product.create',
            "Menambahkan produk manual {$created->code} ({$created->operator_name}) via API",
            'Product',
            $created->code,
        );

        return response()->json([
            'ok' => true,
            'message' => "Produk {$created->code} berhasil ditambahkan.",
            'data' => new ProductResource($created),
        ], 201);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'provider_code' => ['sometimes', 'string', 'max:64'],
            'name' => ['sometimes', 'string', 'max:255'],
            'category' => ['sometimes', 'required', 'string', 'max:32', Rule::in([
                ...array_keys(Product::CATEGORY_LABELS),
                ...Product::query()->distinct()->pluck('category')->all(),
            ])],
            'region' => ['sometimes', 'required', 'string', 'max:16', 'alpha_num:ascii'],
            'sell_price' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'show_in_bot' => ['sometimes', 'boolean'],
            'show_in_web' => ['sometimes', 'boolean'],
        ]);

        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $product->is_active;

        $nameChanged = isset($data['name']) && trim($data['name']) !== trim((string) $product->name);
        $priceChanged = isset($data['sell_price']) && (int) $data['sell_price'] !== (int) $product->sell_price;
        $oldCategory = $product->category;
        $oldRegion = $product->region;
        $category = $data['category'] ?? $oldCategory;
        $region = isset($data['region']) ? strtoupper($data['region']) : $oldRegion;

        $product->update([
            'provider_code' => $data['provider_code'] ?? $product->provider_code,
            'name' => $data['name'] ?? $product->name,
            'has_custom_name' => $nameChanged ? true : (bool) $product->has_custom_name,
            ...($category !== $oldCategory ? ['category' => $category, 'has_custom_category' => true] : []),
            ...($region !== $oldRegion ? ['region' => $region, 'has_custom_region' => true] : []),
            'sell_price' => $data['sell_price'] ?? $product->sell_price,
            'has_manual_price' => $priceChanged ? true : (bool) $product->has_manual_price,
            ...($priceChanged ? ['markup_percent' => null, 'markup_rounding' => null] : []),
            'is_active' => $isActive,
            'disabled_by_admin' => ! $isActive,
            'show_in_bot' => array_key_exists('show_in_bot', $data) ? (bool) $data['show_in_bot'] : (bool) $product->show_in_bot,
            'show_in_web' => array_key_exists('show_in_web', $data) ? (bool) $data['show_in_web'] : (bool) ($product->show_in_web ?? true),
        ]);

        ActivityLog::record(
            'product.update',
            "Memperbarui produk {$product->code} via API",
            'Product',
            $product->code,
            ['old_category' => $oldCategory, 'new_category' => $category, 'old_region' => $oldRegion, 'new_region' => $region],
        );

        return response()->json([
            'ok' => true,
            'message' => "Produk {$product->code} diperbarui.",
            'data' => new ProductResource($product->fresh()),
        ]);
    }

    public function bulkAction(Request $request): JsonResponse
    {
        $applyFiltered = $request->boolean('apply_filtered');

        $data = $request->validate([
            'action' => ['required', 'in:activate,deactivate,show_in_bot,hide_from_bot,reprice_tiered,delete'],
            'apply_filtered' => ['nullable', 'boolean'],
            'product_ids' => [$applyFiltered ? 'nullable' : 'required', 'array', $applyFiltered ? 'min:0' : 'min:1'],
            'product_ids.*' => ['integer', 'exists:products,id'],
        ]);

        $ids = $applyFiltered
            ? $this->filteredQuery($request)->pluck('id')->all()
            : array_values(array_unique($data['product_ids'] ?? []));

        $count = count($ids);

        if ($count === 0) {
            return response()->json([
                'ok' => false,
                'message' => 'Tidak ada produk yang cocok untuk aksi massal ini.',
            ], 422);
        }

        if ($data['action'] === 'delete') {
            $deleted = Product::query()->whereIntegerInRaw('id', $ids)->doesntHave('transactions')->delete();
            $skipped = $count - $deleted;

            ActivityLog::record(
                'product.bulk',
                "Menghapus {$deleted} produk; {$skipped} dilewati via API",
                'Product',
                null,
                ['action' => 'delete', 'count' => $deleted, 'skipped' => $skipped, 'apply_filtered' => $applyFiltered],
            );

            return response()->json([
                'ok' => true,
                'message' => "{$deleted} produk dihapus. {$skipped} dilewati karena punya riwayat transaksi.",
                'affected' => $deleted,
            ]);
        }

        match ($data['action']) {
            'activate' => Product::query()->whereIn('id', $ids)->update(['is_active' => true, 'disabled_by_admin' => false]),
            'deactivate' => Product::query()->whereIn('id', $ids)->update(['is_active' => false, 'disabled_by_admin' => true]),
            'show_in_bot' => Product::query()->whereIn('id', $ids)->update(['show_in_bot' => true]),
            'hide_from_bot' => Product::query()->whereIn('id', $ids)->update(['show_in_bot' => false]),
            'reprice_tiered' => Product::query()->whereIn('id', $ids)->each(function (Product $product): void {
                $product->update([
                    'sell_price' => Product::calculateSellingPrice((int) $product->cost_price),
                    'has_manual_price' => false,
                    'markup_percent' => null,
                    'markup_rounding' => null,
                ]);
            }),
        };

        ActivityLog::record(
            'product.bulk',
            "Aksi massal ({$data['action']}) pada {$count} produk via API",
            'Product',
            null,
            ['action' => $data['action'], 'count' => $count, 'apply_filtered' => $applyFiltered],
        );

        return response()->json([
            'ok' => true,
            'message' => "Aksi massal berhasil diterapkan ke {$count} produk.",
            'affected' => $count,
        ]);
    }

    public function syncVipayment(Request $request, VipaymentProductSyncService $syncService): JsonResponse
    {
        @set_time_limit(120);

        $data = $request->validate([
            'scope' => ['required', 'in:best_seller,multi_region,popular,all_id,existing_only,operator,all_catalog'],
            'operator_id' => ['nullable', 'integer', 'min:1'],
            'operator_name' => ['nullable', 'string', 'max:120'],
            'margin_mode' => ['nullable', 'in:tiered,flat'],
            'margin' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'overwrite_sell_price' => ['nullable', 'boolean'],
            'only_popular' => ['nullable', 'boolean'],
            'deactivate_unmatched' => ['nullable', 'boolean'],
        ]);

        if ($data['scope'] === VipaymentProductSyncService::SCOPE_OPERATOR && empty($data['operator_id']) && empty($data['operator_name'])) {
            return response()->json([
                'ok' => false,
                'message' => 'Pilih game/brand VIPayment terlebih dahulu.',
            ], 422);
        }

        $marginMode = $data['margin_mode'] ?? 'tiered';
        $flatMargin = $marginMode === 'flat' ? (int) ($data['margin'] ?? 2000) : null;

        $result = $syncService->sync(
            scope: $data['scope'],
            margin: $flatMargin,
            overwriteSellPrice: $request->boolean('overwrite_sell_price'),
            operatorId: isset($data['operator_id']) ? (int) $data['operator_id'] : null,
            onlyActivatePopular: $request->boolean('only_popular'),
            operatorNameFilter: $data['operator_name'] ?? null,
            deactivateUnmatched: $request->boolean('deactivate_unmatched'),
        );

        return response()->json($result, ($result['ok'] ?? false) ? 200 : 422);
    }

    public function autoCurate(Request $request, VipaymentProductSyncService $syncService): JsonResponse
    {
        $operator = trim((string) $request->input('operator', '')) ?: null;
        $result = $syncService->autoCurateExistingProducts($operator);

        ActivityLog::record(
            'product.auto_curate',
            $result['message'],
            'Product',
        );

        return response()->json($result);
    }

    public function vipaymentManager(
        Request $request,
        VipaymentService $vipayment,
        VipaymentCatalogManagerService $manager,
    ): JsonResponse {
        return response()->json([
            'ok' => true,
            'balance' => $vipayment->getCachedBalance(),
            'catalog' => $manager->buildViewPayload(includeCatalogRegions: $request->boolean('include_catalog_regions')),
        ]);
    }

    public function vipaymentItems(Request $request, VipaymentCatalogManagerService $manager): JsonResponse
    {
        return response()->json($manager->queryItems($request->all(), includeCatalogRegions: $request->boolean('include_catalog_regions')));
    }

    public function fetchVipaymentCatalog(
        Request $request,
        VipaymentCatalogManagerService $manager,
        VipaymentService $vipayment,
    ): JsonResponse {
        $fetchType = $request->string('fetch_type')->toString();
        if (! in_array($fetchType, ['all', 'game', 'prepaid'], true)) {
            $fetchType = 'all';
        }

        $result = $manager->fetchCatalog($fetchType);

        if (! $result['ok']) {
            return response()->json([
                'ok' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => $result['message'],
            'balance' => $vipayment->getCachedBalance(true),
            'catalog' => $manager->buildViewPayload($result['snapshot'] ?? null, $request->boolean('include_catalog_regions')),
        ]);
    }

    public function previewVipaymentSync(Request $request, VipaymentCatalogManagerService $manager): JsonResponse
    {
        $options = $this->validateManagerActionRequest($request);
        $result = $manager->previewAction($options);

        return response()->json($result, ($result['ok'] ?? false) ? 200 : 422);
    }

    public function executeVipaymentSync(
        Request $request,
        VipaymentCatalogManagerService $manager,
        VipaymentService $vipayment,
    ): JsonResponse {
        $options = $this->validateManagerActionRequest($request, executing: true);
        $result = $manager->executeAction($options);

        if (! ($result['ok'] ?? false)) {
            return response()->json($result, 422);
        }

        return response()->json([
            ...$result,
            'balance' => $vipayment->getCachedBalance(),
            'catalog' => $manager->buildViewPayload(includeCatalogRegions: $request->boolean('include_catalog_regions')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateManagerActionRequest(Request $request, bool $executing = false): array
    {
        $review = $request->boolean('review_import');
        $persistMarkup = $review && $request->input('margin_mode') === 'percent';
        $validated = $request->validate([
            'review_import' => ['sometimes', 'boolean'],
            'mode' => ['required', Rule::in([
                VipaymentCatalogManagerService::MODE_IMPORT_SELECTED,
                ...($review ? [] : [
                    VipaymentCatalogManagerService::MODE_UPDATE_COST,
                    VipaymentCatalogManagerService::MODE_UPDATE_SELL_PRICE,
                    VipaymentCatalogManagerService::MODE_UPDATE_AVAILABILITY,
                    VipaymentCatalogManagerService::MODE_SYNC_BRAND,
                    VipaymentCatalogManagerService::MODE_SYNC_ALL_EXISTING,
                ]),
            ])],
            'selected_keys' => $review ? ['required', 'array', 'min:1', 'max:20000'] : ['nullable', 'array'],
            'selected_keys.*' => ['string', 'max:120'],
            'brand' => ['nullable', 'string', 'max:120'],
            'only_popular' => ['nullable', 'boolean'],
            'include_new' => ['nullable', 'boolean'],
            'include_updates' => ['nullable', 'boolean'],
            'update_sell_price' => ['nullable', 'boolean'],
            'overwrite_manual_price' => ['nullable', 'boolean'],
            'publication' => ['nullable', Rule::in([
                VipaymentCatalogManagerService::PUB_WEB_ONLY,
                VipaymentCatalogManagerService::PUB_BOT_ONLY,
                VipaymentCatalogManagerService::PUB_WEB_AND_BOT,
                VipaymentCatalogManagerService::PUB_DRAFT,
            ])],
            'margin_mode' => ['nullable', Rule::in(['tiered', 'flat', 'percent', 'manual'])],
            'margin_value' => $persistMarkup
                ? ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100']
                : ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'price_preview_token' => $review && $executing ? ['required', 'string', 'size:64'] : ['exclude'],
            'rounding_mode' => ['nullable', Rule::in(['none', 'ceil_100', 'ceil_500', 'ceil_1000'])],
            'manual_prices' => ['nullable', 'array'],
            'manual_prices.*' => ['nullable', 'integer', 'min:0'],
        ]);

        return [...$validated, 'web_import_review' => $review, 'persist_markup' => $persistMarkup];
    }

    private function filteredQuery(Request $request): Builder
    {
        $statusFilter = $request->string('status')->toString();
        $operatorFilter = $request->string('operator')->trim()->toString();
        $botFilter = $request->string('bot')->toString();

        return Product::query()
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.mb_strtolower($request->string('search')->trim()->toString()).'%';
                $query->where(function ($q) use ($term): void {
                    $q->whereRaw('LOWER(code) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(provider_code) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(name) LIKE ?', [$term])
                        ->orWhereRaw("LOWER(COALESCE(operator_name, '')) LIKE ?", [$term]);
                });
            })
            ->when($operatorFilter !== '', fn ($q) => $q->whereRaw("LOWER(COALESCE(NULLIF(TRIM(operator_name), ''), 'mobile legends')) = ?", [mb_strtolower($operatorFilter)]))
            ->when($request->filled('region'), fn ($q) => $q->where('region', strtoupper($request->string('region')->toString())))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->string('category')->toString()))
            ->when($statusFilter === 'active', fn ($q) => $q->where('is_active', true))
            ->when($statusFilter === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($statusFilter === 'supplier_down', fn ($q) => $q->where('supplier_active', false))
            ->when($botFilter === 'bot_only', fn ($q) => $q->where('show_in_bot', true))
            ->when($botFilter === 'web_only', fn ($q) => $q->where('show_in_bot', false));
    }
}
