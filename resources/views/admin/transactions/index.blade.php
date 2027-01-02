@extends('layouts.admin')

@section('title', 'Transaksi')

@section('content')
<div class="flex flex-wrap justify-between items-start gap-4 mb-5">
    <div>
        <h2 class="text-2xl font-bold text-slate-900">Tracking Transaksi</h2>
        <p class="text-xs text-slate-500 mt-0.5">Pantau progres order, alasan kendala supplier, mutasi QRIS, dan tindak lanjut operator di satu tempat.</p>
        @if(config('services.payment.driver') === 'manual_qris')
            <div class="flex flex-wrap items-center gap-2 text-xs text-slate-600 mt-2">
                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 font-medium">
                    GoPay Merchant QRIS
                </span>
                <span>
                    Kode Unik:
                    <strong class="{{ config('services.payment.manual_unique_code') ? 'text-emerald-700' : 'text-slate-500' }}">
                        {{ config('services.payment.manual_unique_code') ? 'AKTIF (+1 s.d. '.config('services.payment.manual_unique_code_max', 299).')' : 'Nonaktif' }}
                    </strong>
                </span>
                <span>·</span>
                <a href="{{ asset(config('services.payment.manual_qr_path')) }}" target="_blank" class="text-indigo-600 hover:underline font-medium">Lihat Gambar QR</a>
            </div>
        @endif
    </div>
    <div class="flex flex-wrap items-center gap-2">
        @if(auth()->user()?->hasPermission('transactions.action'))
            <form method="POST" action="{{ route('admin.transactions.sync-processing') }}">
                @csrf
                <button class="px-3.5 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-semibold shadow-sm">
                    🔄 Cek Semua Order Processing
                </button>
            </form>
        @endif
    </div>
</div>

{{-- Ringkasan Cepat Operator --}}
<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
    <a href="{{ route('admin.transactions.index', ['tab' => 'needs_action']) }}"
       class="rounded-2xl p-3.5 border transition shadow-sm {{ $tabCounts['needs_action'] > 0 ? 'bg-rose-50 border-rose-300 hover:bg-rose-100/70' : 'bg-white border-slate-200 hover:bg-slate-50' }}">
        <div class="text-[11px] font-semibold {{ $tabCounts['needs_action'] > 0 ? 'text-rose-700' : 'text-slate-500' }}">Perlu Tindakan Segera</div>
        <div class="flex items-baseline justify-between mt-1">
            <span class="text-2xl font-bold {{ $tabCounts['needs_action'] > 0 ? 'text-rose-700' : 'text-slate-800' }}">{{ $tabCounts['needs_action'] }}</span>
            <span class="text-[11px] {{ $tabCounts['needs_action'] > 0 ? 'text-rose-600 font-medium' : 'text-slate-400' }}">PAID tapi Gagal</span>
        </div>
    </a>
    <a href="{{ route('admin.transactions.index', ['tab' => 'processing']) }}"
       class="rounded-2xl p-3.5 bg-white border border-slate-200 hover:bg-slate-50 transition shadow-sm">
        <div class="text-[11px] font-semibold text-indigo-700">Sedang Diproses Supplier</div>
        <div class="flex items-baseline justify-between mt-1">
            <span class="text-2xl font-bold text-slate-900">{{ $tabCounts['processing'] }}</span>
            <span class="text-[11px] text-slate-400">Menunggu VIPayment</span>
        </div>
    </a>
    <a href="{{ route('admin.transactions.index', ['tab' => 'unpaid']) }}"
       class="rounded-2xl p-3.5 bg-white border border-slate-200 hover:bg-slate-50 transition shadow-sm">
        <div class="text-[11px] font-semibold text-amber-700">Menunggu Transfer QRIS</div>
        <div class="flex items-baseline justify-between mt-1">
            <span class="text-2xl font-bold text-slate-900">{{ $tabCounts['unpaid'] }}</span>
            <span class="text-[11px] text-slate-400">Status UNPAID</span>
        </div>
    </a>
    <a href="{{ route('admin.transactions.index', ['tab' => 'success']) }}"
       class="rounded-2xl p-3.5 bg-white border border-slate-200 hover:bg-slate-50 transition shadow-sm">
        <div class="text-[11px] font-semibold text-emerald-700">Sukses Hari Ini</div>
        <div class="flex items-baseline justify-between mt-1">
            <span class="text-2xl font-bold text-slate-900">{{ $todaySuccessCount }}</span>
            <span class="text-[11px] text-slate-400">Total {{ $tabCounts['success'] }} sukses</span>
        </div>
    </a>
