<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\TransactionResource;
use App\Http\Resources\V1\WebhookLogResource;
use App\Models\BotSession;
use App\Models\Transaction;
use App\Models\WebhookLog;
use App\Services\TokovoucherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request, TokovoucherService $tokovoucher): JsonResponse
    {
        $user = $request->user();
        $isOwner = (bool) $user?->isOwner();

        $todayPaid = Transaction::query()
            ->where('payment_status', Transaction::PAY_PAID)
            ->whereDate('paid_at', today());

        $stats = [
            'today_success_count' => (clone $todayPaid)->where('order_status', Transaction::ORDER_SUCCESS)->count(),
            'attention_count' => Transaction::query()
                ->where('payment_status', Transaction::PAY_PAID)
                ->whereIn('order_status', [Transaction::ORDER_FAILED, Transaction::ORDER_PROCESSING])
                ->count(),
            'paused_chats' => BotSession::query()->where('is_bot_paused', true)->count(),
        ];

        if ($isOwner) {
            $monthPaid = Transaction::query()
                ->where('payment_status', Transaction::PAY_PAID)
                ->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()]);

            $stats['today_revenue'] = (int) (clone $todayPaid)->sum('sell_price');
            $stats['today_profit'] = (int) (clone $todayPaid)->where('order_status', Transaction::ORDER_SUCCESS)->sum('net_profit');
            $stats['month_revenue'] = (int) (clone $monthPaid)->where('order_status', Transaction::ORDER_SUCCESS)->sum('sell_price');
            $stats['month_profit'] = (int) (clone $monthPaid)->where('order_status', Transaction::ORDER_SUCCESS)->sum('net_profit');
            $stats['month_success_count'] = (clone $monthPaid)->where('order_status', Transaction::ORDER_SUCCESS)->count();
            $stats['month_label'] = now()->translatedFormat('F Y');
        }

        $balanceInfo = $user?->hasPermission('deposit')
            ? $tokovoucher->getCachedBalance()
            : ['ok' => false, 'balance' => null];

        $recentTransactions = $user?->hasPermission('transactions.view')
            ? Transaction::query()->with('product:id,operator_name')->latest()->limit(10)->get()
            : collect();

        $recentWebhooks = $user?->hasPermission('webhooks')
            ? WebhookLog::query()->latest()->limit(8)->get()
            : collect();

        return response()->json([
            'ok' => true,
            'is_owner' => $isOwner,
            'stats' => $stats,
            'balance' => [
                'ok' => (bool) ($balanceInfo['ok'] ?? false),
                'amount' => $balanceInfo['balance'] ?? null,
            ],
            'recent_transactions' => TransactionResource::collection($recentTransactions),
            'recent_webhooks' => WebhookLogResource::collection($recentWebhooks),
        ]);
    }
}
