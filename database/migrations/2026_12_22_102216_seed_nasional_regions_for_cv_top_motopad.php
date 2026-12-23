<?php

use App\Models\Region;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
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

        $topCompanyId = DB::table('companies')->where('slug', 'top')->value('id') ?? 1;
        if (! $topCompanyId) {
            return;
        }

        $now = now();
        foreach (Region::CV_TOP_MOTOPAD_DEFAULT_REGIONS as $name) {
            $exists = DB::table('regions')
                ->where('company_id', $topCompanyId)
                ->where('area', Region::NATIONAL_AREA)
                ->where('name', $name)
                ->exists();

            if (! $exists) {
                DB::table('regions')->insert([
                    'company_id' => $topCompanyId,
                    'area' => Region::NATIONAL_AREA,
                    'name' => $name,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        if (! app()->runningUnitTests() && Schema::hasTable('ar_contacts')) {
            $exists = DB::table('ar_contacts')
                ->where('company_id', $topCompanyId)
                ->where('area', Region::NATIONAL_AREA)
                ->exists();

            if (! $exists) {
                DB::table('ar_contacts')->insert([
                    'company_id' => $topCompanyId,
                    'area' => Region::NATIONAL_AREA,
                    'name' => 'DINA',
                    'whatsapp' => '08999395939',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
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

        $topCompanyId = DB::table('companies')->where('slug', 'top')->value('id') ?? 1;
        if (! $topCompanyId) {
            return;
        }

        DB::table('regions')
            ->where('company_id', $topCompanyId)
            ->where('area', Region::NATIONAL_AREA)
            ->whereIn('name', Region::CV_TOP_MOTOPAD_DEFAULT_REGIONS)
            ->delete();

        if (! app()->runningUnitTests() && Schema::hasTable('ar_contacts')) {
            DB::table('ar_contacts')
                ->where('company_id', $topCompanyId)
                ->where('area', Region::NATIONAL_AREA)
                ->where('name', 'DINA')
                ->where('whatsapp', '08999395939')
                ->delete();
        }
    }
};
