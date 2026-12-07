@extends('layouts.admin')

@section('title', 'Saldo & Deposit TokoVoucher')

@section('content')
<div class="flex flex-wrap justify-between items-center gap-4 mb-6">
    <div>
        <h2 class="text-2xl font-bold">Saldo &amp; Deposit TokoVoucher</h2>
        <p class="text-xs text-slate-500 mt-1">Buat tiket topup saldo TokoVoucher langsung dari dashboard tanpa buka panel TokoVoucher.</p>
    </div>

    <div class="flex items-center gap-3">
        <div class="px-4 py-2 rounded-xl {{ !empty($balanceInfo['ok']) ? 'bg-emerald-50 border border-emerald-200' : 'bg-rose-50 border border-rose-200' }} text-sm">
            <span class="text-slate-500">Saldo TokoVoucher:</span>
            @if(!empty($balanceInfo['ok']))
                <span class="font-bold text-emerald-700">Rp {{ number_format($balanceInfo['balance'], 0, ',', '.') }}</span>
                @if(!empty($balanceInfo['name']))
                    <span class="text-xs text-slate-400">({{ $balanceInfo['name'] }})</span>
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
    <div class="bg-white rounded-xl shadow-sm p-5">
        <h3 class="font-semibold text-base mb-1">Buat Tiket Deposit Baru</h3>
        <p class="text-xs text-slate-500 mb-4">Pilih metode pembayaran dan nominal topup. Gunakan <strong>Transfer Pas sesuai Total Transfer</strong> agar saldo masuk otomatis.</p>

        <form method="POST" action="{{ route('admin.deposit.store') }}" class="space-y-4 text-sm">
            @csrf
            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1">Metode Pembayaran (`kode`)</label>
                <select name="kode" id="deposit-kode-select" class="w-full border rounded-lg px-3 py-2 bg-white">
                    @foreach($methodPresets as $code => $label)
                        <option value="{{ $code }}" @selected(old('kode', 'qris') === $code)>{{ strtoupper($code) }} — {{ $label }}</option>
                    @endforeach
                    <option value="custom" @selected(old('kode') === 'custom')>Lainnya (isi kode manual)</option>
                </select>
            </div>

            <div id="custom-kode-wrapper" class="{{ old('kode') === 'custom' ? '' : 'hidden' }}">
                <label class="block text-xs font-medium text-slate-600 mb-1">Kode Metode Custom</label>
                <input type="text" name="custom_kode" value="{{ old('custom_kode') }}" placeholder="Contoh: bca, qris, ovo, dana" class="w-full border rounded-lg px-3 py-2 bg-white">
                <p class="text-[11px] text-slate-400 mt-1">Lihat daftar kode bank/metode di Member Area TokoVoucher jika menggunakan kode lain.</p>
            </div>

            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1">Nominal Deposit</label>
                <div class="flex items-center border rounded-lg overflow-hidden bg-white">
                    <span class="px-3 py-2 bg-slate-50 text-slate-500 text-xs border-r">Rp</span>
                    <input type="text" inputmode="numeric" name="nominal" id="deposit-nominal-input" value="{{ old('nominal', '50.000') }}" required data-currency class="w-full px-3 py-2 focus:outline-none font-semibold">
                </div>
                <div class="flex flex-wrap gap-2 mt-2">
                    @foreach([25000, 50000, 100000, 250000, 500000] as $presetAmount)
                        <button type="button" data-preset-nominal="{{ $presetAmount }}" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-indigo-50 hover:text-indigo-700 text-xs font-medium text-slate-700">
                            Rp {{ number_format($presetAmount, 0, ',', '.') }}
                        </button>
                    @endforeach
                </div>
            </div>

            <button class="w-full py-2.5 px-4 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white font-semibold">
                Buat Tiket Deposit TokoVoucher
            </button>
        </form>
    </div>

    <div class="bg-white rounded-xl shadow-sm p-5">
        <div class="flex justify-between items-center mb-3">
            <h3 class="font-semibold text-base">Instruksi Pembayaran Tiket</h3>
            @if($activeDeposit)
                <span class="px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800 uppercase">
                    {{ $activeDeposit->status }}
                </span>
            @endif
        </div>

        @if($activeDeposit)
            <div class="space-y-4 text-sm">
                <div class="p-4 rounded-xl bg-emerald-50 border border-emerald-200 flex flex-wrap justify-between items-center gap-3">
                    <div>
                        <div class="text-xs text-emerald-700">Total Transfer (Pas hingga digit terakhir)</div>
                        <div class="text-2xl font-bold text-emerald-800">Rp {{ number_format($activeDeposit->total_transfer, 0, ',', '.') }}</div>
                    </div>
                    <button type="button" data-copy="{{ $activeDeposit->total_transfer }}" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-medium">
                        Salin Nominal
                    </button>
                </div>

                @if($activeDeposit->isQrUrl())
                    <div class="text-center border rounded-xl p-4 bg-slate-50">
                        <img src="{{ $activeDeposit->pay }}" alt="QR Deposit TokoVoucher" class="w-56 h-56 object-contain mx-auto bg-white p-2 rounded-lg border">
                        <div class="mt-2">
                            <a href="{{ $activeDeposit->pay }}" target="_blank" class="text-xs text-indigo-600 hover:underline">Buka gambar QR ukuran penuh</a>
                        </div>
                    </div>
                @elseif($activeDeposit->pay)
                    <div class="p-3 rounded-xl bg-slate-50 border flex flex-wrap justify-between items-center gap-2">
                        <div>
                            <div class="text-xs text-slate-500">Nomor Rekening / Virtual Account ({{ $activeDeposit->metode }})</div>
                            <div class="font-mono text-base font-bold text-slate-800">{{ $activeDeposit->pay }}</div>
                        </div>
                        <button type="button" data-copy="{{ $activeDeposit->pay }}" class="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-900 text-white text-xs font-medium">
                            Salin Rekening/VA
                        </button>
                    </div>
                @endif

                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-xs border-t pt-3">
                    <dt class="text-slate-500">Metode</dt>
                    <dd class="font-medium text-right">{{ $activeDeposit->metode }} ({{ strtoupper($activeDeposit->kode) }})</dd>

                    <dt class="text-slate-500">Atas Nama</dt>
                    <dd class="font-medium text-right">{{ $activeDeposit->pay_name ?? '-' }}</dd>

                    <dt class="text-slate-500">Nominal Saldo</dt>
                    <dd class="font-medium text-right">Rp {{ number_format($activeDeposit->nominal, 0, ',', '.') }}</dd>

                    <dt class="text-slate-500">Kode Unik</dt>
                    <dd class="font-medium text-right">{{ $activeDeposit->kode_unik }}</dd>

                    <dt class="text-slate-500">Biaya Admin</dt>
                    <dd class="font-medium text-right">Rp {{ number_format($activeDeposit->biaya_admin, 0, ',', '.') }}</dd>

                    <dt class="text-slate-500">Batas Bayar</dt>
                    <dd class="font-medium text-rose-600 text-right">{{ $activeDeposit->expired_at ?? '-' }}</dd>
                </dl>
            </div>
        @else
            <div class="py-12 text-center text-sm text-slate-400">
                Belum ada tiket deposit. Isi form di sebelah kiri untuk membuat tiket deposit baru.
            </div>
        @endif
    </div>
