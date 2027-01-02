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
            $message = <<<MESSAGE
                💸 *REFUND BERHASIL*
                ━━━━━━━━━━━━━━━━

                Pengembalian dana untuk pesanan kamu telah berhasil diproses.

                📌 *DETAIL REFUND*

                𖹭 Invoice: *{$refund->invoice_no}*
                𖹭 Nominal Refund: *Rp{$total}*
                𖹭 Bank/E-Wallet: *{$destination['provider']}*
                𖹭 Nomor Rekening: *{$maskedNumber}*
                𖹭 Atas Nama: *{$destination['account_holder']}*
                𖹭 Status: *Berhasil* ✅

                Silakan cek saldo atau mutasi rekening tujuan untuk memastikan dana telah diterima.

                🙏 Mohon maaf atas ketidaknyamanannya dan terima kasih telah mempercayai *{$storeName}*.

                Ketik *menu* untuk kembali memilih paket top up favoritmu. 💎
                MESSAGE;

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
