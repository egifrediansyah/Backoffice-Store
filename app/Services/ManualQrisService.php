<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Facades\Http;

class ManualQrisService
{
    /**
     * Build a manual QRIS payment payload using the store's static QR image.
     *
     * @return array{ok: bool, reference: string, qr_url: string, checkout_url: null, expired_time: int, total_fee: int, unique_code: int}
     */
    public function createTransaction(Transaction $transaction): array
    {
        $expiryMinutes = (int) config('services.payment.expiry_minutes', 15);
        $uniqueCode = 0;

        if ((bool) config('services.payment.manual_unique_code', false)) {
            $uniqueCode = $this->allocateUniqueCode((int) $transaction->sell_price, $transaction->id);
        }

        return [
            'ok' => true,
            'reference' => 'MANUAL-'.$transaction->invoice_no,
            'qr_url' => $this->resolveQrUrl(),
            'checkout_url' => null,
            'expired_time' => now()->addMinutes($expiryMinutes)->timestamp,
            'total_fee' => 0,
            'unique_code' => $uniqueCode,
        ];
    }

    public function allocateUniqueCode(int $baseAmount, ?int $excludeTransactionId = null): int
    {
        $maxCode = max(1, min(999, (int) config('services.payment.manual_unique_code_max', 299)));

        $activeAmounts = Transaction::query()
            ->where('payment_status', Transaction::PAY_UNPAID)
            ->when($excludeTransactionId, fn ($q) => $q->where('id', '!=', $excludeTransactionId))
            ->where(function ($q): void {
                $q->whereNull('payment_expired_at')->orWhere('payment_expired_at', '>', now());
            })
            ->pluck('sell_price')
            ->flip()
            ->all();

        $candidates = range(1, $maxCode);
        shuffle($candidates);

        foreach ($candidates as $code) {
            if (! isset($activeAmounts[$baseAmount + $code])) {
                return $code;
            }
        }

        return random_int(1, $maxCode);
    }

    public function resolveQrUrl(): string
    {
        $explicitUrl = trim((string) config('services.payment.manual_qr_url', ''));
        if ($explicitUrl !== '') {
            return $explicitUrl;
        }

        $relativePath = ltrim((string) config('services.payment.manual_qr_path', 'images/qris-mystre.jpg'), '/');
        $appUrl = rtrim((string) config('app.url', ''), '/');
        $host = (string) parse_url($appUrl, PHP_URL_HOST);

        $isLocalHost = $host === '' || str_ends_with($host, '.test') || in_array($host, ['localhost', '127.0.0.1'], true);

        if ($isLocalHost && app()->environment('local')) {
            try {
                $tunnel = Http::timeout(1)->get('http://127.0.0.1:20241/quicktunnel');
                $hostname = trim((string) data_get($tunnel->json(), 'hostname', ''));

                if ($tunnel->successful() && $hostname !== '') {
                    return "https://{$hostname}/{$relativePath}";
                }
            } catch (\Throwable) {
                // Fall back to configured APP_URL when local quicktunnel metrics are unavailable.
            }
        }

        return $appUrl !== '' ? "{$appUrl}/{$relativePath}" : "/{$relativePath}";
    }
}
