<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessTokovoucherOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Models\Transaction;
use App\Models\WebhookLog;
use App\Services\TripayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TripayCallbackController extends Controller
{
    public function handle(Request $request, TripayService $tripay): JsonResponse
    {
        $rawJson = $request->getContent();
        $payload = json_decode($rawJson, true) ?? $request->all();
        $event = $request->header('X-Callback-Event');
        $signature = $request->header('X-Callback-Signature');

        $log = WebhookLog::query()->create([
            'source' => 'tripay',
            'event' => $event,
            'reference' => $payload['merchant_ref'] ?? null,
            'payload' => $payload,
            'http_status' => 200,
        ]);

        if ($event !== 'payment_status') {
            $log->update(['http_status' => 400, 'notes' => 'Invalid callback event']);

            return response()->json(['success' => false, 'message' => 'Invalid callback event'], 400);
        }

        if (! $tripay->verifyCallbackSignature($rawJson, $signature)) {
            $log->update(['http_status' => 403, 'notes' => 'Invalid signature']);

            return response()->json(['success' => false, 'message' => 'Invalid signature'], 403);
        }

        $merchantRef = (string) ($payload['merchant_ref'] ?? '');
        $status = strtoupper((string) ($payload['status'] ?? ''));

        $outcome = DB::transaction(function () use ($merchantRef, $status, $payload) {
            $trx = Transaction::query()->where('invoice_no', $merchantRef)->lockForUpdate()->first();

            if (! $trx) {
                return ['found' => false];
            }

            if ($trx->payment_status === Transaction::PAY_PAID) {
                return ['found' => true, 'already_paid' => true, 'trx' => $trx];
            }

            if ($status === 'PAID') {
                $fee = (int) ($payload['total_fee'] ?? $payload['fee_merchant'] ?? $trx->payment_fee);
                $trx->payment_status = Transaction::PAY_PAID;
                $trx->payment_fee = $fee;
                $trx->net_profit = $trx->recalculateProfit();
                $trx->paid_at = now();
                $trx->tripay_reference = $payload['reference'] ?? $trx->tripay_reference;
                $trx->save();

                return ['found' => true, 'just_paid' => true, 'trx' => $trx];
            }

            if (in_array($status, ['EXPIRED', 'FAILED'], true)) {
                $trx->update(['payment_status' => $status]);

                return ['found' => true, 'expired_or_failed' => $status, 'trx' => $trx];
            }

            return ['found' => true, 'unrecognized' => true];
        });

        if (! $outcome['found']) {
            $log->update(['http_status' => 404, 'notes' => 'Transaction not found']);

            return response()->json(['success' => false, 'message' => 'Transaction not found'], 404);
        }

        if (! empty($outcome['unrecognized'])) {
            $log->update(['http_status' => 400, 'notes' => 'Unrecognized status']);

            return response()->json(['success' => false, 'message' => 'Unrecognized transaction status'], 400);
        }

        /** @var Transaction|null $trx */
        $trx = $outcome['trx'] ?? null;

        if (! empty($outcome['just_paid']) && $trx) {
            $accountLabel = $trx->nickname ? "*{$trx->nickname}*" : '`'.Transaction::formatAccountLabel($trx->game_id, $trx->server_id).'`';
            SendWhatsappJob::dispatch(
                $trx->customer_phone,
                "💳 Pembayaran *{$trx->invoice_no}* diterima!\nSedang memproses pengiriman *{$trx->product_name}* ke akun {$accountLabel}..."
            );

            ProcessTokovoucherOrderJob::dispatch($trx->id);
        } elseif (! empty($outcome['expired_or_failed']) && $trx) {
            SendWhatsappJob::dispatch(
                $trx->customer_phone,
                "⏳ Pembayaran untuk invoice *{$trx->invoice_no}* berstatus *{$outcome['expired_or_failed']}*. Ketik *menu* jika ingin membuat pesanan baru."
            );
        }

        return response()->json(['success' => true]);
    }
}
