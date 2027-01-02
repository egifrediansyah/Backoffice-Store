<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class VipaymentProductSyncService
{
    public const SCOPE_BEST_SELLER = 'best_seller';

    public const SCOPE_MULTI_REGION = 'multi_region';

    public const SCOPE_POPULAR = 'popular';

    public const SCOPE_ALL_ID = 'all_id';

    public const SCOPE_EXISTING_ONLY = 'existing_only';

    public const SCOPE_OPERATOR = 'operator';

    public const SCOPE_ALL_CATALOG = 'all_catalog';

    public function __construct(
        private VipaymentService $vipayment,
        private AdminAlertService $adminAlert,
    ) {}

    /**
     * List active games/brands from VIPayment catalog (cached for 7 days).
     *
     * @return array<int, array{id: int, nama: string, status: int, service_type?: string}>
     */
    public function availableRemoteOperators(bool $forceRefresh = false): array
    {
        if (! $this->vipayment->hasCredentials()) {
            return [];
        }

        $cached = Cache::get('vipayment_remote_operators');
        if (! $forceRefresh && is_array($cached) && $cached !== []) {
            return $cached;
        }

        if (! $forceRefresh) {
            return Product::query()
                ->whereNotNull('operator_name')
                ->selectRaw('COALESCE(operator_id, 0) as operator_id, operator_name, MAX(service_type) as service_type')
                ->groupBy('operator_id', 'operator_name')
                ->orderBy('operator_name')
                ->get()
                ->map(fn (Product $p): array => [
                    'id' => (int) ($p->operator_id ?: $this->operatorIdForName((string) $p->operator_name)),
                    'nama' => (string) $p->operator_name,
                    'status' => 1,
                    'service_type' => $p->service_type ?: 'game',
                ])
                ->values()
                ->all();
        }

        $gameRes = $this->vipayment->serviceGame();
        $prepaidRes = $this->vipayment->servicePrepaid();

        $merged = collect();
        if ($gameRes['ok']) {
            $merged = $merged->concat($this->normalizeGameItems($gameRes['data']));
        }
        if ($prepaidRes['ok']) {
            $merged = $merged->concat($this->normalizePrepaidItems($prepaidRes['data']));
        }

        if ($merged->isEmpty()) {
            return is_array($cached) ? $cached : [];
        }

        return $this->cacheRemoteOperatorsFromItems($merged);
    }

    /**
     * Sync products from VIPayment catalog into local products table.
     *
     * @return array{ok: bool, created: int, updated: int, skipped: int, message: string}
     */
    public function sync(
        string $scope = self::SCOPE_BEST_SELLER,
        ?int $margin = null,
        bool $overwriteSellPrice = false,
        bool $deactivateDummySeeds = false,
        ?int $operatorId = null,
        bool $onlyActivatePopular = false,
        ?string $operatorNameFilter = null,
        bool $includePrepaid = true,
        bool $deactivateUnmatched = false,
    ): array {
        @set_time_limit(120);

        $targetOperatorName = $operatorNameFilter !== null && trim($operatorNameFilter) !== ''
            ? trim($operatorNameFilter)
            : $this->resolveOperatorNameById($operatorId);

        $priceTier = $this->vipayment->resolvePriceTier();

        $fetchGame = true;
        $fetchPrepaid = $includePrepaid && in_array($scope, [self::SCOPE_ALL_CATALOG, self::SCOPE_EXISTING_ONLY, self::SCOPE_OPERATOR], true);

        if ($scope === self::SCOPE_OPERATOR && $targetOperatorName !== null) {
            $opType = $this->resolveOperatorServiceType($targetOperatorName);
            if ($opType === 'prepaid') {
                $fetchGame = false;
                $fetchPrepaid = true;
            }
        }

        $items = collect();
        $gameError = null;
        $prepaidError = null;

        if ($fetchGame) {
            $filterGame = ($scope === self::SCOPE_OPERATOR && $targetOperatorName !== null && ! str_contains(mb_strtolower($targetOperatorName), 'mobile legend'))
                ? $targetOperatorName
                : null;
            $gameRes = $this->vipayment->serviceGame($filterGame);
            if ($gameRes['ok']) {
                $items = $items->concat($this->normalizeGameItems($gameRes['data'], $priceTier));
            } else {
                $gameError = $gameRes['message'] ?? 'Gagal mengambil layanan game VIPayment.';
            }
        }

        if ($fetchPrepaid) {
            $filterBrand = ($scope === self::SCOPE_OPERATOR && $targetOperatorName !== null && $this->resolveOperatorServiceType($targetOperatorName) === 'prepaid')
                ? $targetOperatorName
                : null;
            $prepaidRes = $this->vipayment->servicePrepaid(
                $filterBrand !== null ? 'brand' : null,
                $filterBrand,
            );
            if ($prepaidRes['ok']) {
                $items = $items->concat($this->normalizePrepaidItems($prepaidRes['data'], $priceTier));
            } else {
                $prepaidError = $prepaidRes['message'] ?? 'Gagal mengambil layanan prepaid VIPayment.';
            }
        }

        if ($items->isEmpty()) {
            return [
                'ok' => false,
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'message' => $gameError ?? $prepaidError ?? 'Tidak ada produk yang ditemukan di katalog VIPayment untuk cakupan ini.',
            ];
        }

        if ($scope === self::SCOPE_ALL_CATALOG || ($scope === self::SCOPE_EXISTING_ONLY && $fetchGame)) {
            $this->cacheRemoteOperatorsFromItems($items);
        }

        if ($scope === self::SCOPE_OPERATOR && $targetOperatorName !== null) {
            $needle = mb_strtolower($targetOperatorName);
            $items = $items->filter(function (array $item) use ($needle): bool {
                $opLower = mb_strtolower($item['operator_name']);
                $rawLower = mb_strtolower($item['jenis_name']);

                return $opLower === $needle || $rawLower === $needle;
            })->values();
        } elseif (in_array($scope, [self::SCOPE_BEST_SELLER, self::SCOPE_MULTI_REGION, self::SCOPE_POPULAR, self::SCOPE_ALL_ID], true)) {
            $items = $items->filter(
                fn (array $item): bool => $item['service_type'] === 'game'
                    && str_contains(mb_strtolower($item['operator_name']), 'mobile legend')
                    && ! $this->isExcludedSpecialMlbbVariant($item['jenis_name'], $item['name'])
            )->values();
        }

        if ($items->isEmpty()) {
            return [
                'ok' => false,
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'message' => 'Tidak ada produk yang ditemukan di katalog VIPayment untuk cakupan ini.',
            ];
        }

        return $this->persistSyncedItems(
            $items,
            $scope,
            $margin,
            $overwriteSellPrice,
            $deactivateDummySeeds,
            $onlyActivatePopular,
            $deactivateUnmatched,
        );
    }

    /**
     * @param  Collection<int, array{
     *     provider_code: string,
     *     service_type: string,
     *     operator_id: int,
     *     operator_name: string,
     *     jenis_name: string,
     *     name: string,
     *     cost_price: int,
     *     available: bool
     * }>  $items
     * @return array{ok: bool, created: int, updated: int, skipped: int, message: string}
     */
    private function persistSyncedItems(
        Collection $items,
        string $scope,
        ?int $margin,
        bool $overwriteSellPrice,
        bool $deactivateDummySeeds,
        bool $onlyActivatePopular,
        bool $deactivateUnmatched,
    ): array {
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $pausedProducts = [];
        $recoveredProducts = [];
        $liveStatusMap = [];
        $syncedProviderCodes = [];
        $purchasedLookup = $this->purchasedProductLookup();

        DB::transaction(function () use (
            $items,
            $scope,
            $margin,
            $overwriteSellPrice,
            $deactivateDummySeeds,
            $onlyActivatePopular,
            $deactivateUnmatched,
            $purchasedLookup,
            &$created,
            &$updated,
            &$skipped,
            &$pausedProducts,
            &$recoveredProducts,
            &$liveStatusMap,
            &$syncedProviderCodes
        ): void {
            if ($deactivateDummySeeds) {
                Product::query()
                    ->where('provider_code', 'like', 'MLBB-%')
                    ->update(['is_active' => false, 'disabled_by_admin' => true]);
            }

            $existingByProvider = Product::query()->get()->keyBy(
                fn (Product $product): string => strtoupper($product->provider_code)
            );
            $existingByCode = Product::query()->get()->keyBy(
                fn (Product $product): string => strtoupper($product->code)
            );
            $sortOrder = (int) Product::query()->max('sort_order');

            foreach ($items as $item) {
                $this->processSyncItem(
                    $item,
                    $scope,
                    $margin,
                    $overwriteSellPrice,
                    $onlyActivatePopular,
                    $purchasedLookup,
                    $existingByProvider,
                    $existingByCode,
                    $sortOrder,
                    $created,
                    $updated,
                    $skipped,
                    $pausedProducts,
                    $recoveredProducts,
                    $liveStatusMap,
                    $syncedProviderCodes,
                );
            }

            if ($deactivateUnmatched && $syncedProviderCodes !== []) {
                $matchedKeys = array_keys($syncedProviderCodes);
                Product::query()->where('is_active', true)->get()->each(function (Product $product) use ($matchedKeys): void {
                    if (! in_array(strtoupper($product->provider_code), $matchedKeys, true)) {
                        $product->update(['is_active' => false, 'supplier_active' => false]);
                    }
                });
            }
        });

        if ($liveStatusMap !== []) {
            Cache::put('vipayment_live_status_map', $liveStatusMap, now()->addMinutes(6));
        } else {
            Cache::forget('vipayment_live_status_map');
        }

        $this->notifyStatusChanges($pausedProducts, $recoveredProducts);

        return [
            'ok' => true,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'message' => "Sinkronisasi VIPayment selesai: {$created} produk baru, {$updated} diperbarui, {$skipped} dilewati.",
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array{ids: array<int, bool>, codes: array<string, bool>}  $purchasedLookup
     * @param  Collection<string, Product>  $existingByProvider
     * @param  Collection<string, Product>  $existingByCode
     * @param  array<int, string>  $pausedProducts
     * @param  array<int, string>  $recoveredProducts
     * @param  array<string, bool>  $liveStatusMap
     * @param  array<string, bool>  $syncedProviderCodes
     */
    private function processSyncItem(
        array $item,
        string $scope,
        ?int $margin,
        bool $overwriteSellPrice,
        bool $onlyActivatePopular,
        array $purchasedLookup,
        Collection $existingByProvider,
        Collection $existingByCode,
        int &$sortOrder,
        int &$created,
        int &$updated,
        int &$skipped,
        array &$pausedProducts,
        array &$recoveredProducts,
        array &$liveStatusMap,
        array &$syncedProviderCodes,
    ): void {
        $providerCode = $item['provider_code'];
        $providerKey = strtoupper($providerCode);
        $name = $item['name'];
        $costPrice = $item['cost_price'];
        $remoteAvailable = $item['available'];
        $operatorName = $item['operator_name'];
        $jenisName = $item['jenis_name'];
        $serviceType = $item['service_type'];
        $isMlbbOperator = str_contains(mb_strtolower($operatorName), 'mobile legend');

        if ($providerCode === '' || $name === '' || $costPrice <= 0) {
            $skipped++;

            return;
        }

        $syncedProviderCodes[$providerKey] = true;
        $liveStatusMap[$providerKey] = $remoteAvailable;

        $existing = $existingByProvider->get($providerKey) ?? $existingByCode->get($providerKey);
        $region = $isMlbbOperator
            ? Product::regionFromJenis($jenisName.' '.$name)
            : Product::regionFromJenis($jenisName !== '' ? $jenisName : 'ID');
        $category = $this->resolveCategory($jenisName, $name, $operatorName, $serviceType);

        if ($scope === self::SCOPE_EXISTING_ONLY) {
            if (! $existing) {
                $skipped++;

                return;
            }

            $wasActive = (bool) $existing->is_active;
            $nextActive = $existing->disabled_by_admin ? false : $remoteAvailable;

            if ($wasActive && ! $nextActive && ! $existing->disabled_by_admin) {
                $pausedProducts[] = "{$existing->code} ({$existing->name})";
            } elseif (! $wasActive && $nextActive && ! $existing->disabled_by_admin) {
                $recoveredProducts[] = "{$existing->code} ({$existing->name})";
            }

            $this->updateProduct(
                $existing,
                $providerCode,
                $serviceType,
                $name,
                $category,
                $region,
                $costPrice,
                $nextActive,
                (bool) $existing->disabled_by_admin,
                $remoteAvailable,
                $margin,
                $overwriteSellPrice,
                $item['operator_id'],
                $operatorName,
                $jenisName !== '' ? $jenisName : null,
            );
            $updated++;

            return;
        }

        if (! $this->matchesScope($scope, $jenisName, $name, $providerCode, $region, $remoteAvailable)) {
            $skipped++;

            return;
        }

        $this->upsertSyncedItem(
            $item,
            $existing,
            $category,
            $region,
            $purchasedLookup,
            $onlyActivatePopular,
            $margin,
            $overwriteSellPrice,
            $existingByCode,
            $existingByProvider,
            $sortOrder,
            $created,
            $updated,
        );
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array{ids: array<int, bool>, codes: array<string, bool>}  $purchasedLookup
     * @param  Collection<string, Product>  $existingByCode
     * @param  Collection<string, Product>  $existingByProvider
     */
    private function upsertSyncedItem(
        array $item,
        ?Product $existing,
        string $category,
        string $region,
        array $purchasedLookup,
        bool $onlyActivatePopular,
        ?int $margin,
        bool $overwriteSellPrice,
        Collection $existingByCode,
        Collection $existingByProvider,
        int &$sortOrder,
        int &$created,
        int &$updated,
    ): void {
        $providerCode = $item['provider_code'];
        $providerKey = strtoupper($providerCode);
        $name = $item['name'];
        $costPrice = $item['cost_price'];
        $remoteAvailable = $item['available'];
        $operatorName = $item['operator_name'];
        $jenisName = $item['jenis_name'];
        $serviceType = $item['service_type'];
        $isMlbbOperator = str_contains(mb_strtolower($operatorName), 'mobile legend');

        $isRecommendedPopular = $this->isPopularOrPurchasedProduct(
            $providerKey,
            $name,
            $operatorName,
            $category,
            $purchasedLookup,
            $existing?->id,
        );

        if ($existing) {
            $wasManuallyDisabled = (bool) $existing->disabled_by_admin;
            $nextActive = $wasManuallyDisabled ? false : $remoteAvailable;
            $nextDisabledByAdmin = $wasManuallyDisabled;

            if ($onlyActivatePopular && ! $wasManuallyDisabled) {
                $nextActive = $remoteAvailable && $isRecommendedPopular;
                $nextDisabledByAdmin = ! $isRecommendedPopular;
            }

            $this->updateProduct(
                $existing,
                $providerCode,
                $serviceType,
                $name,
                $category,
                $region,
                $costPrice,
                $nextActive,
                $nextDisabledByAdmin,
                $remoteAvailable,
                $margin,
                $overwriteSellPrice,
                $item['operator_id'],
                $operatorName,
                $jenisName !== '' ? $jenisName : null,
            );
            $updated++;

            return;
        }

        $sortOrder++;
        $code = $this->uniqueProductCode($providerKey, $existingByCode);
        $createActive = $onlyActivatePopular
            ? ($remoteAvailable && $isRecommendedPopular)
            : $remoteAvailable;
        $createDisabledByAdmin = $onlyActivatePopular && $remoteAvailable && ! $isRecommendedPopular;

        $createdProduct = Product::query()->create([
            'code' => $code,
            'provider_code' => $providerCode,
            'service_type' => $serviceType,
            'operator_id' => $item['operator_id'],
            'operator_name' => $operatorName,
            'jenis_id' => null,
            'jenis_name' => $jenisName !== '' ? $jenisName : null,
            'name' => $name,
            'has_custom_name' => false,
            'category' => $category,
            'region' => $region,
            'cost_price' => $costPrice,
            'sell_price' => $this->resolveSellPrice($costPrice, $margin),
            'has_manual_price' => false,
            'is_active' => $createActive,
            'disabled_by_admin' => $createDisabledByAdmin,
            'supplier_active' => $remoteAvailable,
            'show_in_bot' => $isMlbbOperator,
            'show_in_web' => true,
            'sort_order' => $sortOrder,
        ]);
        $existingByCode->put(strtoupper($code), $createdProduct);
        $existingByProvider->put($providerKey, $createdProduct);
        $created++;
    }

    /**
     * @param  array<int, string>  $pausedProducts
     * @param  array<int, string>  $recoveredProducts
     */
    private function notifyStatusChanges(array $pausedProducts, array $recoveredProducts): void
    {
        if ($pausedProducts !== []) {
            $sample = implode(', ', array_slice($pausedProducts, 0, 8));
            $extra = count($pausedProducts) > 8 ? ' (+'.(count($pausedProducts) - 8).' lainnya)' : '';
            $this->adminAlert->notify(
                "🔴 *PRODUK GANGGUAN DI VIPAYMENT*\n"
                ."Otomatis dinonaktifkan sementara agar tidak dipesan:\n"
                .$sample.$extra
            );
        }

        if ($recoveredProducts !== []) {
            $sample = implode(', ', array_slice($recoveredProducts, 0, 8));
            $extra = count($recoveredProducts) > 8 ? ' (+'.(count($recoveredProducts) - 8).' lainnya)' : '';
            $this->adminAlert->notify(
                "🟢 *PRODUK VIPAYMENT PULIH*\n"
                ."Otomatis diaktifkan kembali:\n"
                .$sample.$extra
            );
        }
    }

    /**
     * Auto-activate popular or previously purchased items and deactivate rarely ordered clutter.
     *
     * @return array{activated: int, deactivated: int, total: int, message: string}
     */
    public function autoCurateExistingProducts(?string $operatorName = null): array
    {
        $purchasedLookup = $this->purchasedProductLookup();

        $query = Product::query()
            ->when($operatorName !== null && trim($operatorName) !== '', fn ($q) => $q->where('operator_name', trim($operatorName)));

        $products = $query->get();
        $activated = 0;
        $deactivated = 0;

        DB::transaction(function () use ($products, $purchasedLookup, &$activated, &$deactivated): void {
            foreach ($products as $product) {
                $isRecommended = $this->isPopularOrPurchasedProduct(
                    strtoupper((string) $product->provider_code),
                    (string) $product->name,
                    (string) ($product->operator_name ?: 'Mobile Legends'),
                    (string) $product->category,
                    $purchasedLookup,
                    $product->id,
                );

                if ($isRecommended && $product->supplier_active) {
                    if (! $product->is_active || $product->disabled_by_admin) {
                        $product->update([
                            'is_active' => true,
                            'disabled_by_admin' => false,
                        ]);
                        $activated++;
                    }
                } elseif ($product->is_active || ! $product->disabled_by_admin) {
                    $product->update([
                        'is_active' => false,
                        'disabled_by_admin' => true,
                    ]);
                    $deactivated++;
                }
            }
        });

        $scopeLabel = $operatorName !== null && trim($operatorName) !== '' ? "game {$operatorName}" : 'semua game';

        return [
            'activated' => $activated,
            'deactivated' => $deactivated,
            'total' => $products->count(),
            'message' => "Auto-kurasi {$scopeLabel} selesai: {$activated} diaktifkan, {$deactivated} dinonaktifkan.",
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return Collection<int, array<string, mixed>>
     */
    public function normalizeGameItems(array $rawItems, string $priceTier = 'basic'): Collection
    {
        return collect($rawItems)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(function (array $item) use ($priceTier): array {
                $rawGame = trim((string) ($item['game'] ?? ''));
                $operatorName = $this->normalizeGameOperatorName($rawGame);
                $priceData = is_array($item['price'] ?? null) ? $item['price'] : [];
                $costPrice = (int) ($priceData[$priceTier] ?? $priceData['basic'] ?? $item['price'] ?? 0);

                return [
                    'provider_code' => trim((string) ($item['code'] ?? '')),
                    'service_type' => 'game',
                    'operator_id' => $this->operatorIdForName($operatorName),
                    'operator_name' => $operatorName,
                    'jenis_name' => $rawGame,
                    'name' => trim((string) ($item['name'] ?? '')),
                    'cost_price' => $costPrice,
                    'available' => strtolower((string) ($item['status'] ?? '')) === 'available',
                ];
            })
            ->values();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return Collection<int, array<string, mixed>>
     */
    public function normalizePrepaidItems(array $rawItems, string $priceTier = 'basic'): Collection
    {
        return collect($rawItems)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(function (array $item) use ($priceTier): array {
                $brand = trim((string) ($item['brand'] ?? ''));
                $type = trim((string) ($item['type'] ?? ''));
                $category = trim((string) ($item['category'] ?? ''));
                $operatorName = $brand !== '' ? $brand : ($category !== '' ? $category : 'PPOB');
                $jenisName = trim(implode(' - ', array_filter([$type, $category])));
                $priceData = is_array($item['price'] ?? null) ? $item['price'] : [];
                $costPrice = (int) ($priceData[$priceTier] ?? $priceData['basic'] ?? $item['price'] ?? 0);

                return [
                    'provider_code' => trim((string) ($item['code'] ?? '')),
                    'service_type' => 'prepaid',
                    'operator_id' => $this->operatorIdForName($operatorName),
                    'operator_name' => $operatorName,
                    'jenis_name' => $jenisName,
                    'name' => trim((string) ($item['name'] ?? '')),
                    'cost_price' => $costPrice,
                    'available' => strtolower((string) ($item['status'] ?? '')) === 'available',
                ];
            })
            ->values();
    }

    private function normalizeGameOperatorName(string $rawGame): string
    {
        if ($rawGame === '') {
            return 'Mobile Legends';
        }

        $lower = mb_strtolower($rawGame);
        if (str_contains($lower, 'mobile legend')) {
            if (str_contains($lower, 'joki')) {
                return 'Mobile Legends Joki';
            }
            if (str_contains($lower, 'gift')) {
                return 'Mobile Legends Gift';
            }

            return 'Mobile Legends';
        }

        return $rawGame;
    }

    private function isExcludedSpecialMlbbVariant(string $jenisName, string $productName): bool
    {
        $haystack = mb_strtolower($jenisName.' '.$productName);

        return str_contains($haystack, 'joki') || str_contains($haystack, 'gift');
    }

    private function operatorIdForName(string $operatorName): int
    {
        return (abs(crc32(mb_strtolower(trim($operatorName)))) % 2000000000) + 1;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @return array<int, array{id: int, nama: string, status: int, service_type: string}>
     */
    public function cacheRemoteOperatorsFromItems(Collection $items): array
    {
        $list = $items
            ->filter(fn (array $item): bool => $item['operator_name'] !== '')
            ->groupBy(fn (array $item): string => $item['operator_name'])
            ->map(function (Collection $group, string $name): array {
                $anyAvailable = $group->contains(fn (array $item): bool => $item['available']);
                $first = $group->first();

                return [
                    'id' => (int) ($first['operator_id'] ?? $this->operatorIdForName($name)),
                    'nama' => $name,
                    'status' => $anyAvailable ? 1 : 0,
                    'service_type' => (string) ($first['service_type'] ?? 'game'),
                ];
            })
            ->sortBy('nama', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        if ($list !== []) {
            Cache::put('vipayment_remote_operators', $list, now()->addDays(7));
        }

        return $list;
    }

    private function resolveOperatorNameById(?int $operatorId): ?string
    {
        if ($operatorId === null) {
            return null;
        }

        $operators = Cache::get('vipayment_remote_operators');
        if (is_array($operators)) {
            foreach ($operators as $op) {
                if ((int) ($op['id'] ?? 0) === $operatorId && ! empty($op['nama'])) {
                    return (string) $op['nama'];
                }
            }
        }

        $productOp = Product::query()->where('operator_id', $operatorId)->value('operator_name');

        return $productOp ? (string) $productOp : null;
    }

    private function resolveOperatorServiceType(string $operatorName): string
    {
        $operators = Cache::get('vipayment_remote_operators');
        if (is_array($operators)) {
            foreach ($operators as $op) {
                if (mb_strtolower((string) ($op['nama'] ?? '')) === mb_strtolower($operatorName)) {
                    return (string) ($op['service_type'] ?? 'game');
                }
            }
        }

        return 'game';
    }

    /**
     * @return array{ids: array<int, bool>, codes: array<string, bool>}
     */
    public function purchasedProductLookup(): array
    {
        $purchased = Transaction::query()
            ->where('payment_status', Transaction::PAY_PAID)
            ->get(['product_id', 'product_code']);

        $ids = [];
        $codes = [];

        foreach ($purchased as $trx) {
            if ($trx->product_id) {
                $ids[(int) $trx->product_id] = true;
            }
            if ($trx->product_code) {
                $codes[strtoupper(trim((string) $trx->product_code))] = true;
            }
        }

        return ['ids' => $ids, 'codes' => $codes];
    }

    /**
     * @param  array{ids: array<int, bool>, codes: array<string, bool>}  $purchasedLookup
     */
    public function isPopularOrPurchasedProduct(
        string $providerKey,
        string $name,
        string $operatorName,
        string $category,
        array $purchasedLookup,
        ?int $productId = null,
    ): bool {
        if ($productId !== null && isset($purchasedLookup['ids'][$productId])) {
            return true;
        }

        if (isset($purchasedLookup['codes'][$providerKey])) {
            return true;
        }

        $lowerOp = mb_strtolower($operatorName);
        $lowerName = mb_strtolower($name);

        if (str_contains($lowerOp, 'mobile legend')) {
            if (str_contains($lowerOp, 'joki') || str_contains($lowerOp, 'gift')) {
                return false;
            }

            return $category === 'membership'
                || $category === 'first_topup'
                || preg_match('/\b(?:5|12|14|19|28|36|44|59|70|85|86|113|170|172|240|257|284|296|344|370|408|429|514|568|600|706|875|878|963|1050|1134|1412|2010|2195|3688|4394|5532|9288)\b.*\bdiamond|weekly|twilight|starlight/i', $lowerName) === 1;
        }

        if (str_contains($lowerOp, 'free fire')) {
            return preg_match('/\b(?:5|12|50|70|100|140|355|720|1000|1450|2180|3640)\b.*\bdiamond|mingguan|bulanan|weekly|monthly|level\s*up/i', $lowerName) === 1;
        }

        if (str_contains($lowerOp, 'pubg')) {
            return preg_match('/\b(?:60|120|240|325|660|985|1320|1800|3850|8100)\b.*\buc\b|elite\s*pass|royale\s*pass|prime/i', $lowerName) === 1;
        }

        if (str_contains($lowerOp, 'genshin')) {
            return preg_match('/welkin|\b(?:60|300|330|980|1090|1980|2240|3280|3880|6480|8080)\b.*\b(?:genesis|crystal)/i', $lowerName) === 1;
        }

        if (str_contains($lowerOp, 'valorant')) {
            return preg_match('/\b(?:475|1000|1125|2050|2400|3650|4000|5350|8150)\b.*\b(?:vp|points?)/i', $lowerName) === 1;
        }

        return $category === 'membership' || preg_match('/\b(?:weekly|monthly|pass|vip|voucher\s*(?:10|20|50|100))\b/i', $lowerName) === 1;
    }

    private function matchesScope(
        string $scope,
        string $jenisName,
        string $productName,
        string $providerCode,
        string $region,
        bool $isActiveRemote,
    ): bool {
        if (! $isActiveRemote) {
            return false;
        }

        if (in_array($scope, [self::SCOPE_OPERATOR, self::SCOPE_ALL_CATALOG], true)) {
            return true;
        }

        if ($this->isExcludedSpecialMlbbVariant($jenisName, $productName)) {
            return false;
        }

        if ($scope === self::SCOPE_BEST_SELLER) {
            return in_array($region, [Product::REGION_ID, Product::REGION_GLOBAL], true);
        }

        if ($scope === self::SCOPE_MULTI_REGION) {
            return true;
        }

        if ($region !== Product::REGION_ID) {
            return false;
        }

        if ($scope === self::SCOPE_ALL_ID) {
            return true;
        }

        return ! str_contains(mb_strtolower($productName), 'first top up')
            && ! str_contains(mb_strtolower($productName), 'first recharge');
    }

    public function resolveCategory(string $jenisName, string $productName, string $operatorName = '', string $serviceType = 'game'): string
    {
        $haystack = strtolower($operatorName.' '.$jenisName.' '.$productName);

        if ($serviceType === 'prepaid') {
            if (str_contains($haystack, 'pulsa') || str_contains($haystack, 'paket') || str_contains($haystack, 'data') || str_contains($haystack, 'kuota') || str_contains($haystack, 'internet')) {
                return 'pulsa_data';
            }

            return 'ppob_ewallet';
        }

        if (str_contains($haystack, 'voucher') || str_contains($haystack, 'redeem')) {
            return 'voucher';
        }

        foreach (['pass', 'membership', 'member', 'bundle', 'starlight', 'twilight', 'welkin', 'bp ', 'battle pass'] as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return 'membership';
            }
        }

        foreach (['first top up', 'first topup', 'first recharge', 'pengisian pertama', '2x'] as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return 'first_topup';
            }
        }

        if (str_contains($haystack, 'pulsa') || str_contains($haystack, 'paket data') || str_contains($haystack, 'kuota')) {
            return 'pulsa_data';
        }

        if (str_contains($haystack, 'pln') || str_contains($haystack, 'token') || str_contains($haystack, 'ewallet') || str_contains($haystack, 'e-wallet') || str_contains($haystack, 'dana') || str_contains($haystack, 'gopay') || str_contains($haystack, 'ovo') || str_contains($haystack, 'shopeepay')) {
            return 'ppob_ewallet';
        }

        return 'diamond';
    }

    /**
     * @param  Collection<string, Product>  $existingByCode
     */
    public function uniqueProductCode(string $providerKey, Collection $existingByCode): string
    {
        $base = substr($providerKey, 0, 32);
        if (! $existingByCode->has(strtoupper($base))) {
            return $base;
        }

        $hash = strtoupper(substr(md5($providerKey), 0, 6));

        return substr($providerKey, 0, 25).'-'.$hash;
    }

    private function updateProduct(
        Product $product,
        string $providerCode,
        string $serviceType,
        string $name,
        string $category,
        string $region,
        int $costPrice,
        bool $isActive,
        bool $disabledByAdmin,
        bool $supplierActive,
        ?int $margin,
        bool $overwriteSellPrice,
        ?int $operatorId = null,
        string $operatorName = 'Mobile Legends',
        ?string $jenisName = null,
    ): void {
        $sellPrice = match (true) {
            $product->has_manual_price => (int) $product->sell_price,
            $product->markup_percent !== null => $product->priceFromStoredMarkup($costPrice),
            $overwriteSellPrice => $this->resolveSellPrice($costPrice, $margin),
            default => max((int) $product->sell_price, $costPrice),
        };

        $product->update([
            'provider_code' => $providerCode,
            'service_type' => $serviceType,
            'operator_id' => $operatorId ?? $product->operator_id,
            'operator_name' => $operatorName !== '' ? $operatorName : $product->operator_name,
            'jenis_name' => $jenisName ?? $product->jenis_name,
            'name' => $product->has_custom_name ? $product->name : $name,
            ...($product->has_custom_category ? [] : ['category' => $category]),
            ...($product->has_custom_region ? [] : ['region' => $region]),
            'cost_price' => $costPrice,
            'sell_price' => $sellPrice,
            'is_active' => $isActive,
            'disabled_by_admin' => $disabledByAdmin,
            'supplier_active' => $supplierActive,
        ]);
    }

    private function resolveSellPrice(int $costPrice, ?int $flatMargin): int
    {
        if ($flatMargin !== null) {
            return $costPrice + max(0, $flatMargin);
        }

        return Product::calculateSellingPrice($costPrice);
    }
}
