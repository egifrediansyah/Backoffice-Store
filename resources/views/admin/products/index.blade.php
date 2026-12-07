@extends('layouts.admin')

@section('title', 'Game & Produk')

@section('content')
@php $canManage = auth()->user()?->hasPermission('products.manage'); @endphp

<div class="flex flex-wrap justify-between items-center gap-4 mb-5">
    <div>
        <h2 class="text-2xl font-bold text-slate-900">Master Game &amp; Produk TokoVoucher</h2>
        <p class="text-xs text-slate-500 mt-1">Kelola katalog Mobile Legends &amp; semua kategori game/voucher lain (untuk Bot WA maupun Web Nuxt).</p>
    </div>
    @if(!empty($balanceInfo['ok']))
        <div class="flex items-center gap-2">
            <div class="px-4 py-2 rounded-xl bg-emerald-50 border border-emerald-200 text-sm">
                <span class="text-slate-500">Saldo TokoVoucher:</span>
                <span class="font-bold text-emerald-700">Rp {{ number_format($balanceInfo['balance'], 0, ',', '.') }}</span>
            </div>
            @if(auth()->user()?->hasPermission('deposit'))
                <a href="{{ route('admin.deposit.index') }}" class="px-3.5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold">
                    + Topup Saldo
                </a>
            @endif
        </div>
    @endif
</div>

