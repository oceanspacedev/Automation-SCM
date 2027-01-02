<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Services\CompanyContext;
use Database\Factories\TeamContactFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A member of the tax team (WhatsApp to check the PPh after AR cuts / SCM transfers a claim), the SCM team (WhatsApp
 * info after AR cuts a claim, or transfer request), or the AP team (WhatsApp with the PPh check result), the same for
 * every area. On PT MSI, a member may optionally be scoped to specific brands (empty/null = all brands).
 */
class TeamContact extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<TeamContactFactory> */
    use HasFactory;

    public const TAX = 'tax';

    public const SCM = 'scm';

    public const SCM_MANAGER = 'manager_scm';

    public const AP = 'ap';

    /**
     * @var array<string, string>
     */
    public const LABELS = [
        self::TAX => 'Tim Pajak',
        self::SCM => 'Tim SCM',
        self::SCM_MANAGER => 'Manager SCM',
        self::AP => 'Tim AP',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'brands' => 'array',
        'is_active' => 'boolean',
    ];

    /**
     * Normalize a list of brand slugs into lowercase unique values, or null when empty ("Semua Brand").
     *
     * @param  array<int, mixed>|null  $brands
     * @return list<string>|null
     */
    public static function normalizeBrands(?array $brands): ?array
    {
        if ($brands === null) {
            return null;
        }

        $normalized = array_values(array_unique(array_filter(
            array_map(static fn (mixed $brand): string => strtolower(trim((string) $brand)), $brands),
            static fn (string $brand): bool => $brand !== '',
        )));

        return $normalized === [] ? null : $normalized;
    }

    /**
     * Normalized brand slugs assigned to this contact; empty means all brands.
     *
     * @return list<string>
     */
    public function normalizedBrands(): array
    {
        return self::normalizeBrands(is_array($this->brands) ? $this->brands : null) ?? [];
    }

    public function handlesAllBrands(): bool
    {
        return $this->normalizedBrands() === [];
    }

    public function matchesBrand(?string $brand): bool
    {
        if (app(CompanyContext::class)->isLegacy()) {
            return true;
        }

        $normalizedBrand = strtolower(trim((string) $brand));
        if ($normalizedBrand === '' || $this->handlesAllBrands()) {
            return true;
        }

        return in_array($normalizedBrand, $this->normalizedBrands(), true);
    }

    /**
     * The active members of a team, oldest first. On non-legacy companies (PT MSI),
     * when a brand is provided, only members assigned to that brand or all brands are returned.
     *
     * @return Collection<int, self>
     */
    public static function activeOf(string $team, ?string $brand = null): Collection
    {
        $contacts = static::query()->where('team', $team)->where('is_active', true)->orderBy('id')->get();

        if (app(CompanyContext::class)->isLegacy() || trim((string) $brand) === '') {
            return $contacts;
        }

        return $contacts->filter(static fn (self $contact): bool => $contact->matchesBrand($brand))->values();
    }

    /**
     * Names of a team's active members, e.g. "Reza, Ani"; null when it has none.
     */
    public static function namesOf(string $team, ?string $brand = null): ?string
    {
        return static::activeOf($team, $brand)->pluck('name')->implode(', ') ?: null;
    }
}
