<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SendWhatsappJob;
use App\Models\BotSession;
use App\Models\ChatLog;
use App\Models\Transaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class InboxController extends Controller
{
    public function index(Request $request): View
    {
        $sessions = BotSession::query()->orderByDesc('updated_at')->get();
        $activePhone = $request->string('phone')->toString() ?: $sessions->first()?->phone;

        $activeSession = $activePhone
            ? BotSession::query()->where('phone', $activePhone)->first()
            : null;

        $messages = $activePhone
            ? ChatLog::query()->where('phone', $activePhone)->orderByDesc('id')->limit(150)->get()->reverse()->values()
            : collect();

        $customerTransactions = $activePhone
            ? Transaction::query()->where('customer_phone', $activePhone)->latest()->limit(5)->get()
            : collect();

        return view('admin.inbox.index', compact('sessions', 'activeSession', 'messages', 'customerTransactions'));
    }

    public function reply(Request $request, string $phone): RedirectResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
        ]);

        BotSession::query()->updateOrCreate(
            ['phone' => $phone],
            ['is_bot_paused' => true, 'paused_at' => now()],
        );

        SendWhatsappJob::dispatch($phone, $data['message'], null, 'ADMIN');

        return redirect()->route('admin.inbox.index', ['phone' => $phone])
            ->with('success', 'Pesan admin masuk antrean pengiriman WA (bot dijeda otomatis).');
    }

    public function toggleBot(string $phone): RedirectResponse
    {
        $session = BotSession::query()->firstOrCreate(['phone' => $phone]);
        $nextPaused = ! $session->is_bot_paused;
        $session->update([
            'is_bot_paused' => $nextPaused,
            'paused_at' => $nextPaused ? now() : null,
        ]);

        $label = $session->is_bot_paused ? 'dijeda (Mode CS Manual)' : 'diaktifkan kembali';

        return redirect()->route('admin.inbox.index', ['phone' => $phone])
            ->with('success', "Bot untuk {$phone} {$label}.");
    }
}
