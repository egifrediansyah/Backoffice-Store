{{-- Filter Game/Brand + Region + Pencarian --}}
@php
    $categoryOptions = \App\Models\Product::CATEGORY_LABELS + $availableCategories
        ->mapWithKeys(fn ($category) => [$category => ucfirst(str_replace('_', ' ', $category))])->all();
@endphp
@if($canManage)
    <datalist id="local-product-region-options">
        @foreach($availableRegions->merge(['ID', 'GLOBAL', 'MY', 'SG', 'PH', 'VN', 'TH', 'BR', 'RU', 'TR'])->unique() as $regionOption)
            <option value="{{ $regionOption }}"></option>
        @endforeach
    </datalist>
@endif
<div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 mb-4 space-y-3">
    <div class="flex flex-wrap items-center gap-1.5 text-xs">
        <span class="text-slate-500 font-semibold mr-1">Game / Brand:</span>
        <a href="{{ route('admin.products.index', array_filter(['category' => request('category'), 'status' => request('status'), 'search' => request('search'), 'bot' => request('bot')])) }}#produk-toko"
           class="px-2.5 py-1 rounded-full font-semibold {{ !request('operator') ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' }}">
            Semua ({{ $operatorStats->sum('total') }})
        </a>
        @foreach($operatorStats->take(12) as $opStat)
            <a href="{{ route('admin.products.index', array_filter(['operator' => $opStat->brand, 'status' => request('status'), 'search' => request('search')])) }}#produk-toko"
               class="px-2.5 py-1 rounded-full font-semibold {{ request('operator') === $opStat->brand ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200' }}">
                {{ $opStat->brand }} ({{ $opStat->active_total }}/{{ $opStat->total }})
            </a>
        @endforeach
    </div>

    <div class="flex flex-wrap items-center gap-1.5 text-xs">
        <span class="text-slate-500 font-medium mr-1">Filter Region Aktif:</span>
        <a href="{{ route('admin.products.index', array_filter(['operator' => request('operator'), 'category' => request('category'), 'status' => request('status'), 'search' => request('search'), 'bot' => request('bot')])) }}#produk-toko"
           class="px-2.5 py-1 rounded-full font-semibold {{ !request('region') ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' }}">
            Semua ({{ $activeRegionCounts->sum() }} aktif)
        </a>
        @foreach($activeRegionCounts as $reg => $total)
            <a href="{{ route('admin.products.index', array_filter(['operator' => request('operator'), 'region' => $reg, 'category' => request('category'), 'status' => request('status') ?: 'active', 'search' => request('search'), 'bot' => request('bot')])) }}#produk-toko"
               class="px-2.5 py-1 rounded-full font-semibold {{ request('region') === $reg ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200' }}">
                {{ $reg }} ({{ $total }})
            </a>
        @endforeach
    </div>

    <form id="local-product-filters" method="GET" action="{{ route('admin.products.index') }}#produk-toko" class="flex flex-wrap gap-2 text-xs">
        <input type="text" name="search" value="{{ request('search') }}" placeholder="Cari kode, nama produk, game..." class="border border-slate-200 rounded-xl px-3 py-1.5 bg-white w-56">
        <select name="operator" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white max-w-xs">
            <option value="">Semua Game / Brand</option>
            @foreach($operatorStats as $opStat)
                <option value="{{ $opStat->brand }}" @selected(request('operator') === $opStat->brand)>{{ $opStat->brand }} ({{ $opStat->total }})</option>
            @endforeach
        </select>
        <select name="region" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white">
            <option value="">Semua Region</option>
            @foreach($availableRegions as $regOpt)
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
            <a href="{{ route('admin.products.index', []) }}#produk-toko" class="px-3 py-1.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-900 font-semibold">Reset filter</a>
        @endif
    </form>
</div>

