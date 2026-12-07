<?php

namespace App\Support;

class PhoneHelper
{
    /**
     * Normalize WhatsApp phone/JID into standard 628xxx format.
     */
    public static function normalize(string $raw): string
    {
        $clean = explode('@', trim($raw))[0];
        $digits = preg_replace('/\D+/', '', $clean) ?? '';

        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }

        return $digits;
    }
}
