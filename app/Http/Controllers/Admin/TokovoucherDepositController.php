<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\NormalizesCurrencyInput;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\TokovoucherDeposit;
use App\Services\TokovoucherService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class TokovoucherDepositController extends Controller
{
    use NormalizesCurrencyInput;

    public function index(Request $request, TokovoucherService $tokovoucher): View
    {
        $balanceInfo = $tokovoucher->getCachedBalance($request->boolean('refresh'));
        $methodPresets = $tokovoucher->depositMethodPresets();
        $deposits = TokovoucherDeposit::query()->latest()->limit(15)->get();

        $activeDepositId = session('active_deposit_id');
        $activeDeposit = $activeDepositId
            ? $deposits->firstWhere('id', $activeDepositId) ?? TokovoucherDeposit::query()->find($activeDepositId)
            : $deposits->first();

        return view('admin.deposit.index', compact(
            'balanceInfo',
            'methodPresets',
            'deposits',
            'activeDeposit',
        ));
    }

    public function store(Request $request, TokovoucherService $tokovoucher): RedirectResponse
    {
        $this->normalizeCurrencyFields($request, ['nominal']);

        if ($request->input('kode') === 'custom' && $request->filled('custom_kode')) {
            $request->merge(['kode' => trim((string) $request->input('custom_kode'))]);
        }

        $data = $request->validate([
            'nominal' => ['required', 'integer', 'min:1000', 'max:100000000'],
            'kode' => ['required', 'string', 'max:32', 'regex:/^[a-zA-Z0-9_-]+$/'],
        ], [
            'nominal.min' => 'Nominal deposit minimal Rp 1.000.',
            'kode.regex' => 'Kode metode hanya boleh huruf, angka, garis bawah, atau tanda hubung.',
        ]);

        $kode = strtolower(trim($data['kode']));
        $result = $tokovoucher->createDeposit((int) $data['nominal'], $kode);

        if (! $result['ok'] || empty($result['deposit'])) {
            return back()
                ->withInput()
                ->with('error', $result['message'] ?? 'Gagal membuat tiket deposit TokoVoucher.');
        }

        $info = $result['deposit'];

        $deposit = TokovoucherDeposit::query()->create([
            'kode' => $kode,
            'metode' => $info['metode'],
            'status' => $info['status'],
            'nominal' => $info['nominal'],
            'kode_unik' => $info['kode_unik'],
            'biaya_admin' => $info['biaya_admin'],
            'total_transfer' => $info['total_transfer'],
            'pay' => $info['pay'],
            'pay_name' => $info['pay_name'],
            'tokovoucher_created_at' => $info['created'],
            'expired_at' => $info['expired_at'],
            'raw_response' => $result['data'],
        ]);

        Cache::forget('tokovoucher_balance');

        ActivityLog::record(
            'deposit.create',
            'Membuat tiket deposit TokoVoucher Rp '.number_format($deposit->nominal, 0, ',', '.')." via {$deposit->metode}",
            'TokovoucherDeposit',
            $deposit->id,
            ['nominal' => $deposit->nominal, 'kode' => $kode],
        );

        return redirect()
            ->route('admin.deposit.index')
            ->with('active_deposit_id', $deposit->id)
            ->with('success', 'Tiket deposit berhasil dibuat! Silakan bayar sesuai total transfer sebelum kedaluwarsa.');
    }

    public function refreshBalance(TokovoucherService $tokovoucher): RedirectResponse
    {
        $balanceInfo = $tokovoucher->getCachedBalance(true);

        if (! $balanceInfo['ok']) {
            return back()->with('error', $balanceInfo['message'] ?? 'Gagal mengecek saldo TokoVoucher.');
        }

        return back()->with(
            'success',
            'Saldo TokoVoucher diperbarui: Rp '.number_format($balanceInfo['balance'], 0, ',', '.').'.',
        );
    }
}
