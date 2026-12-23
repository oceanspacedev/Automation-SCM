<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('regions') && ! Schema::hasColumn('regions', 'brand')) {
            Schema::table('regions', function (Blueprint $table): void {
                $table->string('brand', 50)->default('')->after('company_id');
                $table->unique(['company_id', 'brand', 'area', 'name'], 'regions_company_brand_area_name_unique');
                $table->dropUnique('regions_company_id_area_name_unique');
            });
        }

        $this->backfillMsiRegionsPerBrand();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('regions') && Schema::hasColumn('regions', 'brand')) {
            $rows = DB::table('regions')
                ->where('company_id', '!=', 1)
                ->orderBy('id')
                ->get();

            $kept = [];
            foreach ($rows as $row) {
                $key = "{$row->company_id}|{$row->area}|{$row->name}";
                if (isset($kept[$key])) {
                    DB::table('regions')->where('id', $row->id)->delete();
                } else {
                    $kept[$key] = true;
                    DB::table('regions')->where('id', $row->id)->update(['brand' => '']);
                }
            }

            Schema::table('regions', function (Blueprint $table): void {
                $table->unique(['company_id', 'area', 'name'], 'regions_company_id_area_name_unique');
                $table->dropUnique('regions_company_brand_area_name_unique');
                $table->dropColumn('brand');
            });
        }
    }

    /**
     * Copy existing unbranded (brand = '') regions for non-legacy companies (PT MSI) into every brand of that company,
     * leaving CV TOP (company_id = 1) unbranded and untouched.
     */
    private function backfillMsiRegionsPerBrand(): void
    {
        if (! Schema::hasTable('regions') || ! Schema::hasTable('brands')) {
            return;
        }

        $companyIds = DB::table('regions')
            ->where('company_id', '!=', 1)
            ->where('brand', '')
            ->distinct()
            ->pluck('company_id');

        if ($companyIds->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($companyIds): void {
            foreach ($companyIds as $companyId) {
                $brands = DB::table('brands')
                    ->where('company_id', $companyId)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->pluck('slug')
                    ->map(fn ($slug): string => strtolower(trim((string) $slug)))
                    ->filter()
                    ->values()
                    ->all();

                if ($brands === []) {
                    continue;
                }

                $firstBrand = $brands[0];
                $otherBrands = array_slice($brands, 1);

                $existingRows = DB::table('regions')
                    ->where('company_id', $companyId)
                    ->where('brand', '')
                    ->orderBy('id')
                    ->get();

                $now = now();
                foreach ($existingRows as $row) {
                    $existsForFirst = DB::table('regions')
                        ->where('company_id', $companyId)
                        ->where('brand', $firstBrand)
                        ->where('area', $row->area)
                        ->where('name', $row->name)
                        ->exists();

                    if (! $existsForFirst) {
                        DB::table('regions')
                            ->where('id', $row->id)
                            ->update(['brand' => $firstBrand, 'updated_at' => $now]);
                    } else {
                        DB::table('regions')->where('id', $row->id)->delete();
                    }

                    foreach ($otherBrands as $brandSlug) {
                        $alreadyExists = DB::table('regions')
                            ->where('company_id', $companyId)
                            ->where('brand', $brandSlug)
                            ->where('area', $row->area)
                            ->where('name', $row->name)
                            ->exists();

                        if ($alreadyExists) {
                            continue;
                        }

                        $copy = (array) $row;
                        unset($copy['id']);
                        $copy['brand'] = $brandSlug;
                        $copy['created_at'] = $row->created_at ?? $now;
                        $copy['updated_at'] = $now;

                        DB::table('regions')->insert($copy);
                    }
                }
            }
        });
    }
};
