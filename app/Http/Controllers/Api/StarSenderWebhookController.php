<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\IncomingWhatsappService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StarSenderWebhookController extends Controller
{
    public function handle(Request $request, IncomingWhatsappService $incoming): JsonResponse
    {
        if (config('services.whatsapp.driver', 'starsender') !== 'starsender') {
            return response()->json(['status' => true, 'ignored' => true, 'reason' => 'starsender driver inactive']);
        }

        return $incoming->handleWebhook(
            request: $request,
            source: 'starsender',
            expectedSecret: (string) config('services.starsender.webhook_secret', ''),
            configuredBotPhone: (string) config('services.starsender.bot_phone', ''),
        );
    }
}
