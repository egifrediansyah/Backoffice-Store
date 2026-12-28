<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupplierDeposit;
use App\Services\VipaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SupplierDepositController extends Controller
{
    public function index(Request $request, VipaymentService $vipayment): View
    {
        $balanceInfo = $vipayment->getCachedBalance($request->boolean('refresh'));
        $deposits = SupplierDeposit::query()->latest()->limit(15)->get();

        return view('admin.deposit.index', compact(
            'balanceInfo',
            'deposits',
        ));
    }

    public function store(): RedirectResponse
    {
        return redirect()
            ->route('admin.deposit.index')
            ->with('error', 'VIPayment tidak menyediakan API tiket deposit otomatis. Silakan lakukan topup saldo langsung melalui website resmi https://vip-reseller.co.id.');
    }

    public function refreshBalance(VipaymentService $vipayment): RedirectResponse
    {
        $balanceInfo = $vipayment->getCachedBalance(true);

        if (! $balanceInfo['ok']) {
            return back()->with('error', $balanceInfo['message'] ?? 'Gagal mengecek saldo VIPayment.');
        }

        return back()->with(
            'success',
            'Saldo VIPayment diperbarui: Rp '.number_format($balanceInfo['balance'], 0, ',', '.').'.',
        );
    }
}
