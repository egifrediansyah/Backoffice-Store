<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Collection;

class BotIntentParser
{
    private const ALIASES = [
        'wdp' => 'weekly',
        'sl' => 'starlight',
        'tp' => 'twilight',
        'wep' => 'weekly elite',
        'meb' => 'monthly epic',
    ];

    private const FILLER_WORDS = [
        'halo', 'hallo', 'hai', 'hi', 'helo', 'hello', 'permisi', 'punten',
        'assalamualaikum', 'pagi', 'siang', 'sore', 'malam',
        'harga', 'harganya', 'brp', 'berapa', 'brapa', 'ada', 'jual', 'ready', 'stok',
        'stock', 'min', 'mimin', 'admin', 'kak', 'ka', 'kaka', 'kakak', 'bang', 'bg',
        'bro', 'mas', 'mbak', 'om', 'gan', 'sis', 'dong', 'donk', 'deh', 'sih', 'ya',
        'yah', 'ga', 'gak', 'ngga', 'nggak', 'gk', 'g', 'kagak', 'yg', 'yang', 'mau',
        'mo', 'pengen', 'ingin', 'beli', 'order', 'pesan', 'pesen', 'topup', 'top',
        'up', 'isi', 'dm', 'diamond', 'diamonds', 'ml', 'mlbb', 'mobile', 'legends',
        'legend', 'paket', 'nominal', 'nya', 'nih', 'tuh', 'coba', 'tolong',
        'bisa', 'minta', 'lihat', 'liat', 'info', 'infonya', 'list', 'daftar', 'menu',
        'dulu', 'aja', 'saja', 'kah', 'apa', 'apakah', 'kalo', 'kalau',
        'tanya', 'nanya', 'bertanya', 'cek', 'untuk', 'buat', 'di', 'ke', 'itu', 'ini', 'lagi',
    ];

