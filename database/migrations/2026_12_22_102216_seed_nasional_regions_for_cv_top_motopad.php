<?php

use App\Models\ArContact;
use App\Models\Company;
use App\Models\Region;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('regions') || ! Schema::hasTable('companies')) {
            return;
        }

        $topCompanyId = Company::query()->where('slug', 'top')->value('id') ?? 1;
        if (! $topCompanyId) {
            return;
        }

        foreach (Region::CV_TOP_MOTOPAD_DEFAULT_REGIONS as $name) {
            Region::withoutGlobalScopes()->firstOrCreate(
                [
                    'company_id' => $topCompanyId,
                    'area' => Region::NATIONAL_AREA,
                    'name' => $name,
                ],
                [
                    'is_active' => true,
                ]
            );
        }

        if (! app()->runningUnitTests() && Schema::hasTable('ar_contacts')) {
            ArContact::withoutGlobalScopes()->firstOrCreate(
                [
                    'company_id' => $topCompanyId,
                    'area' => Region::NATIONAL_AREA,
                ],
                [
                    'name' => 'DINA',
                    'whatsapp' => '08999395939',
                    'is_active' => true,
                ]
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('regions') || ! Schema::hasTable('companies')) {
            return;
        }

        $topCompanyId = Company::query()->where('slug', 'top')->value('id') ?? 1;
        if (! $topCompanyId) {
            return;
        }

        Region::withoutGlobalScopes()
            ->where('company_id', $topCompanyId)
            ->where('area', Region::NATIONAL_AREA)
            ->whereIn('name', Region::CV_TOP_MOTOPAD_DEFAULT_REGIONS)
            ->delete();

        if (! app()->runningUnitTests() && Schema::hasTable('ar_contacts')) {
            ArContact::withoutGlobalScopes()
                ->where('company_id', $topCompanyId)
                ->where('area', Region::NATIONAL_AREA)
                ->where('name', 'DINA')
                ->where('whatsapp', '08999395939')
                ->delete();
        }
    }
};
