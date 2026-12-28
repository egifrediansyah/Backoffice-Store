<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'MLBB Bot Backoffice')</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-100 text-slate-800 min-h-screen flex @hasSection('responsive-admin-nav') flex-col lg:flex-row @endif">
    @hasSection('responsive-admin-nav')
        <div class="bg-slate-900 px-4 py-3 text-white lg:hidden">
            <button type="button" id="admin-mobile-menu" aria-controls="admin-sidebar" aria-expanded="false" class="rounded-lg border border-slate-600 px-3 py-2 text-sm font-semibold">
                Menu Backoffice
            </button>
        </div>
    @endif
    <aside id="admin-sidebar" class="bg-slate-900 text-slate-100 flex-col shrink-0 @hasSection('responsive-admin-nav') hidden lg:flex lg:w-64 @else flex w-64 @endif">
        @php $currentUser = auth()->user(); @endphp
        <div class="p-5 border-b border-slate-800">
            <h1 class="font-bold text-lg tracking-tight">{{ \App\Models\AppSetting::getValue('store_name', (string) config('app.name', 'MYSTRÉ Store')) }}</h1>
            <p class="text-xs text-slate-400">WA Gateway · QRIS · VIPayment</p>
        </div>
        <nav class="flex-1 p-3 space-y-4 text-sm overflow-y-auto">
            <div class="space-y-1">
                <div class="px-3 text-[10px] font-bold uppercase tracking-wider text-slate-500">Operasional</div>
                @if($currentUser?->hasPermission('dashboard'))
                    <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-2.5 px-3 py-2 rounded-xl {{ request()->routeIs('admin.dashboard') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                        <span>📊</span><span>Dashboard</span>
                    </a>
                @endif
                @if($currentUser?->hasPermission('transactions.view'))
                    <a href="{{ route('admin.transactions.index') }}" class="flex items-center justify-between px-3 py-2 rounded-xl {{ request()->routeIs('admin.transactions.*') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                        <span class="flex items-center gap-2.5"><span>🧾</span><span>Transaksi</span></span>
                        <span id="nav-trx-badge" class="hidden px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-amber-500 text-slate-950"></span>
                    </a>
                @endif
                @if($currentUser?->hasPermission('inbox'))
                    <a href="{{ route('admin.inbox.index') }}" class="flex items-center justify-between px-3 py-2 rounded-xl {{ request()->routeIs('admin.inbox.*') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                        <span class="flex items-center gap-2.5"><span>💬</span><span>Live Inbox WA</span></span>
                        <span id="nav-paused-badge" class="hidden px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-rose-500 text-white"></span>
                    </a>
                @endif
            </div>

            @if($currentUser?->hasPermission('products.view') || $currentUser?->hasPermission('deposit'))
                <div class="space-y-1">
                    <div class="px-3 text-[10px] font-bold uppercase tracking-wider text-slate-500">Katalog &amp; Supplier</div>
                    @if($currentUser?->hasPermission('products.view'))
                        <a href="{{ route('admin.products.index') }}" class="flex items-center gap-2.5 px-3 py-2 rounded-xl {{ request()->routeIs('admin.products.*') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                            <span>💎</span><span>Game &amp; Produk</span>
                        </a>
                    @endif
                    @if($currentUser?->hasPermission('deposit'))
                        <a href="{{ route('admin.deposit.index') }}" class="flex items-center gap-2.5 px-3 py-2 rounded-xl {{ request()->routeIs('admin.deposit.*') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                            <span>💰</span><span>Saldo VIPayment</span>
                        </a>
                    @endif
                </div>
            @endif

            @if($currentUser?->hasPermission('reports') || $currentUser?->hasPermission('audit_logs') || $currentUser?->hasPermission('webhooks'))
                <div class="space-y-1">
                    <div class="px-3 text-[10px] font-bold uppercase tracking-wider text-slate-500">Laporan &amp; Log</div>
                    @if($currentUser?->hasPermission('reports'))
                        <a href="{{ route('admin.reports.index') }}" class="flex items-center gap-2.5 px-3 py-2 rounded-xl {{ request()->routeIs('admin.reports.*') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                            <span>📈</span><span>Akumulasi Bulanan</span>
                        </a>
                    @endif
                    @if($currentUser?->hasPermission('audit_logs'))
                        <a href="{{ route('admin.audit-logs.index') }}" class="flex items-center gap-2.5 px-3 py-2 rounded-xl {{ request()->routeIs('admin.audit-logs.*') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                            <span>🛡️</span><span>Audit Log Operator</span>
                        </a>
                    @endif
                    @if($currentUser?->hasPermission('webhooks'))
                        <a href="{{ route('admin.webhooks.index') }}" class="flex items-center gap-2.5 px-3 py-2 rounded-xl {{ request()->routeIs('admin.webhooks.*') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                            <span>🔌</span><span>Webhook Logs</span>
                        </a>
                    @endif
                </div>
            @endif

            @if($currentUser?->hasPermission('whatsapp') || $currentUser?->hasPermission('users.manage') || $currentUser?->hasPermission('settings'))
                <div class="space-y-1">
                    <div class="px-3 text-[10px] font-bold uppercase tracking-wider text-slate-500">Sistem &amp; Akses</div>
                    @if($currentUser?->hasPermission('whatsapp'))
                        <a href="{{ route('admin.whatsapp.index') }}" class="flex items-center gap-2.5 px-3 py-2 rounded-xl {{ request()->routeIs('admin.whatsapp.*') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                            <span>📱</span><span>WhatsApp Gateway</span>
                        </a>
                    @endif
                    @if($currentUser?->hasPermission('users.manage'))
                        <a href="{{ route('admin.users.index') }}" class="flex items-center gap-2.5 px-3 py-2 rounded-xl {{ request()->routeIs('admin.users.*') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                            <span>👥</span><span>User &amp; Role</span>
                        </a>
                    @endif
                    @if($currentUser?->hasPermission('settings'))
                        <a href="{{ route('admin.settings.index') }}" class="flex items-center gap-2.5 px-3 py-2 rounded-xl {{ request()->routeIs('admin.settings.*') ? 'bg-indigo-600 text-white font-semibold' : 'hover:bg-slate-800 text-slate-300' }}">
                            <span>⚙️</span><span>Pengaturan Toko</span>
                        </a>
                    @endif
                </div>
            @endif
        </nav>
        <div class="p-4 border-t border-slate-800 text-xs space-y-2">
            <div class="flex items-center justify-between text-[11px] text-emerald-400">
                <span>🔊 Suara Notif Otomatis</span>
            </div>
            <div class="grid grid-cols-2 gap-1.5">
                <button type="button" id="test-sound-chat" class="px-2 py-1.5 rounded bg-slate-800 hover:bg-slate-700 text-slate-200 text-[11px] font-medium">Test Pesan</button>
                <button type="button" id="test-sound-trx" class="px-2 py-1.5 rounded bg-slate-800 hover:bg-slate-700 text-slate-200 text-[11px] font-medium">Test Transaksi</button>
            </div>
            <div class="pt-1 space-y-0.5">
                <div class="flex items-center justify-between gap-1">
                    <span class="font-semibold text-slate-200 truncate">{{ $currentUser?->name }}</span>
                    <span class="px-1.5 py-0.5 rounded text-[10px] font-bold uppercase {{ $currentUser?->isOwner() ? 'bg-amber-500 text-slate-950' : 'bg-slate-700 text-slate-200' }}">
                        {{ $currentUser?->role ?? 'user' }}
                    </span>
                </div>
                <div class="text-slate-400 truncate">{{ $currentUser?->email }}</div>
            </div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="w-full text-left px-3 py-1.5 rounded bg-slate-800 hover:bg-slate-700 text-slate-200">Logout</button>
            </form>
        </div>
    </aside>

    <main id="admin-main-content" class="flex-1 min-w-0 overflow-x-auto @hasSection('responsive-admin-nav') p-3 sm:p-5 lg:p-6 @else p-6 @endif">
        @if(session('success'))
            <div class="mb-4 px-4 py-3 rounded-lg bg-emerald-100 text-emerald-800 text-sm">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="mb-4 px-4 py-3 rounded-lg bg-rose-100 text-rose-800 text-sm">{{ session('error') }}</div>
        @endif
        @if($errors->any())
            <div class="mb-4 px-4 py-3 rounded-lg bg-rose-100 text-rose-800 text-sm">
                <ul class="list-disc pl-5">
                    @foreach($errors->all() as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @yield('content')
    </main>

    <div id="live-toast" class="hidden fixed top-5 right-5 z-50 w-80 bg-slate-900 text-white p-4 rounded-2xl shadow-2xl border border-slate-700 text-xs">
        <div class="flex items-start justify-between gap-2">
            <div class="flex items-center gap-2 font-semibold text-sm">
                <span id="live-toast-dot" class="w-2.5 h-2.5 rounded-full bg-emerald-400 shrink-0"></span>
                <span id="live-toast-title">Notifikasi Baru</span>
            </div>
            <button type="button" id="live-toast-close" class="text-slate-400 hover:text-white text-base leading-none">&times;</button>
        </div>
        <p id="live-toast-text" class="text-slate-300 mt-1.5 leading-relaxed">Data terbaru tersedia.</p>
        <div class="mt-3 flex items-center gap-2">
            <a id="live-toast-link" href="#" class="hidden px-2.5 py-1 rounded-lg bg-indigo-600 hover:bg-indigo-500 text-white font-semibold">Lihat</a>
            <button type="button" id="live-toast-apply" class="hidden px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white font-semibold">Terapkan</button>
        </div>
    </div>

    <script>
        (() => {
            const liveStateUrl = @json(route('admin.live-state'));
            const routes = {
                transactions: @json(route('admin.transactions.index')),
                inbox: @json(route('admin.inbox.index')),
                products: @json(route('admin.products.index')),
                deposit: @json(route('admin.deposit.index')),
                webhooks: @json(route('admin.webhooks.index')),
            };
            const mainEl = document.getElementById('admin-main-content');
            const trxBadge = document.getElementById('nav-trx-badge');
            const pausedBadge = document.getElementById('nav-paused-badge');
            const toastEl = document.getElementById('live-toast');
            const toastDot = document.getElementById('live-toast-dot');
            const toastTitle = document.getElementById('live-toast-title');
            const toastText = document.getElementById('live-toast-text');
            const toastLink = document.getElementById('live-toast-link');
            const toastApply = document.getElementById('live-toast-apply');
            const toastClose = document.getElementById('live-toast-close');
            const testSoundChatBtn = document.getElementById('test-sound-chat');
            const testSoundTrxBtn = document.getElementById('test-sound-trx');

            let prevState = null;
            let pendingRefresh = false;
            let isFetching = false;
            let toastTimer = null;
            let audioUnlocked = false;

            const buildWavDataUrl = (notes, harmonic = true) => {
                const sampleRate = 22050;
                const gapSec = 0.035;
                let totalSamples = 0;
                notes.forEach(([, dur]) => {
                    totalSamples += Math.floor((dur + gapSec) * sampleRate);
                });

                const buffer = new ArrayBuffer(44 + totalSamples * 2);
                const view = new DataView(buffer);
                const writeStr = (offset, str) => {
                    for (let i = 0; i < str.length; i++) {
                        view.setUint8(offset + i, str.charCodeAt(i));
                    }
                };

                writeStr(0, 'RIFF');
                view.setUint32(4, 36 + totalSamples * 2, true);
                writeStr(8, 'WAVE');
                writeStr(12, 'fmt ');
                view.setUint32(16, 16, true);
                view.setUint16(20, 1, true);
                view.setUint16(22, 1, true);
                view.setUint32(24, sampleRate, true);
                view.setUint32(28, sampleRate * 2, true);
                view.setUint16(32, 2, true);
                view.setUint16(34, 16, true);
                writeStr(36, 'data');
                view.setUint32(40, totalSamples * 2, true);

                let sampleOffset = 0;
                notes.forEach(([freq, dur]) => {
                    const noteSamples = Math.floor(dur * sampleRate);
                    const totalNoteSamples = Math.floor((dur + gapSec) * sampleRate);

                    for (let i = 0; i < totalNoteSamples; i++) {
                        let sample = 0;
                        if (i < noteSamples) {
                            const t = i / sampleRate;
                            const attack = Math.min(1, t / 0.012);
                            const decay = Math.exp(-3.8 * (t / dur));
                            const env = attack * decay;
                            const fundamental = Math.sin(2 * Math.PI * freq * t);
                            const overtones = harmonic
                                ? (0.35 * Math.sin(2 * Math.PI * freq * 2 * t) + 0.15 * Math.sin(2 * Math.PI * freq * 3 * t))
                                : 0;
                            sample = Math.max(-1, Math.min(1, (fundamental + overtones) * 0.65 * env));
                        }
                        view.setInt16(44 + (sampleOffset + i) * 2, Math.round(sample * 32767), true);
                    }
                    sampleOffset += totalNoteSamples;
                });

                const blob = new Blob([buffer], { type: 'audio/wav' });
                return URL.createObjectURL(blob);
            };

            const soundUrls = {
                chat: buildWavDataUrl([[987.77, 0.16], [1318.51, 0.32]], false),
                trx_new: buildWavDataUrl([[523.25, 0.11], [659.25, 0.11], [783.99, 0.11], [1046.5, 0.36]], true),
                trx_success: buildWavDataUrl([[659.25, 0.1], [987.77, 0.1], [1318.51, 0.12], [1567.98, 0.4]], true),
                trx_failed: buildWavDataUrl([[392.0, 0.22], [293.66, 0.36]], true),
                info: buildWavDataUrl([[880.0, 0.22]], false),
            };

            const markAudioUnlocked = () => {
                audioUnlocked = true;
            };

            if ('speechSynthesis' in window) {
                window.speechSynthesis.getVoices();
                window.speechSynthesis.onvoiceschanged = () => window.speechSynthesis.getVoices();
            }

            const speakNotice = (phrase) => {
                if (!phrase || !('speechSynthesis' in window)) return;
                try {
                    const synth = window.speechSynthesis;
                    const utter = new SpeechSynthesisUtterance(phrase);
                    utter.lang = 'id-ID';
                    utter.rate = 1.02;
                    utter.pitch = 1.0;
                    utter.volume = 1.0;
                    const voices = synth.getVoices();
                    const idVoice = voices.find((v) => v.lang && v.lang.toLowerCase().startsWith('id'))
                        || voices.find((v) => /damayanti|indonesia/i.test(v.name || ''));
                    if (idVoice) utter.voice = idVoice;
                    if (synth.speaking || synth.pending) {
                        synth.cancel();
                    }
                    synth.speak(utter);
                } catch {
                    // ignore speech errors
                }
            };

            const playEventAudio = (soundType, speechText = '') => {
                const url = soundUrls[soundType] || soundUrls.info;
                const audio = new Audio(url);
                audio.volume = 1.0;

                let spoke = false;
                const triggerVoice = () => {
                    if (spoke || !speechText) return;
                    spoke = true;
                    speakNotice(speechText);
                };

                audio.onended = triggerVoice;

                audio.play().then(() => {
                    markAudioUnlocked();
                }).catch(() => {});

                // Fallback voice trigger if audio duration finishes cleanly
                setTimeout(() => {
                    if (!spoke && audioUnlocked) {
                        triggerVoice();
                    }
                }, 750);
            };

            const silentUnlock = () => {
                if (audioUnlocked) return;
                const warmAudio = new Audio(soundUrls.info);
                warmAudio.volume = 0.001;
                warmAudio.play().then(() => markAudioUnlocked()).catch(() => {});
            };

            document.addEventListener('pointerdown', (e) => {
                if (audioUnlocked) return;
                if (e.target && (e.target.id === 'test-sound-chat' || e.target.id === 'test-sound-trx')) {
                    return;
                }
                silentUnlock();
            });
            document.addEventListener('keydown', silentUnlock);

            if (testSoundChatBtn) {
                testSoundChatBtn.addEventListener('click', () => {
                    markAudioUnlocked();
                    showPopup({
                        title: 'Tes Suara Pesan WA',
                        body: 'Suara ding-dong lembut + suara pemberitahuan chat masuk.',
                        dotClass: 'bg-emerald-400',
                    });
                    playEventAudio('chat', 'Ada pesan WhatsApp baru');
                });
            }

            if (testSoundTrxBtn) {
                testSoundTrxBtn.addEventListener('click', () => {
                    markAudioUnlocked();
                    showPopup({
                        title: 'Tes Suara Transaksi',
                        body: 'Nada fanfare kasir/koin + suara pemberitahuan transaksi.',
                        dotClass: 'bg-amber-400',
                    });
                    playEventAudio('trx_success', 'Ada transaksi baru, pembayaran diterima');
                });
            }

            const scrollChatToBottom = () => {
                const box = document.getElementById('chat-messages-box');
                if (box) {
                    box.scrollTop = box.scrollHeight;
                }
            };
            scrollChatToBottom();

            const showPopup = ({ title, body, link = null, linkLabel = 'Lihat', dotClass = 'bg-emerald-400', showApplyButton = false }) => {
                if (!toastEl || !toastTitle || !toastText || !toastApply || !toastLink || !toastDot) return;
                toastTitle.textContent = title;
                toastText.textContent = body;
                toastDot.className = `w-2.5 h-2.5 rounded-full shrink-0 ${dotClass}`;

                if (link) {
                    toastLink.href = link;
                    toastLink.textContent = linkLabel;
                    toastLink.classList.remove('hidden');
                } else {
                    toastLink.classList.add('hidden');
                }

                toastApply.classList.toggle('hidden', !showApplyButton);
                toastEl.classList.remove('hidden');

                if (toastTimer) clearTimeout(toastTimer);
                if (!showApplyButton) {
                    toastTimer = setTimeout(() => toastEl.classList.add('hidden'), 5000);
                }
            };

            if (toastClose && toastEl) {
                toastClose.addEventListener('click', () => toastEl.classList.add('hidden'));
            }

            const isUserInteracting = () => {
                if (!mainEl) return false;
                const active = document.activeElement;
                if (active && mainEl.contains(active) && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) {
                    return true;
                }
                if (mainEl.querySelector('details[open]')) {
                    return true;
                }
                for (const el of mainEl.querySelectorAll('input, textarea')) {
                    if (['text', 'number', 'search'].includes(el.type || 'text') && el.value !== el.defaultValue) {
                        return true;
                    }
                }
                return false;
            };

            const shouldRefreshCurrentPage = (prev, next) => {
                const path = window.location.pathname;
                if (path === '/admin') {
                    return prev.transactions_sig !== next.transactions_sig
                        || prev.chats_sig !== next.chats_sig
                        || prev.webhooks_sig !== next.webhooks_sig;
                }
                if (path.startsWith('/admin/transactions')) {
                    return prev.transactions_sig !== next.transactions_sig;
                }
                if (path.startsWith('/admin/inbox')) {
                    return prev.chats_sig !== next.chats_sig || prev.transactions_sig !== next.transactions_sig;
                }
                if (path === '/admin/products') {
                    return !document.getElementById('vpm-panel-manager') || document.getElementById('vpm-panel-manager').classList.contains('hidden')
                        ? prev.products_sig !== next.products_sig
                        : false;
                }
                if (path.startsWith('/admin/deposit')) {
                    return prev.deposits_sig !== next.deposits_sig;
                }
                if (path.startsWith('/admin/webhooks')) {
                    return prev.webhooks_sig !== next.webhooks_sig;
                }
                return false;
            };

            const buildNotificationInfo = (prev, next) => {
                const path = window.location.pathname;

                if (prev.transactions_sig !== next.transactions_sig) {
                    const trx = next.latest_trx;
                    const isNew = Number(next.transactions_count || 0) > Number(prev.transactions_count || 0);
                    let soundType = isNew ? 'trx_new' : 'trx_success';
                    let voice = isNew ? 'Ada transaksi baru masuk' : 'Status transaksi diperbarui';

                    if (trx?.order_status === 'FAILED') {
                        soundType = 'trx_failed';
                        voice = 'Perhatian, transaksi gagal';
                    } else if (trx?.order_status === 'SUCCESS') {
                        soundType = 'trx_success';
                        voice = 'Topup transaksi berhasil';
                    } else if (trx?.payment_status === 'PAID' && !isNew) {
                        soundType = 'trx_success';
                        voice = 'Pembayaran transaksi diterima';
                    }

                    return {
                        title: isNew ? 'Transaksi Baru Masuk' : 'Update Transaksi',
                        body: trx ? `${trx.invoice_no} (${trx.product_code}) · ${trx.payment_status} / ${trx.order_status}` : 'Ada transaksi baru atau status berubah.',
                        link: !path.startsWith('/admin/transactions') ? routes.transactions : null,
                        linkLabel: 'Buka Transaksi',
                        dotClass: 'bg-amber-400',
                        soundType,
                        voice,
                    };
                }
                if (Number(next.incoming_chat_max_id || 0) > Number(prev.incoming_chat_max_id || 0)) {
                    const chat = next.latest_chat;
                    return {
                        title: 'Pesan WhatsApp Baru',
                        body: chat ? `${chat.phone}: "${chat.preview}"` : 'Ada pesan WhatsApp baru masuk.',
                        link: !path.startsWith('/admin/inbox')
                            ? (chat ? `${routes.inbox}?phone=${encodeURIComponent(chat.phone)}` : routes.inbox)
                            : null,
                        linkLabel: 'Buka Inbox',
                        dotClass: 'bg-emerald-400',
                        soundType: 'chat',
                        voice: 'Ada pesan WhatsApp baru',
                    };
                }
                if (prev.products_sig !== next.products_sig) {
                    return {
                        title: 'Harga & Produk Diperbarui',
                        body: 'Katalog atau harga produk MLBB baru saja disinkronkan.',
                        link: !path.startsWith('/admin/products') ? routes.products : null,
                        linkLabel: 'Lihat Produk',
                        dotClass: 'bg-indigo-400',
                        soundType: 'info',
                        voice: 'Harga produk diperbarui',
                    };
                }
                if (prev.deposits_sig !== next.deposits_sig) {
                    return {
                        title: 'Update Deposit VIPayment',
                        body: 'Ada pembaruan data deposit saldo VIPayment.',
                        link: !path.startsWith('/admin/deposit') ? routes.deposit : null,
                        linkLabel: 'Buka Saldo',
                        dotClass: 'bg-emerald-400',
                        soundType: 'info',
                        voice: 'Update deposit VIPayment',
                    };
                }
                return null;
            };

            const refreshMainContent = async (popupInfo) => {
                if (!mainEl || isFetching) return;
                isFetching = true;
                try {
                    const res = await fetch(window.location.href, {
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Live-Refresh': '1' },
                        cache: 'no-store',
                    });
                    if (!res.ok) return;
                    const html = await res.text();
                    const doc = new DOMParser().parseFromString(html, 'text/html');
                    const freshMain = doc.getElementById('admin-main-content');
                    if (!freshMain) return;

                    const currentZones = mainEl.querySelectorAll('[data-live-zone]');
                    const freshZones = freshMain.querySelectorAll('[data-live-zone]');

                    if (currentZones.length > 0 && currentZones.length === freshZones.length) {
                        currentZones.forEach((zoneEl) => {
                            const key = zoneEl.getAttribute('data-live-zone');
                            const freshZone = freshMain.querySelector(`[data-live-zone="${key}"]`);
                            if (freshZone) {
                                zoneEl.innerHTML = freshZone.innerHTML;
                            }
                        });
                        scrollChatToBottom();
                        pendingRefresh = false;
                        if (popupInfo) showPopup(popupInfo);
                        return;
                    }

                    const prevScrollY = window.scrollY;
                    mainEl.innerHTML = freshMain.innerHTML;
                    mainEl.querySelectorAll('script').forEach((oldScript) => {
                        const newScript = document.createElement('script');
                        newScript.textContent = oldScript.textContent;
                        oldScript.replaceWith(newScript);
                    });

                    window.scrollTo(0, prevScrollY);
                    scrollChatToBottom();
                    pendingRefresh = false;
                    if (popupInfo) showPopup(popupInfo);
                } finally {
                    isFetching = false;
                }
            };

            if (toastApply) {
                toastApply.addEventListener('click', () => refreshMainContent({
                    title: 'Halaman Diperbarui',
                    body: 'Data terbaru sudah dimuat.',
                }));
            }

            const updateSidebarBadges = (state) => {
                if (trxBadge) {
                    const activeTotal = Number(state.unpaid_count || 0) + Number(state.processing_count || 0) + Number(state.failed_count || 0);
                    trxBadge.textContent = String(activeTotal);
                    trxBadge.classList.toggle('hidden', activeTotal <= 0);
                }
                if (pausedBadge) {
                    const paused = Number(state.paused_chats || 0);
                    pausedBadge.textContent = String(paused);
                    pausedBadge.classList.toggle('hidden', paused <= 0);
                }
            };

            const poll = async () => {
                if (document.hidden) return;
                try {
                    const res = await fetch(liveStateUrl, { cache: 'no-store' });
                    if (!res.ok) return;
                    const next = await res.json();
                    updateSidebarBadges(next);

                    if (!prevState) {
                        prevState = next;
                        return;
                    }

                    const pageChanged = shouldRefreshCurrentPage(prevState, next);
                    const anyChange = pageChanged
                        || prevState.transactions_sig !== next.transactions_sig
                        || prevState.chats_sig !== next.chats_sig
                        || prevState.products_sig !== next.products_sig
                        || prevState.deposits_sig !== next.deposits_sig;

                    const popupInfo = anyChange ? buildNotificationInfo(prevState, next) : null;
                    prevState = next;

                    if (popupInfo && popupInfo.soundType) {
                        playEventAudio(popupInfo.soundType, popupInfo.voice);
                    }

                    const hasPartialZones = Boolean(mainEl && mainEl.querySelector('[data-live-zone]'));

                    if (pageChanged) {
                        if (!hasPartialZones && isUserInteracting()) {
                            pendingRefresh = true;
                            if (popupInfo) showPopup({ ...popupInfo, showApplyButton: true });
                        } else {
                            await refreshMainContent(popupInfo);
                        }
                    } else if (anyChange && popupInfo) {
                        showPopup(popupInfo);
                    } else if (pendingRefresh && (hasPartialZones || !isUserInteracting())) {
                        await refreshMainContent({
                            title: 'Data Diperbarui',
                            body: 'Perubahan terbaru sudah diterapkan.',
                        });
                    }
                } catch {
                    // ignore transient network errors
                }
            };

            poll();
            setInterval(poll, 3000);
        })();
    </script>
</body>
</html>