@if($canManage)
    {{-- Panel Sinkronisasi Katalog --}}
    <div class="bg-white rounded-2xl shadow-sm border border-indigo-100 p-5 mb-5">
        <div class="flex flex-wrap justify-between items-start gap-2 mb-3">
            <div>
                <h3 class="font-semibold text-sm text-slate-900">Sinkronisasi Produk dari TokoVoucher</h3>
                <p class="text-xs text-slate-500">Tarik katalog game/voucher dari TokoVoucher atau perbarui harga &amp; status produk yang sudah ada. Game baru diset <em>Web Saja</em> dulu agar bisa kamu naikkan ke Bot WA dengan 1 klik.</p>
            </div>
        </div>
        <form method="POST" action="{{ route('admin.products.sync-tokovoucher') }}" class="grid grid-cols-1 md:grid-cols-6 gap-3 text-sm items-end">
            @csrf
            <div class="md:col-span-2">
                <label class="block text-xs text-slate-500 mb-1">Mode Sinkronisasi</label>
                <select name="scope" id="sync-scope-select" class="w-full border border-slate-200 rounded-xl px-3 py-1.5 bg-white">
                    <option value="existing_only" selected>🔄 Update Harga &amp; Status Produk Tersimpan</option>
                    <option value="operator">🎮 Tarik 1 Game / Brand Pilihan</option>
                    <option value="all_catalog">🌐 Tarik Semua Katalog TokoVoucher</option>
                </select>
            </div>
            @php
                $popularRegex = '/mobile\s*legends|free\s*fire|pubg|honor\s*of\s*kings|genshin|valorant|call\s*of\s*duty|arena\s*of\s*valor|roblox|honkai|magic\s*chess|blood\s*strike/i';
                $ppobRegex = '/^(?:ACT\s|TELKOMSEL|INDOSAT|XL\b|AXIS|TRI\b|THREE|SMARTFREN|BY\.?U|AIS|ASURANSI|PLN|PDAM|BPJS|PASCABAYAR|ASTRAPAY|GOPAY|OVO|DANA|SHOPEEPAY|LINKAJA|ISAKU|SAKUKU|E-?MONEY|TAPCASH|BRIZZI|FLAZZ|MAXIM|GRAB|GOJEK|MULTIFINANCE|CICILAN|PBB|SAMSAT|TV\s*KABEL|WIFI)/i';
                $groupedOperators = [
                    'popular' => [],
                    'games' => [],
                    'ppob' => [],
                ];
                foreach ($remoteOperators as $op) {
                    if (preg_match($popularRegex, $op['nama']) === 1) {
                        $groupedOperators['popular'][] = $op;
                    } elseif (preg_match($ppobRegex, $op['nama']) === 1) {
                        $groupedOperators['ppob'][] = $op;
                    } else {
                        $groupedOperators['games'][] = $op;
                    }
                }
            @endphp
            <div id="sync-operator-wrapper" class="hidden md:col-span-2 relative">
                <label class="block text-xs text-slate-500 mb-1">Pilih Game / Brand TokoVoucher</label>
                <input type="hidden" name="operator_id" id="sync-operator-id" value="">
                <div class="relative">
                    <input type="text"
                           id="sync-operator-search"
                           autocomplete="off"
                           placeholder="🔍 Cari atau pilih game (mis. PUBG, MLBB, FF)..."
                           class="w-full border border-slate-200 rounded-xl pl-3 pr-8 py-1.5 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                    <button type="button" id="sync-operator-clear" class="hidden absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 text-xs px-1" title="Hapus pilihan">✕</button>
                </div>
                <div id="sync-operator-dropdown" class="hidden absolute z-30 left-0 right-0 mt-1 bg-white border border-slate-200 rounded-xl shadow-xl max-h-72 overflow-y-auto text-xs">
                    @foreach([
                        'popular' => '⭐ Game Populer',
                        'games' => '🎮 Game & Voucher Lainnya',
                        'ppob' => '📱 Pulsa, Data & PPOB',
                    ] as $groupKey => $groupLabel)
                        @if(count($groupedOperators[$groupKey]) > 0)
                            <div class="operator-group" data-group="{{ $groupKey }}">
                                <div class="sticky top-0 bg-slate-100/95 backdrop-blur px-3 py-1.5 font-semibold text-slate-600 border-b border-slate-200">
                                    {{ $groupLabel }}
                                </div>
                                @foreach($groupedOperators[$groupKey] as $op)
                                    <button type="button"
                                            class="operator-option w-full text-left px-3 py-2 hover:bg-indigo-50 flex items-center justify-between gap-2 border-b border-slate-50"
                                            data-id="{{ $op['id'] }}"
                                            data-name="{{ $op['nama'] }}"
                                            data-search="{{ mb_strtolower($op['nama']) }}">
                                        <span class="font-medium text-slate-800">{{ $op['nama'] }}</span>
                                        @if($op['status'] !== 1)
                                            <span class="px-1.5 py-0.5 rounded bg-rose-100 text-rose-700 text-[10px] font-semibold">Gangguan</span>
                                        @endif
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    @endforeach
                    <div id="sync-operator-empty" class="hidden px-3 py-4 text-center text-slate-400">
                        Game / brand tidak ditemukan.
                    </div>
                </div>
            </div>
            <div>
                <label class="block text-xs text-slate-500 mb-1">Aturan Margin</label>
                <select name="margin_mode" id="margin-mode-select" class="w-full border border-slate-200 rounded-xl px-3 py-1.5 bg-white">
                    <option value="tiered">Bertingkat + Bulat Rp100</option>
                    <option value="flat">Margin Flat (Rp)</option>
                </select>
            </div>
            <div id="flat-margin-wrapper" class="hidden">
                <label class="block text-xs text-slate-500 mb-1">Margin Flat</label>
                <div class="flex items-center border border-slate-200 rounded-xl overflow-hidden bg-white">
                    <span class="px-2.5 py-1.5 bg-slate-50 text-slate-500 text-xs border-r">Rp</span>
                    <input type="text" inputmode="numeric" name="margin" value="2.000" data-currency class="w-full px-2.5 py-1.5 focus:outline-none">
                </div>
            </div>
            <div class="space-y-1.5 text-xs text-slate-600">
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" name="overwrite_sell_price" value="1" checked>
                    <span>Update harga jual sesuai aturan</span>
                </label>
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" name="only_popular" id="sync-only-popular" value="1">
                    <span>Hanya aktifkan item populer / biasa dibeli user</span>
                </label>
            </div>
            <div>
                <button class="w-full px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-semibold">Sync TokoVoucher</button>
            </div>
        </form>
    </div>

    {{-- Tambah Produk Manual --}}
    <details class="bg-white rounded-2xl shadow-sm border border-slate-200 px-5 py-3.5 mb-5">
        <summary class="cursor-pointer font-semibold text-sm text-slate-800 select-none">
            + Tambah Produk Manual Baru
        </summary>
        <form method="POST" action="{{ route('admin.products.store') }}" class="grid grid-cols-2 md:grid-cols-8 gap-3 text-sm mt-4 pt-3 border-t">
            @csrf
            <input type="text" name="operator_name" value="Mobile Legends" placeholder="Game/Brand" class="border rounded-xl px-3 py-1.5">
            <input type="text" name="code" placeholder="Kode Lokal" required class="border rounded-xl px-3 py-1.5">
            <input type="text" name="provider_code" placeholder="Kode TokoVoucher" required class="border rounded-xl px-3 py-1.5">
            <input type="text" name="name" placeholder="Nama Produk" required class="border rounded-xl px-3 py-1.5 md:col-span-2">
            <select name="category" class="border rounded-xl px-3 py-1.5">
                <option value="diamond">Diamond / Currency</option>
                <option value="membership">Membership / Pass</option>
                <option value="first_topup">First Top Up</option>
                <option value="voucher">Voucher / Redeem</option>
                <option value="pulsa_data">Pulsa &amp; Data</option>
                <option value="ppob_ewallet">E-Wallet / PPOB</option>
            </select>
            <div class="flex items-center border rounded-xl overflow-hidden bg-white">
                <span class="px-2 py-1.5 bg-slate-50 text-slate-500 text-xs border-r">Rp</span>
                <input type="text" inputmode="numeric" name="cost_price" placeholder="Modal" required data-currency class="w-full px-2 py-1.5 focus:outline-none">
            </div>
            <div class="flex gap-2">
                <div class="flex items-center border rounded-xl overflow-hidden bg-white w-full">
                    <span class="px-2 py-1.5 bg-slate-50 text-slate-500 text-xs border-r">Rp</span>
                    <input type="text" inputmode="numeric" name="sell_price" placeholder="Otomatis" data-currency class="w-full px-2 py-1.5 focus:outline-none">
                </div>
                <button class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white font-medium shrink-0">Simpan</button>
            </div>
        </form>
    </details>
