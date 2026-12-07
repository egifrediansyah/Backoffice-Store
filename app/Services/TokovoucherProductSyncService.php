<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TokovoucherProductSyncService
{
    public const SCOPE_BEST_SELLER = 'best_seller';

    public const SCOPE_MULTI_REGION = 'multi_region';

    public const SCOPE_POPULAR = 'popular';

    public const SCOPE_ALL_ID = 'all_id';

    public const SCOPE_EXISTING_ONLY = 'existing_only';

    public const SCOPE_OPERATOR = 'operator';

    public const SCOPE_ALL_CATALOG = 'all_catalog';

    /**
     * Curated Global MLBB SKUs used when a buyer's account region falls back to GLOBAL.
     *
     * @var array<int, string>
     */
    public const CURATED_GLOBAL_CODES = [
        'MLBBGLOWDP',
        'MLGLOKPTP',
        'MLBBGLO86',
        'MLBBGLO172',
        'MLBBGLO257',
        'MLBBGLO706',
        'MLBBGLO2195',
        'MLBBGLO3688',
        'MLBBGLO5532',
    ];

    /**
     * Curated best-seller Indonesian MLBB SKUs matching standard topup storefronts.
     *
     * @var array<int, string>
     */
    public const CURATED_BEST_SELLER_CODES = [
        'MLBBWEP',
        'MLAWP1',
        'MLAWP2',
        'MLAWP3',
        'MLAWP4',
        'MLAWP5',
        'DMLMEB',
        'DMLSM',
        'MLATP',
        'DMLSMP',
        'MLFT100',
        'MLFT300',
        'MLFT500',
        'MLFT1000',
        'MLBB5',
        'MLBB12',
        'MLBB19',
        'MLBB28',
        'MLBB36',
        'MLBB44',
        'MLBB59',
        'MLBB85',
        'MLA86',
        'MLBB113',
        'MLA172',
        'MLA257',
        'MLBB296',
        'MLA344',
        'MLBB408',
        'MLA429',
        'MLA514',
        'MLA600',
        'MLA706',
        'MLA878',
        'MLBB963',
        'MLA1050',
        'MLA1412',
        'MLA2195',
        'MLA3688',
        'MLA4394',
        'MLA5532',
        'MLA9288',
    ];

    public function __construct(
        private TokovoucherService $tokovoucher,
        private AdminAlertService $adminAlert,
    ) {}

    /**
     * List active operators/brands from TokoVoucher catalog (cached for 30 minutes).
     *
     * @return array<int, array{id: int, nama: string, status: int}>
     */
    public function availableRemoteOperators(bool $forceRefresh = false): array
    {
        if (empty(config('services.tokovoucher.member_code')) || empty(config('services.tokovoucher.signature_default'))) {
            return [];
        }

        $cached = Cache::get('tokovoucher_remote_operators');
        if (! $forceRefresh && is_array($cached) && $cached !== []) {
            return $cached;
        }

        if (! $forceRefresh) {
            return Product::query()
                ->whereNotNull('operator_id')
                ->whereNotNull('operator_name')
                ->select('operator_id', 'operator_name')
                ->distinct()
                ->orderBy('operator_name')
                ->get()
                ->map(fn (Product $p): array => [
                    'id' => (int) $p->operator_id,
                    'nama' => (string) $p->operator_name,
                    'status' => 1,
                ])
                ->values()
                ->all();
        }

        $catalog = $this->tokovoucher->fetchProducts();
        if (! ($catalog['ok'] ?? false)) {
            return is_array($cached) ? $cached : [];
        }

        return $this->cacheRemoteOperators(collect($catalog['data']['operator'] ?? []));
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $operators
     * @return array<int, array{id: int, nama: string, status: int}>
     */
    private function cacheRemoteOperators(Collection $operators): array
    {
        $list = $operators
            ->filter(fn (array $op): bool => ! empty($op['id']) && ! empty($op['nama']))
            ->sortBy('nama')
            ->map(fn (array $op): array => [
                'id' => (int) $op['id'],
                'nama' => trim((string) $op['nama']),
                'status' => (int) ($op['status'] ?? 1),
            ])
            ->values()
            ->all();

        if ($list !== []) {
            Cache::put('tokovoucher_remote_operators', $list, now()->addDays(7));
        }

        return $list;
    }

    /**
     * Sync products from TokoVoucher catalog into local products table.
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
    ): array {
        @set_time_limit(120);

        $catalog = $this->tokovoucher->fetchProducts();

        if (! $catalog['ok']) {
            return [
                'ok' => false,
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'message' => $catalog['message'] ?? 'Gagal mengambil daftar produk dari TokoVoucher.',
            ];
        }

        $operators = collect($catalog['data']['operator'] ?? []);
        $this->cacheRemoteOperators($operators);
        $operatorMap = $operators->keyBy('id');

        if ($scope === self::SCOPE_EXISTING_ONLY || $scope === self::SCOPE_ALL_CATALOG) {
            $targetOperatorIds = null;
        } elseif ($scope === self::SCOPE_OPERATOR && $operatorId !== null) {
            $targetOperatorIds = [$operatorId];
        } else {
            $targetOperatorIds = $this->resolveMlbbOperatorIds($operators);
        }

        $jenisMap = collect($catalog['data']['jenis'] ?? [])
            ->when($targetOperatorIds !== null, fn (Collection $c): Collection => $c->whereIn('operator_id', $targetOperatorIds))
            ->keyBy('id');

        $rawProducts = collect($catalog['data']['produk'] ?? [])
            ->when($targetOperatorIds !== null, fn (Collection $c): Collection => $c->whereIn('operator_id', $targetOperatorIds))
            ->values();

        if ($rawProducts->isEmpty()) {
            return [
                'ok' => false,
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'message' => 'Tidak ada produk yang ditemukan di katalog TokoVoucher untuk cakupan ini.',
            ];
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $pausedProducts = [];
        $recoveredProducts = [];
        $liveStatusMap = [];

        $purchasedLookup = $this->purchasedProductLookup();

        DB::transaction(function () use (
            $rawProducts,
            $operatorMap,
            $jenisMap,
            $scope,
            $margin,
            $overwriteSellPrice,
            $deactivateDummySeeds,
            $onlyActivatePopular,
            $purchasedLookup,
            &$created,
            &$updated,
            &$skipped,
            &$pausedProducts,
            &$recoveredProducts,
            &$liveStatusMap
        ): void {
            if ($deactivateDummySeeds) {
                Product::query()
                    ->where('provider_code', 'like', 'MLBB-%')
                    ->update(['is_active' => false, 'disabled_by_admin' => true]);
            }

            if ($scope === self::SCOPE_BEST_SELLER) {
                Product::query()
                    ->where('operator_name', 'Mobile Legends')
                    ->whereNotIn('provider_code', array_merge(self::CURATED_BEST_SELLER_CODES, self::CURATED_GLOBAL_CODES))
                    ->update(['is_active' => false, 'disabled_by_admin' => true]);
            } elseif ($scope === self::SCOPE_MULTI_REGION) {
                Product::query()
                    ->where('operator_name', 'Mobile Legends')
                    ->where('region', Product::REGION_ID)
                    ->whereNotIn('provider_code', self::CURATED_BEST_SELLER_CODES)
                    ->update(['is_active' => false, 'disabled_by_admin' => true]);
            }

            $existingByProvider = Product::query()->get()->keyBy(
                fn (Product $product): string => strtoupper($product->provider_code)
            );
            $existingByCode = Product::query()->get()->keyBy(
                fn (Product $product): string => strtoupper($product->code)
            );

            $sortOrder = (int) Product::query()->max('sort_order');

            foreach ($rawProducts as $item) {
                $providerCode = strtoupper(trim((string) ($item['kode_produk'] ?? '')));
                $name = trim((string) ($item['nama'] ?? ''));
                $costPrice = (int) ($item['price'] ?? 0);
                $isActiveRemote = (int) ($item['status'] ?? 0) === 1;
                $itemOpId = isset($item['operator_id']) ? (int) $item['operator_id'] : null;
                $operator = $itemOpId !== null ? $operatorMap->get($itemOpId) : null;
                $operatorName = trim((string) ($operator['nama'] ?? '')) ?: 'Mobile Legends';
                $isMlbbOperator = str_contains(mb_strtolower($operatorName), 'mobile legend');
                if ($isMlbbOperator) {
                    $operatorName = 'Mobile Legends';
                }

                $jenisId = isset($item['jenis_id']) ? (int) $item['jenis_id'] : null;
                $jenis = $jenisId !== null ? $jenisMap->get($jenisId) : null;
                $jenisName = trim((string) ($jenis['nama'] ?? ''));
                $tokovoucherCategoryId = isset($item['kategori_id']) ? (int) $item['kategori_id'] : null;

                if ($providerCode === '' || $name === '' || $costPrice <= 0) {
                    $skipped++;

                    continue;
                }

                $existing = $existingByProvider->get($providerCode) ?? $existingByCode->get($providerCode);

                $region = $isMlbbOperator
                    ? Product::regionFromJenis($jenisName)
                    : Product::regionFromJenis($jenisName !== '' ? $jenisName : 'ID');
                $category = $this->resolveCategory($jenisName, $name, $operatorName);
                $operatorActive = ! $operator || (int) ($operator['status'] ?? 1) === 1;
                $jenisActive = ! $jenis || (int) ($jenis['status'] ?? 1) === 1;
                $remoteAvailable = $isActiveRemote && $jenisActive && $operatorActive;
                $liveStatusMap[$providerCode] = $remoteAvailable;

                if ($scope === self::SCOPE_EXISTING_ONLY) {
                    if (! $existing) {
                        $skipped++;

                        continue;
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
                        $name,
                        $category,
                        $region,
                        $costPrice,
                        $nextActive,
                        (bool) $existing->disabled_by_admin,
                        $remoteAvailable,
                        $margin,
                        $overwriteSellPrice,
                        $itemOpId,
                        $operatorName,
                        $jenisId,
                        $jenisName !== '' ? $jenisName : null,
                        $tokovoucherCategoryId,
                    );
                    $updated++;

                    continue;
                }

                if (! $this->matchesScope($scope, $operator, $jenis, $jenisName, $providerCode, $region, $isActiveRemote)) {
                    $skipped++;

                    continue;
                }

                $isRecommendedPopular = $this->isPopularOrPurchasedProduct(
                    $providerCode,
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
                        $name,
                        $category,
                        $region,
                        $costPrice,
                        $nextActive,
                        $nextDisabledByAdmin,
                        $remoteAvailable,
                        $margin,
                        $overwriteSellPrice,
                        $itemOpId,
                        $operatorName,
                        $jenisId,
                        $jenisName !== '' ? $jenisName : null,
                        $tokovoucherCategoryId,
                    );
                    $updated++;

                    continue;
                }

                $sortOrder++;
                $code = $this->uniqueProductCode($providerCode, $existingByCode);
                $createActive = $onlyActivatePopular
                    ? ($isActiveRemote && $isRecommendedPopular)
                    : $isActiveRemote;
                $createDisabledByAdmin = $onlyActivatePopular && $isActiveRemote && ! $isRecommendedPopular;

                $createdProduct = Product::query()->create([
                    'code' => $code,
                    'provider_code' => $providerCode,
                    'operator_id' => $itemOpId,
                    'operator_name' => $operatorName,
                    'jenis_id' => $jenisId,
                    'jenis_name' => $jenisName !== '' ? $jenisName : null,
                    'tokovoucher_category_id' => $tokovoucherCategoryId,
                    'name' => $name,
                    'category' => $category,
                    'region' => $region,
                    'cost_price' => $costPrice,
                    'sell_price' => $this->resolveSellPrice($costPrice, $margin),
                    'is_active' => $createActive,
                    'disabled_by_admin' => $createDisabledByAdmin,
                    'supplier_active' => $remoteAvailable,
                    'show_in_bot' => $isMlbbOperator,
                    'sort_order' => $sortOrder,
                ]);
                $existingByCode->put(strtoupper($code), $createdProduct);
                $existingByProvider->put($providerCode, $createdProduct);
                $created++;
            }
        });

        if ($liveStatusMap !== []) {
            Cache::put('tokovoucher_live_status_map', $liveStatusMap, now()->addMinutes(6));
        } else {
            Cache::forget('tokovoucher_live_status_map');
        }

        if ($pausedProducts !== []) {
            $sample = implode(', ', array_slice($pausedProducts, 0, 8));
            $extra = count($pausedProducts) > 8 ? ' (+'.(count($pausedProducts) - 8).' lainnya)' : '';
            $this->adminAlert->notify(
                "🔴 *PRODUK GANGGUAN DI TOKOVOUCHER*\n"
                ."Otomatis dinonaktifkan sementara agar tidak dipesan:\n"
                .$sample.$extra
            );
        }

        if ($recoveredProducts !== []) {
            $sample = implode(', ', array_slice($recoveredProducts, 0, 8));
            $extra = count($recoveredProducts) > 8 ? ' (+'.(count($recoveredProducts) - 8).' lainnya)' : '';
            $this->adminAlert->notify(
                "🟢 *PRODUK TOKOVOUCHER PULIH*\n"
                ."Otomatis diaktifkan kembali:\n"
                .$sample.$extra
            );
        }

        return [
            'ok' => true,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'message' => "Sinkronisasi TokoVoucher selesai: {$created} produk baru, {$updated} diperbarui, {$skipped} dilewati.",
        ];
    }

    /**
     * Auto-activate popular or previously purchased items and deactivate rarely ordered clutter.
     *
     * @return array{activated: int, deactivated: int, total: int}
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

        return [
            'activated' => $activated,
            'deactivated' => $deactivated,
            'total' => $products->count(),
        ];
    }

    /**
     * @return array{ids: array<int, bool>, codes: array<string, bool>}
     */
    private function purchasedProductLookup(): array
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
    private function isPopularOrPurchasedProduct(
        string $providerCode,
        string $name,
        string $operatorName,
        string $category,
        array $purchasedLookup,
        ?int $productId = null,
    ): bool {
        if ($productId !== null && isset($purchasedLookup['ids'][$productId])) {
            return true;
        }

        if (isset($purchasedLookup['codes'][$providerCode])) {
            return true;
        }

        if (in_array($providerCode, self::CURATED_BEST_SELLER_CODES, true)
            || in_array($providerCode, self::CURATED_GLOBAL_CODES, true)) {
            return true;
        }

        $lowerOp = mb_strtolower($operatorName);
        $lowerName = mb_strtolower($name);

        if (str_contains($lowerOp, 'mobile legend')) {
            return false;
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

    /**
     * @param  Collection<int, array<string, mixed>>  $operators
     * @return array<int, int>
     */
    private function resolveMlbbOperatorIds(Collection $operators): array
    {
        return $operators
            ->filter(function (array $operator): bool {
                $name = strtolower((string) ($operator['nama'] ?? ''));
                $isActive = (int) ($operator['status'] ?? 1) === 1;

                return $isActive && str_contains($name, 'mobile legend');
            })
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $operator
     * @param  array<string, mixed>|null  $jenis
     */
    private function matchesScope(
        string $scope,
        ?array $operator,
        ?array $jenis,
        string $jenisName,
        string $providerCode,
        string $region,
        bool $isActiveRemote,
    ): bool {
        if (! $isActiveRemote) {
            return false;
        }

        if ($operator && (int) ($operator['status'] ?? 1) !== 1) {
            return false;
        }

        if ($jenis && (int) ($jenis['status'] ?? 1) !== 1) {
            return false;
        }

        $lowerJenis = strtolower($jenisName);
        if (str_contains($lowerJenis, 'cek username') || str_contains($lowerJenis, 'hidden') || str_starts_with($providerCode, 'CEK')) {
            return false;
        }

        if (in_array($scope, [self::SCOPE_OPERATOR, self::SCOPE_ALL_CATALOG], true)) {
            return true;
        }

        if ($scope === self::SCOPE_BEST_SELLER) {
            return in_array($providerCode, self::CURATED_BEST_SELLER_CODES, true)
                || in_array($providerCode, self::CURATED_GLOBAL_CODES, true);
        }

        if ($scope === self::SCOPE_MULTI_REGION) {
            return in_array($providerCode, self::CURATED_BEST_SELLER_CODES, true)
                || in_array($providerCode, self::CURATED_GLOBAL_CODES, true)
                || ($region !== Product::REGION_ID && str_contains($lowerJenis, 'mobile legends'));
        }

        if ($region !== Product::REGION_ID) {
            return false;
        }

        if ($scope === self::SCOPE_ALL_ID) {
            return str_contains($lowerJenis, 'mobile legends');
        }

        // SCOPE_POPULAR: Mobile Legends ID + Weekly Pass ID + Membership ID (exclude New ID / First Top Up / Promo bloat)
        return in_array($lowerJenis, [
            'mobile legends id',
            'mobile legends weekly pass id',
            'mobile legends membership id',
        ], true);
    }

    private function resolveCategory(string $jenisName, string $productName, string $operatorName = ''): string
    {
        $haystack = strtolower($operatorName.' '.$jenisName.' '.$productName);

        if (str_contains($haystack, 'voucher') || str_contains($haystack, 'redeem')) {
            return 'voucher';
        }

        foreach (['pass', 'membership', 'member', 'bundle', 'starlight', 'twilight', 'welkin', 'bp ', 'battle pass'] as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return 'membership';
            }
        }

        foreach (['first top up', 'first topup', 'first recharge', 'pengisian pertama'] as $keyword) {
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
    private function uniqueProductCode(string $providerCode, Collection $existingByCode): string
    {
        $base = substr($providerCode, 0, 32);
        if (! $existingByCode->has(strtoupper($base))) {
            return $base;
        }

        $hash = strtoupper(substr(md5($providerCode), 0, 6));

        return substr($providerCode, 0, 25).'-'.$hash;
    }

    private function updateProduct(
        Product $product,
        string $providerCode,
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
        ?int $jenisId = null,
        ?string $jenisName = null,
        ?int $tokovoucherCategoryId = null,
    ): void {
        $recommendedPrice = $this->resolveSellPrice($costPrice, $margin);
        $sellPrice = $overwriteSellPrice
            ? $recommendedPrice
            : max((int) $product->sell_price, $costPrice);

        $product->update([
            'provider_code' => $providerCode,
            'operator_id' => $operatorId ?? $product->operator_id,
            'operator_name' => $operatorName !== '' ? $operatorName : $product->operator_name,
            'jenis_id' => $jenisId ?? $product->jenis_id,
            'jenis_name' => $jenisName ?? $product->jenis_name,
            'tokovoucher_category_id' => $tokovoucherCategoryId ?? $product->tokovoucher_category_id,
            'name' => $name,
            'category' => $category,
            'region' => $region,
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
