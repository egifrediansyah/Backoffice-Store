<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\BaileysService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class WhatsappGatewayController extends Controller
{
    public function index(BaileysService $baileys): View
    {
        $driver = (string) config('services.whatsapp.driver', 'starsender');
        $gatewayStatus = $baileys->getStatus();

        return view('admin.whatsapp.index', compact('driver', 'gatewayStatus'));
    }

    public function restart(BaileysService $baileys): RedirectResponse
    {
        $res = $baileys->restart();
        ActivityLog::record('whatsapp.restart', 'Me-restart koneksi WhatsApp Gateway (Baileys)');

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    public function logout(BaileysService $baileys): RedirectResponse
    {
        $res = $baileys->logout();
        ActivityLog::record('whatsapp.logout', 'Logout perangkat WhatsApp Gateway (Baileys)');

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }
}