@endif

{{-- Filter Game/Brand + Region + Pencarian --}}
<div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 mb-4 space-y-3">
    <div class="flex flex-wrap items-center gap-1.5 text-xs">
        <span class="text-slate-500 font-semibold mr-1">Game / Brand:</span>
        <a href="{{ route('admin.products.index', array_filter(['category' => request('category'), 'status' => request('status'), 'search' => request('search'), 'bot' => request('bot')])) }}"
           class="px-2.5 py-1 rounded-full font-semibold {{ !request('operator') ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' }}">
            Semua ({{ $operatorStats->sum('total') }})
        </a>
        @foreach($operatorStats->take(12) as $opStat)
            <a href="{{ route('admin.products.index', array_filter(['operator' => $opStat->brand, 'status' => request('status'), 'search' => request('search')])) }}"
               class="px-2.5 py-1 rounded-full font-semibold {{ request('operator') === $opStat->brand ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200' }}">
                {{ $opStat->brand }} ({{ $opStat->active_total }}/{{ $opStat->total }})
            </a>
        @endforeach
    </div>

    <div class="flex flex-wrap items-center gap-1.5 text-xs">
        <span class="text-slate-500 font-medium mr-1">Filter Region Aktif:</span>
        <a href="{{ route('admin.products.index', array_filter(['operator' => request('operator'), 'category' => request('category'), 'status' => request('status'), 'search' => request('search'), 'bot' => request('bot')])) }}"
           class="px-2.5 py-1 rounded-full font-semibold {{ !request('region') ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' }}">
            Semua ({{ $activeRegionCounts->sum() }} aktif)
        </a>
        @foreach($activeRegionCounts as $reg => $total)
            <a href="{{ route('admin.products.index', array_filter(['operator' => request('operator'), 'region' => $reg, 'category' => request('category'), 'status' => request('status') ?: 'active', 'search' => request('search'), 'bot' => request('bot')])) }}"
               class="px-2.5 py-1 rounded-full font-semibold {{ request('region') === $reg ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200' }}">
                {{ $reg }} ({{ $total }})
            </a>
        @endforeach
    </div>

    <form method="GET" class="flex flex-wrap gap-2 text-xs">
        <input type="text" name="search" value="{{ request('search') }}" placeholder="Cari kode, nama produk, game..." class="border border-slate-200 rounded-xl px-3 py-1.5 bg-white w-56">
        <select name="operator" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white max-w-xs">
            <option value="">Semua Game / Brand</option>
            @foreach($operatorStats as $opStat)
                <option value="{{ $opStat->brand }}" @selected(request('operator') === $opStat->brand)>{{ $opStat->brand }} ({{ $opStat->total }})</option>
            @endforeach
        </select>
        <select name="region" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white">
            <option value="">Semua Region</option>
            @foreach(['ID', 'GLOBAL', 'MY', 'SG', 'PH', 'VN', 'TH', 'BR', 'RU', 'TR'] as $regOpt)
                <option value="{{ $regOpt }}" @selected(request('region') === $regOpt)>{{ $regOpt }}</option>
            @endforeach
        </select>
        <select name="category" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white">
            <option value="">Semua Kategori</option>
            @foreach($availableCategories as $catOpt)
                <option value="{{ $catOpt }}" @selected(request('category') === $catOpt)>{{ ucfirst(str_replace('_', ' ', $catOpt)) }}</option>
            @endforeach
        </select>
        <select name="status" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white">
            <option value="">Semua Status</option>
            <option value="active" @selected(request('status') === 'active')>Hanya Aktif</option>
            <option value="inactive" @selected(request('status') === 'inactive')>Hanya Nonaktif</option>
            <option value="supplier_down" @selected(request('status') === 'supplier_down')>Gangguan Supplier</option>
        </select>
        <select name="bot" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white">
            <option value="">Bot WA &amp; Web</option>
            <option value="bot_only" @selected(request('bot') === 'bot_only')>Tampil di Bot WA</option>
            <option value="web_only" @selected(request('bot') === 'web_only')>Web Saja</option>
        </select>
        <button class="px-3.5 py-1.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold">Terapkan Filter</button>
        @if(request()->hasAny(['search', 'operator', 'region', 'category', 'status', 'bot']))
            <a href="{{ route('admin.products.index') }}" class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium">Reset</a>
        @endif
    </form>
