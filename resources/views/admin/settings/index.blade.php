@extends('layouts.admin')

@section('title', 'Pengaturan Toko & Bot')

@section('content')
<div class="mb-6">
    <h2 class="text-2xl font-bold text-slate-900">Pengaturan Toko &amp; Bot WhatsApp</h2>
    <p class="text-xs text-slate-500 mt-1">Atur nama toko, mode maintenance, daftar WA penerima alert admin, dan anti-spam tanpa perlu edit file `.env`.</p>
</div>

<form method="POST" action="{{ route('admin.settings.update') }}" class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 max-w-3xl space-y-5 text-sm">
    @csrf

    <div>
        <label class="block text-xs font-semibold text-slate-700 mb-1">Nama Toko / Brand</label>
        <input type="text" name="store_name" value="{{ $settings['store_name'] }}" required class="w-full border border-slate-200 rounded-xl px-3.5 py-2">
        <p class="text-[11px] text-slate-400 mt-1">Tampil di header chat bot WhatsApp dan sidebar panel.</p>
    </div>

    <div class="p-4 rounded-xl border border-amber-200 bg-amber-50/50 space-y-3">
        <label class="flex items-center gap-2.5 cursor-pointer font-semibold text-amber-900">
            <input type="checkbox" name="bot_maintenance_mode" value="1" @checked($settings['bot_maintenance_mode'])>
            <span>Aktifkan Mode Maintenance Bot WhatsApp</span>
        </label>
        <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Pesan Balasan Saat Maintenance</label>
            <textarea name="bot_maintenance_message" rows="2" required class="w-full border border-slate-200 rounded-xl px-3 py-2 text-xs bg-white">{{ $settings['bot_maintenance_message'] }}</textarea>
            <p class="text-[11px] text-slate-500 mt-1">Pembeli tetap bisa ketik <code>admin</code> untuk chat CS manual.</p>
        </div>
    </div>

    <div>
        <label class="block text-xs font-semibold text-slate-700 mb-1">Nomor WA Admin Penerima Alert (pisahkan koma)</label>
        <input type="text" name="admin_whatsapp_phones" value="{{ $settings['admin_whatsapp_phones'] }}" placeholder="628123456789, 628987654321" class="w-full border border-slate-200 rounded-xl px-3.5 py-2 font-mono text-xs">
        <p class="text-[11px] text-slate-400 mt-1">Menerima notifikasi gangguan supplier, klaim bayar, dan permintaan CS.</p>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Auto-Resume Bot CS (Menit)</label>
            <input type="number" name="bot_auto_resume_minutes" value="{{ $settings['bot_auto_resume_minutes'] }}" min="0" max="1440" required class="w-full border border-slate-200 rounded-xl px-3 py-2">
        </div>
        <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Maks Cek ID Baru / Sesi</label>
            <input type="number" name="id_check_max_attempts" value="{{ $settings['id_check_max_attempts'] }}" min="1" max="50" required class="w-full border border-slate-200 rounded-xl px-3 py-2">
        </div>
        <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Cooldown Spam Cek ID (Menit)</label>
            <input type="number" name="id_check_decay_minutes" value="{{ $settings['id_check_decay_minutes'] }}" min="1" max="180" required class="w-full border border-slate-200 rounded-xl px-3 py-2">
        </div>
    </div>

    <div class="pt-2">
        <button class="px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold shadow-sm">
            Simpan Pengaturan
        </button>
    </div>
</form>
@endsection
