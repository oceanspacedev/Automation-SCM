<?php

namespace App\Models;

use App\Models\Concerns\BelongsToArea;
use App\Models\Concerns\BelongsToCompany;
use App\Services\BrandContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Toko/dealer dari master CV TOP, dikenali dari kode BT ("ID Customer").
 * ID Realme ("ID GS") bisa kosong atau dipakai beberapa toko.
 * Agreement toko (satu dokumen bertanda tangan, berlaku untuk semua program Realme) disimpan di agreement_url.
 */
class Dealer extends Model
{
    use BelongsToArea, HasFactory;
    use BelongsToCompany;

    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
        'agreement_updated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('brand', function (Builder $query): void {
            if (Brand::usesMsiStyle()) {
                if ($brand = app(BrandContext::class)->current()) {
                    $query->where($query->getModel()->qualifyColumn('brand'), $brand);
                }

                return;
            }

            $query->where($query->getModel()->qualifyColumn('brand'), '');
        });

        static::creating(function (self $dealer): void {
            if (! Brand::usesMsiStyle($dealer->brand ?: null)) {
                $dealer->brand = '';

                return;
            }

            if (blank($dealer->brand)) {
                $dealer->brand = app(BrandContext::class)->resolve();
            }
        });
    }

    /**
     * Resolve the brand slug stored on dealers for the active company (empty string for CV TOP shared master).
     */
    public static function resolveBrandForCurrentCompany(?string $explicitBrand = null): string
    {
        if (! Brand::usesMsiStyle($explicitBrand)) {
            return '';
        }

        return filled($explicitBrand) ? trim((string) $explicitBrand) : app(BrandContext::class)->resolve();
    }

    /**
     * Keep the store's agreement from a document link (e.g. a newly uploaded one in the Form Program).
     */
    public function rememberAgreement(?string $url): void
    {
        $url = trim((string) $url);

        if (! preg_match('#^https?://#i', $url) || $url === $this->agreement_url) {
            return;
        }

        $this->forceFill(['agreement_url' => $url, 'agreement_updated_at' => now()])->save();
    }

    /**
     * Fill in the store's email (e.g. from the Form Program) only while it has none; an email already kept stays.
     */
    public function rememberEmail(?string $email): void
    {
        $email = strtolower(trim((string) $email));

        if ($email === '' || filled($this->email)) {
            return;
        }

        $this->forceFill(['email' => $email])->save();
    }

    /**
     * The store's email for the public Form Program, partly hidden ("toko.abadi@gmail.com" → "to•••@gmail.com"), so the
     * form can show it is filled without handing out the address. Null when the store has none.
     */
    public function maskedEmail(): ?string
    {
        if (blank($this->email)) {
            return null;
        }

        return collect(preg_split('/[,;\s]+/', trim($this->email), -1, PREG_SPLIT_NO_EMPTY))
            ->map(function (string $email) {
                [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

                return mb_substr($local, 0, min(2, max(1, mb_strlen($local) - 1))).'•••'.($domain !== '' ? "@{$domain}" : '');
            })
            ->implode(', ');
    }

    /**
     * Normalize a kode BT: uppercase, trimmed, and "BTO…" (letter O) written as "BT0…" (zero),
     * e.g. "bto5768" → "BT05768".
     */
    public static function normalizeKodeBt(?string $kodeBt): ?string
    {
        $kodeBt = strtoupper(trim((string) $kodeBt));

        if ($kodeBt === '' || $kodeBt === '-') {
            return null;
        }

        return preg_replace('/^BTO(?=\d)/', 'BT0', $kodeBt);
    }

    /**
     * Find a store from the form's ID REALME: by kode BT first (unique), then by ID Realme,
     * which several stores may share, so the dealer name picks the right one.
     */
    public static function findByIdReal(?string $idReal, ?string $dealerName = null): ?self
    {
        $idReal = strtoupper(trim((string) $idReal));

        if ($idReal === '' || $idReal === '-') {
            return null;
        }

        $dealer = static::query()->whereIn('kode_bt', array_unique([static::normalizeKodeBt($idReal), $idReal]))->first();

        if ($dealer) {
            return $dealer;
        }

        $dealers = static::query()->where('id_realme', $idReal)->get();
        $dealerName = strtoupper(trim((string) $dealerName));

        return $dealers->first(fn (self $dealer) => strtoupper(trim((string) $dealer->dealer_name)) === $dealerName) ?? $dealers->first();
    }

    /**
     * PKP status from Jenis NPWP: BADAN & PRIBADI PKP must provide a Faktur Pajak, PRIBADI / NON / BADAN NON don't.
     * Null when the type is empty or unknown (e.g. BONUS), so the documents decide instead.
     */
    public function isPkp(): ?bool
    {
        $npwpType = strtoupper(trim((string) $this->npwp_type));

        return match (true) {
            str_contains($npwpType, 'PP.55'), str_contains($npwpType, 'PP 55'), str_contains($npwpType, 'PP55') => false,
            str_contains($npwpType, 'NON') => false,
            str_contains($npwpType, 'PKP'), $npwpType === 'BADAN' => true,
            $npwpType === 'PRIBADI' => false,
            default => null,
        };
    }

    /**
     * Resolve the dominant non-empty telemarketing name (and phone if available) for a region
     * within the active company context.
     *
     * @return array{telemarketing: string, telemarketing_phone: ?string}|null
     */
    public static function defaultTelemarketingForRegion(?string $region, ?string $brand = null): ?array
    {
        if (! Brand::usesMsiStyle($brand)) {
            return null;
        }

        $region = trim((string) $region);
        if ($region === '' || $region === '-') {
            return null;
        }

        $master = TelemarketingContact::forRegion($region, $brand);
        if ($master !== null) {
            return [
                'telemarketing' => $master->name,
                'telemarketing_phone' => $master->whatsapp,
            ];
        }

        $contactBrand = TelemarketingContact::resolveBrand($brand);
        $rows = static::withoutGlobalScopes(['area', 'brand'])
            ->when($contactBrand !== '', fn ($q) => $q->where('brand', $contactBrand))
            ->where('region', $region)
            ->whereNotNull('telemarketing')
            ->where('telemarketing', '!=', '')
            ->where('telemarketing', '!=', '-')
            ->get(['telemarketing', 'telemarketing_phone']);

        if ($rows->isEmpty()) {
            return null;
        }

        $topName = $rows->groupBy(fn (self $row): string => trim((string) $row->telemarketing))
            ->sortByDesc(fn ($group) => $group->count())
            ->keys()
            ->first();

        if ($topName === null || $topName === '') {
            return null;
        }

        $phone = $rows->first(function (self $row) use ($topName): bool {
            if (trim((string) $row->telemarketing) !== $topName) {
                return false;
            }
            $rawPhone = trim((string) $row->telemarketing_phone);

            return $rawPhone !== '' && $rawPhone !== '-';
        })?->telemarketing_phone;

        return [
            'telemarketing' => $topName,
            'telemarketing_phone' => $phone ? trim((string) $phone) : null,
        ];
    }

    /**
     * Fill missing telemarketing names on dealers using the dominant filled telemarketing of each region
     * within the active company context.
     */
    public static function fillMissingTelemarketingByRegion(?string $onlyRegion = null, ?string $brand = null): int
    {
        if (! Brand::usesMsiStyle($brand)) {
            return 0;
        }

        $contactBrand = TelemarketingContact::resolveBrand($brand);
        $regionQuery = static::withoutGlobalScopes(['area', 'brand'])
            ->when($contactBrand !== '', fn ($q) => $q->where('brand', $contactBrand))
            ->whereNotNull('region')
            ->where('region', '!=', '')
            ->where('region', '!=', '-')
            ->where(function ($q): void {
                $q->whereNull('telemarketing')
                    ->orWhere('telemarketing', '')
                    ->orWhere('telemarketing', '-');
            });

        if ($onlyRegion !== null && trim($onlyRegion) !== '') {
            $regionQuery->where('region', trim($onlyRegion));
        }

        $targetRegions = $regionQuery->distinct()->pluck('region')->all();
        if ($targetRegions === []) {
            return 0;
        }

        $updated = 0;
        foreach ($targetRegions as $region) {
            $resolved = static::defaultTelemarketingForRegion($region, $brand);
            if ($resolved === null) {
                continue;
            }

            $updated += static::withoutGlobalScopes(['area', 'brand'])
                ->when($contactBrand !== '', fn ($q) => $q->where('brand', $contactBrand))
                ->where('region', $region)
                ->where(function ($q): void {
                    $q->whereNull('telemarketing')
                        ->orWhere('telemarketing', '')
                        ->orWhere('telemarketing', '-');
                })
                ->update([
                    'telemarketing' => $resolved['telemarketing'],
                ]);

            if ($resolved['telemarketing_phone'] !== null) {
                static::withoutGlobalScopes(['area', 'brand'])
                    ->when($contactBrand !== '', fn ($q) => $q->where('brand', $contactBrand))
                    ->where('region', $region)
                    ->where('telemarketing', $resolved['telemarketing'])
                    ->where(function ($q): void {
                        $q->whereNull('telemarketing_phone')
                            ->orWhere('telemarketing_phone', '')
                            ->orWhere('telemarketing_phone', '-');
                    })
                    ->update([
                        'telemarketing_phone' => $resolved['telemarketing_phone'],
                    ]);
            }
        }

        return $updated;
    }
}
