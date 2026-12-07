<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(): View
    {
        $users = User::query()
            ->orderByRaw("CASE WHEN role = 'owner' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get();

        $availablePermissions = User::AVAILABLE_PERMISSIONS;
        $rolePresets = User::ROLE_PRESETS;
        $roleLabels = collect(User::ROLE_LABELS)->except(User::ROLE_OWNER)->all();

        return view('admin.users.index', compact(
            'users',
            'availablePermissions',
            'rolePresets',
            'roleLabels',
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $allowedRoles = [User::ROLE_ADMIN, User::ROLE_OPERATOR, User::ROLE_CS, User::ROLE_FINANCE];
        $allowedPermissionKeys = array_keys(User::AVAILABLE_PERMISSIONS);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'max:100'],
            'role' => ['required', Rule::in($allowedRoles)],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in($allowedPermissionKeys)],
        ]);

        $permissions = $data['permissions'] ?? (User::ROLE_PRESETS[$data['role']] ?? []);

        $created = User::query()->create([
            'name' => trim($data['name']),
            'email' => strtolower(trim($data['email'])),
            'password' => Hash::make($data['password']),
            'role' => $data['role'],
            'permissions' => array_values(array_unique($permissions)),
            'is_active' => true,
        ]);

        ActivityLog::record(
            'user.create',
            "Menambahkan user {$created->name} ({$created->email}) sebagai {$created->role}",
            'User',
            $created->id,
            ['role' => $created->role, 'permissions' => $created->permissions],
        );

        return back()->with('success', "User {$created->name} berhasil dibuat dengan role {$created->role}.");
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        /** @var User|null $actor */
        $actor = Auth::user();

        if ($user->isOwner() && $actor?->id !== $user->id) {
            return back()->with('error', 'Akun Pemilik (Owner) dilindungi dan tidak dapat diubah oleh akun lain.');
        }

        if ($user->isOwner()) {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:120'],
                'email' => ['required', 'email', 'max:160', Rule::unique('users', 'email')->ignore($user->id)],
                'password' => ['nullable', 'string', 'min:6', 'max:100'],
            ]);

            $payload = [
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
            ];
            if (! empty($data['password'])) {
                $payload['password'] = Hash::make($data['password']);
            }

            $user->update($payload);

            ActivityLog::record('user.update_owner', "Owner memperbarui profil akun {$user->email}", 'User', $user->id);

            return back()->with('success', 'Profil Owner diperbarui (hak akses penuh tetap terkunci).');
        }

        $allowedRoles = [User::ROLE_ADMIN, User::ROLE_OPERATOR, User::ROLE_CS, User::ROLE_FINANCE];
        $allowedPermissionKeys = array_keys(User::AVAILABLE_PERMISSIONS);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:6', 'max:100'],
            'role' => ['required', Rule::in($allowedRoles)],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in($allowedPermissionKeys)],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $payload = [
            'name' => trim($data['name']),
            'email' => strtolower(trim($data['email'])),
            'role' => $data['role'],
            'permissions' => array_values(array_unique($data['permissions'] ?? [])),
            'is_active' => $request->boolean('is_active'),
        ];

        if (! empty($data['password'])) {
            $payload['password'] = Hash::make($data['password']);
        }

        $user->update($payload);

        ActivityLog::record(
            'user.update',
            "Memperbarui role/akses user {$user->name} ({$user->email})",
            'User',
            $user->id,
            ['role' => $user->role, 'is_active' => $user->is_active, 'permissions' => $user->permissions],
        );

        return back()->with('success', "Akses untuk {$user->name} berhasil diperbarui.");
    }

    public function destroy(User $user): RedirectResponse
    {
        if ($user->isOwner()) {
            return back()->with('error', 'Akun Pemilik (Owner) tidak dapat dihapus.');
        }

        if ($user->id === Auth::id()) {
            return back()->with('error', 'Tidak dapat menghapus akun yang sedang login.');
        }

        $label = "{$user->name} ({$user->email})";
        $targetId = $user->id;
        $user->delete();

        ActivityLog::record('user.delete', "Menghapus user {$label}", 'User', $targetId);

        return back()->with('success', "User {$label} berhasil dihapus.");
    }
}
