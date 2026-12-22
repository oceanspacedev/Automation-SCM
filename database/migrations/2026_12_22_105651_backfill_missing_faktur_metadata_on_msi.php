<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        if (! Schema::hasTable('program_submissions') || ! Schema::hasTable('data_programs') || ! Schema::hasTable('companies')) {
            return;
        }

        try {
            Artisan::call('faktur:backfill', [
                '--company' => 'msi',
                '--use-ai' => true,
                '--ai-limit' => 25,
            ]);
        } catch (Throwable $e) {
            Log::warning('Migration backfill_missing_faktur_metadata_on_msi failed: '.$e->getMessage());
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Data backfill migration is intentionally non-destructive on rollback.
    }
};
