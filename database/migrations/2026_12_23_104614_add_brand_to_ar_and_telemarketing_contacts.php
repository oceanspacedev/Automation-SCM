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
        if (Schema::hasTable('ar_contacts') && ! Schema::hasColumn('ar_contacts', 'brand')) {
            Schema::table('ar_contacts', function (Blueprint $table): void {
                $table->string('brand', 50)->default('')->after('company_id');
                $table->index(['company_id', 'brand', 'area'], 'ar_contacts_company_brand_area_index');
            });
        }

        if (Schema::hasTable('telemarketing_contacts') && ! Schema::hasColumn('telemarketing_contacts', 'brand')) {
            Schema::table('telemarketing_contacts', function (Blueprint $table): void {
                $table->string('brand', 50)->default('')->after('company_id');
                $table->unique(['company_id', 'brand', 'region'], 'telemarketing_contacts_company_brand_region_unique');
                $table->dropUnique('telemarketing_contacts_company_id_region_unique');
            });
        }

        $this->backfillMsiContactsPerBrand('ar_contacts');
        $this->backfillMsiContactsPerBrand('telemarketing_contacts');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('telemarketing_contacts') && Schema::hasColumn('telemarketing_contacts', 'brand')) {
            // Collapse duplicated per-brand rows before restoring company+region uniqueness
            $rows = DB::table('telemarketing_contacts')
                ->where('company_id', '!=', 1)
                ->orderBy('id')
                ->get();

            $kept = [];
            foreach ($rows as $row) {
                $key = "{$row->company_id}|{$row->region}";
                if (isset($kept[$key])) {
                    DB::table('telemarketing_contacts')->where('id', $row->id)->delete();
                } else {
                    $kept[$key] = true;
                    DB::table('telemarketing_contacts')->where('id', $row->id)->update(['brand' => '']);
                }
            }

            Schema::table('telemarketing_contacts', function (Blueprint $table): void {
                $table->unique(['company_id', 'region'], 'telemarketing_contacts_company_id_region_unique');
                $table->dropUnique('telemarketing_contacts_company_brand_region_unique');
                $table->dropColumn('brand');
            });
        }

        if (Schema::hasTable('ar_contacts') && Schema::hasColumn('ar_contacts', 'brand')) {
            DB::table('ar_contacts')->where('company_id', '!=', 1)->update(['brand' => '']);

            Schema::table('ar_contacts', function (Blueprint $table): void {
                $table->dropIndex('ar_contacts_company_brand_area_index');
                $table->dropColumn('brand');
            });
        }
    }

    /**
     * Copy existing unbranded (brand = '') rows for non-legacy companies (PT MSI) into every brand of that company,
     * keeping CV TOP (company_id = 1) unbranded and untouched.
     */
    private function backfillMsiContactsPerBrand(string $table): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasTable('brands')) {
            return;
        }

        $companyIds = DB::table($table)
            ->where('company_id', '!=', 1)
            ->where('brand', '')
            ->distinct()
            ->pluck('company_id');

        if ($companyIds->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($table, $companyIds): void {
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

                $existingRows = DB::table($table)
                    ->where('company_id', $companyId)
                    ->where('brand', '')
                    ->orderBy('id')
                    ->get();

                $now = now();
                foreach ($existingRows as $row) {
                    $existsForFirst = $table === 'telemarketing_contacts'
                        && DB::table($table)
                            ->where('company_id', $companyId)
                            ->where('brand', $firstBrand)
                            ->where('region', $row->region)
                            ->exists();

                    if (! $existsForFirst) {
                        DB::table($table)
                            ->where('id', $row->id)
                            ->update(['brand' => $firstBrand, 'updated_at' => $now]);
                    } else {
                        DB::table($table)->where('id', $row->id)->delete();
                    }

                    foreach ($otherBrands as $brandSlug) {
                        if ($table === 'telemarketing_contacts') {
                            $alreadyExists = DB::table($table)
                                ->where('company_id', $companyId)
                                ->where('brand', $brandSlug)
                                ->where('region', $row->region)
                                ->exists();
                            if ($alreadyExists) {
                                continue;
                            }
                        }

                        $copy = (array) $row;
                        unset($copy['id']);
                        $copy['brand'] = $brandSlug;
                        $copy['created_at'] = $row->created_at ?? $now;
                        $copy['updated_at'] = $now;

                        DB::table($table)->insert($copy);
                    }
                }
            }
        });
    }
};
