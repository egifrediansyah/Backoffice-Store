<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessTokovoucherOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Models\Transaction;
use App\Models\WebhookLog;
use App\Services\AdminAlertService;
use App\Services\PaymentVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class QrisMutationWebhookController extends Controller
{
    public function handle(
        Request $request,
        AdminAlertService $adminAlert,
        PaymentVerificationService $paymentVerification,
    ): JsonResponse {
        $decoded = json_decode($request->getContent(), true);
        $payload = is_array($decoded) && $decoded !== [] ? $decoded : $request->all();

        $expectedSecret = (string) config('services.payment.mutation_secret', '');
        $providedSecret = (string) ($request->header('X-Webhook-Secret')
            ?? $request->query('secret', '')
            ?: ($payload['secret'] ?? ''));

        $source = trim((string) ($payload['source'] ?? $payload['app'] ?? 'qris_mutation')) ?: 'qris_mutation';
        $reference = trim((string) ($payload['reference'] ?? $payload['trx_id'] ?? ''));

        $log = WebhookLog::query()->create([
            'source' => $source,
            'event' => 'payment_notification',
            'reference' => $reference !== '' ? $reference : null,
            'payload' => $payload,
            'http_status' => 200,
        ]);

        if ($expectedSecret !== '' && ! hash_equals($expectedSecret, $providedSecret)) {
            $log->update(['http_status' => 403, 'notes' => 'Unauthorized mutation webhook']);

            return response()->json(['ok' => false, 'message' => 'Unauthorized webhook'], 403);
        }

        $title = trim((string) ($payload['title'] ?? ''));
        $body = trim((string) ($payload['message'] ?? $payload['body'] ?? $payload['text'] ?? $payload['notification'] ?? ''));
        $combinedText = trim($title.' '.$body);

        if ($paymentVerification->looksNonInboundNotification($combinedText)) {
            $log->update(['notes' => 'Ignored non-inbound notification']);

            return response()->json(['ok' => true, 'ignored' => true, 'reason' => 'non_inbound']);
        }

        $amount = $paymentVerification->resolveAmount($payload, $combinedText);

        if ($amount <= 0) {
            $log->update(['notes' => 'No valid amount detected']);

            return response()->json(['ok' => true, 'ignored' => true, 'reason' => 'no_amount']);
        }

        if ($reference !== '' && Transaction::query()->where('tripay_reference', $reference)->where('payment_status', Transaction::PAY_PAID)->exists()) {
            $log->update(['notes' => 'Duplicate mutation reference']);

            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        $outcome = DB::transaction(function () use ($amount, $reference): array {
            $matches = Transaction::query()
                ->where('payment_status', Transaction::PAY_UNPAID)
                ->where('sell_price', $amount)
                ->where(function ($q): void {
                    $q->whereNull('payment_expired_at')->orWhere('payment_expired_at', '>', now());
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($matches->count() === 1) {
                /** @var Transaction $trx */
                $trx = $matches->first();
                $trx->payment_status = Transaction::PAY_PAID;
                $trx->paid_at = now();
                $trx->tripay_reference = $reference !== '' ? $reference : 'GOPAY-'.$trx->invoice_no;
                $trx->fail_reason = null;
                $trx->net_profit = $trx->recalculateProfit();
                $trx->save();

                return ['status' => 'matched', 'trx' => $trx];
            }

            if ($matches->count() > 1) {
                return ['status' => 'ambiguous', 'count' => $matches->count()];
            }

            $missingUniqueCodeMatches = Transaction::query()
                ->where('payment_status', Transaction::PAY_UNPAID)
                ->where('unique_code', '>', 0)
                ->whereRaw('(sell_price - unique_code) = ?', [$amount])
                ->where(function ($q): void {
                    $q->whereNull('payment_expired_at')->orWhere('payment_expired_at', '>', now());
                })
                ->orderBy('id')
                ->get();

            if ($missingUniqueCodeMatches->isNotEmpty()) {
                return ['status' => 'missing_unique_code', 'matches' => $missingUniqueCodeMatches];
            }

            $recentExpired = Transaction::query()
                ->where('payment_status', Transaction::PAY_EXPIRED)
                ->where('unique_code', '>', 0)
                ->where('sell_price', $amount)
                ->where('updated_at', '>=', now()->subMinutes(30))
                ->latest('id')
                ->first();

            if ($recentExpired) {
                return ['status' => 'expired_match', 'trx' => $recentExpired];
            }

            return ['status' => 'unmatched'];
        });

        if ($outcome['status'] === 'matched') {
            /** @var Transaction $trx */
            $trx = $outcome['trx'];
            $total = number_format($trx->sell_price, 0, ',', '.');
            $accountLabel = $trx->nickname ? "*{$trx->nickname}*" : '`'.Transaction::formatAccountLabel($trx->game_id, $trx->server_id).'`';

            $log->update([
                'reference' => $trx->invoice_no,
                'notes' => "Matched & auto-approved Rp {$amount}",
            ]);

            SendWhatsappJob::dispatch(
                $trx->customer_phone,
                "💳 Pembayaran *{$trx->invoice_no}* (Rp\u{00A0}{$total}) diterima otomatis!\n"
                ."Sedang memproses pengiriman *{$trx->product_name}* ke akun {$accountLabel}..."
            );

            ProcessTokovoucherOrderJob::dispatch($trx->id);

            $adminAlert->notify(
                "✅ *AUTO-APPROVE QRIS MERCHANT*\n"
                ."Invoice: `{$trx->invoice_no}`\n"
                ."Nominal: Rp {$total}\n"
                ."Produk: {$trx->product_name}"
            );

            return response()->json([
                'ok' => true,
                'matched' => true,
                'invoice_no' => $trx->invoice_no,
                'amount' => $amount,
            ]);
        }

        if ($outcome['status'] === 'ambiguous') {
            $log->update(['notes' => "Ambiguous amount Rp {$amount} ({$outcome['count']} active invoices)"]);

            $adminAlert->notify(
                "⚠️ *MUTASI QRIS AMBIGU*\n"
                .'Nominal masuk: Rp '.number_format($amount, 0, ',', '.')."\n"
                ."Ada {$outcome['count']} invoice UNPAID dengan nominal sama. Cek dashboard Transaksi."
            );

            return response()->json([
                'ok' => true,
                'matched' => false,
                'ambiguous' => true,
                'amount' => $amount,
            ]);
        }

        if ($outcome['status'] === 'missing_unique_code') {
            $matches = $outcome['matches'];
            /** @var Transaction $candidate */
            $candidate = $matches->first();
            $invoiceList = $matches->pluck('invoice_no')->implode(', ');

            $log->update([
                'reference' => $matches->count() === 1 ? $candidate->invoice_no : null,
                'notes' => "Amount Rp {$amount} matched base price without unique code ({$invoiceList})",
            ]);

            $adminAlert->notify(
                "⚠️ *TRANSFER TANPA KODE UNIK TERDETEKSI*\n"
                .'Mutasi masuk: *Rp '.number_format($amount, 0, ',', '.')."*\n"
                ."Kemungkinan milik invoice: `{$invoiceList}`\n"
                .($matches->count() === 1
                    ? 'Seharusnya: Rp '.number_format($candidate->sell_price, 0, ',', '.')." (+unik {$candidate->unique_code})\nWA Pembeli: {$candidate->customer_phone}\n"
                    : '')
                .'Cek mutasi di GoPay Merchant lalu klik *Konfirmasi Bayar* di panel Transaksi jika valid.'
            );

            return response()->json([
                'ok' => true,
                'matched' => false,
                'possible_missing_unique_code' => $matches->count() === 1 ? $candidate->invoice_no : $invoiceList,
                'amount' => $amount,
            ]);
        }

        if ($outcome['status'] === 'expired_match') {
            /** @var Transaction $expiredTrx */
            $expiredTrx = $outcome['trx'];
            $log->update([
                'reference' => $expiredTrx->invoice_no,
                'notes' => "Amount Rp {$amount} matched recently EXPIRED invoice {$expiredTrx->invoice_no}",
            ]);

            $adminAlert->notify(
                "⏳ *PEMBAYARAN MASUK UNTUK INVOICE EXPIRED*\n"
                ."Invoice: `{$expiredTrx->invoice_no}`\n"
                .'Nominal: Rp '.number_format($amount, 0, ',', '.')."\n"
                ."WA Pembeli: {$expiredTrx->customer_phone}\n"
                .'Cek panel Transaksi & klik Konfirmasi Bayar jika valid.'
            );

            return response()->json([
                'ok' => true,
                'matched' => false,
                'expired_match' => $expiredTrx->invoice_no,
                'amount' => $amount,
            ]);
        }

        $log->update(['notes' => "No matching active UNPAID invoice for Rp {$amount}"]);

        return response()->json([
            'ok' => true,
            'matched' => false,
            'amount' => $amount,
        ]);
    }
}
