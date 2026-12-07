<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Facades\Http;

class TripayService
{
    public function createClosedTransaction(Transaction $transaction, string $customerName = 'Customer'): array
    {
        $baseUrl = rtrim((string) config('services.tripay.base_url'), '/');
        $apiKey = (string) config('services.tripay.api_key');
        $privateKey = (string) config('services.tripay.private_key');
        $merchantCode = (string) config('services.tripay.merchant_code');
        $method = (string) config('services.tripay.default_method', 'QRIS');
        $expiryMinutes = (int) config('services.tripay.expiry_minutes', 15);

        $amount = (int) $transaction->sell_price;
        $merchantRef = $transaction->invoice_no;
        $signature = hash_hmac('sha256', $merchantCode.$merchantRef.$amount, $privateKey);

        $payload = [
            'method' => $method,
            'merchant_ref' => $merchantRef,
            'amount' => $amount,
            'customer_name' => $customerName,
            'customer_email' => $transaction->customer_phone.'@wa.local',
            'customer_phone' => $transaction->customer_phone,
            'order_items' => [
                [
                    'sku' => $transaction->product_code,
                    'name' => $transaction->product_name.' ('.(
                        trim((string) $transaction->server_id) !== ''
                            ? $transaction->game_id.'-'.$transaction->server_id
                            : $transaction->game_id
                    ).')',
                    'price' => $amount,
                    'quantity' => 1,
                ],
            ],
            'expired_time' => now()->addMinutes($expiryMinutes)->timestamp,
            'signature' => $signature,
        ];

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout(15)
            ->post("{$baseUrl}/transaction/create", $payload);

        $json = $response->json() ?? [];

        if (! $response->successful() || ! data_get($json, 'success', false)) {
            return [
                'ok' => false,
                'message' => data_get($json, 'message', 'Gagal membuat pembayaran Tripay'),
                'data' => $json,
            ];
        }

        return [
            'ok' => true,
            'reference' => data_get($json, 'data.reference'),
            'qr_url' => data_get($json, 'data.qr_url'),
            'checkout_url' => data_get($json, 'data.checkout_url'),
            'expired_time' => data_get($json, 'data.expired_time'),
            'total_fee' => (int) data_get($json, 'data.total_fee', 0),
            'data' => data_get($json, 'data', []),
        ];
    }

    public function verifyCallbackSignature(string $rawJson, ?string $headerSignature): bool
    {
        if (empty($headerSignature)) {
            return false;
        }

        $privateKey = (string) config('services.tripay.private_key');
        $expected = hash_hmac('sha256', $rawJson, $privateKey);

        return hash_equals($expected, $headerSignature);
    }

    /**
     * Fetch live transaction detail from Tripay by reference.
     *
     * @return array{ok: bool, status: ?string, message: ?string}
     */
    public function getTransactionDetail(string $reference): array
    {
        $baseUrl = rtrim((string) config('services.tripay.base_url'), '/');
        $apiKey = (string) config('services.tripay.api_key');

        if ($baseUrl === '' || $apiKey === '' || $reference === '') {
            return ['ok' => false, 'status' => null, 'message' => 'Konfigurasi Tripay tidak lengkap'];
        }

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(15)
                ->get("{$baseUrl}/transaction/detail", [
                    'reference' => $reference,
                ]);

            $json = $response->json() ?? [];

            if (! $response->successful() || ! data_get($json, 'success', false)) {
                return [
                    'ok' => false,
                    'status' => null,
                    'message' => data_get($json, 'message', 'Gagal cek detail transaksi Tripay'),
                ];
            }

            return [
                'ok' => true,
                'status' => (string) data_get($json, 'data.status', ''),
                'message' => null,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'status' => null,
                'message' => $e->getMessage(),
            ];
        }
    }
}
