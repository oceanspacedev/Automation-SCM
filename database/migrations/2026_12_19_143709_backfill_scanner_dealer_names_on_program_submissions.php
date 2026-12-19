<?php

use App\Models\Dealer;
use App\Models\ProgramSubmission;
use App\Services\DocumentAnalysisService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('program_submissions') || ! Schema::hasTable('dealers')) {
            return;
        }

        ProgramSubmission::withoutGlobalScopes(['area', 'brand', 'company'])
            ->withTrashed()
            ->whereNotNull('dealer_name')
            ->orderBy('id')
            ->chunkById(200, function (Collection $submissions): void {
                foreach ($submissions as $submission) {
                    if (! DocumentAnalysisService::isScannerOrGenericFilenameName((string) $submission->dealer_name)) {
                        continue;
                    }

                    $resolvedName = $this->resolveDealerName($submission);
                    if ($resolvedName === null) {
                        continue;
                    }

                    $updates = ['dealer_name' => $resolvedName];
                    if (is_array($submission->raw_data)) {
                        $rawDealerName = (string) ($submission->raw_data['dealer_name'] ?? '');
                        if ($rawDealerName !== '' && DocumentAnalysisService::isScannerOrGenericFilenameName($rawDealerName)) {
                            $rawData = $submission->raw_data;
                            $rawData['dealer_name'] = $resolvedName;
                            $updates['raw_data'] = json_encode($rawData, JSON_UNESCAPED_UNICODE);
                        }
                    }

                    DB::table('program_submissions')
                        ->where('id', $submission->id)
                        ->update($updates);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Data backfill only: repaired dealer names should remain intact on rollback.
    }

    /**
     * Resolve the authoritative Master Dealer name for a submission whose dealer_name was replaced by a scanner/app name.
     */
    private function resolveDealerName(ProgramSubmission $submission): ?string
    {
        $rawDataKodeBt = is_array($submission->raw_data) ? ($submission->raw_data['kode_bt'] ?? null) : null;
        $codes = array_values(array_unique(array_filter([
            Dealer::normalizeKodeBt($rawDataKodeBt),
            strtoupper(trim((string) $rawDataKodeBt)),
            Dealer::normalizeKodeBt($submission->id_real),
            strtoupper(trim((string) $submission->id_real)),
        ], static fn (mixed $code): bool => is_string($code) && $code !== '' && $code !== '-')));

        if ($codes === []) {
            return null;
        }

        $baseQuery = Dealer::withoutGlobalScopes(['area', 'brand', 'company'])
            ->whereNotNull('dealer_name')
            ->where('dealer_name', '!=', '');

        if ($submission->company_id !== null) {
            $baseQuery->where('company_id', $submission->company_id);
        }

        if (filled($submission->brand)) {
            $baseQuery->where('brand', $submission->brand);
        }

        $byKodeBt = (clone $baseQuery)->whereIn('kode_bt', $codes)->get(['area', 'region', 'sales_person', 'dealer_name']);
        $resolved = $this->pickBestDealerName($byKodeBt, $submission);
        if ($resolved !== null) {
            return $resolved;
        }

        $byIdRealme = (clone $baseQuery)->whereIn('id_realme', $codes)->get(['area', 'region', 'sales_person', 'dealer_name']);

        return $this->pickBestDealerName($byIdRealme, $submission);
    }

    /**
     * Pick the unambiguous matching dealer name from candidate Master Dealer rows.
     *
     * @param  Collection<int, Dealer>  $candidates
     */
    private function pickBestDealerName(Collection $candidates, ProgramSubmission $submission): ?string
    {
        $valid = $candidates->filter(
            static fn (Dealer $dealer): bool => ! DocumentAnalysisService::isScannerOrGenericFilenameName((string) $dealer->dealer_name)
        );

        if ($valid->isEmpty()) {
            return null;
        }

        if (filled($submission->region)) {
            $targetRegion = strtoupper(trim((string) $submission->region));
            $byRegion = $valid->filter(
                static fn (Dealer $dealer): bool => strtoupper(trim((string) $dealer->region)) === $targetRegion
            );
            if ($byRegion->isNotEmpty()) {
                $valid = $byRegion;
            }
        }

        if (filled($submission->sales_name)) {
            $targetSales = strtoupper(trim((string) $submission->sales_name));
            $bySales = $valid->filter(
                static fn (Dealer $dealer): bool => strtoupper(trim((string) $dealer->sales_person)) === $targetSales
            );
            if ($bySales->isNotEmpty()) {
                $valid = $bySales;
            }
        }

        $uniqueNames = $valid
            ->map(static fn (Dealer $dealer): string => trim((string) $dealer->dealer_name))
            ->unique()
            ->values();

        if ($uniqueNames->count() === 1) {
            return $uniqueNames->first();
        }

        if (filled($submission->area)) {
            $byArea = $valid->filter(
                static fn (Dealer $dealer): bool => (string) $dealer->area === (string) $submission->area
            );
            $areaNames = $byArea
                ->map(static fn (Dealer $dealer): string => trim((string) $dealer->dealer_name))
                ->unique()
                ->values();
            if ($areaNames->count() === 1) {
                return $areaNames->first();
            }
        }

        return null;
    }
};
