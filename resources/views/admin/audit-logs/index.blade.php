@extends('layouts.admin')

@section('title', 'Audit Log Operator')

@section('content')
<div class="flex flex-wrap justify-between items-center gap-4 mb-5">
    <div>
        <h2 class="text-2xl font-bold text-slate-900">Audit Log Aktivitas Operator</h2>
        <p class="text-xs text-slate-500 mt-1">Rekaman otomatis setiap tindakan penting di backoffice (Konfirmasi Bayar, Refund, Edit Harga, Deposit, Ubah Role).</p>
    </div>
</div>

<form method="GET" class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 mb-4 flex flex-wrap gap-2 text-xs">
    <input type="text" name="search" value="{{ request('search') }}" placeholder="Cari keterangan, nama, atau invoice..." class="border border-slate-200 rounded-xl px-3 py-1.5 w-60">
    <select name="user_id" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white">
        <option value="">Semua User</option>
        @foreach($users as $u)
            <option value="{{ $u->id }}" @selected((int) request('user_id') === $u->id)>{{ $u->name }}</option>
        @endforeach
    </select>
    <select name="action" class="border border-slate-200 rounded-xl px-2.5 py-1.5 bg-white">
        <option value="">Semua Aksi</option>
        @foreach($actions as $act)
            <option value="{{ $act }}" @selected(request('action') === $act)>{{ $act }}</option>
        @endforeach
    </select>
    <button class="px-3.5 py-1.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold">Filter</button>
    @if(request()->hasAny(['search', 'user_id', 'action']))
        <a href="{{ route('admin.audit-logs.index') }}" class="px-3 py-1.5 rounded-xl bg-slate-100 text-slate-700">Reset</a>
    @endif
</form>

<div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-x-auto">
    <table class="w-full text-sm text-left">
        <thead class="bg-slate-50 text-xs text-slate-500 border-b border-slate-200">
            <tr>
                <th class="p-3">Waktu</th>
                <th class="p-3">Pelaku</th>
                <th class="p-3">Aksi</th>
                <th class="p-3">Keterangan &amp; Detail</th>
                <th class="p-3">IP</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 text-xs">
            @forelse($logs as $log)
                <tr class="hover:bg-slate-50 align-top">
                    <td class="p-3 whitespace-nowrap text-slate-500">{{ $log->created_at->format('d M Y · H:i:s') }}</td>
                    <td class="p-3">
                        <div class="font-semibold text-slate-900">{{ $log->user_name ?? 'System' }}</div>
                        <div class="text-[11px] text-slate-400">{{ $log->user_email }}</div>
                    </td>
                    <td class="p-3">
                        <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 font-mono text-[11px] font-semibold">{{ $log->action }}</span>
                    </td>
                    <td class="p-3">
                        <div class="text-slate-800">{{ $log->description }}</div>
                        @if($log->properties)
                            <details class="mt-1">
                                <summary class="cursor-pointer text-[11px] text-indigo-600 select-none">Lihat metadata</summary>
                                <pre class="mt-1 p-2 rounded bg-slate-900 text-emerald-300 text-[10px] overflow-x-auto">{{ json_encode($log->properties, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                            </details>
                        @endif
                    </td>
                    <td class="p-3 font-mono text-[11px] text-slate-400">{{ $log->ip_address ?? '-' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="p-8 text-center text-slate-400">Belum ada catatan aktivitas operator.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="mt-4">{{ $logs->links() }}</div>
@endsection
