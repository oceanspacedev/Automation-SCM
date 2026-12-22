<?php

namespace App\Models;

use App\Area;
use App\Models\Concerns\BelongsToArea;
use App\Models\Concerns\BelongsToCompany;
use App\Services\CompanyContext;
use Database\Factories\ArContactFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Staff AR penerima WhatsApp klaim yang disetujui: bisa satu AR untuk seluruh area (regions = null)
 * atau beberapa staff AR dengan pembagian region masing-masing dalam satu area (mis. Nasional PT MSI).
 */
class ArContact extends Model
{
    /** @use HasFactory<ArContactFactory> */
    use BelongsToArea, HasFactory;

    use BelongsToCompany;

    protected $guarded = ['id'];

    protected $casts = [
        'regions' => 'array',
        'is_active' => 'boolean',
    ];

    /**
     * Normalize a single region name for consistent storage and matching.
     */
    public static function normalizeRegion(?string $region): ?string
    {
        $normalized = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $region) ?? ''));

        if ($normalized === '' || $normalized === '-') {
            return null;
        }

        return $normalized;
    }

    /**
     * Normalize a list of region names into a deduplicated uppercase array (null means all regions).
     *
     * @param  array<int, mixed>|null  $regions
     * @return list<string>|null
     */
    public static function normalizeRegions(?array $regions): ?array
    {
        if ($regions === null) {
            return null;
        }

        $normalized = [];
        foreach ($regions as $region) {
            $value = self::normalizeRegion(is_scalar($region) ? (string) $region : null);
            if ($value !== null && ! in_array($value, $normalized, true)) {
                $normalized[] = $value;
            }
        }

        return $normalized === [] ? null : $normalized;
    }

    /**
     * Whether this AR handles all regions in its area (catch-all).
     */
    public function handlesAllRegions(): bool
    {
        return self::normalizeRegions($this->regions) === null;
    }

    /**
     * Normalized region list handled by this AR (empty list when handling all regions).
     *
     * @return list<string>
     */
    public function normalizedRegions(): array
    {
        return self::normalizeRegions($this->regions) ?? [];
    }

    /**
     * The active AR for an area and optional region(s):
     * 1) Active AR explicitly assigned to one of the given regions (exact match, then BIG-prefix-tolerant match).
     * 2) Active catch-all AR for the area (regions is null / empty).
     * 3) Null if no matching active AR exists (callers fall back to the default AR number).
     */
    public static function forArea(Area $area, ?string ...$regions): ?self
    {
        $contacts = static::withoutGlobalScope('area')
            ->where('area', $area->value)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        return self::matchFromCollection($contacts, ...$regions);
    }

    /**
     * Pick the matching AR contact for optional region(s) from a preloaded collection of active AR contacts.
     *
     * @param  Collection<int, self>  $contacts
     */
    public static function matchFromCollection(Collection $contacts, ?string ...$regions): ?self
    {
        if ($contacts->isEmpty()) {
            return null;
        }

        $candidates = [];
        foreach ($regions as $region) {
            $normalized = self::normalizeRegion($region);
            if ($normalized !== null && ! in_array($normalized, $candidates, true)) {
                $candidates[] = $normalized;
            }
        }

        if ($candidates !== []) {
            foreach ($contacts as $contact) {
                $assigned = $contact->normalizedRegions();
                if ($assigned !== [] && array_intersect($candidates, $assigned) !== []) {
                    return $contact;
                }
            }

            $stripBig = static fn (string $value): string => trim((string) preg_replace('/^BIG\s+/u', '', $value));
            $strippedCandidates = array_values(array_unique(array_map($stripBig, $candidates)));

            foreach ($contacts as $contact) {
                $assigned = $contact->normalizedRegions();
                if ($assigned === []) {
                    continue;
                }
                $strippedAssigned = array_map($stripBig, $assigned);
                if (array_intersect($strippedCandidates, $strippedAssigned) !== []) {
                    return $contact;
                }
            }

            return $contacts->first(fn (self $contact): bool => $contact->handlesAllRegions());
        }

        return $contacts->first(fn (self $contact): bool => $contact->handlesAllRegions()) ?? $contacts->first();
    }

    /**
     * Resolve the active AR for a DataProgram or ProgramSubmission record, taking brand into account:
     * - PT MSI: match by region within the company's Nasional area.
     * - CV TOP Realme: Jawa Barat → AR Jawa Barat, Jawa Tengah → AR Jawa Tengah.
     * - CV TOP Motopad: always uses AR Nasional (Jawa Barat & Jawa Tengah are strictly for Realme).
     */
    public static function forRecord(Area $area, ?string $brand = null, ?string ...$regions): ?self
    {
        if (! self::usesCvTopNationalRouting($brand)) {
            return self::forArea($area, ...$regions);
        }

        $contacts = static::withoutGlobalScope('area')
            ->where('area', Region::NATIONAL_AREA)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        return self::matchFromCollection($contacts, ...$regions);
    }

    /**
     * Resolve the active AR from a preloaded map of contacts grouped by area.
     *
     * @param  Collection<string, Collection<int, self>>  $contactsByArea
     */
    public static function matchForRecord(
        Collection $contactsByArea,
        string $area,
        ?string $brand = null,
        ?string ...$regions,
    ): ?self {
        $targetArea = self::usesCvTopNationalRouting($brand)
            ? Region::NATIONAL_AREA
            : $area;

        $contacts = $contactsByArea->get($targetArea);

        return $contacts !== null ? self::matchFromCollection($contacts, ...$regions) : null;
    }

    /**
     * Whether a record uses CV TOP's Motopad Nasional AR bucket.
     */
    private static function usesCvTopNationalRouting(?string $brand): bool
    {
        return app(CompanyContext::class)->isLegacy()
            && $brand !== null
            && trim($brand) !== ''
            && Brand::usesMsiStyle($brand);
    }
}
