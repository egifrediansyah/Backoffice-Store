<?php

namespace App\Console\Commands;

use App\Jobs\SendWhatsappJob;
use App\Models\Transaction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('transactions:expire-unpaid {--limit=50 : Maksimal transaksi UNPAID yang diperiksa}')]
#[Description('Tandai transaksi UNPAID yang melewati payment_expired_at menjadi EXPIRED')]
class ExpireUnpaidTransactionsCommand extends Command
{
    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $expiredCount = 0;

        $transactions = Transaction::query()
            ->where('payment_status', Transaction::PAY_UNPAID)
            ->whereNotNull('payment_expired_at')
            ->where('payment_expired_at', '<', now())
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($transactions as $trx) {
            $updated = Transaction::query()
                ->where('id', $trx->id)
                ->where('payment_status', Transaction::PAY_UNPAID)
                ->update([
                    'payment_status' => Transaction::PAY_EXPIRED,
                    'fail_reason' => 'Batas waktu pembayaran habis',
                ]);

            if ($updated === 0) {
                continue;
            }

            $expiredCount++;

            SendWhatsappJob::dispatch(
                $trx->customer_phone,
                "⏳ Batas pembayaran untuk invoice *{$trx->invoice_no}* sudah habis (*EXPIRED*). Ketik *menu* jika ingin membuat pesanan baru."
            );
        }

        $this->info("Expired transactions: {$expiredCount}");

        return self::SUCCESS;
    }
}
