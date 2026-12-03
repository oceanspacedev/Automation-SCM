<?php

namespace App;

use App\Services\CompanyContext;

/**
 * Wilayah operasional yang memiliki Form Program & Data Program (dan Google Spreadsheet) masing-masing.
 * CV TOP SELULAR memakai Jawa Barat & Jawa Tengah; PT MEDIA SELULAR INDONESIA memakai satu area nasional dengan filter Region.
 */
enum Area: string
{
    case Jabar = 'jabar';
    case Jateng = 'jateng';

    /**
     * Default area for existing data, old links, and old Apps Script webhooks.
     */
    public static function default(): self
    {
        return self::Jabar;
    }

    /**
     * Areas available for the active company (CV TOP: Jabar & Jateng; MSI: satu area nasional).
     *
     * @return list<self>
     */
    public static function forCompany(?bool $isLegacy = null): array
    {
        $isLegacy ??= app(CompanyContext::class)->isLegacy();

        return $isLegacy ? [self::Jabar, self::Jateng] : [self::Jabar];
    }

    /**
     * Resolve an area from user input (case-insensitive) for the active company, or null when invalid/empty.
     */
    public static function fromInput(mixed $value): ?self
    {
        $area = is_string($value) ? self::tryFrom(strtolower(trim($value))) : null;

        if ($area === null) {
            return null;
        }

        return in_array($area, self::forCompany(), true) ? $area : null;
    }

    public function label(): string
    {
        return match ($this) {
            self::Jabar => 'Jawa Barat',
            self::Jateng => 'Jawa Tengah',
        };
    }

    /**
     * Company-aware display label (CV TOP: Jawa Barat / Jawa Tengah; MSI: Nasional).
     */
    public function companyLabel(?bool $isLegacy = null): string
    {
        $isLegacy ??= app(CompanyContext::class)->isLegacy();

        return $isLegacy ? $this->label() : 'Nasional';
    }

    /**
     * Cache key for an area-specific setting. Jabar keeps the original (legacy) key.
     */
    public function settingKey(string $baseKey): string
    {
        return $this === self::default() ? $baseKey : "{$baseKey}_{$this->value}";
    }
}
