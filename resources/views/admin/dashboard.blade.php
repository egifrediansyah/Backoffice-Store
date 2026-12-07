@extends('layouts.admin')

@section('title', 'Dashboard')

@section('content')
<div class="flex flex-wrap justify-between items-center gap-4 mb-6">
    <div>
        <h2 class="text-2xl font-bold text-slate-900">Dashboard Ringkas</h2>
        <p class="text-xs text-slate-500 mt-1">Ringkasan operasional toko hari ini dan status layanan otomatis.</p>
    </div>
    @if(auth()->user()?->hasPermission('deposit'))
        <div class="flex items-center gap-2">
            @if(!empty($balanceInfo['ok']))
                <div class="px-4 py-2 rounded-xl bg-emerald-50 border border-emerald-200 text-sm">
                    <span class="text-slate-500">Saldo TokoVoucher:</span>
                    <span class="font-bold text-emerald-700">Rp {{ number_format($balanceInfo['balance'], 0, ',', '.') }}</span>
                </div>
            @endif
            <a href="{{ route('admin.deposit.index') }}" class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold">
                + Topup Saldo
            </a>
        </div>
    @endif
</div>

<div class="grid grid-cols-1 {{ $isOwner ? 'md:grid-cols-5' : 'md:grid-cols-3' }} gap-4 mb-8">
    @if($isOwner)
        <div class="bg-white p-4 rounded-2xl shadow-sm border border-slate-200">
            <div class="text-xs text-slate-500">Omset Hari Ini</div>
            <div class="text-xl font-bold text-slate-900 mt-1">Rp {{ number_format($stats['today_revenue'] ?? 0, 0, ',', '.') }}</div>
        </div>
        <div class="bg-white p-4 rounded-2xl shadow-sm border border-slate-200">
            <div class="text-xs text-slate-500">Profit Bersih Hari Ini</div>
            <div class="text-xl font-bold text-emerald-600 mt-1">Rp {{ number_format($stats['today_profit'] ?? 0, 0, ',', '.') }}</div>
        </div>
    @endif
    <a href="{{ route('admin.transactions.index', ['tab' => 'success']) }}" class="block bg-white p-4 rounded-2xl shadow-sm border border-slate-200 hover:border-indigo-300 transition">
        <div class="text-xs text-slate-500">Order Sukses Hari Ini</div>
        <div class="text-xl font-bold text-slate-900 mt-1">{{ $stats['today_success_count'] }}</div>
    </a>
    <a href="{{ route('admin.transactions.index', ['tab' => 'needs_action']) }}" class="block p-4 rounded-2xl shadow-sm border transition {{ $stats['attention_count'] > 0 ? 'bg-rose-50 border-rose-200 hover:border-rose-400' : 'bg-white border-slate-200 hover:border-indigo-300' }}">
        <div class="text-xs {{ $stats['attention_count'] > 0 ? 'text-rose-700 font-semibold' : 'text-slate-500' }}">Perlu Tindakan Operator</div>
        <div class="text-xl font-bold text-rose-600 mt-1">{{ $stats['attention_count'] }}</div>
    </a>
    <a href="{{ route('admin.inbox.index') }}" class="block p-4 rounded-2xl shadow-sm border transition {{ $stats['paused_chats'] > 0 ? 'bg-amber-50 border-amber-200 hover:border-amber-400' : 'bg-white border-slate-200 hover:border-indigo-300' }}">
        <div class="text-xs {{ $stats['paused_chats'] > 0 ? 'text-amber-800 font-semibold' : 'text-slate-500' }}">Chat Mode CS Manual</div>
        <div class="text-xl font-bold text-amber-600 mt-1">{{ $stats['paused_chats'] }}</div>
    </a>
</div>

@if($isOwner)
    <div class="bg-gradient-to-r from-slate-900 to-indigo-950 text-white rounded-2xl p-5 mb-8 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <div class="text-xs font-semibold text-indigo-300 uppercase tracking-wider">Akumulasi Bulan Ini ({{ now()->translatedFormat('F Y') }})</div>
                <div class="flex flex-wrap items-baseline gap-6 mt-2">
                    <div>
                        <div class="text-[11px] text-slate-300">Omzet Sukses</div>
                        <div class="text-2xl font-bold">Rp {{ number_format($stats['month_revenue'] ?? 0, 0, ',', '.') }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] text-slate-300">Profit Bersih</div>
                        <div class="text-2xl font-bold text-emerald-400">Rp {{ number_format($stats['month_profit'] ?? 0, 0, ',', '.') }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] text-slate-300">Order Sukses</div>
                        <div class="text-2xl font-bold text-indigo-200">{{ number_format($stats['month_success_count'] ?? 0, 0, ',', '.') }}</div>
                    </div>
                </div>
            </div>
            <a href="{{ route('admin.reports.index') }}" class="px-4 py-2 rounded-xl bg-white/10 hover:bg-white/20 text-white text-xs font-semibold border border-white/20 transition">
                📈 Lihat Rekap Bulanan Lengkap →
            </a>
        </div>
    </div>
