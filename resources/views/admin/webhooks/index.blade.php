@extends('layouts.admin')

@section('title', 'Webhook Logs')

@section('content')
<div class="flex flex-wrap justify-between items-center gap-4 mb-5">
    <div>
        <h2 class="text-2xl font-bold text-slate-900">Webhook Inspector</h2>
        <p class="text-xs text-slate-500 mt-1">Log notifikasi masuk dari WhatsApp, GoPay Merchant (MacroDroid), Tripay, dan TokoVoucher.</p>
    </div>
    <form method="GET" class="flex gap-2 text-sm">
        <select name="source" class="border border-slate-200 rounded-xl px-3 py-1.5 bg-white">
            <option value="">Semua Source</option>
            @foreach(['gopay_merchant', 'qris_mutation', 'baileys', 'starsender', 'tripay', 'tokovoucher'] as $src)
                <option value="{{ $src }}" @selected(request('source') === $src)>{{ strtoupper($src) }}</option>
            @endforeach
        </select>
        <button class="px-4 py-1.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold">Filter</button>
    </form>
</div>

<div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-x-auto">
    <table class="w-full text-sm text-left">
        <thead class="bg-slate-50 text-xs text-slate-500 border-b border-slate-200">
            <tr>
                <th class="p-3">Waktu</th>
                <th class="p-3">Source</th>
                <th class="p-3">Event &amp; Keterangan</th>
                <th class="p-3">HTTP</th>
                <th class="p-3">Payload JSON</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @forelse($logs as $log)
                <tr>
                    <td class="p-3 text-xs text-slate-500 whitespace-nowrap">{{ $log->created_at->format('d/m H:i:s') }}</td>
                    <td class="p-3 uppercase font-semibold text-xs text-indigo-600">{{ $log->source }}</td>
                    <td class="p-3 text-xs">
                        <div class="font-medium text-slate-800">{{ $log->event ?? '-' }}</div>
                        <div class="text-slate-500 mt-0.5">{{ $log->reference ?? '-' }} {{ $log->notes ? "· {$log->notes}" : '' }}</div>
                    </td>
                    <td class="p-3 text-xs">
                        <span class="px-2 py-0.5 rounded-full font-semibold {{ (int) $log->http_status >= 400 ? 'bg-rose-100 text-rose-700' : 'bg-emerald-100 text-emerald-700' }}">{{ $log->http_status }}</span>
                    </td>
                    <td class="p-3">
                        <details>
                            <summary class="cursor-pointer text-xs text-indigo-600 hover:underline font-medium">Lihat Payload</summary>
                            <pre class="mt-2 p-2.5 bg-slate-900 text-slate-100 rounded-xl text-[11px] overflow-x-auto max-w-xl">{{ json_encode($log->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                        </details>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="p-8 text-center text-slate-400">Belum ada log webhook.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="mt-4">{{ $logs->links() }}</div>
@endsection
