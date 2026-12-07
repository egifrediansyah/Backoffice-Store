<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ProductResource;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Services\TokovoucherProductSyncService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function index(Request $request, TokovoucherProductSyncService $syncService): JsonResponse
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
            'sell_price' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'show_in_bot' => ['sometimes', 'boolean'],
        ]);

        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $product->is_active;

        $product->update([
            'provider_code' => $data['provider_code'] ?? $product->provider_code,
            'name' => $data['name'] ?? $product->name,
            'sell_price' => $data['sell_price'] ?? $product->sell_price,
            'is_active' => $isActive,
            'disabled_by_admin' => ! $isActive,
            'show_in_bot' => array_key_exists('show_in_bot', $data) ? (bool) $data['show_in_bot'] : (bool) $product->show_in_bot,
        ]);

        ActivityLog::record(
            'product.update',
            "Memperbarui produk {$product->code} via API",
            'Product',
            $product->code,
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
            'action' => ['required', 'in:activate,deactivate,show_in_bot,hide_from_bot,reprice_tiered'],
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

    public function syncTokovoucher(Request $request, TokovoucherProductSyncService $syncService): JsonResponse
    {
        @set_time_limit(120);

        $data = $request->validate([
            'scope' => ['required', 'in:best_seller,multi_region,popular,all_id,existing_only,operator,all_catalog'],
            'operator_id' => ['nullable', 'integer', 'min:1'],
            'margin_mode' => ['nullable', 'in:tiered,flat'],
            'margin' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'overwrite_sell_price' => ['nullable', 'boolean'],
            'only_popular' => ['nullable', 'boolean'],
        ]);

        if ($data['scope'] === TokovoucherProductSyncService::SCOPE_OPERATOR && empty($data['operator_id'])) {
            return response()->json([
                'ok' => false,
                'message' => 'Pilih game/brand TokoVoucher terlebih dahulu.',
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
        );

        return response()->json($result, ($result['ok'] ?? false) ? 200 : 422);
    }

    public function autoCurate(Request $request, TokovoucherProductSyncService $syncService): JsonResponse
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
