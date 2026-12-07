<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class TokovoucherService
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

        if (! config('services.tokovoucher.check_nickname', true)) {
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

        if (config('services.tokovoucher.check_region', true)) {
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

        $baseUrl = rtrim((string) config('services.tokovoucher.base_url', 'https://api.tokovoucher.net'), '/');
        $memberCode = (string) config('services.tokovoucher.member_code');
        $secret = (string) config('services.tokovoucher.secret');
        $checkCode = (string) config('services.tokovoucher.check_nickname_code', 'CEKML');

        if ($memberCode === '' || $secret === '') {
            return [
                'valid' => true,
                'region_allowed' => true,
                'nickname' => null,
                'country' => null,
                'message' => null,
            ];
        }

        $refId = 'CHK-'.now()->format('YmdHis').'-'.strtoupper(Str::random(5));

        try {
            $response = Http::acceptJson()
                ->timeout(15)
                ->get("{$baseUrl}/v1/transaksi", [
                    'ref_id' => $refId,
                    'produk' => $checkCode,
                    'tujuan' => $userId,
                    'secret' => $secret,
                    'member_code' => $memberCode,
                    'server_id' => $zoneId,
                ]);

            $json = $response->json() ?? [];
            $rawStatusValue = data_get($json, 'status');

            if ($rawStatusValue === 0 || $rawStatusValue === '0' || ! empty($json['error_msg'])) {
                return [
                    'valid' => true,
                    'region_allowed' => true,
                    'nickname' => null,
                    'country' => null,
                    'message' => data_get($json, 'error_msg') ?? data_get($json, 'message'),
                ];
            }

            $status = strtolower((string) ($rawStatusValue ?? 'pending'));
            $sn = trim((string) data_get($json, 'sn', ''));

            if ($status === 'pending') {
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    sleep(1);
                    $poll = $this->checkStatus($refId);
                    if (! $poll['ok']) {
                        break;
                    }

                    $status = $poll['status'] ?? 'pending';
                    $sn = trim((string) ($poll['sn'] ?? ''));
                    if ($status !== 'pending') {
                        break;
                    }
                }
            }

            if ($status === 'gagal') {
                $result = [
                    'valid' => false,
                    'region_allowed' => false,
                    'nickname' => null,
                    'country' => null,
                    'message' => $sn !== '' ? $sn : 'User ID atau Server ID tidak ditemukan.',
                ];
                $this->cacheNicknameResult($userId, $zoneId, $result);

                return $result;
            }

            if ($status === 'sukses' && $sn !== '') {
                $result = [
                    'valid' => true,
                    'region_allowed' => true,
                    'nickname' => $this->extractNicknameFromSn($sn),
                    'country' => null,
                    'message' => null,
                ];
                $this->cacheNicknameResult($userId, $zoneId, $result);

                return $result;
            }

            return [
                'valid' => true,
                'region_allowed' => true,
                'nickname' => null,
                'country' => null,
                'message' => null,
            ];
        } catch (\Throwable) {
            return [
                'valid' => true,
                'region_allowed' => true,
                'nickname' => null,
                'country' => null,
                'message' => null,
            ];
        }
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
        $ttlMinutes = (int) config('services.tokovoucher.nickname_cache_minutes', 60);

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
        $url = trim((string) config('services.tokovoucher.region_checker_url', 'https://api.isan.eu.org/nickname/ml'));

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
            (array) config('services.tokovoucher.allowed_regions', ['Indonesia'])
        );

        if ($allowed === []) {
            return true;
        }

        return in_array(mb_strtolower(trim($country)), $allowed, true);
    }

    private function extractNicknameFromSn(string $sn): ?string
    {
        $clean = preg_replace('/\.\s*RefId\s*:.*$/i', '', $sn);
        $clean = preg_replace('/^(username|nickname|nick)\s*:\s*/i', '', trim((string) $clean));
        $clean = trim((string) $clean);

        return $clean !== '' ? $clean : null;
    }

    /**
     * Submit topup order to TokoVoucher via GET /v1/transaksi.
     *
     * @return array{ok: bool, pending?: bool, trx_id?: ?string, status?: string, price?: int, sn?: ?string, message?: ?string, data: array<string, mixed>}
     */
    public function createOrder(Transaction $transaction): array
    {
        return $this->createOrderForRef($transaction, $transaction->effectiveSupplierRefId());
    }

    /**
     * Submit a single unit topup order to TokoVoucher with an explicit ref_id.
     *
     * @return array{ok: bool, pending?: bool, trx_id?: ?string, status?: string, price?: int, sn?: ?string, message?: ?string, data: array<string, mixed>}
     */
    public function createOrderForRef(Transaction $transaction, string $refId): array
    {
        $baseUrl = rtrim((string) config('services.tokovoucher.base_url', 'https://api.tokovoucher.net'), '/');
        $memberCode = (string) config('services.tokovoucher.member_code');
        $secret = (string) config('services.tokovoucher.secret');
        $productCode = $transaction->product?->provider_code ?? $transaction->product_code;

        $query = [
            'ref_id' => $refId,
            'produk' => $productCode,
            'tujuan' => $transaction->game_id,
            'secret' => $secret,
            'member_code' => $memberCode,
        ];

        if (trim((string) $transaction->server_id) !== '') {
            $query['server_id'] = $transaction->server_id;
        }

        try {
            $response = Http::acceptJson()
                ->timeout(20)
                ->get("{$baseUrl}/v1/transaksi", $query);

            $json = $response->json() ?? [];

            if ($response->serverError()) {
                return [
                    'ok' => true,
                    'pending' => true,
                    'trx_id' => data_get($json, 'trx_id'),
                    'status' => 'PROCESSING',
                    'price' => (int) data_get($json, 'price', $transaction->cost_price),
                    'sn' => null,
                    'message' => 'HTTP '.$response->status().' — menunggu callback TokoVoucher',
                    'data' => $json,
                ];
            }

            $rawStatusValue = data_get($json, 'status');
            if ($rawStatusValue === 0 || $rawStatusValue === '0' || ! empty($json['error_msg'])) {
                return [
                    'ok' => false,
                    'message' => data_get($json, 'error_msg') ?? data_get($json, 'message', 'Order ke TokoVoucher gagal.'),
                    'data' => $json,
                ];
            }

            $rawStatus = strtolower((string) ($rawStatusValue ?? 'pending'));

            if ($rawStatus === 'gagal') {
                return [
                    'ok' => false,
                    'message' => data_get($json, 'sn') ?: data_get($json, 'message', 'Transaksi gagal di TokoVoucher.'),
                    'data' => $json,
                ];
            }

            return [
                'ok' => true,
                'trx_id' => data_get($json, 'trx_id'),
                'status' => $rawStatus === 'sukses' ? 'SUCCESS' : 'PROCESSING',
                'price' => (int) data_get($json, 'price', $transaction->cost_price),
                'sn' => data_get($json, 'sn') ?: null,
                'message' => data_get($json, 'message'),
                'data' => $json,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => true,
                'pending' => true,
                'trx_id' => null,
                'status' => 'PROCESSING',
                'price' => (int) $transaction->cost_price,
                'sn' => null,
                'message' => 'Timeout/network error: '.$e->getMessage(),
                'data' => [],
            ];
        }
    }

    /**
     * Check order status at TokoVoucher via GET /v1/transaksi/status.
     *
     * @return array{ok: bool, status?: string, trx_id?: ?string, sn?: ?string, price?: int, message?: ?string, data: array<string, mixed>}
     */
    public function checkStatus(string $refId): array
    {
        $baseUrl = rtrim((string) config('services.tokovoucher.base_url', 'https://api.tokovoucher.net'), '/');
        $memberCode = (string) config('services.tokovoucher.member_code');
        $secret = (string) config('services.tokovoucher.secret');

        try {
            $response = Http::acceptJson()
                ->timeout(15)
                ->get("{$baseUrl}/v1/transaksi/status", [
                    'ref_id' => $refId,
                    'member_code' => $memberCode,
                    'signature' => $this->makeSignature($refId),
                ]);

            $json = $response->json() ?? [];

            $rawStatusValue = data_get($json, 'status');
            if ($rawStatusValue === 0 || $rawStatusValue === '0' || ! empty($json['error_msg'])) {
                return [
                    'ok' => false,
                    'message' => data_get($json, 'error_msg') ?? 'Gagal cek status TokoVoucher',
                    'data' => $json,
                ];
            }

            return [
                'ok' => true,
                'status' => strtolower((string) data_get($json, 'status', 'pending')),
                'trx_id' => data_get($json, 'trx_id'),
                'sn' => data_get($json, 'sn') ?: null,
                'price' => (int) data_get($json, 'price', 0),
                'message' => data_get($json, 'message'),
                'data' => $json,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'data' => [],
            ];
        }
    }

    /**
     * Common deposit payment method codes shown as quick presets in the admin UI.
     *
     * @return array<string, string>
     */
    public function depositMethodPresets(): array
    {
        return [
            'qris' => 'QRIS (Semua E-Wallet & Mobile Banking)',
            'bca' => 'Transfer Bank BCA',
            'bri' => 'Transfer Bank BRI',
            'bni' => 'Transfer Bank BNI',
            'mandiri' => 'Transfer Bank Mandiri',
            'va_bca' => 'Virtual Account BCA',
            'va_bri' => 'Virtual Account BRI',
            'va_bni' => 'Virtual Account BNI',
            'va_mandiri' => 'Virtual Account Mandiri',
        ];
    }

    /**
     * Get cached TokoVoucher balance, optionally bypassing cache.
     *
     * @return array{ok: bool, balance: int, name?: ?string, message?: ?string}
     */
    public function getCachedBalance(bool $forceRefresh = false): array
    {
        $hasCredentials = filled(config('services.tokovoucher.member_code'))
            && filled(config('services.tokovoucher.signature_default'));

        if (! $hasCredentials) {
            return [
                'ok' => false,
                'balance' => 0,
                'message' => 'Kredensial TokoVoucher belum dikonfigurasi.',
            ];
        }

        if ($forceRefresh) {
            Cache::forget('tokovoucher_balance');
        }

        return Cache::remember('tokovoucher_balance', now()->addSeconds(60), fn (): array => $this->checkBalance());
    }

    /**
     * Create a balance deposit ticket at TokoVoucher via GET /v1/deposit.
     *
     * @return array{
     *     ok: bool,
     *     message?: ?string,
     *     deposit?: array{
     *         status: string,
     *         metode: string,
     *         pay: string,
     *         pay_name: ?string,
     *         nominal: int,
     *         total_transfer: int,
     *         kode_unik: int,
     *         biaya_admin: int,
     *         created: ?string,
     *         expired_at: ?string,
     *     },
     *     data: array<string, mixed>
     * }
     */
    public function createDeposit(int $nominal, string $kode): array
    {
        $baseUrl = rtrim((string) config('services.tokovoucher.base_url', 'https://api.tokovoucher.net'), '/');
        $memberCode = (string) config('services.tokovoucher.member_code');
        $secret = (string) config('services.tokovoucher.secret');
        $cleanKode = strtolower(trim($kode));

        if ($memberCode === '' || $secret === '') {
            return [
                'ok' => false,
                'message' => 'TOKOVOUCHER_MEMBER_CODE dan TOKOVOUCHER_SECRET belum dikonfigurasi.',
                'data' => [],
            ];
        }

        try {
            $response = Http::acceptJson()
                ->timeout(20)
                ->get("{$baseUrl}/v1/deposit", [
                    'member_code' => $memberCode,
                    'secret' => $secret,
                    'nominal' => $nominal,
                    'kode' => $cleanKode,
                ]);

            $json = $response->json() ?? [];
            $rawStatus = data_get($json, 'status');

            if ((int) $rawStatus !== 1 || ! empty($json['error_msg'])) {
                return [
                    'ok' => false,
                    'message' => data_get($json, 'error_msg') ?? data_get($json, 'message', 'Gagal membuat tiket deposit TokoVoucher.'),
                    'data' => $json,
                ];
            }

            $data = data_get($json, 'data', []);
            if (! is_array($data)) {
                $data = [];
            }

            return [
                'ok' => true,
                'message' => data_get($json, 'message', 'Tiket deposit berhasil dibuat.'),
                'deposit' => [
                    'status' => strtolower((string) data_get($data, 'status', 'pending')),
                    'metode' => (string) data_get($data, 'metode', strtoupper($cleanKode)),
                    'pay' => (string) data_get($data, 'pay', ''),
                    'pay_name' => data_get($data, 'pay_name'),
                    'nominal' => (int) data_get($data, 'nominal', $nominal),
                    'total_transfer' => (int) data_get($data, 'total_transfer', $nominal),
                    'kode_unik' => (int) data_get($data, 'kode_unik', 0),
                    'biaya_admin' => (int) data_get($data, 'biaya_admin', 0),
                    'created' => data_get($data, 'created'),
                    'expired_at' => data_get($data, 'expired_at'),
                ],
                'data' => $json,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => 'Gagal menghubungi TokoVoucher: '.$e->getMessage(),
                'data' => [],
            ];
        }
    }

    /**
     * Check remaining balance at TokoVoucher via GET /member.
     *
     * @return array{ok: bool, balance: int, name?: ?string, message?: ?string}
     */
    public function checkBalance(): array
    {
        $baseUrl = rtrim((string) config('services.tokovoucher.base_url', 'https://api.tokovoucher.net'), '/');
        $memberCode = (string) config('services.tokovoucher.member_code');
        $signature = (string) config('services.tokovoucher.signature_default');

        try {
            $response = Http::acceptJson()
                ->timeout(6)
                ->get("{$baseUrl}/member", [
                    'member_code' => $memberCode,
                    'signature' => $signature,
                ]);

            $json = $response->json() ?? [];
            $ok = (int) data_get($json, 'status', 0) === 1;

            return [
                'ok' => $ok,
                'balance' => (int) data_get($json, 'data.saldo', 0),
                'name' => data_get($json, 'data.nama'),
                'message' => data_get($json, 'error_msg') ?? data_get($json, 'message'),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'balance' => 0,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Check cached live availability (status=1 and jenis.status=1) for a provider SKU from TokoVoucher.
     * Returns null when credentials are missing or the remote check is unavailable.
     */
    public function isProductAvailableLive(string $providerCode): ?bool
    {
        $code = strtoupper(trim($providerCode));
        $memberCode = (string) config('services.tokovoucher.member_code');
        $signature = (string) config('services.tokovoucher.signature_default');

        if ($code === '' || $memberCode === '' || $signature === '') {
            return null;
        }

        $map = Cache::get('tokovoucher_live_status_map');

        if (! is_array($map)) {
            $catalog = $this->fetchProducts(timeoutSeconds: 10);

            if (! ($catalog['ok'] ?? false)) {
                return null;
            }

            $jenisStatus = [];
            foreach ((array) data_get($catalog, 'data.jenis', []) as $jenis) {
                $jenisId = $jenis['id'] ?? null;
                if ($jenisId !== null) {
                    $jenisStatus[$jenisId] = (int) ($jenis['status'] ?? 1) === 1;
                }
            }

            $map = [];
            foreach ((array) data_get($catalog, 'data.produk', []) as $item) {
                $sku = strtoupper(trim((string) ($item['kode_produk'] ?? '')));
                if ($sku === '') {
                    continue;
                }

                $itemActive = (int) ($item['status'] ?? 0) === 1;
                $jenisId = $item['jenis_id'] ?? null;
                $jenisActive = $jenisId === null ? true : ($jenisStatus[$jenisId] ?? true);
                $map[$sku] = $itemActive && $jenisActive;
            }

            if ($map !== []) {
                Cache::put('tokovoucher_live_status_map', $map, now()->addSeconds(90));
            }
        }

        if (! array_key_exists($code, $map)) {
            return null;
        }

        return (bool) $map[$code];
    }

    /**
     * Fetch full product catalog at TokoVoucher via GET /member/produk/full.
     *
     * @return array{ok: bool, data: array<string, mixed>, message?: ?string}
     */
    public function fetchProducts(int $timeoutSeconds = 90): array
    {
        $baseUrl = rtrim((string) config('services.tokovoucher.base_url', 'https://api.tokovoucher.net'), '/');
        $memberCode = (string) config('services.tokovoucher.member_code');
        $signature = (string) config('services.tokovoucher.signature_default');

        try {
            $response = Http::acceptJson()
                ->connectTimeout(15)
                ->timeout($timeoutSeconds)
                ->get("{$baseUrl}/member/produk/full", [
                    'member_code' => $memberCode,
                    'signature' => $signature,
                ]);

            $json = $response->json() ?? [];
            $ok = (int) data_get($json, 'status', 0) === 1;

            return [
                'ok' => $ok,
                'data' => data_get($json, 'data', []),
                'message' => data_get($json, 'error_msg') ?? data_get($json, 'message'),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'data' => [],
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Verify incoming TokoVoucher webhook X-TokoVoucher-Authorization header.
     */
    public function verifyCallbackSignature(string $refId, ?string $headerSignature = null): bool
    {
        $memberCode = (string) config('services.tokovoucher.member_code');
        $secret = (string) config('services.tokovoucher.secret');

        if ($memberCode === '' && $secret === '') {
            return true;
        }

        if (empty($headerSignature) || $refId === '') {
            return false;
        }

        return hash_equals($this->makeSignature($refId), $headerSignature);
    }

    public function makeSignature(string $refId): string
    {
        $memberCode = (string) config('services.tokovoucher.member_code');
        $secret = (string) config('services.tokovoucher.secret');

        return md5("{$memberCode}:{$secret}:{$refId}");
    }
}