@endif

@php
    $canViewTransactions = auth()->user()?->hasPermission('transactions.view');
    $canViewWebhooks = auth()->user()?->hasPermission('webhooks');
@endphp

@if($canViewTransactions || $canViewWebhooks)
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    @if($canViewTransactions)
    <div class="{{ $canViewWebhooks ? 'lg:col-span-2' : 'lg:col-span-3' }} bg-white rounded-2xl shadow-sm border border-slate-200 p-5">
        <div class="flex justify-between items-center mb-4">
            <h3 class="font-semibold text-slate-900">Transaksi Terbaru</h3>
            <a href="{{ route('admin.transactions.index') }}" class="text-xs text-indigo-600 hover:underline font-medium">Lihat semua →</a>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="text-xs text-slate-500 border-b">
                    <tr>
                        <th class="py-2">Invoice</th>
                        <th class="py-2">Pembeli / Akun</th>
                        <th class="py-2">Item &amp; Nominal</th>
                        <th class="py-2">Bayar</th>
                        <th class="py-2">Order</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    @forelse($recentTransactions as $trx)
                        @php
                            $payBadge = $trx->payment_status === 'PAID' ? 'bg-emerald-100 text-emerald-700' : ($trx->payment_status === 'REFUNDED' ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700');
                            $orderBadge = $trx->order_status === 'SUCCESS' ? 'bg-emerald-100 text-emerald-700' : ($trx->order_status === 'FAILED' ? 'bg-rose-100 text-rose-700' : 'bg-amber-100 text-amber-700');
                        @endphp
                        <tr class="hover:bg-slate-50">
                            <td class="py-2.5 font-mono text-xs">
                                <a href="{{ route('admin.transactions.index', ['search' => $trx->invoice_no]) }}" class="text-indigo-600 hover:underline font-semibold">{{ $trx->invoice_no }}</a>
                            </td>
                            <td class="py-2.5">
                                <div class="font-medium text-slate-800">{{ $trx->formattedAccountLabel() }}</div>
                                <div class="text-xs text-slate-400">{{ $trx->customer_phone }}</div>
                            </td>
                            <td class="py-2.5">{{ $trx->product_code }} · <span class="font-semibold">Rp {{ number_format($trx->sell_price, 0, ',', '.') }}</span></td>
                            <td class="py-2.5"><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $payBadge }}">{{ $trx->payment_status }}</span></td>
                            <td class="py-2.5"><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $orderBadge }}">{{ $trx->order_status }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-8 text-center text-slate-400">Belum ada transaksi.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @endif

    @if($canViewWebhooks)
    <div class="{{ $canViewTransactions ? '' : 'lg:col-span-3' }} bg-white rounded-2xl shadow-sm border border-slate-200 p-5">
        <div class="flex justify-between items-center mb-4">
            <h3 class="font-semibold text-slate-900">Webhook Terbaru</h3>
            <a href="{{ route('admin.webhooks.index') }}" class="text-xs text-indigo-600 hover:underline font-medium">Detail →</a>
        </div>
        <div class="space-y-3 text-xs">
            @forelse($recentWebhooks as $wh)
                <div class="border-b border-slate-100 pb-2">
                    <div class="flex justify-between font-semibold">
                        <span class="uppercase text-indigo-600">{{ $wh->source }}</span>
                        <span class="text-slate-400">{{ $wh->created_at->format('H:i:s') }}</span>
                    </div>
                    <div class="text-slate-600 mt-0.5">{{ $wh->event }} · {{ $wh->reference ?? '-' }} (HTTP {{ $wh->http_status }})</div>
                </div>
            @empty
                <div class="text-slate-400 py-4 text-center">Belum ada log webhook.</div>
            @endforelse
        </div>
    </div>
    @endif
</div>
@endif
@endsection
