<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VipaymentService
{
    public function hasCachedNickname(string $userId, string $zoneId): bool
    {
        return Cache::has($this->nicknameCacheKey($userId, $zoneId));
    }

    /**
     * Validate Mobile Legends User ID, Zone ID, nickname, and region (country).
     *
     * @return array{valid: bool, region_allowed: bool, nickname: ?string, country: ?string, message: ?string}
     */
    public function checkNickname(string $userId, string $zoneId, bool $allowPaidFallback = true): array
    {
        $userId = trim($userId);
        $zoneId = trim($zoneId);

        if (! config('services.vipayment.check_nickname', true)) {
            return [
                'valid' => true,
                'region_allowed' => true,
                'nickname' => null,
                'country' => null,
                'message' => null,
            ];
        }

        $cached = Cache::get($this->nicknameCacheKey($userId, $zoneId));
        if (is_array($cached)) {
            return $cached;
        }

        if (config('services.vipayment.use_region_api', false) && $this->hasCredentials()) {
            $vipRegion = $this->getNickname('mobile-legends-region', $userId, $zoneId);
            if ($vipRegion['ok'] && ! empty($vipRegion['nickname'])) {
                $country = $vipRegion['country'] ?? null;
                $result = [
                    'valid' => true,
                    'region_allowed' => $this->isRegionAllowed($country),
                    'nickname' => $vipRegion['nickname'],
                    'country' => $country,
                    'message' => null,
                ];
                $this->cacheNicknameResult($userId, $zoneId, $result);

                return $result;
            }

            if ($vipRegion['ok'] === false && $this->looksLikeInvalidAccountMessage((string) ($vipRegion['message'] ?? ''))) {
                $result = [
                    'valid' => false,
                    'region_allowed' => false,
                    'nickname' => null,
                    'country' => null,
                    'message' => $vipRegion['message'] ?: 'User ID atau Server ID tidak ditemukan.',
                ];
                $this->cacheNicknameResult($userId, $zoneId, $result);

                return $result;
            }
        }

        if (config('services.vipayment.check_region', true)) {
            $regionCheck = $this->checkRegion($userId, $zoneId);

            if ($regionCheck['ok'] && $regionCheck['valid']) {
                $country = $regionCheck['country'];
                $result = [
                    'valid' => true,
                    'region_allowed' => $this->isRegionAllowed($country),
                    'nickname' => $regionCheck['nickname'],
                    'country' => $country,
                    'message' => null,
                ];
                $this->cacheNicknameResult($userId, $zoneId, $result);

                return $result;
            }

            if ($regionCheck['ok'] && ! $regionCheck['valid']) {
                $result = [
                    'valid' => false,
                    'region_allowed' => false,
                    'nickname' => null,
                    'country' => null,
                    'message' => 'User ID atau Server ID tidak ditemukan.',
                ];
                $this->cacheNicknameResult($userId, $zoneId, $result);

                return $result;
            }

            if (! $allowPaidFallback) {
                return [
                    'valid' => true,
                    'region_allowed' => true,
                    'nickname' => null,
                    'country' => null,
                    'message' => null,
                ];
            }
        }

        if (! $this->hasCredentials()) {
            return [
                'valid' => true,
                'region_allowed' => true,
                'nickname' => null,
                'country' => null,
                'message' => null,
            ];
        }

        $nickRes = $this->getNickname('mobile-legends', $userId, $zoneId);

        if ($nickRes['ok'] && ! empty($nickRes['nickname'])) {
            $result = [
                'valid' => true,
                'region_allowed' => true,
                'nickname' => $nickRes['nickname'],
                'country' => null,
                'message' => null,
            ];
            $this->cacheNicknameResult($userId, $zoneId, $result);

            return $result;
        }

        if (! $nickRes['ok'] && $this->looksLikeInvalidAccountMessage((string) ($nickRes['message'] ?? ''))) {
            $result = [
                'valid' => false,
                'region_allowed' => false,
                'nickname' => null,
                'country' => null,
                'message' => $nickRes['message'] ?: 'User ID atau Server ID tidak ditemukan.',
            ];
            $this->cacheNicknameResult($userId, $zoneId, $result);

            return $result;
        }

        return [
            'valid' => true,
            'region_allowed' => true,
            'nickname' => null,
            'country' => null,
            'message' => $nickRes['message'] ?? null,
        ];
    }

    /**
     * Check game account nickname via VIPayment POST /game-feature (type=get-nickname).
     *
     * @return array{ok: bool, nickname: ?string, country: ?string, message: ?string}
     */
    public function getNickname(string $gameCode, string $target, ?string $additionalTarget = null): array
    {
        if (! $this->hasCredentials()) {
            return ['ok' => false, 'nickname' => null, 'country' => null, 'message' => 'Kredensial VIPayment belum dikonfigurasi.'];
        }

        $params = [
            'key' => $this->apiKey(),
            'sign' => $this->makeSignature(),
            'type' => 'get-nickname',
            'code' => trim($gameCode),
            'target' => trim($target),
        ];

        if ($additionalTarget !== null && trim($additionalTarget) !== '' && trim($additionalTarget) !== '-') {
            $params['additional_target'] = trim($additionalTarget);
        }

        $response = $this->post('game-feature', $params, 12);

        if (! ($response['ok'] ?? false)) {
            return [
                'ok' => false,
                'nickname' => null,
                'country' => null,
                'message' => $response['message'] ?? 'Gagal cek nickname.',
            ];
        }

        $json = $response['json'];
        $rawNick = $json['data'] ?? null;
        $nickname = is_string($rawNick) ? trim($rawNick) : '';

        $country = null;
        if (is_array($json['country'] ?? null)) {
            $country = trim((string) ($json['country']['name'] ?? $json['country']['code'] ?? '')) ?: null;
        }

        return [
            'ok' => $nickname !== '',
            'nickname' => $nickname !== '' ? $nickname : null,
            'country' => $country,
            'message' => $json['message'] ?? null,
        ];
    }

    private function looksLikeInvalidAccountMessage(string $message): bool
    {
        $lower = mb_strtolower($message);

        return str_contains($lower, 'tidak ditemukan')
            || str_contains($lower, 'not found')
            || str_contains($lower, 'salah')
            || str_contains($lower, 'invalid')
            || str_contains($lower, 'wrong');
    }

    private function nicknameCacheKey(string $userId, string $zoneId): string
    {
        return 'mlbb_nickname_lookup:'.trim($userId).':'.trim($zoneId);
    }

    /**
     * @param  array{valid: bool, region_allowed: bool, nickname: ?string, country: ?string, message: ?string}  $result
     */
    private function cacheNicknameResult(string $userId, string $zoneId, array $result): void
    {
        $ttlMinutes = (int) config('services.vipayment.nickname_cache_minutes', 60);

        if ($ttlMinutes <= 0) {
            return;
        }

        Cache::put($this->nicknameCacheKey($userId, $zoneId), $result, now()->addMinutes($ttlMinutes));
    }

    /**
     * Check Mobile Legends account nickname and country via configured region checker API.
     *
     * @return array{ok: bool, valid: bool, nickname: ?string, country: ?string}
     */
    public function checkRegion(string $userId, string $zoneId): array
    {
        $url = trim((string) config('services.vipayment.region_checker_url', 'https://api.isan.eu.org/nickname/ml'));

        if ($url === '') {
            return ['ok' => false, 'valid' => false, 'nickname' => null, 'country' => null];
        }

        try {
            $response = Http::acceptJson()
                ->timeout(6)
                ->get($url, [
                    'id' => $userId,
                    'server' => $zoneId,
                ]);

            if (! $response->successful()) {
                return ['ok' => false, 'valid' => false, 'nickname' => null, 'country' => null];
            }

            $json = $response->json();

            if (! is_array($json) || ! array_key_exists('success', $json)) {
                return ['ok' => false, 'valid' => false, 'nickname' => null, 'country' => null];
            }

            if ($json['success'] !== true) {
                return ['ok' => true, 'valid' => false, 'nickname' => null, 'country' => null];
            }

            $nickname = trim((string) ($json['name'] ?? ''));
            $country = trim((string) ($json['country'] ?? ''));

            return [
                'ok' => true,
                'valid' => $nickname !== '',
                'nickname' => $nickname !== '' ? $nickname : null,
                'country' => $country !== '' ? $country : null,
            ];
        } catch (\Throwable) {
            return ['ok' => false, 'valid' => false, 'nickname' => null, 'country' => null];
        }
    }

    public function isRegionAllowed(?string $country): bool
    {
        if ($country === null || trim($country) === '') {
            return true;
        }

        $allowed = array_map(
            fn (string $region): string => mb_strtolower(trim($region)),
            (array) config('services.vipayment.allowed_regions', ['Indonesia'])
        );

        if ($allowed === []) {
            return true;
        }

        return in_array(mb_strtolower(trim($country)), $allowed, true);
    }

    /**
     * Submit topup order to VIPayment via POST /game-feature or /prepaid.
     *
     * @return array{ok: bool, pending?: bool, trx_id?: ?string, status?: string, price?: int, sn?: ?string, message?: ?string, data: array<string, mixed>}
     */
    public function createOrder(Transaction $transaction): array
    {
        return $this->createOrderForRef($transaction, $transaction->effectiveSupplierRefId());
    }

    /**
     * Submit a single unit topup order to VIPayment.
     *
     * @return array{ok: bool, pending?: bool, trx_id?: ?string, status?: string, price?: int, sn?: ?string, message?: ?string, data: array<string, mixed>}
     */
    public function createOrderForRef(Transaction $transaction, string $refId): array
    {
        if (! $this->hasCredentials()) {
            return [
                'ok' => false,
                'message' => 'Kredensial VIPayment (VIPAYMENT_API_ID & VIPAYMENT_API_KEY) belum dikonfigurasi.',
                'data' => [],
            ];
        }

        $serviceType = $transaction->product?->service_type ?: 'game';
        $serviceCode = $transaction->product?->provider_code ?? $transaction->product_code;

        if ($serviceType === 'prepaid') {
            return $this->orderPrepaid((string) $serviceCode, (string) $transaction->game_id, (int) $transaction->cost_price);
        }

        return $this->orderGame(
            (string) $serviceCode,
            (string) $transaction->game_id,
            $transaction->server_id,
            (int) $transaction->cost_price,
        );
    }

    /**
     * Order game/streaming service via POST /game-feature (type=order).
     *
     * @return array{ok: bool, pending?: bool, trx_id?: ?string, status?: string, price?: int, sn?: ?string, message?: ?string, data: array<string, mixed>}
     */
    public function orderGame(string $serviceCode, string $dataNo, ?string $dataZone = null, int $fallbackCostPrice = 0): array
    {
        $params = [
            'key' => $this->apiKey(),
            'sign' => $this->makeSignature(),
            'type' => 'order',
            'service' => trim($serviceCode),
            'data_no' => trim($dataNo),
        ];

        $cleanZone = trim((string) $dataZone);
        if ($cleanZone !== '' && $cleanZone !== '-') {
            $params['data_zone'] = $cleanZone;
        }

        return $this->executeOrder('game-feature', $params, $fallbackCostPrice);
    }

    /**
     * Order prepaid service via POST /prepaid (type=order).
     *
     * @return array{ok: bool, pending?: bool, trx_id?: ?string, status?: string, price?: int, sn?: ?string, message?: ?string, data: array<string, mixed>}
     */
    public function orderPrepaid(string $serviceCode, string $dataNo, int $fallbackCostPrice = 0): array
    {
        $params = [
            'key' => $this->apiKey(),
            'sign' => $this->makeSignature(),
            'type' => 'order',
            'service' => trim($serviceCode),
            'data_no' => trim($dataNo),
        ];

        return $this->executeOrder('prepaid', $params, $fallbackCostPrice);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{ok: bool, pending?: bool, trx_id?: ?string, status?: string, price?: int, sn?: ?string, message?: ?string, data: array<string, mixed>}
     */
    private function executeOrder(string $endpoint, array $params, int $fallbackCostPrice): array
    {
        $response = $this->post($endpoint, $params, 20);

        if (! empty($response['transient_error'])) {
            return [
                'ok' => true,
                'pending' => true,
                'trx_id' => null,
                'status' => 'PROCESSING',
                'price' => $fallbackCostPrice,
                'sn' => null,
                'message' => $response['message'] ?? 'Timeout/HTTP error — menunggu verifikasi status VIPayment',
                'data' => $response['json'] ?? [],
            ];
        }

        $json = $response['json'] ?? [];

        if (! ($response['ok'] ?? false)) {
            return [
                'ok' => false,
                'trx_id' => data_get($json, 'data.trxid'),
                'message' => $response['message'] ?? 'Order ke VIPayment gagal.',
                'data' => $json,
            ];
        }

        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $rawStatus = strtolower((string) ($data['status'] ?? 'waiting'));
        $note = trim((string) ($data['note'] ?? ''));

        if ($rawStatus === 'error') {
            return [
                'ok' => false,
                'trx_id' => $data['trxid'] ?? null,
                'message' => $note !== '' ? $note : ($json['message'] ?? 'Transaksi gagal di VIPayment.'),
                'data' => $json,
            ];
        }

        return [
            'ok' => true,
            'trx_id' => $data['trxid'] ?? null,
            'status' => $rawStatus === 'success' ? 'SUCCESS' : 'PROCESSING',
            'price' => (int) ($data['price'] ?? $fallbackCostPrice),
            'sn' => $note !== '' ? $note : null,
            'message' => $json['message'] ?? null,
            'data' => $json,
        ];
    }

    /**
     * Check order status at VIPayment via POST /game-feature or /prepaid (type=status).
     *
     * @return array{ok: bool, status?: string, trx_id?: ?string, sn?: ?string, price?: int, message?: ?string, data: array<string, mixed>}
     */
    public function checkStatus(string $trxId, string $serviceType = 'game'): array
    {
        if (! $this->hasCredentials()) {
            return [
                'ok' => false,
                'message' => 'Kredensial VIPayment belum dikonfigurasi.',
                'data' => [],
            ];
        }

        $endpoint = $serviceType === 'prepaid' ? 'prepaid' : 'game-feature';
        $response = $this->post($endpoint, [
            'key' => $this->apiKey(),
            'sign' => $this->makeSignature(),
            'type' => 'status',
            'trxid' => trim($trxId),
        ], 15);

        $json = $response['json'] ?? [];

        if (! ($response['ok'] ?? false)) {
            return [
                'ok' => false,
                'message' => $response['message'] ?? 'Gagal cek status VIPayment.',
                'data' => $json,
            ];
        }

        $rawData = $json['data'] ?? [];
        $item = null;

        if (is_array($rawData)) {
            if (array_key_exists('trxid', $rawData)) {
                $item = $rawData;
            } else {
                foreach ($rawData as $row) {
                    if (is_array($row) && (string) ($row['trxid'] ?? '') === trim($trxId)) {
                        $item = $row;
                        break;
                    }
                }
                if ($item === null && isset($rawData[0]) && is_array($rawData[0])) {
                    $item = $rawData[0];
                }
            }
        }

        if (! is_array($item)) {
            return [
                'ok' => false,
                'message' => 'Data transaksi tidak ditemukan di respons VIPayment.',
                'data' => $json,
            ];
        }

        $note = trim((string) ($item['note'] ?? ''));

        return [
            'ok' => true,
            'status' => strtolower((string) ($item['status'] ?? 'waiting')),
            'trx_id' => $item['trxid'] ?? $trxId,
            'sn' => $note !== '' ? $note : null,
            'price' => (int) ($item['price'] ?? 0),
            'message' => $json['message'] ?? null,
            'data' => $json,
        ];
    }

    /**
     * Get cached VIPayment profile & balance, optionally bypassing cache.
     *
     * @return array{ok: bool, balance: int, name?: ?string, username?: ?string, level?: ?string, point?: int, message?: ?string}
     */
    public function getCachedBalance(bool $forceRefresh = false): array
    {
        if (! $this->hasCredentials()) {
            return [
                'ok' => false,
                'balance' => 0,
                'message' => 'Kredensial VIPayment belum dikonfigurasi.',
            ];
        }

        if ($forceRefresh) {
            Cache::forget('vipayment_balance');
        }

        return Cache::remember('vipayment_balance', now()->addSeconds(60), fn (): array => $this->profile());
    }

    /**
     * Fetch VIPayment account profile & balance via POST /profile.
     *
     * @return array{ok: bool, balance: int, name?: ?string, username?: ?string, level?: ?string, point?: int, message?: ?string}
     */
    public function profile(): array
    {
        if (! $this->hasCredentials()) {
            return [
                'ok' => false,
                'balance' => 0,
                'message' => 'Kredensial VIPayment belum dikonfigurasi.',
            ];
        }

        $response = $this->post('profile', [
            'key' => $this->apiKey(),
            'sign' => $this->makeSignature(),
        ], 8);

        $json = $response['json'] ?? [];

        if (! ($response['ok'] ?? false)) {
            return [
                'ok' => false,
                'balance' => 0,
                'message' => $response['message'] ?? 'Gagal memuat profil VIPayment.',
            ];
        }

        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $level = trim((string) ($data['level'] ?? ''));

        if ($level !== '') {
            Cache::put('vipayment_account_level', strtolower($level), now()->addMinutes(30));
        }

        return [
            'ok' => true,
            'balance' => (int) ($data['balance'] ?? 0),
            'name' => $data['full_name'] ?? null,
            'username' => $data['username'] ?? null,
            'level' => $level !== '' ? $level : null,
            'point' => (int) ($data['point'] ?? 0),
            'message' => $json['message'] ?? null,
        ];
    }

    /**
     * Resolve active VIPayment pricing tier ('basic', 'premium', 'special').
     */
    public function resolvePriceTier(): string
    {
        $configured = strtolower(trim((string) config('services.vipayment.price_tier', 'auto')));

        if (in_array($configured, ['basic', 'premium', 'special'], true)) {
            return $configured;
        }

        $cachedLevel = Cache::get('vipayment_account_level');
        if (is_string($cachedLevel) && in_array($cachedLevel, ['basic', 'premium', 'special'], true)) {
            return $cachedLevel;
        }

        if ($this->hasCredentials()) {
            $profile = $this->profile();
            $level = strtolower((string) ($profile['level'] ?? ''));
            if (in_array($level, ['basic', 'premium', 'special'], true)) {
                return $level;
            }
        }

        return 'basic';
    }

    /**
     * Check live product availability from VIPayment.
     * Returns null when credentials are missing or the remote check is unavailable.
     */
    public function isProductAvailableLive(string $providerCode, string $serviceType = 'game'): ?bool
    {
        $code = strtoupper(trim($providerCode));

        if ($code === '' || ! $this->hasCredentials()) {
            return null;
        }

        $map = Cache::get('vipayment_live_status_map');
        if (is_array($map) && array_key_exists($code, $map)) {
            return (bool) $map[$code];
        }

        if ($serviceType === 'game') {
            $stock = $this->serviceStock(trim($providerCode));
            if ($stock['ok']) {
                return $stock['available'];
            }
        }

        $catalog = $serviceType === 'prepaid'
            ? $this->servicePrepaid(timeoutSeconds: 12)
            : $this->serviceGame(timeoutSeconds: 12);

        if (! ($catalog['ok'] ?? false)) {
            return null;
        }

        $fetchedMap = is_array($map) ? $map : [];
        foreach ((array) ($catalog['data'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $sku = strtoupper(trim((string) ($item['code'] ?? '')));
            if ($sku === '') {
                continue;
            }
            $fetchedMap[$sku] = strtolower((string) ($item['status'] ?? '')) === 'available';
        }

        if ($fetchedMap !== []) {
            Cache::put('vipayment_live_status_map', $fetchedMap, now()->addSeconds(90));
        }

        if (! array_key_exists($code, $fetchedMap)) {
            return null;
        }

        return (bool) $fetchedMap[$code];
    }

    /**
     * Check single game service stock & status via POST /game-feature (type=service-stock).
     *
     * @return array{ok: bool, available: ?bool, stock: ?int, message: ?string}
     */
    public function serviceStock(string $serviceCode): array
    {
        if (! $this->hasCredentials()) {
            return ['ok' => false, 'available' => null, 'stock' => null, 'message' => null];
        }

        $response = $this->post('game-feature', [
            'key' => $this->apiKey(),
            'sign' => $this->makeSignature(),
            'type' => 'service-stock',
            'service' => trim($serviceCode),
        ], 8);

        if (! ($response['ok'] ?? false)) {
            return ['ok' => false, 'available' => null, 'stock' => null, 'message' => $response['message'] ?? null];
        }

        $data = is_array($response['json']['data'] ?? null) ? $response['json']['data'] : [];
        $status = strtolower((string) ($data['status'] ?? ''));

        if ($status === '') {
            return ['ok' => false, 'available' => null, 'stock' => null, 'message' => null];
        }

        return [
            'ok' => true,
            'available' => $status === 'available',
            'stock' => isset($data['stock']) ? (int) $data['stock'] : null,
            'message' => $response['json']['message'] ?? null,
        ];
    }

    /**
     * Fetch Game & Streaming catalog via POST /game-feature (type=services).
     *
     * @return array{ok: bool, data: array<int, array<string, mixed>>, message?: ?string}
     */
    public function serviceGame(?string $filterGame = null, ?string $filterStatus = null, int $timeoutSeconds = 60): array
    {
        if (! $this->hasCredentials()) {
            return [
                'ok' => false,
                'data' => [],
                'message' => 'Kredensial VIPayment belum dikonfigurasi.',
            ];
        }

        $params = [
            'key' => $this->apiKey(),
            'sign' => $this->makeSignature(),
            'type' => 'services',
        ];

        if ($filterGame !== null && trim($filterGame) !== '') {
            $params['filter_game'] = trim($filterGame);
        }

        if ($filterStatus !== null && trim($filterStatus) !== '') {
            $params['filter_status'] = trim($filterStatus);
        }

        $response = $this->post('game-feature', $params, $timeoutSeconds);
        $json = $response['json'] ?? [];

        return [
            'ok' => (bool) ($response['ok'] ?? false),
            'data' => is_array($json['data'] ?? null) ? $json['data'] : [],
            'message' => $response['message'] ?? null,
        ];
    }

    /**
     * Fetch Prepaid catalog via POST /prepaid (type=services).
     *
     * @return array{ok: bool, data: array<int, array<string, mixed>>, message?: ?string}
     */
    public function servicePrepaid(?string $filterType = null, ?string $filterValue = null, int $timeoutSeconds = 60): array
    {
        if (! $this->hasCredentials()) {
            return [
                'ok' => false,
                'data' => [],
                'message' => 'Kredensial VIPayment belum dikonfigurasi.',
            ];
        }

        $params = [
            'key' => $this->apiKey(),
            'sign' => $this->makeSignature(),
            'type' => 'services',
        ];

        if ($filterType !== null && trim($filterType) !== '') {
            $params['filter_type'] = trim($filterType);
        }

        if ($filterValue !== null && trim($filterValue) !== '') {
            $params['filter_value'] = trim($filterValue);
        }

        $response = $this->post('prepaid', $params, $timeoutSeconds);
        $json = $response['json'] ?? [];

        return [
            'ok' => (bool) ($response['ok'] ?? false),
            'data' => is_array($json['data'] ?? null) ? $json['data'] : [],
            'message' => $response['message'] ?? null,
        ];
    }

    /**
     * Verify incoming VIPayment webhook X-Client-Signature header and optional IP whitelist.
     */
    public function verifyCallbackSignature(?string $headerSignature = null, ?string $ipAddress = null): bool
    {
        $allowedIps = (array) config('services.vipayment.webhook_allowed_ips', []);
        if ($allowedIps !== [] && $ipAddress !== null && $ipAddress !== '') {
            if (! in_array($ipAddress, $allowedIps, true)) {
                return false;
            }
        }

        if (! $this->hasCredentials()) {
            return true;
        }

        if (empty($headerSignature)) {
            return false;
        }

        return hash_equals($this->makeSignature(), (string) $headerSignature);
    }

    public function makeSignature(): string
    {
        return md5($this->apiId().$this->apiKey());
    }

    public function hasCredentials(): bool
    {
        return $this->apiId() !== '' && $this->apiKey() !== '';
    }

    private function apiId(): string
    {
        return trim((string) config('services.vipayment.api_id', ''));
    }

    private function apiKey(): string
    {
        return trim((string) config('services.vipayment.api_key', ''));
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.vipayment.base_url', 'https://vip-reseller.co.id/api'), '/');
    }

    /**
     * Execute a form-encoded POST request against VIPayment API with error handling & safe logging.
     *
     * @param  array<string, mixed>  $params
     * @return array{ok: bool, transient_error?: bool, message: ?string, json: array<string, mixed>}
     */
    private function post(string $endpoint, array $params, int $timeoutSeconds = 20): array
    {
        $url = $this->baseUrl().'/'.ltrim($endpoint, '/');

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout($timeoutSeconds)
                ->post($url, $params);

            $json = $response->json();
            if (! is_array($json)) {
                $json = [];
            }

            if ($response->serverError()) {
                Log::warning('VIPayment HTTP server error', [
                    'endpoint' => $endpoint,
                    'status' => $response->status(),
                ]);

                return [
                    'ok' => false,
                    'transient_error' => true,
                    'message' => 'HTTP '.$response->status().' — menunggu verifikasi status VIPayment',
                    'json' => $json,
                ];
            }

            if (in_array($response->status(), [401, 403], true)) {
                return [
                    'ok' => false,
                    'message' => 'Akses API VIPayment ditolak (not permitted). Periksa API ID, API Key, izin API dan whitelist IP publik server di dashboard VIPayment.',
                    'json' => [],
                ];
            }

            if ($json === []) {
                return [
                    'ok' => false,
                    'transient_error' => $response->failed(),
                    'message' => 'Respons VIPayment kosong atau tidak valid.',
                    'json' => [],
                ];
            }

            $resultFlag = $json['result'] ?? null;
            if (! $response->successful() || $resultFlag === false) {
                $message = trim((string) ($json['message'] ?? 'Permintaan VIPayment ditolak.'));
                if (str_contains(strtolower($message), 'not permitted')) {
                    $message = 'Akses API VIPayment ditolak (not permitted). Periksa API ID, API Key, izin API dan whitelist IP publik server di dashboard VIPayment.';
                }
                Log::info('VIPayment API request rejected', [
                    'endpoint' => $endpoint,
                    'type' => $params['type'] ?? null,
                    'status' => $response->status(),
                ]);

                return [
                    'ok' => false,
                    'message' => $message,
                    'json' => $json,
                ];
            }

            return [
                'ok' => true,
                'message' => $json['message'] ?? null,
                'json' => $json,
            ];
        } catch (\Throwable $e) {
            Log::warning('VIPayment request exception', [
                'endpoint' => $endpoint,
                'type' => $params['type'] ?? null,
                'error_type' => $e::class,
            ]);

            return [
                'ok' => false,
                'transient_error' => true,
                'message' => 'Timeout/network error: koneksi VIPayment gagal.',
                'json' => [],
            ];
        }
    }
}
