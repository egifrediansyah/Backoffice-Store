<?php

namespace App\Services;

use App\Jobs\SendWhatsappJob;
use App\Support\PhoneHelper;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class FintarSandboxService
{
    private const PACKAGES = [
        '1' => ['name' => 'MLBB 5 Diamond (Demo)', 'price' => 10000, 'quantity' => 1],
        '2' => ['name' => 'MLBB 86 Diamond (Demo)', 'price' => 20000, 'quantity' => 1],
    ];

    private const DUMMY_ID = '123456789';

    private const DUMMY_SERVER = '1234';

    public function enabled(): bool
    {
        return config('services.fintar_sandbox.enabled') === true
            && str_starts_with((string) config('services.fintar_sandbox.api_key'), 'ft_test_')
            && $this->demoPhone() !== ''
            && $this->webhookSecret() !== '';
    }

    public function handleMessage(string $phone, string $text, bool $authenticatedGateway): bool
    {
        $startsDemo = strcasecmp($text, 'demo fintar') === 0;

        if (! $authenticatedGateway || ! $this->enabled() || $phone !== $this->demoPhone()) {
            return $startsDemo;
        }

        $key = 'fintar-sandbox:conversation:'.$phone;

        if (! $startsDemo && ! Cache::has($key)) {
            return false;
        }

        return Cache::lock($key.':lock', 20)->get(function () use ($phone, $text, $startsDemo, $key): ?bool {
            if ($startsDemo) {
                Cache::put($key, ['package' => null], now()->addMinutes(10));
                SendWhatsappJob::dispatch($phone, "*MYSTRÉ Store — Fintar Sandbox*\nPilih paket demo:\n1. MLBB 5 Diamond — Rp10.000\n2. MLBB 86 Diamond — Rp20.000\n\nBalas *1* atau *2*. Ketik *batal demo* untuk keluar.");

                return true;
            }

            $conversation = Cache::get($key);

            if ($conversation === null) {
                return null;
            }

            if (in_array(strtolower($text), ['batal', 'batal demo'], true)) {
                Cache::forget($key);
                SendWhatsappJob::dispatch($phone, 'Demo Fintar dibatalkan.');

                return true;
            }

            $package = $conversation['package'];

            if ($package === null) {
                if (! isset(self::PACKAGES[$text])) {
                    SendWhatsappJob::dispatch($phone, 'Pilih paket demo dengan membalas *1* atau *2*.');

                    return true;
                }

                Cache::put($key, ['package' => $text], now()->addMinutes(10));
                SendWhatsappJob::dispatch($phone, 'Paket: *'.self::PACKAGES[$text]['name']."*\nBalas dengan ID dan Server dummy: *".self::DUMMY_ID.' '.self::DUMMY_SERVER.'*. Jangan gunakan data akun asli.');

                return true;
            }

            if (preg_split('/\s+/', $text) !== [self::DUMMY_ID, self::DUMMY_SERVER]) {
                SendWhatsappJob::dispatch($phone, 'Gunakan ID dan Server dummy: *'.self::DUMMY_ID.' '.self::DUMMY_SERVER.'*.');

                return true;
            }

            Cache::forget($key);
            $this->createCheckout($phone, $package);

            return true;
        }) !== null;
    }

    private function createCheckout(string $phone, string $package): void
    {
        $item = self::PACKAGES[$package];
        $amount = $item['price'];
        $reference = 'demo-'.Str::uuid();

        try {
            $response = Http::withToken((string) config('services.fintar_sandbox.api_key'))
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(10)
                ->withHeader('Idempotency-Key', $reference)
                ->post('https://api.fintar.id/v1/transactions', [
                    'external_id' => $reference,
                    'order_items' => [$item],
                    'customer' => ['name' => 'Pembeli Demo MYSTRÉ Store', 'email' => 'sandbox@example.com'],
                ]);
        } catch (ConnectionException) {
            $this->sendCheckoutError($phone);

            return;
        }

        $id = $response->json('id');
        $url = $response->json('checkout_url');

        if (! $response->successful()
            || $response->json('livemode') !== false
            || $response->json('status') !== 'pending'
            || $response->json('external_id') !== $reference
            || $response->json('amount') !== $amount
            || ! is_string($id) || ! str_starts_with($id, 'payreq_')
            || ! is_string($url) || ! preg_match('~\Ahttps://app\.fintar\.id/p/[A-Za-z0-9_-]+\z~', $url)
            || ! Cache::put($this->cacheKey($reference), ['id' => $id, 'phone' => $phone, 'amount' => $amount], now()->addDays(7))) {
            $this->sendCheckoutError($phone);

            return;
        }

        SendWhatsappJob::dispatch($phone, "*MYSTRÉ Store — Fintar Sandbox*\nPaket: ".$item['name']
            ."\nID: ".self::DUMMY_ID.' • Server: '.self::DUMMY_SERVER." (data dummy)\nTotal uji: Rp".number_format($amount, 0, ',', '.')
            ."\n\nBuka checkout, pilih QRIS, lalu simulasikan pembayaran. Jangan bayar atau scan QRIS ini.\n".$url);
    }

    public function hasValidSignature(string $body, string $signature): bool
    {
        $fields = [];

        foreach (explode(',', $signature) as $entry) {
            [$name, $value] = array_pad(explode('=', trim($entry), 2), 2, '');
            $fields[$name][] = $value;
        }

        [$timestamp] = $fields['t'] ?? [''];

        if (count($fields['t'] ?? []) !== 1 || ! ctype_digit($timestamp)
            || abs(now()->timestamp - (int) $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $this->webhookSecret());

        foreach ($fields['v1'] ?? [] as $digest) {
            if (hash_equals($expected, $digest)) {
                return true;
            }
        }

        return false;
    }

    public function confirm(array $event): void
    {
        $eventId = $event['id'] ?? null;
        $reference = data_get($event, 'data.external_id');

        if (($event['livemode'] ?? null) !== false
            || ($event['type'] ?? null) !== 'payment.paid'
            || ! is_string($eventId) || ! str_starts_with($eventId, 'evt_')
            || data_get($event, 'data.status') !== 'succeeded'
            || data_get($event, 'data.currency') !== 'IDR'
            || ! is_string($reference) || ! str_starts_with($reference, 'demo-')
            || ! Str::isUuid(substr($reference, 5))) {
            return;
        }

        $key = $this->cacheKey($reference);

        Cache::lock($key.':confirmation', 30)->block(3, function () use ($key, $event, $eventId): void {
            $checkout = Cache::get($key);

            if ($checkout === null || isset($checkout['paid_event_id'])
                || $checkout['id'] !== data_get($event, 'data.payment_request_id')
                || data_get($event, 'data.amount') !== ($checkout['amount'] ?? 10000)
                || $checkout['phone'] !== $this->demoPhone()) {
                return;
            }

            SendWhatsappJob::dispatch($checkout['phone'], '*Pembayaran diterima!* Fintar Sandbox — transaksi uji, tidak ada top-up sungguhan.');

            Cache::put($key, $checkout + ['paid_event_id' => $eventId], now()->addDays(7));
        });
    }

    private function demoPhone(): string
    {
        return PhoneHelper::normalize((string) config('services.fintar_sandbox.phone'));
    }

    private function webhookSecret(): string
    {
        return (string) config('services.fintar_sandbox.webhook_secret');
    }

    private function cacheKey(string $reference): string
    {
        return 'fintar-sandbox:'.$reference;
    }

    private function sendCheckoutError(string $phone): void
    {
        SendWhatsappJob::dispatch($phone, 'Checkout Fintar Sandbox belum bisa dibuat. Coba ketik *demo fintar* lagi.');
    }
}
