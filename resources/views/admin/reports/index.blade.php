@extends('layouts.admin')

@section('title', 'Akumulasi & Laporan Bulanan')

@section('content')
<div class="flex flex-wrap justify-between items-start gap-4 mb-6">
    <div>
        <h2 class="text-2xl font-bold text-slate-900">Akumulasi Transaksi &amp; Pendapatan Bulanan</h2>
        <p class="text-xs text-slate-500 mt-1">Rekap omzet, modal supplier, net profit, dan performa per game/produk tiap bulan.</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        <form method="GET" class="flex items-center gap-2 text-xs">
            <select name="year" onchange="this.form.submit()" class="border border-slate-200 rounded-xl px-3 py-2 bg-white font-semibold">
                @foreach($availableYears as $yr)
                    <option value="{{ $yr }}" @selected($selectedYear === $yr)>Tahun {{ $yr }}</option>
                @endforeach
            </select>
        </form>
        <a href="{{ route('admin.reports.export', ['year' => $selectedYear]) }}" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold shadow-sm">
            ⬇️ Export CSV ({{ $selectedYear }})
        </a>
    </div>
</div>

{{-- Kartu Ringkasan Tahunan & All-Time --}}
<div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
    <div class="bg-white p-4 rounded-2xl shadow-sm border border-slate-200">
        <div class="text-xs text-slate-500">Total Omzet ({{ $selectedYear }})</div>
        <div class="text-xl font-bold text-slate-900 mt-1">Rp {{ number_format($yearSummary['gross_revenue'], 0, ',', '.') }}</div>
        <div class="text-[11px] text-slate-400 mt-1">{{ number_format($yearSummary['success_orders']) }} order sukses</div>
    </div>
    <div class="bg-white p-4 rounded-2xl shadow-sm border border-slate-200">
        <div class="text-xs text-slate-500">Total Modal Supplier ({{ $selectedYear }})</div>
        <div class="text-xl font-bold text-slate-800 mt-1">Rp {{ number_format($yearSummary['total_cost'], 0, ',', '.') }}</div>
        <div class="text-[11px] text-slate-400 mt-1">Fee bayar: Rp {{ number_format($yearSummary['total_fee'], 0, ',', '.') }}</div>
    </div>
    <div class="bg-white p-4 rounded-2xl shadow-sm border border-emerald-200 bg-emerald-50/40">
        <div class="text-xs text-emerald-800 font-semibold">Profit Bersih ({{ $selectedYear }})</div>
        <div class="text-xl font-bold text-emerald-700 mt-1">Rp {{ number_format($yearSummary['net_profit'], 0, ',', '.') }}</div>
        <div class="text-[11px] text-emerald-700 mt-1">Margin rata-rata: {{ $yearSummary['margin_percent'] }}%</div>
    </div>
    <div class="bg-slate-900 text-white p-4 rounded-2xl shadow-sm">
        <div class="text-xs text-indigo-300 font-semibold">Akumulasi Sepanjang Waktu</div>
        <div class="text-xl font-bold text-emerald-400 mt-1">Rp {{ number_format($allTimeSummary['total_profit'], 0, ',', '.') }}</div>
        <div class="text-[11px] text-slate-300 mt-1">Omzet: Rp {{ number_format($allTimeSummary['total_revenue'], 0, ',', '.') }} ({{ $allTimeSummary['success_count'] }} sukses)</div>
    </div>
</div>

