<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Product extends Model
{
    public const REGION_ID = 'ID';

    public const REGION_GLOBAL = 'GLOBAL';

    public const CATEGORY_LABELS = [
        'diamond' => 'Diamond',
        'membership' => 'Membership & Pass',
        'first_topup' => 'First Top Up',
        'voucher' => 'Voucher',
        'pulsa_data' => 'Pulsa & Data',
        'ppob_ewallet' => 'PPOB & E-Wallet',
    ];

    /**
     * @var array<string, string>
     */
    private const COUNTRY_TO_REGION = [
        'indonesia' => 'ID',
        'malaysia' => 'MY',
        'singapore' => 'SG',
        'philippines' => 'PH',
        'russia' => 'RU',
        'brazil' => 'BR',
        'thailand' => 'TH',
        'turkey' => 'TR',
        'vietnam' => 'VN',
    ];

    protected $fillable = [
        'code',
        'provider_code',
        'service_type',
        'operator_id',
        'operator_name',
        'jenis_id',
        'jenis_name',
        'image_url',
        'name',
        'has_custom_name',
        'category',
        'has_custom_category',
        'has_custom_region',
        'region',
        'cost_price',
        'sell_price',
        'has_manual_price',
        'markup_percent',
        'markup_rounding',
        'is_active',
        'disabled_by_admin',
        'supplier_active',
        'show_in_bot',
        'show_in_web',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'operator_id' => 'integer',
            'jenis_id' => 'integer',
            'cost_price' => 'integer',
            'sell_price' => 'integer',
            'has_custom_name' => 'boolean',
            'has_custom_category' => 'boolean',
            'has_custom_region' => 'boolean',
            'has_manual_price' => 'boolean',
            'markup_percent' => 'decimal:2',
            'is_active' => 'boolean',
            'disabled_by_admin' => 'boolean',
            'supplier_active' => 'boolean',
            'show_in_bot' => 'boolean',
            'show_in_web' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('sell_price');
    }

    public function scopeForBot($query)
    {
        return $query->where('show_in_bot', true);
    }

    public function scopeForWeb($query)
    {
        return $query->where('show_in_web', true);
    }

    public function scopeForRegion($query, ?string $region = null)
    {
        if ($region === null || trim($region) === '') {
            return $query;
        }

        return $query->where('region', strtoupper(trim($region)));
    }

    public function scopeForGame($query, ?string $gameName = null)
    {
        if ($gameName === null || trim($gameName) === '') {
            return $query;
        }

        $normalized = mb_strtolower(trim($gameName));

        return $query->whereRaw(
            "LOWER(COALESCE(NULLIF(TRIM(operator_name), ''), 'mobile legends')) = ?",
            [$normalized]
        );
    }

    public function effectiveGameName(): string
    {
        $name = trim((string) ($this->operator_name ?? ''));

        return $name !== '' ? $name : 'Mobile Legends';
    }

    public function isMlbb(): bool
    {
        return self::isMlbbGame($this->effectiveGameName());
    }

    public function requiresServerId(): bool
    {
        return self::gameRequiresServerId($this->effectiveGameName());
    }

    public static function isMlbbGame(?string $gameName): bool
    {
        $name = trim((string) ($gameName ?? ''));

        if ($name === '') {
            return true;
        }

        return preg_match('/\b(mobile\s*legends|mlbb)\b/i', $name) === 1;
    }

    public static function gameRequiresServerId(?string $gameName): bool
    {
        return self::isMlbbGame($gameName);
    }

    /**
     * @return array{requires_server_id: bool, supports_nickname_check: bool, numeric_only: bool, id_label: string, example: string}
     */
    public static function gameInputSpec(?string $gameName): array
    {
        $clean = trim((string) ($gameName ?? '')) ?: 'Mobile Legends';

        if (self::isMlbbGame($clean)) {
            return [
                'requires_server_id' => true,
                'supports_nickname_check' => true,
                'numeric_only' => true,
                'id_label' => 'User ID & Server ID',
                'example' => '`12345678 2021` atau `12345678(2021)`',
            ];
        }

        if (preg_match('/\b(pubg|free\s*fire|honor\s*of\s*kings|hok|call\s*of\s*duty|codm|arena\s*of\s*valor|aov|blood\s*strike|magic\s*chess|arena\s*breakout|undawn)\b/i', $clean) === 1) {
            return [
                'requires_server_id' => false,
                'supports_nickname_check' => false,
                'numeric_only' => true,
                'id_label' => 'Player ID',
                'example' => '`5123456789`',
            ];
        }

        if (preg_match('/\b(valorant|riot|league\s*of\s*legends)\b/i', $clean) === 1) {
            return [
                'requires_server_id' => false,
                'supports_nickname_check' => false,
                'numeric_only' => false,
                'id_label' => 'Riot ID',
                'example' => '`Nickname#TAG`',
            ];
        }

        return [
            'requires_server_id' => false,
            'supports_nickname_check' => false,
            'numeric_only' => false,
            'id_label' => 'User ID / ID Tujuan',
            'example' => '`123456789`',
        ];
    }

    /**
     * List active games currently enabled for WhatsApp Bot, ordered cleanly for customer display.
     *
     * @return Collection<int, array{name: string, product_count: int, min_price: int, categories: array<int, string>}>
     */
    public static function botActiveGames(): Collection
    {
        $rows = static::query()
            ->where('is_active', true)
            ->where('show_in_bot', true)
            ->get(['operator_name', 'sell_price', 'category']);

        return $rows
            ->groupBy(fn (Product $product): string => $product->effectiveGameName())
            ->map(fn (Collection $group, string $gameName): array => [
                'name' => $gameName,
                'product_count' => $group->count(),
                'min_price' => (int) $group->min('sell_price'),
                'categories' => $group->pluck('category')->filter()->unique()->values()->all(),
            ])
            ->sort(function (array $a, array $b): int {
                $aMl = self::isMlbbGame($a['name']) ? 0 : 1;
                $bMl = self::isMlbbGame($b['name']) ? 0 : 1;
                if ($aMl !== $bMl) {
                    return $aMl <=> $bMl;
                }

                if ($a['product_count'] !== $b['product_count']) {
                    return $b['product_count'] <=> $a['product_count'];
                }

                return strnatcasecmp($a['name'], $b['name']);
            })
            ->values();
    }

    /**
     * Resolve the best matching active product region for a buyer's MLBB country.
     * Falls back to GLOBAL when a dedicated regional category does not exist.
     */
    public static function resolveAvailableRegionForCountry(?string $country): string
    {
        $normalized = mb_strtolower(trim((string) $country));
        $candidate = self::COUNTRY_TO_REGION[$normalized] ?? self::REGION_GLOBAL;

        if ($candidate !== self::REGION_GLOBAL && static::active()->where('region', $candidate)->exists()) {
            return $candidate;
        }

        if (static::active()->where('region', self::REGION_GLOBAL)->exists()) {
            return self::REGION_GLOBAL;
        }

        return self::REGION_ID;
    }

    public static function regionFromJenis(string $jenisName): string
    {
        if (preg_match('/\b(my|sg|ph|ru|br|th|tr|vn|global)\b/i', $jenisName, $matches) === 1) {
            return strtoupper($matches[1]);
        }

        $lower = mb_strtolower($jenisName);
        foreach (self::COUNTRY_TO_REGION as $country => $region) {
            if ($region !== self::REGION_ID && str_contains($lower, $country)) {
                return $region;
            }
        }

        return self::REGION_ID;
    }

    /**
     * Calculate tiered selling price rounded up to the nearest Rp 100.
     */
    public static function calculateSellingPrice(int $baseCost): int
    {
        return self::calculatePriceWithRule($baseCost, 'tiered', 0, 'ceil_100');
    }

    /**
     * Calculate selling price using flexible margin & rounding rules.
     */
    public static function calculatePriceWithRule(
        int $baseCost,
        string $marginMode = 'tiered',
        float $marginValue = 0,
        string $roundingMode = 'ceil_100',
    ): int {
        $baseCost = max(0, $baseCost);

        $margin = match ($marginMode) {
            'flat' => max(0, (int) round($marginValue)),
            'percent' => (int) round($baseCost * max(0.0, $marginValue) / 100),
            default => match (true) {
                $baseCost < 10000 => 500,
                $baseCost < 50000 => 1300,
                $baseCost < 150000 => 2000,
                default => (int) round($baseCost * 0.02),
            },
        };

        return self::applyRounding($baseCost + $margin, $roundingMode);
    }

    public function priceFromStoredMarkup(int $cost): ?int
    {
        if ($this->has_manual_price || $this->markup_percent === null) {
            return null;
        }

        return self::calculatePriceWithRule($cost, 'percent', (float) $this->markup_percent, $this->markup_rounding ?? 'ceil_100');
    }

    public static function applyRounding(int $rawPrice, string $roundingMode = 'ceil_100'): int
    {
        $rawPrice = max(0, $rawPrice);

        return match ($roundingMode) {
            'none' => $rawPrice,
            'ceil_500' => (int) (ceil($rawPrice / 500) * 500),
            'ceil_1000' => (int) (ceil($rawPrice / 1000) * 1000),
            default => (int) (ceil($rawPrice / 100) * 100),
        };
    }
}
