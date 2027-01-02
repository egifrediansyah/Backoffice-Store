<?php

namespace App\Services;

use App\Jobs\SendWhatsappJob;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

class TransactionRefundService
{
    public function complete(Transaction $transaction): ?string
    {
        return DB::transaction(function () use ($transaction): ?string {
            $refund = Transaction::query()->lockForUpdate()->find($transaction->id);

            if (! $refund || ! $refund->canRequestFullRefund()) {
                return 'Refund penuh hanya tersedia untuk transaksi PAID yang seluruh unitnya gagal.';
            }

            $destination = $refund->refundDestination();
            if ($destination === null) {
                return 'Pembeli harus mengirim nama bank/e-wallet, nomor tujuan, dan nama pemilik sebelum refund dapat diselesaikan.';
            }

            $refund->update([
                'payment_status' => Transaction::PAY_REFUNDED,
                'refunded_at' => now(),
                'net_profit' => 0,
            ]);

            $total = number_format($refund->sell_price, 0, ',', '.');
            $accountNumber = $destination['account_number'];
            $maskedNumber = strlen($accountNumber) >= 6
                ? str_repeat('•', strlen($accountNumber) - 4).substr($accountNumber, -4)
                : '••••';
            $storeName = AppSetting::getValue('store_name', (string) config('app.name', 'MYSTRÉ Store'));
            $separator = '━━━━━━━━━━━━━━━━━━';
            $message = implode("\n", [
                '💸 *REFUND BERHASIL*',
                $separator,
                '',
                '📋 *Detail Refund*',
                "Invoice : {$refund->invoice_no}",
                "Nominal : *Rp{$total}*",
                "Bank / E-Wallet : {$destination['provider']}",
                "Nomor Tujuan : {$maskedNumber}",
                "Nama Penerima : {$destination['account_holder']}",
                'Status : Berhasil ✅',
                '',
                $separator,
                'Dana telah dikembalikan sepenuhnya karena kendala pada proses top up.',
                '',
                'Silakan cek saldo atau mutasi rekening kamu.',
                '',
                "Mohon maaf atas kendalanya dan terima kasih telah mempercayai {$storeName}. 🙏",
                '',
                "*{$storeName}* — _Your Gaming Partner_",
            ]);

            ActivityLog::record(
                'transaction.refund',
                "Menandai refund untuk {$refund->invoice_no} (Rp {$total})",
                'Transaction',
                $refund->invoice_no,
                ['amount' => $refund->sell_price],
            );

            SendWhatsappJob::dispatch($refund->customer_phone, $message, null, 'ADMIN')->afterCommit();

            return null;
        });
    }
}
