<?php

use App\Models\Company;
use App\Models\Dealer;
use App\Services\CompanyContext;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $msi = Company::query()->where('slug', 'msi')->first();
        if (! $msi) {
            return;
        }

        app(CompanyContext::class)->run($msi->id, function (): void {
            Dealer::fillMissingTelemarketingByRegion();
        });
    }

    public function down(): void
    {
        // Data backfill cannot be reliably reversed once empty values are populated.
    }
};
