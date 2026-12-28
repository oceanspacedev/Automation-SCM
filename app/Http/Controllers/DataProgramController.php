<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\ProgramApprovalLog;
use App\Models\ProgramReconciliationLog;
use App\Models\ProgramSubmission;
use App\Models\Region;
use App\Models\TeamContact;
use App\Services\AreaContext;
use App\Services\CompanyContext;
use App\Services\DataProgramPoImportService;
use App\Services\DataProgramSyncService;
use App\Services\InvoiceCalculator;
use App\Services\ProgramApprovalFlow;
use App\Services\ProgramReconciliationService;
use App\Services\SpreadsheetExport;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Closure;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DataProgramController extends Controller
{
    /**
     * Columns that can be filled straight in the Data Program table like a spreadsheet (cell edit & drag-to-fill).
     *
     * @var array<int, string>
     */
    private const GRID_FIELDS = ['no_po', 'no_po_sj', 'no_transaksi', 'no_sj'];

    private const MSI_GRID_FIELDS = ['msi_remark_ii', 'msi_tanggal_program', 'msi_no_referensi_cn', 'msi_keterangan_potong_cn', 'msi_ket_tgl_status', 'msi_po_wo', 'msi_no_bill_wo', 'bank', 'norek', 'namrek', 'msi_cek_puput', 'msi_cek_1', 'msi_cek_2'];

    private function isMsi(): bool
    {
        return Brand::usesMsiStyle();
    }

    public function __construct(
        protected DataProgramSyncService $syncService,
        protected ProgramReconciliationService $reconciliationService,
        protected WhatsAppService $waService
    ) {}

    /**
     * Get paginated list of Data Program records with stats and filter options.
     */
    public function destroy(int $id): JsonResponse
    {
        $record = DataProgram::findOrFail($id);
        $record->delete();

        return response()->json(['success' => true, 'message' => 'Data berhasil dihapus.']);
    }

    public function index(Request $request): JsonResponse
    {
        $query = DataProgram::query();

        // 1. Text Search
        if ($search = trim((string) $request->input('search'))) {
            $this->applySearchFilter($query, $search);
        }

        // 2. Region / Big Region Filter
        if ($region = trim((string) $request->input('region'))) {
            $query->where(function ($q) use ($region) {
                $q->where('region', $region)
                    ->orWhere('big_region', $region);
            });
        }

        // 3. Program Filter
        if ($program = trim((string) $request->input('program'))) {
            $query->where(function ($q) use ($program) {
                $q->where('program', $program)
                    ->orWhere('program_name', $program);
            });
        }

        // 3b. Dealer Filter
        if ($dealer = trim((string) $request->input('dealer'))) {
            $query->where('dealer_name', $dealer);
        }

        // 4. Status Potong Purchase / MSI Keterangan Approval Filter
        if ($statusPurchase = trim((string) $request->input('status_purchase'))) {
            $this->applyStatusPurchaseFilter($query, $statusPurchase);
        }

        // 5. Status Potong AR Filter
        if ($statusAr = trim((string) $request->input('status_ar'))) {
            $query->where('status_potong_ar', $statusAr);
        }

        // 6. Cek Dokumen Filter
        if ($cekDokumen = trim((string) $request->input('cek_dokumen'))) {
            $query->where('cek_dokumen', $cekDokumen);
        }

        // 7. Keterangan Filter
        if ($keterangan = trim((string) $request->input('keterangan'))) {
            $query->where('keterangan', $keterangan);
        }

        // Calculate summary based on current filtered query
        $summaryQuery = clone $query;
        $totalNetPay = (float) $summaryQuery->sum('net_pay');
        $totalIncentive = (float) $summaryQuery->sum('incentive');
        $totalDpp = (float) $summaryQuery->sum('dpp');
        $totalPpn = (float) $summaryQuery->sum('ppn');
        $totalPph = (float) $summaryQuery->sum('nilai_pph');
        $countSudahPotong = (int) (clone $query)->where('status_potong_purchase', 'like', '%SUDAH%')->count();
        $countBisaPotong = (int) (clone $query)->where('status_potong_purchase', 'like', '%BISA%')->count();

        // Sort order
        $sortBy = (string) $request->input('sort_by', 'id');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $allowedSorts = [
            'id', 'dealer_name', 'kode_bt', 'program_name', 'region',
            'incentive', 'dpp', 'ppn', 'nilai_pph', 'net_pay',
            'status_potong_purchase', 'status_potong_ar', 'tgl_potong_tf',
        ];

        if (in_array($sortBy, $allowedSorts, true)) {
            $query->orderBy($sortBy, $sortDir);
        } else {
            $query->orderBy('id', 'desc');
        }

        $perPage = min(100, max(10, (int) $request->input('per_page', 50)));
        $items = $query->paginate($perPage);
        $this->attachTglFp($items->getCollection());
        if ($this->isMsi()) {
            $this->enrichMsiRows($items->getCollection());
        }

        // Filter options for dropdowns (cached briefly or fetched distinctly)
        $regionOptions = DataProgram::whereNotNull('region')
            ->where('region', '!=', '')
            ->distinct()
            ->orderBy('region')
            ->pluck('region');

        if ($this->isMsi()) {
            $regionOptions = Region::activeNamesFor()
                ->merge($regionOptions)
                ->unique()
                ->sort()
                ->values();
        }

        $programOptions = DataProgram::whereNotNull('program_name')
            ->where('program_name', '!=', '')
            ->distinct()
            ->orderBy('program_name')
            ->pluck('program_name');

        $dealerOptions = DataProgram::whereNotNull('dealer_name')
            ->where('dealer_name', '!=', '')
            ->distinct()
            ->orderBy('dealer_name')
            ->pluck('dealer_name');

        $statusPurchaseOptions = $this->isMsi()
            ? collect(['DICEK PAJAK', 'APPROVED', 'REJECT & AJUKAN ULANG', 'BELUM BISA POTONG'])
            : DataProgram::whereNotNull('status_potong_purchase')
                ->where('status_potong_purchase', '!=', '')
                ->distinct()
                ->orderBy('status_potong_purchase')
                ->pluck('status_potong_purchase');

        $statusArOptions = DataProgram::whereNotNull('status_potong_ar')
            ->where('status_potong_ar', '!=', '')
            ->distinct()
            ->orderBy('status_potong_ar')
            ->pluck('status_potong_ar');

        $lastSyncedAt = DataProgram::latest('updated_at')->value('updated_at')?->toIso8601String();

        return response()->json([
            'items' => $items->items(),
            'pagination' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
            'summary' => [
                'total_rows' => $items->total(),
                'total_net_pay' => $totalNetPay,
                'total_incentive' => $totalIncentive,
                'total_dpp' => $totalDpp,
                'total_ppn' => $totalPpn,
                'total_pph' => $totalPph,
                'count_sudah_potong' => $countSudahPotong,
                'count_bisa_potong' => $countBisaPotong,
                'last_synced_at' => $lastSyncedAt,
            ],
            'filter_options' => [
                'regions' => $regionOptions,
                'programs' => $programOptions,
                'dealers' => $dealerOptions,
                'status_purchase' => $statusPurchaseOptions,
                'status_ar' => $statusArOptions,
            ],
        ]);
    }

    /**
     * Trigger synchronization from Google Spreadsheet.
     */
    public function sync(Request $request): JsonResponse
    {
        try {
            $customUrl = $request->input('url');
            $limit = max(0, (int) $request->input('limit', 0));

            if ($customUrl) {
                if (str_contains($customUrl, 'script.google.com/macros/s/')) {
                    $this->syncService->setWebAppUrl($customUrl);
                } else {
                    $this->syncService->setSpreadsheetUrl($customUrl);
                }
            }

            $result = $this->syncService->sync($customUrl, $limit);

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'data' => $result,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal melakukan sinkronisasi: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * Get configured spreadsheet URL.
     */
    public function getUrl(): JsonResponse
    {
        return response()->json([
            'url' => $this->syncService->getSpreadsheetUrl(),
            'webapp_url' => $this->syncService->getWebAppUrl(),
        ]);
    }

    /**
     * Save the selected area's Google Spreadsheet link and Apps Script Web App URL.
     */
    public function saveUrl(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['nullable', 'url'],
            'webapp_url' => ['nullable', 'url'],
        ]);

        if (! empty($validated['url'])) {
            $this->syncService->setSpreadsheetUrl($validated['url']);
        }

        if (! empty($validated['webapp_url'])) {
            $this->syncService->setWebAppUrl($validated['webapp_url']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Link Google Spreadsheet Data Program berhasil disimpan.',
            'url' => $this->syncService->getSpreadsheetUrl(),
            'webapp_url' => $this->syncService->getWebAppUrl(),
        ]);
    }

    /**
     * Export filtered dataset to CSV or Excel (.xlsx).
     */
    public function export(Request $request, SpreadsheetExport $spreadsheetExport): StreamedResponse
    {
        $query = DataProgram::query();

        if ($ids = $request->input('ids')) {
            $idList = is_array($ids) ? $ids : array_filter(explode(',', (string) $ids));
            if (! empty($idList)) {
                $query->whereIn('id', $idList);
            }
        }

        if ($search = trim((string) $request->input('search'))) {
            $this->applySearchFilter($query, $search);
        }

        if ($region = trim((string) $request->input('region'))) {
            $query->where(function ($q) use ($region) {
                $q->where('region', $region)->orWhere('big_region', $region);
            });
        }

        if ($program = trim((string) $request->input('program'))) {
            $query->where(fn ($q) => $q->where('program', $program)->orWhere('program_name', $program));
        }

        if ($dealer = trim((string) $request->input('dealer'))) {
            $query->where('dealer_name', $dealer);
        }

        if ($statusPurchase = trim((string) $request->input('status_purchase'))) {
            $this->applyStatusPurchaseFilter($query, $statusPurchase);
        }

        if ($statusAr = trim((string) $request->input('status_ar'))) {
            $query->where('status_potong_ar', $statusAr);
        }

        if ($cekDokumen = trim((string) $request->input('cek_dokumen'))) {
            $query->where('cek_dokumen', $cekDokumen);
        }

        if ($keterangan = trim((string) $request->input('keterangan'))) {
            $query->where('keterangan', $keterangan);
        }

        $isMsi = $this->isMsi();
        $headers = $this->exportHeaders($isMsi);
        $filenamePrefix = $isMsi ? 'data_program_msi_' : 'data_program_';
        $format = strtolower(trim((string) $request->input('format', 'csv')));

        if (in_array($format, ['xlsx', 'excel'], true)) {
            $toLink = static function (?string $url, string $label): array|string|null {
                if (blank($url)) {
                    return null;
                }
                $trimmed = trim($url);
                $lower = strtolower($trimmed);
                if (str_starts_with($lower, 'http://') || str_starts_with($lower, 'https://')) {
                    return SpreadsheetExport::link($trimmed, $label);
                }

                return $trimmed;
            };

            $rows = $query->lazy()->chunk(500)->flatMap(function ($chunk) use ($isMsi, $toLink) {
                $chunkRows = $chunk->collect();
                $this->attachTglFp($chunkRows);
                if ($isMsi) {
                    $this->enrichMsiRows($chunkRows);
                }

                return $chunkRows->map(fn (DataProgram $r): array => $this->formatExportRow($r, $isMsi, $toLink));
            });

            return $spreadsheetExport->download(
                $filenamePrefix.date('Ymd_His').'.xlsx',
                'Data Program',
                $headers,
                $rows
            );
        }

        $companyId = app(CompanyContext::class)->id();

        return response()->streamDownload(function () use ($query, $headers, $isMsi, $companyId) {
            app(CompanyContext::class)->run($companyId, function () use ($query, $headers, $isMsi): void {
                $output = fopen('php://output', 'w');
                fputcsv($output, $headers);

                $query->chunk(1000, function (Collection $rows) use ($output, $isMsi) {
                    $this->attachTglFp($rows);
                    if ($isMsi) {
                        $this->enrichMsiRows($rows);
                    }

                    foreach ($rows as $r) {
                        fputcsv($output, $this->formatExportRow($r, $isMsi));
                    }
                });

                fclose($output);
            });
        }, $filenamePrefix.date('Ymd_His').'.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * Filter by status_potong_purchase (CV TOP) or the derived KETERANGAN APPROVAL status (PT MSI).
     */
    private function applyStatusPurchaseFilter($query, string $statusPurchase): void
    {
        if (! $this->isMsi()) {
            $query->where('status_potong_purchase', $statusPurchase);

            return;
        }

        $upperFilter = strtoupper($statusPurchase);
        $settledPurchase = ['SUDAH POTONG', DataProgram::DONE_TRANSFER];
        $approvedAr = ['DEALER SETUJU (PROSES AR)', DataProgram::TRANSFER_APPROVED, 'PENDING DEALER', 'DONE', 'SUDAH POTONG', DataProgram::DONE_TRANSFER];
        $taxCheckedClause = static function ($q): void {
            $q->whereNotNull('tax_checked_at')
                ->orWhere(static fn ($t) => $t->whereNotNull('cek_pajak_tarif')->whereNotIn('cek_pajak_tarif', ['', '-']));
        };

        if ($upperFilter === 'REJECT & AJUKAN ULANG' || $upperFilter === DataProgram::TAX_REJECTED) {
            $query->where('status_potong_purchase', DataProgram::TAX_REJECTED);
        } elseif ($upperFilter === 'APPROVED') {
            $query->where(static function ($q) use ($settledPurchase, $approvedAr, $taxCheckedClause): void {
                $q->where($taxCheckedClause)
                    ->orWhereIn('status_potong_purchase', $settledPurchase)
                    ->orWhereIn('status_potong_ar', $approvedAr);
            })->where(static fn ($q) => $q->whereNull('status_potong_purchase')->orWhere('status_potong_purchase', '!=', DataProgram::TAX_REJECTED));
        } elseif ($upperFilter === 'DICEK PAJAK') {
            $query->where(static fn ($q) => $q->where('status_potong_purchase', 'BISA DI POTONG')->orWhereNotNull('tax_notified_at'))
                ->where(static fn ($q) => $q->whereNull('status_potong_purchase')->orWhereNotIn('status_potong_purchase', [DataProgram::TAX_REJECTED, ...$settledPurchase]))
                ->where(static fn ($q) => $q->whereNull('status_potong_ar')->orWhereNotIn('status_potong_ar', $approvedAr))
                ->whereNot($taxCheckedClause);
        } else {
            $query->where('status_potong_purchase', $statusPurchase);
        }
    }

    /**
     * Attach MSI-derived attributes (ASM, invoice number, remark, program date, remark II) to a collection of rows.
     *
     * @param  Collection<int, DataProgram>  $rows
     */
    protected function enrichMsiRows(Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $kodeBts = $rows->pluck('kode_bt')->filter()->unique()->values();
        $idGsList = $rows->pluck('id_gs')->filter()->unique()->values();
        $dealerNames = $rows->pluck('dealer_name')
            ->map(fn ($name): string => strtoupper(trim((string) $name)))
            ->filter(fn (string $name): bool => $name !== '' && $name !== '-')
            ->unique()
            ->values();

        $dealers = ($kodeBts->isNotEmpty() || $idGsList->isNotEmpty() || $dealerNames->isNotEmpty())
            ? Dealer::withoutGlobalScopes(['area', 'brand'])
                ->where(function ($query) use ($kodeBts, $idGsList, $dealerNames): void {
                    $hasClause = false;
                    if ($kodeBts->isNotEmpty()) {
                        $query->whereIn('kode_bt', $kodeBts);
                        $hasClause = true;
                    }
                    if ($idGsList->isNotEmpty()) {
                        $hasClause
                            ? $query->orWhereIn('id_realme', $idGsList)
                            : $query->whereIn('id_realme', $idGsList);
                        $hasClause = true;
                    }
                    if ($dealerNames->isNotEmpty()) {
                        $placeholders = implode(', ', array_fill(0, $dealerNames->count(), '?'));
                        $hasClause
                            ? $query->orWhereRaw("UPPER(TRIM(dealer_name)) IN ({$placeholders})", $dealerNames->all())
                            : $query->whereRaw("UPPER(TRIM(dealer_name)) IN ({$placeholders})", $dealerNames->all());
                    }
                })
                ->get(['area', 'brand', 'kode_bt', 'id_realme', 'dealer_name', 'asm', 'reffnote', 'npwp'])
            : collect();
        $dealersByKey = $dealers->keyBy(fn (Dealer $dealer): string => $dealer->area.'|'.$dealer->brand.'|'.$dealer->kode_bt);
        $drafts = Draft::withoutGlobalScopes(['area', 'brand', 'company'])
            ->whereIn('id', $rows->pluck('draft_id')->filter())
            ->get(['id', 'cn_number', 'item_name', 'program_name', 'invoice_date'])
            ->keyBy('id');

        foreach ($rows as $row) {
            $draft = $drafts->get($row->draft_id);
            $brand = filled($row->brand) ? $row->brand : '';
            $dealerKey = $row->area.'|'.$brand.'|'.$row->kode_bt;
            $rowDealerName = strtoupper(trim((string) $row->dealer_name));
            $matchedDealer = $dealersByKey->get($dealerKey)
                ?? ($brand !== '' && filled($row->kode_bt) ? $dealers->first(fn (Dealer $d): bool => $d->brand === $brand && $d->kode_bt === $row->kode_bt) : null)
                ?? (filled($row->kode_bt) ? $dealers->first(fn (Dealer $d): bool => $d->area === $row->area && $d->kode_bt === $row->kode_bt) : null)
                ?? (filled($row->kode_bt) ? $dealers->first(fn (Dealer $d): bool => $d->kode_bt === $row->kode_bt) : null)
                ?? (filled($row->id_gs) ? $dealers->first(fn (Dealer $d): bool => ($brand === '' || $d->brand === $brand) && strcasecmp((string) $d->id_realme, (string) $row->id_gs) === 0) : null)
                ?? ($rowDealerName !== '' && $rowDealerName !== '-'
                    ? ($dealers->first(fn (Dealer $d): bool => ($brand === '' || $d->brand === $brand) && strtoupper(trim((string) $d->dealer_name)) === $rowDealerName)
                        ?? $dealers->first(fn (Dealer $d): bool => strtoupper(trim((string) $d->dealer_name)) === $rowDealerName))
                    : null);
            $row->asm = $matchedDealer?->asm;
            $dealerNpwp = trim((string) ($matchedDealer?->npwp ?? ''));
            if ($dealerNpwp !== '' && $dealerNpwp !== '-') {
                $row->npwp = $dealerNpwp;
            } elseif (DataProgram::isBlankReference($row->npwp)) {
                $row->npwp = null;
            }
            if (DataProgram::isBlankReference($row->noted) && filled($matchedDealer?->reffnote)) {
                $row->noted = trim((string) $matchedDealer->reffnote);
            }
            $row->invoice_number = $draft?->cn_number;
            $row->msi_remark = filled($draft?->item_name)
                ? $draft->item_name
                : trim(implode(' ', array_filter(['Marketing Service Fee', $row->program_name, $row->dealer_name])));
            if (blank($row->msi_tanggal_program)) {
                $rawDate = $draft?->invoice_date ?: $row->tgl_share_cn;
                if (filled($rawDate)) {
                    try {
                        $row->msi_tanggal_program = Carbon::parse($rawDate)->format('n/j/Y');
                    } catch (\Throwable) {
                        $row->msi_tanggal_program = $rawDate;
                    }
                }
            }
            if (blank($row->msi_remark_ii)) {
                $row->msi_remark_ii = $row->program_name ?: $draft?->program_name;
            }

            $tax = $row->msiTaxBreakdown();
            $row->msi_tax_status = $tax['status'];
            $row->msi_approval_label = app(ProgramApprovalFlow::class)->msiApprovalLabel($row);
            $row->msi_dpp_display = $tax['dpp'];
            $row->msi_dpp_lain_display = $tax['dpp_lain'];
            $row->msi_ppn_display = $tax['ppn'];
            $row->msi_pph23_2 = $tax['pph23_2'];
            $row->msi_pph23_15 = $tax['pph23_15'];
            $row->msi_pph21 = $tax['pph21'];
            $row->msi_pph_final_05 = $tax['pph_final_05'];
        }
    }

    /**
     * Column headings for Data Program export based on the active company layout.
     *
     * @return array<int, string>
     */
    protected function exportHeaders(bool $isMsi): array
    {
        if ($isMsi) {
            return [
                'CODE SHOP', 'DEALER', 'SALES', 'ASM', 'TELEMARKETING', 'REGION',
                'REBATE PROGRAM', 'DPP', 'DPP LAINNYA', 'PPN', 'PPH 23 2%', 'PPH 23 15%', 'PPH 21 2,5%', 'PPH FINAL 0,5%', 'NETPAY',
                'REMARK', 'TANGGAL PROGRAM', 'REMARK II', 'NPWP', 'STATUS', 'TANGGAL POTONG CN',
                'NO REFERENSI CN', 'KETERANGAN POTONG CN', 'INVOICE', 'FAKTUR PAJAK', 'TANGGAL FAKTUR PAJAK',
                'KETERANGAN APPROVAL', 'KET TGL STATUS', 'PO / SJ', 'NO TRANSAKSI',
                'PO (WO)', 'NO BILL (WO)', 'LINK INVOICE', 'LINK FAKTUR PAJAK', 'KTP',
                'BANK', 'NO REKENING', 'NAMA PEMILIK BANK', 'NO UID', 'CEK PAJAK', 'CEK', 'R-NOTE', 'PROGRAM HQ',
                'PRIODE PROGRAM', 'DAY',
            ];
        }

        return [
            'NAMA DEALER', 'PROGRAM', 'Kode BT', 'NAMA PROGRAM', 'PERIODE',
            'REGION', 'NO PO', 'ID GS', 'Status DL',
            'SALES PERSON', 'TELEMARKETING', 'WAJIB PAJAK', 'TRF PPH',
            'INCENTIVE', 'DPP', 'DPP LAIN', 'PPN', 'NILAI PPH', 'NET PAY',
            'CEK PAJAK TARIF PPH', 'SELISIH', 'NOTE PPH', 'CEK PPN', 'SELISIH PPN', 'NOTE PPN', 'NO FAKTUR PAJAK', 'TGL FP',
            'KET FAKTUR PAJAK', 'NO PO/SJ', 'NO TRANSAKSI', 'Tgl Input',
            'Tgl Share CN', 'Lama Pending', 'Keterangan', 'CEK DOKUMEN',
            'STATUS POTONG BY PURCHASE', 'STATUS POTONG BY AR', 'TANGGAL POTONG/TF',
            'No. UID', 'NO. PEMBAYARAN', 'TGL INPUT BANK PPH', 'T/F',
            'TGL PROSES', 'TGL SJ', 'NO.SJ', 'INFO BANK', 'PENDING POTONGAN',
            'NPWP', 'NAMA NPWP', 'BUKTI TF', 'CN', 'AGREMENT', 'CEK FP',
            'CEK EVIDANCE', 'Noted', 'Norek', 'Namrek', 'Bank', 'BIG REGION',
        ];
    }

    /**
     * Format one Data Program record for CSV or Excel export.
     *
     * @param  (Closure(?string, string): (array|string|null))|null  $linkFormatter
     * @return array<int, mixed>
     */
    protected function formatExportRow(DataProgram $r, bool $isMsi, ?Closure $linkFormatter = null): array
    {
        $formatLink = $linkFormatter ?? static fn (?string $url, string $label): ?string => $url;

        if ($isMsi) {
            $tax = $r->msiTaxBreakdown();

            $purchaseStatus = strtoupper(trim((string) $r->status_potong_purchase));
            $arStatus = strtoupper(trim((string) $r->status_potong_ar));
            $ketPotongCn = filled($r->msi_keterangan_potong_cn)
                ? trim((string) $r->msi_keterangan_potong_cn)
                : (in_array($purchaseStatus, ['SUDAH POTONG', DataProgram::DONE_TRANSFER], true)
                    || in_array($arStatus, ['DONE', DataProgram::DONE_TRANSFER, 'SUDAH POTONG'], true)
                    ? 'SUDAH POTONG'
                    : 'BELUM POTONG');

            $statusByPurchase = app(ProgramApprovalFlow::class)->msiApprovalLabel($r);

            return [
                $r->kode_bt,
                $r->dealer_name,
                $r->sales_person,
                $r->asm,
                $r->telemarketing,
                $r->region,
                $r->incentive,
                $tax['dpp'],
                $tax['dpp_lain'],
                $tax['ppn'],
                $tax['pph23_2'],
                $tax['pph23_15'],
                $tax['pph21'],
                $tax['pph_final_05'],
                $r->net_pay,
                $r->msi_remark,
                $r->msi_tanggal_program,
                $r->msi_remark_ii,
                $r->npwp,
                $tax['status'] === 'PKP PRIBADI' ? 'PRIBADI' : $tax['status'],
                $r->tgl_potong_tf,
                $r->msi_no_referensi_cn,
                $ketPotongCn,
                $r->invoice_number,
                $r->no_faktur_pajak,
                $r->tgl_fp,
                $statusByPurchase,
                $r->msi_ket_tgl_status,
                $r->no_po_sj,
                $r->no_transaksi,
                $r->msi_po_wo,
                $r->msi_no_bill_wo,
                $formatLink($r->cn, 'Lihat dokumen'),
                $formatLink($r->cek_fp, 'Lihat dokumen'),
                $formatLink($r->cek_evidance, 'Lihat KTP'),
                $r->bank,
                $r->norek,
                $r->namrek,
                $r->no_uid,
                $r->cek_pajak_tarif,
                $r->msi_cek_1,
                $r->noted,
                $r->program_name,
                $r->periode,
                $r->lama_pending,
            ];
        }

        return [
            $r->dealer_name, $r->program, $r->kode_bt, $r->program_name, $r->periode,
            $r->region, $r->no_po, $r->id_gs, $r->status_dl,
            $r->sales_person, $r->telemarketing, $r->wajib_pajak, $r->trf_pph,
            $r->incentive, $r->dpp, $r->dpp_lain, $r->ppn, $r->nilai_pph, $r->net_pay,
            $r->cek_pajak_tarif, $r->selisih, $r->note_pph, $r->cek_ppn, $r->selisih_ppn, $r->note_ppn, $r->no_faktur_pajak, $r->tgl_fp,
            $r->ket_faktur_pajak, $r->no_po_sj, $r->no_transaksi, $r->tgl_input,
            $r->tgl_share_cn, $r->lama_pending, $r->keterangan, $r->cek_dokumen,
            $r->status_potong_purchase, $r->status_potong_ar, $r->tgl_potong_tf,
            $r->no_uid, $r->no_pembayaran, $r->tgl_input_bank_pph, $r->tf_status,
            $r->tgl_proses, $r->tgl_sj, $r->no_sj, $r->info_bank, $r->pending_potongan,
            $r->npwp, $r->nama_npwp,
            $formatLink($r->program_2, 'Bukti TF'),
            $formatLink($r->cn, 'CN'),
            $formatLink($r->agrement, 'Agreement'),
            $formatLink($r->cek_fp, 'Cek FP'),
            $formatLink($r->cek_evidance, 'Cek Evidance'),
            $r->noted, $r->norek, $r->namrek, $r->bank, $r->big_region,
        ];
    }

    /**
     * Filter Data Program rows by text search across dealer, program, PO/SJ, transaction, and tax invoice fields.
     *
     * @param  Builder<DataProgram>  $query
     */
    protected function applySearchFilter(Builder $query, string $search): void
    {
        $query->where(function (Builder $q) use ($search): void {
            $q->where('dealer_name', 'like', "%{$search}%")
                ->orWhere('kode_bt', 'like', "%{$search}%")
                ->orWhere('program_name', 'like', "%{$search}%")
                ->orWhere('program', 'like', "%{$search}%")
                ->orWhere('sales_person', 'like', "%{$search}%")
                ->orWhere('id_gs', 'like', "%{$search}%")
                ->orWhere('no_po', 'like', "%{$search}%")
                ->orWhere('no_po_sj', 'like', "%{$search}%")
                ->orWhere('no_sj', 'like', "%{$search}%")
                ->orWhere('no_transaksi', 'like', "%{$search}%")
                ->orWhere('no_faktur_pajak', 'like', "%{$search}%");
        });
    }

    /**
     * Attach Tgl FP (and missing No. Faktur Pajak when matched by Faktur URL) from matching Program Submission for PKP Data Program rows.
     *
     * @param  Collection<int, DataProgram>  $rows
     */
    protected function attachTglFp(Collection $rows): void
    {
        $invoiceNumbers = $rows->pluck('no_faktur_pajak')
            ->map(fn (?string $number): string => trim((string) $number))
            ->filter(fn (string $number): bool => $number !== '' && $number !== '-')
            ->unique()
            ->values();

        $fakturUrls = $rows->pluck('cek_fp')
            ->map(fn (?string $url): string => trim((string) $url))
            ->filter(fn (string $url): bool => $url !== '' && $url !== '-' && str_starts_with($url, 'http'))
            ->unique()
            ->values();

        if ($invoiceNumbers->isEmpty() && $fakturUrls->isEmpty()) {
            foreach ($rows as $row) {
                $row->tgl_fp = null;
            }

            return;
        }

        $submissions = ProgramSubmission::query()
            ->where(function (Builder $query) use ($invoiceNumbers, $fakturUrls): void {
                if ($invoiceNumbers->isNotEmpty()) {
                    $query->whereIn('no_faktur', $invoiceNumbers);
                }
                if ($fakturUrls->isNotEmpty()) {
                    $invoiceNumbers->isNotEmpty()
                        ? $query->orWhereIn('tax_invoice_url', $fakturUrls)
                        : $query->whereIn('tax_invoice_url', $fakturUrls);
                }
            })
            ->orderBy('id')
            ->get(['area', 'brand', 'no_faktur', 'tgl_faktur', 'tax_invoice_url', 'ppn']);

        $byNumber = [];
        $byUrl = [];

        foreach ($submissions as $invoice) {
            $noFaktur = trim((string) $invoice->no_faktur);
            if ($noFaktur !== '' && $noFaktur !== '-') {
                $key = "{$invoice->area}|{$invoice->brand}|{$noFaktur}";
                if (! isset($byNumber[$key]) || (blank($byNumber[$key]->tgl_faktur) && filled($invoice->tgl_faktur))) {
                    $byNumber[$key] = $invoice;
                }
            }

            $url = trim((string) $invoice->tax_invoice_url);
            if ($url !== '' && $url !== '-') {
                $urlKey = "{$invoice->area}|{$invoice->brand}|{$url}";
                if (! isset($byUrl[$urlKey])
                    || (blank($byUrl[$urlKey]->tgl_faktur) && filled($invoice->tgl_faktur))
                    || (blank($byUrl[$urlKey]->no_faktur) && filled($invoice->no_faktur))
                ) {
                    $byUrl[$urlKey] = $invoice;
                }
            }
        }

        foreach ($rows as $row) {
            $rowNoFaktur = trim((string) $row->no_faktur_pajak);
            $rowUrl = trim((string) $row->cek_fp);

            $invoice = ($rowNoFaktur !== '' && $rowNoFaktur !== '-')
                ? ($byNumber["{$row->area}|{$row->brand}|{$rowNoFaktur}"] ?? null)
                : null;

            if ($invoice === null && $rowUrl !== '' && $rowUrl !== '-') {
                $invoice = $byUrl["{$row->area}|{$row->brand}|{$rowUrl}"] ?? null;
            }

            if ($invoice && $this->reconciliationService->isPkp($row, $invoice)) {
                if (($rowNoFaktur === '' || $rowNoFaktur === '-') && filled($invoice->no_faktur) && trim((string) $invoice->no_faktur) !== '-') {
                    $row->no_faktur_pajak = trim((string) $invoice->no_faktur);
                }
                $row->tgl_fp = filled($invoice->tgl_faktur) ? $invoice->tgl_faktur : null;
            } else {
                $row->tgl_fp = null;
            }
        }
    }

    /**
     * Receive incoming webhook payload from Google Apps Script (manual edit / batch).
     */
    public function webhook(Request $request): JsonResponse
    {
        try {
            $payload = $request->all();
            if (empty($payload)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Payload webhook kosong.',
                ], 400);
            }

            $result = $this->syncService->saveWebhookPayload($payload);

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'saved_count' => $result['saved_count'],
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memproses webhook Data Program: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reconcile Data Program records with Form Program submissions.
     * Matches dealer, program name, financial amounts, transfers Google Drive links, and populates status and keterangan.
     */
    public function reconcile(Request $request): JsonResponse
    {
        try {
            $options = [
                'limit' => max(0, (int) $request->input('limit', 100)),
                'year' => (string) $request->input('year', '2026'),
                'force' => (bool) $request->input('force', false),
                'only_unreconciled' => (bool) $request->input('only_unreconciled', true),
                'push_to_sheet' => (bool) $request->input('push_to_sheet', true),
                'search' => $request->input('search'),
                'program' => $request->input('program'),
            ];

            $result = $this->reconciliationService->reconcileBatch($options);

            $message = sprintf(
                'Rekonsiliasi selesai: %d dari %d data berhasil dicocokkan (%d BISA DI POTONG, %d BELUM BISA POTONG, %d link Drive dipindahkan).',
                $result['matched_count'],
                $result['total_evaluated'],
                $result['bisa_potong_count'],
                $result['belum_bisa_potong_count'],
                $result['drive_transferred_count']
            );

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => $result,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal melakukan rekonsiliasi data: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reconcile / test match a single DataProgram record with Form Program submissions.
     */
    public function reconcileRow(Request $request, int $id): JsonResponse
    {
        try {
            $dp = DataProgram::findOrFail($id);
            $force = $request->boolean('force', false);
            $pushToSheet = $request->boolean('push_to_sheet', true);

            $result = $this->reconciliationService->reconcileSingle($dp, null, $force, null, 'manual_row');

            $matchedSubmission = null;
            if ($result['submission_id']) {
                $matchedSubmission = ProgramSubmission::find($result['submission_id']);
            }

            $sheetPushResult = null;
            if ($result['success'] && $pushToSheet) {
                try {
                    $rowIndex = (int) str_replace('row_', '', (string) $dp->row_hash);
                    $sheetPushResult = $this->syncService->pushUpdatesToSpreadsheet([[
                        'row_index' => $rowIndex > 0 ? $rowIndex : null,
                        'kode_bt' => $dp->kode_bt,
                        'dealer_name' => $dp->dealer_name,
                        'program' => $dp->program,
                        'program_name' => $dp->program_name,
                        'periode' => $dp->periode,
                        'status_potong_purchase' => $dp->status_potong_purchase,
                        'status_potong_ar' => $dp->status_potong_ar,
                        'tgl_potong_tf' => $dp->tgl_potong_tf,
                        'cek_dokumen' => $dp->cek_dokumen,
                        'keterangan' => $dp->keterangan,
                        'cn' => $dp->cn,
                        'agrement' => $dp->agrement,
                        'cek_fp' => $dp->cek_fp,
                        'no_faktur_pajak' => $dp->no_faktur_pajak,
                        'ket_faktur_pajak' => $dp->ket_faktur_pajak,
                        'noted' => $dp->noted,
                    ]], null, $dp->areaEnum(), $dp->brand);
                } catch (\Throwable $e) {
                    Log::warning("Push single row reconcile to spreadsheet failed: {$e->getMessage()}");
                }
            }

            $isPkp = $this->reconciliationService->isPkp($dp, $matchedSubmission);

            $criteriaMatch = [
                'region' => $matchedSubmission ? $this->reconciliationService->isRegionMatch($matchedSubmission->region, $dp->region, $dp->big_region) : false,
                'kode_bt' => $matchedSubmission ? $this->reconciliationService->isBtMatch($matchedSubmission->id_real, $dp->kode_bt, $dp->id_gs) : null,
                'dealer' => $matchedSubmission ? ($this->reconciliationService->normalizeDealerName($matchedSubmission->dealer_name) === $this->reconciliationService->normalizeDealerName($dp->dealer_name)) : false,
                'program' => $matchedSubmission ? $this->reconciliationService->isProgramMatch($matchedSubmission->program_name, $dp->program_name, $dp->periode, $dp->program) : false,
                'financial' => $result['is_financial_match'],
                'faktur_financial' => $result['is_faktur_match'] ?? true,
            ];

            if ($result['success']) {
                $message = sprintf(
                    'Berhasil dicocokkan dengan Test Program #%d. Status: %s, Cek Dokumen: %s.',
                    $result['submission_id'],
                    $result['status'],
                    $result['cek_dokumen']
                );
            } else {
                $message = 'Belum ditemukan data Test Program yang cocok (Region, Kode BT, Nama Dealer, Program, atau Finansial tidak sesuai).';
            }

            return response()->json([
                'success' => true,
                'matched' => $result['success'],
                'message' => $message,
                'data' => $dp->fresh(),
                'details' => [
                    'submission_id' => $result['submission_id'],
                    'submission' => $matchedSubmission,
                    'status_potong_purchase' => $result['status'],
                    'cek_dokumen' => $result['cek_dokumen'],
                    'keterangan' => $result['keterangan'],
                    'is_pkp' => $isPkp,
                    'requires_agreement' => $result['requires_agreement'] ?? Brand::requiresAgreement($dp->brand, (int) $dp->company_id),
                    'wajib_pajak' => $dp->wajib_pajak,
                    'drive_transferred' => $result['drive_transferred'],
                    'selisih' => $result['selisih'],
                    'is_financial_match' => $result['is_financial_match'],
                    'is_faktur_match' => $result['is_faktur_match'] ?? true,
                    'faktur_comparison' => $result['faktur_comparison'] ?? null,
                    'criteria_match' => $criteriaMatch,
                    'sheet_push' => $sheetPushResult,
                ],
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'matched' => false,
                'message' => 'Gagal melakukan tes kecocokan data: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get statistics regarding reconciliation readiness.
     */
    public function reconcileStats(): JsonResponse
    {
        $totalDataProgram = DataProgram::count();
        $unreconciledDataProgram = DataProgram::where(function ($q) {
            $q->whereNull('status_potong_purchase')
                ->orWhere('status_potong_purchase', '')
                ->orWhere('status_potong_purchase', '-')
                ->orWhereNull('cn')
                ->orWhere('cn', '')
                ->orWhere('cn', '-');
        })->count();

        $totalSubmissions = ProgramSubmission::count();
        $analyzedSubmissions = ProgramSubmission::whereNotNull('dpp')->where('dpp', '>', 0)->count();

        return response()->json([
            'total_data_program' => $totalDataProgram,
            'unreconciled_data_program' => $unreconciledDataProgram,
            'reconciled_data_program' => max(0, $totalDataProgram - $unreconciledDataProgram),
            'total_submissions' => $totalSubmissions,
            'analyzed_submissions' => $analyzedSubmissions,
        ]);
    }

    /**
     * Get paginated reconciliation logs with filtering by status, search, and date.
     */
    public function reconciliationLogs(Request $request): JsonResponse
    {
        $query = ProgramReconciliationLog::query()->with([
            'dataProgram:id,kode_bt,dealer_name,program_name,periode,region,net_pay,dpp,status_potong_purchase,cek_dokumen,cn,agrement,cek_fp,no_faktur_pajak,keterangan,wajib_pajak',
            'programSubmission:id,id_real,dealer_name,program_name,region,sales_name,net_pay,dpp,credit_note_url,agreement_url,tax_invoice_url,submission_timestamp,doc_validation,note_pph,no_faktur',
        ]);

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('dealer_name', 'like', "%{$search}%")
                    ->orWhere('kode_bt', 'like', "%{$search}%")
                    ->orWhere('program_name', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'ALL') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('triggered_by')) {
            $query->where('triggered_by', $request->input('triggered_by'));
        }

        if ($request->filled('date')) {
            $query->whereDate('created_at', $request->input('date'));
        }

        if ($request->filled('data_program_id')) {
            $query->where('data_program_id', $request->input('data_program_id'));
        }

        if ($request->filled('program_submission_id')) {
            $query->where('program_submission_id', $request->input('program_submission_id'));
        }

        if ($request->filled('batch_id')) {
            $query->where('batch_id', $request->input('batch_id'));
        }

        if ($request->filled('tab')) {
            $tab = $request->input('tab');
            if ($tab === 'matched') {
                $query->where('status', ProgramReconciliationLog::STATUS_MATCHED);
            } elseif ($tab === 'failed') {
                $query->where('status', '!=', ProgramReconciliationLog::STATUS_MATCHED);
            }
        }

        $perPage = min(100, max(10, (int) $request->input('per_page', 25)));
        $logs = $query->orderByDesc('id')->paginate($perPage);

        // Stats summary
        $statsQuery = ProgramReconciliationLog::query();
        if ($request->filled('date')) {
            $statsQuery->whereDate('created_at', $request->input('date'));
        }
        $stats = [
            'total' => (clone $statsQuery)->count(),
            'matched' => (clone $statsQuery)->where('status', ProgramReconciliationLog::STATUS_MATCHED)->count(),
            'failed' => (clone $statsQuery)->where('status', '!=', ProgramReconciliationLog::STATUS_MATCHED)->count(),
            'doc_incomplete' => (clone $statsQuery)->where('status', ProgramReconciliationLog::STATUS_DOC_INCOMPLETE)->count(),
            'nominal_mismatch' => (clone $statsQuery)->where('status', ProgramReconciliationLog::STATUS_NOMINAL_MISMATCH)->count(),
            'no_match' => (clone $statsQuery)->where('status', ProgramReconciliationLog::STATUS_NO_MATCH)->count(),
            'error' => (clone $statsQuery)->where('status', ProgramReconciliationLog::STATUS_ERROR)->count(),
        ];

        return response()->json([
            'success' => true,
            'data' => $logs->items(),
            'pagination' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
            'stats' => $stats,
        ]);
    }

    /**
     * Update a DataProgram record and optionally push updates to Google Spreadsheet.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $dp = DataProgram::findOrFail($id);

        $validated = $request->validate([...$this->editableRules(), 'push_to_sheet' => 'nullable|boolean']);

        $pushToSheet = $validated['push_to_sheet'] ?? true;
        unset($validated['push_to_sheet']);

        $dp->fill($this->withAging($dp, $validated));
        // No PO/SJ yang baru diisi di modal: Tgl Input = hari ini, kecuali tanggalnya diisi sendiri
        $dp->stampInputDate();
        $dp->save();

        $actor = $request->user()?->name ?: ($request->user()?->email ?: 'AR');
        $transition = $this->handleArSettlementTransition($dp, $actor);

        $sheetPushResult = null;
        if ($pushToSheet) {
            try {
                $sheetPushResult = $this->syncService->pushUpdatesToSpreadsheet([$this->syncService->spreadsheetRow($dp)], null, $dp->areaEnum(), $dp->brand);
            } catch (\Throwable $e) {
                Log::warning("Push single row update to spreadsheet failed: {$e->getMessage()}");
            }
        }

        $message = 'Data Program berhasil diperbarui.';
        if ($transition['settled']) {
            $message = $transition['message'];
        }
        if ($sheetPushResult && ($sheetPushResult['success'] ?? false)) {
            $message .= ' Perubahan juga telah dikirim ke Google Spreadsheet.';
        }

        $fresh = $dp->fresh();
        if ($fresh && $this->isMsi()) {
            $this->enrichMsiRows(collect([$fresh]));
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $fresh,
            'sheet_push' => $sheetPushResult,
        ]);
    }

    /**
     * Set No PO, No PO/SJ, No Transaksi or No SJ on several rows at once (cell edits and drag-to-fill in the Data Program table),
     * then send those rows to the area's Google Spreadsheet in a single request.
     */
    public function bulkUpdate(Request $request): JsonResponse
    {
        $rules = $this->editableRules();
        $field = $request->input('field');
        $gridFields = self::GRID_FIELDS;
        if (in_array($field, self::MSI_GRID_FIELDS, true) && $this->isMsi()) {
            $gridFields[] = $field;
            $rules[$field] = 'nullable|string|max:255';
        }

        $validated = $request->validate([
            'field' => ['required', 'string', Rule::in($gridFields)],
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.id' => ['required', 'integer'],
            'rows.*.value' => is_string($field) ? ($rules[$field] ?? 'nullable') : 'nullable',
        ]);

        $dataPrograms = DataProgram::whereIn('id', array_column($validated['rows'], 'id'))->get()->keyBy('id');

        foreach ($validated['rows'] as $row) {
            $dp = $dataPrograms->get($row['id']);
            if (! $dp) {
                continue;
            }

            $dp->fill([$validated['field'] => $row['value'] ?? null]);

            // Tgl Input = hari No PO/SJ diisi (sama seperti import No PO/SJ)
            if ($validated['field'] === 'no_po_sj') {
                $dp->stampInputDate(whenMissing: true);
            }

            if ($validated['field'] === 'msi_remark_ii' && $this->isMsi()) {
                $this->applyMsiTaxRecalculation($dp, $row['value'] ?? null);
            }

            if ($validated['field'] === 'msi_tanggal_program' && $this->isMsi()) {
                $days = $dp->pendingDays();
                if ($days !== null) {
                    $dp->lama_pending = (string) $days;
                }
            }

            $dp->save();
        }

        if ($this->isMsi()) {
            $this->enrichMsiRows($dataPrograms->values());
        }

        $sheetPushResults = [];
        $rowsForSpreadsheet = in_array($field, self::MSI_GRID_FIELDS, true) ? collect() : $dataPrograms;
        foreach ($rowsForSpreadsheet->groupBy(fn (DataProgram $dp) => $dp->brand.'|'.$dp->areaEnum()->value) as $areaRows) {
            try {
                $sheetPushResults[] = $this->syncService->pushUpdatesToSpreadsheet(
                    $areaRows->map(fn (DataProgram $dp) => $this->syncService->spreadsheetRow($dp))->values()->all(),
                    null,
                    $areaRows->first()->areaEnum(),
                    $areaRows->first()->brand
                );
            } catch (\Throwable $e) {
                Log::warning("Push bulk update to spreadsheet failed: {$e->getMessage()}");
            }
        }

        return response()->json([
            'success' => true,
            'message' => "{$dataPrograms->count()} baris Data Program diperbarui.",
            'data' => $dataPrograms->values(),
            'sheet_push' => $sheetPushResults,
        ]);
    }

    /**
     * If the row is being settled by AR (payment number filled or status set to cut/done)
     * and was not previously settled, synchronize statuses, log the CUT event, and notify the tax team.
     *
     * @return array{settled: bool, tax_notified: bool, message: ?string}
     */
    protected function handleArSettlementTransition(DataProgram $dp, ?string $actor = null): array
    {
        $hasPayment = filled($dp->no_pembayaran);
        $purchaseStatus = strtoupper(trim((string) $dp->status_potong_purchase));
        $arStatus = strtoupper(trim((string) $dp->status_potong_ar));

        $wantsCut = $hasPayment
            || in_array($purchaseStatus, ['SUDAH POTONG', DataProgram::DONE_TRANSFER], true)
            || in_array($arStatus, ['DONE', 'SUDAH POTONG', DataProgram::DONE_TRANSFER], true);

        if (! $wantsCut) {
            return ['settled' => false, 'tax_notified' => false, 'message' => null];
        }

        // Set standardized settled status and date
        if ($dp->isTransfer()) {
            $dp->status_potong_purchase = DataProgram::DONE_TRANSFER;
            $dp->status_potong_ar = DataProgram::DONE_TRANSFER;
        } else {
            $dp->status_potong_purchase = 'SUDAH POTONG';
            $dp->status_potong_ar = 'DONE';
            if ($dp->usesMsiFlow() && filled($dp->no_pembayaran) && blank($dp->msi_no_referensi_cn)) {
                $dp->msi_no_referensi_cn = trim((string) $dp->no_pembayaran);
            }
        }

        if (blank($dp->tgl_potong_tf)) {
            $dp->tgl_potong_tf = date('n/j/Y');
        }

        $dp->save();

        // Record approval log if not already recorded for this stage
        $event = $dp->isTransfer() ? ProgramApprovalLog::TRANSFERRED : ProgramApprovalLog::CUT;
        $alreadyLogged = $dp->approvalLogs()->where('event', $event)->exists();

        if (! $alreadyLogged) {
            ProgramApprovalLog::record(
                $dp,
                $event,
                actor: $actor ?: 'AR',
                note: $dp->no_pembayaran ? "No. Pembayaran: {$dp->no_pembayaran}" : null
            );
        }

        // Estafet otomatis: jika sudah dicek Tim Pajak, kirim hasil ke Tim AP; jika belum (baris lama), ke Tim Pajak dulu
        $isMsi = $dp->usesMsiFlow();
        $alreadyTaxChecked = $dp->tax_checked_at !== null || ! in_array(trim((string) $dp->cek_pajak_tarif), ['', '-'], true);
        $taxNotified = false;
        $apNotified = false;

        if ($alreadyTaxChecked) {
            if (! $isMsi || ! $dp->approvalLogs()->where('event', ProgramApprovalLog::AP_NOTIFIED)->where('success', true)->exists()) {
                try {
                    $result = $this->waService->sendDataProgramApNotification($dp);
                    $apNotified = (bool) ($result['success'] ?? false);
                    $apMessage = $result['message'] ?? null;

                    if (! $apNotified) {
                        Log::warning("Gagal kirim WA hasil cek pajak ke AP untuk DataProgram ID {$dp->id}: {$apMessage}");
                    }

                    ProgramApprovalLog::record(
                        $dp,
                        ProgramApprovalLog::AP_NOTIFIED,
                        $apNotified,
                        actor: ProgramApprovalLog::AUTOMATIC,
                        recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::AP),
                        note: $apMessage
                    );
                } catch (\Throwable $e) {
                    Log::warning("Error kirim WA ke Tim AP untuk DataProgram ID {$dp->id}: {$e->getMessage()}");
                }
            }
        } elseif ($dp->tax_notified_at === null) {
            try {
                $result = $this->waService->sendDataProgramTaxCheckNotification($dp);
                $taxNotified = (bool) ($result['success'] ?? false);
                $taxMessage = $result['message'] ?? null;

                if ($taxNotified) {
                    $dp->forceFill(['tax_notified_at' => now()])->save();
                } else {
                    Log::warning("Gagal kirim WA cek pajak otomatis untuk DataProgram ID {$dp->id}: {$taxMessage}");
                }

                ProgramApprovalLog::record(
                    $dp,
                    ProgramApprovalLog::TAX_NOTIFIED,
                    $taxNotified,
                    actor: ProgramApprovalLog::AUTOMATIC,
                    recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::TAX),
                    note: $taxMessage
                );
            } catch (\Throwable $e) {
                Log::warning("Error kirim WA cek pajak untuk DataProgram ID {$dp->id}: {$e->getMessage()}");
            }
        }

        // Khusus MSI: setelah AR selesai potong, kirim info sudah potong ke Telemarketing
        $tmCutNotified = false;
        if ($isMsi && ! $dp->isTransfer() && ! $dp->approvalLogs()->where('event', ProgramApprovalLog::TELEMARKETING_CUT_NOTIFIED)->where('success', true)->exists()) {
            try {
                $tmResult = $this->waService->sendDataProgramCutInfoToTelemarketing($dp);
                $tmCutNotified = (bool) ($tmResult['success'] ?? false);
                if (! $tmCutNotified) {
                    Log::warning("Gagal kirim WA info potong ke Telemarketing untuk DataProgram ID {$dp->id}: ".($tmResult['message'] ?? ''));
                }
                ProgramApprovalLog::record(
                    $dp,
                    ProgramApprovalLog::TELEMARKETING_CUT_NOTIFIED,
                    $tmCutNotified,
                    actor: ProgramApprovalLog::AUTOMATIC,
                    recipient: ProgramApprovalLog::telemarketingRecipient($dp),
                    note: $tmResult['message'] ?? null
                );
            } catch (\Throwable $e) {
                Log::warning("Error kirim WA info potong ke Telemarketing untuk DataProgram ID {$dp->id}: {$e->getMessage()}");
            }
        }

        $message = match (true) {
            $apNotified => 'Klaim diselesaikan (Sudah Potong) & hasil cek pajak terkirim ke Tim AP.',
            $taxNotified => 'Klaim diselesaikan (Sudah Potong) & notifikasi WA cek pajak terkirim ke Tim Pajak.',
            $tmCutNotified => 'Klaim diselesaikan (Sudah Potong) & info WA terkirim ke Telemarketing.',
            default => 'Klaim diselesaikan (Sudah Potong).',
        };

        return [
            'settled' => true,
            'tax_notified' => $taxNotified,
            'ap_notified' => $apNotified,
            'message' => $message,
        ];
    }

    /**
     * When an MSI Remark II cell is set to one of the MSI tax categories (PKP, NON PKP, PKP PRIBADI, NON PKP BADAN,
     * PKP PP.55, BONUS, REFUND), synchronize tax status and recalculate DPP, DPP Lain, PPN, PPh, and Net Pay from Rebate Program.
     */
    private function applyMsiTaxRecalculation(DataProgram $dp, ?string $remarkValue): void
    {
        $normalized = strtoupper(trim((string) $remarkValue));
        if (! DataProgram::isMsiTaxRemark($normalized)) {
            return;
        }

        $spec = DataProgram::resolveMsiTaxSpec($normalized);
        if (! $spec) {
            return;
        }

        $calc = app(InvoiceCalculator::class)->calculateFromValues(
            (float) $dp->incentive,
            $spec['pph_type'],
            $spec['npwp_type']
        );

        $dp->wajib_pajak = $spec['npwp_type'];
        $dp->trf_pph = $spec['pph_type'];
        $dp->dpp = $spec['has_dpp'] ? $calc['dpp'] : 0.0;
        $dp->dpp_lain = $calc['dpp_lain'];
        $dp->ppn = $calc['ppn'];
        $dp->nilai_pph = $calc['pph'];
        $dp->net_pay = $calc['netpay'];
    }

    /**
     * Excel template for Import No PO/SJ with the columns the import reads, listing the area's Data Program rows that
     * have no No PO/SJ yet (Kode BT, dealer and program exactly as in Data Program), so only the numbers and dates are
     * left to fill.
     */
    public function importPoTemplate(SpreadsheetExport $export, AreaContext $areaContext): StreamedResponse
    {
        $area = $areaContext->resolve();

        $rows = DataProgram::query()
            ->where(fn ($query) => $query->whereNull('no_po_sj')->orWhere('no_po_sj', '')->orWhere('no_po_sj', '-'))
            ->orderBy('dealer_name')
            ->orderBy('program_name')
            ->lazy()
            ->map(fn (DataProgram $dp) => [$dp->kode_bt, $dp->dealer_name, $dp->program_name]);

        return $export->download(
            'template_import_no_po_sj_'.$area->value.'.xlsx',
            'Import No PO SJ',
            ['Kode BT', 'Nama Dealer', 'Nama Program', 'No PO/SJ', 'No. Trs', 'Tanggal Input'],
            $rows
        );
    }

    /**
     * Fill No PO/SJ and No Transaksi from an Excel file (Kode BT, Nama Program, No PO/SJ, No. Trs), matched by
     * Kode BT + Nama Program, then send the changed rows to Google Spreadsheet.
     */
    public function importPo(Request $request, DataProgramPoImportService $importService): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:51200'],
        ], [
            'file.required' => 'Pilih file Excel terlebih dahulu.',
            'file.extensions' => 'File harus berformat .xlsx, .xls, atau .csv.',
            'file.max' => 'Ukuran file maksimal 50 MB.',
        ]);

        try {
            $result = $importService->import($request->file('file')->getRealPath());
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (SpreadsheetException) {
            return response()->json(['success' => false, 'message' => 'File Excel tidak bisa dibaca.'], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "{$result['updated']} baris Data Program diperbarui.",
            'data' => $result,
        ]);
    }

    /**
     * Validation rules of the Data Program columns that can be edited from the web.
     *
     * @return array<string, string>
     */
    private function editableRules(): array
    {
        return [
            // Identitas Dealer & Program
            'dealer_name' => 'nullable|string|max:255',
            'program' => 'nullable|string|max:255',
            'kode_bt' => 'nullable|string|max:100',
            'program_name' => 'nullable|string|max:255',
            'periode' => 'nullable|string|max:100',
            'region' => 'nullable|string|max:100',
            'big_region' => 'nullable|string|max:100',
            'id_gs' => 'nullable|string|max:100',
            'kode_supplier' => 'nullable|string|max:100',
            'status_dl' => 'nullable|string|max:100',
            'sales_person' => 'nullable|string|max:100',
            'telemarketing' => 'nullable|string|max:100',
            'telemarketing_phone' => 'nullable|string|max:50',
            'wajib_pajak' => 'nullable|string|max:100',
            'trf_pph' => 'nullable|string|max:100',

            // Finansial & Pajak
            'incentive' => 'nullable|numeric',
            'dpp' => 'nullable|numeric',
            'dpp_lain' => 'nullable|numeric',
            'ppn' => 'nullable|numeric',
            'nilai_pph' => 'nullable|numeric',
            'net_pay' => 'nullable|numeric',
            'cek_pajak_tarif' => 'nullable|string|max:100',
            'selisih' => 'nullable|numeric',
            'note_pph' => 'nullable|string|max:255',
            'cek_ppn' => 'nullable|string|max:100',
            'selisih_ppn' => 'nullable|numeric',
            'note_ppn' => 'nullable|string|max:255',
            'no_faktur_pajak' => 'nullable|string|max:100',
            'ket_faktur_pajak' => 'nullable|string|max:255',
            'npwp' => 'nullable|string|max:100',
            'nama_npwp' => 'nullable|string|max:255',

            // Administrasi & Transaksi
            'no_po' => 'nullable|string|max:100',
            'no_po_sj' => 'nullable|string|max:100',
            'no_transaksi' => 'nullable|string|max:100',
            'tgl_input' => 'nullable|string|max:50',
            'tgl_share_cn' => 'nullable|string|max:50',
            'lama_pending' => 'nullable|string|max:50',
            'tgl_potong_tf' => 'nullable|string|max:50',
            'no_uid' => 'nullable|string|max:100',
            'no_pembayaran' => 'nullable|string|max:100',
            'tgl_input_bank_pph' => 'nullable|string|max:50',
            'tf_status' => 'nullable|string|max:100',
            'tgl_proses' => 'nullable|string|max:50',
            'tgl_sj' => 'nullable|string|max:50',
            'no_sj' => 'nullable|string|max:100',
            'info_bank' => 'nullable|string|max:255',
            'pending_potongan' => 'nullable|string|max:255',

            // Status & Verifikasi
            'keterangan' => 'nullable|string|max:255',
            'cek_dokumen' => 'nullable|string|max:255',
            'status_potong_purchase' => 'nullable|string|max:100',
            'status_potong_ar' => 'nullable|string|max:100',

            // Dokumen & Catatan
            'program_2' => 'nullable|string',
            'cn' => 'nullable|string',
            'agrement' => 'nullable|string',
            // Berisi link dokumen seperti CN & Agreement; link faktur dari Form Program bisa lebih dari 100 karakter
            'cek_fp' => 'nullable|string',
            'cek_evidance' => 'nullable|string',
            'noted' => 'nullable|string',
            'norek' => 'nullable|string|max:100',
            'namrek' => 'nullable|string|max:255',
            'bank' => 'nullable|string|max:100',
        ];
    }

    /**
     * Recalculate Lama Pending and the aging Keterangan when Tgl Share CN is filled in (pending counts from the day the
     * CN was shared). A Keterangan written by hand (not an aging text) is kept.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function withAging(DataProgram $dp, array $attributes): array
    {
        $isMsi = $dp->usesMsiFlow();
        $msiDate = $isMsi ? ($attributes['msi_tanggal_program'] ?? $dp->msi_tanggal_program) : null;
        $sourceDate = filled($msiDate) ? $msiDate : ($attributes['tgl_share_cn'] ?? $dp->tgl_share_cn);

        $days = DataProgram::daysSince($sourceDate, monthFirst: $isMsi && filled($msiDate));
        if ($days === null) {
            return $attributes;
        }

        $attributes['lama_pending'] = (string) $days;

        $keterangan = array_key_exists('keterangan', $attributes) ? $attributes['keterangan'] : $dp->keterangan;
        if (empty($keterangan) || in_array($keterangan, ['LEBIH DARI 30 HARI', 'KURANG DARI 30 HARI'], true)) {
            $attributes['keterangan'] = DataProgram::agingKeterangan($days);
        }

        return $attributes;
    }

    /**
     * Send WhatsApp notification to Telemarketing for DataProgram claim offer.
     */
    public function sendWaToTelemarketing(Request $request, int $id): JsonResponse
    {
        $dp = DataProgram::findOrFail($id);
        $phone = $request->input('phone') ?: $dp->telemarketing_phone;
        $telemarketingName = $request->input('telemarketing_name');

        if (! empty($telemarketingName)) {
            $dp->update(['telemarketing' => $telemarketingName]);
        }

        $result = $this->waService->sendDataProgramClaimNotificationToTelemarketing($dp, $phone);
        ProgramApprovalLog::record($dp, ProgramApprovalLog::TELEMARKETING_NOTIFIED, $result['success'],
            actor: $request->user()?->email, recipient: trim(($dp->telemarketing ?: '').' '.($phone ?: '')) ?: null, note: $result['message']);

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        // Sudah dikirim manual: cron auto-match tidak mengirim ulang
        $dp->forceFill(['telemarketing_notified_at' => now()])->save();

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'provider_id' => $result['provider_id'] ?? null,
            'telemarketing_notified_at' => $dp->telemarketing_notified_at,
        ]);
    }

    /**
     * Send WhatsApp notification to AR for DataProgram claim.
     */
    public function sendWaToAr(Request $request, int $id): JsonResponse
    {
        $dp = DataProgram::findOrFail($id);
        $phone = $request->input('phone');

        $result = $this->waService->sendDataProgramClaimNotificationToAr($dp, $phone);
        ProgramApprovalLog::record($dp, ProgramApprovalLog::AR_NOTIFIED, $result['success'],
            actor: $request->user()?->email, recipient: ProgramApprovalLog::arRecipient($dp, $phone), note: $result['message']);

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'provider_id' => $result['provider_id'] ?? null,
        ]);
    }

    /**
     * Ask the SCM team (again) to transfer a claim the dealer takes by bank transfer, e.g. when the automatic WhatsApp
     * failed.
     */
    public function sendWaToScmTransfer(Request $request, int $id, ProgramApprovalFlow $flow): JsonResponse
    {
        $dp = DataProgram::findOrFail($id);
        $phone = $request->input('phone');

        if ($flow->stage($dp) !== 'awaiting_transfer') {
            return response()->json([
                'success' => false,
                'message' => 'Baris ini tidak sedang menunggu transfer Tim SCM.',
            ], 422);
        }

        if (blank($dp->bank) || blank($dp->norek) || blank($dp->namrek)) {
            return response()->json([
                'success' => false,
                'message' => 'Rekening dealer (bank, no. rekening, atas nama) belum diisi.',
            ], 422);
        }

        $result = $this->waService->sendDataProgramTransferRequestToScm($dp, $phone);
        ProgramApprovalLog::record($dp, ProgramApprovalLog::SCM_TRANSFER_NOTIFIED, $result['success'],
            actor: $request->user()?->email, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::SCM, $phone), note: $result['message']);

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'provider_id' => $result['provider_id'] ?? null,
        ], $result['success'] ? 200 : 422);
    }

    /**
     * Ask the tax team (again) to check the PPh of a row AR has cut, e.g. when the automatic WhatsApp failed or the row
     * was cut before the tax check existed.
     */
    public function sendWaToTax(Request $request, int $id, ProgramApprovalFlow $flow): JsonResponse
    {
        $dp = DataProgram::findOrFail($id);
        $phone = $request->input('phone');

        $stage = $flow->stage($dp);
        $isResubmittingRejected = $dp->usesMsiFlow() && $stage === 'tax_rejected';
        $readyForPreTax = $stage === 'waiting_tax' && strtoupper(trim((string) $dp->status_potong_purchase)) === 'BISA DI POTONG';

        if (! $readyForPreTax && ! $isResubmittingRejected && ! in_array($stage, ['cut', 'tax_checked'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Baris ini belum BISA DI POTONG atau belum berada di tahap cek Tim Pajak.',
            ], 422);
        }

        if ($isResubmittingRejected) {
            $dp->update([
                'status_potong_purchase' => 'BISA DI POTONG',
                'status_potong_ar' => null,
                'tax_checked_at' => null,
                'cek_pajak_tarif' => null,
                'selisih' => 0,
                'note_pph' => null,
                'ket_faktur_pajak' => null,
                'scm_notified_at' => null,
            ]);
        }

        $result = $this->waService->sendDataProgramTaxCheckNotification($dp, $phone);
        ProgramApprovalLog::record($dp, ProgramApprovalLog::TAX_NOTIFIED, $result['success'],
            actor: $request->user()?->email,
            recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::TAX, $phone),
            note: $isResubmittingRejected ? 'Pengajuan ulang ke Tim Pajak · '.($result['message'] ?? '') : $result['message']);

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        $dp->forceFill(['tax_notified_at' => now()])->save();

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'provider_id' => $result['provider_id'] ?? null,
        ]);
    }

    /**
     * Send (again) the SCM notification: pre-cut tax result info for MSI (after tax check), or post-cut info for CV TOP.
     */
    public function sendWaToScm(Request $request, int $id, ProgramApprovalFlow $flow): JsonResponse
    {
        $dp = DataProgram::findOrFail($id);
        $phone = $request->input('phone');
        $stage = $flow->stage($dp);
        $isMsiPreTaxScm = $dp->usesMsiFlow() && $dp->tax_checked_at !== null && ! $dp->isTransfer();

        if ($isMsiPreTaxScm) {
            if (! in_array($stage, ['approved', 'cut', 'tax_checked'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Baris ini belum dicek Tim Pajak, jadi belum ada info untuk Tim SCM.',
                ], 422);
            }

            $result = $this->waService->sendDataProgramScmNotification($dp, $phone);
            ProgramApprovalLog::record($dp, ProgramApprovalLog::SCM_NOTIFIED, $result['success'],
                actor: $request->user()?->email, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::SCM, $phone), note: $result['message']);
        } else {
            if (! in_array($stage, ['cut', 'tax_checked'], true) || $dp->isTransfer()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Baris ini belum dipotong AR, jadi belum perlu info potong ke Tim SCM.',
                ], 422);
            }

            $result = $this->waService->sendDataProgramCutInfoToScm($dp, $phone);
            ProgramApprovalLog::record($dp, ProgramApprovalLog::SCM_CUT_NOTIFIED, $result['success'],
                actor: $request->user()?->email, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::SCM, $phone), note: $result['message']);
        }

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'provider_id' => $result['provider_id'] ?? null,
        ]);
    }

    /**
     * Send (again) the cut info to the SCM Manager after AR cuts an MSI claim.
     */
    public function sendWaToManagerScm(Request $request, int $id, ProgramApprovalFlow $flow): JsonResponse
    {
        $dp = DataProgram::findOrFail($id);
        $phone = $request->input('phone');

        if (! in_array($flow->stage($dp), ['cut', 'tax_checked'], true) || ($dp->usesMsiFlow() && $dp->isTransfer())) {
            return response()->json([
                'success' => false,
                'message' => 'Baris ini belum dipotong AR atau ditransfer SCM, jadi belum perlu info ke Manager SCM.',
            ], 422);
        }

        $result = $this->waService->sendDataProgramCutInfoToManagerScm($dp, $phone);
        ProgramApprovalLog::record($dp, ProgramApprovalLog::SCM_MANAGER_CUT_NOTIFIED, $result['success'],
            actor: $request->user()?->email, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::SCM_MANAGER, $phone), note: $result['message']);

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'provider_id' => $result['provider_id'] ?? null,
        ]);
    }

    /**
     * Send (again) the cut/transfer info to Telemarketing after AR cuts or SCM transfers an MSI claim.
     */
    public function sendWaToTelemarketingCut(Request $request, int $id, ProgramApprovalFlow $flow): JsonResponse
    {
        $dp = DataProgram::findOrFail($id);
        $phone = $request->input('phone');

        if (! in_array($flow->stage($dp), ['cut', 'tax_checked'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Baris ini belum dipotong AR atau ditransfer SCM, jadi belum perlu info ke Telemarketing.',
            ], 422);
        }

        $result = $this->waService->sendDataProgramCutInfoToTelemarketing($dp, $phone);
        ProgramApprovalLog::record($dp, ProgramApprovalLog::TELEMARKETING_CUT_NOTIFIED, $result['success'],
            actor: $request->user()?->email, recipient: ProgramApprovalLog::telemarketingRecipient($dp, $phone), note: $result['message']);

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'provider_id' => $result['provider_id'] ?? null,
        ]);
    }

    /**
     * Send (again) the result of a row's tax check to the AP team, e.g. when the automatic WhatsApp failed.
     */
    public function sendWaToAp(Request $request, int $id, ProgramApprovalFlow $flow): JsonResponse
    {
        $dp = DataProgram::findOrFail($id);
        $phone = $request->input('phone');

        if ($flow->stage($dp) !== 'tax_checked') {
            return response()->json([
                'success' => false,
                'message' => 'Baris ini belum dicek Tim Pajak, jadi belum ada hasil untuk Tim AP.',
            ], 422);
        }

        $result = $this->waService->sendDataProgramApNotification($dp, $phone);
        ProgramApprovalLog::record($dp, ProgramApprovalLog::AP_NOTIFIED, $result['success'],
            actor: $request->user()?->email, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::AP, $phone), note: $result['message']);

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'provider_id' => $result['provider_id'] ?? null,
        ]);
    }
}
