<?php

namespace Database\Factories;

use App\Models\SupplierDeposit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupplierDeposit>
 */
class SupplierDepositFactory extends Factory
{
    public function definition(): array
    {
        $nominal = fake()->randomElement([50000, 100000, 200000]);
        $kodeUnik = fake()->numberBetween(10, 999);

        return [
            'kode' => 'qris',
            'metode' => 'QRIS',
            'status' => 'pending',
            'nominal' => $nominal,
            'kode_unik' => $kodeUnik,
            'biaya_admin' => 0,
            'total_transfer' => $nominal + $kodeUnik,
            'pay' => 'https://example.com/qris-sample.png',
            'pay_name' => 'VIPAYMENT',
            'provider_created_at' => now()->format('Y-m-d H:i:s'),
            'expired_at' => now()->addHours(2)->format('Y-m-d H:i:s'),
            'raw_response' => [],
        ];
    }
}
