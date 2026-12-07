<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WebhookLog;
use App\Services\TokovoucherService;
use App\Services\TokovoucherStatusSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TokovoucherCallbackController extends Controller
{
    public function handle(
        Request $request,
        TokovoucherService $tokovoucher,
        TokovoucherStatusSyncService $statusSync,
    ): JsonResponse {
        $payload = $request->all();
        $refId = (string) ($payload['ref_id'] ?? '');
        $trxId = (string) ($payload['trx_id'] ?? '');
        $status = strtolower((string) ($payload['status'] ?? ''));
        $sn = (string) ($payload['sn'] ?? '');
        $price = (int) ($payload['price'] ?? 0);

        $log = WebhookLog::query()->create([
            'source' => 'tokovoucher',
            'event' => $status ?: 'callback',
            'reference' => $refId ?: ($trxId ?: null),
            'payload' => $payload,
            'http_status' => 200,
        ]);

        if (! $tokovoucher->verifyCallbackSignature($refId, $request->header('X-TokoVoucher-Authorization'))) {
            $log->update(['http_status' => 403, 'notes' => 'Invalid signature']);

            return response()->json(['status' => false, 'message' => 'Invalid signature'], 403);
        }

        $result = $statusSync->applySupplierStatus(
            refId: $refId,
            trxId: $trxId,
            rawStatus: $status,
            sn: $sn,
            price: $price,
            failMessage: $payload['message'] ?? null,
        );

        if (! $result['found']) {
            $log->update(['http_status' => 404, 'notes' => 'Transaction not found']);

            return response()->json(['status' => false, 'message' => 'Transaction not found'], 404);
        }

        return response()->json(['status' => true]);
    }
}
