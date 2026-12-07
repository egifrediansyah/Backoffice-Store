<?php

namespace App\Services;

use App\Jobs\ProcessTokovoucherOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Models\Transaction;
use App\Models\WebhookLog;
use Illuminate\Support\Facades\DB;

class PaymentVerificationService
{
    public function __construct(
        private TripayService $tripay,
        private AdminAlertService $adminAlert,
    ) {}

    public function looksNonInboundNotification(string $text): bool
    {
        if ($text === '') {
            return false;
        }

        $hasOutboundWord = preg_match('/\b(?:pencairan|penarikan|tarik\s+saldo|transfer\s+keluar|ditarik|disbursement|settlement\s+selesai)\b/iu', $text) === 1;
        $hasInboundWord = preg_match('/\b(?:diterima|menerima|pembayaran\s+qris|pembayaran\s+masuk|uang\s+masuk)\b/iu', $text) === 1;

        return $hasOutboundWord && ! $hasInboundWord;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function resolveAmount(array $payload, string $combinedText): int
    {
        $explicit = $payload['amount'] ?? $payload['nominal'] ?? null;

        if ($explicit !== null && $explicit !== '') {
            $parsed = $this->parseAmountString((string) $explicit);
            if ($parsed > 0) {
                return $parsed;
            }
        }

        if ($combinedText === '') {
            return 0;
        }

        if (preg_match('/(?:rp\.?|idr)\s*([\d.,]+)/i', $combinedText, $matches) === 1) {
            return $this->parseAmountString($matches[1]);
        }

        if (preg_match('/\b(\d{1,3}(?:[.,]\d{3})+)\b/', $combinedText, $matches) === 1) {
            return $this->parseAmountString($matches[1]);
        }

        return 0;
    }

    /**
     * Re-check whether a payment has actually arrived when the buyer claims payment or sends proof.
     *
     * @return array{
     *     status: 'already_paid'|'auto_paid'|'found_candidate_log'|'not_found',
     *     amount: ?int,
     *     missing_unique_code: bool,
     *     log_id: ?int,
     *     log_time: ?string,
     * }
     */
    public function recheckTransaction(Transaction $transaction): array
    {
        if ($transaction->payment_status === Transaction::PAY_PAID) {
            return [
                'status' => 'already_paid',
                'amount' => (int) $transaction->sell_price,
                'missing_unique_code' => false,
                'log_id' => null,
                'log_time' => null,
            ];
        }

        $driver = (string) config('services.payment.driver', 'tripay');

        if ($driver === 'tripay') {
            return $this->recheckViaTripay($transaction);
        }

        if ($driver === 'manual_qris') {
            return $this->recheckViaMutationLogs($transaction);
        }

        return [
            'status' => 'not_found',
            'amount' => null,
            'missing_unique_code' => false,
            'log_id' => null,
            'log_time' => null,
        ];
    }

    /**
     * @return array{
     *     status: 'already_paid'|'auto_paid'|'found_candidate_log'|'not_found',
     *     amount: ?int,
     *     missing_unique_code: bool,
     *     log_id: ?int,
     *     log_time: ?string,
     * }
     */
    private function recheckViaTripay(Transaction $transaction): array
    {
        if (blank($transaction->tripay_reference)) {
            return [
                'status' => 'not_found',
                'amount' => null,
                'missing_unique_code' => false,
                'log_id' => null,
                'log_time' => null,
            ];
        }

        $detail = $this->tripay->getTransactionDetail((string) $transaction->tripay_reference);

        if (! ($detail['ok'] ?? false) || strtoupper((string) ($detail['status'] ?? '')) !== 'PAID') {
            return [
                'status' => 'not_found',
                'amount' => null,
                'missing_unique_code' => false,
                'log_id' => null,
                'log_time' => null,
            ];
        }

        $paid = $this->markPaidAndDispatch($transaction, (string) $transaction->tripay_reference, 'Tripay Cek Ulang');

        if (! $paid) {
            return [
                'status' => 'already_paid',
                'amount' => (int) $transaction->sell_price,
                'missing_unique_code' => false,
                'log_id' => null,
                'log_time' => null,
            ];
        }

        return [
            'status' => 'auto_paid',
            'amount' => (int) $paid->sell_price,
            'missing_unique_code' => false,
            'log_id' => null,
            'log_time' => now()->format('H:i'),
        ];
    }

    /**
     * @return array{
     *     status: 'already_paid'|'auto_paid'|'found_candidate_log'|'not_found',
     *     amount: ?int,
     *     missing_unique_code: bool,
     *     log_id: ?int,
     *     log_time: ?string,
     * }
     */
    private function recheckViaMutationLogs(Transaction $transaction): array
    {
        $since = $transaction->created_at?->copy()->subMinutes(2) ?? now()->subHours(24);
        if ($since->lt(now()->subHours(24))) {
            $since = now()->subHours(24);
        }

        $logs = WebhookLog::query()
            ->where('event', 'payment_notification')
            ->where('created_at', '>=', $since)
            ->latest('id')
            ->limit(100)
            ->get();

        $paidRefs = Transaction::query()
            ->where('payment_status', Transaction::PAY_PAID)
            ->whereNotNull('tripay_reference')
            ->pluck('tripay_reference')
            ->all();

        $basePriceWithoutCode = $transaction->unique_code > 0
            ? ((int) $transaction->sell_price - (int) $transaction->unique_code)
            : null;

        $exactCandidate = null;
        $baseCandidate = null;

        foreach ($logs as $log) {
            $notes = (string) ($log->notes ?? '');
            if (str_starts_with($notes, 'Matched & auto-approved') || str_starts_with($notes, 'Matched on claim re-check')) {
                continue;
            }

            if ($log->reference && in_array($log->reference, $paidRefs, true)) {
                continue;
            }

            $payload = is_array($log->payload) ? $log->payload : [];
            $title = trim((string) ($payload['title'] ?? ''));
            $body = trim((string) ($payload['message'] ?? $payload['body'] ?? $payload['text'] ?? $payload['notification'] ?? ''));
            $combinedText = trim($title.' '.$body);

            if ($this->looksNonInboundNotification($combinedText)) {
                continue;
            }

            $amount = $this->resolveAmount($payload, $combinedText);
            if ($amount <= 0) {
                continue;
            }

            if ($amount === (int) $transaction->sell_price && $exactCandidate === null) {
                $exactCandidate = ['log' => $log, 'amount' => $amount];
            } elseif ($basePriceWithoutCode !== null && $amount === $basePriceWithoutCode && $baseCandidate === null) {
                $baseCandidate = ['log' => $log, 'amount' => $amount];
            }
        }

        if ($exactCandidate !== null) {
            /** @var WebhookLog $log */
            $log = $exactCandidate['log'];
            $amount = (int) $exactCandidate['amount'];
            $logPayload = is_array($log->payload) ? $log->payload : [];
            $logRef = trim((string) ($logPayload['reference'] ?? $logPayload['trx_id'] ?? $log->reference ?? ''));

            $sameAmountActiveCount = Transaction::query()
                ->where('payment_status', Transaction::PAY_UNPAID)
                ->where('sell_price', $transaction->sell_price)
                ->count();

            $canAutoApprove = $transaction->unique_code > 0
                || $log->reference === $transaction->invoice_no
                || ($transaction->payment_status === Transaction::PAY_UNPAID && $sameAmountActiveCount <= 1);

            if ($canAutoApprove) {
                $refToSave = ($logRef !== '' && $logRef !== $transaction->invoice_no)
                    ? $logRef
                    : 'GOPAY-'.$transaction->invoice_no;

                $paid = $this->markPaidAndDispatch($transaction, $refToSave, 'Mutasi GoPay Merchant (Cek Ulang)');

                if ($paid) {
                    $log->update([
                        'reference' => $paid->invoice_no,
                        'notes' => "Matched on claim re-check Rp {$amount}",
                    ]);

                    return [
                        'status' => 'auto_paid',
                        'amount' => $amount,
                        'missing_unique_code' => false,
                        'log_id' => $log->id,
                        'log_time' => $log->created_at?->format('H:i'),
                    ];
                }
            }

            return [
                'status' => 'found_candidate_log',
                'amount' => $amount,
                'missing_unique_code' => false,
                'log_id' => $log->id,
                'log_time' => $log->created_at?->format('H:i'),
            ];
        }

        if ($baseCandidate !== null) {
            /** @var WebhookLog $log */
            $log = $baseCandidate['log'];

            return [
                'status' => 'found_candidate_log',
                'amount' => (int) $baseCandidate['amount'],
                'missing_unique_code' => true,
                'log_id' => $log->id,
                'log_time' => $log->created_at?->format('H:i'),
            ];
        }

        return [
            'status' => 'not_found',
            'amount' => null,
            'missing_unique_code' => false,
            'log_id' => null,
            'log_time' => null,
        ];
    }

    private function markPaidAndDispatch(Transaction $transaction, string $reference, string $sourceLabel): ?Transaction
    {
        $paid = DB::transaction(function () use ($transaction, $reference): ?Transaction {
            $trx = Transaction::query()->lockForUpdate()->find($transaction->id);

            if (! $trx || ! in_array($trx->payment_status, [Transaction::PAY_UNPAID, Transaction::PAY_EXPIRED], true)) {
                return null;
            }

            $trx->update([
                'payment_status' => Transaction::PAY_PAID,
                'paid_at' => now(),
                'tripay_reference' => $trx->tripay_reference ?: $reference,
                'fail_reason' => null,
                'net_profit' => $trx->recalculateProfit(),
            ]);

            return $trx;
        });

        if (! $paid) {
            return null;
        }

        $total = number_format($paid->sell_price, 0, ',', '.');
        $accountLabel = $paid->nickname ? "*{$paid->nickname}*" : '`'.Transaction::formatAccountLabel($paid->game_id, $paid->server_id).'`';

        SendWhatsappJob::dispatch(
            $paid->customer_phone,
            "💳 Pembayaran *{$paid->invoice_no}* (Rp\u{00A0}{$total}) terverifikasi otomatis!\n"
            ."Sedang memproses pengiriman *{$paid->product_name}* ke akun {$accountLabel}..."
        );

        ProcessTokovoucherOrderJob::dispatch($paid->id);

        $this->adminAlert->notify(
            "✅ *AUTO-APPROVE SAAT KLAIM BAYAR*\n"
            ."Sumber: {$sourceLabel}\n"
            ."Invoice: `{$paid->invoice_no}`\n"
            ."Nominal: Rp {$total}\n"
            ."Produk: {$paid->product_name}"
        );

        return $paid;
    }

    private function parseAmountString(string $raw): int
    {
        $clean = trim($raw);
        $clean = (string) preg_replace('/[.,]00$/', '', $clean);
        $digits = (string) preg_replace('/\D/', '', $clean);

        return $digits !== '' ? (int) $digits : 0;
    }
}
