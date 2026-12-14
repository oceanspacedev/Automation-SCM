<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Separate Master Dealer by brand for PT MSI (keeping CV TOP shared across brands) and assign existing MSI rows to TECNO.
     */
    public function up(): void
    {
        Schema::table('dealers', function (Blueprint $table): void {
            $table->string('brand', 50)->default('')->after('company_id');
        });

        DB::table('dealers')
            ->where('company_id', '!=', 1)
            ->update(['brand' => 'tecno']);

        Schema::table('dealers', function (Blueprint $table): void {
            $table->unique(['company_id', 'brand', 'kode_bt']);
            $table->index(['company_id', 'brand', 'area']);
        });

        Schema::table('dealers', function (Blueprint $table): void {
            $table->dropUnique(['company_id', 'kode_bt']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hasDuplicates = DB::table('dealers')
            ->select('company_id', 'kode_bt')
            ->groupBy('company_id', 'kode_bt')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicates) {
            throw new RuntimeException('Rollback aborted because duplicate kode_bt rows exist across MSI brands.');
        }

        Schema::table('dealers', function (Blueprint $table): void {
            $table->unique(['company_id', 'kode_bt']);
        });

        Schema::table('dealers', function (Blueprint $table): void {
            $table->dropUnique(['company_id', 'brand', 'kode_bt']);
            $table->dropIndex(['company_id', 'brand', 'area']);
            $table->dropColumn('brand');
        });
    }
};
