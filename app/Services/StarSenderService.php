<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class StarSenderService extends AbstractWhatsappGateway
{
    protected function defaultDelay(): int
    {
        return (int) config('services.starsender.default_delay', 1);
    }

    protected function postMessage(array $payload): Response
    {
        $baseUrl = rtrim((string) config('services.starsender.base_url'), '/');
        $apiKey = (string) config('services.starsender.api_key');

        return Http::withHeaders([
            'Authorization' => $apiKey,
            'Accept' => 'application/json',
        ])->timeout(15)->post("{$baseUrl}/api/send", $payload);
    }
}