</div>

@if(config('services.payment.driver') === 'manual_qris')
    <details class="mb-4 bg-amber-50/70 rounded-xl border border-amber-200 px-4 py-2.5 text-xs text-slate-700">
        <summary class="cursor-pointer font-semibold text-amber-900 select-none flex items-center justify-between">
            <span>⚡ Info &amp; Panduan Auto-Approve GoPay Merchant (MacroDroid)</span>
            <span class="text-[11px] font-normal text-amber-700">Klik untuk buka/tutup</span>
        </summary>
        <div class="mt-3 space-y-2 border-t border-amber-200 pt-3">
            <p>Pembayaran QRIS GoPay Merchant otomatis berubah <strong>PAID</strong> saat notifikasi GoPay Merchant masuk di HP Android dan dikirim MacroDroid ke endpoint ini:</p>
            <div class="font-mono bg-white border border-amber-200 px-2.5 py-1.5 rounded select-all text-slate-800">
                {{ url('/api/webhooks/qris-mutation') }}
            </div>
            @if(filled(config('services.payment.mutation_secret')))
                <div>Header: <code class="bg-white px-1.5 py-0.5 rounded border">X-Webhook-Secret: {{ config('services.payment.mutation_secret') }}</code></div>
            @endif
            <div>Body JSON: <code class="bg-slate-900 text-emerald-300 px-2 py-0.5 rounded">{"title":"[not_title]","message":"[notification]","source":"gopay_merchant"}</code></div>
            <p class="text-[11px] text-slate-600">
                <strong>Aturan Keamanan:</strong> Jangan pernah menekan <em>Konfirmasi Bayar</em> manual hanya dari screenshot WA pembeli—selalu cek mutasi uang masuk di aplikasi GoPay Merchant.
                <a href="{{ route('admin.webhooks.index', ['source' => 'gopay_merchant']) }}" class="underline text-indigo-600 ml-1">Lihat Log GoPay Merchant</a>
            </p>
        </div>
    </details>
@endif

@php
    $tabs = [
        '' => ['label' => 'Semua', 'count' => $tabCounts['all'], 'badge' => 'bg-slate-200 text-slate-700'],
        'needs_action' => ['label' => 'Perlu Tindakan', 'count' => $tabCounts['needs_action'], 'badge' => $tabCounts['needs_action'] > 0 ? 'bg-rose-600 text-white' : 'bg-slate-200 text-slate-600'],
        'unpaid' => ['label' => 'Menunggu Bayar', 'count' => $tabCounts['unpaid'], 'badge' => $tabCounts['unpaid'] > 0 ? 'bg-amber-500 text-white' : 'bg-slate-200 text-slate-600'],
        'processing' => ['label' => 'Sedang Proses', 'count' => $tabCounts['processing'], 'badge' => $tabCounts['processing'] > 0 ? 'bg-indigo-600 text-white' : 'bg-slate-200 text-slate-600'],
        'success' => ['label' => 'Sukses', 'count' => $tabCounts['success'], 'badge' => 'bg-emerald-100 text-emerald-700'],
        'refunded' => ['label' => 'Refund', 'count' => $tabCounts['refunded'], 'badge' => 'bg-amber-100 text-amber-800'],
    ];
@endphp

