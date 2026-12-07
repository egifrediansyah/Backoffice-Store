<?php

namespace App\Services;

use App\Models\ChatLog;
use App\Support\PhoneHelper;
use Illuminate\Http\Client\Response;

abstract class AbstractWhatsappGateway
{
    /**
     * Send a plain text WhatsApp message.
     *
     * @return array{ok: bool, status: int, data: array<string, mixed>}
     */
    public function sendText(string $to, string $body, ?int $delay = null, string $senderType = 'BOT'): array
    {
        return $this->dispatchMessage([
            'messageType' => 'text',
            'to' => PhoneHelper::normalize($to),
            'body' => $body,
            'delay' => (int) ($delay ?? $this->defaultDelay()),
        ], $senderType);
    }

    /**
     * Send a WhatsApp media/image message with optional caption.
     *
     * @return array{ok: bool, status: int, data: array<string, mixed>}
     */
    public function sendMedia(
        string $to,
        string $fileUrl,
        string $caption = '',
        ?int $delay = null,
        string $senderType = 'BOT'
    ): array {
        return $this->dispatchMessage([
            'messageType' => 'media',
            'to' => PhoneHelper::normalize($to),
            'body' => $caption,
            'file' => $fileUrl,
            'delay' => (int) ($delay ?? $this->defaultDelay()),
        ], $senderType);
    }

    /**
     * @param  array{messageType: string, to: string, body: string, file?: string, delay: int}  $payload
     * @return array{ok: bool, status: int, data: array<string, mixed>}
     */
    private function dispatchMessage(array $payload, string $senderType): array
    {
        try {
            $response = $this->postMessage($payload);
            $json = $response->json() ?? ['status' => $response->successful(), 'raw' => $response->body()];
            $status = $response->status();
            $ok = $response->successful() && (bool) data_get($json, 'success', data_get($json, 'status', $response->successful()));
        } catch (\Throwable $e) {
            $status = 503;
            $ok = false;
            $json = [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }

        ChatLog::query()->create([
            'phone' => $payload['to'],
            'direction' => 'OUT',
            'sender_type' => $senderType,
            'message' => $payload['body'] ?? '',
            'media_url' => ! empty($payload['file']) ? $payload['file'] : null,
            'external_message_id' => data_get($json, 'data.id'),
            'raw_payload' => $json,
        ]);

        return [
            'ok' => $ok,
            'status' => $status,
            'data' => $json,
        ];
    }

    abstract protected function defaultDelay(): int;

    /**
     * @param  array{messageType: string, to: string, body: string, file?: string, delay: int}  $payload
     */
    abstract protected function postMessage(array $payload): Response;
}
