<?php

use App\Models\Brand;
use App\Models\Company;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('brands') || ! Schema::hasTable('companies')) {
            return;
        }

        $topCompanyId = Company::query()->where('slug', 'top')->value('id') ?? 1;
        if (! $topCompanyId) {
            return;
        }

        Brand::withoutGlobalScopes()->firstOrCreate(
            [
                'company_id' => $topCompanyId,
                'slug' => 'motopad',
            ],
            [
                'name' => 'Motopad',
                'is_active' => true,
                'sort_order' => 2,
            ]
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('brands') || ! Schema::hasTable('companies')) {
            return;
        }

        $topCompanyId = Company::query()->where('slug', 'top')->value('id') ?? 1;
        if (! $topCompanyId) {
            return;
        }

        $brand = Brand::withoutGlobalScopes()
            ->where('company_id', $topCompanyId)
            ->where('slug', 'motopad')
            ->first();

        if ($brand && ! $brand->hasData()) {
            $brand->delete();
        }
    }
};