</div>

@if($canManage)
    {{-- Toolbar Auto-Kurasi & Aksi Massal --}}
    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 px-4 py-2.5 mb-3 flex flex-wrap items-center justify-between gap-3 text-xs">
        <form id="bulk-form" method="POST" action="{{ route('admin.products.bulk-action') }}" class="flex flex-wrap items-center gap-2">
            @csrf
            <input type="hidden" name="search" value="{{ request('search') }}">
            <input type="hidden" name="operator" value="{{ request('operator') }}">
            <input type="hidden" name="region" value="{{ request('region') }}">
            <input type="hidden" name="category" value="{{ request('category') }}">
            <input type="hidden" name="status" value="{{ request('status') }}">
            <input type="hidden" name="bot" value="{{ request('bot') }}">
            <span class="font-semibold text-slate-700">Aksi Massal:</span>
            <span id="bulk-selected-count" class="px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-700 font-bold">0 dipilih</span>
            <select name="action" required class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white">
                <option value="">-- Pilih Aksi Massal --</option>
                <option value="activate">✅ Aktifkan Produk Terpilih</option>
                <option value="deactivate">⏸️ Nonaktifkan Produk Terpilih</option>
                <option value="show_in_bot">🤖 Tampilkan di Bot WA</option>
                <option value="hide_from_bot">🌐 Sembunyikan dari Bot WA (Web Saja)</option>
                <option value="reprice_tiered">💰 Terapkan Margin Bertingkat Otomatis</option>
            </select>
            <label class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium cursor-pointer" title="Jika dicentang, aksi diterapkan ke seluruh halaman yang cocok dengan filter">
                <input type="checkbox" name="apply_filtered" value="1">
                <span>Semua {{ number_format($products->total(), 0, ',', '.') }} hasil filter</span>
            </label>
            <button class="px-3.5 py-1.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-semibold">Terapkan</button>
        </form>

        <div class="flex flex-wrap items-center gap-2">
            @if(request('operator'))
                <form method="POST" action="{{ route('admin.products.bulk-action') }}" onsubmit="return confirm('Sembunyikan SEMUA produk {{ request('operator') }} dari Bot WA (Web Saja)?')">
                    @csrf
                    <input type="hidden" name="apply_filtered" value="1">
                    <input type="hidden" name="operator" value="{{ request('operator') }}">
                    <input type="hidden" name="action" value="hide_from_bot">
                    <button class="px-3 py-1.5 rounded-xl bg-slate-200 hover:bg-slate-300 text-slate-800 font-semibold">
                        🌐 Matikan {{ request('operator') }} di Bot WA
                    </button>
                </form>
                <form method="POST" action="{{ route('admin.products.bulk-action') }}" onsubmit="return confirm('Tampilkan SEMUA produk {{ request('operator') }} yang aktif ke Bot WA?')">
                    @csrf
                    <input type="hidden" name="apply_filtered" value="1">
                    <input type="hidden" name="operator" value="{{ request('operator') }}">
                    <input type="hidden" name="status" value="active">
                    <input type="hidden" name="action" value="show_in_bot">
                    <button class="px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-semibold">
                        🤖 Naikkan {{ request('operator') }} Aktif ke Bot WA
                    </button>
                </form>
            @endif
            <form method="POST" action="{{ route('admin.products.auto-curate') }}" onsubmit="return confirm('Otomatis aktifkan hanya item yang pernah dibeli user / populer dan nonaktifkan item lain untuk {{ request('operator') ?: 'SEMUA GAME' }}?')">
                @csrf
                <input type="hidden" name="operator" value="{{ request('operator') }}">
                <button class="px-3.5 py-1.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-semibold shadow-sm">
                    ⭐ Auto-Centang Item Biasa Dibeli User{{ request('operator') ? ' ('.request('operator').')' : '' }}
                </button>
            </form>
        </div>
    </div>