@if($canManage && $products->total() > 0)
    <form id="local-bulk-form" method="POST" action="{{ route('admin.products.bulk-action') }}" class="mb-3 flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white p-3 text-sm">
        @csrf
        <input type="hidden" name="action" value="delete">
        @foreach(['search', 'operator', 'region', 'category', 'status', 'bot'] as $filter)
            <input type="hidden" name="{{ $filter }}" value="{{ request($filter) }}">
        @endforeach
        <label class="flex items-center gap-2 font-semibold text-slate-700">
            <input id="local-select-filtered" type="checkbox" name="apply_filtered" value="1">
            Pilih semua hasil filter ({{ $products->total() }})
        </label>
        <span id="local-selected-count" role="status" class="text-slate-500">0 dipilih</span>
        <button id="local-delete" disabled class="rounded-xl bg-rose-600 px-4 py-2 font-semibold text-white hover:bg-rose-700 disabled:opacity-50">Hapus produk terpilih</button>
        <span class="text-xs text-slate-500">Produk yang memiliki riwayat transaksi tidak akan dihapus.</span>
    </form>
@endif
<div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-x-auto">
    <table class="w-full text-sm text-left">
        <thead class="bg-slate-50 text-xs text-slate-500 border-b border-slate-200">
            <tr>
                @if($canManage)
                    <th class="p-3"><input type="checkbox" id="local-select-page" aria-label="Pilih semua produk halaman ini"></th>
                @endif
                <th class="p-3">Game / Kode</th>
                <th class="p-3">Region &amp; Kategori</th>
                <th class="p-3">Kode VIPayment</th>
                <th class="p-3">Nama Produk</th>
                <th class="p-3">Modal</th>
                <th class="p-3">Harga Jual</th>
                <th class="p-3">Profit</th>
                <th class="p-3">Status Supplier</th>
                <th class="p-3 text-center">Web</th>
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
                        <td class="p-3"><input type="checkbox" name="product_ids[]" form="local-bulk-form" value="{{ $product->id }}" aria-label="Pilih {{ $product->code }}" data-local-select></td>
                    @endif
                    <td class="p-3 space-y-0.5">
                        <div class="text-[11px] font-semibold text-indigo-700">{{ $product->operator_name ?: 'Mobile Legends' }}</div>
                        <div class="font-mono text-xs font-bold text-slate-900">{{ $product->code }}</div>
                        @if(($product->paid_orders_count ?? 0) > 0)
                            <div>
                                <span class="inline-block px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-semibold">🔥 Dibeli {{ $product->paid_orders_count }}x</span>
                            </div>
                        @endif
                    </td>
                    <td class="p-3 space-y-1">
                        <div>
                            <span class="px-2 py-0.5 rounded text-[11px] font-semibold {{ ($product->region ?? 'ID') === 'ID' ? 'bg-indigo-100 text-indigo-700' : 'bg-amber-100 text-amber-800' }}">{{ $product->region ?? 'ID' }}</span>
                            @if($product->has_custom_region)
                                <span class="text-[10px] font-semibold text-indigo-600">Region Manual</span>
                            @endif
                        </div>
                        <div>
                            <span class="px-1.5 py-0.5 rounded text-[10px] font-medium {{ $catBadge }}">{{ $product->category }}</span>
                            @if($product->has_custom_category)
                                <span class="text-[10px] font-semibold text-indigo-600">Kategori Manual</span>
                            @endif
                        </div>
                        @if($canManage)
                            <details>
                                <summary class="w-fit cursor-pointer whitespace-nowrap rounded-md border border-indigo-200 bg-indigo-50 px-2 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-100">Edit Region & Kategori</summary>
                                <div class="mt-2 space-y-2">
                                    <label class="block text-[11px] font-medium text-slate-700">
                                        Region
                                        <input type="text" form="product-{{ $product->id }}" name="region" value="{{ $product->region ?? 'ID' }}" list="local-product-region-options" maxlength="16" aria-label="Region {{ $product->code }}" class="block w-28 border border-slate-200 rounded-lg bg-white px-2 py-1 text-xs uppercase">
                                    </label>
                                    <label class="block text-[11px] font-medium text-slate-700">
                                        Kategori
                                        <select form="product-{{ $product->id }}" name="category" aria-label="Kategori {{ $product->code }}" class="block w-full border border-slate-200 rounded-lg bg-white px-2 py-1 text-xs">
                                            @foreach($categoryOptions as $categoryValue => $categoryLabel)
                                                <option value="{{ $categoryValue }}" @selected($product->category === $categoryValue)>{{ $categoryLabel }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <button type="submit" form="product-{{ $product->id }}" class="rounded-lg bg-indigo-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-indigo-700">Simpan</button>
                                </div>
                            </details>
                        @endif
                    </td>
                    @if($canManage)
                        <td class="p-3 font-mono text-xs">{{ $product->provider_code }}<form id="product-{{ $product->id }}" method="POST" action="{{ route('admin.products.update', $product) }}">@csrf @method('PUT')<input type="hidden" name="provider_code" value="{{ $product->provider_code }}"></form></td>
                            <td class="p-3">
                                <input type="text" form="product-{{ $product->id }}" name="name" value="{{ $product->name }}" class="border rounded-lg px-2 py-1 text-xs w-52">
                                @if($product->has_custom_name)
                                    <div class="text-[10px] font-semibold text-indigo-600 mt-0.5">Nama Custom</div>
                                @endif
                            </td>
                            <td class="p-3 whitespace-nowrap text-xs font-medium text-slate-700">Rp {{ number_format($product->cost_price, 0, ',', '.') }}</td>
                            <td class="p-3">
                                <div class="flex items-center border rounded-lg overflow-hidden bg-white w-32">
                                    <span class="px-2 py-1 bg-slate-50 text-slate-500 text-xs border-r">Rp</span>
                                    <input type="text" inputmode="numeric" form="product-{{ $product->id }}" name="sell_price" value="{{ number_format($product->sell_price, 0, ',', '.') }}" data-currency class="px-2 py-1 text-xs w-full focus:outline-none text-right">
                                </div>
                                @if($product->has_manual_price)
                                    <div class="text-[10px] font-semibold text-amber-700 mt-0.5">Harga Manual</div>
                                @elseif($product->markup_percent !== null)
                                    <div class="text-[10px] font-semibold text-indigo-600 mt-0.5">Markup {{ rtrim(rtrim(str_replace('.', ',', $product->markup_percent), '0'), ',') }}%</div>
                                @endif
                            </td>
                            <td class="p-3 whitespace-nowrap text-xs font-semibold {{ $profit >= 0 ? 'text-emerald-600' : 'text-rose-600' }}">
                                {{ $profit >= 0 ? '+' : '-' }}Rp {{ number_format(abs($profit), 0, ',', '.') }}
                            </td>
                            <td class="p-3">
                                @if($product->supplier_active)
                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Aktif</span>
                                @else
                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-rose-50 text-rose-700 border border-rose-200"><span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span>Gangguan</span>
                                @endif
                            </td>
                            <td class="p-3 text-center">
                                <input type="hidden" form="product-{{ $product->id }}" name="show_in_web" value="0">
                                <input type="checkbox" form="product-{{ $product->id }}" name="show_in_web" value="1" @checked($product->show_in_web ?? true) title="Tampilkan di Web">
                            </td>
                            <td class="p-3 text-center">
                                <input type="hidden" form="product-{{ $product->id }}" name="show_in_bot" value="0">
                                <input type="checkbox" form="product-{{ $product->id }}" name="show_in_bot" value="1" @checked($product->show_in_bot) title="Tampilkan di Bot WA">
                            </td>
                            <td class="p-3 text-center space-y-1">
                                <input type="checkbox" form="product-{{ $product->id }}" name="is_active" value="1" @checked($product->is_active)>
                                @if(! $product->is_active && $product->disabled_by_admin)
                                    <div class="text-[10px] font-medium text-slate-500">Nonaktif Manual</div>
                                @endif
                            </td>
                            <td class="p-3"><button form="product-{{ $product->id }}" class="px-3 py-1 rounded-lg bg-slate-800 hover:bg-slate-900 text-white text-xs font-medium">Update</button></td>
                    @else
                        <td class="p-3 font-mono text-xs">{{ $product->provider_code }}</td>
                        <td class="p-3 text-xs">{{ $product->name }}</td>
                        <td class="p-3 whitespace-nowrap text-xs font-medium text-slate-700">Rp {{ number_format($product->cost_price, 0, ',', '.') }}</td>
                        <td class="p-3 whitespace-nowrap text-xs font-semibold">Rp {{ number_format($product->sell_price, 0, ',', '.') }}</td>
                        <td class="p-3 whitespace-nowrap text-xs font-semibold {{ $profit >= 0 ? 'text-emerald-600' : 'text-rose-600' }}">{{ $profit >= 0 ? '+' : '-' }}Rp {{ number_format(abs($profit), 0, ',', '.') }}</td>
                        <td class="p-3"><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $product->supplier_active ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700' }}">{{ $product->supplier_active ? 'Aktif' : 'Gangguan' }}</span></td>
                        <td class="p-3 text-center text-xs">{{ ($product->show_in_web ?? true) ? 'Ya' : '-' }}</td>
                        <td class="p-3 text-center text-xs">{{ $product->show_in_bot ? 'Ya' : '-' }}</td>
                        <td class="p-3 text-center text-xs">{{ $product->is_active ? 'Aktif' : 'Nonaktif' }}</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $canManage ? 13 : 11 }}" class="p-8 text-center text-slate-400">Tidak ada produk toko yang cocok. Gunakan katalog VIPayment untuk menambah produk.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="mt-4">{{ $products->fragment('produk-toko')->links() }}</div>

