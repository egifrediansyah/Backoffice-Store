<div class="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h3 class="text-lg font-bold text-slate-900">Tambah produk dari VIPayment</h3>
            <p class="mt-1 text-sm text-slate-500">Katalog dimuat otomatis dari cache atau API VIPayment. Cari dan filter produk, lalu tambahkan satu atau beberapa produk sekaligus ke toko.</p>
            @unless($canManage)
                <p class="mt-2 text-xs font-semibold text-indigo-700">Mode lihat saja · Hubungi admin untuk menambah produk.</p>
            @endunless
        </div>
        @if($canManage)
            <div class="flex flex-wrap gap-2 text-sm">
                <select id="vpm-fetch-type" aria-label="Jenis layanan VIPayment" class="rounded-xl border border-slate-200 px-3 py-2">
                    <option value="all">Semua layanan</option>
                    <option value="game">Game & Voucher</option>
                    <option value="prepaid">Pulsa, Data & PPOB</option>
                </select>
                <button type="button" id="vpm-refresh-btn" class="rounded-xl bg-indigo-600 px-4 py-2 font-semibold text-white disabled:opacity-50">Ambil katalog</button>
            </div>
        @endif
    </div>
    <p id="vpm-meta" class="text-xs text-slate-500"></p>
    @if(empty($balanceInfo['ok']) && !empty($balanceInfo['message']))
        <p id="vpm-connection-error" class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Koneksi VIPayment: {{ $balanceInfo['message'] }}</p>
    @endif
    <p id="vpm-alert" role="status" class="hidden rounded-xl border p-3 text-sm"></p>

    <div class="grid gap-2 text-sm sm:grid-cols-2 lg:grid-cols-3">
        <input type="search" id="vpm-search" aria-label="Cari produk" placeholder="Cari nama atau kode VIPayment" class="min-w-0 rounded-xl border border-slate-200 px-3 py-2">
        <div id="vpm-brand-picker" class="relative min-w-0">
            <input type="text" id="vpm-brand" role="combobox" aria-label="Cari dan pilih game atau brand" aria-autocomplete="list" aria-expanded="false" aria-controls="vpm-brand-options" autocomplete="off" placeholder="Semua game / brand · ketik untuk mencari" class="w-full rounded-xl border border-slate-200 bg-white py-2 pl-3 pr-10 disabled:opacity-50">
            <button type="button" id="vpm-brand-toggle" aria-label="Tampilkan atau tutup daftar game dan brand" aria-controls="vpm-brand-options" aria-expanded="false" class="absolute inset-y-0 right-0 flex items-center rounded-r-xl px-3 text-slate-500 disabled:opacity-50">
                <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5"><path d="m5 8 5 5 5-5" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
            <div id="vpm-brand-popup" class="absolute inset-x-0 top-full z-20 mt-1 hidden rounded-xl border border-slate-200 bg-white p-1 shadow-lg">
                <div id="vpm-brand-options" role="listbox" aria-label="Game atau brand" class="max-h-60 overflow-y-auto"></div>
                <p id="vpm-brand-empty" role="status" class="hidden px-3 py-2 text-slate-500">Game atau brand tidak ditemukan.</p>
            </div>
        </div>
        <select id="vpm-region" aria-label="Region atau varian VIPayment" class="min-w-0 rounded-xl border border-slate-200 px-3 py-2 disabled:opacity-50" disabled>
            <option value="">Semua region</option>
        </select>
        <select id="vpm-import-status" aria-label="Status produk di toko" class="rounded-xl border border-slate-200 px-3 py-2">
            <option value="unimported">Belum masuk toko</option>
            <option value="">Semua produk</option>
            <option value="imported">Sudah masuk toko</option>
        </select>
        <select id="vpm-stock" aria-label="Status stok supplier" class="rounded-xl border border-slate-200 px-3 py-2">
            <option value="">Semua status stok</option>
            <option value="available">Stok tersedia</option>
            <option value="empty">Stok kosong</option>
        </select>
        <select id="vpm-sort" aria-label="Urutkan produk" class="rounded-xl border border-slate-200 px-3 py-2">
            <option value="brand">Urutkan: Game / brand A-Z</option>
            <option value="cost_asc">Harga modal termurah</option>
            <option value="cost_desc">Harga modal termahal</option>
        </select>
        <button type="button" id="vpm-reset" class="rounded-xl bg-amber-500 px-3 py-2 font-semibold text-slate-900 hover:bg-amber-600 disabled:opacity-50">Reset filter</button>
    </div>

    @if($canManage)
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <button type="button" id="vpm-select-filtered" disabled class="rounded-xl bg-slate-100 px-3 py-2 font-semibold text-slate-700 hover:bg-slate-200 disabled:opacity-50">Pilih semua hasil filter</button>
            <button type="button" id="vpm-clear-selection" disabled class="rounded-xl border border-slate-200 px-3 py-2 font-semibold disabled:opacity-50">Batal pilih</button>
            <span id="vpm-selected-count" role="status" class="text-slate-500">0 dipilih</span>
            <button type="button" id="vpm-add-selected" disabled class="rounded-xl bg-indigo-600 px-4 py-2 font-semibold text-white hover:bg-indigo-700 disabled:opacity-50">+ Tambah terpilih</button>
            <span class="text-xs text-slate-500">Pilih semua hasil filter tersedia pada status Belum masuk toko.</span>
        </div>
    @endif
    <div id="vpm-results" aria-busy="false" class="overflow-x-auto rounded-xl border border-slate-200">
        <p id="vpm-results-status" role="status" class="p-5 text-center text-sm text-slate-500">Memuat katalog...</p>
        <table id="vpm-results-table" class="hidden w-full text-left text-sm">
            <thead class="bg-slate-50 text-xs text-slate-600">
                <tr>
                    @if($canManage)
                        <th scope="col" class="p-3"><input type="checkbox" id="vpm-select-page" aria-label="Pilih semua produk halaman ini"></th>
                    @endif
                    <th scope="col" class="p-3">Produk VIPayment</th>
                    <th scope="col" class="p-3 text-right">Modal</th>
                    <th scope="col" class="p-3 text-right">Harga jual</th>
                    <th scope="col" class="p-3">Stok</th>
                    <th scope="col" class="p-3">Aksi</th>
                </tr>
            </thead>
            <tbody id="vpm-tbody" class="divide-y divide-slate-100"></tbody>
        </table>
    </div>
    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
        <span id="vpm-page-info" role="status"></span>
        <div class="flex gap-2">
            <button type="button" id="vpm-prev-page" class="rounded-lg border px-3 py-2 disabled:opacity-40">← Sebelumnya</button>
            <button type="button" id="vpm-next-page" class="rounded-lg border px-3 py-2 disabled:opacity-40">Berikutnya →</button>
        </div>
    </div>