@endif

<div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-x-auto">
    <table class="w-full text-sm text-left">
        <thead class="bg-slate-50 text-xs text-slate-500 border-b border-slate-200">
            <tr>
                @if($canManage)
                    <th class="p-3 w-8 text-center">
                        <input type="checkbox" id="bulk-select-all" title="Pilih semua di halaman ini">
                    </th>
                @endif
                <th class="p-3">Game / Kode</th>
                <th class="p-3">Region &amp; Kategori</th>
                <th class="p-3">Kode TokoVoucher</th>
                <th class="p-3">Nama Produk</th>
                <th class="p-3">Modal</th>
                <th class="p-3">Harga Jual</th>
                <th class="p-3">Profit</th>
                <th class="p-3">Status Supplier</th>
                <th class="p-3 text-center">Bot WA</th>
                <th class="p-3 text-center">Aktif</th>
                @if($canManage)
                    <th class="p-3">Aksi</th>
                @endif
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @forelse($products as $product)
                @php
                    $profit = $product->sell_price - $product->cost_price;
                    $catBadge = match ($product->category) {
                        'membership' => 'bg-purple-100 text-purple-700',
                        'first_topup' => 'bg-amber-100 text-amber-800',
                        'voucher' => 'bg-emerald-100 text-emerald-700',
                        default => 'bg-sky-100 text-sky-700',
                    };
                @endphp
                <tr class="{{ $product->is_active ? '' : 'bg-slate-50/80 opacity-70' }}">
                    @if($canManage)
                        <td class="p-3 text-center">
                            <input type="checkbox" name="product_ids[]" value="{{ $product->id }}" form="bulk-form" class="bulk-item-checkbox">
                        </td>
                    @endif
                    <td class="p-3 space-y-0.5">
                        <div class="text-[11px] font-semibold text-indigo-700">{{ $product->operator_name ?: 'Mobile Legends' }}</div>
                        <div class="font-mono text-xs font-bold text-slate-900">{{ $product->code }}</div>
                        @if(($product->paid_orders_count ?? 0) > 0)
                            <div>
                                <span class="inline-block px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-semibold">🔥 Dibeli {{ $product->paid_orders_count }}x</span>
                            </div>
                        @endif
                        @if($product->jenis_name)
                            <div class="text-[10px] text-slate-400 truncate max-w-[140px]" title="{{ $product->jenis_name }}">{{ $product->jenis_name }}</div>
                        @endif
                    </td>
                    <td class="p-3 space-y-1">
                        <div>
                            <span class="px-2 py-0.5 rounded text-[11px] font-semibold {{ ($product->region ?? 'ID') === 'ID' ? 'bg-indigo-100 text-indigo-700' : 'bg-amber-100 text-amber-800' }}">{{ $product->region ?? 'ID' }}</span>
                        </div>
                        <div>
                            <span class="px-1.5 py-0.5 rounded text-[10px] font-medium {{ $catBadge }}">{{ $product->category }}</span>
                        </div>
                    </td>
                    @if($canManage)
                        <form method="POST" action="{{ route('admin.products.update', $product) }}">
                            @csrf
                            @method('PUT')
                            <td class="p-3"><input type="text" name="provider_code" value="{{ $product->provider_code }}" class="border rounded-lg px-2 py-1 text-xs w-28"></td>
                            <td class="p-3"><input type="text" name="name" value="{{ $product->name }}" class="border rounded-lg px-2 py-1 text-xs w-52"></td>
                            <td class="p-3 whitespace-nowrap text-xs font-medium text-slate-700">
                                Rp {{ number_format($product->cost_price, 0, ',', '.') }}
                            </td>
                            <td class="p-3">
                                <div class="flex items-center border rounded-lg overflow-hidden bg-white w-32">
                                    <span class="px-2 py-1 bg-slate-50 text-slate-500 text-xs border-r">Rp</span>
                                    <input type="text" inputmode="numeric" name="sell_price" value="{{ number_format($product->sell_price, 0, ',', '.') }}" data-currency class="px-2 py-1 text-xs w-full focus:outline-none text-right">
                                </div>
                            </td>
                            <td class="p-3 whitespace-nowrap text-xs font-semibold {{ $profit >= 0 ? 'text-emerald-600' : 'text-rose-600' }}">
                                {{ $profit >= 0 ? '+' : '-' }}Rp {{ number_format(abs($profit), 0, ',', '.') }}
                            </td>
                            <td class="p-3">
                                @if($product->supplier_active)
                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                        Aktif
                                    </span>
                                @else
                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-rose-50 text-rose-700 border border-rose-200">
                                        <span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span>
                                        Gangguan
                                    </span>
                                @endif
                            </td>
                            <td class="p-3 text-center">
                                <input type="hidden" name="show_in_bot" value="0">
                                <input type="checkbox" name="show_in_bot" value="1" @checked($product->show_in_bot) title="Tampilkan di Bot WA">
                            </td>
                            <td class="p-3 text-center space-y-1">
                                <input type="checkbox" name="is_active" value="1" @checked($product->is_active)>
                                @if(! $product->is_active && $product->disabled_by_admin)
                                    <div class="text-[10px] font-medium text-slate-500">Nonaktif Manual</div>
                                @endif
                            </td>
                            <td class="p-3"><button class="px-3 py-1 rounded-lg bg-slate-800 hover:bg-slate-900 text-white text-xs font-medium">Update</button></td>
                        </form>
                    @else
                        <td class="p-3 font-mono text-xs">{{ $product->provider_code }}</td>
                        <td class="p-3 text-xs">{{ $product->name }}</td>
                        <td class="p-3 whitespace-nowrap text-xs font-medium text-slate-700">Rp {{ number_format($product->cost_price, 0, ',', '.') }}</td>
                        <td class="p-3 whitespace-nowrap text-xs font-semibold">Rp {{ number_format($product->sell_price, 0, ',', '.') }}</td>
                        <td class="p-3 whitespace-nowrap text-xs font-semibold {{ $profit >= 0 ? 'text-emerald-600' : 'text-rose-600' }}">
                            {{ $profit >= 0 ? '+' : '-' }}Rp {{ number_format(abs($profit), 0, ',', '.') }}
                        </td>
                        <td class="p-3">
                            <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $product->supplier_active ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700' }}">
                                {{ $product->supplier_active ? 'Aktif' : 'Gangguan' }}
                            </span>
                        </td>
                        <td class="p-3 text-center text-xs">{{ $product->show_in_bot ? 'Ya' : 'Web' }}</td>
                        <td class="p-3 text-center text-xs">{{ $product->is_active ? 'Aktif' : 'Nonaktif' }}</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="12" class="p-8 text-center text-slate-400">Tidak ada produk yang cocok dengan filter.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="mt-4">{{ $products->links() }}</div>

