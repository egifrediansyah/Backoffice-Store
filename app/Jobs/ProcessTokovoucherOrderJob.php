<?php

namespace App\Jobs;

use App\Models\Transaction;
use App\Services\TokovoucherService;
use App\Services\TokovoucherStatusSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ProcessTokovoucherOrderJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public int $transactionId) {}

    public function handle(TokovoucherService $tokovoucher, TokovoucherStatusSyncService $statusSync): void
    {
        $transaction = DB::transaction(function () {
            $trx = Transaction::query()->with('product')->lockForUpdate()->find($this->transactionId);

            if (! $trx || $trx->payment_status !== Transaction::PAY_PAID) {
                return null;
            }

            if (! in_array($trx->order_status, [Transaction::ORDER_PENDING, Transaction::ORDER_FAILED], true)) {
                return null;
            }

            $trx->update(['order_status' => Transaction::ORDER_PROCESSING, 'fail_reason' => null]);

            return $trx;
        });

        if (! $transaction) {
            return;
        }

        $qty = $transaction->effectiveQuantity();

        if ($qty <= 1) {
            $this->processSingleUnit($transaction, $tokovoucher, $statusSync);

            return;
        }

        $this->processMultipleUnits($transaction, $qty, $tokovoucher, $statusSync);
    }

    private function processSingleUnit(
        Transaction $transaction,
        TokovoucherService $tokovoucher,
        TokovoucherStatusSyncService $statusSync,
    ): void {
        $result = $tokovoucher->createOrder($transaction);

        if (! $result['ok']) {
            $transaction->update([
                'order_status' => Transaction::ORDER_FAILED,
                'fail_reason' => $result['message'] ?? 'Provider order error',
            ]);

            $statusSync->dispatchFailureNotification($transaction);

            return;
        }

        $status = ($result['status'] ?? 'PROCESSING') === 'SUCCESS'
            ? Transaction::ORDER_SUCCESS
            : Transaction::ORDER_PROCESSING;

        $transaction->cost_price = ($result['price'] ?? 0) ?: $transaction->cost_price;
        $transaction->supplier_trx_id = $result['trx_id'] ?? $transaction->supplier_trx_id;
        $transaction->serial_number = $result['sn'] ?? $transaction->serial_number;
        $transaction->order_status = $status;
        $transaction->net_profit = $transaction->recalculateProfit();

        if (! empty($result['pending']) && ! empty($result['message'])) {
            $transaction->fail_reason = $result['message'];
        }

        if ($status === Transaction::ORDER_SUCCESS) {
            $transaction->completed_at = now();
        }

        $transaction->save();

        if ($status === Transaction::ORDER_SUCCESS) {
            $statusSync->dispatchSuccessNotification($transaction);
        } elseif ($status === Transaction::ORDER_PROCESSING && config('queue.default') !== 'sync') {
            SyncTokovoucherOrderStatusJob::dispatch($transaction->id, 1)
                ->delay(now()->addSeconds(15));
        }
    }

    private function processMultipleUnits(
        Transaction $transaction,
        int $qty,
        TokovoucherService $tokovoucher,
        TokovoucherStatusSyncService $statusSync,
    ): void {
        $unitResults = is_array($transaction->unit_results) ? $transaction->unit_results : [];
        $unitFallbackCost = (int) intdiv($transaction->cost_price, $qty);

        for ($i = 1; $i <= $qty; $i++) {
            $key = (string) $i;
            if (($unitResults[$key]['status'] ?? null) === Transaction::ORDER_SUCCESS) {
                continue;
            }

            $refId = $transaction->unitSupplierRefId($i);
            $result = $tokovoucher->createOrderForRef($transaction, $refId);

            if (! $result['ok']) {
                $unitResults[$key] = [
                    'ref_id' => $refId,
                    'status' => Transaction::ORDER_FAILED,
                    'trx_id' => $result['trx_id'] ?? null,
                    'sn' => null,
                    'price' => 0,
                    'message' => $result['message'] ?? 'Provider order error',
                ];

                continue;
            }

            $unitStatus = ($result['status'] ?? 'PROCESSING') === 'SUCCESS'
                ? Transaction::ORDER_SUCCESS
                : Transaction::ORDER_PROCESSING;

            $unitResults[$key] = [
                'ref_id' => $refId,
                'status' => $unitStatus,
                'trx_id' => $result['trx_id'] ?? null,
                'sn' => $result['sn'] ?? null,
                'price' => (int) (($result['price'] ?? 0) ?: $unitFallbackCost),
                'message' => $result['message'] ?? null,
            ];
        }

        $summary = $statusSync->summarizeUnitResults($unitResults, $qty, $transaction->cost_price);

        $transaction->unit_results = $unitResults;
        $transaction->supplier_trx_id = $summary['trx_id'] ?? $transaction->supplier_trx_id;
        $transaction->serial_number = $summary['sn'] ?? $transaction->serial_number;
        $transaction->cost_price = $summary['cost_price'];
        $transaction->net_profit = $transaction->recalculateProfit();
        $transaction->order_status = $summary['order_status'];
        $transaction->fail_reason = $summary['fail_reason'];

        if ($summary['order_status'] === Transaction::ORDER_SUCCESS) {
            $transaction->completed_at = now();
        }

        $transaction->save();

        if ($summary['order_status'] === Transaction::ORDER_SUCCESS) {
            $statusSync->dispatchSuccessNotification($transaction);
        } elseif ($summary['order_status'] === Transaction::ORDER_FAILED) {
            $statusSync->dispatchFailureNotification($transaction);
        } elseif ($summary['order_status'] === Transaction::ORDER_PROCESSING && config('queue.default') !== 'sync') {
            SyncTokovoucherOrderStatusJob::dispatch($transaction->id, 1)
                ->delay(now()->addSeconds(15));
        }
    }
}
