@extends('layouts.admin')

@section('title', 'Saldo & Akun VIPayment')

@section('content')
<div class="flex flex-wrap justify-between items-center gap-4 mb-6">
    <div>
        <h2 class="text-2xl font-bold">Saldo &amp; Akun VIPayment</h2>
        <p class="text-xs text-slate-500 mt-1">Pantau saldo, level member, dan poin akun VIPayment langsung dari dashboard.</p>
    </div>

    <div class="flex items-center gap-3">
        <div class="px-4 py-2 rounded-xl {{ !empty($balanceInfo['ok']) ? 'bg-emerald-50 border border-emerald-200' : 'bg-rose-50 border border-rose-200' }} text-sm">
            <span class="text-slate-500">Saldo VIPayment:</span>
            @if(!empty($balanceInfo['ok']))
                <span class="font-bold text-emerald-700">Rp {{ number_format($balanceInfo['balance'], 0, ',', '.') }}</span>
                @if(!empty($balanceInfo['name']) || !empty($balanceInfo['username']))
                    <span class="text-xs text-slate-500">({{ $balanceInfo['name'] ?: $balanceInfo['username'] }})</span>
                @endif
            @else
                <span class="font-semibold text-rose-700">{{ $balanceInfo['message'] ?? 'Gagal memuat saldo' }}</span>
            @endif
        </div>

        <form method="POST" action="{{ route('admin.deposit.refresh-balance') }}">
            @csrf
            <button class="px-3 py-2 rounded-xl bg-white border border-slate-300 hover:bg-slate-50 text-xs font-medium text-slate-700">
                Refresh Saldo
            </button>
        </form>
    </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
    <div class="bg-white rounded-xl shadow-sm p-5 border border-slate-200">
        <h3 class="font-semibold text-base mb-1">Topup Saldo Akun VIPayment</h3>
        <p class="text-xs text-slate-500 mb-4">
            VIPayment memproses topup saldo melalui portal member resmi (Bank, QRIS, E-Wallet) dan tidak menyediakan API tiket deposit otomatis.
        </p>

        <div class="space-y-3 text-sm">
            <div class="p-4 rounded-xl bg-indigo-50 border border-indigo-100 text-xs text-slate-700 space-y-2">
                <div class="font-semibold text-indigo-900">Langkah Deposit Saldo VIPayment:</div>
                <ol class="list-decimal pl-4 space-y-1">
                    <li>Login ke dashboard resmi VIPayment di <span class="font-mono font-semibold">vip-reseller.co.id</span>.</li>
                    <li>Pilih menu <strong>Deposit</strong>, lalu tentukan metode (Bank / E-Wallet / QRIS) dan nominal.</li>
                    <li>Transfer sesuai nominal tiket; saldo otomatis bertambah dalam beberapa menit.</li>
                    <li>Klik tombol <strong>Refresh Saldo</strong> di kanan atas untuk memperbarui tampilan saldo.</li>
                </ol>
            </div>

            <a href="https://vip-reseller.co.id" target="_blank" rel="noopener noreferrer"
               class="inline-flex items-center justify-center w-full py-2.5 px-4 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white font-semibold">
                Buka Portal Deposit VIPayment ↗
            </a>
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm p-5 border border-slate-200">
        <div class="flex justify-between items-center mb-3">
            <h3 class="font-semibold text-base">Informasi Akun VIPayment</h3>
            @if(!empty($balanceInfo['level']))
                <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-indigo-100 text-indigo-800 uppercase">
                    {{ $balanceInfo['level'] }}
                </span>
            @endif
        </div>

        @if(!empty($balanceInfo['ok']))
            <dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm border-t pt-3">
                <dt class="text-slate-500">Nama Lengkap</dt>
                <dd class="font-medium text-right">{{ $balanceInfo['name'] ?? '-' }}</dd>

                <dt class="text-slate-500">Username</dt>
                <dd class="font-mono font-medium text-right">{{ $balanceInfo['username'] ?? '-' }}</dd>

                <dt class="text-slate-500">Level Member (Harga)</dt>
                <dd class="font-semibold text-right text-indigo-700">{{ $balanceInfo['level'] ?? 'Basic' }}</dd>

                <dt class="text-slate-500">Poin</dt>
                <dd class="font-medium text-right">{{ number_format($balanceInfo['point'] ?? 0, 0, ',', '.') }}</dd>

                <dt class="text-slate-500">Saldo Tersedia</dt>
                <dd class="font-bold text-right text-emerald-700">Rp {{ number_format($balanceInfo['balance'] ?? 0, 0, ',', '.') }}</dd>
            </dl>
        @else
            <div class="py-10 text-center text-sm text-slate-400">
                Data profil VIPayment belum tersedia. Pastikan <code class="px-1 py-0.5 bg-slate-100 rounded">VIPAYMENT_API_ID</code> &amp; <code class="px-1 py-0.5 bg-slate-100 rounded">VIPAYMENT_API_KEY</code> sudah diisi di <code class="px-1 py-0.5 bg-slate-100 rounded">.env</code>.
            </div>
        @endif
    </div>
</div>

@if($deposits->isNotEmpty())
<div class="bg-white rounded-xl shadow-sm overflow-x-auto border border-slate-200">
    <div class="px-5 py-4 border-b flex justify-between items-center">
        <h3 class="font-semibold text-sm">Arsip Riwayat Deposit</h3>
        <span class="text-xs text-slate-400">Data historis</span>
    </div>
    <table class="w-full text-sm text-left">
        <thead class="bg-slate-50 text-xs text-slate-500 border-b">
            <tr>
                <th class="p-3">Waktu Buat</th>
                <th class="p-3">Metode</th>
                <th class="p-3">Nominal</th>
                <th class="p-3">Total Transfer</th>
                <th class="p-3">Atas Nama</th>
                <th class="p-3">Batas Bayar</th>
            </tr>
        </thead>
        <tbody class="divide-y">
            @foreach($deposits as $dep)
                <tr>
                    <td class="p-3 text-xs text-slate-500">{{ $dep->created_at->format('d M Y H:i') }}</td>
                    <td class="p-3">
                        <div class="font-medium">{{ $dep->metode ?? strtoupper($dep->kode) }}</div>
                        <div class="text-xs text-slate-400 uppercase">{{ $dep->status }}</div>
                    </td>
                    <td class="p-3">Rp {{ number_format($dep->nominal, 0, ',', '.') }}</td>
                    <td class="p-3 font-semibold text-emerald-700">Rp {{ number_format($dep->total_transfer, 0, ',', '.') }}</td>
                    <td class="p-3 text-xs">{{ $dep->pay_name ?? '-' }}</td>
                    <td class="p-3 text-xs text-slate-500">{{ $dep->expired_at ?? '-' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endif
@endsection
