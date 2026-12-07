@extends('layouts.admin')

@section('title', 'Live Inbox WA')

@section('content')
<div class="flex flex-wrap justify-between items-center gap-4 mb-5">
    <div>
        <h2 class="text-2xl font-bold text-slate-900">Live Inbox &amp; CS Takeover</h2>
        <p class="text-xs text-slate-500 mt-1">Bot otomatis jeda saat admin membalas manual. Ketik <code>#selesai</code> dari HP atau klik tombol hijau untuk mengaktifkan bot lagi.</p>
    </div>
</div>

@php
    $stateLabels = [
        'IDLE' => ['label' => 'Standby', 'class' => 'bg-slate-100 text-slate-600'],
        'SELECT_GAME' => ['label' => 'Pilih Game', 'class' => 'bg-purple-100 text-purple-700'],
        'SELECT_PRODUCT' => ['label' => 'Pilih Paket', 'class' => 'bg-indigo-100 text-indigo-700'],
        'AWAITING_CHECK_ID' => ['label' => 'Kirim ID MLBB', 'class' => 'bg-sky-100 text-sky-700'],
        'AWAITING_GAME_ID' => ['label' => 'Input ID Order', 'class' => 'bg-sky-100 text-sky-700'],
        'CONFIRM_ORDER' => ['label' => 'Konfirmasi Bayar', 'class' => 'bg-amber-100 text-amber-800'],
        'FAILED_ORDER_CHOICE' => ['label' => 'Pilih Opsi Gagal', 'class' => 'bg-rose-100 text-rose-700'],
        'AWAITING_REFUND_ACCOUNT' => ['label' => 'Kirim Norek Refund', 'class' => 'bg-rose-100 text-rose-700'],
    ];
