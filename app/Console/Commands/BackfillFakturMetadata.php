<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\DataProgram;
use App\Models\ProgramSubmission;
use App\Services\CompanyContext;
use App\Services\DocumentAnalysisService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BackfillFakturMetadata extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'faktur:backfill
        {--company= : Filter by company slug (top or msi)}
        {--dry-run : Preview changes without writing to the database}
        {--use-ai : Use AI vision fallback when PDF text cannot be extracted (e.g. scanned image)}
        {--ai-limit=0 : Maximum number of AI vision fallback calls (0 = unlimited)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfill missing Nomor Faktur Pajak and Tanggal Faktur Pajak on Form Program & Data Program from uploaded Faktur Pajak files.';

    /**
     * Execute the console command.
     */
    public function handle(DocumentAnalysisService $aiService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $useAi = (bool) $this->option('use-ai');
        $aiLimit = max(0, (int) $this->option('ai-limit'));
        $aiCalls = 0;
        $companySlug = trim((string) $this->option('company'));

        $companyId = null;
        if ($companySlug !== '') {
            $companyId = Company::query()->where('slug', $companySlug)->value('id');
            if ($companyId === null) {
                $this->error("Company '{$companySlug}' tidak ditemukan.");

                return self::FAILURE;
            }
        }

        $submissionsUpdated = 0;
        $dataProgramsUpdated = 0;

        $submissionQuery = ProgramSubmission::withoutGlobalScopes(['company', 'area', 'brand'])
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->whereNotNull('tax_invoice_url')
            ->where('tax_invoice_url', '!=', '')
            ->where('tax_invoice_url', '!=', '-')
            ->where(function ($q): void {
                $q->whereNull('no_faktur')
                    ->orWhere('no_faktur', '')
                    ->orWhere('no_faktur', '-')
                    ->orWhereNull('tgl_faktur')
                    ->orWhere('tgl_faktur', '')
                    ->orWhere('tgl_faktur', '-');
            })
            ->orderBy('id');

        $urlCache = [];

        $submissionQuery->chunkById(100, function ($submissions) use ($aiService, $dryRun, $useAi, $aiLimit, &$aiCalls, &$submissionsUpdated, &$urlCache): void {
            foreach ($submissions as $submission) {
                try {
                    $url = trim((string) $submission->tax_invoice_url);
                    if (! array_key_exists($url, $urlCache)) {
                        $urlCache[$url] = $aiService->extractFakturMetaFromUrl($url);
                    }
                    $meta = $urlCache[$url];

                    $needsNo = blank($submission->no_faktur) || trim((string) $submission->no_faktur) === '-';
                    $needsTgl = blank($submission->tgl_faktur) || trim((string) $submission->tgl_faktur) === '-';

                    $canUseAi = $useAi && ($aiLimit === 0 || $aiCalls < $aiLimit);
                    if ($canUseAi && (($needsNo && blank($meta['no_faktur'])) || ($needsTgl && blank($meta['tgl_faktur'])))) {
                        $aiCalls++;
                        $analyzed = app(CompanyContext::class)->run((int) $submission->company_id, function () use ($aiService, $submission): array {
                            return $aiService->inspectDocumentFiles([
                                'dealer_name' => $submission->dealer_name,
                                'program_name' => $submission->program_name,
                                'no_faktur' => $submission->no_faktur,
                                'tgl_faktur' => $submission->tgl_faktur,
                            ], [
                                'cn' => $submission->credit_note_url,
                                'faktur' => $submission->tax_invoice_url,
                            ]);
                        });
                        $meta['no_faktur'] ??= $analyzed['financial']['no_faktur'] ?? null;
                        $meta['tgl_faktur'] ??= $analyzed['financial']['tgl_faktur'] ?? null;
                        $urlCache[$url] = $meta;
                    }

                    $updates = [];
                    if ($needsNo && filled($meta['no_faktur'])) {
                        $updates['no_faktur'] = $meta['no_faktur'];
                    }
                    if ($needsTgl && filled($meta['tgl_faktur'])) {
                        $updates['tgl_faktur'] = $meta['tgl_faktur'];
                    }

                    if ($updates !== []) {
                        if (! $dryRun) {
                            $submission->update($updates);
                        }
                        $submissionsUpdated++;
                    }
                } catch (\Throwable $e) {
                    Log::warning("faktur:backfill skipped submission #{$submission->id}: ".$e->getMessage());
                }
            }
        });

        $dpQuery = DataProgram::withoutGlobalScopes(['company', 'area', 'brand'])
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->whereNotNull('cek_fp')
            ->where('cek_fp', '!=', '')
            ->where('cek_fp', '!=', '-')
            ->where(function ($q): void {
                $q->whereNull('no_faktur_pajak')
                    ->orWhere('no_faktur_pajak', '')
                    ->orWhere('no_faktur_pajak', '-');
            })
            ->orderBy('id');

        $dpQuery->chunkById(100, function ($rows) use ($aiService, $dryRun, &$dataProgramsUpdated, &$urlCache): void {
            $urls = $rows->pluck('cek_fp')->map(fn (?string $u): string => trim((string) $u))->filter()->unique()->values();

            $submissionsByUrl = ProgramSubmission::withoutGlobalScopes(['company', 'area', 'brand'])
                ->whereIn('tax_invoice_url', $urls)
                ->whereNotNull('no_faktur')
                ->where('no_faktur', '!=', '')
                ->where('no_faktur', '!=', '-')
                ->get(['company_id', 'area', 'brand', 'tax_invoice_url', 'no_faktur'])
                ->keyBy(fn (ProgramSubmission $s): string => "{$s->company_id}|{$s->area}|{$s->brand}|".trim((string) $s->tax_invoice_url));

            foreach ($rows as $dp) {
                try {
                    $url = trim((string) $dp->cek_fp);
                    $matchedSub = $submissionsByUrl->get("{$dp->company_id}|{$dp->area}|{$dp->brand}|{$url}");
                    $noFaktur = $matchedSub?->no_faktur;

                    if (blank($noFaktur)) {
                        if (! array_key_exists($url, $urlCache)) {
                            $urlCache[$url] = $aiService->extractFakturMetaFromUrl($url);
                        }
                        $noFaktur = $urlCache[$url]['no_faktur'] ?? null;
                    }

                    if (filled($noFaktur) && trim((string) $noFaktur) !== '-') {
                        if (! $dryRun) {
                            $dp->update(['no_faktur_pajak' => trim((string) $noFaktur)]);
                        }
                        $dataProgramsUpdated++;
                    }
                } catch (\Throwable $e) {
                    Log::warning("faktur:backfill skipped data_program #{$dp->id}: ".$e->getMessage());
                }
            }
        });

        $prefix = $dryRun ? '[DRY RUN] ' : '';
        $this->info("{$prefix}Selesai: {$submissionsUpdated} Form Program diperbarui, {$dataProgramsUpdated} Data Program diperbarui.");

        return self::SUCCESS;
    }
}
