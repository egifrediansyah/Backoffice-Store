<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class VipaymentCatalogManagerService
{
    public const SNAPSHOT_CACHE_KEY = 'vipayment_catalog_snapshot';

    public const MODE_IMPORT_SELECTED = 'import_selected';

    public const MODE_UPDATE_COST = 'update_cost_existing';

    public const MODE_UPDATE_SELL_PRICE = 'update_sell_price';

    public const MODE_UPDATE_AVAILABILITY = 'update_availability';

    public const MODE_SYNC_BRAND = 'sync_brand';

    public const MODE_SYNC_ALL_EXISTING = 'sync_all_existing';

    public const PUB_WEB_ONLY = 'web_only';

    public const PUB_BOT_ONLY = 'bot_only';

    public const PUB_WEB_AND_BOT = 'web_and_bot';

    public const PUB_DRAFT = 'draft';

    public function __construct(
        private VipaymentService $vipayment,
        private VipaymentProductSyncService $syncService,
    ) {}

    /**
     * @return array{fetched_at: string, tier: string, partial_warning?: ?string, items: array<int, array<string, mixed>>}|null
     */
    public function getCachedSnapshot(): ?array
    {
        $cached = Cache::get(self::SNAPSHOT_CACHE_KEY);

        return is_array($cached) && isset($cached['items']) ? $cached : null;
    }

    /**
     * Fetch live catalog from VIPayment API and store it in cache without writing to DB.
     *
     * @return array{ok: bool, snapshot?: array<string, mixed>, message: string}
     */
    public function fetchCatalog(string $fetchType = 'all'): array
    {
        @set_time_limit(120);

        if (! $this->vipayment->hasCredentials()) {
            return [
                'ok' => false,
                'message' => 'Kredensial VIPayment (VIPAYMENT_API_ID & VIPAYMENT_API_KEY) belum dikonfigurasi di .env.',
            ];
        }

        $lock = Cache::lock('vipayment_catalog_fetch_lock', 30);

        if (! $lock->get()) {
            $existing = $this->getCachedSnapshot();
            if ($existing !== null) {
                return [
                    'ok' => true,
                    'snapshot' => $existing,
                    'message' => 'Proses pengambilan katalog sedang berjalan; menampilkan snapshot terbaru.',
                ];
            }

            return [
                'ok' => false,
                'message' => 'Pengambilan katalog VIPayment sedang diproses. Silakan coba lagi beberapa detik lagi.',
            ];
        }

        try {
            return $this->performRemoteFetch($fetchType);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{ok: bool, snapshot?: array<string, mixed>, message: string}
     */
    private function performRemoteFetch(string $fetchType = 'all'): array
    {
        $tier = $this->vipayment->resolvePriceTier();
        $fetchGame = in_array($fetchType, ['all', 'game'], true);
        $fetchPrepaid = in_array($fetchType, ['all', 'prepaid'], true);

        $gameRes = $fetchGame ? $this->vipayment->serviceGame(timeoutSeconds: 60) : ['ok' => true, 'data' => []];
        $prepaidRes = $fetchPrepaid ? $this->vipayment->servicePrepaid(timeoutSeconds: 60) : ['ok' => true, 'data' => []];

        if (($fetchGame && ! $gameRes['ok']) && ($fetchPrepaid && ! $prepaidRes['ok'])) {
            return [
                'ok' => false,
                'message' => $gameRes['message'] ?? $prepaidRes['message'] ?? 'Gagal mengambil katalog dari API VIPayment.',
            ];
        }

        if ($fetchGame && ! $fetchPrepaid && ! $gameRes['ok']) {
            return ['ok' => false, 'message' => $gameRes['message'] ?? 'Gagal mengambil layanan Game VIPayment.'];
        }

        if ($fetchPrepaid && ! $fetchGame && ! $prepaidRes['ok']) {
            return ['ok' => false, 'message' => $prepaidRes['message'] ?? 'Gagal mengambil layanan Prepaid VIPayment.'];
        }

        $rawGame = ($fetchGame && $gameRes['ok']) ? $this->syncService->normalizeGameItems($gameRes['data'], $tier) : collect();
        $rawPrepaid = ($fetchPrepaid && $prepaidRes['ok']) ? $this->syncService->normalizePrepaidItems($prepaidRes['data'], $tier) : collect();
        $merged = $rawGame->concat($rawPrepaid);

        $this->syncService->cacheRemoteOperatorsFromItems($merged);

        $liveStatusMap = [];
        $normalized = $merged
            ->filter(fn (array $item): bool => $item['provider_code'] !== '' && $item['name'] !== '' && (int) $item['cost_price'] > 0)
            ->map(function (array $item) use (&$liveStatusMap): array {
                $providerCode = (string) $item['provider_code'];
                $serviceType = (string) $item['service_type'];
                $operatorName = (string) $item['operator_name'];
                $jenisName = (string) $item['jenis_name'];
                $name = (string) $item['name'];
                $isMlbb = str_contains(mb_strtolower($operatorName), 'mobile legend');
                $region = $isMlbb
                    ? Product::regionFromJenis($jenisName.' '.$name)
                    : Product::regionFromJenis($jenisName !== '' ? $jenisName : 'ID');
                $category = $this->syncService->resolveCategory($jenisName, $name, $operatorName, $serviceType);

                $liveStatusMap[strtoupper($providerCode)] = (bool) $item['available'];

                return [
                    'key' => $this->itemKey($serviceType, $providerCode),
                    'provider_code' => $providerCode,
                    'service_type' => $serviceType,
                    'operator_id' => (int) $item['operator_id'],
                    'operator_name' => $operatorName,
                    'jenis_name' => $jenisName,
                    'name' => $name,
                    'category' => $category,
                    'region' => $region,
                    'cost_price' => (int) $item['cost_price'],
                    'available' => (bool) $item['available'],
                ];
            })
            ->values()
            ->all();

        if ($liveStatusMap !== []) {
            Cache::put('vipayment_live_status_map', $liveStatusMap, now()->addMinutes(10));
        }

        $partialWarning = null;
        if ($fetchGame && $fetchPrepaid && (! $gameRes['ok'] || ! $prepaidRes['ok'])) {
            $partialWarning = $gameRes['ok']
                ? 'Layanan Prepaid gagal dimuat: '.($prepaidRes['message'] ?? 'error')
                : 'Layanan Game gagal dimuat: '.($gameRes['message'] ?? 'error');
        }

        $snapshot = [
            'fetched_at' => now()->toIso8601String(),
            'tier' => $tier,
            'fetch_type' => $fetchType,
            'partial_warning' => $partialWarning,
            'items' => $normalized,
        ];

        Cache::put(self::SNAPSHOT_CACHE_KEY, $snapshot, now()->addMinutes(60));

        return [
            'ok' => true,
            'snapshot' => $snapshot,
            'message' => 'Berhasil mengambil '.count($normalized).' produk dari VIPayment (Tier: '.ucfirst($tier).').',
        ];
    }

    /**
     * Build lightweight catalog metadata (summary, brands, categories) without embedding all items.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>
     */
    public function buildSummaryPayload(?array $snapshot = null): array
    {
        $payload = $this->buildViewPayload($snapshot);
        unset($payload['items']);

        return $payload;
    }

    /**
     * Filter, sort, and paginate cached catalog items on the backend for instant rendering.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>
     */
    public function queryItems(array $filters = [], ?array $snapshot = null, bool $includeCatalogRegions = false, bool $includeCatalogVariants = false): array
    {
        $payload = $this->buildViewPayload($snapshot, $includeCatalogRegions);
        $items = collect($payload['items'] ?? []);

        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $serviceType = trim((string) ($filters['service_type'] ?? ''));
        $brand = trim((string) ($filters['brand'] ?? ''));
        $category = trim((string) ($filters['category'] ?? ''));
        $catalogRegion = $includeCatalogRegions && is_string($filters['catalog_region'] ?? null)
            ? trim($filters['catalog_region'])
            : '';
        $catalogRegions = [];
        if ($includeCatalogRegions) {
            $catalogRegions = $items
                ->filter(fn (array $item): bool => $brand === '' || $item['operator_name'] === $brand)
                ->pluck('catalog_region')->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        }
        $variant = $includeCatalogVariants && is_string($filters['catalog_variant'] ?? null)
            ? trim($filters['catalog_variant'])
            : '';
        $catalogVariants = $includeCatalogVariants
            ? $items->filter(fn (array $item): bool => $brand === '' || $item['operator_name'] === $brand)
                ->map(fn (array $item): ?string => $this->catalogVariant($item))
                ->filter()->unique()->sort()->values()->all()
            : [];
        $avail = trim((string) ($filters['available'] ?? ''));
        $importStatus = trim((string) ($filters['import_status'] ?? ''));
        $onlyPopular = filter_var($filters['only_popular'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $minCost = isset($filters['min_cost']) && $filters['min_cost'] !== '' ? (int) $filters['min_cost'] : null;
        $maxCost = isset($filters['max_cost']) && $filters['max_cost'] !== '' ? (int) $filters['max_cost'] : null;
        $sortBy = (string) ($filters['sort_by'] ?? 'operator_name');
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(10, (int) ($filters['per_page'] ?? 25)));

        $filtered = $items->filter(function (array $it) use (
            $search,
            $serviceType,
            $brand,
            $category,
            $catalogRegion,
            $variant,
            $avail,
            $importStatus,
            $onlyPopular,
            $minCost,
            $maxCost
        ): bool {
            if ($search !== '') {
                $hay = mb_strtolower($it['name'].' '.$it['provider_code'].' '.$it['operator_name']);
                if (! str_contains($hay, $search)) {
                    return false;
                }
            }
            if ($serviceType !== '' && $it['service_type'] !== $serviceType) {
                return false;
            }
            if ($brand !== '' && $it['operator_name'] !== $brand) {
                return false;
            }
            if ($category !== '' && $it['category'] !== $category) {
                return false;
            }
            if ($catalogRegion !== '' && $it['catalog_region'] !== $catalogRegion) {
                return false;
            }
            if ($variant !== '' && $this->catalogVariant($it) !== $variant) {
                return false;
            }
            if ($avail === 'available' && ! $it['available']) {
                return false;
            }
            if ($avail === 'empty' && $it['available']) {
                return false;
            }
            if ($importStatus === 'imported' && ! $it['is_imported']) {
                return false;
            }
            if ($importStatus === 'unimported' && $it['is_imported']) {
                return false;
            }
            if ($importStatus === 'price_changed' && (! $it['is_imported'] || (int) $it['cost_diff'] === 0)) {
                return false;
            }
            if ($onlyPopular && ! $it['is_popular']) {
                return false;
            }
            if ($minCost !== null && (int) $it['cost_price'] < $minCost) {
                return false;
            }
            if ($maxCost !== null && (int) $it['cost_price'] > $maxCost) {
                return false;
            }

            return true;
        });

        $allowedSorts = ['operator_name', 'name', 'provider_code', 'cost_price', 'local_sell_price', 'available', 'is_imported'];
        if (! in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'operator_name';
        }

        $sorted = $sortDir === 'desc'
            ? $filtered->sortByDesc($sortBy, SORT_NATURAL | SORT_FLAG_CASE)
            : $filtered->sortBy($sortBy, SORT_NATURAL | SORT_FLAG_CASE);

        $sortedValues = $sorted->values();
        $total = $sortedValues->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $safePage = min($page, $lastPage);
        $pagedItems = $sortedValues->slice(($safePage - 1) * $perPage, $perPage)->values()->all();

        return [
            'ok' => true,
            'has_snapshot' => (bool) ($payload['has_snapshot'] ?? false),
            'items' => $pagedItems,
            'filtered_keys' => $sortedValues->pluck('key')->all(),
            ...($includeCatalogRegions ? ['catalog_regions' => $catalogRegions] : []),
            ...($includeCatalogVariants ? ['catalog_variants' => $catalogVariants] : []),
            'meta' => [
                'current_page' => $safePage,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }

    /** @param array<string, mixed> $item */
    private function catalogVariant(array $item): ?string
    {
        if ($item['service_type'] !== 'game') {
            return null;
        }

        if (preg_match('/^Mobile Legends\s+([AB])$/iD', trim($item['jenis_name']), $matches) === 1) {
            return strtoupper($matches[1]);
        }

        // Preserve the existing A classification for catalog entries identified by SKU.
        return ($item['catalog_region'] ?? null) === 'Varian A (region belum diketahui)' ? 'A' : null;
    }

    /**
     * Label the supplier catalog without changing the stored fulfillment region.
     *
     * @param  array<string, mixed>  $item
     */
    private function catalogRegion(array $item): string
    {
        $region = $item['region'];
        $supplierLabel = $item['jenis_name'].' '.$item['name'];
        $isMobileLegends = $item['service_type'] === 'game' && str_starts_with($item['operator_name'], 'Mobile Legends');

        if ($region === 'PH' || ($isMobileLegends && preg_match('/^MLPH\d/i', $item['provider_code']) === 1)) {
            return 'Filipina (PH)';
        }

        if ($region !== Product::REGION_ID) {
            return $region === Product::REGION_GLOBAL ? 'Global' : $region;
        }

        if (preg_match('/\b(?:ID|Indonesia)\b/i', $supplierLabel) === 1) {
            return 'Indonesia (ID)';
        }

        // Backoffice catalog override; not a supplier-confirmed fulfillment region.
        if ($item['service_type'] === 'game'
            && strcasecmp(trim($item['operator_name']), 'Ace Racer') === 0
            && preg_match('/^ACE[0-9]+-S(?:17|48)$/iD', $item['provider_code']) === 1) {
            return 'Indonesia (ID)';
        }

        if ($isMobileLegends && (preg_match('/^Mobile Legends\s+A$/i', $item['jenis_name']) === 1
            || preg_match('/^MLA\d/i', $item['provider_code']) === 1)) {
            return 'Varian A (region belum diketahui)';
        }

        return 'Region belum diketahui';
    }

    /**
     * Merge cached catalog snapshot with live local DB products for UI rendering.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>
     */
    public function buildViewPayload(?array $snapshot = null, bool $includeCatalogRegions = false): array
    {
        $snapshot ??= $this->getCachedSnapshot();

        if ($snapshot === null) {
            return [
                'has_snapshot' => false,
                'fetched_at' => null,
                'tier' => $this->vipayment->resolvePriceTier(),
                'partial_warning' => null,
                'summary' => [
                    'total_remote' => 0,
                    'total_brands' => 0,
                    'total_available' => 0,
                    'total_unavailable' => 0,
                    'total_imported' => 0,
                    'total_unimported' => 0,
                ],
                'brands' => [],
                'categories' => [],
                'items' => [],
            ];
        }

        $localProducts = Product::query()->get();
        $localByComposite = $localProducts->keyBy(
            fn (Product $p): string => $this->itemKey($p->service_type ?: 'game', $p->provider_code)
        );
        $localByProvider = $localProducts->keyBy(
            fn (Product $p): string => strtoupper(trim((string) $p->provider_code))
        );
        $purchasedLookup = $this->syncService->purchasedProductLookup();

        $totalAvailable = 0;
        $totalUnavailable = 0;
        $totalImported = 0;
        $brandsSet = [];
        $categoriesSet = [];

        $mergedItems = [];
        foreach ((array) ($snapshot['items'] ?? []) as $item) {
            $row = $this->enrichSnapshotItem($item, $localByComposite, $localByProvider, $purchasedLookup);

            if ($row['available']) {
                $totalAvailable++;
            } else {
                $totalUnavailable++;
            }
            if ($row['is_imported']) {
                $totalImported++;
            }

            $brandsSet[$row['operator_name']] = ($brandsSet[$row['operator_name']] ?? 0) + 1;
            $categoriesSet[$row['category']] = true;
            if ($includeCatalogRegions) {
                $row['catalog_region'] = $this->catalogRegion($row);
            }
            $mergedItems[] = $row;
        }

        ksort($brandsSet, SORT_NATURAL | SORT_FLAG_CASE);
        $categories = array_keys($categoriesSet);
        sort($categories);
        $totalRemote = count($mergedItems);

        return [
            'has_snapshot' => true,
            'fetched_at' => $snapshot['fetched_at'] ?? null,
            'tier' => $snapshot['tier'] ?? 'basic',
            'partial_warning' => $snapshot['partial_warning'] ?? null,
            'summary' => [
                'total_remote' => $totalRemote,
                'total_brands' => count($brandsSet),
                'total_available' => $totalAvailable,
                'total_unavailable' => $totalUnavailable,
                'total_imported' => $totalImported,
                'total_unimported' => max(0, $totalRemote - $totalImported),
            ],
            'brands' => collect($brandsSet)->map(fn (int $count, string $name): array => ['name' => $name, 'count' => $count])->values()->all(),
            'categories' => $categories,
            'items' => $mergedItems,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  Collection<string, Product>  $localByComposite
     * @param  Collection<string, Product>  $localByProvider
     * @param  array{ids: array<int, bool>, codes: array<string, bool>}  $purchasedLookup
     * @return array<string, mixed>
     */
    private function enrichSnapshotItem(
        array $item,
        Collection $localByComposite,
        Collection $localByProvider,
        array $purchasedLookup,
    ): array {
        $providerCode = (string) ($item['provider_code'] ?? '');
        $serviceType = (string) ($item['service_type'] ?? 'game');
        $key = $this->itemKey($serviceType, $providerCode);
        $local = $localByComposite->get($key) ?? $localByProvider->get(strtoupper($providerCode));
        $brand = (string) ($item['operator_name'] ?? 'Lainnya');
        $category = (string) ($item['category'] ?? 'diamond');
        $available = (bool) ($item['available'] ?? false);
        $costPrice = (int) ($item['cost_price'] ?? 0);
        $localCost = $local ? (int) $local->cost_price : null;

        return [
            'key' => $key,
            'provider_code' => $providerCode,
            'service_type' => $serviceType,
            'operator_id' => (int) ($item['operator_id'] ?? 0),
            'operator_name' => $brand,
            'jenis_name' => (string) ($item['jenis_name'] ?? ''),
            'name' => (string) ($item['name'] ?? ''),
            'category' => $category,
            'region' => (string) ($item['region'] ?? 'ID'),
            'cost_price' => $costPrice,
            'available' => $available,
            'is_popular' => $this->syncService->isPopularOrPurchasedProduct(
                strtoupper($providerCode),
                (string) ($item['name'] ?? ''),
                $brand,
                $category,
                $purchasedLookup,
                $local?->id,
            ),
            'is_imported' => $local !== null,
            'cost_diff' => $localCost !== null ? ($costPrice - $localCost) : 0,
            'status_changed' => $local !== null && ((bool) $local->supplier_active !== $available),
            'local_id' => $local?->id,
            'local_code' => $local?->code,
            'local_name' => $local?->name,
            'has_custom_name' => (bool) ($local?->has_custom_name ?? false),
            'local_cost_price' => $localCost,
            'local_sell_price' => $local ? (int) $local->sell_price : null,
            'has_manual_price' => (bool) ($local?->has_manual_price ?? false),
            'local_is_active' => $local ? (bool) $local->is_active : null,
            'local_disabled_by_admin' => $local ? (bool) $local->disabled_by_admin : null,
            'local_supplier_active' => $local ? (bool) $local->supplier_active : null,
            'local_show_in_bot' => $local ? (bool) $local->show_in_bot : null,
            'local_show_in_web' => $local ? (bool) ($local->show_in_web ?? true) : null,
        ];
    }

    /**
     * Build an exact dry-run plan before running any import/sync operation.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function previewAction(array $options): array
    {
        $snapshot = $this->getCachedSnapshot();
        if ($snapshot === null) {
            return [
                'ok' => false,
                'message' => 'Katalog VIPayment belum diambil. Klik Refresh Katalog VIPayment terlebih dahulu.',
            ];
        }

        $plan = $this->compilePlan($snapshot, $options);

        return [
            'ok' => true,
            'summary' => $plan['summary'],
            ...(! empty($options['web_import_review']) ? $this->importPriceReview($plan['operations']) : []),
            'message' => 'Preview sinkronisasi siap dikonfirmasi.',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     * @return array{pricing: array{cost: int, sell: int, gross_profit: int}, price_preview_token: string}
     */
    private function importPriceReview(array $operations): array
    {
        $cost = 0;
        $sell = 0;
        $rows = [];
        foreach ($operations as $op) {
            $item = $op['item'];
            $cost += (int) $item['cost_price'];
            $sell += $op['new_sell_price'];
            $rows[$this->itemKey($item['service_type'], $item['provider_code'])] = [
                (int) $item['cost_price'], $op['new_sell_price'], (bool) $item['available'],
                $op['new_is_active'], $op['new_show_in_web'], $op['new_show_in_bot'],
            ];
        }
        ksort($rows);

        return [
            'pricing' => ['cost' => $cost, 'sell' => $sell, 'gross_profit' => $sell - $cost],
            'price_preview_token' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Execute one of the 6 Product Manager sync modes safely inside a DB transaction.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function executeAction(array $options): array
    {
        @set_time_limit(120);

        $snapshot = $this->getCachedSnapshot();
        if ($snapshot === null) {
            return [
                'ok' => false,
                'message' => 'Katalog VIPayment belum diambil. Klik Refresh Katalog VIPayment terlebih dahulu.',
            ];
        }

        $plan = $this->compilePlan($snapshot, $options);
        $operations = $plan['operations'];
        if (! empty($options['web_import_review']) && isset($options['price_preview_token'])
            && $this->importPriceReview($operations)['price_preview_token'] !== $options['price_preview_token']) {
            return ['ok' => false, 'message' => 'Modal, harga, atau ketersediaan produk berubah. Periksa pratinjau lagi.'];
        }

        $persistMarkup = (bool) ($options['persist_markup'] ?? false);
        $mode = (string) ($options['mode'] ?? self::MODE_IMPORT_SELECTED);

        $added = 0;
        $updated = 0;
        $priceChanged = 0;
        $skipped = (int) $plan['summary']['skipped'];
        $failed = 0;
        $failures = [];

        DB::transaction(function () use ($operations, $persistMarkup, $options, &$added, &$updated, &$priceChanged, &$skipped, &$failed, &$failures): void {
            $existingByCode = Product::query()->get()->keyBy(
                fn (Product $p): string => strtoupper($p->code)
            );
            $sortOrder = (int) Product::query()->max('sort_order');

            foreach ($operations as $op) {
                try {
                    if ($op['type'] === 'create') {
                        $item = $op['item'];
                        $providerKey = strtoupper((string) $item['provider_code']);
                        $code = $this->syncService->uniqueProductCode($providerKey, $existingByCode);
                        $sortOrder++;

                        $created = Product::query()->create([
                            'code' => $code,
                            'provider_code' => $item['provider_code'],
                            'service_type' => $item['service_type'],
                            'operator_id' => $item['operator_id'] ?: null,
                            'operator_name' => $item['operator_name'] ?: 'Mobile Legends',
                            'jenis_id' => null,
                            'jenis_name' => $item['jenis_name'] !== '' ? $item['jenis_name'] : null,
                            'name' => $item['name'],
                            'has_custom_name' => false,
                            'category' => $item['category'],
                            'region' => $item['region'],
                            'cost_price' => $item['cost_price'],
                            'sell_price' => $op['new_sell_price'],
                            'has_manual_price' => (bool) $op['set_manual_price'],
                            ...($persistMarkup && ! $op['set_manual_price'] ? [
                                'markup_percent' => $options['margin_value'],
                                'markup_rounding' => $options['rounding_mode'] ?? 'ceil_100',
                            ] : []),
                            'is_active' => (bool) $op['new_is_active'],
                            'disabled_by_admin' => (bool) $op['new_disabled_by_admin'],
                            'supplier_active' => (bool) $item['available'],
                            'show_in_bot' => (bool) $op['new_show_in_bot'],
                            'show_in_web' => (bool) $op['new_show_in_web'],
                            'sort_order' => $sortOrder,
                        ]);

                        $existingByCode->put(strtoupper($code), $created);
                        $added++;
                        if ($op['new_sell_price'] > 0) {
                            $priceChanged++;
                        }

                        continue;
                    }

                    /** @var Product|null $product */
                    $product = Product::query()->lockForUpdate()->find($op['local_id']);
                    if (! $product) {
                        $skipped++;

                        continue;
                    }

                    $changes = $op['changes'];
                    if ($changes === []) {
                        $skipped++;

                        continue;
                    }

                    $hadPriceChange = array_key_exists('sell_price', $changes)
                        && (int) $changes['sell_price'] !== (int) $product->sell_price;

                    $product->update($changes);
                    $updated++;
                    if ($hadPriceChange) {
                        $priceChanged++;
                    }
                } catch (\Throwable $e) {
                    $failed++;
                    $failures[] = [
                        'code' => $op['item']['provider_code'] ?? '-',
                        'name' => $op['item']['name'] ?? '-',
                        'reason' => $e->getMessage(),
                    ];
                }
            }
        });

        Cache::forget('vipayment_balance');

        $report = [
            'ok' => true,
            'mode' => $mode,
            'added' => $added,
            'updated' => $updated,
            'price_changed' => $priceChanged,
            'skipped' => $skipped,
            'failed' => $failed,
            'failures' => $failures,
            'message' => sprintf(
                'Sinkronisasi selesai: %d ditambahkan, %d diperbarui, %d perubahan harga, %d dilewati, %d gagal.',
                $added,
                $updated,
                $priceChanged,
                $skipped,
                $failed,
            ),
        ];

        ActivityLog::record(
            'product.manager_sync',
            $report['message'],
            'Product',
            null,
            [
                'mode' => $mode,
                'added' => $added,
                'updated' => $updated,
                'price_changed' => $priceChanged,
                'skipped' => $skipped,
                'failed' => $failed,
                'publication' => $options['publication'] ?? self::PUB_WEB_ONLY,
                'margin_mode' => $options['margin_mode'] ?? 'tiered',
            ],
        );

        return $report;
    }

    /**
     * Compile exact create/update operations and summary counters for any of the 6 modes.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $options
     * @return array{operations: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    private function compilePlan(array $snapshot, array $options): array
    {
        $mode = (string) ($options['mode'] ?? self::MODE_IMPORT_SELECTED);
        $selectedKeys = array_flip(array_map('strval', (array) ($options['selected_keys'] ?? [])));
        $brandFilter = trim((string) ($options['brand'] ?? ''));
        $onlyPopular = (bool) ($options['only_popular'] ?? false);
        $includeNewInBrand = (bool) ($options['include_new'] ?? true);
        $includeUpdatesInBrand = (bool) ($options['include_updates'] ?? true);
        $updateSellPriceInSync = (bool) ($options['update_sell_price'] ?? true);
        $overwriteManualPrice = (bool) ($options['overwrite_manual_price'] ?? false);
        $publication = (string) ($options['publication'] ?? self::PUB_WEB_ONLY);
        $marginMode = (string) ($options['margin_mode'] ?? 'tiered');
        $marginValue = (float) ($options['margin_value'] ?? 0);
        $roundingMode = (string) ($options['rounding_mode'] ?? 'ceil_100');
        $manualPrices = (array) ($options['manual_prices'] ?? []);

        $localProducts = Product::query()->get();
        $localByComposite = $localProducts->keyBy(
            fn (Product $p): string => $this->itemKey($p->service_type ?: 'game', $p->provider_code)
        );
        $localByProvider = $localProducts->keyBy(
            fn (Product $p): string => strtoupper(trim((string) $p->provider_code))
        );
        $purchasedLookup = $this->syncService->purchasedProductLookup();

        $operations = [];
        $toCreate = 0;
        $toUpdate = 0;
        $priceChanges = 0;
        $skipped = 0;
        $protectedManualPrices = 0;
        $lossWarnings = 0;

        foreach ((array) ($snapshot['items'] ?? []) as $item) {
            $key = $this->itemKey((string) ($item['service_type'] ?? 'game'), (string) ($item['provider_code'] ?? ''));
            $local = $localByComposite->get($key) ?? $localByProvider->get(strtoupper((string) ($item['provider_code'] ?? '')));

            if (! $this->matchesModeTarget($mode, $item, $key, $local, $selectedKeys, $brandFilter, $onlyPopular, $purchasedLookup)) {
                continue;
            }

            if ($local === null) {
                $canCreate = $mode === self::MODE_IMPORT_SELECTED
                    || ($mode === self::MODE_SYNC_BRAND && $includeNewInBrand);

                if (! $canCreate) {
                    $skipped++;

                    continue;
                }

                $op = $this->planCreateOperation($item, $key, $publication, $marginMode, $marginValue, $roundingMode, $manualPrices);
                $operations[] = $op;
                $toCreate++;
                $priceChanges++;
                if ($op['new_sell_price'] <= (int) $item['cost_price']) {
                    $lossWarnings++;
                }

                continue;
            }

            $canUpdate = $mode !== self::MODE_IMPORT_SELECTED
                && ($mode !== self::MODE_SYNC_BRAND || $includeUpdatesInBrand);

            if (! $canUpdate) {
                $skipped++;

                continue;
            }

            $op = $this->planUpdateOperation(
                $item,
                $key,
                $local,
                $mode,
                $updateSellPriceInSync,
                $overwriteManualPrice,
                $marginMode,
                $marginValue,
                $roundingMode,
                $manualPrices,
            );

            if ($op['protected_manual']) {
                $protectedManualPrices++;
            }

            if ($op['changes'] === []) {
                $skipped++;

                continue;
            }

            $operations[] = $op;
            $toUpdate++;
            if (array_key_exists('sell_price', $op['changes'])) {
                $priceChanges++;
                if ((int) $op['changes']['sell_price'] <= (int) ($op['changes']['cost_price'] ?? $local->cost_price)) {
                    $lossWarnings++;
                }
            }
        }

        return [
            'operations' => $operations,
            'summary' => [
                'mode' => $mode,
                'to_create' => $toCreate,
                'to_update' => $toUpdate,
                'price_changes' => $priceChanges,
                'skipped' => $skipped,
                'protected_manual_prices' => $protectedManualPrices,
                'loss_warnings' => $lossWarnings,
                'publication' => $publication,
                'publication_label' => $this->publicationLabel($publication),
                'margin_mode' => $marginMode,
                'rounding_mode' => $roundingMode,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, int>  $selectedKeys
     * @param  array{ids: array<int, bool>, codes: array<string, bool>}  $purchasedLookup
     */
    private function matchesModeTarget(
        string $mode,
        array $item,
        string $key,
        ?Product $local,
        array $selectedKeys,
        string $brandFilter,
        bool $onlyPopular,
        array $purchasedLookup,
    ): bool {
        if ($onlyPopular) {
            $isPop = $this->syncService->isPopularOrPurchasedProduct(
                strtoupper((string) ($item['provider_code'] ?? '')),
                (string) ($item['name'] ?? ''),
                (string) ($item['operator_name'] ?? ''),
                (string) ($item['category'] ?? ''),
                $purchasedLookup,
                $local?->id,
            );
            if (! $isPop) {
                return false;
            }
        }

        return match ($mode) {
            self::MODE_IMPORT_SELECTED => isset($selectedKeys[$key]),
            self::MODE_SYNC_BRAND => $brandFilter !== ''
                && mb_strtolower((string) ($item['operator_name'] ?? '')) === mb_strtolower($brandFilter)
                && ($selectedKeys === [] || isset($selectedKeys[$key])),
            self::MODE_SYNC_ALL_EXISTING => $local !== null,
            self::MODE_UPDATE_COST, self::MODE_UPDATE_SELL_PRICE, self::MODE_UPDATE_AVAILABILITY => $local !== null
                && ($selectedKeys === [] || isset($selectedKeys[$key])),
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $manualPrices
     * @return array<string, mixed>
     */
    private function planCreateOperation(
        array $item,
        string $key,
        string $publication,
        string $marginMode,
        float $marginValue,
        string $roundingMode,
        array $manualPrices,
    ): array {
        $cost = (int) ($item['cost_price'] ?? 0);
        $available = (bool) ($item['available'] ?? false);
        [$sellPrice, $isManual] = $this->resolveSellPriceForOption(
            $cost,
            $key,
            $marginMode,
            $marginValue,
            $roundingMode,
            $manualPrices,
        );
        $pubFlags = $this->resolvePublicationFlags($publication, $available);

        return [
            'type' => 'create',
            'item' => $item,
            'new_sell_price' => $sellPrice,
            'set_manual_price' => $isManual,
            'new_is_active' => $pubFlags['is_active'],
            'new_disabled_by_admin' => $pubFlags['disabled_by_admin'],
            'new_show_in_web' => $pubFlags['show_in_web'],
            'new_show_in_bot' => $pubFlags['show_in_bot'],
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $manualPrices
     * @return array<string, mixed>
     */
    private function planUpdateOperation(
        array $item,
        string $key,
        Product $local,
        string $mode,
        bool $updateSellPriceInSync,
        bool $overwriteManualPrice,
        string $marginMode,
        float $marginValue,
        string $roundingMode,
        array $manualPrices,
    ): array {
        $cost = (int) ($item['cost_price'] ?? 0);
        $available = (bool) ($item['available'] ?? false);
        $changes = [];
        $protectedManual = false;

        $shouldUpdateCost = in_array($mode, [self::MODE_UPDATE_COST, self::MODE_SYNC_BRAND, self::MODE_SYNC_ALL_EXISTING], true);
        if ($shouldUpdateCost && $cost !== (int) $local->cost_price) {
            $changes['cost_price'] = $cost;
        }

        $shouldUpdateStatus = in_array($mode, [self::MODE_UPDATE_AVAILABILITY, self::MODE_SYNC_BRAND, self::MODE_SYNC_ALL_EXISTING], true);
        if ($shouldUpdateStatus) {
            if ((bool) $local->supplier_active !== $available) {
                $changes['supplier_active'] = $available;
            }
            $nextActive = $local->disabled_by_admin ? false : $available;
            if ((bool) $local->is_active !== $nextActive) {
                $changes['is_active'] = $nextActive;
            }
        }

        $shouldUpdateSell = $mode === self::MODE_UPDATE_SELL_PRICE
            || ($updateSellPriceInSync && in_array($mode, [self::MODE_SYNC_BRAND, self::MODE_SYNC_ALL_EXISTING], true));

        $hasExplicitRowManual = isset($manualPrices[$key]) && is_numeric($manualPrices[$key]) && (int) $manualPrices[$key] > 0;
        $storedMarkupPrice = $mode !== self::MODE_UPDATE_SELL_PRICE && ! $hasExplicitRowManual
            ? $local->priceFromStoredMarkup($cost)
            : null;
        if ($storedMarkupPrice !== null) {
            if (isset($changes['cost_price']) && $storedMarkupPrice !== (int) $local->sell_price) {
                $changes['sell_price'] = $storedMarkupPrice;
            }
        } elseif ($shouldUpdateSell) {
            if ($local->has_manual_price && ! $overwriteManualPrice && ! $hasExplicitRowManual) {
                $protectedManual = true;
            } else {
                [$newSell, $isManual] = $this->resolveSellPriceForOption(
                    $cost,
                    $key,
                    $marginMode,
                    $marginValue,
                    $roundingMode,
                    $manualPrices,
                    (int) $local->sell_price,
                );
                if ($newSell !== (int) $local->sell_price) {
                    $changes['sell_price'] = $newSell;
                }
                if ($local->markup_percent !== null) {
                    $changes['markup_percent'] = null;
                    $changes['markup_rounding'] = null;
                }
                if ($isManual && ! $local->has_manual_price) {
                    $changes['has_manual_price'] = true;
                } elseif (! $isManual && $overwriteManualPrice && $local->has_manual_price) {
                    $changes['has_manual_price'] = false;
                }
            }
        }

        return [
            'type' => 'update',
            'local_id' => $local->id,
            'item' => $item,
            'changes' => $changes,
            'protected_manual' => $protectedManual,
        ];
    }

    /**
     * @return array{is_active: bool, disabled_by_admin: bool, show_in_web: bool, show_in_bot: bool}
     */
    private function resolvePublicationFlags(string $publication, bool $available): array
    {
        return match ($publication) {
            self::PUB_BOT_ONLY => [
                'is_active' => $available,
                'disabled_by_admin' => false,
                'show_in_web' => false,
                'show_in_bot' => true,
            ],
            self::PUB_WEB_AND_BOT => [
                'is_active' => $available,
                'disabled_by_admin' => false,
                'show_in_web' => true,
                'show_in_bot' => true,
            ],
            self::PUB_DRAFT => [
                'is_active' => false,
                'disabled_by_admin' => true,
                'show_in_web' => false,
                'show_in_bot' => false,
            ],
            default => [
                'is_active' => $available,
                'disabled_by_admin' => false,
                'show_in_web' => true,
                'show_in_bot' => false,
            ],
        };
    }

    private function publicationLabel(string $publication): string
    {
        return match ($publication) {
            self::PUB_BOT_ONLY => 'Bot WhatsApp Saja',
            self::PUB_WEB_AND_BOT => 'Web & Bot WhatsApp',
            self::PUB_DRAFT => 'Draft / Nonaktif',
            default => 'Web Saja',
        };
    }

    /**
     * @param  array<string, mixed>  $manualPrices
     * @return array{0: int, 1: bool}
     */
    private function resolveSellPriceForOption(
        int $costPrice,
        string $key,
        string $marginMode,
        float $marginValue,
        string $roundingMode,
        array $manualPrices,
        ?int $fallbackExistingSell = null,
    ): array {
        if (isset($manualPrices[$key]) && is_numeric($manualPrices[$key]) && (int) $manualPrices[$key] > 0) {
            return [(int) $manualPrices[$key], true];
        }

        if ($marginMode === 'manual') {
            return [$fallbackExistingSell ?? Product::calculatePriceWithRule($costPrice, 'tiered', 0, $roundingMode), true];
        }

        return [Product::calculatePriceWithRule($costPrice, $marginMode, $marginValue, $roundingMode), false];
    }

    private function itemKey(string $serviceType, string $providerCode): string
    {
        return strtolower(trim($serviceType)).':'.strtoupper(trim($providerCode));
    }
}
