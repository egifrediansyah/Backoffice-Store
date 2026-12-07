<?php

namespace App\Services;

use App\Jobs\SendWhatsappJob;
use App\Models\AppSetting;
use App\Support\PhoneHelper;

class AdminAlertService
{
    public function notify(string $message): void
    {
        $configuredFromDb = AppSetting::getValue('admin_whatsapp_phones');
        $rawPhones = $configuredFromDb !== null
            ? array_values(array_filter(array_map('trim', explode(',', $configuredFromDb))))
            : (array) config('services.whatsapp.admin_phones', []);

        if ($rawPhones === []) {
            return;
        }

        $driver = (string) config('services.whatsapp.driver', 'starsender');
        $rawBotPhone = $driver === 'baileys'
            ? (string) config('services.baileys.bot_phone', '')
            : (string) config('services.starsender.bot_phone', '');
        $botPhone = PhoneHelper::normalize($rawBotPhone);

        $sent = [];

        foreach ($rawPhones as $rawPhone) {
            $phone = PhoneHelper::normalize((string) $rawPhone);

            if ($phone === '' || ($botPhone !== '' && $phone === $botPhone) || isset($sent[$phone])) {
                continue;
            }

            $sent[$phone] = true;
            SendWhatsappJob::dispatch($phone, $message, null, 'SYSTEM');
        }
    }
}
