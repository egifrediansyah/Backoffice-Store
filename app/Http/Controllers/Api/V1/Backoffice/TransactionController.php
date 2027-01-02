<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ProductResource;
use App\Http\Resources\V1\TransactionResource;
use App\Http\Resources\V1\WebhookLogResource;
use App\Jobs\ProcessVipaymentOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\WebhookLog;
use App\Services\TransactionRefundService;
use App\Services\VipaymentStatusSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TransactionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tab = $request->string('tab')->toString() ?: 'all';
        $search = $request->string('search')->trim()->toString();
        $perPage = min(50, max(10, (int) $request->input('per_page', 20)));

        $query = Transaction::query()->with('product:id,operator_name')->latest('id');

        match ($tab) {
            'needs_action' => $query->where('payment_status', Transaction::PAY_PAID)
                ->whereIn('order_status', [Transaction::ORDER_FAILED, Transaction::ORDER_PROCESSING]),
            'unpaid' => $query->where('payment_status', Transaction::PAY_UNPAID),
            'processing' => $query->where('payment_status', Transaction::PAY_PAID)
                ->where('order_status', Transaction::ORDER_PROCESSING),
            'failed' => $query->where('payment_status', Transaction::PAY_PAID)
                ->where('order_status', Transaction::ORDER_FAILED),
            'success' => $query->where('order_status', Transaction::ORDER_SUCCESS),
            'refunded' => $query->where('payment_status', Transaction::PAY_REFUNDED),
            default => null,
        };

        if ($search !== '') {
            $term = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($term): void {
                $q->whereRaw('LOWER(invoice_no) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(customer_phone) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(game_id) LIKE ?', [$term])
                    ->orWhereRaw("LOWER(COALESCE(nickname, '')) LIKE ?", [$term])
                    ->orWhereRaw('LOWER(product_code) LIKE ?', [$term]);
            });
        }

        $transactions = $query->paginate($perPage);

        $tabCounts = [
            'needs_action' => Transaction::query()
                ->where('payment_status', Transaction::PAY_PAID)
                ->whereIn('order_status', [Transaction::ORDER_FAILED, Transaction::ORDER_PROCESSING])
                ->count(),
            'unpaid' => Transaction::query()->where('payment_status', Transaction::PAY_UNPAID)->count(),
            'processing' => Transaction::query()->where('payment_status', Transaction::PAY_PAID)->where('order_status', Transaction::ORDER_PROCESSING)->count(),
            'failed' => Transaction::query()->where('payment_status', Transaction::PAY_PAID)->where('order_status', Transaction::ORDER_FAILED)->count(),
            'success' => Transaction::query()->where('order_status', Transaction::ORDER_SUCCESS)->count(),
            'refunded' => Transaction::query()->where('payment_status', Transaction::PAY_REFUNDED)->count(),
        ];

        return response()->json([
            'ok' => true,
            'tab' => $tab,
            'tab_counts' => $tabCounts,
            'data' => TransactionResource::collection($transactions->getCollection()),
            'meta' => [
                'current_page' => $transactions->currentPage(),
                'last_page' => $transactions->lastPage(),
                'per_page' => $transactions->perPage(),
                'total' => $transactions->total(),
            ],
        ]);
    }

    public function show(Request $request, Transaction $transaction): JsonResponse
    {
        $transaction->load('product:id,operator_name,region');

        $logs = WebhookLog::query()
            ->where(function ($q) use ($transaction): void {
                $q->where('reference', $transaction->invoice_no)
                    ->orWhere('reference', $transaction->effectiveSupplierRefId())
                    ->orWhere('reference', $transaction->tripay_reference);
            })
            ->latest('id')
            ->limit(20)
            ->get();

        $alternatives = collect();
        if ($transaction->payment_status === Transaction::PAY_PAID && $transaction->order_status === Transaction::ORDER_FAILED) {
            $alternatives = Product::active()
                ->where('id', '!=', $transaction->product_id)
                ->when($transaction->product, fn ($q) => $q->forGame($transaction->product->effectiveGameName()))
                ->limit(15)
                ->get();
        }

        return response()->json([
            'ok' => true,
            'data' => new TransactionResource($transaction),
            'logs' => WebhookLogResource::collection($logs),
            'alternatives' => ProductResource::collection($alternatives),
        ] + ($request->user()?->hasPermission('transactions.action') ? [
            'refund_destination' => $transaction->refundDestination(),
            'legacy_refund_destination' => $transaction->refundDestination() === null && $transaction->refundStatusForDisplay() !== null
                ? (object) $transaction->legacyRefundDestinationFields()
                : null,
            'can_send_refund_instructions' => $this->canSendRefundInstructions($transaction),
            'can_confirm_refund' => $transaction->refundDestination() !== null && $transaction->canRequestFullRefund(),
        ] : []))->header('Cache-Control', 'private, no-store');
    }

    public function syncProcessing(VipaymentStatusSyncService $statusSync): JsonResponse
    {
        $summary = $statusSync->syncPendingTransactions(20);

        ActivityLog::record(
            'transaction.sync_processing',
            "Sinkronisasi status {$summary['checked']} transaksi PROCESSING ({$summary['updated']} berubah)",
        );

        return response()->json([
            'ok' => true,
            'message' => "Dicek {$summary['checked']} transaksi: {$summary['success']} sukses, {$summary['failed']} gagal, {$summary['still_pending']} masih proses.",
            'summary' => $summary,
        ]);
    }

    public function confirmPayment(Transaction $transaction): JsonResponse
    {
        $confirmed = DB::transaction(function () use ($transaction): ?Transaction {
            $trx = Transaction::query()->lockForUpdate()->find($transaction->id);

            if (! $trx || $trx->payment_status === Transaction::PAY_PAID) {
                return null;
            }

            $trx->update([
                'payment_status' => Transaction::PAY_PAID,
                'paid_at' => now(),
                'fail_reason' => null,
                'net_profit' => $trx->recalculateProfit(),
            ]);

            return $trx;
        });

        if (! $confirmed) {
            return response()->json([
                'ok' => false,
                'message' => "Transaksi {$transaction->invoice_no} sudah berstatus PAID.",
            ], 422);
        }

        $accountLabel = $confirmed->nickname
            ? "*{$confirmed->nickname}*"
            : '`'.Transaction::formatAccountLabel($confirmed->game_id, $confirmed->server_id).'`';

        SendWhatsappJob::dispatch(
            $confirmed->customer_phone,
            "💳 Pembayaran *{$confirmed->invoice_no}* diterima!\nSedang memproses pengiriman *{$confirmed->product_name}* ke akun {$accountLabel}..."
        );

        ProcessVipaymentOrderJob::dispatch($confirmed->id);

        ActivityLog::record(
            'transaction.confirm_payment',
            "Konfirmasi pembayaran manual untuk {$confirmed->invoice_no}",
            'Transaction',
            $confirmed->invoice_no,
        );

        return response()->json([
            'ok' => true,
            'message' => "Pembayaran {$confirmed->invoice_no} dikonfirmasi & order sedang dikirim ke VIPayment.",
            'data' => new TransactionResource($confirmed->fresh('product:id,operator_name')),
        ]);
    }

    public function checkStatus(Transaction $transaction, VipaymentStatusSyncService $statusSync): JsonResponse
    {
        $result = $statusSync->syncTransaction($transaction);

        ActivityLog::record(
            'transaction.check_status',
            "Cek status manual {$transaction->invoice_no}: {$result['message']}",
            'Transaction',
            $transaction->invoice_no,
        );

        return response()->json([
            'ok' => (bool) ($result['ok'] ?? false),
            'message' => $result['message'] ?? 'Status dicek.',
            'data' => new TransactionResource($transaction->fresh('product:id,operator_name')),
        ]);
    }

    public function retry(Transaction $transaction): JsonResponse
    {
        $error = DB::transaction(function () use ($transaction): ?string {
            $trx = Transaction::query()->lockForUpdate()->find($transaction->id);
            if (! $trx || $trx->payment_status !== Transaction::PAY_PAID || $trx->order_status === Transaction::ORDER_SUCCESS) {
                return 'Hanya transaksi PAID yang belum sukses yang bisa di-retry ke VIPayment.';
            }

            if ($trx->refundDestination() !== null || $trx->hasLegacyRefundRequest()) {
                return 'Pesanan tidak dapat diproses ulang karena pembeli telah meminta refund.';
            }

            $trx->update([
                'order_status' => Transaction::ORDER_PENDING,
                'supplier_ref_id' => $trx->nextSupplierRefId(),
                'supplier_trx_id' => null,
                'fail_reason' => null,
            ]);

            ProcessVipaymentOrderJob::dispatch($trx->id)->afterCommit();

            return null;
        });

        if ($error !== null) {
            return response()->json(['ok' => false, 'message' => $error], 422);
        }

        ActivityLog::record(
            'transaction.retry',
            "Retry order {$transaction->invoice_no} ke VIPayment",
            'Transaction',
            $transaction->invoice_no,
        );

        return response()->json([
            'ok' => true,
            'message' => "Order {$transaction->invoice_no} dikirim ulang ke antrean VIPayment.",
            'data' => new TransactionResource($transaction->fresh('product:id,operator_name')),
        ]);
    }

    public function switchAndRetry(Request $request, Transaction $transaction, VipaymentStatusSyncService $statusSync): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
        ]);

        /** @var Product $newProduct */
        $newProduct = Product::query()->findOrFail($data['product_id']);
        $result = $statusSync->switchTransactionToGlobalAndDispatch($transaction, $newProduct, 'ADMIN');

        if ($result['ok']) {
            ActivityLog::record(
                'transaction.switch_retry',
                "Mengalihkan {$transaction->invoice_no} ke {$newProduct->code} ({$newProduct->name})",
                'Transaction',
                $transaction->invoice_no,
            );
        }

        return response()->json([
            'ok' => (bool) $result['ok'],
            'message' => $result['message'],
            'data' => new TransactionResource($transaction->fresh('product:id,operator_name')),
        ], $result['ok'] ? 200 : 422);
    }

    public function sendRefundInstructions(Transaction $transaction, VipaymentStatusSyncService $statusSync): JsonResponse
    {
        if (! $statusSync->dispatchFailureNotification($transaction, 'ADMIN', legacyRefundOnly: true)) {
            return response()->json(['ok' => false, 'message' => 'Petunjuk hanya tersedia untuk refund penuh dengan catatan lama tanpa tujuan terverifikasi.'], 422);
        }

        return response()->json(['ok' => true, 'message' => 'Petunjuk refund diantrekan ke WhatsApp.']);
    }

    private function canSendRefundInstructions(Transaction $transaction): bool
    {
        return $transaction->refundDestination() === null
            && $transaction->hasLegacyRefundRequest()
            && $transaction->canRequestFullRefund();
    }

    public function markRefunded(Transaction $transaction, TransactionRefundService $refundService): JsonResponse
    {
        $error = $refundService->complete($transaction);
        if ($error !== null) {
            return response()->json(['ok' => false, 'message' => $error], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => "Transaksi {$transaction->invoice_no} ditandai REFUNDED.",
            'data' => new TransactionResource($transaction->fresh('product:id,operator_name')),
        ]);
    }

    public function resendReceipt(Transaction $transaction): JsonResponse
    {
        $sn = $transaction->serial_number ? "\nSN/Ref: `{$transaction->serial_number}`" : '';
        $message = "📄 *UPDATE STATUS {$transaction->invoice_no}*\n"
            ."Item: {$transaction->product_name}\n"
            ."Akun: {$transaction->formattedAccountLabel()}\n"
            ."Pembayaran: *{$transaction->payment_status}*\n"
            ."Pengiriman: *{$transaction->order_status}*{$sn}";

        SendWhatsappJob::dispatch($transaction->customer_phone, $message, null, 'ADMIN');

        return response()->json([
            'ok' => true,
            'message' => "Notifikasi status {$transaction->invoice_no} dikirim ke WA {$transaction->customer_phone}.",
        ]);
    }
}
