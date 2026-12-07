@extends('layouts.admin')

@section('title', 'User & Role Hak Akses')

@section('content')
<div class="flex flex-wrap justify-between items-center gap-4 mb-6">
    <div>
        <h2 class="text-2xl font-bold text-slate-900">User &amp; Role Hak Akses</h2>
        <p class="text-xs text-slate-500 mt-1">Atur siapa saja yang bisa masuk ke backoffice dan fitur apa yang boleh diakses. Akun Owner dilindungi permanen.</p>
    </div>
</div>

{{-- Tambah User / Operator Baru --}}
<details class="bg-white rounded-2xl shadow-sm border border-slate-200 p-5 mb-6" open>
    <summary class="cursor-pointer font-bold text-sm text-slate-900 select-none">
        + Tambah User / Operator Baru
    </summary>
    <form method="POST" action="{{ route('admin.users.store') }}" class="mt-4 pt-4 border-t border-slate-100 space-y-4">
        @csrf
        <div class="grid grid-cols-1 md:grid-cols-4 gap-3 text-sm">
            <div>
                <label class="block text-xs text-slate-500 mb-1">Nama</label>
                <input type="text" name="name" required placeholder="Contoh: Operator Shift Malam" class="w-full border border-slate-200 rounded-xl px-3 py-2">
            </div>
            <div>
                <label class="block text-xs text-slate-500 mb-1">Email Login</label>
                <input type="email" name="email" required placeholder="operator@toko.com" class="w-full border border-slate-200 rounded-xl px-3 py-2">
            </div>
            <div>
                <label class="block text-xs text-slate-500 mb-1">Password</label>
                <input type="password" name="password" required minlength="6" placeholder="Min. 6 karakter" class="w-full border border-slate-200 rounded-xl px-3 py-2">
            </div>
            <div>
                <label class="block text-xs text-slate-500 mb-1">Preset Role</label>
                <select name="role" id="new-user-role" class="w-full border border-slate-200 rounded-xl px-3 py-2 bg-white">
                    @foreach($roleLabels as $roleKey => $roleTitle)
                        <option value="{{ $roleKey }}" @selected($roleKey === 'operator')>{{ $roleTitle }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div>
            <div class="text-xs font-semibold text-slate-700 mb-2">Hak Akses Fitur (bisa dicustom bebas per user):</div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-2 text-xs">
                @foreach($availablePermissions as $permKey => $permLabel)
                    <label class="flex items-start gap-2 p-2.5 rounded-xl border border-slate-200 hover:bg-slate-50 cursor-pointer">
                        <input type="checkbox"
                               name="permissions[]"
                               value="{{ $permKey }}"
                               data-new-perm
                               @checked(in_array($permKey, $rolePresets['operator'] ?? [], true))
                               class="mt-0.5">
                        <span>{{ $permLabel }}</span>
                    </label>
                @endforeach
            </div>
        </div>

        <button class="px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold shadow-sm">
            Simpan User Baru
        </button>
    </form>
</details>

{{-- Daftar User --}}
<div class="space-y-4">
    @foreach($users as $user)
        <div class="bg-white rounded-2xl shadow-sm border {{ $user->isOwner() ? 'border-amber-300 bg-amber-50/20' : 'border-slate-200' }} p-5">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
                <div class="flex items-center gap-2.5">
                    <span class="font-bold text-base text-slate-900">{{ $user->name }}</span>
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold {{ $user->isOwner() ? 'bg-amber-500 text-slate-950' : ($user->is_active ? 'bg-indigo-100 text-indigo-700' : 'bg-rose-100 text-rose-700') }}">
                        {{ $user->roleLabel() }}
                    </span>
                    @if(! $user->is_active)
                        <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-rose-100 text-rose-700">Nonaktif</span>
                    @endif
                </div>
                <div class="text-xs font-mono text-slate-500">{{ $user->email }}</div>
            </div>

            @if($user->isOwner())
                <div class="rounded-xl bg-amber-50 border border-amber-200 px-3.5 py-2.5 text-xs text-amber-900 mb-3">
                    🔒 <strong>Akun Pemilik (Owner)</strong> — Memiliki akses penuh ke seluruh fitur dan <strong>dilindungi</strong> agar role/hak aksesnya tidak bisa diubah atau dihapus oleh akun lain.
                </div>
                @if(auth()->id() === $user->id)
                    <form method="POST" action="{{ route('admin.users.update', $user) }}" class="grid grid-cols-1 md:grid-cols-4 gap-3 text-xs items-end">
                        @csrf
                        @method('PUT')
                        <div>
                            <label class="block text-slate-500 mb-1">Nama Pemilik</label>
                            <input type="text" name="name" value="{{ $user->name }}" required class="w-full border border-slate-200 rounded-xl px-3 py-1.5 bg-white">
                        </div>
                        <div>
                            <label class="block text-slate-500 mb-1">Email</label>
                            <input type="email" name="email" value="{{ $user->email }}" required class="w-full border border-slate-200 rounded-xl px-3 py-1.5 bg-white">
                        </div>
                        <div>
                            <label class="block text-slate-500 mb-1">Ganti Password (opsional)</label>
                            <input type="password" name="password" placeholder="Kosongkan jika tetap" class="w-full border border-slate-200 rounded-xl px-3 py-1.5 bg-white">
                        </div>
                        <button class="px-4 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-semibold">Simpan Profil Owner</button>
                    </form>
                @endif
            @else
                <form method="POST" action="{{ route('admin.users.update', $user) }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <div class="grid grid-cols-1 md:grid-cols-5 gap-3 text-xs items-end">
                        <div>
                            <label class="block text-slate-500 mb-1">Nama</label>
                            <input type="text" name="name" value="{{ $user->name }}" required class="w-full border border-slate-200 rounded-xl px-3 py-1.5 bg-white">
                        </div>
                        <div>
                            <label class="block text-slate-500 mb-1">Email</label>
                            <input type="email" name="email" value="{{ $user->email }}" required class="w-full border border-slate-200 rounded-xl px-3 py-1.5 bg-white">
                        </div>
                        <div>
                            <label class="block text-slate-500 mb-1">Reset Password (opsional)</label>
                            <input type="password" name="password" placeholder="Kosongkan jika tetap" class="w-full border border-slate-200 rounded-xl px-3 py-1.5 bg-white">
                        </div>
                        <div>
                            <label class="block text-slate-500 mb-1">Role</label>
                            <select name="role" data-edit-role="{{ $user->id }}" class="w-full border border-slate-200 rounded-xl px-3 py-1.5 bg-white">
                                @foreach($roleLabels as $roleKey => $roleTitle)
                                    <option value="{{ $roleKey }}" @selected($user->role === $roleKey)>{{ $roleTitle }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="flex items-center gap-2 pb-1.5">
                            <input type="checkbox" id="active-{{ $user->id }}" name="is_active" value="1" @checked($user->is_active)>
                            <label for="active-{{ $user->id }}" class="font-semibold text-slate-700 cursor-pointer">Akun Aktif</label>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-2 text-xs">
                        @foreach($availablePermissions as $permKey => $permLabel)
                            <label class="flex items-start gap-2 p-2 rounded-xl border border-slate-200 hover:bg-slate-50 cursor-pointer">
                                <input type="checkbox"
                                       name="permissions[]"
                                       value="{{ $permKey }}"
                                       data-user-perm="{{ $user->id }}"
                                       @checked($user->hasPermission($permKey))
                                       class="mt-0.5">
                                <span>{{ $permLabel }}</span>
                            </label>
                        @endforeach
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-100">
                        <button class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold">
                            Simpan Perubahan Akses
                        </button>
                </form>
                <form method="POST" action="{{ route('admin.users.destroy', $user) }}" onsubmit="return confirm('Hapus user {{ $user->name }}?')">
                    @csrf
                    @method('DELETE')
                    <button class="px-3.5 py-2 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-semibold border border-rose-200">
                        Hapus User
                    </button>
                </form>
                    </div>
            @endif
        </div>
    @endforeach
</div>

<script>
    (() => {
        const presets = @json($rolePresets);

        const applyPreset = (role, checkboxes) => {
            const list = presets[role] || [];
            checkboxes.forEach((cb) => {
                cb.checked = list.includes(cb.value);
            });
        };

        const newRole = document.getElementById('new-user-role');
        if (newRole) {
            newRole.addEventListener('change', () => {
                applyPreset(newRole.value, document.querySelectorAll('[data-new-perm]'));
            });
        }

        document.querySelectorAll('[data-edit-role]').forEach((select) => {
            select.addEventListener('change', () => {
                const userId = select.getAttribute('data-edit-role');
                applyPreset(select.value, document.querySelectorAll(`[data-user-perm="${userId}"]`));
            });
        });
    })();
</script>
@endsection
