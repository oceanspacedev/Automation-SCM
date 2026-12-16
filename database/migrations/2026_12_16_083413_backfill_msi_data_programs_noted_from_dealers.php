<?php

use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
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
        if (! Schema::hasTable('companies') || ! Schema::hasTable('dealers') || ! Schema::hasTable('data_programs')) {
            return;
        }

        $msiCompanyId = Company::query()->where('slug', 'msi')->value('id');
        if (! $msiCompanyId) {
            return;
        }

        $byKodeBt = [];
        $byIdRealme = [];

        Dealer::withoutGlobalScopes(['area', 'brand', 'company'])
            ->where('company_id', $msiCompanyId)
            ->whereNotNull('reffnote')
            ->get(['brand', 'kode_bt', 'id_realme', 'reffnote'])
            ->each(function (Dealer $dealer) use (&$byKodeBt, &$byIdRealme): void {
                $reffnote = trim((string) $dealer->reffnote);
                if (DataProgram::isBlankReference($reffnote)) {
                    return;
                }

                $brand = (string) $dealer->brand;
                $kodeBt = Dealer::normalizeKodeBt($dealer->kode_bt);
                if ($kodeBt !== null) {
                    $byKodeBt[$brand.'|'.$kodeBt] = $reffnote;
                }

                $idRealme = strtoupper(trim((string) $dealer->id_realme));
                if ($idRealme !== '') {
                    $byIdRealme[$brand.'|'.$idRealme] = $reffnote;
                }
            });

        if ($byKodeBt === [] && $byIdRealme === []) {
            return;
        }

        DataProgram::withoutGlobalScopes(['area', 'brand', 'company'])
            ->where('company_id', $msiCompanyId)
            ->where(function ($query): void {
                $query->whereNull('noted')
                    ->orWhere('noted', '')
                    ->orWhere('noted', '-');
            })
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($byKodeBt, $byIdRealme): void {
                foreach ($rows as $dp) {
                    $brand = (string) $dp->brand;
                    $kodeBt = Dealer::normalizeKodeBt($dp->kode_bt);
                    $idGs = strtoupper(trim((string) $dp->id_gs));

                    $reffnote = ($kodeBt !== null ? ($byKodeBt[$brand.'|'.$kodeBt] ?? null) : null)
                        ?? ($idGs !== '' ? ($byIdRealme[$brand.'|'.$idGs] ?? null) : null);

                    if (filled($reffnote)) {
                        DB::table('data_programs')
                            ->where('id', $dp->id)
                            ->update(['noted' => $reffnote]);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Backfill data-only: biarkan nilai noted yang sudah terisi tetap ada saat rollback.
    }
};