@endphp

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 flex flex-col max-h-[78vh]">
        <h3 class="font-semibold text-sm text-slate-900 mb-2">Daftar Chat Pembeli ({{ $sessions->count() }})</h3>
        <input type="text" id="inbox-session-search" placeholder="Cari nama atau nomor WA..." class="border border-slate-200 rounded-xl px-3 py-1.5 text-xs mb-3 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <div data-live-zone="inbox-sessions" class="divide-y divide-slate-100 overflow-y-auto flex-1">
            @forelse($sessions as $sess)
                @php($stMeta = $stateLabels[$sess->state] ?? ['label' => $sess->state, 'class' => 'bg-slate-100 text-slate-600'])
                <a href="{{ route('admin.inbox.index', ['phone' => $sess->phone]) }}"
                   data-session-item
                   data-search="{{ strtolower(($sess->customer_name ?? '').' '.$sess->phone) }}"
                   class="block py-3 px-2.5 rounded-xl hover:bg-slate-50 transition {{ $activeSession?->phone === $sess->phone ? 'bg-indigo-50 border border-indigo-200' : '' }}">
                    <div class="flex justify-between items-center text-sm font-semibold text-slate-900 gap-2">
                        <span class="truncate">{{ $sess->customer_name ?? $sess->phone }}</span>
                        @if($sess->is_bot_paused)
                            <span class="text-[10px] px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 font-semibold shrink-0">Mode CS Manual</span>
                        @endif
                    </div>
                    <div class="flex items-center justify-between text-[11px] text-slate-400 mt-1">
                        <span class="font-mono">{{ $sess->phone }}</span>
                        <span class="px-1.5 py-0.5 rounded text-[10px] font-medium {{ $stMeta['class'] }}">{{ $stMeta['label'] }}</span>
                    </div>
                </a>
            @empty
                <div class="text-sm text-slate-400 py-8 text-center">Belum ada chat masuk.</div>
            @endforelse
        </div>
    </div>

    <div class="lg:col-span-2 bg-white rounded-2xl shadow-sm border border-slate-200 p-5 flex flex-col">
        @if($activeSession)
            @php($activeStateMeta = $stateLabels[$activeSession->state] ?? ['label' => $activeSession->state, 'class' => 'bg-slate-100 text-slate-600'])
            <div data-live-zone="inbox-header" class="flex flex-wrap justify-between items-center border-b border-slate-200 pb-3.5 mb-4 gap-2">
                <div>
                    <div class="flex items-center gap-2">
                        <span class="font-bold text-slate-900 text-base">{{ $activeSession->customer_name ?? $activeSession->phone }}</span>
                        <span class="px-2 py-0.5 rounded-full text-[11px] font-medium {{ $activeStateMeta['class'] }}">{{ $activeStateMeta['label'] }}</span>
                    </div>
                    <div class="text-xs text-slate-500 mt-0.5 font-mono">{{ $activeSession->phone }}</div>
                </div>
                <form method="POST" action="{{ route('admin.inbox.toggle-bot', $activeSession->phone) }}">
                    @csrf
                    <button class="px-3.5 py-1.5 rounded-xl text-xs font-semibold shadow-sm {{ $activeSession->is_bot_paused ? 'bg-emerald-600 hover:bg-emerald-700 text-white' : 'bg-amber-500 hover:bg-amber-600 text-white' }}">
                        {{ $activeSession->is_bot_paused ? '▶ Aktifkan Bot Lagi' : '⏸ Pause Bot (Ambil Alih CS)' }}
                    </button>
                </form>
            </div>

            <div id="chat-messages-box" data-live-zone="inbox-messages" class="flex-1 space-y-3 max-h-[45vh] overflow-y-auto mb-4 p-3 bg-slate-50 rounded-xl border border-slate-100">
                @forelse($messages as $msg)
                    <div class="flex {{ $msg->direction === 'OUT' ? 'justify-end' : 'justify-start' }}">
                        <div class="max-w-md px-3.5 py-2.5 rounded-2xl text-sm {{ $msg->direction === 'OUT' ? ($msg->sender_type === 'ADMIN' ? 'bg-amber-100 text-slate-900 border border-amber-200' : 'bg-indigo-600 text-white') : 'bg-white border border-slate-200 text-slate-800' }}">
                            <div class="text-[10px] opacity-75 mb-1 font-medium">{{ $msg->sender_type }} · {{ $msg->created_at->format('d/m H:i') }}</div>
                            <div class="whitespace-pre-line leading-relaxed">{{ $msg->message }}</div>
                            @if($msg->media_url)
                                @if(str_starts_with($msg->media_url, '/storage/') || preg_match('/\.(jpg|jpeg|png|webp|gif)(\?|$)/i', $msg->media_url))
                                    <a href="{{ $msg->media_url }}" target="_blank" rel="noopener noreferrer" class="block mt-2 group">
                                        <img src="{{ $msg->media_url }}" alt="Lampiran gambar" class="max-h-56 rounded-xl border border-black/10 object-contain bg-black/5">
                                        <span class="block text-[10px] mt-1 opacity-70 group-hover:underline">🔍 Klik untuk perbesar gambar</span>
                                    </a>
                                @elseif($msg->media_url === 'pruned://expired')
                                    <div class="mt-1.5 text-[11px] px-2.5 py-1.5 rounded-lg bg-slate-100 text-slate-500 border border-slate-200">
                                        🗑️ Gambar lama sudah dibersihkan otomatis (&gt;30 hari).
                                    </div>
                                @elseif(str_starts_with($msg->media_url, 'baileys://'))
                                    <div class="mt-1.5 text-[11px] px-2.5 py-1.5 rounded-lg bg-slate-100 text-slate-600 border border-slate-200">
                                        🖼️ Gambar WA tidak tersimpan (dikirim sebelum fitur simpan gambar aktif / gagal diunduh).
                                    </div>
                                @else
                                    <a href="{{ $msg->media_url }}" target="_blank" rel="noopener noreferrer" class="underline text-xs block mt-1.5">Lihat Media / QRIS</a>
                                @endif
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="text-center text-slate-400 text-sm py-8">Belum ada riwayat chat.</div>
                @endforelse
            </div>

            <div class="flex flex-wrap gap-1.5 mb-2.5">
                @foreach([
                    'Maaf kak, setelah dicek di mutasi GoPay Merchant kami dana tersebut belum masuk. Mohon kirim foto bukti transfer resmi yang menampilkan nominal & waktu transaksi ya 🙏',
                    'Boleh kirim nomor e-wallet/rekening dan atas namanya untuk refund 100% ya kak 🙏',
                    'Pembayaran sedang dicek mutasinya ya kak, ditunggu sebentar 🙏',
                    'Pesanan sudah kami proses ulang kak, silakan cek di dalam game ya #selesai',
                ] as $tpl)
                    <button type="button" data-quick-reply="{{ $tpl }}" class="px-2.5 py-1 rounded-full bg-slate-100 hover:bg-indigo-50 hover:text-indigo-700 text-slate-600 text-[11px] border border-slate-200 transition">
                        {{ \Illuminate\Support\Str::limit($tpl, 42) }}
                    </button>
                @endforeach
            </div>

            <form method="POST" action="{{ route('admin.inbox.reply', $activeSession->phone) }}" class="flex gap-2">
                @csrf
                <input type="text" id="admin-reply-input" name="message" required placeholder="Ketik balasan admin ke WhatsApp..." class="flex-1 border border-slate-300 rounded-xl px-3.5 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <button class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold">Kirim WA</button>
            </form>

            <div data-live-zone="inbox-transactions">
                @if($customerTransactions->isNotEmpty())
                    <div class="mt-4 pt-3.5 border-t border-slate-200 text-xs text-slate-600 space-y-1.5">
                        <div class="font-semibold text-slate-800">Order Terakhir Pembeli Ini:</div>
                        @foreach($customerTransactions as $ct)
                            <div class="flex flex-wrap items-center justify-between gap-2 bg-slate-50 px-3 py-1.5 rounded-lg border border-slate-200">
                                <div>
                                    <a href="{{ route('admin.transactions.index', ['search' => $ct->invoice_no]) }}" class="font-mono font-semibold text-indigo-600 hover:underline">{{ $ct->invoice_no }}</a>
                                    <span class="mx-1">·</span>
                                    <span>{{ $ct->product_code }} ({{ $ct->formattedAccountLabel() }})</span>
                                </div>
                                <div class="flex items-center gap-1.5">
                                    <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold {{ $ct->payment_status === 'PAID' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-700' }}">{{ $ct->payment_status }}</span>
                                    <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold {{ $ct->order_status === 'SUCCESS' ? 'bg-emerald-100 text-emerald-700' : ($ct->order_status === 'FAILED' ? 'bg-rose-100 text-rose-700' : 'bg-amber-100 text-amber-700') }}">{{ $ct->order_status }}</span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        @else
            <div class="text-slate-400 text-sm py-16 text-center">Pilih salah satu percakapan di sebelah kiri.</div>
        @endif
    </div>
</div>

<script>
    const sessionSearch = document.getElementById('inbox-session-search');
    if (sessionSearch) {
        sessionSearch.addEventListener('input', () => {
            const q = sessionSearch.value.trim().toLowerCase();
            document.querySelectorAll('[data-session-item]').forEach((item) => {
                const hay = item.getAttribute('data-search') || '';
                item.classList.toggle('hidden', q !== '' && !hay.includes(q));
            });
        });
    }

    const replyInput = document.getElementById('admin-reply-input');
    document.querySelectorAll('[data-quick-reply]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (!replyInput) return;
            replyInput.value = btn.getAttribute('data-quick-reply') || '';
            replyInput.focus();
        });
    });
</script>
@endsection
