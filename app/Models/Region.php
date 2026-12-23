<?php

namespace App\Models;

use App\Area;
use App\Models\Concerns\BelongsToArea;
use App\Models\Concerns\BelongsToCompany;
use App\Services\AreaContext;
use App\Services\BrandContext;
use App\Services\CompanyContext;
use Database\Factories\RegionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Region (mis. BIG BANDUNG) milik sebuah area (Jawa Barat, Jawa Tengah, atau Nasional untuk Motopad CV TOP).
 */
class Region extends Model
{
    /** @use HasFactory<RegionFactory> */
    use BelongsToArea, HasFactory;

    use BelongsToCompany;

    /**
     * Master area code for national regions on CV TOP (Motopad).
     */
    public const NATIONAL_AREA = 'nasional';

    /**
     * Default Motopad CV TOP national regions (AR Nasional / Dina) seeded into Master Region (Nasional).
     * JAWA BARAT and JAWA TENGAH follow AR Jawa Barat and AR Jawa Tengah.
     *
     * @var list<string>
     */
    public const CV_TOP_MOTOPAD_DEFAULT_REGIONS = [
        'JABODETABEK',
        'JAWA TIMUR',
        'SULAWESI SELATAN',
        'SULAWESI TENGAH',
        'SULAWESI UTARA',
        'SUMATERA BAG. SELATAN',
        'SUMATERA BAG. TENGAH',
        'SUMATERA BAG. UTARA',
    ];

    /**
     * Regions merged into another: old name → the region it is now.
     *
     * @var array<string, string>
     */
    public const RENAMED = [
        'BIG KARAWANG' => 'BIG KCPS',
        'BIG CPS' => 'BIG KCPS',
        'BIG CISUKA' => 'BIG KCPS',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * The region's current name, e.g. "BIG CPS" → "BIG KCPS"; any other name stays as it is.
     */
    public static function currentName(string $name): string
    {
        return self::RENAMED[strtoupper(trim($name))] ?? $name;
    }

    /**
     * Area values allowed in Master Region and Master AR for the active company.
     *
     * @return list<string>
     */
    public static function allowedMasterAreas(?bool $isLegacy = null): array
    {
        $isLegacy ??= app(CompanyContext::class)->isLegacy();

        return $isLegacy
            ? [Area::Jabar->value, Area::Jateng->value, self::NATIONAL_AREA]
            : [Area::Jabar->value];
    }

    /**
     * Human-readable label for a Master Region / Master AR area code.
     */
    public static function masterAreaLabel(string $area, ?bool $isLegacy = null): string
    {
        $normalized = strtolower(trim($area));

        if ($normalized === self::NATIONAL_AREA) {
            return 'Nasional';
        }

        return Area::tryFrom($normalized)?->companyLabel($isLegacy) ?? ucfirst($normalized);
    }

    /**
     * Master Region area bucket for a brand (CV TOP Motopad uses 'nasional'; others use their Area value).
     */
    public static function masterAreaFor(?string $brand = null, ?Area $fallback = null): string
    {
        if (app(CompanyContext::class)->isLegacy() && Brand::usesMsiStyle($brand)) {
            return self::NATIONAL_AREA;
        }

        return ($fallback ?? app(AreaContext::class)->resolve())->value;
    }

    /**
     * Brand value stored on a Region: empty string for CV TOP (shared),
     * or normalized brand slug for PT MSI (isolated per brand).
     */
    public static function resolveBrand(?string $explicitBrand = null, ?int $companyId = null): string
    {
        $resolvedCompanyId = $companyId ?? app(CompanyContext::class)->id();
        if ($resolvedCompanyId === 1) {
            return '';
        }

        if ($explicitBrand !== null && trim($explicitBrand) !== '') {
            return strtolower(trim($explicitBrand));
        }

        return strtolower(trim(app(BrandContext::class)->resolve()));
    }

    /**
     * Active region names for a brand and optional area fallback.
     *
     * @return Collection<int, string>
     */
    public static function activeNamesFor(?string $brand = null, ?Area $fallback = null): Collection
    {
        $regionBrand = self::resolveBrand($brand);

        return static::withoutGlobalScope('area')
            ->when($regionBrand !== '', fn ($q) => $q->where('brand', $regionBrand))
            ->where('area', self::masterAreaFor($brand, $fallback))
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name');
    }
}
