<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ar_contacts', function (Blueprint $table): void {
            if (! Schema::hasColumn('ar_contacts', 'regions')) {
                $table->json('regions')->nullable()->after('area');
            }

            $table->index(['company_id', 'area'], 'ar_contacts_company_id_area_index');
        });

        Schema::table('ar_contacts', function (Blueprint $table): void {
            $table->dropUnique(['company_id', 'area']);
        });
    }

    public function down(): void
    {
        Schema::table('ar_contacts', function (Blueprint $table): void {
            $table->unique(['company_id', 'area']);
        });

        Schema::table('ar_contacts', function (Blueprint $table): void {
            $table->dropIndex('ar_contacts_company_id_area_index');

            if (Schema::hasColumn('ar_contacts', 'regions')) {
                $table->dropColumn('regions');
            }
        });
    }
};
