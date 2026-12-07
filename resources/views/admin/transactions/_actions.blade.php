@php
    $needsAction = $trx->payment_status === 'PAID' && $trx->order_status === 'FAILED';
    $isExpiredOrUnpaid = ! in_array($trx->payment_status, ['PAID', 'REFUNDED'], true);
    $showDetailLink = $showDetailLink ?? true;
    $canAct = auth()->user()?->hasPermission('transactions.action');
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
                🔄 Cek Status TokoVoucher
            </button>
        </form>
    @endif

    @if($canAct && $needsAction)
        @php
            $syncHelper = app(\App\Services\TokovoucherStatusSyncService::class);
            $isFtFail = $syncHelper->isFirstTopUpTransaction($trx) && stripos((string) $trx->fail_reason, 'CROSS_BORDER') === false;
            $switchCandidates = $isFtFail ? ($regularDiamondProducts ?? collect()) : $globalProducts;
            $recommendedSwitchId = $isFtFail ? $syncHelper->findRegularDiamondEquivalent($trx)?->id : $syncHelper->findGlobalEquivalentProduct($trx)?->id;
        @endphp

        <div class="p-2.5 rounded-xl bg-white border border-rose-200 space-y-2 shadow-sm">
            <div class="text-[11px] font-semibold text-rose-700">
                {{ $isFtFail ? 'Tindakan: Pilih Pengganti / Refund' : 'Tindakan: Alihkan Global / Refund' }}
            </div>
            @if($switchCandidates->isNotEmpty())
                <form method="POST" action="{{ route('admin.transactions.switch-retry', $trx) }}" class="space-y-1.5" onsubmit="return confirm('Alihkan pesanan ini ke produk terpilih dan langsung proses ulang ke TokoVoucher?')">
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

            <div class="grid grid-cols-2 gap-1.5">
                <form method="POST" action="{{ route('admin.transactions.refund', $trx) }}" onsubmit="return confirm('Sudah transfer refund ke pembeli? Tandai transaksi ini sebagai REFUNDED & kirim notif WA?')">
                    @csrf
                    <button class="w-full px-2 py-1.5 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[11px] font-semibold">Tandai Refund</button>
                </form>
                <form method="POST" action="{{ route('admin.transactions.send-failure-options', $trx) }}">
                    @csrf
                    <button class="w-full px-2 py-1.5 rounded-lg bg-sky-600 hover:bg-sky-700 text-white text-[11px] font-semibold">{{ $isFtFail ? 'Tanya Pembeli (WA)' : 'Kirim Opsi WA' }}</button>
                </form>
            </div>
        </div>
    @endif

    <div class="flex flex-wrap items-center gap-1.5">
        @if($showDetailLink)
            <a href="{{ route('admin.transactions.show', $trx) }}" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold border border-slate-200">
                <span>🔍 Detail &amp; Log</span>
            </a>
        @endif

        @if($canAct && $trx->payment_status === 'PAID' && $trx->order_status !== 'SUCCESS')
            <form method="POST" action="{{ route('admin.transactions.retry', $trx) }}">
                @csrf
                <button class="px-2.5 py-1 rounded-lg bg-amber-500 hover:bg-amber-600 text-white text-xs font-medium">Retry TokoVoucher</button>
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
