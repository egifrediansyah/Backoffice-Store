@extends('layouts.admin')

@section('title', 'Game & Produk')
@section('responsive-admin-nav', 'enabled')

@section('content')
@php $canManage = auth()->user()?->hasPermission('products.manage'); @endphp

<div class="flex flex-wrap justify-between items-center gap-4 mb-5">
    <div>
        <h2 class="text-2xl font-bold text-slate-900">Game &amp; Produk (VIPayment)</h2>
        <p class="text-xs text-slate-500 mt-1">Tarik &amp; kelola katalog VIPayment, atur margin/publikasi, serta kelola produk aktif untuk Bot WA dan Web.</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        <div id="vpm-balance-pill" class="px-3.5 py-2 rounded-xl {{ !empty($balanceInfo['ok']) ? 'bg-emerald-50 border border-emerald-200' : 'bg-slate-100 border border-slate-200' }} text-xs">
            <span class="text-slate-500">Saldo VIPayment:</span>
            <strong id="vpm-balance-amount" class="{{ !empty($balanceInfo['ok']) ? 'text-emerald-700' : 'text-slate-600' }}">
                {{ !empty($balanceInfo['ok']) ? 'Rp '.number_format($balanceInfo['balance'], 0, ',', '.') : 'Belum terhubung' }}
            </strong>
        </div>
        @if(auth()->user()?->hasPermission('deposit'))
            <a href="{{ route('admin.deposit.index') }}" class="px-3.5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold">
                + Info Saldo
            </a>
        @endif
    </div>
</div>

<section id="produk-vipayment" class="mb-8">
    @include('admin.products._vipayment_manager')
</section>

<section id="produk-toko" class="scroll-mt-4">
    <h3 class="text-lg font-bold text-slate-900 mb-1">Produk toko ({{ number_format($products->total(), 0, ',', '.') }})</h3>
    <p class="text-sm text-slate-500 mb-4">Kelola harga dan status produk yang sudah Anda pilih. <a href="#produk-vipayment" class="text-indigo-700 font-semibold">Tambah produk VIPayment</a></p>
    @include('admin.products._local_products')
</section>

<script>
(() => {
    const menu = document.getElementById('admin-mobile-menu');
    const sidebar = document.getElementById('admin-sidebar');
    menu?.addEventListener('click', () => {
        const open = sidebar?.classList.toggle('hidden') === false;
        sidebar?.classList.toggle('flex', open);
        menu.setAttribute('aria-expanded', String(open));
    });

    const store = document.getElementById('produk-toko');
    const catalog = document.getElementById('produk-vipayment');
    const alignmentTolerance = 64;
    let previousStoreTop = store.getBoundingClientRect().top + window.scrollY;
    const alignStore = () => {
        if (window.location.hash === '#produk-toko') store.scrollIntoView({ block: 'start' });
    };

    window.addEventListener('pageshow', event => {
        if (!event.persisted) requestAnimationFrame(alignStore);
    });

    new ResizeObserver(() => {
        const storeTop = store.getBoundingClientRect().top;
        const wasAtStore = Math.abs(previousStoreTop - window.scrollY) <= alignmentTolerance;
        previousStoreTop = storeTop + window.scrollY;

        if (wasAtStore && Math.abs(storeTop) > alignmentTolerance) alignStore();
    }).observe(catalog);
})();
</script>
@endsection