<script>
(() => {
    const filters = document.getElementById('local-product-filters');
    filters?.addEventListener('submit', event => {
        const destination = new URL(filters.action);
        destination.search = new URLSearchParams(new FormData(filters)).toString();
        event.preventDefault();
        window.location.assign(destination.href);
    });

    document.querySelectorAll('[data-currency]').forEach((input) => {
        input.addEventListener('input', () => {
            const digits = input.value.replace(/\D/g, '');
            input.value = digits ? new Intl.NumberFormat('id-ID').format(Number(digits)) : '';
        });
    });

    const form = document.getElementById('local-bulk-form');
    if (!form) return;
    const rows = [...document.querySelectorAll('[data-local-select]')];
    const page = document.getElementById('local-select-page');
    const filtered = document.getElementById('local-select-filtered');
    const submit = document.getElementById('local-delete');
    const total = @json($products->total());
    const count = () => filtered.checked ? total : rows.filter(row => row.checked).length;
    function updateSelection() {
        const checked = rows.filter(row => row.checked).length;
        page.checked = rows.length > 0 && checked === rows.length;
        page.indeterminate = checked > 0 && checked < rows.length;
        page.disabled = filtered.checked;
        rows.forEach(row => row.disabled = filtered.checked);
        document.getElementById('local-selected-count').textContent = `${count()} dipilih`;
        submit.disabled = count() === 0;
    }
    page.addEventListener('change', () => {
        rows.forEach(row => row.checked = page.checked);
        updateSelection();
    });
    filtered.addEventListener('change', () => {
        rows.forEach(row => row.checked = filtered.checked);
        updateSelection();
    });
    rows.forEach(row => row.addEventListener('change', updateSelection));
    form.addEventListener('submit', event => {
        if (!count() || !window.confirm(`Hapus ${count()} produk dari toko? Pengaturan produk yang dihapus akan hilang. Produk dengan riwayat transaksi akan dilewati.`)) {
            event.preventDefault();
        } else {
            submit.disabled = true;
        }
    });
    updateSelection();
})();
</script>
