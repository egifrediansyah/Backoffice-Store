<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class BaileysService extends AbstractWhatsappGateway
{
    /**
     * Fetch current connection status and QR code data URL from the local Baileys bridge.
     *
     * @return array{ok: bool, status: string, phone: ?string, name: ?string, qr_data_url: ?string, last_error: ?string, webhook_url?: ?string}
     */
    public function getStatus(): array
    {
        try {
            $response = Http::withHeaders($this->authHeaders())
                ->acceptJson()
                ->timeout(5)
                ->get($this->baseUrl().'/status');

            if (! $response->successful()) {
                return [
                    'ok' => false,
                    'status' => 'offline',
                    'phone' => null,
                    'name' => null,
                    'qr_data_url' => null,
                    'last_error' => 'HTTP '.$response->status(),
                ];
            }

            $json = $response->json() ?? [];

            return [
                'ok' => true,
                'status' => (string) data_get($json, 'status', 'close'),
                'phone' => data_get($json, 'phone'),
                'name' => data_get($json, 'name'),
                'qr_data_url' => data_get($json, 'qr_data_url'),
                'last_error' => data_get($json, 'last_error'),
                'webhook_url' => data_get($json, 'webhook_url'),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'status' => 'offline',
                'phone' => null,
                'name' => null,
                'qr_data_url' => null,
                'last_error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Reset Baileys session and trigger a fresh QR code.
     *
     * @return array{ok: bool, message: string}
     */
    public function logout(): array
    {
        return $this->postControlAction('/logout', 'Sesi WhatsApp Baileys berhasil di-reset.');
    }

    /**
     * Restart Baileys socket connection without clearing credentials.
     *
     * @return array{ok: bool, message: string}
     */
    public function restart(): array
    {
        return $this->postControlAction('/restart', 'Koneksi Baileys dimulai ulang.');
    }

    protected function defaultDelay(): int
    {
        return (int) config('services.baileys.default_delay', 1);
    }

    protected function postMessage(array $payload): Response
    {
        return Http::withHeaders($this->authHeaders())
            ->acceptJson()
            ->timeout(20)
            ->post($this->baseUrl().'/send', $payload);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function postControlAction(string $path, string $defaultSuccessMessage): array
    {
        try {
            $response = Http::withHeaders($this->authHeaders())
                ->acceptJson()
                ->timeout(10)
                ->post($this->baseUrl().$path);

            $json = $response->json() ?? [];
            $ok = $response->successful() && (bool) data_get($json, 'success', true);

            return [
                'ok' => $ok,
                'message' => (string) data_get($json, 'message', $ok ? $defaultSuccessMessage : 'Gagal menghubungi bridge Baileys.'),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => 'Bridge Baileys tidak aktif: '.$e->getMessage(),
            ];
        }
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.baileys.base_url', 'http://127.0.0.1:3100'), '/');
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(): array
    {
        $secret = (string) config('services.baileys.secret', '');

        return $secret !== '' ? ['X-Gateway-Secret' => $secret] : [];
    }
}