</div>

<div class="bg-white rounded-xl shadow-sm overflow-x-auto">
    <div class="px-5 py-4 border-b flex justify-between items-center">
        <h3 class="font-semibold text-sm">Riwayat Tiket Deposit</h3>
        <span class="text-xs text-slate-400">15 tiket terbaru</span>
    </div>
    <table class="w-full text-sm text-left">
        <thead class="bg-slate-50 text-xs text-slate-500 border-b">
            <tr>
                <th class="p-3">Waktu Buat</th>
                <th class="p-3">Metode</th>
                <th class="p-3">Nominal</th>
                <th class="p-3">Total Transfer</th>
                <th class="p-3">Tujuan / QR</th>
                <th class="p-3">Atas Nama</th>
                <th class="p-3">Batas Bayar</th>
            </tr>
        </thead>
        <tbody class="divide-y">
            @forelse($deposits as $dep)
                <tr>
                    <td class="p-3 text-xs text-slate-500">{{ $dep->created_at->format('d M Y H:i') }}</td>
                    <td class="p-3">
                        <div class="font-medium">{{ $dep->metode ?? strtoupper($dep->kode) }}</div>
                        <div class="text-xs text-slate-400 uppercase">{{ $dep->status }}</div>
                    </td>
                    <td class="p-3">Rp {{ number_format($dep->nominal, 0, ',', '.') }}</td>
                    <td class="p-3 font-semibold text-emerald-700">Rp {{ number_format($dep->total_transfer, 0, ',', '.') }}</td>
                    <td class="p-3 text-xs">
                        @if($dep->isQrUrl())
                            <a href="{{ $dep->pay }}" target="_blank" class="text-indigo-600 hover:underline">Buka QRIS</a>
                        @else
                            <span class="font-mono">{{ $dep->pay ?: '-' }}</span>
                        @endif
                    </td>
                    <td class="p-3 text-xs">{{ $dep->pay_name ?? '-' }}</td>
                    <td class="p-3 text-xs text-slate-500">{{ $dep->expired_at ?? '-' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="p-6 text-center text-slate-400">Belum ada riwayat tiket deposit.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<script>
    document.querySelectorAll('[data-currency]').forEach((input) => {
        input.addEventListener('input', () => {
            const digits = input.value.replace(/\D/g, '');
            input.value = digits ? new Intl.NumberFormat('id-ID').format(Number(digits)) : '';
        });
    });

    const kodeSelect = document.getElementById('deposit-kode-select');
    const customKodeWrapper = document.getElementById('custom-kode-wrapper');
    if (kodeSelect && customKodeWrapper) {
        const toggleCustomKode = () => {
            customKodeWrapper.classList.toggle('hidden', kodeSelect.value !== 'custom');
        };
        kodeSelect.addEventListener('change', toggleCustomKode);
        toggleCustomKode();
    }

    const nominalInput = document.getElementById('deposit-nominal-input');
    document.querySelectorAll('[data-preset-nominal]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (!nominalInput) return;
            const amount = Number(btn.getAttribute('data-preset-nominal'));
            nominalInput.value = new Intl.NumberFormat('id-ID').format(amount);
        });
    });

    document.querySelectorAll('[data-copy]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const text = btn.getAttribute('data-copy');
            if (!text || !navigator.clipboard) return;
            await navigator.clipboard.writeText(text);
            const original = btn.textContent;
            btn.textContent = 'Tersalin!';
            setTimeout(() => { btn.textContent = original; }, 1500);
        });
    });
</script>
@endsection
