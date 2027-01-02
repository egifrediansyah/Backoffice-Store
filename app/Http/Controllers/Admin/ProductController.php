<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\NormalizesCurrencyInput;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\Transaction;
use App\Services\VipaymentCatalogManagerService;
use App\Services\VipaymentProductSyncService;
use App\Services\VipaymentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProductController extends Controller
{
    use NormalizesCurrencyInput;

    public function index(
        Request $request,
        VipaymentService $vipayment,
        VipaymentCatalogManagerService $manager,
    ): View {
        $operatorFilter = $request->string('operator')->trim()->toString();

        $products = $this->filteredProductsQuery($request)
            ->withCount(['transactions as paid_orders_count' => fn ($q) => $q->where('payment_status', Transaction::PAY_PAID)])
            ->orderByDesc('is_active')
            ->orderBy('operator_name')
            ->orderBy('region')
            ->orderBy('sort_order')
            ->orderBy('sell_price')
            ->paginate(35)
            ->withQueryString();

        $activeRegionCounts = Product::query()
            ->where('is_active', true)
            ->when($operatorFilter !== '', fn ($q) => $q->where('operator_name', $operatorFilter))
            ->selectRaw('region, count(*) as total')
            ->groupBy('region')
            ->orderBy('region')
            ->pluck('total', 'region');

        $operatorStats = Product::query()
            ->selectRaw("COALESCE(NULLIF(operator_name, ''), 'Mobile Legends') as brand, count(*) as total, sum(case when is_active then 1 else 0 end) as active_total")
            ->groupBy('brand')
            ->orderByDesc('active_total')
            ->orderBy('brand')
            ->get();

        $availableCategories = Product::query()
            ->distinct()
            ->orderBy('category')
            ->pluck('category');

        $availableRegions = Product::query()->distinct()->orderBy('region')->pluck('region');

        $balanceInfo = $vipayment->getCachedBalance();
        $catalogPayload = $manager->buildSummaryPayload();

        return view('admin.products.index', compact(
            'products',
            'activeRegionCounts',
            'operatorStats',
            'availableCategories',
            'availableRegions',
            'balanceInfo',
            'catalogPayload',
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->normalizeCurrencyFields($request, ['cost_price', 'sell_price']);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', 'unique:products,code'],
            'provider_code' => ['required', 'string', 'max:64'],
            'operator_name' => ['nullable', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', Rule::in(array_keys(Product::CATEGORY_LABELS))],
            'region' => ['nullable', 'string', 'max:16'],
            'cost_price' => ['required', 'integer', 'min:0'],
            'sell_price' => ['nullable', 'integer', 'min:0'],
            'sort_order' => ['nullable', 'integer'],
            'show_in_bot' => ['nullable', 'boolean'],
        ]);

        $operatorName = trim((string) ($data['operator_name'] ?? '')) ?: 'Mobile Legends';
        $sellPrice = $data['sell_price'] ?? Product::calculateSellingPrice((int) $data['cost_price']);
        $isMlbb = str_contains(mb_strtolower($operatorName), 'mobile legend');

        $created = Product::query()->create([
            'code' => strtoupper($data['code']),
            'provider_code' => $data['provider_code'],
            'operator_name' => $operatorName,
            'name' => $data['name'],
            'category' => $data['category'],
            'region' => strtoupper(trim((string) ($data['region'] ?? 'ID'))),
            'cost_price' => $data['cost_price'],
            'sell_price' => $sellPrice,
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => true,
            'disabled_by_admin' => false,
            'supplier_active' => true,
            'has_custom_name' => false,
            'has_manual_price' => isset($data['sell_price']),
            'show_in_bot' => $request->has('show_in_bot') ? $request->boolean('show_in_bot') : $isMlbb,
            'show_in_web' => true,
        ]);

        ActivityLog::record(
            'product.create',
            "Menambahkan produk manual {$created->code} ({$created->operator_name})",
            'Product',
            $created->code,
        );

        return back()->with('success', 'Produk berhasil ditambahkan.');
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $this->normalizeCurrencyFields($request, ['sell_price']);

        $data = $request->validate([
            'provider_code' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['sometimes', 'required', 'string', 'max:32', Rule::in([
                ...array_keys(Product::CATEGORY_LABELS),
                ...Product::query()->distinct()->pluck('category')->all(),
            ])],
            'region' => ['sometimes', 'required', 'string', 'max:16', 'alpha_num:ascii'],
            'sell_price' => ['required', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'show_in_bot' => ['nullable', 'boolean'],
            'show_in_web' => ['nullable', 'boolean'],
        ]);

        $isActive = $request->boolean('is_active');
        $showInBot = $request->has('show_in_bot') ? $request->boolean('show_in_bot') : (bool) $product->show_in_bot;
        $showInWeb = $request->has('show_in_web') ? $request->boolean('show_in_web') : (bool) ($product->show_in_web ?? true);
        $oldSell = $product->sell_price;
        $oldActive = $product->is_active;
        $oldCategory = $product->category;
        $category = $data['category'] ?? $oldCategory;
        $oldRegion = $product->region;
        $region = isset($data['region']) ? strtoupper($data['region']) : $oldRegion;
        $nameChanged = trim($data['name']) !== trim((string) $product->name);
        $priceChanged = (int) $data['sell_price'] !== (int) $product->sell_price;

        $product->update([
            'provider_code' => $data['provider_code'],
            'name' => $data['name'],
            'has_custom_name' => $nameChanged ? true : (bool) $product->has_custom_name,
            ...($category !== $oldCategory ? ['category' => $category, 'has_custom_category' => true] : []),
            ...($region !== $oldRegion ? ['region' => $region, 'has_custom_region' => true] : []),
            'sell_price' => $data['sell_price'],
            'has_manual_price' => $priceChanged ? true : (bool) $product->has_manual_price,
            ...($priceChanged ? ['markup_percent' => null, 'markup_rounding' => null] : []),
            'is_active' => $isActive,
            'disabled_by_admin' => ! $isActive,
            'show_in_bot' => $showInBot,
            'show_in_web' => $showInWeb,
        ]);

        ActivityLog::record(
            'product.update',
            "Memperbarui produk {$product->code} (Jual: Rp ".number_format($oldSell, 0, ',', '.').' → Rp '.number_format($data['sell_price'], 0, ',', '.').')',
            'Product',
            $product->code,
            [
                'old_active' => $oldActive,
                'new_active' => $isActive,
                'show_in_bot' => $showInBot,
                'old_category' => $oldCategory,
                'new_category' => $category,
                'old_region' => $oldRegion,
                'new_region' => $region,
            ],
        );

        return back()->withFragment('produk-toko')->with('success', "Produk {$product->code} diperbarui.");
    }

    public function bulkAction(Request $request): RedirectResponse
    {
        $applyFiltered = $request->boolean('apply_filtered');

        $data = $request->validate([
            'action' => ['required', 'in:activate,deactivate,show_in_bot,hide_from_bot,reprice_tiered,delete'],
            'apply_filtered' => ['nullable', 'boolean'],
            'product_ids' => [$applyFiltered ? 'nullable' : 'required', 'array', $applyFiltered ? 'min:0' : 'min:1'],
            'product_ids.*' => ['integer', 'exists:products,id'],
        ]);

        $ids = $applyFiltered
            ? $this->filteredProductsQuery($request)->pluck('id')->all()
            : array_values(array_unique($data['product_ids'] ?? []));

        $count = count($ids);

        if ($count === 0) {
            return back()->withFragment('produk-toko')->with('error', 'Tidak ada produk yang cocok untuk aksi massal ini.');
        }

        if ($data['action'] === 'delete') {
            $deleted = Product::query()->whereIntegerInRaw('id', $ids)->doesntHave('transactions')->delete();
            $skipped = $count - $deleted;

            ActivityLog::record('product.bulk', "Menghapus {$deleted} produk; {$skipped} dilewati.", 'Product', null, [
                'action' => 'delete', 'count' => $deleted, 'skipped' => $skipped, 'apply_filtered' => $applyFiltered,
            ]);

            return redirect()->to(route('admin.products.index', $request->only(['search', 'operator', 'region', 'category', 'status', 'bot'])).'#produk-toko')
                ->with($skipped > 0 ? 'error' : 'success', "{$deleted} produk dihapus dari toko. {$skipped} produk dilewati untuk melindungi riwayat transaksi.");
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
            "Aksi massal ({$data['action']}) pada {$count} produk".($applyFiltered ? ' [sesuai filter]' : ''),
            'Product',
            null,
            ['action' => $data['action'], 'count' => $count, 'apply_filtered' => $applyFiltered],
        );

        return back()->withFragment('produk-toko')->with('success', "Aksi massal berhasil diterapkan ke {$count} produk.");
    }

    private function filteredProductsQuery(Request $request): Builder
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
                        ->orWhereRaw("LOWER(COALESCE(operator_name, '')) LIKE ?", [$term])
                        ->orWhereRaw("LOWER(COALESCE(jenis_name, '')) LIKE ?", [$term]);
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

    public function syncVipayment(Request $request, VipaymentProductSyncService $syncService): RedirectResponse
    {
        @set_time_limit(120);

        $this->normalizeCurrencyFields($request, ['margin']);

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
            return back()->with('error', 'Pilih Brand/Game VIPayment terlebih dahulu untuk sync per kategori game.');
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

        Cache::forget('vipayment_balance');

        if ($result['ok']) {
            ActivityLog::record(
                'product.sync',
                $result['message'],
                'Product',
                null,
                [
                    'scope' => $data['scope'],
                    'operator_id' => $data['operator_id'] ?? null,
                    'only_popular' => $request->boolean('only_popular'),
                ],
            );
        }

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function autoCurate(Request $request, VipaymentProductSyncService $syncService): RedirectResponse
    {
        $operator = trim((string) $request->input('operator', ''));
        $res = $syncService->autoCurateExistingProducts($operator !== '' ? $operator : null);

        $scopeLabel = $operator !== '' ? "game {$operator}" : 'semua game';

        ActivityLog::record(
            'product.auto_curate',
            "Auto-pilih item populer/biasa dibeli untuk {$scopeLabel}: {$res['activated']} diaktifkan, {$res['deactivated']} dinonaktifkan.",
            'Product',
            null,
            $res,
        );

        return back()->with(
            'success',
            "Auto-kurasi {$scopeLabel} selesai: {$res['activated']} item populer/sering dibeli diaktifkan, {$res['deactivated']} item lain dinonaktifkan."
        );
    }

    public function vipaymentManager(): RedirectResponse
    {
        return redirect()->route('admin.products.index');
    }

    public function vipaymentItems(Request $request, VipaymentCatalogManagerService $manager): JsonResponse
    {
        return response()->json($manager->queryItems($request->all(), includeCatalogRegions: true, includeCatalogVariants: true));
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

        $balanceInfo = $vipayment->getCachedBalance(true);

        return response()->json([
            'ok' => true,
            'message' => $result['message'],
            'balance' => $balanceInfo,
            'catalog' => $manager->buildSummaryPayload($result['snapshot'] ?? null),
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
        $options = $this->validateManagerActionRequest($request);
        $result = $manager->executeAction($options);

        if (! ($result['ok'] ?? false)) {
            return response()->json($result, 422);
        }

        $balanceInfo = $vipayment->getCachedBalance();

        return response()->json([
            ...$result,
            'balance' => $balanceInfo,
            'catalog' => $manager->buildSummaryPayload(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateManagerActionRequest(Request $request): array
    {
        $persistMarkup = $request->input('mode') === VipaymentCatalogManagerService::MODE_IMPORT_SELECTED
            && $request->input('margin_mode') === 'percent';

        $validated = $request->validate([
            'mode' => ['required', Rule::in([
                VipaymentCatalogManagerService::MODE_IMPORT_SELECTED,
                VipaymentCatalogManagerService::MODE_UPDATE_COST,
                VipaymentCatalogManagerService::MODE_UPDATE_SELL_PRICE,
                VipaymentCatalogManagerService::MODE_UPDATE_AVAILABILITY,
                VipaymentCatalogManagerService::MODE_SYNC_BRAND,
                VipaymentCatalogManagerService::MODE_SYNC_ALL_EXISTING,
            ])],
            'selected_keys' => $request->input('mode') === VipaymentCatalogManagerService::MODE_IMPORT_SELECTED
                ? ['required', 'array', 'min:1', 'max:20000']
                : ['nullable', 'array'],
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
            'price_preview_token' => ['nullable', 'string', 'size:64'],
            'rounding_mode' => ['nullable', Rule::in(['none', 'ceil_100', 'ceil_500', 'ceil_1000'])],
            'manual_prices' => ['nullable', 'array'],
            'manual_prices.*' => ['nullable', 'integer', 'min:0'],
        ]);

        return [...$validated, 'web_import_review' => $validated['mode'] === VipaymentCatalogManagerService::MODE_IMPORT_SELECTED, 'persist_markup' => $persistMarkup];
    }
}
