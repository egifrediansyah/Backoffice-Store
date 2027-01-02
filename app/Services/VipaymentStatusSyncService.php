<?php

namespace App\Services;

use App\Jobs\ProcessVipaymentOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Models\AppSetting;
use App\Models\BotSession;
use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class VipaymentStatusSyncService
{
    public function __construct(
        public VipaymentService $vipayment,
        private AdminAlertService $adminAlert,
    ) {}

    /**
     * Summarize per-unit execution state into aggregate transaction status, SN, cost, and fail reason.
     *
     * @param  array<string, array<string, mixed>>  $unitResults
     * @return array{order_status: string, trx_id: ?string, sn: ?string, cost_price: int, fail_reason: ?string}
     */
    public function summarizeUnitResults(array $unitResults, int $qty, int $fallbackCostPrice): array
    {
        $successCount = 0;
        $failedMessages = [];
        $trxIds = [];
        $sns = [];
        $totalCost = 0;

        for ($i = 1; $i <= $qty; $i++) {
            $unit = $unitResults[(string) $i] ?? null;

            if (! is_array($unit)) {
                continue;
            }

            if (! empty($unit['trx_id'])) {
                $trxIds[] = (string) $unit['trx_id'];
            }

            if (($unit['status'] ?? null) === Transaction::ORDER_SUCCESS) {
                $successCount++;
                $totalCost += (int) ($unit['price'] ?? 0);
                if (! empty($unit['sn'])) {
                    $sns[] = (string) $unit['sn'];
                }
            } elseif (($unit['status'] ?? null) === Transaction::ORDER_FAILED) {
                $failedMessages[] = "Unit {$i}/{$qty}: ".($unit['message'] ?? 'Gagal');
            }
        }

        if ($successCount === $qty) {
            return [
                'order_status' => Transaction::ORDER_SUCCESS,
                'trx_id' => $trxIds !== [] ? implode(',', array_unique($trxIds)) : null,
                'sn' => $sns !== [] ? implode(' | ', $sns) : null,
                'cost_price' => $totalCost > 0 ? $totalCost : $fallbackCostPrice,
                'fail_reason' => null,
            ];
        }

        if ($failedMessages !== []) {
            return [
                'order_status' => Transaction::ORDER_FAILED,
                'trx_id' => $trxIds !== [] ? implode(',', array_unique($trxIds)) : null,
                'sn' => $sns !== [] ? implode(' | ', $sns) : null,
                'cost_price' => $totalCost > 0 ? $totalCost : $fallbackCostPrice,
                'fail_reason' => implode(' ; ', $failedMessages),
            ];
        }

        return [
            'order_status' => Transaction::ORDER_PROCESSING,
            'trx_id' => $trxIds !== [] ? implode(',', array_unique($trxIds)) : null,
            'sn' => $sns !== [] ? implode(' | ', $sns) : null,
            'cost_price' => $fallbackCostPrice,
            'fail_reason' => null,
        ];
    }

    /**
     * Apply a status update from VIPayment (webhook callback or polling) to a transaction.
     *
     * @return array{found: bool, already_done?: bool, notify?: string, trx?: Transaction}
     */
    public function applySupplierStatus(
        string $trxId,
        string $rawStatus,
        ?string $note = null,
        int $price = 0,
        ?string $failMessage = null,
        ?int $transactionIdHint = null,
    ): array {
        $status = strtolower(trim($rawStatus));
        $cleanTrxId = trim($trxId);
        $cleanNote = trim((string) $note);

        if ($cleanTrxId === '' && $transactionIdHint === null) {
            return ['found' => false];
        }

        $result = DB::transaction(function () use ($cleanTrxId, $status, $cleanNote, $price, $failMessage, $transactionIdHint): array {
            $trx = $this->findLockedTransaction($cleanTrxId, $transactionIdHint);

            if (! $trx) {
                return ['found' => false];
            }

            if ($trx->payment_status === Transaction::PAY_REFUNDED || $trx->order_status === Transaction::ORDER_SUCCESS) {
                return ['found' => true, 'already_done' => true, 'trx' => $trx];
            }

            if ($trx->effectiveQuantity() > 1 && is_array($trx->unit_results) && $trx->unit_results !== []) {
                $unitOutcome = $this->applyUnitStatus($trx, $cleanTrxId, $status, $cleanNote, $price, $failMessage);
                if ($unitOutcome !== null) {
                    return $unitOutcome;
                }
            }

            if (in_array($status, ['success', 'sukses', 'completed'], true)) {
                $trx->order_status = Transaction::ORDER_SUCCESS;
                $trx->supplier_trx_id = $cleanTrxId !== '' ? $cleanTrxId : $trx->supplier_trx_id;
                $trx->serial_number = $cleanNote !== '' ? $cleanNote : $trx->serial_number;
                if ($price > 0) {
                    $trx->cost_price = $price;
                    $trx->net_profit = $trx->recalculateProfit();
                }
                $trx->completed_at = now();
                $trx->fail_reason = $trx->supplierFailureReasonWithLegacyRefund(null);
                $trx->save();

                return ['found' => true, 'notify' => 'SUCCESS', 'trx' => $trx];
            }

            if (in_array($status, ['error', 'gagal', 'failed'], true)) {
                $wasAlreadyFailed = $trx->order_status === Transaction::ORDER_FAILED;

                $trx->update([
                    'order_status' => Transaction::ORDER_FAILED,
                    'supplier_trx_id' => $cleanTrxId !== '' ? $cleanTrxId : $trx->supplier_trx_id,
                    'fail_reason' => $trx->supplierFailureReasonWithLegacyRefund($cleanNote !== '' ? $cleanNote : ($failMessage ?: 'VIPayment mengembalikan status error')),
                ]);

                return array_filter([
                    'found' => true,
                    'notify' => $wasAlreadyFailed ? null : 'FAILED',
                    'trx' => $trx,
                ], fn ($v) => $v !== null);
            }

            if ($cleanTrxId !== '' && $trx->supplier_trx_id !== $cleanTrxId) {
                $trx->update(['supplier_trx_id' => $cleanTrxId]);
            }

            return ['found' => true, 'trx' => $trx];
        });

        /** @var Transaction|null $trx */
        $trx = $result['trx'] ?? null;

        if (($result['notify'] ?? null) === 'SUCCESS' && $trx) {
            Cache::forget('vipayment_balance');
            $this->dispatchSuccessNotification($trx);
        } elseif (($result['notify'] ?? null) === 'FAILED' && $trx) {
            Cache::forget('vipayment_balance');
            $this->dispatchFailureNotification($trx);
        }

        return $result;
    }

    private function findLockedTransaction(string $cleanTrxId, ?int $transactionIdHint): ?Transaction
    {
        if ($transactionIdHint !== null) {
            $trx = Transaction::query()->lockForUpdate()->find($transactionIdHint);
            if ($trx) {
                return $trx;
            }
        }

        if ($cleanTrxId !== '') {
            $trx = Transaction::query()
                ->where('supplier_trx_id', $cleanTrxId)
                ->lockForUpdate()
                ->first();

            if ($trx) {
                return $trx;
            }

            $candidateIds = Transaction::query()
                ->where('supplier_trx_id', 'like', "%{$cleanTrxId}%")
                ->pluck('id');

            foreach ($candidateIds as $cid) {
                $locked = Transaction::query()->lockForUpdate()->find($cid);
                if (! $locked) {
                    continue;
                }
                $trxIds = array_map('trim', explode(',', (string) $locked->supplier_trx_id));
                if (in_array($cleanTrxId, $trxIds, true)) {
                    return $locked;
                }
            }
        }

        return null;
    }

    /**
     * @return array{found: bool, notify?: string, trx: Transaction}|null
     */
    private function applyUnitStatus(
        Transaction $trx,
        string $cleanTrxId,
        string $status,
        string $cleanNote,
        int $price,
        ?string $failMessage,
    ): ?array {
        $qty = $trx->effectiveQuantity();
        $unitResults = $trx->unit_results;
        $matchedKey = null;

        foreach ($unitResults as $key => $unit) {
            if (is_array($unit) && trim((string) ($unit['trx_id'] ?? '')) === $cleanTrxId) {
                $matchedKey = (string) $key;
                break;
            }
        }

        if ($matchedKey === null) {
            return null;
        }

        if (in_array($status, ['success', 'sukses', 'completed'], true)) {
            $unitResults[$matchedKey] = [
                'ref_id' => $unitResults[$matchedKey]['ref_id'] ?? $trx->unitSupplierRefId((int) $matchedKey),
                'status' => Transaction::ORDER_SUCCESS,
                'trx_id' => $cleanTrxId,
                'sn' => $cleanNote !== '' ? $cleanNote : ($unitResults[$matchedKey]['sn'] ?? null),
                'price' => $price > 0 ? $price : (int) ($unitResults[$matchedKey]['price'] ?? 0),
                'message' => null,
            ];
        } elseif (in_array($status, ['error', 'gagal', 'failed'], true)) {
            $unitResults[$matchedKey] = [
                'ref_id' => $unitResults[$matchedKey]['ref_id'] ?? $trx->unitSupplierRefId((int) $matchedKey),
                'status' => Transaction::ORDER_FAILED,
                'trx_id' => $cleanTrxId,
                'sn' => null,
                'price' => 0,
                'message' => $cleanNote !== '' ? $cleanNote : ($failMessage ?: 'VIPayment mengembalikan status error'),
            ];
        } else {
            $unitResults[$matchedKey] = array_merge($unitResults[$matchedKey], [
                'status' => Transaction::ORDER_PROCESSING,
                'trx_id' => $cleanTrxId,
            ]);
        }

        $summary = $this->summarizeUnitResults($unitResults, $qty, $trx->cost_price);
        $wasAlreadyFailed = $trx->order_status === Transaction::ORDER_FAILED;

        $trx->unit_results = $unitResults;
        $trx->supplier_trx_id = $summary['trx_id'] ?? $trx->supplier_trx_id;
        $trx->serial_number = $summary['sn'] ?? $trx->serial_number;
        $trx->cost_price = $summary['cost_price'];
        $trx->net_profit = $trx->recalculateProfit();
        $trx->order_status = $summary['order_status'];
        $trx->fail_reason = $trx->supplierFailureReasonWithLegacyRefund($summary['fail_reason']);

        if ($summary['order_status'] === Transaction::ORDER_SUCCESS) {
            $trx->completed_at = now();
        }

        $trx->save();

        $notify = null;
        if ($summary['order_status'] === Transaction::ORDER_SUCCESS) {
            $notify = 'SUCCESS';
        } elseif ($summary['order_status'] === Transaction::ORDER_FAILED && ! $wasAlreadyFailed) {
            $notify = 'FAILED';
        }

        return array_filter([
            'found' => true,
            'notify' => $notify,
            'trx' => $trx,
        ], fn ($v) => $v !== null);
    }

    /**
     * Poll VIPayment status for a single transaction.
     *
     * @return array{ok: bool, status: string, message: string}
     */
    public function syncTransaction(Transaction $transaction): array
    {
        $transaction->loadMissing('product');

        if ($transaction->payment_status !== Transaction::PAY_PAID) {
            return [
                'ok' => false,
                'status' => $transaction->order_status,
                'message' => "Transaksi {$transaction->invoice_no} belum PAID.",
            ];
        }

        if ($transaction->order_status === Transaction::ORDER_SUCCESS) {
            return [
                'ok' => true,
                'status' => Transaction::ORDER_SUCCESS,
                'message' => "Transaksi {$transaction->invoice_no} sudah berstatus SUCCESS.",
            ];
        }

        $serviceType = $transaction->product?->service_type ?: 'game';

        if ($transaction->effectiveQuantity() > 1 && is_array($transaction->unit_results) && $transaction->unit_results !== []) {
            return $this->syncMultiUnitTransaction($transaction, $serviceType);
        }

        $trxId = trim((string) $transaction->supplier_trx_id);
        if ($trxId === '') {
            return [
                'ok' => false,
                'status' => $transaction->order_status,
                'message' => "Transaksi {$transaction->invoice_no} belum memiliki ID transaksi VIPayment (trxid).",
            ];
        }

        $poll = $this->vipayment->checkStatus($trxId, $serviceType);

        if (! $poll['ok']) {
            return [
                'ok' => false,
                'status' => $transaction->order_status,
                'message' => $poll['message'] ?? 'Gagal mengecek status VIPayment.',
            ];
        }

        $applied = $this->applySupplierStatus(
            trxId: (string) ($poll['trx_id'] ?? $trxId),
            rawStatus: (string) ($poll['status'] ?? 'waiting'),
            note: $poll['sn'] ?? null,
            price: (int) ($poll['price'] ?? 0),
            failMessage: $poll['message'] ?? null,
            transactionIdHint: $transaction->id,
        );

        return $this->formatSyncResponse($transaction, $applied['trx'] ?? $transaction->fresh());
    }

    /**
     * @return array{ok: bool, status: string, message: string}
     */
    private function syncMultiUnitTransaction(Transaction $transaction, string $serviceType): array
    {
        $qty = $transaction->effectiveQuantity();
        $unitResults = $transaction->unit_results;
        $updated = $transaction;

        for ($i = 1; $i <= $qty; $i++) {
            $unit = $unitResults[(string) $i] ?? null;
            if (! is_array($unit) || ($unit['status'] ?? null) === Transaction::ORDER_SUCCESS) {
                continue;
            }

            $unitTrxId = trim((string) ($unit['trx_id'] ?? ''));
            if ($unitTrxId === '') {
                continue;
            }

            $poll = $this->vipayment->checkStatus($unitTrxId, $serviceType);
            if (! $poll['ok']) {
                continue;
            }

            $applied = $this->applySupplierStatus(
                trxId: (string) ($poll['trx_id'] ?? $unitTrxId),
                rawStatus: (string) ($poll['status'] ?? 'waiting'),
                note: $poll['sn'] ?? null,
                price: (int) ($poll['price'] ?? 0),
                failMessage: $poll['message'] ?? null,
                transactionIdHint: $transaction->id,
            );
            $updated = $applied['trx'] ?? $updated;
        }

        return $this->formatSyncResponse($transaction, $updated->fresh() ?? $updated);
    }

    /**
     * @return array{ok: bool, status: string, message: string}
     */
    private function formatSyncResponse(Transaction $original, ?Transaction $updated): array
    {
        return match ($updated?->order_status) {
            Transaction::ORDER_SUCCESS => [
                'ok' => true,
                'status' => Transaction::ORDER_SUCCESS,
                'message' => "Status {$original->invoice_no} diupdate menjadi SUCCESS".($updated->serial_number ? " (SN: {$updated->serial_number})" : '').'.',
            ],
            Transaction::ORDER_FAILED => [
                'ok' => true,
                'status' => Transaction::ORDER_FAILED,
                'message' => "Status {$original->invoice_no} gagal di VIPayment: ".($updated->failureReasonForDisplay() ?? 'Alasan tidak tersedia').'.',
            ],
            default => [
                'ok' => true,
                'status' => Transaction::ORDER_PROCESSING,
                'message' => "Status {$original->invoice_no} di VIPayment masih WAITING/PROCESSING.",
            ],
        };
    }

    /**
     * Poll VIPayment status for all PAID orders still in PROCESSING state.
     *
     * @return array{checked: int, updated: int, success: int, failed: int, pending: int, still_pending: int, errors: int}
     */
    public function syncPendingTransactions(int $limit = 30): array
    {
        $summary = [
            'checked' => 0,
            'updated' => 0,
            'success' => 0,
            'failed' => 0,
            'pending' => 0,
            'still_pending' => 0,
            'errors' => 0,
        ];

        $pendingOrders = Transaction::query()
            ->where('payment_status', Transaction::PAY_PAID)
            ->where('order_status', Transaction::ORDER_PROCESSING)
            ->where(function ($q): void {
                $q->where('supplier_provider', 'vipayment')
                    ->orWhereNull('supplier_provider');
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($pendingOrders as $trx) {
            $summary['checked']++;
            $res = $this->syncTransaction($trx);

            if (! $res['ok']) {
                $summary['errors']++;

                continue;
            }

            if ($res['status'] === Transaction::ORDER_SUCCESS) {
                $summary['success']++;
                $summary['updated']++;
            } elseif ($res['status'] === Transaction::ORDER_FAILED) {
                $summary['failed']++;
                $summary['updated']++;
            } else {
                $summary['pending']++;
                $summary['still_pending']++;
            }
        }

        return $summary;
    }

    public function dispatchSuccessNotification(Transaction $trx): void
    {
        $snLine = $trx->serial_number ? "\n𖹭 SN/Ref :: `{$trx->serial_number}`" : '';
        $accountLabel = $trx->formattedAccountLabel();
        $storeName = config('app.name', 'MYSTRÉ Store');

        SendWhatsappJob::dispatch(
            $trx->customer_phone,
            "✅ *TOPUP BERHASIL!*\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."𖹭 Invoice :: `{$trx->invoice_no}`\n"
            ."𖹭 Item :: {$trx->product_name}\n"
            ."𖹭 Akun :: {$accountLabel}{$snLine}\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."Terima kasih sudah topup di *{$storeName}*! 🎮💎"
        );
    }

    public function dispatchFailureNotification(Transaction $trx, string $senderType = 'BOT', bool $legacyRefundOnly = false): bool
    {
        $trx = $trx->fresh();
        if (! $trx || $trx->payment_status !== Transaction::PAY_PAID || $trx->order_status !== Transaction::ORDER_FAILED
            || $trx->refundDestination() !== null
            || ($legacyRefundOnly && (! $trx->hasLegacyRefundRequest() || ! $trx->canRequestFullRefund()))) {
            return false;
        }

        if (! $trx->canRequestFullRefund()) {
            SendWhatsappJob::dispatch($trx->customer_phone, "Pesanan *{$trx->invoice_no}* memerlukan pengecekan per unit. Ketik *admin* untuk bantuan.", null, $senderType);
            $this->adminAlert->notify("Pesanan *{$trx->invoice_no}* gagal dan memerlukan pengecekan status per unit di Backoffice.");

            return true;
        }

        $accountLabel = $trx->formattedAccountLabel();
        $total = number_format($trx->sell_price, 0, ',', '.');
        $rawReason = $trx->failureReasonForDisplay() ?? 'Kendala supplier';
        $isCrossBorder = stripos($rawReason, 'CROSS_BORDER') !== false || stripos($rawReason, 'region') !== false;
        $isDoubleDiamondLimit = stripos($rawReason, 'DOUBLE_DIAMOND_LIMIT') !== false;
        $isFirstTopUp = $this->isFirstTopUpTransaction($trx);
        $reasonText = match (true) {
            $isCrossBorder => 'Akun terdeteksi region luar Indonesia (jalur ID ditolak)',
            $isDoubleDiamondLimit => 'Akun sudah pernah memakai kuota First Top Up / Double Diamond sebelumnya',
            default => $rawReason,
        };

        $isRegularDiamondAlternative = $isFirstTopUp && ! $isCrossBorder;
        $alternative = $trx->hasLegacyRefundRequest() ? null : ($isRegularDiamondAlternative
            ? $this->findRegularDiamondEquivalent($trx)
            : $this->findGlobalEquivalentProduct($trx));
        $separator = '━━━━━━━━━━━━━━━━━━';
        $accountId = Transaction::formatAccountLabel($trx->game_id, $trx->server_id);
        $storeName = AppSetting::getValue('store_name', (string) config('app.name', 'MYSTRÉ Store'));
        $lines = [
            '⚠️ *PESANAN MEMERLUKAN TINDAKAN*',
            $separator,
            '',
            '📋 *Detail Pesanan*',
            "Invoice : {$trx->invoice_no}",
        ];
        if ($trx->nickname) {
            $lines[] = "Nickname : {$trx->nickname}";
        }
        $lines[] = "User ID : {$accountId}";
        $lines[] = "Item : {$trx->product_name}";
        $lines[] = "Total Bayar : *Rp{$total}*";
        $lines[] = '';
        $lines[] = '💳 *Pembayaran Berhasil*';
        $lines[] = 'Pembayaran kamu sudah diterima, namun pesanan belum dapat diproses.';
        $lines[] = '';

        if ($alternative !== null) {
            if ($isRegularDiamondAlternative) {
                $lines[] = 'Jika akun kamu sudah pernah mengklaim bonus First Top Up, silakan pilih solusi berikut:';
                $lines[] = '';
                $lines[] = '1️⃣ *Tukar Diamond*';
                $lines[] = $alternative->region === Product::REGION_ID
                    ? 'Alihkan pesanan ke Diamond Reguler Indonesia.'
                    : "Alihkan pesanan ke Diamond Reguler ({$alternative->region}).";
            } else {
                $lines[] = 'Silakan pilih solusi berikut:';
                $lines[] = '';
                $lines[] = '1️⃣ *Lanjut Global*';
                $lines[] = "Alihkan pesanan ke {$alternative->name} ({$alternative->region}).";
            }
            $lines[] = '';
        }

        $lines[] = '2️⃣ *Refund 100%*';
        $lines[] = "Pengembalian dana penuh sebesar Rp{$total}.";
        $lines[] = '';
        $lines[] = $separator;
        $lines[] = $alternative !== null ? 'Balas *1* atau *2* untuk melanjutkan.' : 'Balas *2* untuk melanjutkan.';
        $lines[] = '';
        $lines[] = 'Untuk refund, kirim: *Bank / E-Wallet | Nomor Rekening / HP | Nama Pemilik*';
        $lines[] = 'Contoh: `DANA | 081234567890 | Budi`';
        $lines[] = '';
        $lines[] = 'Mohon maaf atas kendalanya. 🙏';
        $lines[] = '';
        $lines[] = "*{$storeName}* — _Your Gaming Partner_";

        BotSession::query()->updateOrCreate(
            ['phone' => $trx->customer_phone],
            [
                'state' => BotSession::STATE_FAILED_ORDER_CHOICE,
                'context' => ['failed_transaction_id' => $trx->id],
                'expires_at' => now()->addHours(24),
            ],
        );

        SendWhatsappJob::dispatch($trx->customer_phone, implode("\n", $lines), null, $senderType);

        $this->adminAlert->notify(
            "⚠️ *ALERT ORDER GAGAL (SUPPLIER)*\n"
            ."Invoice: `{$trx->invoice_no}`\n"
            ."WA Pembeli: {$trx->customer_phone}\n"
            ."Produk: {$trx->product_name} (Rp {$total})\n"
            ."Akun: {$accountLabel}\n"
            ."Kendala: {$reasonText}"
        );

        return true;
    }

    public function findGlobalEquivalentProduct(Transaction $trx): ?Product
    {
        $candidates = Product::active()
            ->where('region', Product::REGION_GLOBAL)
            ->where('cost_price', '<=', (int) $trx->sell_price)
            ->orderBy('cost_price')
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        $haystack = strtolower($trx->product_code.' '.$trx->product_name);

        if (str_contains($haystack, 'weekly') || str_contains($haystack, 'wdp')) {
            $weekly = $candidates->first(
                fn (Product $p): bool => str_contains(strtolower($p->name.' '.$p->code), 'weekly')
                    || str_contains(strtolower($p->code), 'wdp')
            );
            if ($weekly) {
                return $weekly;
            }
        }

        if (preg_match('/(\d+)/', $trx->product_name, $matches)) {
            $targetNominal = (int) $matches[1];
            $closest = $candidates->sortBy(function (Product $p) use ($targetNominal): int {
                if (preg_match('/(\d+)/', $p->name, $m)) {
                    return abs((int) $m[1] - $targetNominal);
                }

                return PHP_INT_MAX;
            })->first();

            if ($closest) {
                return $closest;
            }
        }

        return $candidates->last();
    }

    public function isFirstTopUpTransaction(Transaction $trx): bool
    {
        if ($trx->product?->category === 'first_topup') {
            return true;
        }

        $haystack = strtolower($trx->product_code.' '.$trx->product_name);

        return str_contains($haystack, 'first top up')
            || str_contains($haystack, 'first topup')
            || str_contains($haystack, 'first recharge')
            || str_starts_with(strtoupper($trx->product_code), 'MLFT');
    }

    public function findRegularDiamondEquivalent(Transaction $trx): ?Product
    {
        $region = strtoupper($trx->product?->region ?: Product::REGION_ID);

        return Product::active()
            ->where('region', $region)
            ->where('category', 'diamond')
            ->where('cost_price', '<=', (int) $trx->sell_price)
            ->reorder('cost_price', 'desc')
            ->first();
    }

    /**
     * @return array{ok: bool, message: string, transaction?: Transaction, product?: Product}
     */
    public function switchTransactionToRecommendedAlternative(Transaction $trx, string $senderType = 'BOT'): array
    {
        $isCrossBorder = stripos((string) ($trx->fail_reason ?? ''), 'CROSS_BORDER') !== false;

        if ($this->isFirstTopUpTransaction($trx) && ! $isCrossBorder) {
            $regular = $this->findRegularDiamondEquivalent($trx);

            if (! $regular) {
                return [
                    'ok' => false,
                    'message' => 'Tidak ada produk Diamond reguler yang sesuai harga untuk transaksi ini.',
                ];
            }

            return $this->switchTransactionToGlobalAndDispatch($trx, $regular, $senderType);
        }

        return $this->switchTransactionToGlobalAndDispatch($trx, null, $senderType);
    }

    /**
     * @return array{ok: bool, message: string, transaction?: Transaction, product?: Product}
     */
    public function switchTransactionToGlobalAndDispatch(
        Transaction $transaction,
        ?Product $targetProduct = null,
        string $senderType = 'BOT',
        bool $allowLoss = false,
    ): array {
        $newProduct = $targetProduct ?? $this->findGlobalEquivalentProduct($transaction);

        if (! $newProduct) {
            return [
                'ok' => false,
                'message' => 'Tidak ada produk GLOBAL yang cocok dan sesuai harga untuk transaksi ini.',
            ];
        }

        if (! $allowLoss && $newProduct->cost_price > $transaction->sell_price) {
            return [
                'ok' => false,
                'message' => sprintf(
                    'Modal %s (Rp %s) melebihi harga bayar pembeli (Rp %s). Pilih produk yang sesuai agar tidak rugi.',
                    $newProduct->code,
                    number_format($newProduct->cost_price, 0, ',', '.'),
                    number_format($transaction->sell_price, 0, ',', '.'),
                ),
            ];
        }

        $updated = DB::transaction(function () use ($transaction, $newProduct): ?Transaction {
            $trx = Transaction::query()->lockForUpdate()->find($transaction->id);

            if (! $trx || $trx->payment_status !== Transaction::PAY_PAID || $trx->order_status === Transaction::ORDER_SUCCESS) {
                return null;
            }

            if ($trx->refundDestination() !== null || $trx->hasLegacyRefundRequest()) {
                return null;
            }

            $trx->product_id = $newProduct->id;
            $trx->product_code = $newProduct->code;
            $trx->product_name = "{$newProduct->name} ({$newProduct->region})";
            $trx->quantity = 1;
            $trx->cost_price = $newProduct->cost_price;
            $trx->supplier_ref_id = $trx->nextSupplierRefId();
            $trx->supplier_trx_id = null;
            $trx->supplier_provider = 'vipayment';
            $trx->unit_results = null;
            $trx->order_status = Transaction::ORDER_PENDING;
            $trx->fail_reason = null;
            $trx->net_profit = $trx->recalculateProfit();
            $trx->save();

            return $trx;
        });

        if (! $updated) {
            return [
                'ok' => false,
                'message' => 'Transaksi tidak memenuhi syarat untuk dialihkan.',
            ];
        }

        SendWhatsappJob::dispatch(
            $updated->customer_phone,
            "🔄 *PENGALIHAN JALUR {$updated->invoice_no}*\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."Pesanan kamu dialihkan ke jalur *{$newProduct->region}* (*{$newProduct->code}*) dan sedang diproses ke VIPayment...",
            null,
            $senderType,
        );

        ProcessVipaymentOrderJob::dispatch($updated->id);

        return [
            'ok' => true,
            'message' => "Transaksi {$updated->invoice_no} dialihkan ke {$newProduct->code} ({$newProduct->region}) & diproses ulang.",
            'transaction' => $updated,
            'product' => $newProduct,
        ];
    }
}
