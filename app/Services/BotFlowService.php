<?php

namespace App\Services;

use App\Jobs\SendWhatsappJob;
use App\Models\AppSetting;
use App\Models\BotSession;
use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class BotFlowService
{
    private const MAX_QUANTITY_PER_ORDER = 5;

    public function __construct(
        private VipaymentService $vipayment,
        private VipaymentStatusSyncService $statusSync,
        private TripayService $tripay,
        private ManualQrisService $manualQris,
        private BotIntentParser $intent,
        private GeminiAssistantService $gemini,
        private AdminAlertService $adminAlert,
        private PaymentVerificationService $paymentVerification,
        private FintarSandboxService $fintarSandbox,
    ) {}

    public function handleIncomingMessage(
        string $phone,
        string $rawMessage,
        ?string $customerName = null,
        ?string $targetInvoiceNo = null,
        bool $authenticatedGateway = false,
    ): void {
        $session = BotSession::query()->firstOrCreate(
            ['phone' => $phone],
            ['state' => BotSession::STATE_IDLE, 'customer_name' => $customerName]
        );

        if ($customerName && $session->customer_name !== $customerName) {
            $session->update(['customer_name' => $customerName]);
        }

        if ($session->is_bot_paused) {
            $autoResumeMinutes = max(0, (int) (AppSetting::getValue('bot_auto_resume_minutes') ?? config('services.whatsapp.bot_auto_resume_minutes', 120)));

            if ($autoResumeMinutes > 0 && $session->paused_at !== null && $session->paused_at->lte(now()->subMinutes($autoResumeMinutes))) {
                $session->update([
                    'is_bot_paused' => false,
                    'paused_at' => null,
                ]);
            } else {
                return;
            }
        }

        if ($session->isExpired()) {
            $session->resetState();
        }

        $text = trim($rawMessage);
        $lower = $this->intent->normalize($text);

        if ($lower === '') {
            return;
        }

        if (AppSetting::getValue('bot_maintenance_mode', '0') === '1' && ! $this->intent->isAdminIntent($lower)) {
            $this->reply($session->phone, $this->maintenanceMessage());

            return;
        }

        if ($this->fintarSandbox->handleMessage($session->phone, $text, $authenticatedGateway)) {
            return;
        }

        if ($this->handlePriorityCommands($session, $text, $lower, $targetInvoiceNo)) {
            return;
        }

        if ($this->handleStateSpecificInput($session, $text, $lower)) {
            return;
        }

        if ($this->handleNaturalIntents($session, $text, $lower, $targetInvoiceNo)) {
            return;
        }

        match ($session->state) {
            BotSession::STATE_SELECT_GAME => $this->handleGameSelection($session, $text),
            BotSession::STATE_SELECT_PRODUCT => $this->handleProductSelection($session, $text),
            BotSession::STATE_AWAITING_CHECK_ID => $this->handleCheckIdInput($session, $text),
            BotSession::STATE_AWAITING_GAME_ID => $this->handleGameIdInput($session, $text),
            BotSession::STATE_CONFIRM_ORDER => $this->handleOrderConfirmation($session, $text, $lower),
            default => $this->handleIdleFallback($session, $text, $targetInvoiceNo),
        };
    }

    private function handlePriorityCommands(BotSession $session, string $text, string $lower, ?string $targetInvoiceNo): bool
    {
        if ($this->intent->isCancelIntent($lower)) {
            $session->resetState();
            $singleGame = $this->singleActiveBotGame();

            if ($this->activeBotGames()->isEmpty()) {
                $this->reply($session->phone, "Sesi dibatalkan.\n\n".$this->maintenanceMessage());

                return true;
            }

            $targetHint = $singleGame ? "mulai order *{$singleGame}*" : 'pilih game & mulai order';
            $this->reply($session->phone, "Sesi dibatalkan. Ketik *menu* kapan saja untuk {$targetHint}.");

            return true;
        }

        if ($session->state === BotSession::STATE_AWAITING_REFUND_ACCOUNT && ! $this->intent->isAdminIntent($lower)) {
            $this->handleRefundAccountInput($session, $text, $targetInvoiceNo);

            return true;
        }

        if ($this->handleFailedOrderChoiceInput($session, $text, $lower, $targetInvoiceNo)) {
            return true;
        }

        if ($this->intent->isAdminIntent($lower)) {
            $this->notifyAdminTakeoverPending($session, $text);

            return true;
        }

        if ($this->intent->isSwitchGameIntent($lower)) {
            $this->sendGameSelectionMenu($session);

            return true;
        }

        if ($fastTrack = $this->intent->extractFastTrackOrder($text)) {
            $product = Product::active()->forBot()->whereRaw('LOWER(code) = ?', [mb_strtolower($fastTrack['product_code'])])->first();

            if (! $product) {
                $this->reply($session->phone, "Kode produk *{$fastTrack['product_code']}* tidak ditemukan/sedang nonaktif. Ketik *menu* untuk lihat daftar produk.");

                return true;
            }

            $this->validateAndAskConfirmation(
                $session,
                $product,
                $fastTrack['user_id'],
                $fastTrack['server_id'],
                $fastTrack['quantity'],
            );

            return true;
        }

        if ($invoiceNo = $this->intent->extractInvoiceNo($text)) {
            $this->replyOrderStatus($session->phone, $invoiceNo);

            return true;
        }

        if ($this->intent->isChangeAccountIntent($lower)) {
            $targetGame = $this->currentSelectedGame($session) ?? $this->singleActiveBotGame() ?? 'Mobile Legends';

            if (Product::isMlbbGame($targetGame)) {
                $this->promptForAccountVerification($session, ['action' => 'menu', 'game' => $targetGame], changeAccount: true);

                return true;
            }

            $this->clearSavedGameAccount($session, $targetGame);
            $spec = Product::gameInputSpec($targetGame);

            if ($session->state === BotSession::STATE_AWAITING_GAME_ID || $session->state === BotSession::STATE_CONFIRM_ORDER) {
                $product = Product::active()->find($session->context['product_id'] ?? null);
                if ($product) {
                    $qty = max(1, (int) ($session->context['quantity'] ?? 1));
                    $this->promptForNonMlbbGameId($session, $product, $qty);

                    return true;
                }
            }

            $this->reply($session->phone, "🔄 {$spec['id_label']} *{$targetGame}* sebelumnya telah di-reset.\nKetik *menu* atau pilih paket untuk memasukkan ID baru ya.");

            return true;
        }

        if ($this->intent->isCheckIdIntent($lower)) {
            $parsed = $this->intent->parseGameAndServerId($text);

            if (! $parsed) {
                $session->update([
                    'state' => BotSession::STATE_AWAITING_CHECK_ID,
                    'context' => null,
                    'expires_at' => now()->addMinutes(10),
                ]);
                $this->reply($session->phone, "Bisa kak! Langsung kirim saja *User ID & Server ID* MLBB kamu.\nContoh: `12345678 2021` atau `12345678(2021)`");

                return true;
            }

            $this->handleVerifiedAccountInput($session, $parsed['user_id'], $parsed['server_id'], showMenuAfter: false);

            return true;
        }

        if ($explicitKeyword = $this->intent->extractSearchKeyword($text, explicitOnly: true)) {
            $this->handleSearchIntent($session, $explicitKeyword, $text);

            return true;
        }

        if ($requestedPage = $this->intent->extractRequestedPage($text)) {
            $category = $session->context['menu_category'] ?? null;
            $sort = $session->context['menu_sort'] ?? 'asc';
            $targetGame = $this->currentSelectedGame($session) ?? $this->singleActiveBotGame();

            if ($targetGame !== null) {
                $this->enterGameMenuFlow($session, $targetGame, category: $category, page: $requestedPage, sort: $sort);
            } else {
                $this->sendGameSelectionMenu($session);
            }

            return true;
        }

        if ($session->state === BotSession::STATE_SELECT_PRODUCT && $this->intent->isNextPageIntent($lower)) {
            $currentPage = (int) ($session->context['menu_page'] ?? 1);
            $category = $session->context['menu_category'] ?? null;
            $sort = $session->context['menu_sort'] ?? 'asc';
            $targetGame = $this->currentSelectedGame($session) ?? $this->singleActiveBotGame() ?? 'Mobile Legends';
            $this->sendProductMenu($session, category: $category, page: $currentPage + 1, sort: $sort, gameName: $targetGame);

            return true;
        }

        if ($session->state === BotSession::STATE_SELECT_PRODUCT && $this->intent->isPrevPageIntent($lower)) {
            $currentPage = (int) ($session->context['menu_page'] ?? 1);
            $category = $session->context['menu_category'] ?? null;
            $sort = $session->context['menu_sort'] ?? 'asc';
            $targetGame = $this->currentSelectedGame($session) ?? $this->singleActiveBotGame() ?? 'Mobile Legends';
            $this->sendProductMenu($session, category: $category, page: max(1, $currentPage - 1), sort: $sort, gameName: $targetGame);

            return true;
        }

        return false;
    }

    private function handleStateSpecificInput(BotSession $session, string $text, string $lower): bool
    {
        if ($session->state === BotSession::STATE_SELECT_GAME) {
            if ($matchedGame = $this->resolveGameFromSelectionInput($session, $text)) {
                $this->enterGameMenuFlow($session, $matchedGame);

                return true;
            }

            if ($this->intent->extractMenuNumber($text) !== null) {
                $this->reply($session->phone, 'Nomor game tidak ada di daftar. Balas *angka* game yang tersedia, ketik *nama game*, atau *batal*.');

                return true;
            }
        }

        if ($session->state === BotSession::STATE_SELECT_PRODUCT) {
            $parsedQty = $this->intent->extractQuantityAndCleanText($text);
            $cleanedText = $parsedQty['text'];
            $quantity = $parsedQty['quantity'];

            if ($this->intent->extractMenuNumber($cleanedText) !== null) {
                $this->handleProductSelection($session, $cleanedText, $quantity);

                return true;
            }

            if (Product::active()->forBot()->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($cleanedText))])->exists()) {
                $this->handleProductSelection($session, $cleanedText, $quantity);

                return true;
            }

            $activeNames = $this->activeBotGames()->pluck('name');
            $currentGame = $this->currentSelectedGame($session);
            $switchedGame = $this->intent->extractActiveGameFromText($text, $activeNames);
            if ($switchedGame !== null && ($currentGame === null || strcasecmp($switchedGame, $currentGame) !== 0)) {
                $this->enterGameMenuFlow($session, $switchedGame);

                return true;
            }
        }

        if ($session->state === BotSession::STATE_AWAITING_CHECK_ID && $this->intent->parseGameAndServerId($text) !== null) {
            $this->handleCheckIdInput($session, $text);

            return true;
        }

        if ($session->state === BotSession::STATE_AWAITING_GAME_ID) {
            $product = Product::active()->find($session->context['product_id'] ?? null);
            $targetGame = $product?->effectiveGameName()
                ?? ($session->context['selected_game'] ?? $this->singleActiveBotGame() ?? 'Mobile Legends');

            if ($this->intent->parseFlexibleGameAccount($targetGame, $text) !== null) {
                $this->handleGameIdInput($session, $text);

                return true;
            }
        }

        if ($session->state === BotSession::STATE_CONFIRM_ORDER) {
            $product = Product::active()->find($session->context['product_id'] ?? null);
            $targetGame = $product?->effectiveGameName()
                ?? ($session->context['selected_game'] ?? $this->singleActiveBotGame() ?? 'Mobile Legends');

            if (
                $this->intent->isConfirmIntent($lower)
                || $this->intent->isRejectIntent($lower)
                || $this->intent->parseFlexibleGameAccount($targetGame, $text) !== null
            ) {
                $this->handleOrderConfirmation($session, $text, $lower);

                return true;
            }
        }

        return false;
    }

    private function handleNaturalIntents(BotSession $session, string $text, string $lower, ?string $targetInvoiceNo = null): bool
    {
        if ($this->intent->isPaymentClaimIntent($lower)) {
            $this->handlePaymentClaim($session->phone, targetInvoiceNo: $targetInvoiceNo, caption: $text);

            return true;
        }

        if ($this->intent->isRepeatOrderIntent($lower)) {
            $this->handleRepeatOrder($session);

            return true;
        }

        if ($this->intent->isLatestOrderStatusIntent($lower)) {
            $this->replyLatestOrderStatus($session->phone);

            return true;
        }

        if ($this->intent->isGuideIntent($lower)) {
            $this->sendFormatGuide($session);

            return true;
        }

        if ($this->intent->isPaymentInfoIntent($lower)) {
            $this->reply(
                $session->phone,
                <<<'MESSAGE'
                💳 *METODE PEMBAYARAN*
                ━━━━━━━━━━━━━━━━

                Pembayaran melalui *QRIS*, mendukung DANA, OVO, GoPay, ShopeePay, LinkAja, dan Mobile Banking yang mendukung QRIS.

                📌 *CARA PEMBAYARAN*

                ① Pilih paket top up yang diinginkan.
                ② Scan kode QRIS yang diberikan.
                ③ Masukkan nominal sesuai tagihan, termasuk kode unik.
                ④ Pastikan nominal sudah benar sebelum melakukan pembayaran.
                ⑤ Setelah berhasil, lakukan konfirmasi pembayaran dan tunggu proses verifikasi.

                ⚠️ *PENTING*
                • Jangan membulatkan atau mengubah nominal pembayaran.
                • Simpan bukti pembayaran hingga pesanan selesai.
                • Jika pembayaran belum terverifikasi, jangan melakukan pembayaran ulang.

                ⚡ Mudah, praktis, dan cepat!

                Ketik *menu* untuk mulai memilih paket top up favoritmu. 💎
                MESSAGE
            );

            return true;
        }

        if ($this->intent->isProcessInfoIntent($lower)) {
            $this->reply(
                $session->phone,
                "⚡ *{ PROSES & KEAMANAN }*\n"
                ."━━━━━━━━━━━━━━━━\n"
                ."𖹭 Proses cepat & otomatis 24 jam (±1–10 detik setelah pembayaran dikonfirmasi).\n"
                ."𖹭 Legal 100%, aman tanpa login akun.\n\n"
                .'Ketik *menu* untuk mulai order ya! 🎮'
            );

            return true;
        }

        $activeGames = $this->activeBotGames();
        $activeNames = $activeGames->pluck('name');
        $gameHint = $this->intent->extractActiveGameFromText($text, $activeNames);

        $categoryGame = $gameHint
            ?? $this->currentSelectedGame($session)
            ?? $activeNames->first();
        $category = collect($activeGames->firstWhere('name', $categoryGame)['categories'] ?? [])
            ->first(fn (string $key): bool => in_array($lower, [$key, $this->categoryCommand($key)], true));

        if ($category === null && ($keyword = $this->intent->extractSearchKeyword($text))) {
            $this->handleSearchIntent($session, $keyword, $text);

            return true;
        }

        if ($category ??= $this->intent->detectCategoryFilter($lower)) {
            $targetGame = $categoryGame;

            if ($targetGame !== null) {
                $this->enterGameMenuFlow($session, $targetGame, category: $category, page: 1);
            } else {
                $this->sendGameSelectionMenu($session);
            }

            return true;
        }

        if ($gameHint !== null) {
            $this->enterGameMenuFlow($session, $gameHint);

            return true;
        }

        if ($this->intent->isPricelistIntent($lower)) {
            if ($activeGames->isEmpty()) {
                $this->sendGameSelectionMenu($session);

                return true;
            }

            if ($activeGames->count() === 1) {
                $onlyGame = $activeNames->first();
                $this->enterGameMenuFlow($session, (string) $onlyGame);

                return true;
            }

            if ($lower === 'ml') {
                $mlGame = $activeNames->first(fn (string $g): bool => Product::isMlbbGame($g));
                if ($mlGame !== null) {
                    $this->enterGameMenuFlow($session, $mlGame);

                    return true;
                }
            }

            $this->sendGameSelectionMenu($session);

            return true;
        }

        if ($this->intent->isThanksIntent($lower)) {
            $this->reply($session->phone, 'Sama-sama kak! 😊 Jika ingin order lagi kapan saja, tinggal ketik *menu* ya.');

            return true;
        }

        if ($this->intent->isGreetingIntent($lower)) {
            $session->resetState();
            $this->sendWelcomeGuide($session);

            return true;
        }

        return false;
    }

    /**
     * @return Collection<int, array{name: string, product_count: int, min_price: int, categories: array<int, string>}>
     */
    private function activeBotGames(): Collection
    {
        return Product::botActiveGames();
    }

    private function singleActiveBotGame(): ?string
    {
        $games = $this->activeBotGames();

        return $games->count() === 1 ? (string) $games->first()['name'] : null;
    }

    private function currentSelectedGame(BotSession $session): ?string
    {
        $selected = trim((string) ($session->context['selected_game'] ?? ''));

        if ($selected !== '' && Product::active()->forBot()->forGame($selected)->exists()) {
            return $selected;
        }

        return $this->singleActiveBotGame();
    }

    private function enterGameMenuFlow(
        BotSession $session,
        string $gameName,
        ?string $category = null,
        int $page = 1,
        string $sort = 'asc',
    ): void {
        if (Product::isMlbbGame($gameName)) {
            $this->ensureVerifiedAccountThenShowMenu($session, category: $category, page: $page, sort: $sort, gameName: $gameName);

            return;
        }

        $this->sendProductMenu($session, category: $category, page: $page, sort: $sort, gameName: $gameName);
    }

    private function sendGameSelectionMenu(BotSession $session): void
    {
        $games = $this->activeBotGames();

        if ($games->isEmpty()) {
            $session->resetState(preserveVerifiedAccount: true);
            $this->reply($session->phone, $this->maintenanceMessage());

            return;
        }

        if ($games->count() === 1) {
            $this->enterGameMenuFlow($session, $games->first()['name']);

            return;
        }

        $storeName = $this->storeName();
        $lines = [
            "🎮 *{$storeName} — PILIH GAME TOPUP*",
            '━━━━━━━━━━━━━━━━',
            "Balas *angka* atau ketik *nama game* untuk lihat pricelist 👇\n",
        ];

        $gameMap = [];
        $sampleAliases = [];

        foreach ($games->values() as $idx => $game) {
            $num = $idx + 1;
            $name = $game['name'];
            $minPrice = number_format((int) $game['min_price'], 0, ',', '.');
            $gameMap[(string) $num] = $name;
            $lines[] = "*{$num}.* *{$name}* · mulai Rp\u{00A0}{$minPrice}";

            if (count($sampleAliases) < 3) {
                $sampleAliases[] = Product::isMlbbGame($name) ? '*ml*' : '*'.mb_strtolower(Str::before($name, ' ')).'*';
            }
        }

        $lines[] = '';
        $lines[] = '━━━━━━━━━━━━━━━━';
        $lines[] = '🗒️ *Shortcut ::* Ketik langsung '.implode(' / ', $sampleAliases).' atau *cari 325*';
        $lines[] = '🗒️ `cek INV-XXXX` :: cek transaksi · *admin* :: chat CS';

        $context = array_filter([
            'game_map' => $gameMap,
            'verified_account' => $this->getVerifiedAccount($session),
            'saved_accounts' => $session->context['saved_accounts'] ?? null,
            'last_order' => $session->context['last_order'] ?? null,
        ]);

        $session->update([
            'state' => BotSession::STATE_SELECT_GAME,
            'context' => $context,
            'expires_at' => now()->addMinutes(20),
        ]);

        $this->reply($session->phone, implode("\n", $lines));
    }

    private function handleGameSelection(BotSession $session, string $text): void
    {
        if ($matchedGame = $this->resolveGameFromSelectionInput($session, $text)) {
            $this->enterGameMenuFlow($session, $matchedGame);

            return;
        }

        $this->reply($session->phone, 'Pilihan game tidak ditemukan. Balas *angka* dari daftar, ketik *nama game*, atau ketik *batal*.');
    }

    private function resolveGameFromSelectionInput(BotSession $session, string $text): ?string
    {
        $games = $this->activeBotGames();
        $activeNames = $games->pluck('name');
        $gameMap = $session->context['game_map'] ?? [];
        $menuNumber = $this->intent->extractMenuNumber($text);

        if ($menuNumber !== null && isset($gameMap[$menuNumber])) {
            $candidate = (string) $gameMap[$menuNumber];
            if ($activeNames->contains(fn (string $name): bool => strcasecmp($name, $candidate) === 0)) {
                return $candidate;
            }
        }

        return $this->intent->extractActiveGameFromText($text, $activeNames);
    }

    private function handleSearchIntent(BotSession $session, string $keyword, string $rawText = ''): void
    {
        $activeNames = $this->activeBotGames()->pluck('name');

        if ($activeNames->isEmpty()) {
            $session->resetState(preserveVerifiedAccount: true);
            $this->reply($session->phone, $this->maintenanceMessage());

            return;
        }

        $gameHint = $rawText !== '' ? $this->intent->extractActiveGameFromText($rawText, $activeNames) : null;
        $targetGame = $gameHint ?? $this->currentSelectedGame($session) ?? $this->singleActiveBotGame();

        if ($targetGame !== null) {
            if (Product::isMlbbGame($targetGame)) {
                if ($this->getVerifiedAccount($session) === null) {
                    $this->promptForAccountVerification($session, [
                        'action' => 'search',
                        'keyword' => $keyword,
                        'game' => $targetGame,
                    ]);

                    return;
                }

                if ($this->sendProductSearch($session, $keyword, silentWhenEmpty: $this->gemini->isEnabled(), gameName: $targetGame)) {
                    return;
                }

                if ($rawText !== '' && $this->handleAiFallback($session, $rawText)) {
                    return;
                }

                $this->reply($session->phone, "Produk dengan kata kunci *{$keyword}* tidak ditemukan di *{$targetGame}*. Ketik *menu* untuk lihat semua daftar harga ya.");

                return;
            }

            if ($this->sendProductSearch($session, $keyword, silentWhenEmpty: false, gameName: $targetGame)) {
                return;
            }

            return;
        }

        $globalMatches = $this->findMatchingBotProducts($keyword);
        $mlbbOnlyMatches = $globalMatches->isNotEmpty()
            && $globalMatches->every(fn (Product $p): bool => $p->isMlbb());

        if ($mlbbOnlyMatches && $this->getVerifiedAccount($session) === null) {
            $this->promptForAccountVerification($session, [
                'action' => 'search',
                'keyword' => $keyword,
                'game' => 'Mobile Legends',
            ]);

            return;
        }

        if ($this->sendProductSearch($session, $keyword, silentWhenEmpty: $this->gemini->isEnabled(), gameName: null)) {
            return;
        }

        if ($rawText !== '' && $this->handleAiFallback($session, $rawText)) {
            return;
        }

        $this->reply($session->phone, "Produk dengan kata kunci *{$keyword}* tidak ditemukan. Ketik *menu* untuk pilih game & lihat semua daftar harga ya.");
    }

    /**
     * @return Collection<int, Product>
     */
    private function findMatchingBotProducts(string $keyword, ?string $gameName = null, ?string $region = null): Collection
    {
        $baseQuery = fn () => Product::active()
            ->forBot()
            ->when($gameName !== null, fn ($q) => $q->forGame($gameName))
            ->when($region !== null, fn ($q) => $q->forRegion($region));

        $term = '%'.mb_strtolower($keyword).'%';
        $products = $baseQuery()
            ->where(function ($query) use ($term): void {
                $query->whereRaw('LOWER(code) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$term]);
            })
            ->limit(20)
            ->get();

        if ($products->isEmpty()) {
            $tokens = array_values(array_filter(
                preg_split('/\s+/u', mb_strtolower(trim($keyword))) ?: [],
                fn (string $t): bool => $t !== ''
            ));

            if (count($tokens) > 1) {
                $tokenQuery = $baseQuery();
                foreach ($tokens as $token) {
                    $tokenLike = '%'.$token.'%';
                    $tokenQuery->where(function ($q) use ($tokenLike): void {
                        $q->whereRaw('LOWER(code) LIKE ?', [$tokenLike])
                            ->orWhereRaw('LOWER(name) LIKE ?', [$tokenLike]);
                    });
                }

                $products = $tokenQuery->limit(20)->get();
            }
        }

        if ($products->isEmpty() && preg_match('/^(\d+)(?:rb|ribu|k)$/i', trim($keyword), $budgetMatch)) {
            $maxBudget = (int) $budgetMatch[1] * 1000;
            $products = $baseQuery()
                ->where('sell_price', '<=', $maxBudget)
                ->reorder()
                ->orderByDesc('sell_price')
                ->limit(10)
                ->get();
        }

        return $products;
    }

    private function ensureVerifiedAccountThenShowMenu(
        BotSession $session,
        ?string $category = null,
        int $page = 1,
        string $sort = 'asc',
        string $gameName = 'Mobile Legends',
    ): void {
        if (! Product::isMlbbGame($gameName)) {
            $this->sendProductMenu($session, category: $category, page: $page, sort: $sort, gameName: $gameName);

            return;
        }

        if ($this->getVerifiedAccount($session) !== null) {
            $this->sendProductMenu($session, category: $category, page: $page, sort: $sort, gameName: $gameName);

            return;
        }

        $this->promptForAccountVerification($session, [
            'action' => 'menu',
            'game' => $gameName,
            'category' => $category,
            'page' => $page,
            'sort' => $sort,
        ]);
    }

    private function ensureVerifiedAccountThenSearch(BotSession $session, string $keyword): void
    {
        $this->handleSearchIntent($session, $keyword);
    }

    /**
     * @param  array<string, mixed>  $afterCheck
     */
    private function promptForAccountVerification(BotSession $session, array $afterCheck, bool $changeAccount = false): void
    {
        $session->update([
            'state' => BotSession::STATE_AWAITING_CHECK_ID,
            'context' => array_filter([
                'after_check' => $afterCheck,
                'selected_game' => $afterCheck['game'] ?? 'Mobile Legends',
                'saved_accounts' => $session->context['saved_accounts'] ?? null,
                'last_order' => $session->context['last_order'] ?? null,
            ]),
            'expires_at' => now()->addMinutes(20),
        ]);

        $storeName = $this->storeName();

        if (! $changeAccount) {
            $storeTitle = mb_strtoupper($storeName);

            $this->reply(
                $session->phone,
                "🎮 *{$storeTitle}*\n"
                ."_MOBILE LEGENDS TOP UP_\n"
                ."━━━━━━━━━━━━━━━━━━\n\n"
                ."👋 Selamat datang di {$storeName}!\n\n"
                ."Silakan kirim *User ID & Server ID* akun Mobile Legends kamu untuk melihat daftar harga.\n\n"
                ."📌 *Contoh format:*\n"
                ."12345678 2021\n"
                ."atau\n"
                ."12345678(2021)\n\n"
                ."━━━━━━━━━━━━━━━━━━\n"
                ."*{$storeName}* — _Your Gaming Partner_"
            );

            return;
        }

        $this->reply(
            $session->phone,
            "🎮 *{$storeName} — GANTI AKUN MLBB*\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."Kirim *User ID & Server ID* akun baru kamu ya 👇\n"
            ."Contoh: `12345678 2021` atau `12345678(2021)`\n\n"
            .'🗒️ _Nickname & Region akan dicek otomatis supaya harga dan jalur topup sesuai akun kamu._'
        );
    }

    /**
     * @return array{game?: string, game_id: string, server_id: string, nickname: ?string, country: ?string, region: string}|null
     */
    private function getVerifiedAccount(BotSession $session): ?array
    {
        $account = $session->context['verified_account'] ?? null;

        if (! is_array($account) || empty($account['game_id']) || empty($account['server_id'])) {
            return null;
        }

        return $account;
    }

    /**
     * @return array{game: string, game_id: string, server_id: string, nickname: ?string, country: ?string, region: string}|null
     */
    private function getSavedGameAccount(BotSession $session, string $gameName): ?array
    {
        if (Product::isMlbbGame($gameName)) {
            return $this->getVerifiedAccount($session);
        }

        $savedAccounts = $session->context['saved_accounts'] ?? null;
        if (! is_array($savedAccounts)) {
            return null;
        }

        $key = mb_strtolower(trim($gameName));
        $account = $savedAccounts[$key] ?? null;

        if (! is_array($account) || trim((string) ($account['game_id'] ?? '')) === '') {
            return null;
        }

        return [
            'game' => $gameName,
            'game_id' => (string) $account['game_id'],
            'server_id' => (string) ($account['server_id'] ?? ''),
            'nickname' => $account['nickname'] ?? null,
            'country' => $account['country'] ?? null,
            'region' => (string) ($account['region'] ?? Product::REGION_ID),
        ];
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array<string, mixed>
     */
    private function mergedSavedAccounts(BotSession $session, string $gameName, array $account): array
    {
        $savedAccounts = is_array($session->context['saved_accounts'] ?? null)
            ? $session->context['saved_accounts']
            : [];

        $savedAccounts[mb_strtolower(trim($gameName))] = $account;

        return $savedAccounts;
    }

    private function clearSavedGameAccount(BotSession $session, string $gameName): void
    {
        $context = is_array($session->context) ? $session->context : [];
        $savedAccounts = is_array($context['saved_accounts'] ?? null) ? $context['saved_accounts'] : [];
        unset($savedAccounts[mb_strtolower(trim($gameName))]);

        if ($savedAccounts === []) {
            unset($context['saved_accounts']);
        } else {
            $context['saved_accounts'] = $savedAccounts;
        }

        if (Product::isMlbbGame($gameName)) {
            unset($context['verified_account']);
        }

        $session->update(['context' => $context ?: null]);
    }

    private function sendProductMenu(
        BotSession $session,
        ?string $category = null,
        int $page = 1,
        string $sort = 'asc',
        ?string $gameName = null,
    ): void {
        $targetGame = $gameName
            ?? $this->currentSelectedGame($session)
            ?? $this->singleActiveBotGame()
            ?? 'Mobile Legends';
        $isMlbb = Product::isMlbbGame($targetGame);
        $verified = $isMlbb ? $this->getVerifiedAccount($session) : null;
        $targetRegion = $verified['region'] ?? Product::REGION_ID;

        $query = Product::active()->forBot()->forGame($targetGame);
        if ($isMlbb) {
            $query->forRegion($targetRegion);
        }

        if ($category !== null) {
            $query->where('category', $category);
        }

        $direction = $sort === 'desc' ? 'desc' : 'asc';
        $allProducts = $query->reorder('sell_price', $direction)->get();

        if ($isMlbb && $allProducts->isEmpty() && $targetRegion !== Product::REGION_GLOBAL) {
            $targetRegion = Product::REGION_GLOBAL;
            $fallbackQuery = Product::active()->forBot()->forGame($targetGame)->forRegion($targetRegion);
            if ($category !== null) {
                $fallbackQuery->where('category', $category);
            }
            $allProducts = $fallbackQuery->reorder('sell_price', $direction)->get();
        }

        if ($allProducts->isEmpty()) {
            $games = $this->activeBotGames();

            if ($games->isEmpty()) {
                $session->resetState(preserveVerifiedAccount: true);
                $this->reply($session->phone, $this->maintenanceMessage());

                return;
            }

            $multiGame = $games->count() > 1;
            $hint = $isMlbb
                ? 'Ketik *ganti id* untuk cek akun lain'
                : ($multiGame ? 'Ketik *ganti game* untuk pilih game lain' : 'Silakan cek lagi nanti');
            $this->reply($session->phone, "Maaf, produk topup *{$targetGame}* saat ini belum tersedia/dalam pemeliharaan. {$hint} atau *admin* untuk CS.");

            return;
        }

        $perPage = 20;
        $totalProducts = $allProducts->count();
        $totalPages = max(1, (int) ceil($totalProducts / $perPage));
        $page = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $perPage;
        $products = $allProducts->slice($offset, $perPage)->values();

        $hasMultipleRegions = $allProducts->pluck('region')->map(fn (?string $r): string => strtoupper($r ?: 'ID'))->unique()->count() > 1;

        $titleSuffix = match ($category) {
            'diamond' => $isMlbb ? ' — DIAMOND' : ' — ITEM TOPUP',
            'membership' => ' — MEMBERSHIP & PASS',
            'first_topup' => ' — FIRST TOP UP (1x/AKUN)',
            default => '',
        };
        $storeName = $this->storeName();
        $sortLabel = $direction === 'desc' ? ' (Tertinggi)' : '';
        $pageLabel = $totalPages > 1 ? " · Hal {$page}/{$totalPages}" : '';
        $separator = '━━━━━━━━━━━━━━━━━━';
        $storeTitle = mb_strtoupper($storeName);
        $gameTitle = strtoupper($targetGame);
        $lines = $isMlbb
            ? ["🎮 *{$storeTitle}*{$sortLabel}{$pageLabel}", $separator, '']
            : ["🎮 *{$storeName} — {$gameTitle}{$titleSuffix}{$sortLabel}*{$pageLabel}", '━━━━━━━━━━━━━━━━'];

        if ($verified) {
            $nick = $verified['nickname'] ?: $verified['game_id'];
            $region = $verified['country'] ?: $targetRegion;
            $lines[] = '👤 *Informasi Akun*';
            $lines[] = "Nickname : {$nick}";
            $lines[] = "User ID : {$verified['game_id']} ({$verified['server_id']})";
            $lines[] = "Region : {$region}";
            $lines[] = '';
        } elseif (! $isMlbb) {
            $saved = $this->getSavedGameAccount($session, $targetGame);
            if ($saved) {
                $lines[] = "✅ Akun {$targetGame} :: `".Transaction::formatAccountLabel($saved['game_id'], $saved['server_id']).'`';
            }
        }

        if (! $isMlbb) {
            $lines[] = "Balas *angka* paket untuk langsung order 👇\n";
        }

        $indexMap = [];
        $grouped = $products->groupBy(fn (Product $p): string => trim((string) ($p->category ?: 'diamond')) ?: 'diamond');
        $num = $offset + 1;

        $knownTitles = [
            'membership' => $isMlbb ? '🍁 *MEMBERSHIP & PASS*' : '🍁 *{ MEMBERSHIP & PASS }*',
            'first_topup' => $isMlbb ? '🎁 *FIRST TOP UP (1x/Akun)*' : '🎁 *{ FIRST TOP UP (1x/Akun) }*',
            'diamond' => $isMlbb ? '💎 *DIAMOND MOBILE LEGENDS*' : "💎 *{ {$gameTitle} }*",
        ];

        $orderedCategories = array_values(array_unique(array_merge(
            array_keys($knownTitles),
            $grouped->keys()->all()
        )));

        foreach ($orderedCategories as $catKey) {
            if (! $grouped->has($catKey)) {
                continue;
            }

            $categoryLabel = strtoupper(str_replace('_', ' ', $catKey));
            if ($isMlbb) {
                $lines[] = $knownTitles[$catKey] ?? "🎮 *{$categoryLabel}*";
                $lines[] = $separator;
            } elseif ($category === null && (count($grouped) > 1 || $catKey !== 'diamond')) {
                $lines[] = $knownTitles[$catKey] ?? "🎮 *{ {$categoryLabel} }*";
            }

            foreach ($grouped->get($catKey) as $product) {
                $indexMap[(string) $num] = $product->id;
                $title = $this->formatProductMenuTitle($product, $hasMultipleRegions);
                $price = number_format($product->sell_price, 0, ',', '.');
                if ($isMlbb) {
                    [$title, $eventNote] = $this->formatMlbbPricelistProduct($title, $catKey);
                    $displayNumber = sprintf('%02d', $num);
                    $lines[] = "{$displayNumber}. {$title} — Rp{$price}";
                    if ($eventNote !== null) {
                        $lines[] = "_{$eventNote}_";
                    }
                } else {
                    $lines[] = "*{$num}.* {$title} :: *Rp\u{00A0}{$price}*";
                }
                $num++;
            }

            $lines[] = '';
        }

        if ($totalPages > 1) {
            $navHints = [];
            if ($page < $totalPages) {
                $navHints[] = '*next* / *pricelist '.($page + 1).'*';
            }
            if ($page > 1) {
                $navHints[] = '*prev* / *pricelist '.($page - 1).'*';
            }
            $lines[] = '📄 '.implode(' | ', $navHints);
            if ($isMlbb) {
                $lines[] = '';
            }
        }

        $multiGame = $this->activeBotGames()->count() > 1;
        if ($isMlbb) {
            $lines[] = $separator;
            $lines[] = '🛒 *Balas nomor paket untuk order.*';
            $lines[] = '';
            $lines[] = '📌 *Menu Lainnya*';
            $categories = $this->botCategoriesForGame($session, $targetGame);
            if ($categories->isNotEmpty()) {
                $lines[] = '• Kategori: *'.$categories->map($this->categoryCommand(...))->implode(' / ').'*';
            }
            $lines[] = '• Ganti akun: *ganti id*';
            if ($multiGame) {
                $lines[] = '• Pindah game: *ganti game*';
            }
            $lines[] = '• Customer service: *admin*';
            $lines[] = '';
            $lines[] = '🛡️ _100% Legal • Proses Cepat via ID_';
            $lines[] = '';
            $lines[] = "*{$storeName}* — _Your Gaming Partner_";
        } else {
            $lines[] = '🗒️ *Catatan ::*';
            $lines[] = '𖹭 Legal 100% & proses cepat via ID';
            $lines[] = '𖹭 Cari paket :: *cari* _(misal: cari 60)_';
            $lines[] = ($multiGame ? '𖹭 Pindah game :: *ganti game* · ' : '𖹭 ').'Ganti ID :: *ganti id* · CS :: *admin*';
        }

        $context = [
            'selected_game' => $targetGame,
            'menu_map' => $indexMap,
            'menu_category' => $category,
            'menu_page' => $page,
            'menu_sort' => $direction,
        ];
        if (! empty($session->context['saved_accounts'])) {
            $context['saved_accounts'] = $session->context['saved_accounts'];
        }
        if (! empty($session->context['last_order'])) {
            $context['last_order'] = $session->context['last_order'];
        }
        if ($verified) {
            $verified['region'] = $targetRegion;
            $context['verified_account'] = $verified;
        } elseif (! empty($session->context['verified_account'])) {
            $context['verified_account'] = $session->context['verified_account'];
        }

        $session->update([
            'state' => BotSession::STATE_SELECT_PRODUCT,
            'context' => $context,
            'expires_at' => now()->addMinutes(20),
        ]);

        $this->reply($session->phone, implode("\n", $lines));
    }

    /**
     * @return array{string, ?string}
     */
    private function formatMlbbPricelistProduct(string $title, string $category): array
    {
        $eventNote = null;
        if (preg_match('/^(.+?)\s*\((Event Top\s*up[^()]*)\)$/iu', $title, $matches) === 1) {
            $title = $matches[1];
            $eventNote = $matches[2];
        }

        if ($category === 'membership' && strcasecmp($title, '1x Weekly Diamond Pass') === 0) {
            $title = 'Weekly Diamond Pass';
        }

        if ($category === 'diamond' && preg_match('/^(\d+|\d{1,3}(?:[.,]\d{3})+)\s+Diamonds?$/i', $title, $matches) === 1) {
            $quantity = (int) str_replace(['.', ','], '', $matches[1]);
            $title = number_format($quantity, 0, ',', '.').' 💎';
        }

        return [$title, $eventNote];
    }

    private function sendProductSearch(
        BotSession $session,
        string $keyword,
        bool $silentWhenEmpty = false,
        ?string $gameName = null,
    ): bool {
        $verified = $this->getVerifiedAccount($session);
        $targetGame = $gameName ?? $this->currentSelectedGame($session) ?? $this->singleActiveBotGame();
        $isMlbb = $targetGame !== null && Product::isMlbbGame($targetGame);
        $targetRegion = $isMlbb ? ($verified['region'] ?? Product::REGION_ID) : null;

        $products = $this->findMatchingBotProducts($keyword, $targetGame, $targetRegion);

        if ($products->isEmpty()) {
            if (! $silentWhenEmpty) {
                $scopeNote = $targetGame ? " di *{$targetGame}*" : '';
                $this->reply($session->phone, "Produk dengan kata kunci *{$keyword}* tidak ditemukan{$scopeNote}. Ketik *menu* untuk lihat semua daftar harga ya.");
            }

            return false;
        }

        $uniqueGames = $products->map(fn (Product $p): string => $p->effectiveGameName())->unique()->count();
        $hasMultipleRegions = $products->pluck('region')->map(fn (?string $r): string => strtoupper($r ?: 'ID'))->unique()->count() > 1;
        $headerSuffix = $targetGame ? " ({$targetGame})" : '';

        $lines = [
            "🔎 *HASIL PENCARIAN :: {$keyword}*{$headerSuffix}",
            '━━━━━━━━━━━━━━━━',
            "Balas *angka* paket untuk order 👇\n",
        ];

        $indexMap = [];
        foreach ($products as $idx => $product) {
            $num = $idx + 1;
            $indexMap[(string) $num] = $product->id;
            $title = $this->formatProductMenuTitle($product, $hasMultipleRegions, includeGame: $uniqueGames > 1);
            $price = number_format($product->sell_price, 0, ',', '.');
            $lines[] = "*{$num}.* {$title} :: *Rp\u{00A0}{$price}*";
        }

        $lines[] = '';
        $lines[] = '🗒️ *Catatan ::* Ketik *menu* untuk daftar lengkap · *ganti id* untuk ubah akun.';

        $context = array_filter([
            'selected_game' => $targetGame ?? $products->first()?->effectiveGameName(),
            'menu_map' => $indexMap,
            'verified_account' => $session->context['verified_account'] ?? null,
            'saved_accounts' => $session->context['saved_accounts'] ?? null,
            'last_order' => $session->context['last_order'] ?? null,
        ]);

        $session->update([
            'state' => BotSession::STATE_SELECT_PRODUCT,
            'context' => $context,
            'expires_at' => now()->addMinutes(20),
        ]);

        $this->reply($session->phone, implode("\n", $lines));

        return true;
    }

    /** @return Collection<int, string> */
    private function botCategoriesForGame(BotSession $session, string $gameName): Collection
    {
        $query = Product::active()->forBot()->forGame($gameName);

        if (Product::isMlbbGame($gameName)) {
            $region = $this->getVerifiedAccount($session)['region'] ?? Product::REGION_ID;
            $query->whereIn('region', [$region, Product::REGION_GLOBAL]);
        }

        return $query->reorder('category')->distinct()->pluck('category')->filter()->values();
    }

    private function categoryCommand(string $category): string
    {
        return $category === 'first_topup' ? 'first topup' : str_replace('_', ' ', $category);
    }

    /** @return list<string> */
    private function categoryGuideLines(BotSession $session, string $gameName, string $prefix, string $separator): array
    {
        return $this->botCategoriesForGame($session, $gameName)
            ->map(function (string $category) use ($prefix, $separator): string {
                $command = $this->categoryCommand($category);
                $label = Product::CATEGORY_LABELS[$category] ?? ucfirst($command);

                return "{$prefix} *{$command}* {$separator} {$label}";
            })->all();
    }

    private function sendWelcomeGuide(BotSession $session): void
    {
        $storeName = $this->storeName();
        $greetingName = $session->customer_name ? " {$session->customer_name}" : '';
        $games = $this->activeBotGames();

        if ($games->isEmpty()) {
            $session->resetState(preserveVerifiedAccount: true);
            $this->reply($session->phone, $this->maintenanceMessage());

            return;
        }

        if ($games->count() === 1) {
            $onlyGame = $games->first()['name'];

            if (Product::isMlbbGame($onlyGame)) {
                $storeTitle = mb_strtoupper($storeName);
                $separator = '━━━━━━━━━━━━━━━━━━';
                $lines = [
                    "🎮 *{$storeTitle}*",
                    $separator,
                    '',
                    "👋 Halo{$greetingName}! Selamat datang di {$storeName}.",
                    '',
                    'Top up Mobile Legends legal, cepat & otomatis 24 jam.',
                    '',
                    '🍁 *DAFTAR HARGA*',
                    $separator,
                    '• *menu / pricelist* — Semua paket',
                    ...$this->categoryGuideLines($session, $onlyGame, '•', '—'),
                    '',
                    '🔍 _Yuk, cek harga paket favorit kamu!_',
                    '',
                    '🛒 *CARA ORDER*',
                    $separator,
                    '1. Ketik *menu*',
                    '2. Kirim *User ID & Server ID*',
                    '3. Pilih nomor paket',
                    '4. Konfirmasi *YA* & bayar via QRIS',
                    '',
                    '📌 *PERINTAH CEPAT*',
                    $separator,
                    '• *cekid 12345678 2021* — Cek akun',
                    '• *ganti id* — Ganti akun',
                    '• *cek INV-XXXX* — Cek transaksi',
                    '• *format* — Panduan lengkap',
                    '• *batal* — Batalkan sesi',
                    '• *admin* — Customer service',
                    '',
                    $separator,
                    '💎 Ketik *menu* untuk mulai order!',
                    '',
                    '🛡️ _100% Legal • Proses Cepat • 24/7_',
                    '',
                    "*{$storeName}* — _Your Gaming Partner_",
                ];

                $this->reply($session->phone, implode("\n", $lines));

                return;
            }

            $spec = Product::gameInputSpec($onlyGame);
            $lines = [
                "✨ *Halo{$greetingName}! Selamat datang di {$storeName}*",
                '━━━━━━━━━━━━━━━━',
                "Topup *{$onlyGame}* legal 100%, cepat & otomatis 24 jam 🎮\n",
                '🍁 *{ 1. LIHAT PRICELIST }*',
                "𖹭 *menu* / *pricelist* :: semua paket {$onlyGame}",
                "𖹭 *cari* :: cari paket _(contoh: cari 60)_\n",
                '⚡ *{ 2. CARA ORDER }*',
                '𖹭 Ketik *menu* → balas *angka* paket',
                "𖹭 Kirim *{$spec['id_label']}* kamu ({$spec['example']})",
                "𖹭 Balas *YA* → scan *QRIS* → topup masuk otomatis!\n",
                '🗒️ *Perintah Cepat ::*',
                '𖹭 *ganti id* :: ubah ID akun tersimpan',
                '𖹭 `cek INV-XXXX` :: lacak status transaksi',
                '𖹭 *batal* :: batalkan sesi · *admin* :: chat CS',
                '━━━━━━━━━━━━━━━━',
                'Ketik *menu* untuk lihat daftar harga sekarang! 🎮',
            ];

            $this->reply($session->phone, implode("\n", $lines));

            return;
        }

        $gameNamesList = $games->pluck('name')->map(fn (string $n): string => "*{$n}*")->implode(', ');
        $lines = [
            "✨ *Halo{$greetingName}! Selamat datang di {$storeName}*",
            '━━━━━━━━━━━━━━━━',
            "Topup Game otomatis 24 jam, legal 100% & proses cepat 🎮\n",
            "🕹️ *Game Aktif ::* {$gameNamesList}\n",
            '🍁 *{ 1. CARA LIHAT HARGA & ORDER }*',
            '𖹭 Ketik *menu* → pilih game yang ingin diisi',
            '𖹭 Atau ketik langsung nama game _(contoh: *ml*, *pubg*)_',
            "𖹭 Cari cepat :: *cari 325 uc* atau *harga 86 dm*\n",
            '🗒️ *Perintah Cepat ::*',
            '𖹭 *ganti game* :: pindah ke game lain',
            '𖹭 `cekid 12345678 2021` :: cek nickname akun MLBB',
            '𖹭 `cek INV-XXXX` :: lacak status transaksi',
            '𖹭 *batal* :: batalkan sesi · *admin* :: chat CS',
            '━━━━━━━━━━━━━━━━',
            'Ketik *menu* untuk pilih game & lihat pricelist! 💎',
        ];

        $this->reply($session->phone, implode("\n", $lines));
    }

    private function sendFormatGuide(BotSession $session): void
    {
        $storeName = $this->storeName();
        $games = $this->activeBotGames();

        if ($games->isEmpty()) {
            $session->resetState(preserveVerifiedAccount: true);
            $this->reply($session->phone, $this->maintenanceMessage());

            return;
        }

        if ($games->count() === 1) {
            $onlyGame = $games->first()['name'];

            if (! Product::isMlbbGame($onlyGame)) {
                $spec = Product::gameInputSpec($onlyGame);
                $lines = [
                    "📖 *PANDUAN FORMAT {$storeName} ({$onlyGame})*",
                    "━━━━━━━━━━━━━━━━\n",
                    '🍁 *{ 1. LIHAT PRICELIST }*',
                    "𖹭 *menu* / *pricelist* :: semua paket {$onlyGame}",
                    '𖹭 *pricelist 2* / *next* :: halaman berikutnya',
                    "𖹭 *cari* :: cari paket _(contoh: cari 60)_\n",
                    '⚡ *{ 2. CARA ORDER }*',
                    '𖹭 Ketik *menu* → balas *angka* paket',
                    "𖹭 Kirim *{$spec['id_label']}* kamu (contoh: {$spec['example']})",
                    "𖹭 Konfirmasi data → balas *YA*\n",
                    '🗒️ *{ 3. STATUS & CS }*',
                    '𖹭 `cek INV-YYYYMMDD-XXXXXX` :: cek status order',
                    '𖹭 *ganti id* :: reset ID akun · *batal* :: keluar sesi',
                    '𖹭 *admin* / *cs* :: hubungi admin/CS',
                ];

                $this->reply($session->phone, implode("\n", $lines));

                return;
            }
        }

        $lines = [
            "📖 *PANDUAN FORMAT {$storeName}*",
            "━━━━━━━━━━━━━━━━\n",
            '🍁 *{ 1. LIHAT PRICELIST }*',
            '𖹭 *menu* / *pricelist* :: '.($games->count() > 1 ? 'pilih game & daftar harga' : 'semua paket'),
            ...($games->count() === 1 ? $this->categoryGuideLines($session, $games->first()['name'], '𖹭', '::') : []),
            '𖹭 *pricelist 2* / *next* :: halaman berikutnya',
            "𖹭 *cari 86* / *harga 86 dm* :: cari paket\n",
            '⚡ *{ 2. CARA ORDER }*',
            '𖹭 Pilih game / ketik *menu*',
            '𖹭 Pilih *angka* paket → masukkan ID akun sesuai game',
            "𖹭 Konfirmasi data → balas *YA*\n",
            '🗒️ *{ 3. CEK ID, STATUS & CS }*',
            '𖹭 `cekid 12345678 2021` :: cek nickname akun MLBB',
            '𖹭 `cek INV-YYYYMMDD-XXXXXX` :: cek status order',
            ($games->count() > 1 ? '𖹭 *ganti game* :: pindah game lain · ' : '𖹭 ').'*batal* :: batalkan sesi order aktif',
            '𖹭 *admin* / *cs* :: hubungi admin/CS',
        ];

        $this->reply($session->phone, implode("\n", $lines));
    }

    private function handleProductSelection(BotSession $session, string $text, int $quantity = 1): void
    {
        if ($quantity === 1) {
            $parsedQty = $this->intent->extractQuantityAndCleanText($text);
            $quantity = $parsedQty['quantity'];
            $text = $parsedQty['text'];
        }

        $menuMap = $session->context['menu_map'] ?? [];
        $menuNumber = $this->intent->extractMenuNumber($text);
        if ($menuNumber !== null) {
            $menuNumber = (string) (int) $menuNumber;
        }
        $selectedGame = $this->currentSelectedGame($session);
        $verified = $this->getVerifiedAccount($session);
        $targetRegion = $verified['region'] ?? null;
        $product = null;

        if ($menuNumber !== null && isset($menuMap[$menuNumber])) {
            $product = Product::active()->forBot()->find($menuMap[$menuNumber]);
        }

        if (! $product) {
            $product = Product::active()
                ->forBot()
                ->when($selectedGame, fn ($q) => $q->forGame($selectedGame))
                ->when($targetRegion && ($selectedGame === null || Product::isMlbbGame($selectedGame)), fn ($q) => $q->forRegion($targetRegion))
                ->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($text))])
                ->first()
                ?? Product::active()->forBot()->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($text))])->first();
        }

        if (! $product) {
            $matches = $this->findMatchingBotProducts(trim($text), $selectedGame, ($selectedGame === null || Product::isMlbbGame($selectedGame)) ? $targetRegion : null);

            if ($matches->count() === 1) {
                $product = $matches->first();
            } elseif ($matches->count() > 1) {
                $this->sendProductSearch($session, trim($text), gameName: $selectedGame);

                return;
            }
        }

        if (! $product) {
            if ($menuNumber === null && str_contains(trim($text), ' ')) {
                if ($this->handleAiFallback($session, $text)) {
                    return;
                }

                $session->resetState();
                $this->sendWelcomeGuide($session);

                return;
            }

            $this->reply($session->phone, 'Nomor paket tidak ada di daftar. Balas *angka* dari daftar harga, ketik *menu* untuk melihat daftar, atau *batal* untuk keluar.');

            return;
        }

        if ($quantity > self::MAX_QUANTITY_PER_ORDER) {
            $this->reply(
                $session->phone,
                'Maksimal *'.self::MAX_QUANTITY_PER_ORDER.'x* per transaksi ya kak agar proses ke server tetap cepat. Silakan balas ulang jumlah antara 1–'.self::MAX_QUANTITY_PER_ORDER.' (contoh: *2x* atau *'.$product->code.' 2x*).'
            );

            return;
        }

        $productGame = $product->effectiveGameName();
        if ($product->isMlbb()) {
            if ($verified !== null) {
                $this->showOrderConfirmation($session, $product, $verified, $quantity);

                return;
            }
        } else {
            $savedAccount = $this->getSavedGameAccount($session, $productGame);
            if ($savedAccount !== null) {
                $this->showOrderConfirmation($session, $product, $savedAccount, $quantity);

                return;
            }

            $this->promptForNonMlbbGameId($session, $product, $quantity);

            return;
        }

        $session->update([
            'state' => BotSession::STATE_AWAITING_GAME_ID,
            'context' => array_filter([
                'selected_game' => $productGame,
                'product_id' => $product->id,
                'quantity' => $quantity,
                'saved_accounts' => $session->context['saved_accounts'] ?? null,
                'last_order' => $session->context['last_order'] ?? null,
            ]),
            'expires_at' => now()->addMinutes(20),
        ]);

        $totalPrice = $product->sell_price * $quantity;
        $price = number_format($totalPrice, 0, ',', '.');
        $title = $this->formatProductTitle($product->name);
        $itemLabel = $quantity > 1 ? "{$quantity}x {$title}" : $title;
        $this->reply(
            $session->phone,
            "💎 *PAKET DIPILIH*\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."𖹭 Item :: *{$itemLabel}*\n"
            ."𖹭 Harga :: *Rp\u{00A0}{$price}*\n\n"
            ."Masukkan *User ID & Server ID* Mobile Legends kamu 👇\n"
            .'Contoh: `12345678 2021` atau `12345678(2021)`'
        );
    }

    private function promptForNonMlbbGameId(BotSession $session, Product $product, int $quantity = 1): void
    {
        $gameName = $product->effectiveGameName();
        $spec = Product::gameInputSpec($gameName);

        $session->update([
            'state' => BotSession::STATE_AWAITING_GAME_ID,
            'context' => array_filter([
                'selected_game' => $gameName,
                'product_id' => $product->id,
                'quantity' => $quantity,
                'verified_account' => $session->context['verified_account'] ?? null,
                'saved_accounts' => $session->context['saved_accounts'] ?? null,
                'last_order' => $session->context['last_order'] ?? null,
            ]),
            'expires_at' => now()->addMinutes(20),
        ]);

        $totalPrice = $product->sell_price * $quantity;
        $price = number_format($totalPrice, 0, ',', '.');
        $title = $this->formatProductMenuTitle($product);
        $itemLabel = $quantity > 1 ? "{$quantity}x {$title}" : $title;

        $this->reply(
            $session->phone,
            "🎮 *PAKET DIPILIH ({$gameName})*\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."𖹭 Item :: *{$itemLabel}*\n"
            ."𖹭 Harga :: *Rp\u{00A0}{$price}*\n\n"
            ."Masukkan *{$spec['id_label']}* {$gameName} kamu 👇\n"
            ."Contoh: {$spec['example']}"
        );
    }

    private function handleCheckIdInput(BotSession $session, string $text): void
    {
        $parsed = $this->intent->parseGameAndServerId($text);

        if (! $parsed) {
            $this->reply($session->phone, 'Format ID belum terbaca. Kirim *User ID & Server ID* seperti contoh: `12345678 2021` atau `12345678(2021)`, atau ketik *batal*.');

            return;
        }

        $afterCheck = $session->context['after_check'] ?? null;
        $this->handleVerifiedAccountInput(
            $session,
            $parsed['user_id'],
            $parsed['server_id'],
            showMenuAfter: is_array($afterCheck),
            afterCheck: is_array($afterCheck) ? $afterCheck : [],
        );
    }

    private function handleIdleFallback(BotSession $session, string $text, ?string $targetInvoiceNo = null): void
    {
        $parsed = $this->intent->parseGameAndServerId($text);

        if ($parsed !== null) {
            $this->handleVerifiedAccountInput($session, $parsed['user_id'], $parsed['server_id'], showMenuAfter: false);

            return;
        }

        if ($this->handleAiFallback($session, $text, $targetInvoiceNo)) {
            return;
        }

        $this->sendWelcomeGuide($session);
    }

    private function handleAiFallback(BotSession $session, string $text, ?string $targetInvoiceNo = null): bool
    {
        $ai = $this->gemini->interpret($text, $session);

        if ($ai === null) {
            return false;
        }

        $sort = $ai['sort'] ?? 'asc';

        return match ($ai['intent']) {
            'pricelist' => $this->runAction(fn () => $this->sendGameSelectionMenu($session)),
            'diamond' => $this->runAction(fn () => $this->ensureVerifiedAccountThenShowMenu($session, category: 'diamond', page: 1, sort: $sort)),
            'membership' => $this->runAction(fn () => $this->ensureVerifiedAccountThenShowMenu($session, category: 'membership', page: 1, sort: $sort)),
            'first_topup' => $this->runAction(fn () => $this->ensureVerifiedAccountThenShowMenu($session, category: 'first_topup', page: 1, sort: $sort)),
            'search' => $ai['keyword']
                ? $this->runAction(fn () => $this->handleSearchIntent($session, $ai['keyword'], $text))
                : $this->runAction(fn () => $this->sendGameSelectionMenu($session)),
            'check_id' => $this->handleAiCheckId($session, $ai['user_id'], $ai['server_id']),
            'order_status' => $this->runAction(fn () => $this->replyLatestOrderStatus($session->phone)),
            'payment_claim' => $this->runAction(fn () => $this->handlePaymentClaim($session->phone, targetInvoiceNo: $targetInvoiceNo, caption: $text)),
            'confirm' => $session->state === BotSession::STATE_CONFIRM_ORDER
                ? $this->runAction(fn () => $this->handleOrderConfirmation($session, 'YA', 'ya'))
                : false,
            'cancel' => $this->runAction(function () use ($session): void {
                $session->resetState();
                $singleGame = $this->singleActiveBotGame();
                $hint = $singleGame ? "mulai order *{$singleGame}*" : 'pilih game & mulai order';
                $this->reply($session->phone, "Sesi dibatalkan. Ketik *menu* kapan saja untuk {$hint}.");
            }),
            'admin' => $this->runAction(fn () => $this->notifyAdminTakeoverPending($session, $text)),
            'reply' => ! empty($ai['reply'])
                ? $this->runAction(fn () => $this->reply($session->phone, $ai['reply']))
                : false,
            default => $this->runAction(function () use ($session): void {
                $session->resetState();
                $this->sendWelcomeGuide($session);
            }),
        };
    }

    private function handleAiCheckId(BotSession $session, ?string $userId, ?string $serverId): bool
    {
        if ($userId && $serverId) {
            $this->handleVerifiedAccountInput($session, $userId, $serverId, showMenuAfter: false);

            return true;
        }

        $session->update([
            'state' => BotSession::STATE_AWAITING_CHECK_ID,
            'context' => null,
            'expires_at' => now()->addMinutes(10),
        ]);
        $this->reply($session->phone, "Bisa kak! Langsung kirim saja *User ID & Server ID* MLBB kamu.\nContoh: `12345678 2021` atau `12345678(2021)`");

        return true;
    }

    /**
     * @param  array<string, mixed>  $afterCheck
     */
    private function handleVerifiedAccountInput(
        BotSession $session,
        string $userId,
        string $zoneId,
        bool $showMenuAfter = false,
        array $afterCheck = [],
    ): void {
        $check = $this->checkNicknameWithRateLimit($session, $userId, $zoneId, allowPaidFallback: $showMenuAfter);
        if ($check === null) {
            return;
        }

        if (! $check['valid']) {
            $this->reply(
                $session->phone,
                "❌ Akun `{$userId} ({$zoneId})` tidak ditemukan. Pastikan User ID & Server ID benar lalu kirim ulang (atau ketik *batal*)."
            );

            return;
        }

        $targetRegion = Product::resolveAvailableRegionForCountry($check['country'] ?? null);

        $verified = [
            'game_id' => $userId,
            'server_id' => $zoneId,
            'nickname' => $check['nickname'] ?? null,
            'country' => $check['country'] ?? null,
            'region' => $targetRegion,
        ];

        $session->update([
            'state' => BotSession::STATE_IDLE,
            'context' => array_filter([
                'selected_game' => $afterCheck['game'] ?? 'Mobile Legends',
                'verified_account' => $verified,
                'saved_accounts' => $session->context['saved_accounts'] ?? null,
                'last_order' => $session->context['last_order'] ?? null,
            ]),
            'expires_at' => now()->addMinutes(20),
        ]);

        if ($showMenuAfter) {
            if (($afterCheck['action'] ?? 'menu') === 'search' && ! empty($afterCheck['keyword'])) {
                if (! $this->sendProductSearch($session, (string) $afterCheck['keyword'], gameName: $afterCheck['game'] ?? 'Mobile Legends')) {
                    $this->sendProductMenu($session, gameName: $afterCheck['game'] ?? 'Mobile Legends');
                }

                return;
            }

            $this->sendProductMenu(
                $session,
                category: $afterCheck['category'] ?? null,
                page: (int) ($afterCheck['page'] ?? 1),
                sort: (string) ($afterCheck['sort'] ?? 'asc'),
                gameName: $afterCheck['game'] ?? 'Mobile Legends',
            );

            return;
        }

        if (! empty($verified['nickname']) || ! empty($verified['country'])) {
            $nickLine = ! empty($verified['nickname']) ? "\n𖹭 Nickname :: *{$verified['nickname']}*" : '';
            $regionLine = ! empty($verified['country'])
                ? "\n𖹭 Region :: *{$verified['country']}* (Pricelist: *{$targetRegion}*)"
                : "\n𖹭 Jalur Pricelist :: *{$targetRegion}*";

            $this->reply(
                $session->phone,
                "✅ *AKUN MLBB DITEMUKAN*\n"
                ."━━━━━━━━━━━━━━━━\n"
                ."𖹭 ID Game :: `{$userId} ({$zoneId})`{$nickLine}{$regionLine}\n"
                ."━━━━━━━━━━━━━━━━\n"
                .'Ketik *menu* untuk lihat pricelist akun ini! 🎮'
            );

            return;
        }

        $this->reply(
            $session->phone,
            "⚠️ Pengecekan nickname sedang tidak tersedia saat ini.\nKetik *menu* untuk lanjut memilih paket (default region *{$targetRegion}*)."
        );
    }

    private function runAction(\Closure $callback): bool
    {
        $callback();

        return true;
    }

    private function handleGameIdInput(BotSession $session, string $text): void
    {
        $product = Product::active()->find($session->context['product_id'] ?? null);
        if (! $product) {
            $session->resetState(preserveVerifiedAccount: true);
            $this->reply($session->phone, 'Produk sudah tidak tersedia. Ketik *menu* untuk memilih ulang.');

            return;
        }

        $gameName = $product->effectiveGameName();
        $parsed = $this->intent->parseFlexibleGameAccount($gameName, $text);

        if (! $parsed) {
            $spec = Product::gameInputSpec($gameName);
            $this->reply(
                $session->phone,
                "Format {$spec['id_label']} tidak valid. Kirim {$spec['id_label']} *{$gameName}* seperti contoh: {$spec['example']} atau ketik *batal*."
            );

            return;
        }

        $quantity = max(1, (int) ($session->context['quantity'] ?? 1));
        $this->validateAndAskConfirmation($session, $product, $parsed['user_id'], $parsed['server_id'], $quantity);
    }

    private function handleOrderConfirmation(BotSession $session, string $text, string $lower): void
    {
        $ctx = $session->context ?? [];
        $product = Product::active()->find($ctx['product_id'] ?? null);
        $targetGame = $product?->effectiveGameName()
            ?? ($ctx['selected_game'] ?? $this->singleActiveBotGame() ?? 'Mobile Legends');

        if ($this->intent->isRejectIntent($lower)) {
            if (Product::isMlbbGame($targetGame) && $this->getVerifiedAccount($session) !== null) {
                $this->sendProductMenu($session, gameName: $targetGame);
            } elseif (! Product::isMlbbGame($targetGame)) {
                $this->sendProductMenu($session, gameName: $targetGame);
            } else {
                $session->resetState(preserveVerifiedAccount: true);
                $this->sendWelcomeGuide($session);
            }

            return;
        }

        if (! $this->intent->isConfirmIntent($lower)) {
            $parsed = $this->intent->parseFlexibleGameAccount($targetGame, $text);

            if ($parsed && $product) {
                $quantity = max(1, (int) ($ctx['quantity'] ?? 1));
                $this->validateAndAskConfirmation($session, $product, $parsed['user_id'], $parsed['server_id'], $quantity);

                return;
            }

            $spec = Product::gameInputSpec($targetGame);
            $this->reply(
                $session->phone,
                "Balas *YA* untuk membuat QRIS pembayaran, *tidak* / *ganti paket* untuk pilih ulang, ketik ulang *{$spec['id_label']}* jika salah, atau *batal* untuk membatalkan."
            );

            return;
        }

        $requiresServer = $product ? $product->requiresServerId() : true;
        $hasGameId = trim((string) ($ctx['game_id'] ?? '')) !== '';
        $hasServerId = trim((string) ($ctx['server_id'] ?? '')) !== '';

        if (! $product || ! $hasGameId || ($requiresServer && ! $hasServerId)) {
            $session->resetState(preserveVerifiedAccount: true);
            $this->reply($session->phone, 'Sesi order kedaluwarsa. Ketik *menu* untuk mulai lagi.');

            return;
        }

        $quantity = max(1, min(self::MAX_QUANTITY_PER_ORDER, (int) ($ctx['quantity'] ?? 1)));
        $driver = (string) config('services.payment.driver', 'tripay');

        if ($this->pauseIfUnavailableAtSupplier($session, $product)) {
            return;
        }

        $existingUnpaid = Transaction::query()
            ->where('customer_phone', $session->phone)
            ->where('payment_status', Transaction::PAY_UNPAID)
            ->where('product_id', $product->id)
            ->where('game_id', $ctx['game_id'])
            ->where('server_id', $ctx['server_id'])
            ->where('quantity', $quantity)
            ->where(function ($q): void {
                $q->whereNull('payment_expired_at')->orWhere('payment_expired_at', '>', now());
            })
            ->latest('id')
            ->first();

        if ($existingUnpaid) {
            $session->update([
                'state' => BotSession::STATE_IDLE,
                'context' => array_filter([
                    'verified_account' => $ctx['verified_account'] ?? null,
                    'saved_accounts' => $ctx['saved_accounts'] ?? null,
                    'last_order' => ['product_id' => $product->id, 'quantity' => $quantity],
                ]),
                'expires_at' => now()->addMinutes(30),
            ]);

            $this->dispatchInvoiceMessage(
                $session->phone,
                $existingUnpaid,
                $driver,
                "⏳ Kamu masih punya invoice aktif untuk pesanan ini (*{$existingUnpaid->invoice_no}*).\n"
            );

            return;
        }

        $transaction = DB::transaction(function () use ($session, $product, $ctx, $quantity) {
            $invoiceNo = 'INV-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));
            $totalSell = $product->sell_price * $quantity;
            $totalCost = $product->cost_price * $quantity;
            $displayName = $quantity > 1 ? "{$quantity}x {$product->name}" : $product->name;

            return Transaction::query()->create([
                'invoice_no' => $invoiceNo,
                'customer_phone' => $session->phone,
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $displayName,
                'quantity' => $quantity,
                'game_id' => $ctx['game_id'],
                'server_id' => $ctx['server_id'],
                'nickname' => $ctx['nickname'] ?? null,
                'sell_price' => $totalSell,
                'cost_price' => $totalCost,
                'payment_fee' => 0,
                'net_profit' => $totalSell - $totalCost,
                'payment_status' => Transaction::PAY_UNPAID,
                'order_status' => Transaction::ORDER_PENDING,
            ]);
        });

        $payment = $driver === 'manual_qris'
            ? $this->manualQris->createTransaction($transaction)
            : $this->tripay->createClosedTransaction($transaction, $session->customer_name ?? 'Buyer MLBB');

        if (! $payment['ok']) {
            $transaction->update([
                'payment_status' => Transaction::PAY_FAILED,
                'fail_reason' => $payment['message'] ?? 'Payment create error',
            ]);
            $session->resetState(preserveVerifiedAccount: true);
            $this->reply($session->phone, 'Maaf, gagal membuat kode QRIS saat ini. Silakan coba lagi beberapa saat lagi.');

            return;
        }

        $uniqueCode = (int) ($payment['unique_code'] ?? 0);
        if ($uniqueCode > 0) {
            $transaction->unique_code = $uniqueCode;
            $transaction->sell_price += $uniqueCode;
        }

        $transaction->tripay_reference = $payment['reference'];
        $transaction->tripay_qr_url = $payment['qr_url'];
        $transaction->tripay_checkout_url = $payment['checkout_url'];
        $transaction->payment_fee = $payment['total_fee'];
        $transaction->net_profit = $transaction->recalculateProfit();
        $transaction->payment_expired_at = ! empty($payment['expired_time'])
            ? now()->setTimestamp((int) $payment['expired_time'])
            : now()->addMinutes((int) config('services.tripay.expiry_minutes', 15));
        $transaction->save();

        $session->update([
            'state' => BotSession::STATE_IDLE,
            'context' => array_filter([
                'verified_account' => $ctx['verified_account'] ?? null,
                'saved_accounts' => $ctx['saved_accounts'] ?? null,
                'last_order' => ['product_id' => $product->id, 'quantity' => $quantity],
            ]),
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->dispatchInvoiceMessage($session->phone, $transaction, $driver);
    }

    private function dispatchInvoiceMessage(
        string $phone,
        Transaction $transaction,
        string $driver,
        string $prefix = '',
    ): void {
        $total = number_format($transaction->sell_price, 0, ',', '.');
        $expiredStr = $transaction->payment_expired_at?->format('H:i') ?? '-';
        $accountLabel = $transaction->formattedAccountLabel();
        $uniqueCode = (int) ($transaction->unique_code ?? 0);
        $basePrice = max(0, $transaction->sell_price - $uniqueCode);
        $priceBreakdown = $uniqueCode > 0
            ? "𖹭 Harga Paket :: Rp\u{00A0}".number_format($basePrice, 0, ',', '.')."\n"
                ."𖹭 Kode Unik :: +Rp\u{00A0}{$uniqueCode}\n"
            : '';

        if ($driver === 'manual_qris') {
            $instruction = $uniqueCode > 0
                ? "Silakan scan *QR {$this->storeName()}* di atas dan transfer *PAS* sebesar *Rp {$total}* (sudah termasuk kode unik *{$uniqueCode}*).\nTopup akan otomatis diproses begitu pembayaran terdeteksi!\n_(Jika belum masuk setelah transfer, balas *sudah bayar*.)_"
                : "Silakan scan *QR {$this->storeName()}* di atas dan transfer pas sebesar *Rp {$total}*.\nSetelah bayar, balas *sudah bayar* (atau kirim bukti transfer dengan caption *sudah bayar*) agar admin segera memproses topup kamu!";
        } else {
            $instruction = 'Silakan scan *QRIS* di atas. Topup otomatis diproses begitu pembayaran masuk!';
        }

        $caption = $prefix
            ."🧾 *INVOICE {$transaction->invoice_no}*\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."𖹭 Produk :: {$transaction->product_name}\n"
            ."𖹭 Akun :: {$accountLabel}\n"
            .$priceBreakdown
            ."𖹭 Total Bayar :: *Rp\u{00A0}{$total}*\n"
            ."𖹭 Batas Bayar :: *{$expiredStr} WIB*\n"
            ."━━━━━━━━━━━━━━━━\n"
            .$instruction;

        if (! empty($transaction->tripay_qr_url)) {
            SendWhatsappJob::dispatch($phone, $caption, $transaction->tripay_qr_url);
        } else {
            SendWhatsappJob::dispatch($phone, $caption."\nLink Bayar: ".$transaction->tripay_checkout_url);
        }
    }

    public function handleIncomingMedia(
        string $phone,
        string $mediaUrl,
        ?string $caption = null,
        ?string $targetInvoiceNo = null,
        ?string $customerName = null,
    ): void {
        $session = BotSession::query()->firstOrCreate(
            ['phone' => $phone],
            ['state' => BotSession::STATE_IDLE, 'customer_name' => $customerName]
        );

        if ($customerName && $session->customer_name !== $customerName) {
            $session->update(['customer_name' => $customerName]);
        }

        if ($session->is_bot_paused) {
            $autoResumeMinutes = max(0, (int) config('services.whatsapp.bot_auto_resume_minutes', 120));

            if ($autoResumeMinutes > 0 && $session->paused_at !== null && $session->paused_at->lte(now()->subMinutes($autoResumeMinutes))) {
                $session->update([
                    'is_bot_paused' => false,
                    'paused_at' => null,
                ]);
            } else {
                return;
            }
        }

        $cleanCaption = trim((string) $caption);
        if ($cleanCaption !== '') {
            $lower = $this->intent->normalize($cleanCaption);

            if ($this->intent->isCancelIntent($lower)
                || $this->intent->isAdminIntent($lower)
                || $this->intent->isMenuIntent($lower)
                || $this->intent->isGuideIntent($lower)) {
                $this->handleIncomingMessage($phone, $cleanCaption, $customerName, $targetInvoiceNo);

                return;
            }
        }

        $this->handlePaymentClaim($phone, $mediaUrl, $targetInvoiceNo, $cleanCaption !== '' ? $cleanCaption : null);
    }

    private function handlePaymentClaim(
        string $phone,
        ?string $mediaUrl = null,
        ?string $targetInvoiceNo = null,
        ?string $caption = null,
    ): void {
        $target = null;

        if ($targetInvoiceNo !== null) {
            $target = Transaction::query()
                ->where('customer_phone', $phone)
                ->where('invoice_no', $targetInvoiceNo)
                ->first();
        }

        if (! $target && $caption !== null) {
            $claimedAmounts = $this->intent->extractPaymentAmounts($caption);
            if ($claimedAmounts !== []) {
                $amountMatches = Transaction::query()
                    ->where('customer_phone', $phone)
                    ->whereIn('sell_price', $claimedAmounts)
                    ->orderByRaw("CASE payment_status WHEN 'UNPAID' THEN 0 WHEN 'EXPIRED' THEN 1 WHEN 'PAID' THEN 2 ELSE 3 END")
                    ->latest('id')
                    ->get()
                    ->unique('sell_price')
                    ->values();

                if ($amountMatches->count() > 1) {
                    $this->handleMultiInvoicePaymentClaim($phone, $amountMatches, $mediaUrl, $caption);

                    return;
                }

                if ($amountMatches->count() === 1) {
                    $target = $amountMatches->first();
                }
            }
        }

        if (! $target) {
            $target = Transaction::query()
                ->where('customer_phone', $phone)
                ->where('payment_status', Transaction::PAY_UNPAID)
                ->latest('id')
                ->first();
        }

        if (! $target) {
            $target = Transaction::query()
                ->where('customer_phone', $phone)
                ->where('payment_status', Transaction::PAY_EXPIRED)
                ->where('updated_at', '>=', now()->subDays(7))
                ->latest('id')
                ->first();
        }

        if (! $target && $mediaUrl !== null) {
            $target = Transaction::query()
                ->where('customer_phone', $phone)
                ->latest('id')
                ->first();
        }

        if ($target && $target->payment_status === Transaction::PAY_UNPAID && $target->payment_expired_at !== null && $target->payment_expired_at->isPast()) {
            $target->update([
                'payment_status' => Transaction::PAY_EXPIRED,
                'fail_reason' => 'Batas waktu pembayaran habis',
            ]);
        }

        if ($target && in_array($target->payment_status, [Transaction::PAY_UNPAID, Transaction::PAY_EXPIRED], true)) {
            $recheck = $this->paymentVerification->recheckTransaction($target);

            if ($recheck['status'] === 'auto_paid') {
                return;
            }

            if ($recheck['status'] === 'found_candidate_log') {
                $foundTotal = number_format((int) ($recheck['amount'] ?? 0), 0, ',', '.');
                $expectedTotal = number_format($target->sell_price, 0, ',', '.');
                $logTime = $recheck['log_time'] ?? '-';

                $buyerMessage = ($recheck['missing_unique_code'] ?? false)
                    ? "🔎 Kami mendeteksi mutasi masuk sebesar *Rp\u{00A0}{$foundTotal}* pada pukul *{$logTime}*, namun berbeda dengan tagihan kode unik (*Rp\u{00A0}{$expectedTotal}*).\n"
                        ."Admin sudah menerima notifikasi otomatis untuk memverifikasi dan segera memproses invoice *{$target->invoice_no}* ya 🙏"
                    : "🔎 Kami mendeteksi mutasi masuk sebesar *Rp\u{00A0}{$foundTotal}* pada pukul *{$logTime}* yang cocok dengan *{$target->invoice_no}*.\n"
                        .'Admin sedang memverifikasi akhir dan segera memproses topup kamu 🙏';

                $this->reply($phone, $buyerMessage);

                $this->adminAlert->notify(
                    "💡 *MUTASI DITEMUKAN SAAT KLAIM BAYAR*\n"
                    ."Invoice: `{$target->invoice_no}` ({$target->payment_status})\n"
                    ."WA Pembeli: {$phone}\n"
                    ."Mutasi GoPay: *Rp {$foundTotal}* (jam {$logTime})\n"
                    ."Tagihan: Rp {$expectedTotal}"
                    .($mediaUrl ? "\nBukti media dilampirkan." : '')
                    ."\nSilakan cek & klik *Konfirmasi Bayar* di panel Transaksi."
                );

                return;
            }
        }

        if ($target && $target->payment_status === Transaction::PAY_EXPIRED) {
            $this->reply(
                $phone,
                "⏳ Invoice *{$target->invoice_no}* berstatus *EXPIRED* (melewati batas waktu bayar), dan hasil pengecekan otomatis belum menemukan mutasi masuk di GoPay Merchant.\n"
                .'Jika dana kamu terpotong, ketik *admin* agar mutasinya dicek manual oleh CS kami, atau ketik *menu* untuk membuat pesanan baru 🙏'
            );

            $this->adminAlert->notify(
                "⚠️ *KLAIM BAYAR / BUKTI PADA INVOICE EXPIRED*\n"
                ."Invoice: `{$target->invoice_no}`\n"
                ."WA Pembeli: {$phone}\n"
                .'Nominal: Rp '.number_format($target->sell_price, 0, ',', '.')."\n"
                .($mediaUrl ? 'Pembeli melampirkan bukti media.' : 'Pembeli mengirim klaim bayar.')
                .($caption ? "\nPesan: \"{$caption}\"" : '')
                ."\n_(Cek ulang otomatis mutasi: belum ditemukan kecocokan.)_"
            );

            return;
        }

        if ($target && $target->payment_status !== Transaction::PAY_UNPAID) {
            $this->replyOrderStatus($phone, $target->invoice_no);

            if ($mediaUrl !== null) {
                $this->adminAlert->notify(
                    "📎 *MEDIA MASUK TERKAIT INVOICE {$target->payment_status}*\n"
                    ."Invoice: `{$target->invoice_no}` ({$target->order_status})\n"
                    ."WA Pembeli: {$phone}"
                    .($caption ? "\nPesan: \"{$caption}\"" : '')
                );
            }

            return;
        }

        if (! $target) {
            if ($mediaUrl !== null) {
                $this->adminAlert->notify(
                    "📎 *FOTO / BUKTI MASUK DARI PEMBELI*\n"
                    ."WA Pembeli: {$phone}"
                    .($caption ? "\nPesan: \"{$caption}\"" : '')
                    ."\nCek Live Inbox WA untuk melihat detail gambar."
                );

                return;
            }

            $this->replyLatestOrderStatus($phone);

            return;
        }

        $unpaid = $target;

        $session = BotSession::query()->firstOrCreate(
            ['phone' => $phone],
            ['state' => BotSession::STATE_IDLE]
        );
        $ctx = is_array($session->context) ? $session->context : [];
        $claims = is_array($ctx['payment_claims'] ?? null) ? $ctx['payment_claims'] : [];
        $invoiceKey = (string) $unpaid->id;
        $claimCount = (int) ($claims[$invoiceKey]['count'] ?? 0) + 1;
        $claims[$invoiceKey] = [
            'count' => $claimCount,
            'last_at' => now()->toIso8601String(),
        ];
        $ctx['payment_claims'] = $claims;
        $session->update(['context' => $ctx]);

        $total = number_format($unpaid->sell_price, 0, ',', '.');

        if ($claimCount >= 4) {
            if ($mediaUrl !== null) {
                $this->reply(
                    $phone,
                    "🙏 Bukti tambahan untuk invoice *{$unpaid->invoice_no}* sudah diteruskan ke Admin untuk pengecekan mutasi manual."
                );

                $this->adminAlert->notify(
                    "📎 *BUKTI TAMBAHAN KLAIM BAYAR (#{$claimCount})*\n"
                    ."Invoice: `{$unpaid->invoice_no}`\n"
                    ."WA Pembeli: {$phone}\n"
                    ."Nominal seharusnya: *Rp {$total}*"
                );
            }

            return;
        }

        if ($claimCount === 3) {
            $this->reply(
                $phone,
                "🔎 Klaim pembayaran untuk invoice *{$unpaid->invoice_no}* (*Rp\u{00A0}{$total}*) sudah kami tandai *prioritas* untuk pengecekan mutasi manual oleh Admin/CS.\n"
                .'Mohon tunggu balasan Admin kami ya 🙏'
            );

            $this->adminAlert->notify(
                "🚨 *ESKALASI KLAIM BAYAR (#3)*\n"
                ."Invoice: `{$unpaid->invoice_no}`\n"
                ."WA Pembeli: {$phone}\n"
                ."Nominal seharusnya: *Rp {$total}*\n"
                .'Pembeli mengklaim sudah bayar 3x sementara cek otomatis belum menemukan mutasi cocok. Segera cek GoPay Merchant / balas via Live Inbox.'
            );

            return;
        }

        if ($claimCount === 2) {
            $uniqueHint = $unpaid->unique_code > 0
                ? "1️⃣ Nominal transfer *PAS* sampai 3 digit terakhir (*Rp\u{00A0}{$total}*, jangan dibulatkan)\n"
                : "1️⃣ Nominal transfer sesuai (*Rp\u{00A0}{$total}*)\n";

            $this->reply(
                $phone,
                "⏳ Hasil pengecekan otomatis: mutasi sebesar *Rp\u{00A0}{$total}* untuk invoice *{$unpaid->invoice_no}* belum terdeteksi masuk di sistem GoPay Merchant kami.\n\n"
                ."Mohon pastikan:\n"
                .$uniqueHint
                ."2️⃣ Status pembayaran di aplikasi e-wallet/bank kamu sudah *Berhasil*\n\n"
                .'Jika dana sudah terpotong, kirim *foto bukti transfer* agar admin bantu cek mutasi secara manual ya 🙏'
            );

            $this->adminAlert->notify(
                "💳 *KLAIM BAYAR ULANG (#2)*\n"
                ."Invoice: `{$unpaid->invoice_no}`\n"
                ."WA Pembeli: {$phone}\n"
                ."Nominal: *Rp {$total}*\n"
                .($mediaUrl ? 'Pembeli melampirkan bukti media.' : 'Belum ada bukti media.')
                ."\n_(Cek ulang otomatis mutasi: belum ditemukan kecocokan.)_"
            );

            return;
        }

        $replyMessage = $unpaid->unique_code > 0
            ? "🙏 *Terima kasih!*\n\n"
                ."Konfirmasi pembayaran untuk invoice *{$unpaid->invoice_no}* telah kami terima.\n\n"
                ."Saat ini, sistem belum mendeteksi pembayaran dengan nominal *Rp{$total}* (termasuk kode unik {$unpaid->unique_code}).\n\n"
                ."⏳ Jika saldo sudah terpotong, mohon tunggu 1–2 menit. Apabila pembayaran belum terverifikasi, admin akan membantu melakukan pengecekan.\n\n"
                .'Terima kasih atas kesabaran Anda!'
            : "🙏 Terima kasih! Konfirmasi pembayaran untuk invoice *{$unpaid->invoice_no}* (*Rp {$total}*) sudah kami terima.\nMohon tunggu sebentar, admin sedang mengecek mutasi & memproses topup kamu!";

        $this->reply($phone, $replyMessage);

        $this->adminAlert->notify(
            "💳 *KONFIRMASI BAYAR MASUK*\n"
            ."Invoice: `{$unpaid->invoice_no}`\n"
            ."WA Pembeli: {$phone}\n"
            ."Produk: {$unpaid->product_name}\n"
            ."Akun: {$unpaid->formattedAccountLabel()}\n"
            ."Nominal: *Rp {$total}*\n"
            .($mediaUrl ? 'Pembeli melampirkan bukti media.' : 'Pembeli mengkonfirmasi sudah bayar.')
            ."\n_(Cek ulang otomatis mutasi: belum ditemukan kecocokan.)_"
        );
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     */
    private function handleMultiInvoicePaymentClaim(
        string $phone,
        Collection $transactions,
        ?string $mediaUrl = null,
        ?string $caption = null,
    ): void {
        $summaryLines = [];
        $needsManualCheck = false;

        foreach ($transactions as $trx) {
            if ($trx->payment_status === Transaction::PAY_UNPAID && $trx->payment_expired_at !== null && $trx->payment_expired_at->isPast()) {
                $trx->update([
                    'payment_status' => Transaction::PAY_EXPIRED,
                    'fail_reason' => 'Batas waktu pembayaran habis',
                ]);
            }

            $total = number_format($trx->sell_price, 0, ',', '.');

            if (in_array($trx->payment_status, [Transaction::PAY_UNPAID, Transaction::PAY_EXPIRED], true)) {
                $recheck = $this->paymentVerification->recheckTransaction($trx);

                if ($recheck['status'] === 'auto_paid') {
                    $summaryLines[] = "𖹭 *{$trx->invoice_no}* (Rp\u{00A0}{$total}) :: ✅ Ditemukan & diproses otomatis";

                    continue;
                }

                if ($recheck['status'] === 'found_candidate_log') {
                    $needsManualCheck = true;
                    $foundTotal = number_format((int) ($recheck['amount'] ?? 0), 0, ',', '.');
                    $summaryLines[] = "𖹭 *{$trx->invoice_no}* (Rp\u{00A0}{$total}) :: 🔎 Mutasi Rp\u{00A0}{$foundTotal} terdeteksi (verifikasi admin)";

                    continue;
                }

                $needsManualCheck = true;
                $summaryLines[] = "𖹭 *{$trx->invoice_no}* (Rp\u{00A0}{$total}) :: *{$trx->payment_status}* (mutasi belum terdeteksi)";

                continue;
            }

            $summaryLines[] = "𖹭 *{$trx->invoice_no}* (Rp\u{00A0}{$total}) :: *{$trx->payment_status}* ({$trx->order_status})";
        }

        if (! $needsManualCheck) {
            return;
        }

        $listText = implode("\n", $summaryLines);

        $this->reply(
            $phone,
            "🔎 *HASIL CEK KLAIM PEMBAYARAN*\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."{$listText}\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."Pengecekan otomatis sementara belum menemukan mutasi cocok untuk nominal di atas.\n"
            .'Klaim kamu sudah kami teruskan ke Admin — ketik *admin* dan lampirkan bukti transfer jika dana sudah terpotong agar dicek manual ya 🙏'
        );

        $this->adminAlert->notify(
            "💳 *KLAIM BAYAR MULTI-NOMINAL*\n"
            ."WA Pembeli: {$phone}\n"
            .($caption ? "Pesan: \"{$caption}\"\n" : '')
            .($mediaUrl ? "Media bukti dilampirkan.\n" : '')
            .$listText
        );
    }

    private function handleRepeatOrder(BotSession $session): void
    {
        $lastOrder = $session->context['last_order'] ?? null;

        if (is_array($lastOrder) && ! empty($lastOrder['product_id'])) {
            $product = Product::active()->find($lastOrder['product_id']);
            if ($product) {
                $qty = max(1, min(self::MAX_QUANTITY_PER_ORDER, (int) ($lastOrder['quantity'] ?? 1)));
                $account = $this->getSavedGameAccount($session, $product->effectiveGameName());

                if ($account !== null) {
                    $this->showOrderConfirmation($session, $product, $account, $qty);

                    return;
                }
            }
        }

        $lastTrx = Transaction::query()
            ->where('customer_phone', $session->phone)
            ->whereNotNull('product_id')
            ->latest('id')
            ->first();

        if ($lastTrx) {
            $product = Product::active()->find($lastTrx->product_id);
            if ($product) {
                $qty = max(1, min(self::MAX_QUANTITY_PER_ORDER, $lastTrx->effectiveQuantity()));
                $this->validateAndAskConfirmation($session, $product, $lastTrx->game_id, $lastTrx->server_id, $qty);

                return;
            }
        }

        $this->sendGameSelectionMenu($session);
    }

    private function formatProductTitle(string $name): string
    {
        $clean = preg_replace('/\s*\([^)]*bonus[^)]*\)/i', '', $name);
        $clean = str_ireplace('Startlight', 'Starlight', (string) $clean);

        return trim($clean);
    }

    private function formatProductMenuTitle(
        Product $product,
        bool $hasMultipleRegions = false,
        bool $includeGame = false,
    ): string {
        $title = $this->formatProductTitle($product->name);

        if (! $product->isMlbb()) {
            $jenis = (string) ($product->jenis_name ?? '');
            if ($jenis !== '' && stripos($jenis, 'PROMO') !== false && stripos($title, 'PROMO') === false) {
                $title .= ' [PROMO]';
            }

            $region = strtoupper($product->region ?: Product::REGION_ID);
            if ($hasMultipleRegions && $region !== Product::REGION_ID && stripos($title, $region) === false) {
                $title .= " ({$region})";
            }
        }

        if ($includeGame) {
            return "[{$product->effectiveGameName()}] {$title}";
        }

        return $title;
    }

    private function storeName(): string
    {
        return (string) AppSetting::getValue('store_name', (string) config('app.name', 'MYSTRÉ Store'));
    }

    private function maintenanceMessage(): string
    {
        return (string) AppSetting::getValue(
            'bot_maintenance_message',
            '🛠️ Maaf kak, sistem topup otomatis sedang dalam pemeliharaan sebentar. Silakan coba beberapa menit lagi atau hubungi *admin* ya 🙏'
        );
    }

    private function validateAndAskConfirmation(
        BotSession $session,
        Product $product,
        string $userId,
        string $zoneId,
        int $quantity = 1,
    ): void {
        if (! $product->isMlbb()) {
            $account = [
                'game' => $product->effectiveGameName(),
                'game_id' => trim($userId),
                'server_id' => trim($zoneId),
                'nickname' => null,
                'country' => null,
                'region' => strtoupper($product->region ?: Product::REGION_ID),
            ];

            $this->showOrderConfirmation($session, $product, $account, $quantity);

            return;
        }

        $existingVerified = $this->getVerifiedAccount($session);
        if ($existingVerified !== null
            && $existingVerified['game_id'] === $userId
            && $existingVerified['server_id'] === $zoneId) {
            $check = [
                'valid' => true,
                'region_allowed' => true,
                'nickname' => $existingVerified['nickname'] ?? null,
                'country' => $existingVerified['country'] ?? null,
                'message' => null,
            ];
        } else {
            $check = $this->checkNicknameWithRateLimit($session, $userId, $zoneId, allowPaidFallback: true);
            if ($check === null) {
                return;
            }
        }

        if (! $check['valid']) {
            $this->reply(
                $session->phone,
                "❌ Akun `{$userId} ({$zoneId})` tidak ditemukan. Pastikan User ID & Server benar lalu kirim ulang (atau ketik *batal*)."
            );

            return;
        }

        $targetRegion = Product::resolveAvailableRegionForCountry($check['country'] ?? null);
        $verified = [
            'game_id' => $userId,
            'server_id' => $zoneId,
            'nickname' => $check['nickname'] ?? null,
            'country' => $check['country'] ?? null,
            'region' => $targetRegion,
        ];

        $productRegion = strtoupper($product->region ?: Product::REGION_ID);
        if (! empty($check['country']) && $productRegion !== $targetRegion) {
            $nicknameLine = $verified['nickname'] ? "𖹭 Nickname :: *{$verified['nickname']}*\n" : '';
            $session->update([
                'state' => BotSession::STATE_IDLE,
                'context' => ['verified_account' => $verified],
                'expires_at' => now()->addMinutes(20),
            ]);

            $this->reply(
                $session->phone,
                "⚠️ *REGION PRODUK TIDAK COCOK*\n"
                ."━━━━━━━━━━━━━━━━\n"
                .$nicknameLine
                ."𖹭 ID Game :: `{$userId} ({$zoneId})`\n"
                ."𖹭 Region Akun :: *{$check['country']}* (Pricelist: *{$targetRegion}*)\n"
                ."𖹭 Paket Dipilih :: *{$product->code}* (Khusus *{$productRegion}*)\n"
                ."━━━━━━━━━━━━━━━━\n"
                ."Ketik *menu* untuk lihat daftar paket *{$targetRegion}* yang sesuai dengan akunmu ya 🙏"
            );

            return;
        }

        $this->showOrderConfirmation($session, $product, $verified, $quantity);
    }

    /**
     * @return array{valid: bool, region_allowed: bool, nickname: ?string, country: ?string, message: ?string}|null
     */
    private function checkNicknameWithRateLimit(
        BotSession $session,
        string $userId,
        string $zoneId,
        bool $allowPaidFallback = true,
    ): ?array {
        $userId = trim($userId);
        $zoneId = trim($zoneId);

        if (! config('services.vipayment.check_nickname', true)) {
            return $this->vipayment->checkNickname($userId, $zoneId, $allowPaidFallback);
        }

        $verified = $this->getVerifiedAccount($session);
        $isSameSessionAccount = $verified !== null
            && $verified['game_id'] === $userId
            && $verified['server_id'] === $zoneId;

        if ($isSameSessionAccount || $this->vipayment->hasCachedNickname($userId, $zoneId)) {
            return $this->vipayment->checkNickname($userId, $zoneId, $allowPaidFallback);
        }

        $key = 'id_check_limit:'.$session->phone;
        $maxAttempts = max(1, (int) (AppSetting::getValue('id_check_max_attempts') ?? config('services.whatsapp.id_check_max_attempts', 5)));
        $decayMinutes = max(1, (int) (AppSetting::getValue('id_check_decay_minutes') ?? config('services.whatsapp.id_check_decay_minutes', 15)));

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            $session->resetState(preserveVerifiedAccount: true);

            $this->reply(
                $session->phone,
                "⏳ *Batas Cek Akun Sementara Tercapai*\n"
                ."Kamu sudah mengecek beberapa ID berbeda dalam waktu singkat.\n"
                ."Demi menjaga kelancaran sistem, silakan tunggu sekitar *{$minutes} menit* lagi sebelum cek ID baru, atau ketik *menu* untuk lanjut order 🙏"
            );

            return null;
        }

        RateLimiter::hit($key, $decayMinutes * 60);

        return $this->vipayment->checkNickname($userId, $zoneId, $allowPaidFallback);
    }

    /**
     * Resolve whether an active multi-unit bundle SKU exists (e.g. "Weekly Diamond Pass x5") before multiplying units.
     *
     * @return array{product: Product, quantity: int}
     */
    private function resolveBundleOrQuantity(Product $product, int $quantity): array
    {
        $quantity = max(1, min(self::MAX_QUANTITY_PER_ORDER, $quantity));

        if ($quantity <= 1) {
            return ['product' => $product, 'quantity' => 1];
        }

        $region = strtoupper($product->region ?: Product::REGION_ID);
        $baseNeedle = mb_strtolower($this->formatProductTitle($product->name));
        $bundle = Product::active()
            ->forGame($product->effectiveGameName())
            ->forRegion($region)
            ->where('id', '!=', $product->id)
            ->get()
            ->first(function (Product $candidate) use ($baseNeedle, $quantity): bool {
                $name = mb_strtolower($candidate->name);
                $code = mb_strtolower($candidate->code);

                $matchesQty = preg_match("/(?:x\s*{$quantity}|{$quantity}\s*x)\b/i", $name) === 1
                    || str_ends_with($code, "x{$quantity}");

                return $matchesQty && str_contains($name, $baseNeedle);
            });

        if ($bundle) {
            return ['product' => $bundle, 'quantity' => 1];
        }

        return ['product' => $product, 'quantity' => $quantity];
    }

    /**
     * @param  array{game_id: string, server_id: string, nickname: ?string, country: ?string, region: string}  $verified
     */
    private function showOrderConfirmation(
        BotSession $session,
        Product $product,
        array $verified,
        int $quantity = 1,
    ): void {
        $resolved = $this->resolveBundleOrQuantity($product, $quantity);
        $product = $resolved['product'];
        $quantity = $resolved['quantity'];
        $isFirstTopUp = $product->category === 'first_topup';

        if ($this->pauseIfUnavailableAtSupplier($session, $product)) {
            return;
        }

        if ($isFirstTopUp && $quantity > 1) {
            $this->reply(
                $session->phone,
                "⚠️ Paket *First Top Up* hanya berlaku *1x per akun*, tidak bisa dibeli lebih dari 1x sekaligus.\nSilakan balas tanpa jumlah tambahan atau pilih *diamond* reguler."
            );

            return;
        }

        if ($isFirstTopUp) {
            $alreadyClaimedInStore = Transaction::query()
                ->where('game_id', $verified['game_id'])
                ->where('server_id', $verified['server_id'])
                ->where('product_code', $product->code)
                ->where(function ($q): void {
                    $q->where('order_status', Transaction::ORDER_SUCCESS)
                        ->orWhere('fail_reason', 'like', '%DOUBLE_DIAMOND_LIMIT%');
                })
                ->exists();

            if ($alreadyClaimedInStore) {
                $session->update([
                    'state' => BotSession::STATE_IDLE,
                    'context' => ['verified_account' => $verified],
                    'expires_at' => now()->addMinutes(20),
                ]);

                $this->reply(
                    $session->phone,
                    "⚠️ *FIRST TOP UP SUDAH PERNAH DIBELI*\n"
                    ."━━━━━━━━━━━━━━━━\n"
                    ."Akun `{$verified['game_id']} ({$verified['server_id']})` sudah pernah membeli *{$product->name}* di toko ini.\n\n"
                    .'Ketik *diamond* untuk memilih paket Diamond reguler atau *menu* untuk paket lainnya 🙏'
                );

                return;
            }
        }

        $gameName = $product->effectiveGameName();
        $isMlbb = $product->isMlbb();
        $verifiedContext = $isMlbb
            ? $verified
            : ($session->context['verified_account'] ?? null);
        $savedAccounts = ! $isMlbb
            ? $this->mergedSavedAccounts($session, $gameName, $verified)
            : ($session->context['saved_accounts'] ?? null);

        $session->update([
            'state' => BotSession::STATE_CONFIRM_ORDER,
            'context' => array_filter([
                'selected_game' => $gameName,
                'product_id' => $product->id,
                'quantity' => $quantity,
                'game_id' => $verified['game_id'],
                'server_id' => $verified['server_id'] ?? '',
                'nickname' => $verified['nickname'] ?? null,
                'verified_account' => $verifiedContext,
                'saved_accounts' => $savedAccounts,
                'last_order' => $session->context['last_order'] ?? null,
            ], fn (mixed $v): bool => $v !== null),
            'expires_at' => now()->addMinutes(15),
        ]);

        $totalPrice = $product->sell_price * $quantity;
        $price = number_format($totalPrice, 0, ',', '.');
        $title = $this->formatProductMenuTitle($product);
        $itemLabel = $quantity > 1 ? "{$quantity}x {$title}" : $title;
        $accountDisplay = Transaction::formatAccountLabel($verified['game_id'], $verified['server_id'] ?? '');
        $idLabel = $isMlbb ? 'User ID' : Product::gameInputSpec($gameName)['id_label'];
        $separator = '━━━━━━━━━━━━━━━━━━';
        $storeName = $this->storeName();
        $lines = ['📋 *KONFIRMASI PESANAN*', $separator, '', '👤 *Informasi Akun*'];

        if (! $isMlbb || $this->activeBotGames()->count() > 1) {
            $lines[] = "Game : {$gameName}";
        }
        if (! empty($verified['nickname'])) {
            $lines[] = "Nickname : {$verified['nickname']}";
        }
        $lines[] = "{$idLabel} : {$accountDisplay}";
        if ($isMlbb && ! empty($verified['country'])) {
            $lines[] = "Region : {$verified['country']}";
        }

        $lines[] = '';
        $lines[] = '🛒 *Detail Pesanan*';
        $lines[] = "Item : {$itemLabel}";
        $lines[] = "Total Bayar : *Rp{$price}*";
        $lines[] = '';

        if ($isFirstTopUp) {
            $lines[] = '⚠️ *PERHATIAN FIRST TOP UP*';
            $lines[] = 'Anda *tidak dapat* membeli item ini jika akun sudah pernah membeli First Top Up di *tempat lain / in-game*.';
            $lines[] = '_(Pastikan bonus 2x masih ada di Shop in-game. Jika sudah pernah klaim lalu hanya masuk diamond pokok atau gagal, dana non-refundable jika sudah terkirim.)_';
            $lines[] = '';
        }

        $lines[] = $separator;
        $lines[] = 'Pastikan detail pesanan sudah benar.';
        $lines[] = '';
        $lines[] = $isFirstTopUp
            ? '✅ Balas *YA* untuk bayar via QRIS jika yakin belum pernah membeli First Top Up. Balasan *OK* atau *SAYA MENGERTI* juga bisa digunakan.'
            : '✅ Balas *YA* untuk bayar via QRIS.';
        $lines[] = '';
        $lines[] = '📌 *Menu Lainnya*';
        $lines[] = '• *tidak / ganti paket* — Pilih ulang paket';
        $lines[] = '• *ganti id* — Ganti akun';
        $lines[] = '• *batal* — Batalkan pesanan';
        $lines[] = '';
        $lines[] = "*{$storeName}* — _Your Gaming Partner_";

        $this->reply($session->phone, implode("\n", $lines));
    }

    private function replyLatestOrderStatus(string $phone): void
    {
        $latest = Transaction::query()
            ->where('customer_phone', $phone)
            ->latest('id')
            ->first();

        if (! $latest) {
            $this->reply($phone, 'Belum ada riwayat transaksi untuk nomor ini. Ketik *menu* untuk mulai order ya!');

            return;
        }

        $this->replyOrderStatus($phone, $latest->invoice_no);
    }

    private function replyOrderStatus(string $phone, string $invoiceNo): void
    {
        $trx = Transaction::query()
            ->where('invoice_no', $invoiceNo)
            ->where('customer_phone', $phone)
            ->first();

        if (! $trx) {
            $this->reply($phone, "Invoice `{$invoiceNo}` tidak ditemukan untuk nomor ini.");

            return;
        }

        $accountLabel = $trx->formattedAccountLabel();
        $msg = "🔎 *STATUS {$trx->invoice_no}*\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."𖹭 Item :: {$trx->product_name}\n"
            ."𖹭 Akun :: {$accountLabel}\n"
            ."𖹭 Pembayaran :: *{$trx->payment_status}*\n"
            ."𖹭 Pengiriman :: *{$trx->order_status}*";

        if ($trx->serial_number) {
            $msg .= "\n𖹭 SN/Ref :: `{$trx->serial_number}`";
        }

        $this->reply($phone, $msg);
    }

    private function handleFailedOrderChoiceInput(BotSession $session, string $text, string $lower, ?string $targetInvoiceNo): bool
    {
        if ($session->state === BotSession::STATE_AWAITING_REFUND_ACCOUNT) {
            return false;
        }

        $isChoiceState = $session->state === BotSession::STATE_FAILED_ORDER_CHOICE;
        if (! $isChoiceState && $targetInvoiceNo === null) {
            return false;
        }

        $isGlobalChoice = in_array($lower, ['1', 'lanjut global', 'global', 'tukar diamond', 'diamond reguler'], true)
            || ($isChoiceState && $this->intent->isConfirmIntent($lower));
        $destination = $this->parseRefundDestination($text);
        $isRefundChoice = in_array($lower, ['2', 'refund'], true)
            || ($isChoiceState && ($destination !== null || str_contains($text, '|')))
            || ($targetInvoiceNo !== null && $destination !== null)
            || (bool) preg_match('/^(?:2|minta\s+refund|pilih\s+refund|refund\s+ke)\b/iu', $lower);

        if (! $isGlobalChoice && ! $isRefundChoice) {
            return false;
        }

        $failedId = $isChoiceState ? ($session->context['failed_transaction_id'] ?? null) : null;
        $failedTrx = Transaction::query()
            ->where('customer_phone', $session->phone)
            ->where('payment_status', Transaction::PAY_PAID)
            ->where('order_status', Transaction::ORDER_FAILED)
            ->when($targetInvoiceNo !== null, fn ($q) => $q->where('invoice_no', $targetInvoiceNo), fn ($q) => $q->where('id', $failedId))
            ->where('updated_at', '>=', now()->subDay())
            ->first();

        if (! $failedTrx) {
            return false;
        }

        if ($failedTrx->refundDestination() !== null) {
            $this->reply($session->phone, "Tujuan refund untuk *{$failedTrx->invoice_no}* sudah tercatat dan sedang menunggu admin. Ketik *admin* jika perlu bantuan.");

            return true;
        }

        if ($isGlobalChoice) {
            $session->resetState();
            $res = $this->statusSync->switchTransactionToRecommendedAlternative($failedTrx, 'BOT');

            if (! $res['ok']) {
                $this->reply(
                    $session->phone,
                    "Baik kak, admin kami akan segera membantu proses manual / refund untuk *{$failedTrx->invoice_no}*. Mohon tunggu sebentar ya 🙏"
                );
            }

            return true;
        }

        if (! $failedTrx->canRequestFullRefund()) {
            $this->reply($session->phone, "Refund *{$failedTrx->invoice_no}* memerlukan pengecekan per unit. Ketik *admin* untuk bantuan.");

            return true;
        }

        if ($destination === null) {
            $session->update([
                'state' => BotSession::STATE_AWAITING_REFUND_ACCOUNT,
                'context' => ['failed_transaction_id' => $failedTrx->id],
                'expires_at' => now()->addHours(24),
            ]);

            $this->promptForRefundDestination($session, $failedTrx);

            return true;
        }

        $this->finalizeRefundRequest($session, $failedTrx, $destination);

        return true;
    }

    private function handleRefundAccountInput(BotSession $session, string $text, ?string $targetInvoiceNo): void
    {
        $failedId = $session->context['failed_transaction_id'] ?? null;
        $failedTrx = Transaction::query()
            ->where('customer_phone', $session->phone)
            ->where('payment_status', Transaction::PAY_PAID)
            ->where('order_status', Transaction::ORDER_FAILED)
            ->where('id', $failedId)
            ->first();

        if (! $failedTrx || ! $failedTrx->canRequestFullRefund()) {
            $session->resetState();
            $this->reply($session->phone, 'Permintaan refund ini tidak lagi tersedia. Ketik *admin* jika perlu bantuan.');

            return;
        }

        if ($targetInvoiceNo !== null && $targetInvoiceNo !== $failedTrx->invoice_no) {
            $this->reply($session->phone, "Sesi refund ini untuk *{$failedTrx->invoice_no}*. Gunakan balasan pada pesan invoice tersebut atau ketik *batal* untuk keluar.");

            return;
        }

        $destination = $this->parseRefundDestination($text);
        if ($destination === null) {
            $this->promptForRefundDestination($session, $failedTrx);

            return;
        }

        $this->finalizeRefundRequest($session, $failedTrx, $destination);
    }

    private function promptForRefundDestination(BotSession $session, Transaction $transaction): void
    {
        $total = number_format($transaction->sell_price, 0, ',', '.');
        $storeName = $this->storeName();

        $this->reply($session->phone, <<<MESSAGE
            💸 *PENGAJUAN REFUND*
            ━━━━━━━━━━━━━━━━

            𖹭 Invoice: *{$transaction->invoice_no}*
            𖹭 Refund: *Rp{$total} (100%)*

            📝 *FORMAT REFUND*

            Kirim Nama Bank/E-Wallet + Nomor Rekening/HP + Atas Nama.

            *Contoh:*
            *DANA 081234567890 a.n Budi*

            ⚠️ Pastikan data benar dan rekening masih aktif.

            🙏 Terima kasih atas kesabarannya, Kak.

            *{$storeName}* 💎
            MESSAGE);
    }

    /** @return array{provider: string, account_number: string, account_holder: string}|null */
    private function parseRefundDestination(string $text): ?array
    {
        $parts = array_map('trim', explode('|', $text));
        if (count($parts) === 3) {
            [$provider, $accountNumber, $accountHolder] = $parts;
        } elseif (preg_match('/\A(.+?)\h+([0-9]{6,20})\h+a\.n\.?\h+(.+)\z/iu', trim($text), $matches) === 1) {
            [, $provider, $accountNumber, $accountHolder] = $matches;
        } else {
            return null;
        }
        if (! preg_match("/\A[\p{L}\p{N} .&'()-]{1,60}\z/u", $provider)
            || ! preg_match('/\p{L}/u', $provider)
            || ! preg_match('/\A\d{6,20}\z/', $accountNumber)
            || ! preg_match("/\A[\p{L}\p{M} .’'(),-]{1,100}\z/u", $accountHolder)
            || ! preg_match('/\p{L}/u', $accountHolder)) {
            return null;
        }

        return ['provider' => $provider, 'account_number' => $accountNumber, 'account_holder' => $accountHolder];
    }

    /** @param array{provider: string, account_number: string, account_holder: string} $destination */
    private function finalizeRefundRequest(BotSession $session, Transaction $failedTrx, array $destination): void
    {
        $recorded = DB::transaction(function () use ($session, $failedTrx, $destination): bool {
            $transaction = Transaction::query()->where('customer_phone', $session->phone)->lockForUpdate()->find($failedTrx->id);
            if (! $transaction || ! $transaction->canRequestFullRefund() || $transaction->refundDestination() !== null) {
                return false;
            }

            $transaction->update(['refund_destination' => $destination]);

            return true;
        });
        $session->resetState();

        if (! $recorded) {
            $this->reply($session->phone, 'Tujuan refund sudah tercatat atau transaksi tidak lagi memenuhi syarat. Ketik *admin* jika perlu bantuan.');

            return;
        }

        $total = number_format($failedTrx->sell_price, 0, ',', '.');
        $this->reply($session->phone, "Tujuan refund untuk *{$failedTrx->invoice_no}* sebesar *Rp{$total}* sudah tercatat. Mohon tunggu admin memproses pengembalian dana. 🙏");
        $this->adminAlert->notify(
            "💸 *PERMINTAAN REFUND PEMBELI*\n"
            ."Invoice: `{$failedTrx->invoice_no}`\n"
            ."Nominal: *Rp{$total}*\n"
            .'Lihat tujuan refund pada detail transaksi di Backoffice.'
        );
    }

    private function pauseIfUnavailableAtSupplier(BotSession $session, Product $product): bool
    {
        if ($this->vipayment->isProductAvailableLive($product->provider_code, $product->service_type ?: 'game') !== false) {
            return false;
        }

        $product->update([
            'is_active' => false,
            'disabled_by_admin' => false,
            'supplier_active' => false,
        ]);

        $title = $this->formatProductTitle($product->name);
        $session->resetState(preserveVerifiedAccount: true);

        $this->reply(
            $session->phone,
            "⚠️ Maaf kak, produk *{$title}* saat ini sedang *gangguan di server supplier* sehingga sementara dinonaktifkan.\n"
            .'Silakan ketik *menu* untuk memilih paket lain yang tersedia ya 🙏'
        );

        $this->adminAlert->notify(
            "🔴 *PRODUK GANGGUAN SAAT ORDER*\n"
            ."Produk: {$product->code} - {$title}\n"
            .'Status di VIPayment sedang kosong/gangguan (`empty`). Produk otomatis dinonaktifkan sebelum pembeli membuat QRIS.'
        );

        return true;
    }

    private function notifyAdminTakeoverPending(BotSession $session, string $rawMessage = ''): void
    {
        $this->reply(
            $session->phone,
            "Baik kak, pesan kamu sudah kami teruskan ke Admin/CS *{$this->storeName()}*. Admin kami akan segera membalas chat ini ya 🙏"
        );

        $preview = $rawMessage !== '' ? "\nPesan: \"".Str::limit(trim($rawMessage), 120).'"' : '';
        $this->adminAlert->notify(
            "💬 *PEMBELI MINTA CHAT ADMIN/CS*\n"
            ."WA Pembeli: {$session->phone}"
            .($session->customer_name ? " ({$session->customer_name})" : '')
            .$preview
        );
    }

    private function reply(string $phone, string $message): void
    {
        SendWhatsappJob::dispatch($phone, $message);
    }
}