<div class="flex flex-wrap items-center justify-between gap-3 mb-4">
    <div class="flex flex-wrap gap-1.5">
        @foreach($tabs as $key => $meta)
            @php
                $isActiveTab = ($tab ?? '') === $key && ! request('payment_status') && ! request('order_status');
            @endphp
            <a href="{{ route('admin.transactions.index', array_filter(['tab' => $key, 'search' => request('search')])) }}"
               class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl text-xs font-semibold transition {{ $isActiveTab ? 'bg-slate-900 text-white shadow-sm' : 'bg-white text-slate-600 hover:bg-slate-50 border border-slate-200' }}">
                <span>{{ $meta['label'] }}</span>
                <span class="px-1.5 py-0.5 rounded-full text-[10px] {{ $meta['badge'] }}">{{ $meta['count'] }}</span>
            </a>
        @endforeach
    </div>

    <form method="GET" class="flex flex-wrap gap-2 text-xs">
        <input type="text" name="search" value="{{ request('search') }}" placeholder="Cari invoice, WA, ID, nick, kendala..." class="border border-slate-200 rounded-xl px-3 py-1.5 bg-white w-60 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <select name="payment_status" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white">
            <option value="">Semua Payment</option>
            @foreach(['UNPAID', 'PAID', 'REFUNDED', 'EXPIRED', 'FAILED'] as $st)
                <option value="{{ $st }}" @selected(request('payment_status') === $st)>{{ $st }}</option>
            @endforeach
        </select>
        <select name="order_status" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white">
            <option value="">Semua Order</option>
            @foreach(['PENDING', 'PROCESSING', 'SUCCESS', 'FAILED'] as $st)
                <option value="{{ $st }}" @selected(request('order_status') === $st)>{{ $st }}</option>
            @endforeach
        </select>
        <button class="px-3.5 py-1.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold">Cari</button>
        @if(request()->hasAny(['search', 'payment_status', 'order_status', 'tab']))
            <a href="{{ route('admin.transactions.index') }}" class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium">Reset</a>
        @endif
    </form>
</div>

