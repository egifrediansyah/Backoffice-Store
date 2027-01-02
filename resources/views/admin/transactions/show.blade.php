@extends('layouts.admin')

@section('title', 'Detail '.$transaction->invoice_no)

@section('content')
@php
    $diag = $transaction->diagnosis();
    $refundStatus = $transaction->refundStatusForDisplay();
    $unitSummary = $transaction->unitSummary();
    $diagBannerClass = match ($diag['level']) {
        'danger' => 'bg-rose-50 border-rose-300 text-rose-950',
        'warning' => 'bg-amber-50 border-amber-300 text-amber-950',
        'info' => 'bg-indigo-50 border-indigo-300 text-indigo-950',
        'success' => 'bg-emerald-50 border-emerald-300 text-emerald-950',
        default => 'bg-slate-50 border-slate-300 text-slate-800',
    };
    $diagIcon = match ($diag['level']) {
        'danger' => '🚨',
        'warning' => '⏳',
        'info' => '🔄',
        'success' => '✅',
        default => '⏰',
    };
@endphp

<div class="flex flex-wrap items-center justify-between gap-3 mb-5">
    <div>
        <a href="{{ route('admin.transactions.index') }}" class="text-xs font-semibold text-indigo-600 hover:underline">
            &larr; Kembali ke Tracking Transaksi
        </a>
        <div class="flex flex-wrap items-center gap-2.5 mt-1">
            <h2 class="text-2xl font-bold font-mono text-slate-900">{{ $transaction->invoice_no }}</h2>
            <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $transaction->payment_status === 'PAID' ? 'bg-emerald-100 text-emerald-700' : ($transaction->payment_status === 'REFUNDED' ? 'bg-amber-100 text-amber-800' : 'bg-slate-200 text-slate-700') }}">
                {{ $transaction->payment_status === 'PAID' ? 'Pembayaran diterima' : 'Bayar: '.$transaction->payment_status }}
            </span>
            <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $transaction->order_status === 'SUCCESS' ? 'bg-emerald-100 text-emerald-700' : ($transaction->order_status === 'FAILED' ? 'bg-rose-100 text-rose-700' : 'bg-indigo-100 text-indigo-700') }}">
                {{ $transaction->order_status === 'FAILED' ? 'Top-up gagal' : 'Order: '.$transaction->order_status }}
            </span>
        </div>
        <p class="text-xs text-slate-500 mt-1">
            Dibuat {{ $transaction->created_at->format('d M Y · H:i:s') }} · Pembeli {{ $transaction->customer_phone }}
        </p>
    </div>

    <div class="flex items-center gap-2">
        <a href="{{ route('admin.inbox.index', ['phone' => $transaction->customer_phone]) }}" class="px-3.5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold shadow-sm">
            💬 Buka Chat WA Pembeli
        </a>
    </div>
</div>

{{-- Banner Diagnosis Utama --}}
<div class="rounded-2xl border p-4 mb-5 {{ $diagBannerClass }}">
    <div class="flex items-start gap-3">
        <div class="text-2xl leading-none mt-0.5">{{ $diagIcon }}</div>
        <div class="flex-1 space-y-1.5">
            <div class="font-bold text-base">{{ $diag['title'] }}</div>
            <p class="text-sm leading-relaxed">{{ $diag['detail'] }}</p>
            @if($diag['recommendation'] && ! $refundStatus)
                <div class="text-xs font-semibold pt-1.5 border-t border-current/15">
                    Saran Tindakan: {{ $diag['recommendation'] }}
                </div>
            @endif
            @if($diag['raw_reason'] && $diag['raw_reason'] !== $diag['detail'])
                <dl class="mt-3 rounded-xl border border-current/15 bg-white/80 px-3 py-2.5">
                    <dt class="text-[11px] font-semibold uppercase tracking-wide">{{ $transaction->order_status === 'FAILED' && in_array($transaction->payment_status, ['PAID', 'REFUNDED'], true) ? 'Respons supplier' : 'Keterangan sistem' }}</dt>
                    <dd class="mt-1 break-words text-sm font-medium">{{ $diag['raw_reason'] }}</dd>
                </dl>
            @endif
        </div>
    </div>
</div>

