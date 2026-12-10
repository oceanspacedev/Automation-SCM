<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Master Telemarketing contact per region within a company (used to sync dealers and telemarketing users).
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
     * Find the active telemarketing contact for a region in the current company.
     */
    public static function forRegion(?string $region): ?self
    {
        $normalized = strtoupper(trim((string) $region));
        if ($normalized === '' || $normalized === '-') {
            return null;
        }

        return static::query()
            ->where('region', $normalized)
            ->where('is_active', true)
            ->first();
    }
}