<script>
    document.querySelectorAll('[data-currency]').forEach((input) => {
        input.addEventListener('input', () => {
            const digits = input.value.replace(/\D/g, '');
            input.value = digits ? new Intl.NumberFormat('id-ID').format(Number(digits)) : '';
        });
    });

    const marginModeSelect = document.getElementById('margin-mode-select');
    const flatMarginWrapper = document.getElementById('flat-margin-wrapper');
    if (marginModeSelect && flatMarginWrapper) {
        const toggleMarginInput = () => {
            flatMarginWrapper.classList.toggle('hidden', marginModeSelect.value !== 'flat');
        };
        marginModeSelect.addEventListener('change', toggleMarginInput);
        toggleMarginInput();
    }

    const scopeSelect = document.getElementById('sync-scope-select');
    const operatorWrapper = document.getElementById('sync-operator-wrapper');
    const onlyPopularCheckbox = document.getElementById('sync-only-popular');
    const operatorHiddenId = document.getElementById('sync-operator-id');
    const operatorSearchInput = document.getElementById('sync-operator-search');
    const operatorDropdown = document.getElementById('sync-operator-dropdown');
    const operatorClearBtn = document.getElementById('sync-operator-clear');
    const operatorEmptyMsg = document.getElementById('sync-operator-empty');

    if (scopeSelect && operatorWrapper) {
        const toggleOp = () => {
            operatorWrapper.classList.toggle('hidden', scopeSelect.value !== 'operator');
            if (onlyPopularCheckbox) {
                onlyPopularCheckbox.checked = ['operator', 'all_catalog'].includes(scopeSelect.value);
            }
        };
        scopeSelect.addEventListener('change', toggleOp);
        toggleOp();
    }

    if (operatorSearchInput && operatorDropdown && operatorHiddenId) {
        const optionButtons = Array.from(operatorDropdown.querySelectorAll('.operator-option'));
        const groups = Array.from(operatorDropdown.querySelectorAll('.operator-group'));

        const filterOperators = (term) => {
            const needle = term.trim().toLowerCase();
            let visibleTotal = 0;

            groups.forEach((group) => {
                let visibleInGroup = 0;
                group.querySelectorAll('.operator-option').forEach((btn) => {
                    const match = needle === '' || btn.dataset.search.includes(needle);
                    btn.classList.toggle('hidden', !match);
                    if (match) {
                        visibleInGroup++;
                        visibleTotal++;
                    }
                });
                group.classList.toggle('hidden', visibleInGroup === 0);
            });

            if (operatorEmptyMsg) {
                operatorEmptyMsg.classList.toggle('hidden', visibleTotal > 0);
            }
        };

        operatorSearchInput.addEventListener('focus', () => {
            operatorDropdown.classList.remove('hidden');
            filterOperators(operatorHiddenId.value ? '' : operatorSearchInput.value);
        });

        operatorSearchInput.addEventListener('input', () => {
            operatorHiddenId.value = '';
            if (operatorClearBtn) {
                operatorClearBtn.classList.toggle('hidden', operatorSearchInput.value === '');
            }
            operatorDropdown.classList.remove('hidden');
            filterOperators(operatorSearchInput.value);
        });

        optionButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                operatorHiddenId.value = btn.dataset.id;
                operatorSearchInput.value = btn.dataset.name;
                operatorDropdown.classList.add('hidden');
                if (operatorClearBtn) {
                    operatorClearBtn.classList.remove('hidden');
                }
            });
        });

        if (operatorClearBtn) {
            operatorClearBtn.addEventListener('click', () => {
                operatorHiddenId.value = '';
                operatorSearchInput.value = '';
                operatorClearBtn.classList.add('hidden');
                filterOperators('');
                operatorSearchInput.focus();
            });
        }

        document.addEventListener('click', (e) => {
            if (!operatorWrapper.contains(e.target)) {
                operatorDropdown.classList.add('hidden');
            }
        });
    }

    const selectAll = document.getElementById('bulk-select-all');
    const itemBoxes = document.querySelectorAll('.bulk-item-checkbox');
    const countBadge = document.getElementById('bulk-selected-count');
    const updateBulkCount = () => {
        if (!countBadge) return;
        const selected = Array.from(itemBoxes).filter((cb) => cb.checked).length;
        countBadge.textContent = `${selected} dipilih`;
    };
    if (selectAll) {
        selectAll.addEventListener('change', () => {
            itemBoxes.forEach((cb) => { cb.checked = selectAll.checked; });
            updateBulkCount();
        });
    }
    itemBoxes.forEach((cb) => cb.addEventListener('change', updateBulkCount));
</script>
@endsection
