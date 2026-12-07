@extends('layouts.admin')

@section('title', 'WhatsApp Gateway (Baileys)')

@section('content')
<div class="flex flex-wrap justify-between items-center gap-4 mb-6">
    <div>
        <h2 class="text-2xl font-bold">WhatsApp Gateway</h2>
        <p class="text-xs text-slate-500 mt-1">
            Driver aktif (`WA_DRIVER`):
            <span class="px-2 py-0.5 rounded bg-indigo-100 text-indigo-700 font-mono font-semibold uppercase">{{ $driver }}</span>
        </p>
    </div>

    <div class="flex items-center gap-2">
        <a href="{{ route('admin.whatsapp.index') }}" class="px-3 py-2 rounded-lg bg-white border border-slate-300 hover:bg-slate-50 text-xs font-medium text-slate-700">
            Refresh Status
        </a>
        <form method="POST" action="{{ route('admin.whatsapp.restart') }}">
            @csrf
            <button class="px-3 py-2 rounded-lg bg-slate-800 hover:bg-slate-900 text-white text-xs font-medium">
                Restart Koneksi
            </button>
        </form>
        <form method="POST" action="{{ route('admin.whatsapp.logout') }}" onsubmit="return confirm('Putuskan sesi WhatsApp saat ini dan buat QR baru?')">
            @csrf
            <button class="px-3 py-2 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-medium">
                Reset / Ganti Nomor
            </button>
        </form>
    </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
    <div class="bg-white rounded-xl shadow-sm p-6">
        <h3 class="font-semibold text-base mb-4">Status Baileys Bridge</h3>

        @php
            $status = $gatewayStatus['status'] ?? 'offline';
            $badgeClass = match ($status) {
                'open' => 'bg-emerald-100 text-emerald-700',
                'qr' => 'bg-amber-100 text-amber-800',
                'connecting' => 'bg-indigo-100 text-indigo-700',
                default => 'bg-rose-100 text-rose-700',
            };
            $statusLabel = match ($status) {
                'open' => 'TERHUBUNG',
                'qr' => 'MENUNGGU SCAN QR',
                'connecting' => 'MENGHUBUNGKAN...',
                'offline' => 'BRIDGE OFFLINE',
                default => strtoupper($status),
            };
        @endphp

        <dl class="space-y-3 text-sm">
            <div class="flex justify-between items-center border-b pb-2">
                <dt class="text-slate-500">Status</dt>
                <dd><span class="px-2.5 py-1 rounded-full text-xs font-semibold {{ $badgeClass }}">{{ $statusLabel }}</span></dd>
            </div>
            <div class="flex justify-between items-center border-b pb-2">
                <dt class="text-slate-500">Nomor Tertaut</dt>
                <dd class="font-mono font-medium">{{ $gatewayStatus['phone'] ?? '-' }}</dd>
            </div>
            <div class="flex justify-between items-center border-b pb-2">
                <dt class="text-slate-500">Nama Akun WA</dt>
                <dd class="font-medium">{{ $gatewayStatus['name'] ?? '-' }}</dd>
            </div>
            <div class="flex justify-between items-center border-b pb-2">
                <dt class="text-slate-500">Alamat Bridge</dt>
                <dd class="font-mono text-xs">{{ config('services.baileys.base_url') }}</dd>
            </div>
            <div class="flex justify-between items-center">
                <dt class="text-slate-500">Webhook Laravel</dt>
                <dd class="font-mono text-xs">{{ $gatewayStatus['webhook_url'] ?? url('/api/webhooks/baileys') }}</dd>
            </div>
        </dl>

        @if(!empty($gatewayStatus['last_error']))
            <div class="mt-4 p-3 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700">
                <strong>Catatan Error:</strong> {{ $gatewayStatus['last_error'] }}
            </div>
        @endif

        @if($status === 'offline')
            <div class="mt-4 p-4 rounded-xl bg-slate-900 text-slate-100 text-xs space-y-2">
                <div class="font-semibold text-amber-300">Bridge Node.js Baileys belum berjalan</div>
                <p class="text-slate-300">Jalankan perintah berikut di terminal proyek:</p>
                <code class="block bg-slate-800 px-3 py-2 rounded font-mono text-emerald-300">cd wa-gateway &amp;&amp; npm start</code>
            </div>
        @endif
    </div>

    <div class="bg-white rounded-xl shadow-sm p-6 flex flex-col items-center justify-center text-center">
        @if(!empty($gatewayStatus['qr_data_url']))
            <h3 class="font-semibold text-base mb-1">Scan QR WhatsApp</h3>
            <p class="text-xs text-slate-500 mb-4">Buka WhatsApp di HP → <strong>Perangkat Tertaut</strong> → <strong>Tautkan Perangkat</strong></p>
            <img src="{{ $gatewayStatus['qr_data_url'] }}" alt="QR WhatsApp Baileys" class="w-64 h-64 border rounded-xl p-2 bg-white">
            <p class="text-[11px] text-slate-400 mt-3">Halaman akan otomatis refresh setiap 5 detik selama menunggu scan.</p>
        @elseif($status === 'open')
            <div class="w-14 h-14 rounded-full bg-emerald-100 text-emerald-600 flex items-center justify-center text-2xl font-bold mb-3">
                ✓
            </div>
            <h3 class="font-semibold text-base text-emerald-700">WhatsApp Siap Digunakan!</h3>
            <p class="text-xs text-slate-500 mt-1 max-w-sm">
                Terhubung ke nomor <strong>{{ $gatewayStatus['phone'] }}</strong>. Bot akan otomatis membalas chat masuk tanpa batas 50 pesan.
            </p>
        @else
            <div class="text-sm text-slate-400 py-10">
                QR Code belum tersedia saat ini ({{ $statusLabel }}).
            </div>
        @endif
    </div>
</div>

@if(in_array($status, ['qr', 'connecting'], true))
<script>
    setTimeout(() => window.location.reload(), 5000);
</script>
@endif
@endsection
