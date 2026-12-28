<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WebhookLog;
use App\Services\VipaymentService;
use App\Services\VipaymentStatusSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VipaymentCallbackController extends Controller
{
    public function handle(
        Request $request,
        VipaymentService $vipayment,
        VipaymentStatusSyncService $statusSync,
    ): JsonResponse {
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload) || $payload === []) {
            $payload = $request->all();
        }

        $items = $this->extractCallbackItems($payload);
        $firstItem = $items[0] ?? [];
        $firstTrxId = trim((string) ($firstItem['trxid'] ?? ''));
        $firstStatus = strtolower(trim((string) ($firstItem['status'] ?? '')));

        $log = WebhookLog::query()->create([
            'source' => 'vipayment',
            'event' => $firstStatus !== '' ? $firstStatus : 'callback',
            'reference' => $firstTrxId !== '' ? $firstTrxId : null,
            'payload' => $payload,
            'http_status' => 200,
        ]);

        if (! $vipayment->verifyCallbackSignature($request->header('X-Client-Signature'), $request->ip())) {
            $log->update(['http_status' => 403, 'notes' => 'Invalid signature or unauthorized IP']);

            return response()->json(['result' => false, 'message' => 'Invalid signature'], 403);
        }

        if ($items === []) {
            $log->update(['http_status' => 400, 'notes' => 'Missing transaction data']);

            return response()->json(['result' => false, 'message' => 'Missing transaction data'], 400);
        }

        $anyFound = false;

        foreach ($items as $item) {
            $trxId = trim((string) ($item['trxid'] ?? ''));
            $status = strtolower(trim((string) ($item['status'] ?? '')));
            $note = (string) ($item['note'] ?? '');
            $price = (int) ($item['price'] ?? 0);

            if ($trxId === '') {
                continue;
            }

            $result = $statusSync->applySupplierStatus(
                trxId: $trxId,
                rawStatus: $status,
                note: $note,
                price: $price,
                failMessage: $payload['message'] ?? null,
            );

            if ($result['found']) {
                $anyFound = true;
            }
        }

        if (! $anyFound) {
            $log->update(['http_status' => 404, 'notes' => 'Transaction not found']);

            return response()->json(['result' => false, 'message' => 'Transaction not found'], 404);
        }

        return response()->json(['result' => true, 'status' => true]);
    }

    /**
     * Normalize VIPayment webhook payload (supports game-feature `data: {...}` and prepaid `data: [{...}]`).
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    private function extractCallbackItems(array $payload): array
    {
        $data = $payload['data'] ?? null;

        if (is_array($data)) {
            if (array_key_exists('trxid', $data)) {
                return [$data];
            }

            return array_values(array_filter($data, fn (mixed $row): bool => is_array($row)));
        }

        if (array_key_exists('trxid', $payload)) {
            return [$payload];
        }

        return [];
    }
}
