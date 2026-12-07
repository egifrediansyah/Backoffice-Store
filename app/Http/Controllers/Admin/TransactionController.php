<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessTokovoucherOrderJob;
use App\Jobs\SendWhatsappJob;
use App\Models\ActivityLog;
use App\Models\ChatLog;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\WebhookLog;
use App\Services\TokovoucherStatusSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TransactionController extends Controller
{
    public function index(Request $request): View
    {
        $tab = $request->string('tab')->toString();

        $transactions = Transaction::query()
            ->when($tab === 'needs_action', fn ($q) => $q->where('payment_status', Transaction::PAY_PAID)->where('order_status', Transaction::ORDER_FAILED))
            ->when($tab === 'unpaid', fn ($q) => $q->where('payment_status', Transaction::PAY_UNPAID))
            ->when($tab === 'processing', fn ($q) => $q->where('payment_status', Transaction::PAY_PAID)->where('order_status', Transaction::ORDER_PROCESSING))
            ->when($tab === 'success', fn ($q) => $q->where('order_status', Transaction::ORDER_SUCCESS))
            ->when($tab === 'refunded', fn ($q) => $q->where('payment_status', Transaction::PAY_REFUNDED))
            ->when($request->filled('search'), function ($query) use ($request) {
                $term = '%'.mb_strtolower($request->string('search')->trim()->toString()).'%';
                $query->where(function ($q) use ($term) {
                    $q->whereRaw('LOWER(invoice_no) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(customer_phone) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(game_id) LIKE ?', [$term])
                        ->orWhereRaw("LOWER(COALESCE(nickname, '')) LIKE ?", [$term])
                        ->orWhereRaw("LOWER(COALESCE(supplier_trx_id, '')) LIKE ?", [$term])
                        ->orWhereRaw("LOWER(COALESCE(supplier_ref_id, '')) LIKE ?", [$term])
                        ->orWhereRaw("LOWER(COALESCE(fail_reason, '')) LIKE ?", [$term]);
                });
            })
            ->when($request->filled('payment_status'), fn ($q) => $q->where('payment_status', $request->string('payment_status')))
            ->when($request->filled('order_status'), fn ($q) => $q->where('order_status', $request->string('order_status')))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $tabCounts = [
            'all' => Transaction::query()->count(),
            'needs_action' => Transaction::query()->where('payment_status', Transaction::PAY_PAID)->where('order_status', Transaction::ORDER_FAILED)->count(),
            'unpaid' => Transaction::query()->where('payment_status', Transaction::PAY_UNPAID)->count(),
            'processing' => Transaction::query()->where('payment_status', Transaction::PAY_PAID)->where('order_status', Transaction::ORDER_PROCESSING)->count(),
            'success' => Transaction::query()->where('order_status', Transaction::ORDER_SUCCESS)->count(),
            'refunded' => Transaction::query()->where('payment_status', Transaction::PAY_REFUNDED)->count(),
        ];

        $globalProducts = Product::active()
            ->where('region', Product::REGION_GLOBAL)
            ->reorder('cost_price', 'asc')
            ->get();

        $regularDiamondProducts = Product::active()
            ->where('region', Product::REGION_ID)
            ->where('category', 'diamond')
            ->reorder('cost_price', 'asc')
            ->get();

        $todaySuccessCount = Transaction::query()
            ->where('order_status', Transaction::ORDER_SUCCESS)
            ->whereDate('completed_at', today())
            ->count();

        return view('admin.transactions.index', compact(
            'transactions',
            'tab',
            'tabCounts',
            'todaySuccessCount',
            'globalProducts',
            'regularDiamondProducts',
        ));
    }

    public function show(Transaction $transaction): View
    {
        $transaction->load('product');

        $references = array_values(array_unique(array_filter([
            $transaction->invoice_no,
            $transaction->supplier_ref_id,
            $transaction->supplier_trx_id,
            $transaction->tripay_reference,
        ])));

        $webhookLogs = WebhookLog::query()
            ->where(function ($q) use ($references, $transaction): void {
                if ($references !== []) {
                    $q->whereIn('reference', $references);
                }

                $q->orWhere('notes', 'like', "%{$transaction->invoice_no}%");
            })
            ->latest('id')
            ->limit(25)
            ->get();

        $chatLogs = ChatLog::query()
            ->where('phone', $transaction->customer_phone)
            ->latest('id')
            ->limit(15)
            ->get()
            ->reverse()
            ->values();

        $globalProducts = Product::active()
            ->where('region', Product::REGION_GLOBAL)
            ->reorder('cost_price', 'asc')
            ->get();

        $regularDiamondProducts = Product::active()
            ->where('region', Product::REGION_ID)
            ->where('category', 'diamond')
            ->reorder('cost_price', 'asc')
            ->get();

        return view('admin.transactions.show', compact(
            'transaction',
            'webhookLogs',
            'chatLogs',
            'globalProducts',
            'regularDiamondProducts',
        ));
    }

    public function confirmPayment(Transaction $transaction): RedirectResponse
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
            return back()->with('error', "Transaksi {$transaction->invoice_no} sudah berstatus PAID.");
        }

        $accountLabel = $confirmed->nickname
            ? "*{$confirmed->nickname}*"
            : '`'.Transaction::formatAccountLabel($confirmed->game_id, $confirmed->server_id).'`';

        SendWhatsappJob::dispatch(
            $confirmed->customer_phone,
            "💳 Pembayaran *{$confirmed->invoice_no}* diterima!\nSedang memproses pengiriman *{$confirmed->product_name}* ke akun {$accountLabel}..."
        );

        ProcessTokovoucherOrderJob::dispatch($confirmed->id);

        ActivityLog::record(
            'transaction.confirm_payment',
            "Konfirmasi pembayaran manual untuk {$confirmed->invoice_no} (Rp ".number_format($confirmed->sell_price, 0, ',', '.').')',
            'Transaction',
            $confirmed->invoice_no,
            ['amount' => $confirmed->sell_price, 'phone' => $confirmed->customer_phone],
        );

        return back()->with('success', "Pembayaran {$confirmed->invoice_no} dikonfirmasi & order dikirim ke TokoVoucher.");
    }

    public function retry(Transaction $transaction): RedirectResponse
    {
        if ($transaction->payment_status !== Transaction::PAY_PAID) {
            return back()->with('error', 'Hanya transaksi yang sudah PAID yang bisa di-retry ke TokoVoucher.');
        }

        if ($transaction->order_status === Transaction::ORDER_SUCCESS) {
            return back()->with('error', 'Transaksi sudah berstatus SUCCESS.');
        }

        if ($transaction->order_status === Transaction::ORDER_FAILED) {
            $transaction->update([
                'supplier_ref_id' => $transaction->nextSupplierRefId(),
                'supplier_trx_id' => null,
                'fail_reason' => null,
            ]);
        }

        ProcessTokovoucherOrderJob::dispatch($transaction->id);

        ActivityLog::record(
            'transaction.retry',
            "Retry order {$transaction->invoice_no} ke TokoVoucher",
            'Transaction',
            $transaction->invoice_no,
        );

        return back()->with('success', "Order {$transaction->invoice_no} dikirim ulang ke antrean TokoVoucher.");
    }

    public function switchAndRetry(Request $request, Transaction $transaction, TokovoucherStatusSyncService $statusSync): RedirectResponse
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
                ['new_product_id' => $newProduct->id, 'new_product_code' => $newProduct->code],
            );
        }

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function markRefunded(Transaction $transaction): RedirectResponse
    {
        $refunded = DB::transaction(function () use ($transaction): ?Transaction {
            $trx = Transaction::query()->lockForUpdate()->find($transaction->id);

            if (! $trx || $trx->payment_status !== Transaction::PAY_PAID || $trx->order_status === Transaction::ORDER_SUCCESS) {
                return null;
            }

            $trx->update([
                'payment_status' => Transaction::PAY_REFUNDED,
                'net_profit' => 0,
                'fail_reason' => 'Refund ke pembeli',
            ]);

            return $trx;
        });

        if (! $refunded) {
            return back()->with('error', 'Hanya transaksi PAID yang belum sukses yang bisa ditandai REFUNDED.');
        }

        $total = number_format($refunded->sell_price, 0, ',', '.');
        SendWhatsappJob::dispatch(
            $refunded->customer_phone,
            "💸 *REFUND DIPROSES ({$refunded->invoice_no})*\n"
            ."━━━━━━━━━━━━━━━━\n"
            ."Dana sebesar *Rp\u{00A0}{$total}* telah kami proses refund karena kendala topup pada akun tersebut.\n"
            .'Silakan cek mutasi kamu ya. Terima kasih sudah menghubungi *'.config('app.name', 'MYSTRÉ Store').'*.',
            null,
            'ADMIN',
        );

        ActivityLog::record(
            'transaction.refund',
            "Menandai refund untuk {$refunded->invoice_no} (Rp {$total})",
            'Transaction',
            $refunded->invoice_no,
            ['amount' => $refunded->sell_price],
        );

        return back()->with('success', "Transaksi {$refunded->invoice_no} ditandai REFUNDED & notifikasi dikirim ke pembeli.");
    }

    public function sendFailureOptions(Transaction $transaction, TokovoucherStatusSyncService $statusSync): RedirectResponse
    {
        if ($transaction->payment_status !== Transaction::PAY_PAID || $transaction->order_status !== Transaction::ORDER_FAILED) {
            return back()->with('error', 'Opsi gagal hanya tersedia untuk transaksi PAID yang berstatus FAILED.');
        }

        $statusSync->dispatchFailureNotification($transaction, 'ADMIN');

        return back()->with('success', "Pesan opsi Global / Refund untuk {$transaction->invoice_no} dikirim ke WA {$transaction->customer_phone}.");
    }

    public function resendReceipt(Transaction $transaction): RedirectResponse
    {
        $sn = $transaction->serial_number ? "\nSN/Ref: `{$transaction->serial_number}`" : '';
        $message = "📄 *UPDATE STATUS {$transaction->invoice_no}*\n"
            ."Item: {$transaction->product_name}\n"
            ."Akun: {$transaction->formattedAccountLabel()}\n"
            ."Pembayaran: *{$transaction->payment_status}*\n"
            ."Pengiriman: *{$transaction->order_status}*{$sn}";

        SendWhatsappJob::dispatch($transaction->customer_phone, $message, null, 'ADMIN');

        return back()->with('success', "Notifikasi status {$transaction->invoice_no} dikirim ke WA {$transaction->customer_phone}.");
    }

    public function checkStatus(Transaction $transaction, TokovoucherStatusSyncService $statusSync): RedirectResponse
    {
        $result = $statusSync->syncTransaction($transaction);

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function syncProcessing(TokovoucherStatusSyncService $statusSync): RedirectResponse
    {
        $summary = $statusSync->syncPendingTransactions();

        if ($summary['checked'] === 0) {
            return back()->with('success', 'Tidak ada order berstatus PROCESSING untuk dicek.');
        }

        return back()->with(
            'success',
            sprintf(
                'Cek status selesai (%d dicek): %d sukses, %d gagal, %d masih pending, %d error.',
                $summary['checked'],
                $summary['success'],
                $summary['failed'],
                $summary['pending'],
                $summary['errors'],
            ),
        );
    }
}