    public function normalize(string $text): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim(mb_strtolower($text)));

        return trim((string) $collapsed, " \t\n\r\0\x0B?!.,");
    }

    /** @return array{provider: string, account_number: string, account_holder: string}|null */
    public function parseRefundDestination(string $text): ?array
    {
        $parts = array_map('trim', explode('|', $text));
        if (count($parts) === 3) {
            [$provider, $accountNumber, $accountHolder] = $parts;
        } elseif (preg_match('/\A(.+?)\h+([0-9]{6,20})\h+(?:a\.?\h*n\.?|atas\h+nama)\h+(.+)\z/iu', trim($text), $matches) === 1
            || preg_match('/\A(GoPay|DANA|OVO|ShopeePay|LinkAja|BCA|BRI|BNI|BSI|Mandiri|CIMB Niaga|SeaBank|Jago)\h+([0-9]{6,20})\h+(.+)\z/iu', trim($text), $matches) === 1) {
            [, $provider, $accountNumber, $accountHolder] = $matches;
        } else {
            return null;
        }

        if (! preg_match("/\A[\p{L}\p{N} .&'()-]{1,60}\z/u", $provider)
            || ! preg_match('/\p{L}/u', $provider)
            || ! preg_match('/\A\d{6,20}\z/', $accountNumber)
            || ! preg_match("/\A[\p{L}\p{M} .’'(),-]{1,100}\z/u", $accountHolder)
            || ! preg_match('/\p{L}/u', $accountHolder)
            || preg_match('/\A(?:a\.?\h*n\.?|atas\h+nama)\z/iu', $accountHolder) === 1) {
            return null;
        }

        return ['provider' => $provider, 'account_number' => $accountNumber, 'account_holder' => $accountHolder];
    }

    /**
     * Parse Mobile Legends User ID & Server ID from flexible human messages.
     *
     * @return array{user_id: string, server_id: string}|null
     */
    public function parseGameAndServerId(string $input): ?array
    {
        $pattern = '/\b(\d{5,15})\b(?:\s*(?:[\(\-\/,:|]+\s*|(?:server|zone|sv|z)\s*(?:id)?\s*[:=]?\s*)|\s+)(\d{3,6})\b/i';

        if (preg_match($pattern, trim($input), $matches)) {
            return [
                'user_id' => $matches[1],
                'server_id' => $matches[2],
            ];
        }

        return null;
    }

    /**
     * Parse User ID / Player ID (with optional Server ID) according to the target game's ID format.
     *
     * @return array{user_id: string, server_id: string}|null
     */
    public function parseFlexibleGameAccount(string $gameName, string $input): ?array
    {
        $spec = Product::gameInputSpec($gameName);

        if ($spec['requires_server_id']) {
            return $this->parseGameAndServerId($input);
        }

        $trimmed = trim($input);
        $trimmed = (string) preg_replace('/^(?:player\s*id|user\s*id|riot\s*id|uid|id|akun)\s*[:=]?\s*/i', '', $trimmed);
        $trimmed = trim($trimmed);

        if ($trimmed === '') {
            return null;
        }

        $lower = $this->normalize($trimmed);
        if (
            $this->isCancelIntent($lower)
            || $this->isConfirmIntent($lower)
            || $this->isRejectIntent($lower)
            || $this->isAdminIntent($lower)
            || $this->isGuideIntent($lower)
            || $this->isPricelistIntent($lower)
            || $this->isSwitchGameIntent($lower)
            || $this->isChangeAccountIntent($lower)
            || $this->isNextPageIntent($lower)
            || $this->isPrevPageIntent($lower)
            || $this->extractInvoiceNo($trimmed) !== null
            || $this->extractRequestedPage($trimmed) !== null
        ) {
            return null;
        }

        if ($spec['numeric_only']) {
            if (preg_match('/^\d{5,20}$/', $trimmed) === 1) {
                return [
                    'user_id' => $trimmed,
                    'server_id' => '',
                ];
            }

            if (preg_match('/^(\d{5,20})(?:\s*(?:[\(\-\/,:|]+\s*|\s+))([A-Za-z0-9_-]{2,15})\)?$/', $trimmed, $matches) === 1) {
                return [
                    'user_id' => $matches[1],
                    'server_id' => $matches[2],
                ];
            }

            return null;
        }

        if (preg_match('/^([A-Za-z0-9_.\-#@]{3,40})(?:\s*(?:[\(\/,:|]+\s*|\s+))([A-Za-z0-9_-]{2,20})\)?$/', $trimmed, $matches) === 1) {
            return [
                'user_id' => $matches[1],
                'server_id' => $matches[2],
            ];
        }

        if (preg_match('/^[A-Za-z0-9_.\-#@]{3,40}$/', $trimmed) === 1) {
            return [
                'user_id' => $trimmed,
                'server_id' => '',
            ];
        }

        return null;
    }

    /**
     * Match any active game name from free-form text or known Indonesian gaming abbreviations.
     *
     * @param  Collection<int, string>  $activeGameNames
     */
    public function extractActiveGameFromText(string $text, Collection $activeGameNames): ?string
    {
        if ($activeGameNames->isEmpty()) {
            return null;
        }

        $lower = $this->normalize($text);
        if ($lower === '') {
            return null;
        }

        $clean = trim((string) preg_replace(
            '/\b(?:pilih|ganti|ubah|tukar|lihat|liat|tampilkan|buka|cek|menu|pricelist|list|daftar|harga|order|beli|topup|top|up|game|games)\b/iu',
            ' ',
            $lower
        ));
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));

        // 1. Exact game name match (whole text or after stripping command words)
        foreach ($activeGameNames as $gameName) {
            $gLower = mb_strtolower(trim($gameName));
            if ($lower === $gLower || ($clean !== '' && $clean === $gLower)) {
                return $gameName;
            }
        }

        // 2. Common short aliases mapped dynamically to whichever active games exist in DB
        $aliasPatterns = [
            '/^mobile\s*legends?$/i' => ['mobile legends', 'mlbb'],
            '/^(?:ml|mlbb)$/i' => ['mobile legends', 'mlbb'],
            '/^(?:pubg|pubgm|pubg\s*mobile)$/i' => ['pubg'],
            '/^(?:ff|free\s*fire|freefire)$/i' => ['free fire'],
            '/^(?:hok|honor\s*of\s*kings?)$/i' => ['honor of kings'],
            '/^(?:cod|codm|call\s*of\s*duty)$/i' => ['call of duty'],
            '/^(?:gi|genshin|genshin\s*impact)$/i' => ['genshin'],
            '/^(?:hsr|honkai|star\s*rail)$/i' => ['star rail', 'honkai'],
            '/^(?:val|valo|valorant)$/i' => ['valorant'],
            '/^(?:aov|arena\s*of\s*valor)$/i' => ['arena of valor'],
            '/^(?:pb|point\s*blank)$/i' => ['point blank'],
            '/^(?:rb|rbx|roblox)$/i' => ['roblox'],
            '/^(?:mcgg|magic\s*chess)$/i' => ['magic chess'],
        ];

        $candidates = array_values(array_filter(array_unique([$clean, $lower]), fn (string $v): bool => $v !== ''));

        foreach ($candidates as $candidate) {
            foreach ($aliasPatterns as $regex => $needles) {
                if (preg_match($regex, $candidate) === 1) {
                    foreach ($activeGameNames as $gameName) {
                        $gLower = mb_strtolower($gameName);
                        foreach ($needles as $needle) {
                            if (str_contains($gLower, $needle)) {
                                return $gameName;
                            }
                        }
                    }
                }
            }
        }

        // 3. Generic substring/prefix match for any new game added later from VIPayment
        if ($clean !== '' && mb_strlen($clean) >= 3 && ! in_array($clean, ['diamond', 'diamonds', 'membership', 'member', 'pass', 'first', 'first topup'], true)) {
            foreach ($activeGameNames as $gameName) {
                $gLower = mb_strtolower(trim($gameName));
                if (str_contains($gLower, $clean) || preg_match('/\b'.preg_quote($gLower, '/').'\b/iu', $lower) === 1) {
                    return $gameName;
                }
            }
        }

        // 4. Keyword cues embedded inside phrases like "harga uc pubg" or "beli dm ff"
        foreach ($activeGameNames as $gameName) {
            $gLower = mb_strtolower(trim($gameName));
            if (preg_match('/\b'.preg_quote($gLower, '/').'\b/iu', $lower) === 1) {
                return $gameName;
            }
        }

        foreach ([
            '/\b(?:pubg|pubgm)\b/i' => 'pubg',
            '/\b(?:mlbb|mobile\s*legends?)\b/i' => 'mobile legends',
            '/\b(?:free\s*fire|freefire|ff)\b/i' => 'free fire',
            '/\b(?:honor\s*of\s*kings|hok)\b/i' => 'honor of kings',
            '/\b(?:genshin)\b/i' => 'genshin',
            '/\b(?:valorant)\b/i' => 'valorant',
            '/\b(?:roblox|robux)\b/i' => 'roblox',
        ] as $regex => $needle) {
            if (preg_match($regex, $lower) === 1) {
                foreach ($activeGameNames as $gameName) {
                    if (str_contains(mb_strtolower($gameName), $needle)) {
                        return $gameName;
                    }
                }
            }
        }

        return null;
    }

    public function extractMenuNumber(string $text): ?string
    {
        $clean = $this->normalize($text);

        if (preg_match('/^(?:(?:nomor|nomer|no|angka|pilih|pilihan|paket|order|beli|mau|yang|yg)\s*)*#?(\d{1,3})(?:\s*(?:kak|ka|min|dong|ya|aja))?$/iu', $clean, $matches)) {
            return $matches[1];
        }

        return null;
    }

    public function extractInvoiceNo(string $text): ?string
    {
        if (preg_match('/\b(inv-[a-z0-9-]+)\b/i', $text, $matches)) {
            return strtoupper($matches[1]);
        }

        return null;
    }

    public function extractRequestedPage(string $text): ?int
    {
        if (preg_match('/^(?:pricelist|menu|list|daftar|harga|hal|halaman|page)\s+(\d+)$/i', $this->normalize($text), $matches)) {
            return max(1, (int) $matches[1]);
        }

        return null;
    }

    /**
     * @return array{user_id: string, server_id: string, product_code: string, quantity: int}|null
     */
    public function extractFastTrackOrder(string $text): ?array
    {
        if (preg_match('/^ml\s+(\d{5,15})\s+(\d{3,6})\s+([a-z0-9_-]+)(?:\s+(?:x\s*(\d{1,2})|(\d{1,2})\s*x))?$/i', trim($text), $matches)) {
            $rawQty = $matches[4] ?? $matches[5] ?? '1';

            return [
                'user_id' => $matches[1],
                'server_id' => $matches[2],
                'product_code' => $matches[3],
                'quantity' => max(1, (int) $rawQty),
            ];
        }

        return null;
    }

    public function isCancelIntent(string $lower): bool
    {
        return preg_match('/^(?:batal|batalkan|cancel|reset|ulang|ulangi|keluar|skip|gajadi|ga\s*jadi|gak\s*jadi|gk\s*jadi|ndak\s*jadi|tidak\s*jadi)(?:\b|\s|$)/iu', $lower) === 1;
    }

    public function isChangeAccountIntent(string $lower): bool
    {
        return preg_match('/^(?:ganti\s*(?:id|akun)|ubah\s*(?:id|akun)|tukar\s*akun)(?:\b|\s|$)/iu', $lower) === 1;
    }

    public function isSwitchGameIntent(string $lower): bool
    {
        if (in_array($lower, ['game', 'games', 'ganti game', 'ubah game', 'pilih game', 'tukar game', 'list game', 'daftar game', 'menu game', 'semua game'], true)) {
            return true;
        }

        return preg_match('/^(?:ganti|ubah|tukar|pilih)\s+game(?:\b|\s|$)/iu', $lower) === 1;
    }

    public function isMenuIntent(string $lower): bool
    {
        return $this->isPricelistIntent($lower) || $this->isSwitchGameIntent($lower);
    }

    public function isConfirmIntent(string $lower): bool
    {
        return preg_match('/^(?:ya+|iya+|iy|yes|yep|ok+|oke+|okey|mengerti|saya\s+mengerti|(?:ok|oke)\s*,?\s*saya\s+mengerti|paham|gas+|gaskeun|lanjut|lanjutkan|bayar|bener|benar|betul|cocok|sip+|siap+|deal|kirim\s*qris|buatkan|proses)(?:\s+(?:kak|ka|min|bang|bro|mas|dong|aja|lanjut))?$/iu', $lower) === 1;
    }

    public function isRejectIntent(string $lower): bool
    {
        return preg_match('/^(?:tidak|tidk|tdk|nggak|ngga|ga|gak|gk|no|nope|salah|keliru|bukan|ganti\s*(?:paket|item|nominal)|ubah\s*(?:paket|item|nominal)|pilih\s*ulang)(?:\s+(?:kak|ka|min|bang|bro|mas|dong|aja))?$/iu', $lower) === 1;
    }

    public function isRepeatOrderIntent(string $lower): bool
    {
        return preg_match('/^(?:beli\s+lagi|order\s+lagi|pesan\s+lagi|pesen\s+lagi|topup\s+lagi|repeat(?:\s+order)?|ulang\s+order|sama\s+(?:kayak|seperti)\s+tadi)(?:\s+(?:kak|ka|min|dong|aja))?$/iu', $lower) === 1;
    }

    /**
     * Extract explicit multiplier quantity (e.g. "2x", "x2", "qty 2", "2 pcs") without confusing diamond amounts.
     *
     * @return array{quantity: int, text: string}
     */
    public function extractQuantityAndCleanText(string $text): array
    {
        $trimmed = trim($text);
        $qty = 1;
        $cleaned = $trimmed;

        if (preg_match('/(?:^|\s)(\d{1,2})\s*x(?=\s|$)/i', $trimmed, $m)) {
            $qty = max(1, (int) $m[1]);
            $cleaned = trim((string) preg_replace('/(?:^|\s)\d{1,2}\s*x(?=\s|$)/i', ' ', $trimmed, 1));
        } elseif (preg_match('/(?:^|\s)x\s*(\d{1,2})(?=\s|$)/i', $trimmed, $m)) {
            $qty = max(1, (int) $m[1]);
            $cleaned = trim((string) preg_replace('/(?:^|\s)x\s*\d{1,2}(?=\s|$)/i', ' ', $trimmed, 1));
        } elseif (preg_match('/(?:^|\s)(?:qty|jumlah)\s*[:=]?\s*(\d{1,2})(?=\s|$)/i', $trimmed, $m)) {
            $qty = max(1, (int) $m[1]);
            $cleaned = trim((string) preg_replace('/(?:^|\s)(?:qty|jumlah)\s*[:=]?\s*\d{1,2}(?=\s|$)/i', ' ', $trimmed, 1));
        } elseif (preg_match('/(?:^|\s)(\d{1,2})\s*(?:pcs|kali|biji|buah)(?=\s|$)/i', $trimmed, $m)) {
            $qty = max(1, (int) $m[1]);
            $cleaned = trim((string) preg_replace('/(?:^|\s)\d{1,2}\s*(?:pcs|kali|biji|buah)(?=\s|$)/i', ' ', $trimmed, 1));
        } elseif (preg_match('/(?:^|\s)(?:beli|order|pesan|pesen|mau)?\s*(\d{1,2})\s+(wdp|weekly|starlight|twilight|weekly\s+elite|monthly\s+epic|pass)\b/i', $trimmed, $m)) {
            $qty = max(1, (int) $m[1]);
            $cleaned = trim((string) preg_replace('/\b\d{1,2}\s+(?=(?:wdp|weekly|starlight|twilight|weekly\s+elite|monthly\s+epic|pass)\b)/i', '', $trimmed, 1));
        }

        $cleaned = trim((string) preg_replace('/\s+/u', ' ', $cleaned));

        return [
            'quantity' => $qty,
            'text' => $cleaned !== '' ? $cleaned : $trimmed,
        ];
    }

    public function isAdminIntent(string $lower): bool
    {
        if (in_array($lower, ['admin', 'cs'], true)) {
            return true;
        }

        return preg_match('/\b(?:hubungi\s+(?:admin|cs)|bicara\s+(?:sama|dengan)\s+(?:admin|cs)|minta\s+(?:admin|cs)|panggil\s+(?:admin|cs)|komplain|keluhan|refund|saldo\s+kepotong|diamond\s+belum\s+masuk|belum\s+masuk\s+juga|error\s+terus|kendala\s+transaksi)\b/iu', $lower) === 1
            || preg_match('/\b(?:gimana|bagaimana|halo+|hai+|permisi|tolong|mohon|bantu|mana)\b.*\b(?:admin|cs)\b/iu', $lower) === 1
            || preg_match('/\b(?:admin|cs)\b.*\b(?:gimana|cek|dicek|di\s*cek|balas|tolong|bantu|mana|proses)\b/iu', $lower) === 1;
    }

    public function isThanksIntent(string $lower): bool
    {
        return preg_match('/^(?:makasih|makasi|terima\s*kasih|trims|thanks|thank\s*you|tq|thx|oke\s+makasih|siap\s+makasih)(?:\b|\s|$)/iu', $lower) === 1;
    }

    public function isGuideIntent(string $lower): bool
    {
        if (in_array($lower, ['format', 'help', 'cara', 'bantuan', 'panduan'], true)) {
            return true;
        }

        return preg_match('/\b(?:cara\s+(?:order|beli|topup|pakai|bayar)|gimana\s+(?:cara|order|beli|topup|caranya)|bagaimana\s+cara|bingung|panduan|format\s+(?:order|chat|bot))\b/iu', $lower) === 1;
    }

    public function isGreetingIntent(string $lower): bool
    {
        return preg_match(
            '/^(?:halo+|hallo+|hai+|hi+|helo+|hello+|p+|permisi|punten|assalamualaikum|assalamu\'?alaikum|selamat\s+(?:pagi|siang|sore|malam)|pagi|siang|sore|malam|tes|test)(?:\b|\s|$)/iu',
            $lower
        ) === 1;
    }

    public function isCheckIdIntent(string $lower): bool
    {
        if (preg_match('/^(?:cek\s*id|cekid)\b/i', $lower) === 1) {
            return true;
        }

        if (preg_match('/\b(?:cek(?:in|an)?|lihat|liat|periksa|tes|test)\s+(?:dulu\s+)?(?:user\s*id|userid|user\s*ku|userku|user|akun\s*ku|akunku|akun|id\s*ku|idku|id|nick(?:name)?|username)\b/iu', $lower) === 1) {
            return true;
        }

        return preg_match('/\b(?:nick(?:name)?|username|(?:user|akun|id)\s*(?:ku|aku|saya|ml|mlbb)?)\b.*\b(?:cek|cekin|cekan|bener|benar|apa|bisa|valid)\b/iu', $lower) === 1;
    }

    public function isPaymentInfoIntent(string $lower): bool
    {
        return preg_match('/\b(?:bayar(?:nya)?\s+(?:pake|pakai|via|lewat)|pembayaran(?:nya)?|metode\s+bayar|qris|dana|ovo|gopay|shopeepay|transfer|bank|bca|bri|mandiri|ewallet|e-wallet)\b/iu', $lower) === 1;
    }

    public function isProcessInfoIntent(string $lower): bool
    {
        return preg_match('/\b(?:berapa\s+lama|brp\s+lama|lama\s+(?:ga|gak|masuk)|proses(?:nya)?\s+(?:lama|cepet|cepat|berapa)|aman\s+(?:ga|gak)|legal\s+(?:ga|gak)|buka\s+24\s*jam)\b/iu', $lower) === 1;
    }

    public function isPaymentClaimIntent(string $lower): bool
    {
        return preg_match(
            '/\b(?:(?:sudah|udah|udh|sdh|barusan|baru\s+aja|done|telah)\s+(?:(?:ku|aku|saya|sy|gue|gw|kami|di|ter)\s*)?(?:bayar|dibayar|terbayar|membayar|transfer|ditransfer|tf|kirim|dikirim|scan|lunas|pelunasan|payment|pay|paid)|bukti\s*(?:tf|transfer|bayar|pembayaran|payment)|pembayaran\s+(?:sukses|berhasil|selesai|lunas))\b/iu',
            $lower
        ) === 1;
    }

    /**
     * Extract rupiah amounts mentioned in a payment claim message (e.g. "nominal 2.448 dan 18.728").
     *
     * @return array<int, int>
     */
    public function extractPaymentAmounts(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $amounts = [];

        if (preg_match_all('/(?:rp\.?\s*|idr\s*)?(\d{1,3}(?:[.,]\d{3})+|\d{4,7})\b/i', $text, $matches)) {
            foreach ($matches[1] as $raw) {
                $value = (int) preg_replace('/\D/', '', $raw);
                if ($value >= 1000 && $value <= 50000000) {
                    $amounts[] = $value;
                }
            }
        }

        return array_values(array_unique($amounts));
    }

    public function isLatestOrderStatusIntent(string $lower): bool
    {
        return preg_match('/\b(?:cek\s+(?:order|pesanan|transaksi|status)|status\s+(?:order|pesanan|transaksi|pembayaran)|pesanan\s*(?:ku|aku|saya)?\s+(?:gimana|sudah|udah)|(?:sudah|udah)\s+(?:masuk|diproses|selesai)\s+(?:belum|blm)|kapan\s+masuk)\b/iu', $lower) === 1;
    }

    public function isNextPageIntent(string $lower): bool
    {
        return preg_match('/^(?:next|lanjut\s*(?:list|hal|halaman)?|berikutnya|selanjutnya|halaman\s*(?:berikutnya|selanjutnya)|ada\s+lagi|lainnya)$/iu', $lower) === 1;
    }

    public function isPrevPageIntent(string $lower): bool
    {
        return preg_match('/^(?:prev|previous|sebelumnya|halaman\s*sebelumnya|back|kembali)$/iu', $lower) === 1;
    }

    public function isPricelistIntent(string $lower): bool
    {
        if (in_array($lower, ['menu', 'topup', 'ml', 'pricelist', 'list', 'harga', 'daftar', 'beli', 'order'], true)) {
            return true;
        }

        return preg_match('/\b(?:lihat|liat|minta|mau|tampilkan|cek|buka|ganti|ubah|pilih\s+ulang)\s+(?:menu|pricelist|daftar\s*harga|list\s*harga|paket|harga)|^(?:daftar\s*harga|list\s*harga|list\s*diamond|harga\s*diamond|harga\s*topup|ganti\s*paket|ubah\s*paket|mau\s*(?:beli|order|topup)(?:\s+mlbb|\s+ml|\s+diamond)?)\b/iu', $lower) === 1;
    }

    public function detectCategoryFilter(string $lower): ?string
    {
        if (in_array($lower, ['diamond', 'dm'], true) || preg_match('/\b(?:list|daftar|harga|paket|menu)\s+(?:diamond|dm)\b/iu', $lower) === 1) {
            return 'diamond';
        }

        if (in_array($lower, ['membership', 'member', 'pass'], true) || preg_match('/\b(?:list|daftar|harga|paket|menu)\s+(?:membership|member|pass|weekly)\b/iu', $lower) === 1) {
            return 'membership';
        }

        if (
            in_array($lower, ['first', 'first topup', 'first top up', 'first recharge', 'pengisian pertama', '2x', 'double diamond'], true)
            || preg_match('/\b(?:list|daftar|harga|paket|menu)?\s*(?:first\s*top\s*up|first\s*recharge|pengisian\s*pertama)\b/iu', $lower) === 1
        ) {
            return 'first_topup';
        }

        return null;
    }

    public function extractSearchKeyword(string $text, bool $explicitOnly = false): ?string
    {
        $trimmed = trim($text);

        if (preg_match('/^(?:cari|search|find)\s+(.+)$/iu', $trimmed, $matches)) {
            $keyword = $this->normalizeSearchTerm($matches[1]);

            return $keyword !== '' ? $keyword : null;
        }

        if ($explicitOnly || $this->parseGameAndServerId($trimmed) !== null) {
            return null;
        }

        $lower = $this->normalize($text);

        $looksLikeProductQuery = preg_match('/\b(?:harga|brp|berapa|brapa|ready|stok|stock|beli|cari|butuh|promo|termurah)\b/iu', $lower) === 1
            || preg_match('/\b(?:ada|mau)\s+(?:\d+|wdp|weekly|starlight|twilight|elite|epic|bundle|pass)\b/iu', $lower) === 1
            || preg_match('/\b(?:wdp|weekly|starlight|twilight|elite|epic|bundle|pass|\d+\s*(?:dm|diamond|diamonds|uc|cp|vp|robux|coins|token|tokens|points))\b/iu', $lower) === 1;

        if (! $looksLikeProductQuery) {
            return null;
        }

        return $this->extractMeaningfulKeyword($lower);
    }

    private function extractMeaningfulKeyword(string $lower): ?string
    {
        $tokens = preg_split('/\s+/u', $lower) ?: [];
        $kept = [];

        foreach ($tokens as $token) {
            $clean = trim($token, "?!.,:;\"'()[]");
            if (
                $clean === ''
                || in_array($clean, self::FILLER_WORDS, true)
                || preg_match('/^(?:\d{1,2}x|x\d{1,2}|pcs|qty)$/i', $clean) === 1
            ) {
                continue;
            }

            if (preg_match('/^(\d+)(?:dm|diamond|diamonds|uc|cp|vp|robux)$/i', $clean, $m)) {
                $clean = $m[1];
            }

            $kept[] = self::ALIASES[$clean] ?? $clean;
        }

        $result = trim(implode(' ', $kept));

        return $result !== '' ? $result : null;
    }

    private function normalizeSearchTerm(string $raw): string
    {
        $clean = $this->normalize($raw);

        return self::ALIASES[$clean] ?? $clean;
    }
}
