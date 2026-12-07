<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'role', 'permissions', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLE_OWNER = 'owner';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_OPERATOR = 'operator';

    public const ROLE_CS = 'cs';

    public const ROLE_FINANCE = 'finance';

    /**
     * @var array<string, string>
     */
    public const ROLE_LABELS = [
        self::ROLE_OWNER => 'Owner (Pemilik — Akses Penuh)',
        self::ROLE_ADMIN => 'Admin Operasional',
        self::ROLE_OPERATOR => 'Operator Transaksi',
        self::ROLE_CS => 'Customer Service (CS)',
        self::ROLE_FINANCE => 'Keuangan & Laporan',
    ];

    /**
     * @var array<string, string>
     */
    public const AVAILABLE_PERMISSIONS = [
        'dashboard' => 'Dashboard Ringkas & Live State',
        'transactions.view' => 'Lihat Tracking Transaksi & Detail Log',
        'transactions.action' => 'Tindakan Transaksi (Konfirmasi Bayar, Alihkan, Retry, Refund)',
        'inbox' => 'Live Inbox WA & Takeover CS',
        'products.view' => 'Lihat Katalog Game & Produk',
        'products.manage' => 'Ubah Harga, Aktif/Nonaktif, Bulk & Sync TokoVoucher',
        'reports' => 'Akumulasi Transaksi Bulanan & Export CSV',
        'deposit' => 'Saldo & Tiket Deposit TokoVoucher',
        'whatsapp' => 'WhatsApp Gateway (Scan QR / Restart)',
        'webhooks' => 'Log Webhook Masuk (GoPay / WA / TokoVoucher)',
        'audit_logs' => 'Audit Log Aktivitas Operator',
        'settings' => 'Pengaturan Toko & Maintenance Bot',
        'users.manage' => 'Kelola User & Role Hak Akses',
    ];

    /**
     * @var array<string, array<int, string>>
     */
    public const ROLE_PRESETS = [
        self::ROLE_ADMIN => [
            'dashboard',
            'transactions.view',
            'transactions.action',
            'inbox',
            'products.view',
            'products.manage',
            'reports',
            'deposit',
            'whatsapp',
            'webhooks',
            'audit_logs',
        ],
        self::ROLE_OPERATOR => [
            'dashboard',
            'transactions.view',
            'transactions.action',
            'inbox',
            'products.view',
        ],
        self::ROLE_CS => [
            'dashboard',
            'transactions.view',
            'inbox',
        ],
        self::ROLE_FINANCE => [
            'dashboard',
            'transactions.view',
            'reports',
            'deposit',
            'webhooks',
        ],
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'permissions' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }

    public function hasPermission(string $permission): bool
    {
        if (! ($this->is_active ?? true)) {
            return false;
        }

        if ($this->isOwner()) {
            return true;
        }

        return in_array($permission, (array) ($this->permissions ?? []), true);
    }

    /**
     * @return array<int, string>
     */
    public function effectivePermissions(): array
    {
        if ($this->isOwner()) {
            return array_keys(self::AVAILABLE_PERMISSIONS);
        }

        return array_values(array_intersect(
            array_keys(self::AVAILABLE_PERMISSIONS),
            (array) ($this->permissions ?? [])
        ));
    }

    public function roleLabel(): string
    {
        return self::ROLE_LABELS[$this->role] ?? ucfirst((string) $this->role);
    }

    public function firstAccessibleRouteName(): string
    {
        $map = [
            'dashboard' => 'admin.dashboard',
            'transactions.view' => 'admin.transactions.index',
            'inbox' => 'admin.inbox.index',
            'products.view' => 'admin.products.index',
            'reports' => 'admin.reports.index',
            'deposit' => 'admin.deposit.index',
            'whatsapp' => 'admin.whatsapp.index',
            'webhooks' => 'admin.webhooks.index',
            'audit_logs' => 'admin.audit-logs.index',
            'settings' => 'admin.settings.index',
            'users.manage' => 'admin.users.index',
        ];

        foreach ($map as $perm => $routeName) {
            if ($this->hasPermission($perm)) {
                return $routeName;
            }
        }

        return 'admin.dashboard';
    }
}
