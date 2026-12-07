<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class AppSetting extends Model
{
    private const CACHE_KEY = 'app_settings_map';

    protected $fillable = [
        'key',
        'value',
    ];

    /**
     * @return array<string, ?string>
     */
    public static function allMap(): array
    {
        try {
            if (! Schema::hasTable('app_settings')) {
                return [];
            }

            return Cache::remember(self::CACHE_KEY, now()->addMinutes(30), function (): array {
                return static::query()
                    ->pluck('value', 'key')
                    ->map(fn ($v): ?string => $v !== null ? (string) $v : null)
                    ->all();
            });
        } catch (\Throwable) {
            return [];
        }
    }

    public static function getValue(string $key, ?string $default = null): ?string
    {
        $map = static::allMap();

        if (! array_key_exists($key, $map) || $map[$key] === null || $map[$key] === '') {
            return $default;
        }

        return $map[$key];
    }

    public static function setMany(array $pairs): void
    {
        foreach ($pairs as $key => $value) {
            static::query()->updateOrCreate(
                ['key' => (string) $key],
                ['value' => $value !== null ? (string) $value : null],
            );
        }

        Cache::forget(self::CACHE_KEY);
    }
}
