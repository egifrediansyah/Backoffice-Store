@php
    $needsAction = $trx->payment_status === 'PAID' && $trx->order_status === 'FAILED';
    $isExpiredOrUnpaid = ! in_array($trx->payment_status, ['PAID', 'REFUNDED'], true);
    $showDetailLink = $showDetailLink ?? true;
    $canAct = auth()->user()?->hasPermission('transactions.action');
    $hasRefundDestination = $canAct && $trx->refundDestination() !== null;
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

    @if($needsAction && $hasRefundDestination)
        <div class="p-2.5 rounded-xl border border-rose-200 bg-rose-50 space-y-2 text-xs text-rose-800">
            @if($trx->canRequestFullRefund())
                <p class="font-semibold">Tujuan refund tercatat · Menunggu transfer manual</p>
                @if($showDetailLink)
                    <a href="{{ route('admin.transactions.show', $trx) }}" class="font-semibold underline">Buka detail untuk memverifikasi tujuan dan nominal</a>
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

            <p class="text-[11px] text-slate-600">{{ $trx->canRequestFullRefund() ? 'Refund: menunggu data tujuan dari pembeli.' : 'Refund penuh tidak tersedia; periksa status unit di supplier.' }}</p>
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
