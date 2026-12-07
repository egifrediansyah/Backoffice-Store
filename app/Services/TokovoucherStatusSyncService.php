<?php

namespace App\Services;

use App\Jobs\ProcessTokovoucherOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Models\BotSession;
use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TokovoucherStatusSyncService
{
    public function __construct(
        public TokovoucherService $tokovoucher,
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
     * Apply a status update from TokoVoucher (webhook callback or polling) to a transaction.
     *
     * @return array{found: bool, already_done?: bool, notify?: string, trx?: Transaction}
     */
    public function applySupplierStatus(
        string $refId,
        ?string $trxId,
        string $rawStatus,
        ?string $sn = null,
        int $price = 0,
        ?string $failMessage = null,
    ): array {
        $status = strtolower(trim($rawStatus));
        $cleanTrxId = trim((string) $trxId);
        $cleanSn = trim((string) $sn);

        $unitIndex = null;
        $lookupRefId = $refId;
        if (preg_match('/^(.*)-U(\d+)$/', $refId, $unitMatch) === 1) {
            $lookupRefId = $unitMatch[1];
            $unitIndex = (int) $unitMatch[2];
        }

        $result = DB::transaction(function () use ($lookupRefId, $refId, $unitIndex, $cleanTrxId, $status, $cleanSn, $price, $failMessage) {
            $trx = Transaction::query()
                ->when($lookupRefId !== '', fn ($q) => $q->where(function ($sub) use ($lookupRefId) {
                    $sub->where('invoice_no', $lookupRefId)->orWhere('supplier_ref_id', $lookupRefId);
                }))
                ->when($lookupRefId === '' && $cleanTrxId !== '', fn ($q) => $q->where('supplier_trx_id', $cleanTrxId))
                ->lockForUpdate()
                ->first();

            if (! $trx) {
                return ['found' => false];
            }

            if ($trx->order_status === Transaction::ORDER_SUCCESS) {
                return ['found' => true, 'already_done' => true, 'trx' => $trx];
            }

            if ($trx->effectiveQuantity() > 1 && $unitIndex !== null) {
                $qty = $trx->effectiveQuantity();
                $unitResults = is_array($trx->unit_results) ? $trx->unit_results : [];
                $key = (string) $unitIndex;

                if (in_array($status, ['sukses', 'success', 'completed'], true)) {
                    $unitResults[$key] = [
                        'ref_id' => $refId,
                        'status' => Transaction::ORDER_SUCCESS,
                        'trx_id' => $cleanTrxId !== '' ? $cleanTrxId : ($unitResults[$key]['trx_id'] ?? null),
                        'sn' => $cleanSn !== '' ? $cleanSn : ($unitResults[$key]['sn'] ?? null),
                        'price' => $price > 0 ? $price : (int) ($unitResults[$key]['price'] ?? 0),
                        'message' => null,
                    ];
                } elseif (in_array($status, ['gagal', 'failed', 'error'], true)) {
                    $unitResults[$key] = [
                        'ref_id' => $refId,
                        'status' => Transaction::ORDER_FAILED,
                        'trx_id' => $cleanTrxId !== '' ? $cleanTrxId : ($unitResults[$key]['trx_id'] ?? null),
                        'sn' => null,
                        'price' => 0,
                        'message' => $cleanSn !== '' ? $cleanSn : ($failMessage ?: 'Supplier returned failed status'),
                    ];
                } else {
                    $unitResults[$key] = array_merge($unitResults[$key] ?? ['ref_id' => $refId], [
                        'status' => Transaction::ORDER_PROCESSING,
                        'trx_id' => $cleanTrxId !== '' ? $cleanTrxId : ($unitResults[$key]['trx_id'] ?? null),
                    ]);
                }

                $summary = $this->summarizeUnitResults($unitResults, $qty, $trx->cost_price);

                $trx->unit_results = $unitResults;
                $trx->supplier_trx_id = $summary['trx_id'] ?? $trx->supplier_trx_id;
                $trx->serial_number = $summary['sn'] ?? $trx->serial_number;
                $trx->cost_price = $summary['cost_price'];
                $trx->net_profit = $trx->recalculateProfit();
                $trx->order_status = $summary['order_status'];
                $trx->fail_reason = $summary['fail_reason'];

                if ($summary['order_status'] === Transaction::ORDER_SUCCESS) {
                    $trx->completed_at = now();
                }

                $trx->save();

                return array_filter([
                    'found' => true,
                    'notify' => $summary['order_status'] === Transaction::ORDER_SUCCESS
                        ? 'SUCCESS'
                        : ($summary['order_status'] === Transaction::ORDER_FAILED ? 'FAILED' : null),
                    'trx' => $trx,
                ], fn ($v) => $v !== null);
            }

            if (in_array($status, ['sukses', 'success', 'completed'], true)) {
                $trx->order_status = Transaction::ORDER_SUCCESS;
                $trx->supplier_trx_id = $cleanTrxId !== '' ? $cleanTrxId : $trx->supplier_trx_id;
                $trx->serial_number = $cleanSn !== '' ? $cleanSn : $trx->serial_number;
                if ($price > 0) {
                    $trx->cost_price = $price;
                    $trx->net_profit = $trx->recalculateProfit();
                }
                $trx->completed_at = now();
                $trx->fail_reason = null;
                $trx->save();

                return ['found' => true, 'notify' => 'SUCCESS', 'trx' => $trx];
            }

            if (in_array($status, ['gagal', 'failed', 'error'], true)) {
                $trx->update([
                    'order_status' => Transaction::ORDER_FAILED,
                    'supplier_trx_id' => $cleanTrxId !== '' ? $cleanTrxId : $trx->supplier_trx_id,
                    'fail_reason' => $cleanSn !== '' ? $cleanSn : ($failMessage ?: 'Supplier returned failed status'),
                ]);

                return ['found' => true, 'notify' => 'FAILED', 'trx' => $trx];
            }

            if ($cleanTrxId !== '' && $trx->supplier_trx_id !== $cleanTrxId) {
                $trx->update(['supplier_trx_id' => $cleanTrxId]);
            }

            return ['found' => true, 'trx' => $trx];
        });

        /** @var Transaction|null $trx */
        $trx = $result['trx'] ?? null;

        if (($result['notify'] ?? null) === 'SUCCESS' && $trx) {
            Cache::forget('tokovoucher_balance');
            $this->dispatchSuccessNotification($trx);
        } elseif (($result['notify'] ?? null) === 'FAILED' && $trx) {
            Cache::forget('tokovoucher_balance');
            $this->dispatchFailureNotification($trx);
        }

        return $result;
    }

    /**
     * Poll TokoVoucher /v1/transaksi/status for a single transaction.
     *
     * @return array{ok: bool, status: string, message: string}
     */
    public function syncTransaction(Transaction $transaction): array
    {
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

        if ($transaction->effectiveQuantity() > 1) {
            $qty = $transaction->effectiveQuantity();
            $unitResults = is_array($transaction->unit_results) ? $transaction->unit_results : [];
            $updated = $transaction;

            for ($i = 1; $i <= $qty; $i++) {
                if (($unitResults[(string) $i]['status'] ?? null) === Transaction::ORDER_SUCCESS) {
                    continue;
                }

                $unitRef = $transaction->unitSupplierRefId($i);
                $poll = $this->tokovoucher->checkStatus($unitRef);

                if (! $poll['ok']) {
                    continue;
                }

                $applied = $this->applySupplierStatus(
                    refId: $unitRef,
                    trxId: $poll['trx_id'] ?? null,
                    rawStatus: (string) ($poll['status'] ?? 'pending'),
                    sn: $poll['sn'] ?? null,
                    price: (int) ($poll['price'] ?? 0),
                    failMessage: $poll['message'] ?? null,
                );
                $updated = $applied['trx'] ?? $updated;
            }

            $updated = $updated->fresh() ?? $updated;

            return match ($updated->order_status) {
                Transaction::ORDER_SUCCESS => [
                    'ok' => true,
                    'status' => Transaction::ORDER_SUCCESS,
                    'message' => "Status {$transaction->invoice_no} diupdate menjadi SUCCESS".($updated->serial_number ? " (SN: {$updated->serial_number})" : '').'.',
                ],
                Transaction::ORDER_FAILED => [
                    'ok' => true,
                    'status' => Transaction::ORDER_FAILED,
                    'message' => "Status {$transaction->invoice_no} gagal di TokoVoucher: {$updated->fail_reason}.",
                ],
                default => [
                    'ok' => true,
                    'status' => Transaction::ORDER_PROCESSING,
                    'message' => "Status {$transaction->invoice_no} di TokoVoucher masih PENDING/PROCESSING.",
                ],
            };
        }

        $refId = $transaction->effectiveSupplierRefId();
        $poll = $this->tokovoucher->checkStatus($refId);

        if (! $poll['ok']) {
            return [
                'ok' => false,
                'status' => $transaction->order_status,
                'message' => $poll['message'] ?? 'Gagal mengecek status TokoVoucher.',
            ];
        }

        $applied = $this->applySupplierStatus(
            refId: $refId,
            trxId: $poll['trx_id'] ?? null,
            rawStatus: (string) ($poll['status'] ?? 'pending'),
            sn: $poll['sn'] ?? null,
            price: (int) ($poll['price'] ?? 0),
            failMessage: $poll['message'] ?? null,
        );

        /** @var Transaction|null $updated */
        $updated = $applied['trx'] ?? $transaction->fresh();

        return match ($updated?->order_status) {
            Transaction::ORDER_SUCCESS => [
                'ok' => true,
                'status' => Transaction::ORDER_SUCCESS,
                'message' => "Status {$transaction->invoice_no} diupdate menjadi SUCCESS".($updated->serial_number ? " (SN: {$updated->serial_number})" : '').'.',
            ],
            Transaction::ORDER_FAILED => [
                'ok' => true,
                'status' => Transaction::ORDER_FAILED,
                'message' => "Status {$transaction->invoice_no} gagal di TokoVoucher: {$updated->fail_reason}.",
            ],
            default => [
                'ok' => true,
                'status' => Transaction::ORDER_PROCESSING,
                'message' => "Status {$transaction->invoice_no} di TokoVoucher masih PENDING/PROCESSING.",
            ],
        };
    }

    /**
     * Poll TokoVoucher status for all PAID orders still in PROCESSING state.
     *
     * @return array{checked: int, success: int, failed: int, pending: int, errors: int}
     */
    public function syncPendingTransactions(int $limit = 30): array
    {
        $summary = [
            'checked' => 0,
            'success' => 0,
            'failed' => 0,
            'pending' => 0,
            'errors' => 0,
        ];

        $pendingOrders = Transaction::query()
            ->where('payment_status', Transaction::PAY_PAID)
            ->where('order_status', Transaction::ORDER_PROCESSING)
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
            } elseif ($res['status'] === Transaction::ORDER_FAILED) {
                $summary['failed']++;
            } else {
                $summary['pending']++;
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

    public function dispatchFailureNotification(Transaction $trx, string $senderType = 'BOT'): void
    {
        $accountLabel = $trx->formattedAccountLabel();
        $total = number_format($trx->sell_price, 0, ',', '.');
        $rawReason = trim((string) ($trx->fail_reason ?? 'Kendala supplier'));
        $isCrossBorder = stripos($rawReason, 'CROSS_BORDER') !== false;
        $isDoubleDiamondLimit = stripos($rawReason, 'DOUBLE_DIAMOND_LIMIT') !== false;
        $isFirstTopUp = $this->isFirstTopUpTransaction($trx);
        $reasonText = match (true) {
            $isCrossBorder => 'Akun terdeteksi region luar Indonesia (jalur ID ditolak)',
            $isDoubleDiamondLimit => 'Akun sudah pernah memakai kuota First Top Up / Double Diamond sebelumnya',
            default => $rawReason,
        };

        if ($isFirstTopUp && ! $isCrossBorder) {
            $regularCandidate = $this->findRegularDiamondEquivalent($trx);
            if ($regularCandidate !== null) {
                $options = "Jika akun sudah pernah klaim First Top Up, silakan balas chat ini:\n"
                    ."1️⃣ Balas *1* atau *tukar diamond* untuk dialihkan ke *{$regularCandidate->name}* (Diamond Reguler {$regularCandidate->region})\n"
                    .'2️⃣ Atau balas *2* / kirim *Nama E-Wallet/Bank + Nomor Rekening* untuk *refund 100%* 🙏';
            } else {
                $options = "Akun kemungkinan sudah pernah klaim First Top Up.\n"
                    .'Silakan balas *2* atau kirim *Nama E-Wallet/Bank + Nomor Rekening + Atas Nama* untuk *refund 100%* 🙏';
            }
        } else {
            $globalCandidate = $this->findGlobalEquivalentProduct($trx);

            if ($globalCandidate !== null) {
                $previewName = "{$globalCandidate->name} ({$globalCandidate->region})";
                $options = "Silakan balas chat ini:\n"
                    ."1️⃣ Balas *1* atau *lanjut global* untuk dialihkan ke *{$previewName}*\n"
                    .'2️⃣ Atau balas *2* / kirim *Nama E-Wallet/Bank + Nomor Rekening* untuk *refund 100%* 🙏';
            } else {
                $options = "Produk pengganti jalur Global yang sesuai harga tidak tersedia.\n"
                    .'Silakan balas *2* atau kirim *Nama E-Wallet/Bank + Nomor Rekening + Atas Nama* untuk *refund 100%* 🙏';
            }
        }

        BotSession::query()->updateOrCreate(
            ['phone' => $trx->customer_phone],
            [
                'state' => BotSession::STATE_FAILED_ORDER_CHOICE,
                'context' => ['failed_transaction_id' => $trx->id],
                'expires_at' => now()->addHours(24),
            ],
        );

        SendWhatsappJob::dispatch(
            $trx->customer_phone,
            "⚠️ *PESANAN PERLU KONFIRMASI*\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."𖹭 Invoice :: `{$trx->invoice_no}`\n"
            ."𖹭 Produk :: {$trx->product_name}\n"
            ."𖹭 Akun :: {$accountLabel}\n"
            ."𖹭 Kendala :: {$reasonText}\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."Pembayaran *Rp\u{00A0}{$total}* kamu sudah diterima dan *aman*.\n\n"
            .$options,
            null,
            $senderType,
        );

        $this->adminAlert->notify(
            "⚠️ *ALERT ORDER GAGAL (SUPPLIER)*\n"
            ."Invoice: `{$trx->invoice_no}`\n"
            ."WA Pembeli: {$trx->customer_phone}\n"
            ."Produk: {$trx->product_name} (Rp {$total})\n"
            ."Akun: {$accountLabel}\n"
            ."Kendala: {$reasonText}"
        );
    }

    /**
     * Find the closest affordable GLOBAL SKU matching a failed transaction.
     */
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
     * Switch a failed transaction to either a regular diamond (for failed First Top Up) or GLOBAL SKU.
     *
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
     * Switch a PAID/FAILED transaction to a GLOBAL/alternative product and dispatch processing.
     *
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

            $trx->product_id = $newProduct->id;
            $trx->product_code = $newProduct->code;
            $trx->product_name = "{$newProduct->name} ({$newProduct->region})";
            $trx->quantity = 1;
            $trx->cost_price = $newProduct->cost_price;
            $trx->supplier_ref_id = $trx->nextSupplierRefId();
            $trx->supplier_trx_id = null;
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
            ."Pesanan kamu dialihkan ke jalur *{$newProduct->region}* (*{$newProduct->code}*) dan sedang diproses ke TokoVoucher...",
            null,
            $senderType,
        );

        ProcessTokovoucherOrderJob::dispatch($updated->id);

        return [
            'ok' => true,
            'message' => "Transaksi {$updated->invoice_no} dialihkan ke {$newProduct->code} ({$newProduct->region}) & diproses ulang.",
            'transaction' => $updated,
            'product' => $newProduct,
        ];
    }
}
