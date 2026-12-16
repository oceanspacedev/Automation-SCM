<?php

use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Draft;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('drafts', function (Blueprint $table): void {
            $table->string('no_ref')->nullable()->after('cn_number');
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->string('no_ref')->nullable()->after('cn_number');
        });

        // Backfill PO/SJ baris MSI yang sudah ada dari No. CN draft-nya bila masih kosong
        $msiCompanyIds = Company::query()->where('slug', '!=', 'top')->pluck('id');
        if ($msiCompanyIds->isNotEmpty()) {
            DataProgram::withoutGlobalScopes()
                ->whereIn('company_id', $msiCompanyIds)
                ->whereNotNull('draft_id')
                ->where(function ($query): void {
                    $query->whereNull('no_po_sj')
                        ->orWhere('no_po_sj', '')
                        ->orWhere('no_po_sj', '-');
                })
                ->chunkById(500, function ($rows): void {
                    $draftCnById = Draft::withoutGlobalScopes()
                        ->whereIn('id', $rows->pluck('draft_id')->filter()->unique())
                        ->pluck('cn_number', 'id');

                    foreach ($rows as $row) {
                        $cn = trim((string) ($draftCnById[$row->draft_id] ?? ''));
                        if ($cn !== '') {
                            $row->forceFill(['no_po_sj' => $cn])->saveQuietly();
                        }
                    }
                });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('drafts', function (Blueprint $table): void {
            $table->dropColumn('no_ref');
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn('no_ref');
        });
    }
};