@if($refundStatus)
    <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 mb-5 text-sm text-amber-950">
        <h3 class="text-xs font-semibold uppercase tracking-wide">Pengembalian dana</h3>
        <p class="mt-1.5 font-semibold">{{ $refundStatus }}</p>
        @if(auth()->user()?->hasPermission('transactions.action') && ! $transaction->refundDestination() && ($legacyDestination = $transaction->legacyRefundDestinationFields()))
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
        @if($transaction->payment_status === 'REFUNDED' && $transaction->refunded_at)
            <p class="mt-1 text-xs">Dikonfirmasi: {{ $transaction->refunded_at->format('d M Y H:i:s') }}</p>
        @endif
    </section>
@endif

{{-- Timeline Perjalanan Transaksi --}}
<div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-5 mb-5">
    <h3 class="text-sm font-bold text-slate-800 mb-3">Linimasa Transaksi</h3>
    <div class="grid grid-cols-1 md:grid-cols-4 gap-3 text-xs">
        <div class="p-3 rounded-xl bg-emerald-50 border border-emerald-200">
            <div class="font-bold text-emerald-800">1. Order Dibuat</div>
            <div class="text-slate-700 mt-1">{{ $transaction->created_at->format('d M Y H:i:s') }}</div>
            <div class="text-slate-500 mt-0.5">Ref: <span class="font-mono">{{ $transaction->invoice_no }}</span></div>
        </div>

        <div class="p-3 rounded-xl border {{ $transaction->paid_at ? 'bg-emerald-50 border-emerald-200' : ($transaction->payment_status === 'UNPAID' ? 'bg-amber-50 border-amber-200' : 'bg-slate-50 border-slate-200') }}">
            <div class="font-bold {{ $transaction->paid_at ? 'text-emerald-800' : 'text-slate-700' }}">2. Pembayaran</div>
            @if($transaction->paid_at)
                <div class="text-slate-700 mt-1">Masuk: {{ $transaction->paid_at->format('d M Y H:i:s') }}</div>
            @elseif($transaction->payment_expired_at)
                <div class="text-slate-700 mt-1">Batas: {{ $transaction->payment_expired_at->format('d M Y H:i:s') }}</div>
            @else
                <div class="text-slate-500 mt-1">Belum ada catatan waktu</div>
            @endif
            <div class="text-slate-500 mt-0.5 font-mono truncate">{{ $transaction->tripay_reference ?? '-' }}</div>
        </div>

        <div class="p-3 rounded-xl border {{ $transaction->supplier_trx_id ? 'bg-indigo-50 border-indigo-200' : 'bg-slate-50 border-slate-200' }}">
            <div class="font-bold text-slate-800">3. Proses Supplier</div>
            <div class="text-slate-700 mt-1">Ref: <span class="font-mono">{{ $transaction->effectiveSupplierRefId() }}</span></div>
            <div class="text-slate-500 mt-0.5">TRX: <span class="font-mono">{{ $transaction->supplier_trx_id ?? 'Belum dikirim' }}</span></div>
        </div>

        <div class="p-3 rounded-xl border {{ $transaction->order_status === 'SUCCESS' ? 'bg-emerald-50 border-emerald-200' : ($transaction->order_status === 'FAILED' ? 'bg-rose-50 border-rose-200' : 'bg-slate-50 border-slate-200') }}">
            <div class="font-bold {{ $transaction->order_status === 'SUCCESS' ? 'text-emerald-800' : ($transaction->order_status === 'FAILED' ? 'text-rose-800' : 'text-slate-700') }}">4. Hasil Akhir</div>
            <div class="text-slate-700 mt-1">
                {{ $transaction->completed_at ? $transaction->completed_at->format('d M Y H:i:s') : 'Belum selesai' }}
            </div>
            <div class="text-slate-500 mt-0.5 font-mono break-all">
                {{ $transaction->order_status === 'SUCCESS' && $transaction->serial_number ? 'SN: '.$transaction->serial_number : $transaction->order_status }}
            </div>
        </div>
    </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
    <div class="lg:col-span-2 space-y-5">
        {{-- Informasi Akun & Keuangan --}}
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 text-xs space-y-2">
                <h3 class="text-sm font-bold text-slate-800">Akun Tujuan &amp; Pembeli</h3>
                <div class="flex justify-between py-1 border-b border-slate-100">
                    <span class="text-slate-500">Nickname</span>
                    <span class="font-semibold text-slate-900">{{ $transaction->nickname ?? '-' }}</span>
                </div>
                <div class="flex justify-between py-1 border-b border-slate-100">
                    <span class="text-slate-500">User ID / Server</span>
                    <span class="font-mono font-bold text-slate-900">{{ $transaction->game_id }} ({{ $transaction->server_id }})</span>
                </div>
                <div class="flex justify-between py-1 border-b border-slate-100">
                    <span class="text-slate-500">WhatsApp</span>
                    <span class="font-mono text-slate-800">{{ $transaction->customer_phone }}</span>
                </div>
                <div class="flex justify-between py-1">
                    <span class="text-slate-500">Kode Produk</span>
                    <span class="font-mono text-slate-800">{{ $transaction->product_code }} ({{ $transaction->product?->region ?? 'ID' }})</span>
                </div>
            </div>

            <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 text-xs space-y-2">
                <h3 class="text-sm font-bold text-slate-800">Rincian Nominal</h3>
                <div class="flex justify-between py-1 border-b border-slate-100">
                    <span class="text-slate-500">Item ({{ $transaction->effectiveQuantity() }}x)</span>
                    <span class="font-semibold text-slate-900 text-right">{{ $transaction->product_name }}</span>
                </div>
                <div class="flex justify-between py-1 border-b border-slate-100">
                    <span class="text-slate-500">Total Transfer Pembeli</span>
                    <span class="font-bold text-slate-900">
                        Rp {{ number_format($transaction->sell_price, 0, ',', '.') }}
                        @if($transaction->unique_code > 0)
                            <span class="text-amber-700">(+{{ $transaction->unique_code }})</span>
                        @endif
                    </span>
                </div>
                <div class="flex justify-between py-1 border-b border-slate-100">
                    <span class="text-slate-500">Modal Supplier</span>
                    <span class="text-slate-800">Rp {{ number_format($transaction->cost_price, 0, ',', '.') }}</span>
                </div>
                <div class="flex justify-between py-1">
                    <span class="text-slate-500">Profit Bersih</span>
                    <span class="font-bold {{ $transaction->net_profit >= 0 ? 'text-emerald-600' : 'text-rose-600' }}">
                        Rp {{ number_format($transaction->net_profit, 0, ',', '.') }}
                    </span>
                </div>
            </div>
        </div>

        {{-- Breakdown Multi-Unit (jika ada) --}}
        @if($unitSummary && is_array($transaction->unit_results))
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-sm font-bold text-slate-800">Detail Eksekusi Per Unit ({{ $unitSummary['success'] }}/{{ $unitSummary['total'] }} sukses)</h3>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-xs text-left">
                        <thead class="bg-slate-50 text-slate-500 border-b">
                            <tr>
                                <th class="p-2">Unit</th>
                                <th class="p-2">Ref ID</th>
                                <th class="p-2">TRX ID</th>
                                <th class="p-2">Status</th>
                                <th class="p-2">SN / Pesan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach($transaction->unit_results as $idx => $unit)
                                @php $uStatus = (string) ($unit['status'] ?? 'PENDING'); @endphp
                                <tr>
                                    <td class="p-2 font-semibold">#{{ $unit['unit'] ?? ($idx + 1) }}</td>
                                    <td class="p-2 font-mono">{{ $unit['ref_id'] ?? '-' }}</td>
                                    <td class="p-2 font-mono">{{ $unit['trx_id'] ?? '-' }}</td>
                                    <td class="p-2">
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold {{ $uStatus === 'SUCCESS' ? 'bg-emerald-100 text-emerald-700' : ($uStatus === 'FAILED' ? 'bg-rose-100 text-rose-700' : 'bg-indigo-100 text-indigo-700') }}">
                                            {{ $uStatus }}
                                        </span>
                                    </td>
                                    <td class="p-2 font-mono break-all">{{ $unit['sn'] ?? $unit['message'] ?? '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- Log Webhook Terkait --}}
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4">
            <div class="flex items-center justify-between mb-3">
                <h3 class="text-sm font-bold text-slate-800">Log Webhook &amp; Callback Terkait</h3>
                <a href="{{ route('admin.webhooks.index') }}" class="text-xs text-indigo-600 hover:underline">Semua Webhook &rarr;</a>
            </div>
            @if($webhookLogs->isEmpty())
                <p class="text-xs text-slate-400">Belum ada log webhook yang merujuk ke transaksi ini.</p>
            @else
                <div class="space-y-2">
                    @foreach($webhookLogs as $log)
                        <details class="rounded-xl border border-slate-200 bg-slate-50/70 p-2.5 text-xs">
                            <summary class="cursor-pointer flex flex-wrap items-center justify-between gap-2 select-none">
                                <div class="flex items-center gap-2">
                                    <span class="px-2 py-0.5 rounded bg-slate-800 text-white font-mono text-[10px]">{{ $log->source }}</span>
                                    <span class="font-semibold text-slate-800">{{ $log->event }}</span>
                                    <span class="text-slate-500">{{ $log->notes }}</span>
                                </div>
                                <span class="text-[11px] text-slate-400">{{ $log->created_at->format('d M H:i:s') }}</span>
                            </summary>
                            <pre class="mt-2 p-2 rounded-lg bg-slate-900 text-emerald-300 text-[11px] overflow-x-auto">{{ json_encode($log->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                        </details>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- Riwayat Chat WA Terakhir --}}
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4">
            <div class="flex items-center justify-between mb-3">
                <h3 class="text-sm font-bold text-slate-800">Riwayat Chat WA Terakhir</h3>
                <a href="{{ route('admin.inbox.index', ['phone' => $transaction->customer_phone]) }}" class="text-xs text-indigo-600 hover:underline">Balas di Inbox &rarr;</a>
            </div>
            @if($chatLogs->isEmpty())
                <p class="text-xs text-slate-400">Belum ada riwayat chat untuk nomor ini.</p>
            @else
                <div class="space-y-2 max-h-80 overflow-y-auto pr-1">
                    @foreach($chatLogs as $chat)
                        <div class="flex {{ $chat->direction === 'IN' ? 'justify-start' : 'justify-end' }}">
                            <div class="max-w-[85%] rounded-xl px-3 py-2 text-xs {{ $chat->direction === 'IN' ? 'bg-slate-100 text-slate-800' : 'bg-indigo-600 text-white' }}">
                                <div class="text-[10px] opacity-75 mb-0.5">
                                    {{ $chat->direction === 'IN' ? 'Pembeli' : $chat->sender_type }} · {{ $chat->created_at->format('d M H:i') }}
                                </div>
                                <div class="whitespace-pre-line break-words">{{ $chat->message }}</div>
                                @if($chat->media_url)
                                    @if(str_starts_with($chat->media_url, '/storage/') || preg_match('/\.(jpg|jpeg|png|webp)(\?|$)/i', $chat->media_url))
                                        <a href="{{ $chat->media_url }}" target="_blank" class="block mt-1.5">
                                            <img src="{{ $chat->media_url }}" alt="Bukti transfer" class="max-h-44 rounded-lg border border-black/10 object-contain">
                                        </a>
                                    @else
                                        <a href="{{ $chat->media_url }}" target="_blank" class="underline text-[11px] block mt-1">Lihat Lampiran</a>
                                    @endif
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    {{-- Sidebar Tindakan Operator --}}
    <div>
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sticky top-5 space-y-3">
            <h3 class="text-sm font-bold text-slate-800">Tindakan Operator</h3>
            @if(auth()->user()?->hasPermission('transactions.action') && ($destination = $transaction->refundDestination()))
                <div class="rounded-xl border border-slate-200 p-3 text-xs text-slate-700 space-y-2">
                    <h4 class="font-semibold text-slate-900">Tujuan Refund</h4>
                    <dl class="space-y-1">
                        <div><dt class="inline font-semibold">Bank / E-Wallet:</dt> <dd class="inline break-words">{{ $destination['provider'] }}</dd></div>
                        <div><dt class="inline font-semibold">Nomor Rekening / HP:</dt> <dd class="inline font-mono">{{ $destination['account_number'] }}</dd></div>
                        <div><dt class="inline font-semibold">Nama Pemilik:</dt> <dd class="inline break-words">{{ $destination['account_holder'] }}</dd></div>
                        <div><dt class="inline font-semibold">Nominal:</dt> <dd class="inline">Rp{{ number_format($transaction->sell_price, 0, ',', '.') }}</dd></div>
                    </dl>
                    @if($transaction->canRequestFullRefund())
                        <p>Verifikasi status terakhir di supplier dan nama penerima di aplikasi bank sebelum transfer. Klik Konfirmasi Transfer Refund hanya setelah transfer berhasil.</p>
                    @elseif($transaction->payment_status !== 'REFUNDED')
                        <p>Jangan transfer: transaksi tidak memenuhi syarat refund penuh.</p>
                    @endif
                </div>
            @endif
            @include('admin.transactions._actions', ['trx' => $transaction, 'showDetailLink' => false])
        </div>
    </div>
</div>
@endsection
