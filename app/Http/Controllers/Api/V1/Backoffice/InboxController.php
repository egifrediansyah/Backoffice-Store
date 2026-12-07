<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\BotSessionResource;
use App\Http\Resources\V1\ChatLogResource;
use App\Http\Resources\V1\TransactionResource;
use App\Jobs\SendWhatsappJob;
use App\Models\BotSession;
use App\Models\ChatLog;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InboxController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();

        $sessions = BotSession::query()
            ->when($search !== '', function ($q) use ($search): void {
                $term = '%'.mb_strtolower($search).'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->whereRaw('LOWER(phone) LIKE ?', [$term])
                        ->orWhereRaw("LOWER(COALESCE(customer_name, '')) LIKE ?", [$term]);
                });
            })
            ->orderByDesc('updated_at')
            ->limit(100)
            ->get();

        return response()->json([
            'ok' => true,
            'data' => BotSessionResource::collection($sessions),
        ]);
    }

    public function show(string $phone): JsonResponse
    {
        $session = BotSession::query()->where('phone', $phone)->first();

        if (! $session) {
            return response()->json([
                'ok' => false,
                'message' => 'Percakapan tidak ditemukan.',
            ], 404);
        }

        $messages = ChatLog::query()
            ->where('phone', $phone)
            ->orderByDesc('id')
            ->limit(150)
            ->get()
            ->reverse()
            ->values();

        $transactions = Transaction::query()
            ->with('product:id,operator_name')
            ->where('customer_phone', $phone)
            ->latest('id')
            ->limit(5)
            ->get();

        return response()->json([
            'ok' => true,
            'session' => new BotSessionResource($session),
            'messages' => ChatLogResource::collection($messages),
            'transactions' => TransactionResource::collection($transactions),
        ]);
    }

    public function reply(Request $request, string $phone): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
        ]);

        $session = BotSession::query()->updateOrCreate(
            ['phone' => $phone],
            ['is_bot_paused' => true, 'paused_at' => now()],
        );

        SendWhatsappJob::dispatch($phone, $data['message'], null, 'ADMIN');

        return response()->json([
            'ok' => true,
            'message' => 'Pesan admin masuk antrean pengiriman WA (bot dijeda otomatis).',
            'session' => new BotSessionResource($session->fresh()),
        ]);
    }

    public function toggleBot(string $phone): JsonResponse
    {
        $session = BotSession::query()->firstOrCreate(['phone' => $phone]);
        $nextPaused = ! $session->is_bot_paused;
        $session->update([
            'is_bot_paused' => $nextPaused,
            'paused_at' => $nextPaused ? now() : null,
        ]);

        $label = $session->is_bot_paused ? 'dijeda (Mode CS Manual)' : 'diaktifkan kembali';

        return response()->json([
            'ok' => true,
            'message' => "Bot untuk {$phone} {$label}.",
            'session' => new BotSessionResource($session->fresh()),
        ]);
    }
}
