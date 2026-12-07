<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingController extends Controller
{
    public function index(): View
    {
        $settings = [
            'store_name' => AppSetting::getValue('store_name', (string) config('app.name', 'MYSTRÉ Store')),
            'bot_maintenance_mode' => AppSetting::getValue('bot_maintenance_mode', '0') === '1',
            'bot_maintenance_message' => AppSetting::getValue(
                'bot_maintenance_message',
                '🛠️ Maaf kak, sistem topup otomatis sedang dalam pemeliharaan sebentar. Silakan coba beberapa menit lagi atau hubungi *admin* ya 🙏'
            ),
            'admin_whatsapp_phones' => AppSetting::getValue(
                'admin_whatsapp_phones',
                implode(', ', (array) config('services.whatsapp.admin_phones', []))
            ),
            'bot_auto_resume_minutes' => AppSetting::getValue(
                'bot_auto_resume_minutes',
                (string) config('services.whatsapp.bot_auto_resume_minutes', 120)
            ),
            'id_check_max_attempts' => AppSetting::getValue(
                'id_check_max_attempts',
                (string) config('services.whatsapp.id_check_max_attempts', 5)
            ),
            'id_check_decay_minutes' => AppSetting::getValue(
                'id_check_decay_minutes',
                (string) config('services.whatsapp.id_check_decay_minutes', 15)
            ),
        ];

        return view('admin.settings.index', compact('settings'));
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'store_name' => ['required', 'string', 'max:100'],
            'bot_maintenance_mode' => ['nullable', 'boolean'],
            'bot_maintenance_message' => ['required', 'string', 'max:500'],
            'admin_whatsapp_phones' => ['nullable', 'string', 'max:500'],
            'bot_auto_resume_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'id_check_max_attempts' => ['required', 'integer', 'min:1', 'max:50'],
            'id_check_decay_minutes' => ['required', 'integer', 'min:1', 'max:180'],
        ]);

        AppSetting::setMany([
            'store_name' => trim($data['store_name']),
            'bot_maintenance_mode' => $request->boolean('bot_maintenance_mode') ? '1' : '0',
            'bot_maintenance_message' => trim($data['bot_maintenance_message']),
            'admin_whatsapp_phones' => trim((string) ($data['admin_whatsapp_phones'] ?? '')),
            'bot_auto_resume_minutes' => (string) $data['bot_auto_resume_minutes'],
            'id_check_max_attempts' => (string) $data['id_check_max_attempts'],
            'id_check_decay_minutes' => (string) $data['id_check_decay_minutes'],
        ]);

        ActivityLog::record(
            'settings.update',
            'Memperbarui pengaturan toko & bot WhatsApp',
            'AppSetting',
            null,
            [
                'store_name' => trim($data['store_name']),
                'bot_maintenance_mode' => $request->boolean('bot_maintenance_mode'),
            ],
        );

        return back()->with('success', 'Pengaturan toko & bot berhasil disimpan dan langsung aktif.');
    }
}
