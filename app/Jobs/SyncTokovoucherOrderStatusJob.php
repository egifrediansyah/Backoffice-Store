<?php

namespace App\Jobs;

use App\Models\Transaction;
use App\Services\TokovoucherStatusSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncTokovoucherOrderStatusJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /**
     * Backoff delays (in seconds) between automatic order status polls.
     *
     * @var array<int, int>
     */
    private const POLL_DELAYS_SECONDS = [15, 30, 60, 120, 300];

    public function __construct(
        public int $transactionId,
        public int $attempt = 1,
    ) {}

    public function handle(TokovoucherStatusSyncService $statusSync): void
    {
        $transaction = Transaction::query()->find($this->transactionId);

        if (! $transaction || $transaction->payment_status !== Transaction::PAY_PAID) {
            return;
        }

        if ($transaction->order_status !== Transaction::ORDER_PROCESSING) {
            return;
        }

        $result = $statusSync->syncTransaction($transaction);

        if ($result['status'] === Transaction::ORDER_PROCESSING && config('queue.default') !== 'sync') {
            $nextDelay = self::POLL_DELAYS_SECONDS[$this->attempt] ?? null;

            if ($nextDelay !== null) {
                self::dispatch($this->transactionId, $this->attempt + 1)
                    ->delay(now()->addSeconds($nextDelay));
            }
        }
    }
}
