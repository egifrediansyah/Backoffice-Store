<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\NormalizesCurrencyInput;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\Transaction;
use App\Services\TokovoucherProductSyncService;
use App\Services\TokovoucherService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class ProductController extends Controller
{
    use NormalizesCurrencyInput;

    public function index(
        Request $request,
        TokovoucherService $tokovoucher,
        TokovoucherProductSyncService $syncService,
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

        $remoteOperators = $syncService->availableRemoteOperators();
        $balanceInfo = $tokovoucher->getCachedBalance();

        return view('admin.products.index', compact(
            'products',
            'activeRegionCounts',
            'operatorStats',
            'availableCategories',
            'remoteOperators',
            'balanceInfo',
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
            'category' => ['required', 'in:diamond,membership,first_topup,voucher,pulsa_data,ppob_ewallet'],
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
            'show_in_bot' => $request->has('show_in_bot') ? $request->boolean('show_in_bot') : $isMlbb,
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
            'sell_price' => ['required', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'show_in_bot' => ['nullable', 'boolean'],
        ]);

        $isActive = $request->boolean('is_active');
        $showInBot = $request->has('show_in_bot') ? $request->boolean('show_in_bot') : (bool) $product->show_in_bot;

        $oldSell = $product->sell_price;
        $oldActive = $product->is_active;

        $product->update([
            'provider_code' => $data['provider_code'],
            'name' => $data['name'],
            'sell_price' => $data['sell_price'],
            'is_active' => $isActive,
            'disabled_by_admin' => ! $isActive,
            'show_in_bot' => $showInBot,
        ]);

        ActivityLog::record(
            'product.update',
            "Memperbarui produk {$product->code} (Jual: Rp ".number_format($oldSell, 0, ',', '.').' → Rp '.number_format($data['sell_price'], 0, ',', '.').')',
            'Product',
            $product->code,
            ['old_active' => $oldActive, 'new_active' => $isActive, 'show_in_bot' => $showInBot],
        );

        return back()->with('success', "Produk {$product->code} diperbarui.");
    }

    public function bulkAction(Request $request): RedirectResponse
    {
        $applyFiltered = $request->boolean('apply_filtered');

        $data = $request->validate([
            'action' => ['required', 'in:activate,deactivate,show_in_bot,hide_from_bot,reprice_tiered'],
            'apply_filtered' => ['nullable', 'boolean'],
            'product_ids' => [$applyFiltered ? 'nullable' : 'required', 'array', $applyFiltered ? 'min:0' : 'min:1'],
            'product_ids.*' => ['integer', 'exists:products,id'],
        ]);

        $ids = $applyFiltered
            ? $this->filteredProductsQuery($request)->pluck('id')->all()
            : array_values(array_unique($data['product_ids'] ?? []));

        $count = count($ids);

        if ($count === 0) {
            return back()->with('error', 'Tidak ada produk yang cocok untuk aksi massal ini.');
        }

        match ($data['action']) {
            'activate' => Product::query()->whereIn('id', $ids)->update(['is_active' => true, 'disabled_by_admin' => false]),
            'deactivate' => Product::query()->whereIn('id', $ids)->update(['is_active' => false, 'disabled_by_admin' => true]),
            'show_in_bot' => Product::query()->whereIn('id', $ids)->update(['show_in_bot' => true]),
            'hide_from_bot' => Product::query()->whereIn('id', $ids)->update(['show_in_bot' => false]),
            'reprice_tiered' => Product::query()->whereIn('id', $ids)->each(function (Product $product): void {
                $product->update(['sell_price' => Product::calculateSellingPrice((int) $product->cost_price)]);
            }),
        };

        ActivityLog::record(
            'product.bulk',
            "Aksi massal ({$data['action']}) pada {$count} produk".($applyFiltered ? ' [sesuai filter]' : ''),
            'Product',
            null,
            ['action' => $data['action'], 'count' => $count, 'apply_filtered' => $applyFiltered],
        );

        return back()->with('success', "Aksi massal berhasil diterapkan ke {$count} produk.");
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

    public function syncTokovoucher(Request $request, TokovoucherProductSyncService $syncService): RedirectResponse
    {
        @set_time_limit(120);

        $this->normalizeCurrencyFields($request, ['margin']);

        $data = $request->validate([
            'scope' => ['required', 'in:best_seller,multi_region,popular,all_id,existing_only,operator,all_catalog'],
            'operator_id' => ['nullable', 'integer', 'min:1'],
            'margin_mode' => ['nullable', 'in:tiered,flat'],
            'margin' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'overwrite_sell_price' => ['nullable', 'boolean'],
            'only_popular' => ['nullable', 'boolean'],
        ]);

        if ($data['scope'] === TokovoucherProductSyncService::SCOPE_OPERATOR && empty($data['operator_id'])) {
            return back()->with('error', 'Pilih Brand/Game TokoVoucher terlebih dahulu untuk sync per kategori game.');
        }

        $marginMode = $data['margin_mode'] ?? 'tiered';
        $flatMargin = $marginMode === 'flat' ? (int) ($data['margin'] ?? 2000) : null;

        $result = $syncService->sync(
            scope: $data['scope'],
            margin: $flatMargin,
            overwriteSellPrice: $request->boolean('overwrite_sell_price'),
            operatorId: isset($data['operator_id']) ? (int) $data['operator_id'] : null,
            onlyActivatePopular: $request->boolean('only_popular'),
        );

        Cache::forget('tokovoucher_balance');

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

    public function autoCurate(Request $request, TokovoucherProductSyncService $syncService): RedirectResponse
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
}
