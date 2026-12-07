<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BotSession;
use App\Models\ChatLog;
use App\Models\Product;
use App\Models\TokovoucherDeposit;
use App\Models\Transaction;
use App\Models\WebhookLog;
use App\Services\TokovoucherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(TokovoucherService $tokovoucher): View
    {
        $isOwner = (bool) auth()->user()?->isOwner();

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

            $stats['today_revenue'] = (clone $todayPaid)->sum('sell_price');
            $stats['today_profit'] = (clone $todayPaid)->where('order_status', Transaction::ORDER_SUCCESS)->sum('net_profit');
            $stats['month_revenue'] = (clone $monthPaid)->where('order_status', Transaction::ORDER_SUCCESS)->sum('sell_price');
            $stats['month_profit'] = (clone $monthPaid)->where('order_status', Transaction::ORDER_SUCCESS)->sum('net_profit');
            $stats['month_success_count'] = (clone $monthPaid)->where('order_status', Transaction::ORDER_SUCCESS)->count();
        }

        $balanceInfo = auth()->user()?->hasPermission('deposit') ? $tokovoucher->getCachedBalance() : ['ok' => false];
        $recentTransactions = auth()->user()?->hasPermission('transactions.view')
            ? Transaction::query()->latest()->limit(10)->get()
            : collect();
        $recentWebhooks = auth()->user()?->hasPermission('webhooks')
            ? WebhookLog::query()->latest()->limit(8)->get()
            : collect();

        return view('admin.dashboard', compact('stats', 'balanceInfo', 'recentTransactions', 'recentWebhooks', 'isOwner'));
    }

    public function liveState(): JsonResponse
    {
        $trxCount = Transaction::query()->count();
        $trxUpdated = (string) Transaction::query()->max('updated_at');

        $chatCount = ChatLog::query()->count();
        $chatMaxId = (int) ChatLog::query()->max('id');
        $incomingChatMaxId = (int) ChatLog::query()->where('direction', 'IN')->max('id');
        $sessionUpdated = (string) BotSession::query()->max('updated_at');

        $productCount = Product::query()->count();
        $productUpdated = (string) Product::query()->max('updated_at');

        $webhookMaxId = (int) WebhookLog::query()->max('id');

        $depositCount = TokovoucherDeposit::query()->count();
        $depositUpdated = (string) TokovoucherDeposit::query()->max('updated_at');

        $latestTrx = Transaction::query()
            ->latest('updated_at')
            ->first(['invoice_no', 'product_code', 'payment_status', 'order_status']);

        $latestChat = ChatLog::query()
            ->where('direction', 'IN')
            ->latest('id')
            ->first(['phone', 'message']);

        return response()->json([
            'transactions_sig' => "{$trxCount}:{$trxUpdated}",
            'transactions_count' => $trxCount,
            'chats_sig' => "{$chatCount}:{$chatMaxId}:{$sessionUpdated}",
            'incoming_chat_max_id' => $incomingChatMaxId,
            'products_sig' => "{$productCount}:{$productUpdated}",
            'webhooks_sig' => (string) $webhookMaxId,
            'deposits_sig' => "{$depositCount}:{$depositUpdated}",
            'unpaid_count' => Transaction::query()->where('payment_status', Transaction::PAY_UNPAID)->count(),
            'processing_count' => Transaction::query()
                ->where('payment_status', Transaction::PAY_PAID)
                ->where('order_status', Transaction::ORDER_PROCESSING)
                ->count(),
            'failed_count' => Transaction::query()
                ->where('payment_status', Transaction::PAY_PAID)
                ->where('order_status', Transaction::ORDER_FAILED)
                ->count(),
            'paused_chats' => BotSession::query()->where('is_bot_paused', true)->count(),
            'latest_trx' => $latestTrx ? [
                'invoice_no' => $latestTrx->invoice_no,
                'product_code' => $latestTrx->product_code,
                'payment_status' => $latestTrx->payment_status,
                'order_status' => $latestTrx->order_status,
            ] : null,
            'latest_chat' => $latestChat ? [
                'phone' => $latestChat->phone,
                'preview' => Str::limit(trim((string) $latestChat->message) ?: '[Media/Bukti Transfer]', 55),
            ] : null,
        ]);
    }
}
