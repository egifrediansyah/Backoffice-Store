<?php

namespace App\Console\Commands;

use App\Services\TokovoucherStatusSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tokovoucher:sync-order-status {--limit=30 : Maksimal transaksi PROCESSING yang dicek per run}')]
#[Description('Cek status order PAID yang masih PROCESSING ke API TokoVoucher')]
class SyncTokovoucherOrderStatusCommand extends Command
{
    public function handle(TokovoucherStatusSyncService $syncService): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $summary = $syncService->syncPendingTransactions($limit);

        $this->info(sprintf(
            'Checked: %d | Success: %d | Failed: %d | Pending: %d | Errors: %d',
            $summary['checked'],
            $summary['success'],
            $summary['failed'],
            $summary['pending'],
            $summary['errors'],
        ));

        return self::SUCCESS;
    }
}
