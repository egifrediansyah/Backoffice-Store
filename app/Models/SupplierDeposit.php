<?php

namespace App\Models;

use Database\Factories\SupplierDepositFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SupplierDeposit extends Model
{
    /** @use HasFactory<SupplierDepositFactory> */
    use HasFactory;

    protected $fillable = [
        'kode',
        'metode',
        'status',
        'nominal',
        'kode_unik',
        'biaya_admin',
        'total_transfer',
        'pay',
        'pay_name',
        'provider_created_at',
        'expired_at',
        'raw_response',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'nominal' => 'integer',
            'kode_unik' => 'integer',
            'biaya_admin' => 'integer',
            'total_transfer' => 'integer',
            'raw_response' => 'array',
        ];
    }

    public function isQrUrl(): bool
    {
        $pay = trim((string) $this->pay);

        return str_starts_with($pay, 'http://') || str_starts_with($pay, 'https://');
    }
}
