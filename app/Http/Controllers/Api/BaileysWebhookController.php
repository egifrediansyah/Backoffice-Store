<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\IncomingWhatsappService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BaileysWebhookController extends Controller
{
    public function handle(Request $request, IncomingWhatsappService $incoming): JsonResponse
    {
        return $incoming->handleWebhook(
            request: $request,
            source: 'baileys',
            expectedSecret: (string) config('services.baileys.webhook_secret', ''),
            configuredBotPhone: (string) config('services.baileys.bot_phone', ''),
        );
    }
}