<div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-x-auto">
    <table class="w-full text-sm text-left">
        <thead class="bg-slate-50 text-xs text-slate-500 border-b border-slate-200">
            <tr>
                <th class="p-3.5">Invoice &amp; Progres</th>
                <th class="p-3.5">Pembeli &amp; Akun MLBB</th>
                <th class="p-3.5">Produk &amp; Nominal</th>
                <th class="p-3.5 min-w-[290px]">Status &amp; Alasan Kendala</th>
                <th class="p-3.5 min-w-[260px]">Tindakan Operator</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @forelse($transactions as $trx)
                @php
                    $diag = $trx->diagnosis();
                    $refundStatus = $trx->refundStatusForDisplay();
                    $unitSummary = $trx->unitSummary();
                    $needsAction = $trx->payment_status === 'PAID' && $trx->order_status === 'FAILED';

                    $payBadge = match ($trx->payment_status) {
                        'PAID' => 'bg-emerald-100 text-emerald-700',
                        'REFUNDED' => 'bg-amber-100 text-amber-800',
                        'EXPIRED' => 'bg-slate-200 text-slate-600',
                        'FAILED' => 'bg-rose-100 text-rose-700',
                        default => 'bg-amber-50 text-amber-700 border border-amber-200',
                    };
                    $orderBadge = match ($trx->order_status) {
                        'SUCCESS' => 'bg-emerald-100 text-emerald-700',
                        'FAILED' => 'bg-rose-100 text-rose-700',
                        'PROCESSING' => 'bg-indigo-100 text-indigo-700',
                        default => 'bg-slate-100 text-slate-700',
                    };
                    $diagCardClass = match ($diag['level']) {
                        'danger' => 'bg-rose-50 border-rose-200 text-rose-900',
                        'warning' => 'bg-amber-50 border-amber-200 text-amber-900',
                        'info' => 'bg-indigo-50 border-indigo-200 text-indigo-900',
                        'success' => 'bg-emerald-50 border-emerald-200 text-emerald-900',
                        default => 'bg-slate-50 border-slate-200 text-slate-700',
                    };
                    $diagIcon = match ($diag['level']) {
                        'danger' => '🚨',
                        'warning' => '⏳',
                        'info' => '🔄',
                        'success' => '✅',
                        default => '⏰',
                    };
                @endphp
                <tr class="{{ $needsAction ? 'bg-rose-50/35' : 'hover:bg-slate-50/70' }} align-top">
                    <td class="p-3.5 space-y-2">
                        <div>
                            <a href="{{ route('admin.transactions.show', $trx) }}" class="font-mono text-xs font-bold text-indigo-700 hover:underline">
                                {{ $trx->invoice_no }}
                            </a>
                            <div class="text-[11px] text-slate-400 mt-0.5">{{ $trx->created_at->format('d M Y · H:i') }}</div>
                            @if($trx->payment_status === 'UNPAID' && $trx->payment_expired_at)
                                <div class="text-[11px] mt-0.5 {{ $trx->payment_expired_at->isPast() ? 'text-rose-600 font-medium' : 'text-amber-700' }}">
                                    Batas bayar: {{ $trx->payment_expired_at->format('H:i') }}
                                </div>
                            @elseif($trx->paid_at)
                                <div class="text-[11px] text-emerald-700 mt-0.5">Bayar masuk: {{ $trx->paid_at->format('H:i') }}</div>
                            @endif
                        </div>

                        {{-- Mini 3-Step Lifecycle Indicator --}}
                        <div class="flex items-center gap-1 text-[10px] font-medium">
                            <span class="px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-700">1. Order</span>
                            <span class="text-slate-300">→</span>
                            <span class="px-1.5 py-0.5 rounded {{ in_array($trx->payment_status, ['PAID', 'REFUNDED'], true) ? 'bg-emerald-100 text-emerald-700' : ($trx->payment_status === 'UNPAID' ? 'bg-amber-100 text-amber-800' : 'bg-slate-200 text-slate-600') }}">
                                2. Bayar
                            </span>
                            <span class="text-slate-300">→</span>
                            <span class="px-1.5 py-0.5 rounded {{ $trx->order_status === 'SUCCESS' ? 'bg-emerald-100 text-emerald-700' : ($trx->order_status === 'FAILED' ? 'bg-rose-100 text-rose-700' : ($trx->order_status === 'PROCESSING' ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-500')) }}">
                                3. Topup
                            </span>
                        </div>
                    </td>

                    <td class="p-3.5">
                        <div class="font-semibold text-slate-900">{{ $trx->nickname ?? '-' }}</div>
                        <div class="text-xs font-mono text-slate-600 mt-0.5">{{ $trx->game_id }} ({{ $trx->server_id }})</div>
                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs text-slate-500">
                            <span>{{ $trx->customer_phone }}</span>
                            <a href="{{ route('admin.inbox.index', ['phone' => $trx->customer_phone]) }}" class="px-1.5 py-0.5 rounded bg-indigo-50 text-indigo-700 hover:bg-indigo-100 text-[11px] font-semibold">Chat WA</a>
                        </div>
                    </td>

                    <td class="p-3.5">
                        <div class="font-medium text-slate-900">
                            {{ $trx->product_name }}
                            @if($trx->effectiveQuantity() > 1)
                                <span class="ml-1 px-1.5 py-0.5 rounded bg-slate-900 text-white text-[10px] font-bold">x{{ $trx->effectiveQuantity() }}</span>
                            @endif
                        </div>
                        <div class="text-xs mt-1">
                            <span class="font-bold text-slate-800">Rp {{ number_format($trx->sell_price, 0, ',', '.') }}</span>
                            @if($trx->unique_code > 0)
                                <span class="ml-1 px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-semibold">+unik {{ $trx->unique_code }}</span>
                            @endif
                        </div>
                        <div class="text-[11px] text-slate-500 mt-0.5">
                            Modal: Rp {{ number_format($trx->cost_price, 0, ',', '.') }} ·
                            <span class="{{ $trx->net_profit >= 0 ? 'text-emerald-600' : 'text-rose-600' }} font-semibold">
                                Profit: Rp {{ number_format($trx->net_profit, 0, ',', '.') }}
                            </span>
                        </div>
                        @if($unitSummary)
                            <div class="mt-1.5 text-[11px] font-medium text-slate-600">
                                Unit: <span class="text-emerald-700">{{ $unitSummary['success'] }}/{{ $unitSummary['total'] }} sukses</span>
                                @if($unitSummary['failed'] > 0)
                                    · <span class="text-rose-700 font-semibold">{{ $unitSummary['failed'] }} gagal</span>
                                @endif
                            </div>
                        @endif
                    </td>

                    <td class="p-3.5 space-y-2">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $payBadge }}">{{ $trx->payment_status === 'PAID' ? 'Pembayaran diterima' : 'Bayar: '.$trx->payment_status }}</span>
                            <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $orderBadge }}">{{ $trx->order_status === 'FAILED' ? 'Top-up gagal' : 'Order: '.$trx->order_status }}</span>
                        </div>

                        {{-- Kartu Alasan & Diagnosis --}}
                        <div class="rounded-xl border p-2.5 text-xs space-y-1 {{ $diagCardClass }}">
                            <div class="font-bold flex items-center gap-1.5">
                                <span>{{ $diagIcon }}</span>
                                <span>{{ $diag['title'] }}</span>
                            </div>
                            <div class="text-[11px] leading-relaxed opacity-90">{{ $diag['detail'] }}</div>
                            @if($diag['recommendation'] && ! $refundStatus)
                                <div class="text-[11px] font-medium pt-0.5 border-t border-current/10">
                                    Saran: {{ $diag['recommendation'] }}
                                </div>
                            @endif
                            @if($diag['raw_reason'] && $diag['raw_reason'] !== $diag['detail'])
                                <dl class="rounded-lg border border-current/15 bg-white/70 px-2 py-1.5">
                                    <dt class="text-[10px] font-semibold">{{ $trx->order_status === 'FAILED' && in_array($trx->payment_status, ['PAID', 'REFUNDED'], true) ? 'Respons supplier' : 'Keterangan sistem' }}</dt>
                                    <dd class="mt-0.5 break-words text-xs font-medium">{{ $diag['raw_reason'] }}</dd>
                                </dl>
                            @endif
                        </div>

                        @if($refundStatus)
                            <dl class="rounded-xl border border-amber-200 bg-amber-50 px-2.5 py-2 text-amber-950">
                                <dt class="text-[10px] font-semibold uppercase tracking-wide">Pengembalian dana</dt>
                                <dd class="mt-1 text-xs font-medium">{{ $refundStatus }}</dd>
                            </dl>
                            @if(auth()->user()?->hasPermission('transactions.action') && ($legacyDestination = $trx->legacyRefundDestinationFields()))
                                <dl class="mt-2 rounded-lg border border-amber-200 bg-white/80 p-2.5 text-xs text-slate-800">
                                    <dt class="font-semibold">Tujuan refund (catatan pembeli)</dt>
                                    <dd class="mt-1.5">
                                        <dl class="space-y-1">
                                            @foreach($legacyDestination as $label => $value)
                                                <div>
                                                    <dt class="inline font-medium text-slate-600">{{ $label }}:</dt>
                                                    <dd class="inline break-words font-semibold">{{ $value }}</dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    </dd>
                                </dl>
                            @endif
                        @endif

                        @if($trx->supplier_trx_id || ($trx->order_status === 'SUCCESS' && $trx->serial_number))
                            <div class="text-[11px] text-slate-500 space-y-0.5">
                                @if($trx->supplier_trx_id)
                                    <div class="font-mono">TRX Supplier: {{ $trx->supplier_trx_id }}</div>
                                @endif
                                @if($trx->order_status === 'SUCCESS' && $trx->serial_number)
                                    <div class="text-emerald-700 font-mono break-all">SN: {{ $trx->serial_number }}</div>
                                @endif
                            </div>
                        @endif
                    </td>

                    <td class="p-3.5">
                        @include('admin.transactions._actions', ['trx' => $trx, 'showDetailLink' => true])
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="p-8 text-center text-slate-400">Belum ada transaksi yang sesuai filter.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="mt-4">{{ $transactions->links() }}</div>
@endsection