</div>

@if($canManage)
    <dialog id="vpm-confirm-modal" aria-labelledby="vpm-confirm-title" class="m-auto max-h-[90dvh] w-[calc(100%_-_2rem)] max-w-md overflow-y-auto rounded-2xl bg-white p-5 shadow-xl backdrop:bg-slate-900/60">
        <form id="vpm-import-form" class="space-y-4">
            <h3 id="vpm-confirm-title" class="text-lg font-bold text-slate-900">Tambah satu produk</h3>
            <div class="rounded-xl bg-slate-50 p-3 text-sm">
                <p id="vpm-product-name" class="font-bold text-slate-900"></p>
                <p id="vpm-product-code" class="text-xs text-slate-500"></p>
                <p class="mt-2">Modal VIPayment: <strong id="vpm-product-cost"></strong></p>
                <p id="vpm-stock-warning" class="hidden mt-2 text-amber-800">Stok supplier kosong. Produk akan tersimpan nonaktif sampai tersedia kembali atau sesuai pengaturan draft.</p>
            </div>
            <label class="block text-sm font-semibold text-slate-700">Aturan harga jual
                <select id="vpm-price-mode" class="mt-1 block w-full rounded-xl border border-slate-200 px-3 py-2">
                    <option value="tiered">Otomatis bertingkat (default)</option>
                    <option value="2">Markup 2% dari modal</option>
                    <option value="3">Markup 3% dari modal</option>
                    <option value="5">Markup 5% dari modal</option>
                    <option value="custom">Markup custom dari modal</option>
                    <option value="manual">Harga manual (terkunci)</option>
                </select>
            </label>
            <label id="vpm-custom-field" class="hidden block text-sm font-semibold text-slate-700">Markup dari modal (%)
                <input id="vpm-custom" type="number" min="0.01" max="100" step="0.01" disabled required class="mt-1 block w-full rounded-xl border border-slate-200 px-3 py-2">
            </label>
            <label id="vpm-manual-field" class="hidden block text-sm font-semibold text-slate-700">Harga jual manual (Rp)
                <input id="vpm-sell-price" type="number" min="1" step="1" disabled required class="mt-1 block w-full rounded-xl border border-slate-200 px-3 py-2">
            </label>
            <div id="vpm-live-pricing" role="status" class="rounded-xl bg-slate-50 p-3 text-sm">
                <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                    <span class="text-slate-600">Estimasi harga jual</span>
                    <strong id="vpm-live-sell" class="text-slate-900">—</strong>
                </div>
                <div class="mt-1 flex flex-wrap items-baseline justify-between gap-x-3">
                    <span class="font-semibold text-slate-700">Estimasi keuntungan kotor</span>
                    <strong id="vpm-live-profit">—</strong>
                </div>
                <p id="vpm-live-breakdown" class="mt-1 text-xs text-slate-600" hidden></p>
                <p class="mt-1 text-xs text-slate-500">Harga jual dikurangi modal, sebelum biaya lain.</p>
            </div>
            <p class="text-xs text-slate-500">Harga otomatis dibulatkan ke atas ke kelipatan Rp100 dan mengikuti perubahan modal. Harga manual tidak berubah.</p>
            <label class="block text-sm font-semibold text-slate-700">Tampilkan produk di
                <select id="vpm-publication" class="mt-1 block w-full rounded-xl border border-slate-200 px-3 py-2">
                    <option value="web_only">Web saja</option>
                    <option value="bot_only">Bot WhatsApp saja</option>
                    <option value="web_and_bot">Web & Bot WhatsApp</option>
                    <option value="draft">Draft (nonaktif)</option>
                </select>
            </label>
            <p id="vpm-pricing" class="hidden rounded-xl bg-slate-50 p-3 text-sm font-medium" role="status"></p>
            <p id="vpm-dialog-error" role="alert" class="hidden text-sm text-rose-700"></p>
            <div class="flex justify-end gap-2">
                <button type="button" id="vpm-cancel" class="rounded-xl bg-slate-100 px-4 py-2 text-sm font-semibold">Batal</button>
                <button type="submit" id="vpm-confirm" class="rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Pratinjau harga</button>
            </div>
        </form>
    </dialog>
    <dialog id="vpm-bulk-modal" aria-labelledby="vpm-bulk-title" class="m-auto max-h-[90dvh] w-[calc(100%_-_2rem)] max-w-md overflow-y-auto rounded-2xl bg-white p-5 shadow-xl backdrop:bg-slate-900/60">
        <form id="vpm-bulk-form" class="space-y-4">
            <h3 id="vpm-bulk-title" class="text-lg font-bold text-slate-900">Tambah produk terpilih</h3>
            <p id="vpm-bulk-count" class="font-semibold text-slate-700"></p>
            <p class="text-sm text-slate-500">Produk yang sudah masuk toko tidak diubah. Produk dengan stok kosong akan nonaktif.</p>
            <label class="block text-sm font-semibold text-slate-700">Aturan harga jual
                <select id="vpm-bulk-price-mode" class="mt-1 block w-full rounded-xl border border-slate-200 px-3 py-2">
                    <option value="tiered">Otomatis bertingkat (default)</option>
                    <option value="2">Markup 2% dari modal</option>
                    <option value="3">Markup 3% dari modal</option>
                    <option value="5">Markup 5% dari modal</option>
                    <option value="custom">Markup custom dari modal</option>
                </select>
            </label>
            <label id="vpm-bulk-custom-field" class="hidden block text-sm font-semibold text-slate-700">Markup dari modal (%)
                <input id="vpm-bulk-custom" type="number" min="0.01" max="100" step="0.01" disabled required class="mt-1 block w-full rounded-xl border border-slate-200 px-3 py-2">
            </label>
            <p class="text-xs text-slate-500">Harga otomatis dibulatkan ke atas ke kelipatan Rp100 per item dan mengikuti perubahan modal.</p>
            <label class="block text-sm font-semibold text-slate-700">Tampilkan produk di
                <select id="vpm-bulk-publication" class="mt-1 block w-full rounded-xl border border-slate-200 px-3 py-2">
                    <option value="web_only">Web saja</option>
                    <option value="bot_only">Bot WhatsApp saja</option>
                    <option value="web_and_bot">Web & Bot WhatsApp</option>
                    <option value="draft">Draft (nonaktif)</option>
                </select>
            </label>
            <p id="vpm-bulk-pricing" class="hidden rounded-xl bg-slate-50 p-3 text-sm font-medium" role="status"></p>
            <p id="vpm-bulk-error" role="alert" class="hidden text-sm text-rose-700"></p>
            <div class="flex justify-end gap-2">
                <button type="button" id="vpm-bulk-cancel" class="rounded-xl bg-slate-100 px-4 py-2 text-sm font-semibold">Batal</button>
                <button type="submit" id="vpm-bulk-confirm" class="rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Pratinjau harga</button>
            </div>
        </form>
    </dialog>