{{-- Tabel Akumulasi Per Bulan --}}
<div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-x-auto mb-6">
    <div class="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between">
        <h3 class="font-bold text-sm text-slate-900">Rekap Bulanan {{ $selectedYear }}</h3>
        <span class="text-[11px] text-slate-400">Klik baris bulan untuk lihat rincian game &amp; produk terlaris bulan tersebut</span>
    </div>
    <table class="w-full text-sm text-left">
        <thead class="bg-slate-50 text-xs text-slate-500 border-b border-slate-200">
            <tr>
                <th class="p-3.5">Bulan</th>
                <th class="p-3.5 text-center">Order Masuk</th>
                <th class="p-3.5 text-center">Sukses</th>
                <th class="p-3.5 text-center">Gagal / Refund / Exp</th>
                <th class="p-3.5 text-right">Omzet (Sukses)</th>
                <th class="p-3.5 text-right">Modal Supplier</th>
                <th class="p-3.5 text-right">Profit Bersih</th>
                <th class="p-3.5 text-right">Margin</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @foreach($monthlyRows as $row)
                @php $isSelected = $row['month_key'] === $selectedMonth; @endphp
                <tr class="{{ $isSelected ? 'bg-indigo-50/70' : 'hover:bg-slate-50' }}">
                    <td class="p-3.5 font-semibold">
                        <a href="{{ route('admin.reports.index', ['year' => $selectedYear, 'month' => $row['month_key']]) }}"
                           class="text-indigo-700 hover:underline flex items-center gap-2">
                            <span>{{ $row['month_label'] }}</span>
                            @if($isSelected)
                                <span class="px-1.5 py-0.5 rounded bg-indigo-600 text-white text-[10px]">Dipilih</span>
                            @endif
                        </a>
                    </td>
                    <td class="p-3.5 text-center font-mono text-xs">{{ number_format($row['total_orders']) }}</td>
                    <td class="p-3.5 text-center font-mono text-xs font-bold text-emerald-700">{{ number_format($row['success_orders']) }}</td>
                    <td class="p-3.5 text-center text-xs">
                        <span class="text-rose-600">{{ $row['failed_orders'] }}</span> /
                        <span class="text-amber-700">{{ $row['refunded_orders'] }}</span> /
                        <span class="text-slate-400">{{ $row['expired_orders'] }}</span>
                    </td>
                    <td class="p-3.5 text-right font-mono text-xs font-semibold">Rp {{ number_format($row['gross_revenue'], 0, ',', '.') }}</td>
                    <td class="p-3.5 text-right font-mono text-xs text-slate-600">Rp {{ number_format($row['total_cost'], 0, ',', '.') }}</td>
                    <td class="p-3.5 text-right font-mono text-xs font-bold {{ $row['net_profit'] >= 0 ? 'text-emerald-600' : 'text-rose-600' }}">
                        Rp {{ number_format($row['net_profit'], 0, ',', '.') }}
                    </td>
                    <td class="p-3.5 text-right font-mono text-xs">{{ $row['margin_percent'] }}%</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

{{-- Breakdown Bulan Terpilih --}}
<div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-5">
        <h3 class="font-bold text-sm text-slate-900 mb-3">Pendapatan per Game / Brand ({{ $selectedMonth }})</h3>
        @if($brandBreakdown->isEmpty())
            <p class="text-xs text-slate-400 py-4">Belum ada transaksi sukses pada bulan {{ $selectedMonth }}.</p>
        @else
            <table class="w-full text-xs text-left">
                <thead class="text-slate-500 border-b">
                    <tr>
                        <th class="py-2">Game / Brand</th>
                        <th class="py-2 text-center">Sukses</th>
                        <th class="py-2 text-right">Omzet</th>
                        <th class="py-2 text-right">Profit</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    @foreach($brandBreakdown as $item)
                        <tr>
                            <td class="py-2 font-semibold text-slate-800">{{ $item['brand'] }}</td>
                            <td class="py-2 text-center font-mono">{{ $item['count'] }}</td>
                            <td class="py-2 text-right font-mono">Rp {{ number_format($item['revenue'], 0, ',', '.') }}</td>
                            <td class="py-2 text-right font-mono font-bold text-emerald-600">Rp {{ number_format($item['profit'], 0, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-5">
        <h3 class="font-bold text-sm text-slate-900 mb-3">Top 10 Produk Terlaris ({{ $selectedMonth }})</h3>
        @if($topProducts->isEmpty())
            <p class="text-xs text-slate-400 py-4">Belum ada produk terjual pada bulan {{ $selectedMonth }}.</p>
        @else
            <table class="w-full text-xs text-left">
                <thead class="text-slate-500 border-b">
                    <tr>
                        <th class="py-2">Produk</th>
                        <th class="py-2 text-center">Order (Unit)</th>
                        <th class="py-2 text-right">Omzet</th>
                        <th class="py-2 text-right">Profit</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    @foreach($topProducts as $item)
                        <tr>
                            <td class="py-2">
                                <div class="font-semibold text-slate-800">{{ $item['name'] }}</div>
                                <div class="text-[10px] text-slate-400 font-mono">{{ $item['brand'] }} · {{ $item['code'] }}</div>
                            </td>
                            <td class="py-2 text-center font-mono">{{ $item['count'] }} ({{ $item['units'] }}x)</td>
                            <td class="py-2 text-right font-mono">Rp {{ number_format($item['revenue'], 0, ',', '.') }}</td>
                            <td class="py-2 text-right font-mono font-bold text-emerald-600">Rp {{ number_format($item['profit'], 0, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
@endsection
