@php
    $needsAction = $trx->payment_status === 'PAID' && $trx->order_status === 'FAILED';
    $isExpiredOrUnpaid = ! in_array($trx->payment_status, ['PAID', 'REFUNDED'], true);
    $showDetailLink = $showDetailLink ?? true;
    $canAct = auth()->user()?->hasPermission('transactions.action');
    $destination = $canAct ? $trx->refundDestination() : null;
    $hasRefundDestination = $destination !== null;
    $hasLegacyRefundRequest = $needsAction && $trx->hasLegacyRefundRequest();
@endphp

<div class="space-y-2">
    @if($canAct && $isExpiredOrUnpaid)
        @php
            $confirmPrompt = $trx->unique_code > 0
                ? 'PERINGATAN KEAMANAN: Pastikan di aplikasi GoPay Merchant BENAR-BENAR ada mutasi masuk PAS sebesar Rp '.number_format($trx->sell_price, 0, ',', '.').' (+kode unik '.$trx->unique_code.'). Jangan hanya percaya screenshot pembeli! Lanjut proses topup?'
                : 'PERINGATAN KEAMANAN: Pastikan di mutasi GoPay Merchant BENAR-BENAR ada dana masuk Rp '.number_format($trx->sell_price, 0, ',', '.').' sebelum proses topup. Lanjut?';
        @endphp
        <form method="POST" action="{{ route('admin.transactions.confirm-payment', $trx) }}" onsubmit="return confirm(@js($confirmPrompt))">
            @csrf
            <button class="w-full px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold shadow-sm">
                ✓ Konfirmasi Bayar (Rp {{ number_format($trx->sell_price, 0, ',', '.') }})
            </button>
        </form>
    @endif

    @if($canAct && $trx->payment_status === 'PAID' && $trx->order_status === 'PROCESSING')
        <form method="POST" action="{{ route('admin.transactions.check-status', $trx) }}">
            @csrf
            <button class="w-full px-3 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold shadow-sm">
                🔄 Cek Status VIPayment
            </button>
        </form>
    @endif

    @if($hasRefundDestination && (! $showDetailLink || $needsAction || $trx->payment_status === 'REFUNDED'))
        <div class="rounded-xl border border-indigo-200 bg-indigo-50 p-3 text-xs text-indigo-900 space-y-2">
            <h4 class="flex items-center gap-2 font-semibold text-indigo-950">
                <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-indigo-100 text-indigo-700" aria-hidden="true">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" focusable="false">
                        <path d="M20 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2m0 0a2 2 0 0 0 2 2h13a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6m17 6h-5a2 2 0 0 0 0 4h5m-5-2h.01" />
                    </svg>
                </span>
                <span>Tujuan refund (catatan pembeli)</span>
            </h4>
            <dl class="space-y-1.5 rounded-lg border border-indigo-100 bg-white/80 px-2.5 py-2 text-indigo-950">
                <div><dt class="inline font-medium text-indigo-700">Bank / E-Wallet:</dt> <dd class="inline break-words font-semibold">{{ $destination['provider'] }}</dd></div>
                <div><dt class="inline font-medium text-indigo-700">Nomor Rekening / HP:</dt> <dd class="inline break-all font-mono font-semibold">{{ $destination['account_number'] }}</dd></div>
                <div><dt class="inline font-medium text-indigo-700">Nama Pemilik:</dt> <dd class="inline break-words font-semibold">{{ $destination['account_holder'] }}</dd></div>
                <div class="border-t border-indigo-100 pt-1.5"><dt class="inline font-medium text-indigo-700">Nominal:</dt> <dd class="inline font-bold">Rp{{ number_format($trx->sell_price, 0, ',', '.') }}</dd></div>
            </dl>
            @if(! $showDetailLink && $trx->canRequestFullRefund())
                <p>Verifikasi status terakhir di supplier dan nama penerima di aplikasi bank sebelum transfer. Klik Konfirmasi Transfer Refund hanya setelah transfer berhasil.</p>
            @elseif(! $showDetailLink && $trx->payment_status !== 'REFUNDED')
                <p>Jangan transfer: transaksi tidak memenuhi syarat refund penuh.</p>
            @endif
        </div>
    @endif

    @if($needsAction && $hasRefundDestination)
        <div class="p-2.5 rounded-xl border border-rose-200 bg-rose-50 space-y-2 text-xs text-rose-800">
            @if($trx->canRequestFullRefund())
                <p class="font-semibold">Tujuan refund tercatat · Menunggu transfer manual</p>
                @if($showDetailLink)
                    <a href="{{ route('admin.transactions.show', $trx) }}" class="font-semibold underline">Buka detail untuk verifikasi refund</a>
                @else
                    <form method="POST" action="{{ route('admin.transactions.refund', $trx) }}" onsubmit="return confirm('Sudah transfer penuh ke tujuan tertera? Konfirmasi akan mencatat refund dan mengantrekan notifikasi WhatsApp.')">
                        @csrf
                        <button class="w-full px-2 py-1.5 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold">Konfirmasi Transfer Refund</button>
                    </form>
                @endif
            @else
                <p class="font-semibold">Refund penuh tidak tersedia · Periksa status unit di supplier</p>
            @endif
        </div>
    @endif

    @if($canAct && $hasLegacyRefundRequest && ! $hasRefundDestination)
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-900 space-y-1">
            <p class="font-semibold">Tujuan pengembalian dana perlu dicatat ulang</p>
            @if($trx->canRequestFullRefund())
                <p>Kirim ulang petunjuk lewat WhatsApp agar pembeli bisa mengisi rekening tujuan. Jangan transfer berdasarkan catatan lama.</p>
                @if(! $showDetailLink)
                    <form method="POST" action="{{ route('admin.transactions.send-failure-options', $trx) }}">
                        @csrf
                        <button class="font-semibold underline">Kirim Petunjuk Refund via WhatsApp</button>
                    </form>
                @endif
            @else
                <p>Refund penuh tidak tersedia. Periksa status setiap unit di supplier sebelum menindaklanjuti.</p>
            @endif
        </div>
    @endif

    @if($canAct && $needsAction && ! $hasRefundDestination && ! $hasLegacyRefundRequest)
        @php
            $syncHelper = app(\App\Services\VipaymentStatusSyncService::class);
            $isFtFail = $syncHelper->isFirstTopUpTransaction($trx) && stripos((string) $trx->fail_reason, 'CROSS_BORDER') === false;
            $switchCandidates = $isFtFail ? ($regularDiamondProducts ?? collect()) : $globalProducts;
            $recommendedSwitchId = $isFtFail ? $syncHelper->findRegularDiamondEquivalent($trx)?->id : $syncHelper->findGlobalEquivalentProduct($trx)?->id;
        @endphp

        <div class="p-2.5 rounded-xl bg-white border border-rose-200 space-y-2 shadow-sm">
            <div class="text-[11px] font-semibold text-rose-700">
                {{ $isFtFail ? 'Tindakan: Pilih Pengganti / Refund' : 'Tindakan: Alihkan Global / Refund' }}
            </div>
            @if($switchCandidates->isNotEmpty())
                <form method="POST" action="{{ route('admin.transactions.switch-retry', $trx) }}" class="space-y-1.5" onsubmit="return confirm('Alihkan pesanan ini ke produk terpilih dan langsung proses ulang ke VIPayment?')">
                    @csrf
                    <select name="product_id" class="w-full border border-slate-300 rounded-lg px-2 py-1 text-[11px] bg-white">
                        @foreach($switchCandidates as $cand)
                            <option value="{{ $cand->id }}" @selected($recommendedSwitchId === $cand->id)>
                                [{{ $cand->region }}] {{ $cand->code }} - {{ \Illuminate\Support\Str::limit($cand->name, 20) }} (Modal Rp {{ number_format($cand->cost_price, 0, ',', '.') }})
                            </option>
                        @endforeach
                    </select>
                    <button class="w-full px-2.5 py-1.5 rounded-lg bg-purple-600 hover:bg-purple-700 text-white text-xs font-semibold">
                        Alihkan &amp; Proses Ulang
                    </button>
                </form>
            @endif

            @if($trx->canRequestFullRefund())
                <p class="text-[11px] text-slate-600">Catatan rekening pembeli belum tersedia. Kirim opsi WhatsApp agar pembeli dapat mengisi tujuan refund.</p>
            @else
                <p class="text-[11px] text-slate-600">Refund penuh tidak tersedia; periksa status unit di supplier.</p>
            @endif
            <form method="POST" action="{{ route('admin.transactions.send-failure-options', $trx) }}">
                @csrf
                <button class="w-full px-2 py-1.5 rounded-lg bg-sky-600 hover:bg-sky-700 text-white text-[11px] font-semibold">{{ $isFtFail ? 'Tanya Pembeli (WA)' : 'Kirim Opsi WA' }}</button>
            </form>
        </div>
    @endif

    <div class="flex flex-wrap items-center gap-1.5">
        @if($showDetailLink)
            <a href="{{ route('admin.transactions.show', $trx) }}" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold border border-slate-200">
                <span>🔍 Detail &amp; Log</span>
            </a>
        @endif

        @if($canAct && ! $hasRefundDestination && ! $hasLegacyRefundRequest && $trx->payment_status === 'PAID' && $trx->order_status !== 'SUCCESS')
            <form method="POST" action="{{ route('admin.transactions.retry', $trx) }}">
                @csrf
                <button class="px-2.5 py-1 rounded-lg bg-amber-500 hover:bg-amber-600 text-white text-xs font-medium">Retry VIPayment</button>
            </form>
        @endif

        @if($canAct)
            <form method="POST" action="{{ route('admin.transactions.resend', $trx) }}">
                @csrf
                <button class="px-2.5 py-1 rounded-lg bg-slate-700 hover:bg-slate-800 text-white text-xs font-medium">Kirim Ulang WA</button>
            </form>
        @endif
    </div>
</div>