@endif

<script>
(() => {
    const canManage = @json($canManage);
    const endpoints = {
        items: {{ Js::from(route('admin.products.vipayment.items', [], false)) }},
        fetch: {{ Js::from(route('admin.products.vipayment.fetch', [], false)) }},
        preview: {{ Js::from(route('admin.products.vipayment.preview', [], false)) }},
        execute: {{ Js::from(route('admin.products.vipayment.execute', [], false)) }},
        master: {{ Js::from(route('admin.products.index', [], false)) }},
    };
    const $ = id => document.getElementById(id);
    const on = (id, event, fn) => $(id)?.addEventListener(event, fn);
    const fmt = value => 'Rp ' + new Intl.NumberFormat('id-ID').format(value);
    const esc = value => String(value ?? '').replace(/[&<>"']/g, char => '&#' + char.charCodeAt(0) + ';');
    const tieredMargin = cost => cost < 10000 ? 500 : cost < 50000 ? 1300 : cost < 150000 ? 2000 : Math.round(cost * 0.02);
    const roundSellingPrice = price => Math.ceil(price / 100) * 100;
    const recommended = cost => roundSellingPrice(cost + tieredMargin(cost));
    let catalog = @json($catalogPayload);
    let items = [];
    let page = 1;
    let lastPage = 1;
    let loading = false;
    let busy = false;
    let request;
    let timer;
    let selected;
    const selectedKeys = new Set();
    let filteredKeys = [];

    function selectionControls() {
        if (!canManage) return;
        const eligible = items.filter(item => !item.is_imported);
        const checked = eligible.filter(item => selectedKeys.has(item.key)).length;
        const pageBox = $('vpm-select-page');
        pageBox.checked = eligible.length > 0 && checked === eligible.length;
        pageBox.indeterminate = checked > 0 && checked < eligible.length;
        pageBox.disabled = busy || loading || !eligible.length;
        $('vpm-tbody').querySelectorAll('[data-select]').forEach(box => {
            box.checked = selectedKeys.has(box.dataset.select);
            box.disabled = busy || loading;
        });
        $('vpm-selected-count').textContent = `${selectedKeys.size} dipilih`;
        $('vpm-select-filtered').disabled = busy || loading || !filteredKeys.length || $('vpm-import-status').value !== 'unimported';
        $('vpm-select-filtered').textContent = `Pilih semua hasil filter (${filteredKeys.length})`;
        $('vpm-clear-selection').disabled = busy || loading || !selectedKeys.size;
        $('vpm-add-selected').disabled = busy || loading || !selectedKeys.size;
    }

    function alert(message, error = false) {
        $('vpm-alert').textContent = message;
        $('vpm-alert').className = 'rounded-xl border p-3 text-sm ' + (error ? 'border-rose-200 bg-rose-50 text-rose-800' : 'border-emerald-200 bg-emerald-50 text-emerald-800');
    }

    async function json(response) {
        if (response.status === 419 || response.status === 401 || response.redirected) throw Error('Sesi berakhir. Muat ulang halaman dan masuk kembali.');
        const data = await response.json().catch(() => null);
        if (!response.ok || !data?.ok) throw Error(data?.message || 'Permintaan gagal. Coba lagi.');
        return data;
    }
    async function post(url, body) {
        return json(await fetch(url, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
            body: JSON.stringify(body),
        }));
    }
    const brandInput = $('vpm-brand');
    const brandToggle = $('vpm-brand-toggle');
    const brandPopup = $('vpm-brand-popup');
    const brandList = $('vpm-brand-options');
    let selectedBrand = '';
    let brandOptions = [];
    let activeBrandIndex = -1;
    const brandOpen = () => brandInput.getAttribute('aria-expanded') === 'true';

    function closeBrands() {
        brandInput.value = selectedBrand;
        brandInput.setAttribute('aria-expanded', 'false');
        brandToggle.setAttribute('aria-expanded', 'false');
        brandInput.removeAttribute('aria-activedescendant');
        brandPopup.classList.add('hidden');
    }
    function activateBrand(index) {
        brandList.children[activeBrandIndex]?.classList.remove('bg-indigo-100');
        activeBrandIndex = index;
        const option = brandList.children[index];
        option.classList.add('bg-indigo-100');
        brandInput.setAttribute('aria-activedescendant', option.id);
        option.scrollIntoView({ block: 'nearest' });
    }
    function showBrands(query = '') {
        const terms = query.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
        brandOptions = [
            { name: 'Semua game / brand', value: '' },
            ...(catalog.brands || []).map(({name}) => ({ name, value: name })),
        ].filter(({name}) => terms.every(term => name.toLocaleLowerCase().includes(term)));
        brandList.replaceChildren(...brandOptions.map(({name, value}, index) => {
            const option = document.createElement('div');
            option.id = `vpm-brand-option-${index}`;
            option.dataset.index = index;
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', String(value === selectedBrand));
            option.className = 'cursor-pointer rounded-lg px-3 py-2 hover:bg-indigo-50 aria-selected:font-semibold aria-selected:text-indigo-700';
            option.textContent = name;
            return option;
        }));
        activeBrandIndex = -1;
        brandInput.removeAttribute('aria-activedescendant');
        $('vpm-brand-empty').classList.toggle('hidden', brandOptions.length > 0);
        brandInput.setAttribute('aria-expanded', 'true');
        brandToggle.setAttribute('aria-expanded', 'true');
        brandPopup.classList.remove('hidden');
    }
    function chooseBrand(index) {
        const next = brandOptions[index]?.value;
        if (next === undefined) return;
        const changed = selectedBrand !== next;
        selectedBrand = next;
        closeBrands();
        if (changed) {
            renderRegions([]);
            reload();
        }
    }
    function hasCatalogRegion(region) {
        return Boolean(region) && region !== 'Region belum diketahui' && region !== 'Varian A (region belum diketahui)';
    }
    const variantPrefix = 'variant:';
    function renderRegions(regions, variants = []) {
        const select = $('vpm-region');
        const selected = select.value;
        const knownRegions = regions.filter(hasCatalogRegion);
        const options = [new Option('Semua region', ''), ...knownRegions.map(region => new Option(region, region))];
        const variantOptions = variants.map(variant => new Option(`Varian ${variant}`, `${variantPrefix}${variant}`));
        if (variantOptions.length) {
            const group = document.createElement('optgroup');
            group.label = 'Varian VIPayment';
            group.append(...variantOptions);
            options.push(group);
        }
        select.replaceChildren(...options);
        select.value = selected;
        if (select.selectedIndex < 0) select.value = '';
    }
    function catalogBadge(item) {
        const region = item.catalog_region;
        const isRegion = hasCatalogRegion(region);
        const label = isRegion ? region : (item.jenis_name || '').trim();
        if (!label) return '';
        const color = isRegion ? (new Map([
            ['Indonesia (ID)', 'bg-emerald-100 text-emerald-900'],
            ['Filipina (PH)', 'bg-sky-100 text-sky-900'],
            ['Global', 'bg-violet-100 text-violet-900'],
        ]).get(region) || 'bg-indigo-100 text-indigo-900') : 'bg-slate-100 text-slate-700';

        return `<div class="mt-1 flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs"><span class="font-medium text-slate-600">${isRegion ? 'Region' : 'Kategori VIPayment'} :</span><span class="rounded-full px-2 py-0.5 font-semibold ${color}">${esc(label)}</span></div>`;
    }
    function renderMeta() {
        if (!(catalog.brands || []).some(item => item.name === selectedBrand)) {
            selectedBrand = '';
            renderRegions([]);
        }
        if (!catalog.has_snapshot) renderRegions([]);
        closeBrands();
        $('vpm-meta').textContent = catalog.has_snapshot
            ? `${catalog.summary.total_remote} layanan · Tier ${catalog.tier} · ${new Date(catalog.fetched_at).toLocaleString('id-ID')}`
            : 'Belum ada katalog VIPayment yang diambil.';
        if (catalog.partial_warning) alert(catalog.partial_warning, true);
    }
    function controls() {
        ['vpm-refresh-btn', 'vpm-fetch-type', 'vpm-search', 'vpm-brand', 'vpm-brand-toggle', 'vpm-import-status', 'vpm-stock', 'vpm-sort', 'vpm-reset'].forEach(id => {
            if ($(id)) $(id).disabled = busy;
        });
        $('vpm-region').disabled = busy || loading || $('vpm-region').options.length <= 1;
        $('vpm-prev-page').disabled = busy || loading || page <= 1;
        $('vpm-next-page').disabled = busy || loading || page >= lastPage;
        $('vpm-results').setAttribute('aria-busy', String(loading));
        $('vpm-tbody').querySelectorAll('[data-add]').forEach(button => button.disabled = busy || loading);
        selectionControls();
    }
    function state(message) {
        $('vpm-results-table').classList.add('hidden');
        $('vpm-results-status').classList.remove('hidden');
        $('vpm-results-status').textContent = message;
        $('vpm-page-info').textContent = '';
    }
    async function load() {
        request?.abort();
        const current = new AbortController();
        request = current;
        items = [];
        filteredKeys = [];
        if (!catalog.has_snapshot) {
            loading = false;
            state(canManage ? 'Klik Ambil katalog untuk mencari produk VIPayment.' : 'Katalog belum tersedia.');
            controls();
            return;
        }
        loading = true;
        state('Memuat produk...');
        controls();
        const sort = $('vpm-sort').value;
        const regionOrVariant = $('vpm-region').value;
        const isVariant = regionOrVariant.startsWith(variantPrefix);
        const params = new URLSearchParams({
            page, per_page: 25,
            search: $('vpm-search').value.trim(),
            brand: selectedBrand,
            ...(isVariant
                ? { catalog_variant: regionOrVariant.slice(variantPrefix.length) }
                : { catalog_region: regionOrVariant }),
            import_status: $('vpm-import-status').value,
            available: $('vpm-stock').value,
            sort_by: sort === 'brand' ? 'operator_name' : 'cost_price',
            sort_dir: sort === 'cost_desc' ? 'desc' : 'asc',
        });
        try {
            const result = await json(await fetch(`${endpoints.items}?${params}`, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: current.signal }));
            if (current.signal.aborted) return;
            if (!result.has_snapshot) {
                catalog = { has_snapshot: false, brands: [] };
                renderMeta();
                state(canManage ? 'Cache katalog telah kedaluwarsa. Klik Ambil katalog untuk memperbarui.' : 'Katalog belum tersedia.');
                return;
            }
            renderRegions(result.catalog_regions || [], result.catalog_variants || []);
            if (regionOrVariant && !$('vpm-region').value) {
                reload();
                return;
            }
            items = result.items || [];
            filteredKeys = result.filtered_keys || [];
            if ($('vpm-import-status').value === 'unimported') {
                const eligibleKeys = new Set(filteredKeys);
                for (const key of selectedKeys) if (!eligibleKeys.has(key)) selectedKeys.delete(key);
            }
            page = result.meta.current_page;
            lastPage = result.meta.last_page;
            if (!items.length) {
                state('Tidak ada produk yang cocok. Ubah pencarian atau filter.');
            } else {
                $('vpm-tbody').innerHTML = items.map(item => `<tr>
                    ${canManage ? `<td class="p-3">${item.is_imported ? '' : `<input type="checkbox" data-select="${esc(item.key)}" aria-label="Pilih ${esc(item.provider_code)}">`}</td>` : ''}
                    <td class="p-3"><div class="font-semibold text-slate-900">${esc(item.local_name || item.name)}</div><div class="text-xs text-slate-500">${esc(item.operator_name)} · ${esc(item.provider_code)}</div>${catalogBadge(item)}</td>
                    <td class="whitespace-nowrap p-3 text-right">${fmt(item.cost_price)}</td>
                    <td class="whitespace-nowrap p-3 text-right font-semibold">${fmt(item.is_imported ? item.local_sell_price : recommended(item.cost_price))}</td>
                    <td class="p-3 text-xs ${item.available ? 'text-emerald-700' : 'text-rose-700'}">${item.available ? 'Tersedia' : 'Kosong'}</td>
                    <td class="p-3">${item.is_imported ? `<a class="font-semibold text-indigo-700" href="${endpoints.master}?search=${encodeURIComponent(item.provider_code)}#produk-toko">Kelola</a>` : canManage ? `<button type="button" data-add="${esc(item.key)}" class="whitespace-nowrap rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white disabled:opacity-50">+ Tambah</button>` : 'Belum masuk'}</td>
                </tr>`).join('');
                $('vpm-results-status').classList.add('hidden');
                $('vpm-results-table').classList.remove('hidden');
            }
            $('vpm-page-info').textContent = `${result.meta.total} produk · Halaman ${page} dari ${lastPage}`;
        } catch (error) {
            if (!current.signal.aborted) state('Gagal memuat produk. ' + error.message);
        } finally {
            if (!current.signal.aborted) { loading = false; controls(); }
        }
    }
    function reload() {
        request?.abort();
        selectedKeys.clear();
        filteredKeys = [];
        page = 1;
        loading = true;
        controls();
        clearTimeout(timer);
        timer = setTimeout(load, 250);
    }
    on('vpm-search', 'input', reload);
    on('vpm-brand', 'focus', () => { showBrands(); brandInput.select(); });
    on('vpm-brand', 'click', () => { if (!brandOpen()) showBrands(); });
    on('vpm-brand', 'input', () => showBrands(brandInput.value));
    on('vpm-brand', 'keydown', event => {
        if (event.isComposing || event.keyCode === 229) return;
        if (event.key === 'Escape' && brandOpen()) {
            event.preventDefault();
            closeBrands();
        } else if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
            event.preventDefault();
            if (!brandOpen()) showBrands();
            const count = brandOptions.length;
            if (!count) return;
            activateBrand(event.key === 'ArrowDown' ? (activeBrandIndex + 1) % count : (activeBrandIndex <= 0 ? count - 1 : activeBrandIndex - 1));
        } else if (event.key === 'Enter' && brandOpen()) {
            event.preventDefault();
            if (activeBrandIndex >= 0) chooseBrand(activeBrandIndex);
            else if (brandOptions.length === 1) chooseBrand(0);
        }
    });
    on('vpm-brand-toggle', 'click', () => {
        if (brandOpen()) closeBrands();
        else { brandInput.focus(); showBrands(); brandInput.select(); }
    });
    on('vpm-brand-options', 'mousedown', event => { if (event.target.closest('[data-index]')) event.preventDefault(); });
    on('vpm-brand-options', 'click', event => {
        const option = event.target.closest('[data-index]');
        if (option && brandOpen()) chooseBrand(Number(option.dataset.index));
    });
    const brandPicker = $('vpm-brand-picker');
    brandPicker.addEventListener('focusout', event => { if (!brandPicker.contains(event.relatedTarget)) closeBrands(); });
    document.addEventListener('click', event => { if (brandOpen() && !brandPicker.contains(event.target)) closeBrands(); });
    on('vpm-region', 'change', reload);
    on('vpm-import-status', 'change', reload);
    on('vpm-stock', 'change', reload);
    on('vpm-sort', 'change', reload);
    on('vpm-reset', 'click', () => {
        $('vpm-search').value = '';
        selectedBrand = '';
        closeBrands();
        renderRegions([]);
        $('vpm-import-status').value = 'unimported';
        $('vpm-stock').value = '';
        $('vpm-sort').value = 'brand';
        reload();
    });
    on('vpm-prev-page', 'click', () => { page--; load(); });
    on('vpm-next-page', 'click', () => { page++; load(); });
    async function refreshCatalog() {
        if (!canManage || busy) return;
        request?.abort();
        selectedKeys.clear();
        filteredKeys = [];
        clearTimeout(timer);
        busy = true;
        loading = true;
        state('Mengambil katalog dari API VIPayment...');
        controls();
        $('vpm-refresh-btn').textContent = 'Mengambil...';
        try {
            const result = await post(endpoints.fetch, { fetch_type: $('vpm-fetch-type').value });
            catalog = result.catalog;
            page = 1;
            renderMeta();
            alert(catalog.partial_warning || result.message, Boolean(catalog.partial_warning));
            if (result.balance?.ok) {
                $('vpm-balance-amount').textContent = fmt(result.balance.balance);
                $('vpm-connection-error')?.classList.add('hidden');
            }
            clearTimeout(timer);
            await load();
        } catch (error) {
            alert(error.message, true);
            if (catalog.has_snapshot) {
                await load();
            } else {
                state('Gagal mengambil katalog. Klik Ambil katalog untuk mencoba lagi.');
            }
        } finally {
            busy = false;
            loading = false;
            $('vpm-refresh-btn').textContent = 'Ambil katalog';
            controls();
        }
    }
    on('vpm-refresh-btn', 'click', refreshCatalog);
    on('vpm-tbody', 'change', event => {
        const box = event.target.closest('[data-select]');
        if (!canManage || busy || loading || !box) return;
        if (box.checked) selectedKeys.add(box.dataset.select);
        else selectedKeys.delete(box.dataset.select);
        selectionControls();
    });
    on('vpm-select-page', 'change', () => {
        for (const item of items.filter(item => !item.is_imported)) {
            if ($('vpm-select-page').checked) selectedKeys.add(item.key);
            else selectedKeys.delete(item.key);
        }
        selectionControls();
    });
    on('vpm-select-filtered', 'click', () => {
        if (busy || loading || $('vpm-import-status').value !== 'unimported') return;
        for (const key of filteredKeys) selectedKeys.add(key);
        selectionControls();
    });
    on('vpm-clear-selection', 'click', () => { selectedKeys.clear(); selectionControls(); });
    function importDialog(prefix, { form, modal, error, keys, single }) {
        let review = null;
        const mode = $(`${prefix}-price-mode`);
        const custom = $(`${prefix}-custom`);
        const manual = single ? $('vpm-sell-price') : null;
        const publication = $(`${prefix}-publication`);
        const confirm = $(`${prefix}-confirm`);
        const cancel = $(`${prefix}-cancel`);
        const pricing = $(`${prefix}-pricing`);
        const fields = [mode, custom, manual, publication].filter(Boolean);
        const saveLabel = single ? 'Simpan produk' : 'Simpan semua terpilih';

        function updateLivePricing() {
            if (!single || !selected) return;
            const cost = Number(selected.cost_price);
            let sell = null;
            let margin = null;
            let ruleLabel = 'Margin bertingkat';
            if (mode.value === 'tiered') {
                margin = tieredMargin(cost);
            } else if (mode.value === 'manual') {
                if (manual.value && manual.validity.valid) sell = manual.valueAsNumber;
            } else if (mode.value !== 'custom' || (custom.value && custom.validity.valid)) {
                const rate = mode.value === 'custom' ? custom.valueAsNumber : Number(mode.value);
                margin = Math.round(cost * Math.round(rate * 100) / 10000);
                ruleLabel = `Markup ${rate.toLocaleString('id-ID')}%`;
            }
            if (margin !== null) sell = roundSellingPrice(cost + margin);

            const profit = sell === null ? null : sell - cost;
            const breakdown = $('vpm-live-breakdown');
            breakdown.hidden = margin === null;
            breakdown.textContent = margin === null ? '' : `${ruleLabel}: ${fmt(margin)} · Tambahan pembulatan: ${fmt(profit - margin)}`;
            $('vpm-live-sell').textContent = sell === null ? '—' : fmt(sell);
            const output = $('vpm-live-profit');
            output.textContent = profit === null ? '—' : fmt(profit);
            output.classList.toggle('text-emerald-700', profit !== null && profit > 0);
            output.classList.toggle('text-rose-700', profit !== null && profit < 0);
        }

        function updateFields() {
            const isCustom = mode.value === 'custom';
            const isManual = mode.value === 'manual';
            $(`${prefix}-custom-field`).classList.toggle('hidden', !isCustom);
            custom.disabled = busy || !isCustom;
            if (manual) {
                $('vpm-manual-field').classList.toggle('hidden', !isManual);
                manual.disabled = busy || !isManual;
            }
            if (!busy) updateLivePricing();
        }
        function clearReview() {
            review = null;
            if (single) $('vpm-live-pricing').classList.remove('hidden');
            pricing.classList.add('hidden');
            error.classList.add('hidden');
            confirm.textContent = 'Pratinjau harga';
        }
        for (const field of fields) {
            const event = field === mode || field === publication ? 'change' : 'input';
            field.addEventListener(event, () => { clearReview(); updateFields(); });
        }
        cancel.addEventListener('click', () => { if (!busy) modal.close(); });
        modal.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const selectedKeys = keys();
            if (busy || selectedKeys.length === 0) return;
            const percent = !['tiered', 'manual'].includes(mode.value);
            const payload = {
                mode: 'import_selected', selected_keys: selectedKeys, publication: publication.value,
                margin_mode: percent ? 'percent' : mode.value,
                rounding_mode: mode.value === 'manual' ? 'none' : 'ceil_100',
            };
            if (percent) payload.margin_value = Number(mode.value === 'custom' ? custom.value : mode.value);
            if (mode.value === 'manual') payload.manual_prices = { [selectedKeys[0]]: Number(manual.value) };

            busy = true;
            controls();
            for (const field of fields) field.disabled = true;
            confirm.disabled = true;
            cancel.disabled = true;
            error.classList.add('hidden');
            try {
                if (!review) {
                    const preview = await post(endpoints.preview, payload);
                    if (preview.summary.to_create !== selectedKeys.length) throw Error('Sebagian produk sudah ada atau katalog berubah. Batal lalu ambil katalog kembali.');
                    review = preview.price_preview_token;
                    const {cost, sell, gross_profit} = preview.pricing;
                    const label = single ? '' : 'Total ';
                    pricing.textContent = `${label}Modal: ${fmt(cost)} · ${label}Harga jual: ${fmt(sell)} · ${label}Laba kotor sebelum biaya: ${fmt(gross_profit)}`;
                    pricing.classList.toggle('text-rose-700', gross_profit <= 0);
                    pricing.classList.remove('hidden');
                    if (single) $('vpm-live-pricing').classList.add('hidden');
                    confirm.textContent = saveLabel;
                    return;
                }

                const result = await post(endpoints.execute, {...payload, price_preview_token: review});
                if (single) {
                    if (result.added !== 1 || result.failed) throw Error(result.failures?.[0]?.reason || result.message || 'Produk tidak ditambahkan.');
                    window.location.assign(`${endpoints.master}?search=${encodeURIComponent(selected.provider_code)}#produk-toko`);
                } else {
                    window.alert(result.message);
                    const destination = new URL(`${endpoints.master}#produk-toko`, window.location.href);
                    if (destination.pathname === window.location.pathname && destination.search === window.location.search) {
                        window.location.hash = destination.hash;
                        window.location.reload();
                    } else {
                        window.location.assign(destination.href);
                    }
                }
            } catch (exception) {
                clearReview();
                error.textContent = exception.message;
                error.classList.remove('hidden');
            } finally {
                busy = false;
                mode.disabled = false;
                publication.disabled = false;
                confirm.disabled = false;
                cancel.disabled = false;
                updateFields();
                controls();
            }
        });

        return () => {
            mode.value = 'tiered';
            custom.value = '';
            publication.value = 'web_only';
            clearReview();
            updateFields();
            modal.showModal();
        };
    }
    if (canManage) {
        const openSingle = importDialog('vpm', {
            form: $('vpm-import-form'), modal: $('vpm-confirm-modal'), error: $('vpm-dialog-error'),
            keys: () => selected ? [selected.key] : [], single: true,
        });
        const openBulk = importDialog('vpm-bulk', {
            form: $('vpm-bulk-form'), modal: $('vpm-bulk-modal'), error: $('vpm-bulk-error'),
            keys: () => [...selectedKeys], single: false,
        });
        on('vpm-add-selected', 'click', () => {
            if (busy || loading || !selectedKeys.size) return;
            $('vpm-bulk-count').textContent = `${selectedKeys.size} produk akan ditambahkan ke toko.`;
            openBulk();
        });
        on('vpm-tbody', 'click', event => {
            const button = event.target.closest('[data-add]');
            if (busy || loading || !button) return;
            selected = items.find(item => item.key === button.dataset.add && !item.is_imported);
            if (!selected) return;
            $('vpm-product-name').textContent = selected.name;
            $('vpm-product-code').textContent = `${selected.operator_name} · ${selected.provider_code}`;
            $('vpm-product-cost').textContent = fmt(selected.cost_price);
            $('vpm-stock-warning').classList.toggle('hidden', selected.available);
            $('vpm-sell-price').value = recommended(selected.cost_price);
            openSingle();
        });
    }
    renderMeta();
    if (canManage && !catalog.has_snapshot) {
        refreshCatalog();
    } else {
        load();
    }
})();
</script>
