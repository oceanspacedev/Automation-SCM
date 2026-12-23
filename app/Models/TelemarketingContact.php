<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Services\BrandContext;
use App\Services\CompanyContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Master Telemarketing contact per region within a company (and per brand for PT MSI),
 * used to sync dealers and telemarketing users.
 */
class TelemarketingContact extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * Brand value stored on a Telemarketing contact: empty string for CV TOP (shared),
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
     * Find the active telemarketing contact for a region in the current company (and brand for PT MSI).
     */
    public static function forRegion(?string $region, ?string $brand = null, ?int $companyId = null): ?self
    {
        $normalized = strtoupper(trim((string) $region));
        if ($normalized === '' || $normalized === '-') {
            return null;
        }

        $resolvedCompanyId = $companyId ?? app(CompanyContext::class)->id();
        $contactBrand = self::resolveBrand($brand, $resolvedCompanyId);

        $query = static::query()
            ->when($companyId !== null, fn ($q) => $q->withoutGlobalScope('company')->where('company_id', $resolvedCompanyId))
            ->when($contactBrand !== '', fn ($q) => $q->where('brand', $contactBrand))
            ->where('region', $normalized)
            ->where('is_active', true);

        return $query->first();
    }
}
