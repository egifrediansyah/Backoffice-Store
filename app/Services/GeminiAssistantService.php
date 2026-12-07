<?php

namespace App\Services;

use App\Models\BotSession;
use App\Models\Product;
use Illuminate\Support\Facades\Http;

class GeminiAssistantService
{
    private const ALLOWED_INTENTS = [
        'welcome',
        'pricelist',
        'diamond',
        'membership',
        'first_topup',
        'search',
        'check_id',
        'order_status',
        'payment_claim',
        'confirm',
        'cancel',
        'admin',
        'reply',
    ];

    public function isEnabled(): bool
    {
        return (bool) config('services.gemini.enabled', true) && (string) config('services.gemini.api_key') !== '';
    }

    /**
     * Interpret an unmatched free-form customer WhatsApp message into a structured bot action.
     *
     * @return array{intent: string, sort: string, keyword: ?string, user_id: ?string, server_id: ?string, reply: ?string}|null
     */
    public function interpret(string $message, BotSession $session): ?array
    {
        $apiKey = (string) config('services.gemini.api_key');

        if (! $this->isEnabled()) {
            return null;
        }

        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $model = (string) config('services.gemini.model', 'gemini-3.5-flash-lite');

        $payload = [
            'system_instruction' => [
                'parts' => [
                    ['text' => $this->buildSystemPrompt($session)],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $message],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.2,
                'maxOutputTokens' => 300,
                'responseMimeType' => 'application/json',
            ],
        ];

        try {
            $response = Http::acceptJson()
                ->timeout(10)
                ->post("{$baseUrl}/models/{$model}:generateContent?key=".urlencode($apiKey), $payload);

            if (! $response->successful()) {
                return null;
            }

            $rawText = (string) data_get($response->json(), 'candidates.0.content.parts.0.text', '');
            $parsed = $this->decodeJson($rawText);

            if (! is_array($parsed)) {
                return null;
            }

            $intent = strtolower(trim((string) ($parsed['intent'] ?? '')));

            if (! in_array($intent, self::ALLOWED_INTENTS, true)) {
                return null;
            }

            $sort = strtolower(trim((string) ($parsed['sort'] ?? 'asc'))) === 'desc' ? 'desc' : 'asc';

            return [
                'intent' => $intent,
                'sort' => $sort,
                'keyword' => $this->cleanString($parsed['keyword'] ?? null),
                'user_id' => $this->cleanDigits($parsed['user_id'] ?? null),
                'server_id' => $this->cleanDigits($parsed['server_id'] ?? null),
                'reply' => $this->cleanString($parsed['reply'] ?? null),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private function buildSystemPrompt(BotSession $session): string
    {
        $activeGames = Product::botActiveGames();
        $gameListText = $activeGames->isNotEmpty()
            ? $activeGames->pluck('name')->implode(', ')
            : 'Mobile Legends';

        $products = Product::query()
            ->where('is_active', true)
            ->where('show_in_bot', true)
            ->orderBy('sell_price')
            ->limit(24)
            ->get(['operator_name', 'name', 'category', 'sell_price']);

        $catalogSummary = $products
            ->map(function (Product $p): string {
                $brand = $p->effectiveGameName();

                return "[{$brand}] {$p->name} ({$p->category}): Rp ".number_format($p->sell_price, 0, ',', '.');
            })
            ->implode('; ');

        $customer = $session->customer_name ?: 'Kak';
        $storeName = config('app.name', 'MYSTRÉ Store');

        return <<<PROMPT
Kamu adalah asisten AI WhatsApp {$storeName} (Topup Game otomatis: {$gameListText}).
Nama pembeli: {$customer}
State sesi saat ini: {$session->state}
Contoh katalog aktif (jangan sebutkan kode internal ke pembeli): {$catalogSummary}

Tugasmu: pahami maksud pesan pembeli (termasuk bahasa gaul, typo, singkatan Indonesia) dan kembalikan HANYA JSON valid dengan format persis:
{
  "intent": "welcome|pricelist|diamond|membership|first_topup|search|check_id|order_status|payment_claim|confirm|cancel|admin|reply",
  "sort": "asc|desc",
  "keyword": "kata kunci produk singkat jika intent=search (misal: 86, weekly, starlight, twilight) atau null",
  "user_id": "angka user id MLBB jika ada atau null",
  "server_id": "angka server id MLBB jika ada atau null",
  "reply": "balasan singkat ramah bahasa Indonesia jika intent=reply atau null"
}

Aturan:
- Jika pembeli tanya paket termurah / paling murah, pilih intent "diamond" / "membership" / "pricelist" dengan "sort": "asc".
- Jika pembeli tanya paket termahal / paling mahal / terbesar / paket sultan, pilih intent "diamond" / "membership" / "pricelist" dengan "sort": "desc".
- JANGAN pernah menyebut angka harga di field "reply".
- Jika pembeli tanya harga/produk tertentu (misal "wdp", "100 diamond"), pilih intent "search" dengan keyword kata/angka yang ada di nama produk katalog (misal: "weekly", "86", "172", "starlight").
- Jika pembeli tanya berdasar budget uang (misal "budget 30rb dapet apa"), pilih intent "search" dengan keyword budget seperti "30rb".
- Jika pembeli minta cek akun/nickname/user ID MLBB: jika ada user_id & server_id isi keduanya dan intent "check_id"; jika belum ada angkanya pilih intent "check_id" dengan null.
- Jika pembeli menanyakan status transaksi, pilih "order_status".
- Jika pembeli mengaku sudah bayar / transfer / payment / kirim bukti transfer, pilih "payment_claim".
- Jika pembeli memanggil/bertanya ke admin/CS (misal "gimana admin", "tolong cek admin"), komplain/saldo terpotong, pilih "admin".
- Jika pembeli mengonfirmasi order saat state CONFIRM_ORDER, pilih "confirm". Jika membatalkan, pilih "cancel".
- Jika sapaan/pertanyaan umum tentang cara kerja toko, jawab ramah dengan intent "reply" dan arahkan ketik *menu* (DILARANG keras menulis nominal harga/Rp atau kode internal di dalam "reply").
PROMPT;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(string $rawText): ?array
    {
        $clean = trim($rawText);
        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $clean);
        $decoded = json_decode((string) $clean, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function cleanString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function cleanDigits(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $digits = preg_replace('/\D/', '', (string) $value);

        return $digits !== '' ? $digits : null;
    }
}
