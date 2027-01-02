<?php

namespace App\Http\Controllers;

use App\Area;
use App\Console\Commands\AutoAnalyzeProgramAiCommand;
use App\Models\Brand;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\MasterProgram;
use App\Models\ProgramApprovalLog;
use App\Models\ProgramSubmission;
use App\Models\Region;
use App\Services\AreaContext;
use App\Services\BrandContext;
use App\Services\CompanyCache as Cache;
use App\Services\CompanyContext;
use App\Services\DataProgramSyncService;
use App\Services\DocumentAnalysisService;
use App\Services\ProgramDocumentStorage;
use App\Services\ProgramReconciliationService;
use App\Services\ProgramSubmissionService;
use App\Services\WhatsAppService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProgramSubmissionController extends Controller
{
    public function __construct(
        protected ProgramSubmissionService $service,
        protected DocumentAnalysisService $aiService,
        protected WhatsAppService $waService,
        protected AreaContext $areaContext,
    ) {}

    /**
     * Cache key specific to the selected area, so each area's dropdowns & totals stay separate.
     */
    protected function areaCacheKey(string $key): string
    {
        return $this->areaContext->current()?->settingKey($key) ?? "{$key}_all";
    }

    /**
     * List program submissions with filtering & pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = ProgramSubmission::query();

        if ($search = trim((string) $request->input('search'))) {
            $matchedDcrIds = Brand::usesMsiStyle()
                ? Dealer::query()
                    ->where('kode_bt', 'like', "%{$search}%")
                    ->whereNotNull('id_realme')
                    ->where('id_realme', '!=', '')
                    ->pluck('id_realme')
                    ->unique()
                    ->values()
                    ->all()
                : [];

            $query->where(function ($q) use ($search, $matchedDcrIds) {
                $q->where('dealer_name', 'like', "%{$search}%")
                    ->orWhere('id_real', 'like', "%{$search}%")
                    ->when($matchedDcrIds !== [], fn ($sub) => $sub->orWhereIn('id_real', $matchedDcrIds))
                    ->orWhere('sales_name', 'like', "%{$search}%")
                    ->orWhere('program_name', 'like', "%{$search}%")
                    ->orWhere('no_po_sj', 'like', "%{$search}%")
                    ->orWhere('no_transaksi', 'like', "%{$search}%");
            });
        }

        if ($region = trim((string) $request->input('region'))) {
            $query->where('region', $region);
        }

        if ($program = trim((string) $request->input('program'))) {
            $query->where('program_name', $program);
        }

        if ($statusPurchase = trim((string) $request->input('status_purchase'))) {
            $query->where('status_potong_purchase', $statusPurchase);
        }

        if ($keterangan = trim((string) $request->input('keterangan'))) {
            $query->where('keterangan', $keterangan);
        }

        if ($source = trim((string) $request->input('source'))) {
            if ($source === 'web_form') {
                $query->where('raw_data->source', 'web_form');
            } elseif ($source === 'spreadsheet') {
                $query->where(function ($q) {
                    $q->whereNull('raw_data->source')
                        ->orWhere('raw_data->source', '!=', 'web_form');
                });
            }
        }

        $cols = [
            'id', 'submission_timestamp', 'region', 'id_real', 'dealer_name',
            'program_name', 'sales_name', 'whatsapp', 'email', 'credit_note_url', 'agreement_url',
            'tax_invoice_url', 'incentive', 'dpp', 'dpp_lain', 'ppn', 'nilai_pph',
            'net_pay', 'cek_pajak_tarif_pph', 'selisih', 'note_pph', 'no_faktur',
            'tgl_faktur', 'no_po_sj', 'no_transaksi', 'tgl_input',
            'tgl_share_cn', 'lama_pending', 'keterangan', 'cek_dokumen',
            'status_potong_purchase', 'status_potong_ar', 'tgl_potong_tf', 'doc_validation', 'is_manual_edit', 'raw_data', 'created_at', 'updated_at',
        ];

        $perPage = min((int) $request->input('per_page', 15), 100);
        $submissions = $query->select($cols)->orderByDesc('id')->paginate($perPage);
        $this->resolveMsiKodeCustForSubmissions($submissions->getCollection());

        // Cache regions dropdown as plain array
        $regions = Cache::remember($this->areaCacheKey('program_submissions_regions_list_v2'), 300, function () {
            return ProgramSubmission::whereNotNull('region')
                ->where('region', '!=', '')
                ->distinct()
                ->orderBy('region')
                ->pluck('region')
                ->filter(function ($r) {
                    $trimmed = trim((string) $r);

                    return $trimmed !== '' && $trimmed !== '\\' && $trimmed !== '-';
                })
                ->values()
                ->all();
        });

        // Cache programs dropdown as plain array; untuk halaman Hasil Input Form (web_form) ambil langsung agar program baru langsung muncul
        $programs = $source === 'web_form'
            ? ProgramSubmission::where('raw_data->source', 'web_form')
                ->whereNotNull('program_name')
                ->where('program_name', '!=', '')
                ->distinct()
                ->orderBy('program_name')
                ->pluck('program_name')
                ->filter(function ($p): bool {
                    $trimmed = trim((string) $p);

                    return $trimmed !== '' && $trimmed !== '.' && $trimmed !== '-';
                })
                ->values()
                ->all()
            : Cache::remember($this->areaCacheKey('program_submissions_programs_list_v2'), 300, function () {
                return ProgramSubmission::whereNotNull('program_name')
                    ->where('program_name', '!=', '')
                    ->distinct()
                    ->orderBy('program_name')
                    ->pluck('program_name')
                    ->filter(function ($p) {
                        $trimmed = trim((string) $p);

                        return $trimmed !== '' && $trimmed !== '.' && $trimmed !== '-';
                    })
                    ->values()
                    ->all();
            });

        if ($regions instanceof Collection) {
            $regions = $regions->values()->all();
        } elseif (! is_array($regions)) {
            $regions = [];
        }

        if (Brand::usesMsiStyle()) {
            $regions = Region::activeNamesFor()
                ->merge($regions)
                ->unique()
                ->sort()
                ->values()
                ->all();
        }

        if ($programs instanceof Collection) {
            $programs = $programs->values()->all();
        } elseif (! is_array($programs)) {
            $programs = [];
        }

        // Fast lookup for latest sync timestamp using indexed ID
        $lastSyncedAt = Cache::remember($this->areaCacheKey('program_submissions_latest_time'), 30, function () {
            return ProgramSubmission::orderByDesc('id')->value('updated_at')?->toIso8601String();
        });

        $totalSubmissions = Cache::remember($this->areaCacheKey('program_submissions_total_count'), 30, function () {
            return ProgramSubmission::count();
        });

        $webFormTotal = ProgramSubmission::where('raw_data->source', 'web_form')->count();

        return response()->json([
            'submissions' => $submissions,
            'regions' => $regions,
            'programs' => $programs,
            'status_purchase_options' => ProgramSubmission::STATUS_PURCHASE_OPTIONS,
            'keterangan_options' => ProgramSubmission::KETERANGAN_OPTIONS,
            'total_submissions' => $totalSubmissions,
            'web_form_total' => $webFormTotal,
            'configured_webapp_url' => $this->service->getWebAppUrl(),
            'last_synced_at' => $lastSyncedAt,
        ]);
    }

    /**
     * Export program submissions to an Excel (.xlsx) file.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = ProgramSubmission::query();

        if ($search = trim((string) $request->input('search'))) {
            $matchedDcrIds = Brand::usesMsiStyle()
                ? Dealer::query()
                    ->where('kode_bt', 'like', "%{$search}%")
                    ->whereNotNull('id_realme')
                    ->where('id_realme', '!=', '')
                    ->pluck('id_realme')
                    ->unique()
                    ->values()
                    ->all()
                : [];

            $query->where(function ($q) use ($search, $matchedDcrIds) {
                $q->where('dealer_name', 'like', "%{$search}%")
                    ->orWhere('id_real', 'like', "%{$search}%")
                    ->when($matchedDcrIds !== [], fn ($sub) => $sub->orWhereIn('id_real', $matchedDcrIds))
                    ->orWhere('sales_name', 'like', "%{$search}%")
                    ->orWhere('program_name', 'like', "%{$search}%")
                    ->orWhere('no_po_sj', 'like', "%{$search}%")
                    ->orWhere('no_transaksi', 'like', "%{$search}%");
            });
        }

        if ($region = trim((string) $request->input('region'))) {
            $query->where('region', $region);
        }

        if ($program = trim((string) $request->input('program'))) {
            $query->where('program_name', $program);
        }

        if ($statusPurchase = trim((string) $request->input('status_purchase'))) {
            $query->where('status_potong_purchase', $statusPurchase);
        }

        if ($keterangan = trim((string) $request->input('keterangan'))) {
            $query->where('keterangan', $keterangan);
        }

        $cols = [
            'id', 'submission_timestamp', 'region', 'id_real', 'dealer_name',
            'program_name', 'sales_name', 'whatsapp', 'email', 'credit_note_url', 'agreement_url',
            'tax_invoice_url', 'incentive', 'dpp', 'dpp_lain', 'ppn', 'nilai_pph',
            'net_pay', 'cek_pajak_tarif_pph', 'selisih', 'note_pph', 'no_faktur',
            'tgl_faktur', 'no_po_sj', 'no_transaksi', 'tgl_input',
            'tgl_share_cn', 'lama_pending', 'keterangan', 'cek_dokumen',
            'status_potong_purchase', 'status_potong_ar', 'tgl_potong_tf',
        ];

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Form Program');

        $isMsi = Brand::usesMsiStyle();
        $headers = [
            'No',
            'Waktu Submission',
            'Region',
            $isMsi ? 'Kode Cust' : 'ID Real',
            'Nama Dealer',
            'Nama Program',
            'Nama Sales',
            'No. WhatsApp',
            'Email',
            'Link CN',
            'Link Agreement',
            'Link Faktur Pajak',
            'Incentive',
            'DPP',
            'DPP Lain',
            'PPN',
            'Nilai PPh',
            'Net Pay',
            'Cek Pajak Tarif PPh',
            'Selisih',
            'Note PPh',
            'No Faktur',
            'Tgl Faktur',
            'No PO / SJ',
            'No Transaksi',
            'Tgl Input',
            'Tgl Share CN',
            'Lama Pending',
            'Keterangan',
            'Cek Dokumen',
            'Status Potong Purchase',
            'Status Potong AR',
            'Tgl Potong / TF',
        ];

        $sheet->fromArray([$headers], null, 'A1');

        $highestCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A1:{$highestCol}1")->getFont()->setBold(true)->setSize(10);
        $sheet->getStyle("A1:{$highestCol}1")->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFF3F4F6');
        $sheet->getStyle("A1:{$highestCol}1")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(26);

        $dataRows = [];
        $no = 1;
        $query->select($cols)->orderByDesc('id')->chunk(1000, function ($items) use (&$dataRows, &$no) {
            $this->resolveMsiKodeCustForSubmissions($items);
            foreach ($items as $item) {
                $dataRows[] = [
                    $no++,
                    $item->submission_timestamp ?? '',
                    $item->region ?? '',
                    $item->id_real ?? '',
                    $item->dealer_name ?? '',
                    $item->program_name ?? '',
                    $item->sales_name ?? '',
                    $item->whatsapp ?? ($item->effective_whatsapp ?? ''),
                    $item->email ?? '',
                    $item->credit_note_url ?? '',
                    $item->agreement_url ?? '',
                    $item->tax_invoice_url ?? '',
                    $item->incentive ?? '',
                    $item->dpp ?? '',
                    $item->dpp_lain ?? '',
                    $item->ppn ?? '',
                    $item->nilai_pph ?? '',
                    $item->net_pay ?? '',
                    $item->cek_pajak_tarif_pph ?? '',
                    $item->selisih ?? '',
                    $item->note_pph ?? '',
                    $item->no_faktur ?? '',
                    $item->tgl_faktur ?? '',
                    $item->no_po_sj ?? '',
                    $item->no_transaksi ?? '',
                    $item->tgl_input ?? '',
                    $item->tgl_share_cn ?? '',
                    $item->lama_pending ?? '',
                    $item->keterangan ?? '',
                    $item->cek_dokumen ?? '',
                    $item->status_potong_purchase ?? '',
                    $item->status_potong_ar ?? '',
                    $item->tgl_potong_tf ?? '',
                ];
            }
        });

        if (! empty($dataRows)) {
            $sheet->fromArray($dataRows, null, 'A2');
        }

        $highestColumnIndex = count($headers);
        for ($col = 1; $col <= $highestColumnIndex; $col++) {
            $colLetter = Coordinate::stringFromColumnIndex($col);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $sheet->freezePane('A2');

        $filename = 'form_program_'.date('Ymd_His').'.xlsx';
        $writer = new Xlsx($spreadsheet);

        return new StreamedResponse(
            function () use ($writer) {
                $writer->save('php://output');
            },
            200,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Cache-Control' => 'max-age=0',
            ]
        );
    }

    /**
     * Update manual tracking & status potong for a program submission.
     */
    public function update(Request $request, int|string $id): JsonResponse
    {
        if (! app(CompanyContext::class)->isLegacy() && ! $request->user()?->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Admin yang dapat mengubah data Form Program MSI.',
            ], 403);
        }

        $submission = ProgramSubmission::findOrFail($id);

        $validated = $request->validate([
            'region' => 'nullable|string|max:100',
            'dealer_name' => 'nullable|string|max:255',
            'id_real' => 'nullable|string|max:255',
            'program_name' => 'nullable|string|max:1000',
            'sales_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'credit_note_url' => 'nullable|string',
            'agreement_url' => 'nullable|string',
            'tax_invoice_url' => 'nullable|string',
            'no_po_sj' => 'nullable|string|max:255',
            'no_transaksi' => 'nullable|string|max:255',
            'tgl_input' => 'nullable|string|max:255',
            'tgl_share_cn' => 'nullable|string|max:255',
            'lama_pending' => 'nullable|string|max:255',
            'keterangan' => 'nullable|string',
            'cek_dokumen' => 'nullable|string',
            'status_potong_purchase' => 'nullable|string|max:255',
            'status_potong_ar' => 'nullable|string|max:255',
            'tgl_potong_tf' => 'nullable|string|max:255',
            'incentive' => 'nullable|numeric',
            'dpp' => 'nullable|numeric',
            'dpp_lain' => 'nullable|numeric',
            'ppn' => 'nullable|numeric',
            'nilai_pph' => 'nullable|numeric',
            'net_pay' => 'nullable|numeric',
            'cek_pajak_tarif_pph' => 'nullable|numeric',
            'selisih' => 'nullable|numeric',
            'note_pph' => 'nullable|string|max:100',
            'no_faktur' => 'nullable|string|max:100',
            'tgl_faktur' => 'nullable|string|max:50',
            'whatsapp' => 'nullable|string|max:50',
            'doc_validation' => 'nullable|array',
            'is_manual_edit' => 'nullable|boolean',
        ]);

        $manualFields = ['region', 'dealer_name', 'id_real', 'program_name', 'sales_name', 'whatsapp', 'email', 'credit_note_url', 'agreement_url', 'tax_invoice_url'];
        foreach ($manualFields as $field) {
            if ($request->has($field)) {
                $validated['is_manual_edit'] = true;
                break;
            }
        }

        if (isset($validated['nilai_pph']) && isset($validated['cek_pajak_tarif_pph']) && ! array_key_exists('selisih', $validated)) {
            $validated['selisih'] = round((float) $validated['nilai_pph'] - (float) $validated['cek_pajak_tarif_pph'], 2);
        }

        if (is_array($submission->raw_data)) {
            $rawData = $submission->raw_data;
            foreach (['region', 'dealer_name', 'program_name', 'sales_name', 'whatsapp'] as $syncField) {
                if (array_key_exists($syncField, $validated)) {
                    $rawData[$syncField] = $validated[$syncField];
                }
            }
            if (Brand::usesMsiStyle() && array_key_exists('id_real', $validated)) {
                $rawData['kode_bt'] = $validated['id_real'];
            }
            $validated['raw_data'] = $rawData;
        }

        $submission->update($validated);

        if ($request->has('region')) {
            Cache::forget($this->areaCacheKey('program_submissions_regions_list_v2'));
        }
        if ($request->has('program_name')) {
            Cache::forget($this->areaCacheKey('program_submissions_programs_list_v2'));
        }

        if (! empty($submission->id_real)) {
            $matchingDp = DataProgram::where('kode_bt', $submission->id_real)->first();
            if ($matchingDp) {
                $dpUpdates = [];
                if (isset($validated['status_potong_purchase'])) {
                    $dpUpdates['status_potong_purchase'] = $validated['status_potong_purchase'];
                }
                if (isset($validated['status_potong_ar'])) {
                    $dpUpdates['status_potong_ar'] = $validated['status_potong_ar'];
                    if ($validated['status_potong_ar'] === 'DONE' && empty($dpUpdates['status_potong_purchase'])) {
                        $dpUpdates['status_potong_purchase'] = 'SUDAH POTONG';
                    }
                }
                if (isset($validated['tgl_potong_tf'])) {
                    $dpUpdates['tgl_potong_tf'] = $validated['tgl_potong_tf'];
                }
                if (isset($validated['cek_dokumen'])) {
                    $dpUpdates['cek_dokumen'] = $validated['cek_dokumen'];
                }
                if (! empty($dpUpdates)) {
                    $matchingDp->update($dpUpdates);
                    try {
                        $rowIndex = (int) str_replace('row_', '', (string) $matchingDp->row_hash);
                        app(DataProgramSyncService::class)->pushUpdatesToSpreadsheet([[
                            'row_index' => $rowIndex > 0 ? $rowIndex : null,
                            'kode_bt' => $matchingDp->kode_bt,
                            'dealer_name' => $matchingDp->dealer_name,
                            'program' => $matchingDp->program,
                            'program_name' => $matchingDp->program_name,
                            'periode' => $matchingDp->periode,
                            'status_potong_purchase' => $matchingDp->status_potong_purchase,
                            'status_potong_ar' => $matchingDp->status_potong_ar,
                            'tgl_potong_tf' => $matchingDp->tgl_potong_tf,
                            'cek_dokumen' => $matchingDp->cek_dokumen,
                            'keterangan' => $matchingDp->keterangan,
                            'cn' => $matchingDp->cn,
                            'agrement' => $matchingDp->agrement,
                            'cek_fp' => $matchingDp->cek_fp,
                            'no_faktur_pajak' => $matchingDp->no_faktur_pajak,
                            'ket_faktur_pajak' => $matchingDp->ket_faktur_pajak,
                            'noted' => $matchingDp->noted,
                        ]], null, $matchingDp->areaEnum(), $matchingDp->brand);
                    } catch (\Throwable $e) {
                        Log::warning("Gagal push matching DP saat update submission: {$e->getMessage()}");
                    }
                }
            }
        }

        $this->resolveMsiKodeCustForSubmissions(collect([$submission]));

        return response()->json([
            'success' => true,
            'message' => 'Data pengajuan program berhasil diperbarui.',
            'submission' => $submission,
        ]);
    }

    /**
     * Swap swapped documents (e.g. Agr <-> Faktur).
     */
    public function swapDocs(Request $request, int|string $id): JsonResponse
    {
        $submission = ProgramSubmission::findOrFail($id);
        $type = $request->input('type', 'agr_faktur');

        $docValidation = $submission->doc_validation ?? [];

        if ($type === 'agr_faktur') {
            $temp = $submission->agreement_url;
            $submission->agreement_url = $submission->tax_invoice_url;
            $submission->tax_invoice_url = $temp;

            if (isset($docValidation['agr'])) {
                $docValidation['agr']['status'] = 'valid';
                $docValidation['agr']['message'] = 'Posisi file telah ditukar menjadi Agreement';
            }
            if (isset($docValidation['faktur'])) {
                $docValidation['faktur']['status'] = 'valid';
                $docValidation['faktur']['message'] = 'Posisi file telah ditukar menjadi Faktur Pajak';
            }
        } elseif ($type === 'cn_agr') {
            $temp = $submission->credit_note_url;
            $submission->credit_note_url = $submission->agreement_url;
            $submission->agreement_url = $temp;

            if (isset($docValidation['cn'])) {
                $docValidation['cn']['status'] = 'valid';
                $docValidation['cn']['message'] = 'Posisi file telah ditukar menjadi Credit Note';
            }
            if (isset($docValidation['agr'])) {
                $docValidation['agr']['status'] = 'valid';
                $docValidation['agr']['message'] = 'Posisi file telah ditukar menjadi Agreement';
            }
        } elseif ($type === 'cn_faktur') {
            $temp = $submission->credit_note_url;
            $submission->credit_note_url = $submission->tax_invoice_url;
            $submission->tax_invoice_url = $temp;

            if (isset($docValidation['cn'])) {
                $docValidation['cn']['status'] = 'valid';
                $docValidation['cn']['message'] = 'Posisi file telah ditukar menjadi Credit Note';
            }
            if (isset($docValidation['faktur'])) {
                $docValidation['faktur']['status'] = 'valid';
                $docValidation['faktur']['message'] = 'Posisi file telah ditukar menjadi Faktur Pajak';
            }
        }

        $submission->doc_validation = $docValidation;
        $submission->is_manual_edit = true;

        if (! empty($submission->credit_note_url) && ! empty($submission->agreement_url) && ! empty($submission->tax_invoice_url)) {
            $allValid = true;
            foreach (['cn', 'agr', 'faktur'] as $docKey) {
                if (isset($docValidation[$docKey]) && in_array($docValidation[$docKey]['status'] ?? '', ['swapped', 'invalid'])) {
                    $allValid = false;
                }
            }
            if ($allValid) {
                $submission->cek_dokumen = 'LENGKAP';
                if ($submission->status_potong_purchase === 'BELUM BISA POTONG' || empty($submission->status_potong_purchase)) {
                    $submission->status_potong_purchase = 'BISA DI POTONG';
                }
            }
        }

        $submission->save();

        return response()->json([
            'success' => true,
            'message' => 'Dokumen berhasil ditukar posisinya.',
            'submission' => $submission->fresh(),
        ]);
    }

    /**
     * Delete a program submission.
     */
    public function destroy(Request $request, int|string $id): JsonResponse
    {
        if (! app(CompanyContext::class)->isLegacy() && ! $request->user()?->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Admin yang dapat menghapus data Form Program MSI.',
            ], 403);
        }

        $submission = ProgramSubmission::findOrFail($id);
        $dealerName = $submission->dealer_name ?: $submission->id_real ?: 'Pengajuan';
        $submission->delete();

        return response()->json([
            'success' => true,
            'message' => "Pengajuan program '{$dealerName}' berhasil dihapus.",
        ]);
    }

    /**
     * Trigger synchronization from Google Apps Script Web App.
     */
    public function sync(Request $request): JsonResponse
    {
        try {
            $customUrl = $request->input('url');
            $limit = max(0, (int) $request->input('limit', 0));
            if ($customUrl) {
                $this->service->setWebAppUrl($customUrl);
            }

            $result = $this->service->syncFromWebAppUrl($customUrl, $limit);

            // If new records were imported, automatically dispatch background AI analysis (hanya di non-local)
            if (! app()->environment('local') && ($result['new_count'] ?? 0) > 0) {
                $this->dispatchBackgroundAi(min(100, max(5, (int) $result['new_count'])));
            }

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
     * Get Google Spreadsheet and Apps Script Web App config.
     */
    public function getConfig(): JsonResponse
    {
        return response()->json([
            'webapp_url' => $this->service->getWebAppUrl(),
            'spreadsheet_url' => $this->service->getSpreadsheetUrl(),
        ]);
    }

    /**
     * Save Google Apps Script Web App URL and Spreadsheet URL config.
     */
    public function saveConfig(Request $request): JsonResponse
    {
        $request->validate([
            'url' => 'nullable|url',
            'spreadsheet_url' => 'nullable|url',
        ]);

        if ($request->filled('url')) {
            $this->service->setWebAppUrl($request->input('url'));
        }

        if ($request->filled('spreadsheet_url')) {
            $this->service->setSpreadsheetUrl($request->input('spreadsheet_url'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Konfigurasi Google Spreadsheet berhasil disimpan.',
            'configured_webapp_url' => $this->service->getWebAppUrl(),
            'configured_spreadsheet_url' => $this->service->getSpreadsheetUrl(),
        ]);
    }

    /**
     * Manually push a single submission to Google Spreadsheet.
     */
    public function pushToSpreadsheet(int|string $id): JsonResponse
    {
        $submission = ProgramSubmission::findOrFail($id);
        $result = $this->service->appendSubmissionToSpreadsheet($submission);

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
        ], $result['success'] ? 200 : 422);
    }

    /**
     * Analyze a single submission with AI Router.
     */
    public function analyzeAi(int|string $id): JsonResponse
    {
        $submission = ProgramSubmission::findOrFail($id);

        try {
            $result = $this->aiService->analyzeSubmission($submission);

            return response()->json([
                'success' => true,
                'message' => 'Analisis AI berhasil diproses.',
                'data' => $result,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menganalisis dokumen dengan AI: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * Analyze multiple submissions in batch with AI Router.
     */
    public function analyzeAiBatch(Request $request): JsonResponse
    {
        $ids = $request->input('ids');
        $year = $request->input('year', '2026');
        $batchSize = min(30, max(5, (int) $request->input('batch_size', $request->input('limit', 20))));

        $query = ProgramSubmission::query();
        if ($year) {
            $query->where('submission_timestamp', 'like', "{$year}%");
        }

        $query->where(function ($q) {
            $q->whereNull('cek_dokumen')
                ->orWhere('cek_dokumen', '')
                ->orWhereNull('status_potong_purchase')
                ->orWhere('status_potong_purchase', '');
        })->orderByDesc('id');

        $totalRemaining = (clone $query)->count();

        if (! is_array($ids) || empty($ids)) {
            if ($totalRemaining === 0) {
                return response()->json([
                    'success' => true,
                    'message' => 'Semua data program tahun '.$year.' sudah selesai dianalisis.',
                    'remaining' => 0,
                    'data' => [
                        'total' => 0,
                        'success_count' => 0,
                        'error_count' => 0,
                        'results' => [],
                    ],
                ]);
            }

            // Always take safe batch size (max 30) per request so Nginx NEVER hits 504 Gateway Timeout
            $ids = $query->limit($batchSize)->pluck('id')->all();
        }

        try {
            $result = $this->aiService->analyzeBatch($ids);
            $remaining = max(0, $totalRemaining - count($ids));

            return response()->json([
                'success' => true,
                'message' => "Batch berhasil dianalisis ({$result['success_count']} data). Sisa: {$remaining} data.",
                'remaining' => $remaining,
                'total_remaining_before' => $totalRemaining,
                'data' => $result,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memproses analisis AI batch: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * Get current AI Router config and available models.
     */
    public function getAiConfig(): JsonResponse
    {
        $config = $this->aiService->getConfig();
        $models = $this->aiService->getAvailableModels();

        return response()->json([
            'config' => [
                'base_url' => $config['base_url'],
                'api_key_masked' => ! empty($config['api_key'])
                    ? substr($config['api_key'], 0, 8).'••••••••'.substr($config['api_key'], -4)
                    : '',
                'model' => $config['model'],
                'has_key' => ! empty($config['api_key']),
            ],
            'models' => $models,
        ]);
    }

    /**
     * Save AI Router configuration / selected model.
     */
    public function saveAiConfig(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'base_url' => 'nullable|url',
            'api_key' => 'nullable|string',
            'model' => 'required|string',
        ]);

        $current = $this->aiService->getConfig();
        $baseUrl = ! empty($validated['base_url']) ? $validated['base_url'] : $current['base_url'];
        $apiKey = ! empty($validated['api_key']) ? $validated['api_key'] : $current['api_key'];

        $this->aiService->saveConfig($baseUrl, $apiKey, $validated['model']);

        return response()->json([
            'success' => true,
            'message' => "Model AI berhasil diubah ke: {$validated['model']}",
            'config' => [
                'base_url' => $baseUrl,
                'model' => $validated['model'],
                'has_key' => ! empty($apiKey),
            ],
        ]);
    }

    /**
     * Get real-time AI status statistics for 2026 submissions.
     */
    public function getAiStatus(): JsonResponse
    {
        $config = $this->aiService->getConfig();

        $total2026 = ProgramSubmission::where('submission_timestamp', 'like', '2026%')->count();
        $analyzed2026 = ProgramSubmission::where('submission_timestamp', 'like', '2026%')
            ->whereNotNull('status_potong_purchase')
            ->where('status_potong_purchase', '!=', '')
            ->count();
        $unanalyzed2026 = max(0, $total2026 - $analyzed2026);

        $bisaPotong = ProgramSubmission::where('submission_timestamp', 'like', '2026%')
            ->where('status_potong_purchase', 'BISA DI POTONG')
            ->count();
        $belumBisaPotong = ProgramSubmission::where('submission_timestamp', 'like', '2026%')
            ->where('status_potong_purchase', 'BELUM BISA POTONG')
            ->count();

        $runningInfo = Cache::get(AutoAnalyzeProgramAiCommand::CACHE_KEY_STATUS);
        $isRunning = false;

        if (is_array($runningInfo) && ! empty($runningInfo['is_running'])) {
            $heartbeat = (int) ($runningInfo['last_heartbeat'] ?? 0);
            if (time() - $heartbeat < 60) {
                $isRunning = true;
            } else {
                $runningInfo['is_running'] = false;
            }
        }

        return response()->json([
            'current_model' => $config['model'],
            'total_2026' => $total2026,
            'analyzed_2026' => $analyzed2026,
            'unanalyzed_2026' => $unanalyzed2026,
            'bisa_potong_count' => $bisaPotong,
            'belum_bisa_potong_count' => $belumBisaPotong,
            'is_running' => $isRunning,
            'running_info' => $runningInfo,
        ]);
    }

    /**
     * Run AI analysis in the background without blocking the web server.
     */
    public function runAiInBackground(Request $request): JsonResponse
    {
        $year = (string) $request->input('year', '2026');
        $all = $request->boolean('all', true);
        $limit = $all ? 0 : min(500, max(5, (int) $request->input('limit', 50)));

        $this->dispatchBackgroundAi($limit, $year, $all);

        $msg = $all
            ? "AI di latar belakang berhasil dijalankan untuk SELURUH data tahun {$year}."
            : "AI di latar belakang berhasil dijalankan untuk {$limit} data tahun {$year}.";

        return response()->json([
            'success' => true,
            'message' => $msg,
        ]);
    }

    /**
     * Dispatch artisan auto-analyze command in background process.
     */
    protected function dispatchBackgroundAi(int $limit = 25, string $year = '2026', bool $all = false): void
    {
        try {
            $phpBinary = $this->getPhpCliBinary();
            $artisan = escapeshellarg(base_path('artisan'));
            $yearArg = escapeshellarg("--year={$year}");
            $limitArg = ($all || $limit <= 0) ? '--all' : '--limit='.(int) $limit;
            $sleepArg = '--sleep=0.05';
            $forceArg = '--force';

            if (PHP_OS_FAMILY === 'Windows') {
                $cmd = "start /B {$phpBinary} {$artisan} program:auto-analyze-ai {$yearArg} {$limitArg} {$sleepArg} {$forceArg}";
                pclose(popen($cmd, 'r'));
            } else {
                $cmd = "nohup {$phpBinary} {$artisan} program:auto-analyze-ai {$yearArg} {$limitArg} {$sleepArg} {$forceArg} > /dev/null 2>&1 &";
                exec($cmd);
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal memulai background AI process: '.$e->getMessage());
        }
    }

    /**
     * Find the appropriate PHP CLI executable binary.
     */
    protected function getPhpCliBinary(): string
    {
        $binary = PHP_BINARY;

        if (str_contains($binary, 'fpm') || str_contains($binary, 'cgi')) {
            $possiblePaths = [
                PHP_BINDIR.'/php',
                '/usr/bin/php',
                '/usr/local/bin/php',
                'php',
            ];
            foreach ($possiblePaths as $path) {
                if (@is_executable($path)) {
                    return escapeshellarg($path);
                }
            }

            return 'php';
        }

        return escapeshellarg($binary);
    }

    /**
     * Test connection to AI Router.
     */
    public function testAiConnection(Request $request): JsonResponse
    {
        try {
            $res = $this->aiService->testConnection(
                $request->input('base_url'),
                $request->input('api_key'),
                $request->input('model'),
            );

            return response()->json($res);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Receive incoming webhook from Google Apps Script (e.g. onFormSubmit).
     */
    public function webhook(Request $request): JsonResponse
    {
        try {
            $payload = $request->all();
            if (empty($payload)) {
                return response()->json(['success' => false, 'message' => 'Payload kosong.'], 400);
            }

            $submission = $this->service->saveWebhookPayload($payload);

            // Automatically analyze newly submitted document with AI
            $aiAnalyzed = false;
            try {
                $this->aiService->analyzeSubmission($submission);
                $aiAnalyzed = true;
            } catch (\Throwable $e) {
                Log::warning("Auto-analysis on webhook failed for ID {$submission->id}: ".$e->getMessage());
            }

            $fresh = $submission->fresh();

            return response()->json([
                'success' => true,
                'message' => 'Data respon berhasil disimpan'.($aiAnalyzed ? ' dan dianalisis AI.' : '.'),
                'id' => $submission->id,
                'ai_analyzed' => $aiAnalyzed,
                'status_potong_purchase' => $fresh->status_potong_purchase,
                'cek_dokumen' => $fresh->cek_dokumen,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memproses webhook: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Send WhatsApp notification to AR for program claim potong confirmation.
     */
    public function sendWaToAr(Request $request, int|string $id): JsonResponse
    {
        $submission = ProgramSubmission::findOrFail($id);
        $phone = $request->input('phone');

        $result = $this->waService->sendProgramClaimNotificationToAr($submission, $phone);
        $dataProgram = app(ProgramReconciliationService::class)->dataProgramForSubmission($submission);
        ProgramApprovalLog::record($dataProgram, ProgramApprovalLog::AR_NOTIFIED, $result['success'],
            actor: $request->user()?->email, recipient: ProgramApprovalLog::arRecipient($dataProgram, $phone), note: $result['message'], submission: $submission);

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
     * Send WhatsApp notification to Telemarketing for program claim offer to dealer.
     */
    public function sendWaToTelemarketing(Request $request, int|string $id): JsonResponse
    {
        $submission = ProgramSubmission::findOrFail($id);
        $reconciler = app(ProgramReconciliationService::class);
        $dataProgram = $reconciler->dataProgramForSubmission($submission);
        $phone = $request->input('phone')
            ?: $dataProgram?->telemarketing_phone
            ?: $reconciler->masterDealer($submission)?->telemarketing_phone;

        $result = $this->waService->sendProgramClaimNotificationToTelemarketing($submission, $phone);
        ProgramApprovalLog::record($dataProgram, ProgramApprovalLog::TELEMARKETING_NOTIFIED, $result['success'],
            actor: $request->user()?->email, recipient: $phone ?: null, note: $result['message'], submission: $submission);

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        // Baris Data Program-nya juga tercatat sudah dikirimi, supaya cron tidak mengirim ulang dan riwayat approval sesuai
        $dataProgram?->forceFill(['telemarketing_notified_at' => now()])->save();

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'provider_id' => $result['provider_id'] ?? null,
        ]);
    }

    /**
     * Send WhatsApp notification to sales for incorrect/invalid documents.
     */
    public function sendWaDocError(Request $request, int|string $id): JsonResponse
    {
        $submission = ProgramSubmission::findOrFail($id);
        $phone = $request->input('phone');

        $result = $this->waService->sendProgramDocumentErrorNotification($submission, $phone);

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
                'wa_url' => $result['wa_url'] ?? null,
                'recipient_phone' => $result['recipient_phone'] ?? null,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'provider_id' => $result['provider_id'] ?? null,
            'wa_url' => $result['wa_url'] ?? null,
            'recipient_phone' => $result['recipient_phone'] ?? null,
        ]);
    }

    /**
     * Get options for the public submission form (Programs, Regions, Sales names).
     */
    public function formOptions(): JsonResponse
    {
        $defaultPrograms = [
            'PROGRAM DSA FEBRUARI 2026',
            'PROGRAM DSA MARET 2026',
            'PROGRAM SO R14T MARET 2026',
            'PROGRAM DSA MEI 2026',
            'PROGRAM FS PO C100 & C100X MEI 2026',
            'PROGRAM ST C100 & C100X MEI 2026',
            'PROGRAM DSA JUNI 2026',
            'PROGRAM PROMOTION NOTE 80 4+128 JUNI 2026',
            'PROGRAM PROMOTION C100X SERIES JUNI 2026',
            'PROGRAM DSA JULI 2026',
            'PROGRAM DSA AGUSTUS 2026',
        ];

        $area = $this->areaContext->resolve();
        $brand = Brand::query()->where('slug', app(BrandContext::class)->resolve())->first();
        $regions = Region::activeNamesFor($brand?->slug, $area)->all();

        if (Brand::usesMsiStyle($brand?->slug) && app(CompanyContext::class)->isLegacy()) {
            $dealerRegions = Dealer::withoutGlobalScope('area')
                ->where('is_active', true)
                ->whereNotNull('region')
                ->where('region', '!=', '')
                ->distinct()
                ->pluck('region')
                ->map(fn ($r): string => strtoupper(trim((string) $r)))
                ->filter(fn (string $r): bool => $r !== '' && $r !== '-')
                ->all();

            $regions = collect($regions)
                ->merge($dealerRegions)
                ->unique()
                ->sort()
                ->values()
                ->all();
        }

        // Sales dari Master Dealer (Sales Area toko aktif), ditambah nama sales yang pernah dipakai di pengajuan
        $sales = Cache::remember(Brand::settingKey('program_submissions_sales_list_v3', $area, $brand->slug), 300, function () use ($area) {
            return Dealer::withoutGlobalScope('area')
                ->where('area', $area->value)
                ->where('is_active', true)
                ->whereNotNull('sales_person')
                ->distinct()
                ->pluck('sales_person')
                ->merge(ProgramSubmission::withoutGlobalScope('area')
                    ->where('area', $area->value)
                    ->whereNotNull('sales_name')
                    ->distinct()
                    ->pluck('sales_name'))
                ->map(fn ($s) => strtoupper(trim((string) $s)))
                ->filter(fn (string $s) => $s !== '' && $s !== '-')
                ->unique()
                ->sort()
                ->values()
                ->all();
        });

        // Master Program per brand, satu daftar untuk semua area: form Jawa Barat & Jawa Tengah menampilkan program yang sama
        $masterPrograms = MasterProgram::where('is_active', true)
            ->orderBy('name')
            ->pluck('name')
            ->filter(fn ($p) => trim((string) $p) !== '')
            ->values()
            ->all();

        if (Brand::usesMsiStyle($brand?->slug)) {
            // Untuk MSI & Motopad, pilihan program di formulir selalu bersumber ketat dari Master Program aktif brand tersebut
            $allPrograms = $masterPrograms;
        } elseif (! empty($masterPrograms)) {
            $allPrograms = $masterPrograms;
        } else {
            $dbPrograms = ProgramSubmission::withoutGlobalScope('area')
                ->where('area', $area->value)
                ->whereNotNull('program_name')
                ->where('program_name', 'like', '%2026%')
                ->distinct()
                ->orderBy('program_name')
                ->pluck('program_name')
                ->filter(fn ($p) => trim((string) $p) !== '' && trim((string) $p) !== '-')
                ->values()
                ->all();

            // Daftar program bawaan hanya milik Realme; brand lain memakai Master Program-nya sendiri
            $allPrograms = $brand->slug === Brand::DEFAULT_SLUG
                ? array_values(array_unique(array_merge($defaultPrograms, $dbPrograms)))
                : $dbPrograms;
        }

        return response()->json([
            'programs' => $allPrograms,
            'regions' => $regions,
            'sales' => $sales,
            'area' => ['value' => $area->value, 'label' => $area->label()],
            'brand' => ['value' => $brand->slug, 'label' => $brand->name],
        ]);
    }

    /**
     * Map legacy PT MSI submission id_real values (stored as IDE DCR / id_realme) to Master Dealer Kode Cust (kode_bt).
     *
     * @param  Collection<int, ProgramSubmission>  $items
     */
    private function resolveMsiKodeCustForSubmissions(Collection $items): void
    {
        if (! Brand::usesMsiStyle() || $items->isEmpty()) {
            return;
        }

        $idValues = $items->pluck('id_real')
            ->map(static fn (?string $val): string => trim((string) $val))
            ->filter(static fn (string $val): bool => $val !== '' && $val !== '-')
            ->unique()
            ->values();

        if ($idValues->isEmpty()) {
            return;
        }

        $dealersByDcr = Dealer::query()
            ->whereIn('id_realme', $idValues)
            ->whereNotNull('kode_bt')
            ->where('kode_bt', '!=', '')
            ->get(['id_realme', 'kode_bt', 'dealer_name'])
            ->groupBy(static fn (Dealer $dealer): string => strtoupper(trim((string) $dealer->id_realme)));

        if ($dealersByDcr->isEmpty()) {
            return;
        }

        foreach ($items as $item) {
            $rawId = trim((string) $item->id_real);
            if ($rawId === '' || $rawId === '-') {
                continue;
            }

            $candidates = $dealersByDcr->get(strtoupper($rawId));
            if (! $candidates || $candidates->isEmpty()) {
                continue;
            }

            $itemDealerName = strtoupper(trim((string) $item->dealer_name));
            $matched = $candidates->first(
                static fn (Dealer $dealer): bool => strtoupper(trim((string) $dealer->dealer_name)) === $itemDealerName
            ) ?? $candidates->first();

            if ($matched && filled($matched->kode_bt)) {
                $item->id_real = trim((string) $matched->kode_bt);
            }
        }
    }

    /**
     * PKP status of the selected store from its Jenis NPWP in Master Dealer (null when the store or its type is unknown).
     * The form sends the store's kode BT when it was picked from the list, since an ID Realme can be shared by several stores.
     */
    private function masterDealerPkpStatus(Request $request): ?bool
    {
        return $this->masterDealer($request)?->isPkp();
    }

    /**
     * The selected store in Master Dealer: by the kode BT the form sends when it was picked from the list,
     * else by its ID REALME and name.
     */
    private function masterDealer(Request $request): ?Dealer
    {
        return Dealer::findByIdReal($request->input('kode_bt'))
            ?? Dealer::findByIdReal($request->input('id_real'), $request->input('dealer_name'));
    }

    /**
     * For a Credit Note that has no program name (e.g. an invoice for "MARKETING SERVICE FEE"): the program of the store's
     * Data Program row with the same amounts, when that is not the program chosen on the form. Null when the Credit Note
     * names its program, when a row with these amounts is the chosen program, or when no row has these amounts.
     *
     * @param  array{program_name: string, id_real: string, dealer_name: string}  $formData
     * @param  array{cn_program_name?: ?string, financial?: array<string, mixed>}  $inspection
     */
    private function dataProgramOfAmounts(Request $request, array $formData, array $inspection): ?string
    {
        if (Brand::usesMsiStyle() && (! empty($formData['auto_detect_programs']) || count((array) ($inspection['cn_items'] ?? [])) > 1 || count((array) ($formData['program_names'] ?? [])) > 1)) {
            return null;
        }

        if (filled($inspection['cn_program_name'] ?? null) || trim($formData['program_name']) === '') {
            return null;
        }

        $rows = app(ProgramReconciliationService::class)->dataProgramsWithAmounts(
            $this->areaContext->resolve(),
            app(BrandContext::class)->resolve(),
            [$formData['id_real'], $request->input('kode_bt')],
            $formData['dealer_name'],
            $inspection['financial'] ?? [],
        );

        $programs = $rows->pluck('program_name')->filter()->unique()->values();
        if ($programs->isEmpty() || $programs->contains(fn (string $program) => $this->aiService->isProgramNameMatching($formData['program_name'], $program))) {
            return null;
        }

        return $programs->first();
    }

    /**
     * Validate uploaded Faktur Pajak amounts (DPP, DPP Lain-lain, PPN) against matching PKP Data Program rows.
     *
     * @param  array<string, mixed>  $formData
     * @param  array<string, mixed>  $inspection
     * @return array<string, mixed>
     */
    private function applyFakturDataProgramValidation(Request $request, array $formData, array $inspection): array
    {
        return app(ProgramReconciliationService::class)->applyFakturDataProgramValidation(
            $this->areaContext->resolve(),
            app(BrandContext::class)->resolve(),
            [$formData['id_real'], $request->input('kode_bt')],
            $formData['dealer_name'],
            $formData['program_name'],
            $inspection,
        );
    }

    /**
     * Check whether matching MSI Data Program rows exempt Faktur Pajak (e.g. REFUND / BONUS / non-PPN rows).
     *
     * @param  array<string, mixed>  $formData
     * @param  list<string>  $programNames
     */
    private function resolveMsiDpRequiresFaktur(Request $request, array $formData, array $programNames): ?bool
    {
        if (! Brand::usesMsiStyle()) {
            return null;
        }

        $programs = $programNames !== []
            ? $programNames
            : (trim((string) ($formData['program_name'] ?? '')) !== '' ? [trim((string) $formData['program_name'])] : []);

        return app(ProgramReconciliationService::class)->msiDataProgramRequiresFaktur(
            $this->areaContext->resolve(),
            app(BrandContext::class)->resolve(),
            [$formData['id_real'] ?? null, $request->input('kode_bt')],
            $formData['dealer_name'] ?? null,
            $programs,
        );
    }

    /**
     * Pre-validate uploaded files with AI before final form submission.
     */
    public function preValidateForm(Request $request): JsonResponse
    {
        $masterDealer = $this->masterDealer($request);

        $isMsi = Brand::usesMsiStyle();
        $programNames = $isMsi ? $this->extractProgramNamesInput($request) : [];
        $autoDetectPrograms = $isMsi && $request->boolean('auto_detect_programs', false);

        $formData = [
            'program_name' => (string) $request->input('program_name', ''),
            'region' => (string) $request->input('region', ''),
            'id_real' => $isMsi && filled($masterDealer?->kode_bt)
                ? trim((string) $masterDealer->kode_bt)
                : (string) $request->input('id_real', ''),
            'dealer_name' => (string) $request->input('dealer_name', ''),
            'sales_name' => (string) $request->input('sales_name', ''),
            'whatsapp' => (string) $request->input('whatsapp', ''),
            'is_pkp' => $request->boolean('is_pkp', false),
            'is_pkp_master' => $masterDealer?->isPkp(),
            'npwp_type' => $masterDealer?->npwp_type,
            'npwp_name' => $masterDealer?->npwp_name,
            'npwp' => $masterDealer?->npwp,
        ];
        if ($isMsi) {
            if ($formData['program_name'] === '' && $programNames !== []) {
                $formData['program_name'] = implode(', ', $programNames);
            }
            $formData['program_names'] = $programNames;
            $formData['auto_detect_programs'] = $autoDetectPrograms;
            $formData['msi_dp_requires_faktur'] = $this->resolveMsiDpRequiresFaktur($request, $formData, $programNames);
        }

        $dealerCnFiles = $isMsi ? array_values(array_filter((array) $request->file('dealer_credit_note_files', []))) : [];
        $files = [
            'cn' => $request->file('credit_note_file') ?: $request->input('credit_note_url'),
            'agr' => $request->file('agreement_file') ?: $request->input('agreement_url'),
            'faktur' => $request->file('tax_invoice_file') ?: $request->input('tax_invoice_url'),
            'dealer_cns' => $dealerCnFiles,
        ];

        try {
            $inspection = $this->aiService->inspectDocumentFiles($formData, $files);
            $inspection['dp_program_name'] = $this->dataProgramOfAmounts($request, $formData, $inspection);
            $inspection['dp_program_mismatch'] = $inspection['dp_program_name'] !== null;
            $inspection = $this->applyFakturDataProgramValidation($request, $formData, $inspection);

            return response()->json([
                'success' => true,
                'data' => $inspection,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memeriksa dokumen: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * Handle public form submission from Sales / Customer.
     */
    public function submitForm(Request $request): JsonResponse
    {
        // Auto-fill region from Master Dealer if region is empty but id_real is provided
        if (! $request->filled('region') && $request->filled('id_real')) {
            $dealerRegion = Dealer::where('id_realme', trim((string) $request->input('id_real')))->value('region');
            if ($dealerRegion) {
                $request->merge(['region' => $dealerRegion]);
            }
        }

        // Agreement toko (satu per toko, berlaku untuk semua program Realme) dari Master Dealer: tidak perlu diunggah ulang
        $masterDealer = $this->masterDealer($request);
        $usesMasterAgreement = app(BrandContext::class)->resolve() === Brand::DEFAULT_SLUG;
        $masterAgreement = $usesMasterAgreement ? $masterDealer?->agreement_url : null;

        $cnFile = $request->file('credit_note_file');
        $agrFile = $request->file('agreement_file');
        $taxFile = $request->file('tax_invoice_file');

        if ($cnFile && $agrFile && $cnFile->isValid() && $agrFile->isValid()) {
            if ($this->areUploadedFilesIdentical($cnFile, $agrFile)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Dokumen tidak boleh digabung! File yang diunggah untuk Credit Note dan Agreement sama persis. Harap pisahkan file dokumen khusus Credit Note saja dan Agreement saja.',
                    'error_type' => 'MERGED_DOCUMENTS',
                ], 422);
            }
        }
        if ($cnFile && $taxFile && $cnFile->isValid() && $taxFile->isValid()) {
            if ($this->areUploadedFilesIdentical($cnFile, $taxFile)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Dokumen tidak boleh digabung! File yang diunggah untuk Credit Note dan Faktur Pajak sama persis. Harap pisahkan file dokumen.',
                    'error_type' => 'MERGED_DOCUMENTS',
                ], 422);
            }
        }
        if ($agrFile && $taxFile && $agrFile->isValid() && $taxFile->isValid()) {
            if ($this->areUploadedFilesIdentical($agrFile, $taxFile)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Dokumen tidak boleh digabung! File yang diunggah untuk Agreement dan Faktur Pajak sama persis. Harap pisahkan file dokumen.',
                    'error_type' => 'MERGED_DOCUMENTS',
                ], 422);
            }
        }

        $isMsi = Brand::usesMsiStyle();
        $isMsiCompany = ! app(CompanyContext::class)->isLegacy();
        $isTransfer = $isMsi && $request->input('settlement_method') === 'transfer';
        $isPkpDealer = $masterDealer?->isPkp() === true;
        $ktpNpwpRequired = $isTransfer && ! ($isMsiCompany && $isPkpDealer);
        $programNames = $isMsi ? $this->extractProgramNamesInput($request) : [];
        $autoDetectPrograms = $isMsi && $request->boolean('auto_detect_programs', false);

        $request->validate([
            'program_name' => [
                $isMsi ? Rule::requiredIf(! $autoDetectPrograms && $programNames === []) : 'required',
                'nullable',
                'string',
                'max:1000',
            ],
            'program_names' => [$isMsi ? 'nullable' : 'prohibited', 'array'],
            'program_names.*' => ['string', 'max:255'],
            'auto_detect_programs' => [$isMsi ? 'nullable' : 'prohibited', 'boolean'],
            'region' => ['required', 'string', 'max:100'],
            'id_real' => [
                'required',
                'string',
                'max:100',
                function ($attribute, $value, $fail) use ($isMsi) {
                    $val = trim((string) $value);
                    if ($val === '' || trim($val, "- \t\n\r\0\x0B") === '') {
                        $label = $isMsi ? 'Kode Cust' : 'ID REALME';
                        $fail("{$label} wajib diisi dan tidak boleh hanya berisi tanda hubung (-).");
                    }
                },
            ],
            'dealer_name' => ['required', 'string', 'max:255'],
            'sales_name' => ['required', 'string', 'max:255'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
            // Wajib selama toko belum punya email di Master Dealer (lalu tersimpan ke sana)
            'email' => [Rule::requiredIf(blank($masterDealer?->email)), 'nullable', 'string', 'email', 'max:255'],
            'credit_note_file' => ['required_without:credit_note_url', 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
            'dealer_credit_note_files' => [$isMsi ? 'nullable' : 'prohibited', 'array', 'max:20'],
            'dealer_credit_note_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
            'merged_credit_note_file' => [$isMsi ? 'nullable' : 'prohibited', 'file', 'mimes:pdf', 'max:30720'],
            'dealer_credit_notes_count' => [$isMsi ? 'nullable' : 'prohibited', 'integer', 'min:0', 'max:20'],
            'settlement_method' => [$isMsi ? 'nullable' : 'prohibited', Rule::in(['potong', 'transfer'])],
            'bank' => [$isMsi && $request->input('settlement_method') === 'transfer' ? 'required' : 'nullable', 'string', 'max:100', 'regex:/[\pL\pN]/u'],
            'norek' => [$isMsi && $request->input('settlement_method') === 'transfer' ? 'required' : 'nullable', 'string', 'max:100', 'regex:/^[\d\s.\-]+$/', function ($attribute, $value, $fail) use ($isMsi, $request) {
                if ($isMsi && $request->input('settlement_method') === 'transfer' && strlen(preg_replace('/\D/', '', (string) $value)) < 5) {
                    $fail('No. rekening minimal 5 angka.');
                }
            }],
            'namrek' => [$isMsi && $request->input('settlement_method') === 'transfer' ? 'required' : 'nullable', 'string', 'max:255', 'regex:/[\pL\pN]/u'],
            'ktp_npwp_file' => [$isTransfer ? ($ktpNpwpRequired ? 'required' : 'nullable') : 'prohibited', 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
            'agreement_file' => [$isMsi || $masterAgreement ? 'nullable' : 'required_without:agreement_url', 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
            'tax_invoice_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
        ], [
            'program_name.required' => 'Nama Program wajib dipilih atau diisi.',
            'region.required' => 'Region wajib dipilih.',
            'id_real.required' => ($isMsi ? 'Kode Cust' : 'ID REALME').' wajib diisi.',
            'dealer_name.required' => 'Nama Dealer wajib diisi.',
            'sales_name.required' => 'Nama Sales (DM) wajib dipilih atau diisi.',
            'email.required' => 'Email toko wajib diisi karena toko ini belum punya email di Master Dealer.',
            'email.email' => 'Format email tidak valid, contoh: toko@gmail.com.',
            'credit_note_file.required_without' => 'Dokumen Credit Note/Invoice wajib diunggah.',
            'agreement_file.required_without' => 'Dokumen Agreement wajib diunggah.',
            'settlement_method.in' => 'Metode pencairan hanya boleh Potong atau Transfer.',
            'bank.required' => 'Nama bank wajib diisi untuk metode Transfer.',
            'bank.regex' => 'Nama bank wajib diisi.',
            'norek.required' => 'No. rekening wajib diisi untuk metode Transfer.',
            'norek.regex' => 'No. rekening hanya boleh berisi angka.',
            'namrek.required' => 'Nama pemilik rekening wajib diisi untuk metode Transfer.',
            'namrek.regex' => 'Nama pemilik rekening wajib diisi.',
            'ktp_npwp_file.required' => 'Foto KTP atau NPWP pemilik rekening wajib diunggah untuk metode Transfer.',
            'ktp_npwp_file.mimes' => 'KTP / NPWP harus berupa PDF atau gambar (JPG, PNG, WEBP).',
            'ktp_npwp_file.max' => 'Ukuran file KTP / NPWP maksimal 15 MB.',
        ]);

        $formData = [
            'program_name' => trim((string) $request->input('program_name', '')),
            'region' => trim((string) $request->input('region')),
            'id_real' => $isMsi && filled($masterDealer?->kode_bt)
                ? trim((string) $masterDealer->kode_bt)
                : trim((string) $request->input('id_real')),
            'dealer_name' => trim((string) $request->input('dealer_name')),
            'sales_name' => trim((string) $request->input('sales_name')),
            'whatsapp' => trim((string) $request->input('whatsapp')),
            'is_pkp' => $request->boolean('is_pkp', false),
            'is_pkp_master' => $masterDealer?->isPkp(),
            'npwp_type' => $masterDealer?->npwp_type,
            'npwp_name' => $masterDealer?->npwp_name,
            'npwp' => $masterDealer?->npwp,
        ];
        if ($isMsi) {
            if ($formData['program_name'] === '' && $programNames !== []) {
                $formData['program_name'] = implode(', ', $programNames);
            }
            $formData['program_names'] = $programNames;
            $formData['auto_detect_programs'] = $autoDetectPrograms;
            $formData['msi_dp_requires_faktur'] = $this->resolveMsiDpRequiresFaktur($request, $formData, $programNames);
        }

        // 1. Inspect documents with AI first before storing or creating submission
        $dealerCnFiles = $isMsi ? array_values(array_filter((array) $request->file('dealer_credit_note_files', []))) : [];
        $inspection = $this->aiService->inspectDocumentFiles($formData, [
            'cn' => $request->file('credit_note_file') ?: $request->input('credit_note_url'),
            'agr' => $request->file('agreement_file') ?: $request->input('agreement_url'),
            'faktur' => $request->file('tax_invoice_file') ?: $request->input('tax_invoice_url'),
            'dealer_cns' => $dealerCnFiles,
        ]);

        // Auto-fill dealer name from the Credit Note if input is '-' or empty (Agreement tidak dianalisis, diambil dari data master)
        $isDealerAuto = ($formData['dealer_name'] === '-' || $formData['dealer_name'] === '');
        if ($isDealerAuto) {
            if (! empty($inspection['dealer_name'])) {
                $formData['dealer_name'] = $inspection['dealer_name'];
            } else {
                return response()->json([
                    'success' => false,
                    'message' => "Nama dealer diisi '-', namun sistem tidak dapat membaca nama toko otomatis dari dokumen Credit Note. Silakan ketik nama dealer secara manual.",
                    'error_type' => 'DEALER_NAME_REQUIRED',
                ], 422);
            }
        } elseif (! empty($inspection['dealer_mismatch']) && ! empty($inspection['cn_program_mismatch'])) {
            $extractedDealer = $inspection['dealer_name'] ?? 'Dokumen CN';
            $extractedCnProgram = $inspection['cn_program_name'] ?? 'Dokumen Credit Note';

            return response()->json([
                'success' => false,
                'message' => "Nama dealer ('{$formData['dealer_name']}' vs '{$extractedDealer}') dan program ('{$formData['program_name']}' vs '{$extractedCnProgram}') tidak sesuai dengan dokumen Credit Note. Harap sesuaikan isian formulir atau unggah dokumen yang benar.",
                'error_type' => 'CN_MISMATCH',
                'doc_validation' => $inspection['doc_validation'] ?? [],
                'cek_dokumen' => $inspection['cek_dokumen'] ?? '',
            ], 422);
        } elseif (! empty($inspection['dealer_mismatch'])) {
            $extracted = $inspection['dealer_name'] ?? 'Dokumen CN';

            return response()->json([
                'success' => false,
                'message' => "Nama dealer di formulir ('{$formData['dealer_name']}') tidak sesuai dengan nama dealer pada dokumen Credit Note ('{$extracted}'). Harap sesuaikan atau isi '-' agar nama dealer otomatis diambil dari dokumen.",
                'error_type' => 'DEALER_MISMATCH',
                'doc_validation' => $inspection['doc_validation'] ?? [],
                'cek_dokumen' => $inspection['cek_dokumen'] ?? '',
            ], 422);
        } elseif (! empty($inspection['cn_program_mismatch'])) {
            $extractedCnProgram = $inspection['cn_program_name'] ?? 'Dokumen Credit Note';

            return response()->json([
                'success' => false,
                'message' => "Nama program yang diajukan ('{$formData['program_name']}') tidak sesuai dengan nama program pada dokumen Credit Note ('{$extractedCnProgram}'). Harap sesuaikan dokumen Credit Note atau program yang dipilih.",
                'error_type' => 'CN_PROGRAM_MISMATCH',
                'doc_validation' => $inspection['doc_validation'] ?? [],
                'cek_dokumen' => $inspection['cek_dokumen'] ?? '',
            ], 422);
        }

        // Credit Note tanpa nama program: program diambil dari Data Program yang nominalnya sama
        if ($dataProgramName = $this->dataProgramOfAmounts($request, $formData, $inspection)) {
            $netPay = 'Rp '.number_format((float) ($inspection['financial']['net_pay'] ?? 0), 0, ',', '.');

            return response()->json([
                'success' => false,
                'message' => "Nominal di Credit Note (Net Pay {$netPay}) tercatat di Data Program untuk program '{$dataProgramName}', bukan '{$formData['program_name']}'. Pilih program yang sesuai, lalu kirim lagi.",
                'error_type' => 'DP_PROGRAM_MISMATCH',
                'dp_program_name' => $dataProgramName,
                'doc_validation' => $inspection['doc_validation'] ?? [],
                'cek_dokumen' => $inspection['cek_dokumen'] ?? '',
            ], 422);
        }

        $inspection = $this->applyFakturDataProgramValidation($request, $formData, $inspection);

        // 2. Strictly block submission if documents are swapped or invalid
        if (! empty($inspection['has_swapped'])) {
            return response()->json([
                'success' => false,
                'message' => 'Dokumen terdeteksi tidak sesuai (Credit Note & Agreement terbalik). Silakan unggah dokumen yang benar pada masing-masing kolom sebelum mengirim.',
                'error_type' => 'DOC_SWAPPED',
                'doc_validation' => $inspection['doc_validation'],
            ], 422);
        }

        if (! empty($inspection['has_invalid'])) {
            $reason = $inspection['keterangan'] ?: ($inspection['cek_dokumen'] ?: 'Dokumen tidak sesuai / tidak sah');

            return response()->json([
                'success' => false,
                'message' => 'Dokumen tidak sesuai: '.$reason.'. Formulir tidak dapat dikirim sebelum dokumen diperbaiki.',
                'error_type' => 'DOC_INVALID',
                'doc_validation' => $inspection['doc_validation'],
                'cek_dokumen' => $inspection['cek_dokumen'],
            ], 422);
        }

        if (($inspection['status_potong_purchase'] ?? '') === 'BELUM BISA POTONG') {
            $reason = $inspection['keterangan'] ?: ($inspection['cek_dokumen'] ?: 'Dokumen belum memenuhi syarat verifikasi');

            return response()->json([
                'success' => false,
                'message' => 'Pengajuan belum memenuhi syarat: '.$reason.'. Formulir tidak dapat dikirim.',
                'error_type' => 'NOT_ELIGIBLE',
                'doc_validation' => $inspection['doc_validation'],
                'cek_dokumen' => $inspection['cek_dokumen'],
            ], 422);
        }

        if ($isMsi && $autoDetectPrograms && empty($inspection['cn_items']) && empty($inspection['cn_program_name']) && $formData['program_name'] === '') {
            return response()->json([
                'success' => false,
                'message' => 'Sistem tidak dapat mendeteksi nama program otomatis dari dokumen Credit Note / Invoice. Silakan pilih program secara manual atau unggah dokumen yang lebih jelas.',
                'error_type' => 'CN_PROGRAM_MISMATCH',
                'doc_validation' => $inspection['doc_validation'] ?? [],
                'cek_dokumen' => $inspection['cek_dokumen'] ?? '',
            ], 422);
        }

        // 3. Documents are verified clean - store to SeaweedFS / S3 (Dealer / Program / File)
        $cnItems = $isMsi ? array_values((array) ($inspection['cn_items'] ?? [])) : [];
        $isMultiProgramSpread = $isMsi && count($cnItems) > 1;
        $storeProgramFolder = $isMultiProgramSpread
            ? 'MULTI_PROGRAM'
            : ($formData['program_name'] ?: ($cnItems[0]['program_name'] ?? 'PROGRAM'));

        $documents = app(ProgramDocumentStorage::class);
        $store = fn (string $field, string $prefix) => $documents->store($request->file($field), $prefix, $formData['dealer_name'], $storeProgramFolder);

        $hasMergedDealerCn = $isMsi && $request->hasFile('merged_credit_note_file');
        $cnStorageField = $hasMergedDealerCn ? 'merged_credit_note_file' : 'credit_note_file';

        $cnUrl = $request->hasFile($cnStorageField)
            ? $store($cnStorageField, 'CN')
            : $request->input('credit_note_url');
        $agrUrl = $request->hasFile('agreement_file')
            ? $store('agreement_file', 'AGR')
            : ($request->input('agreement_url') ?: $masterAgreement);
        $taxUrl = $request->hasFile('tax_invoice_file')
            ? $store('tax_invoice_file', 'FAKTUR')
            : $request->input('tax_invoice_url');

        $settlementMethod = $isMsi ? trim((string) $request->input('settlement_method', '')) : '';
        $settlementData = null;
        if ($settlementMethod === 'potong') {
            $settlementData = ['method' => 'potong'];
        } elseif ($settlementMethod === 'transfer') {
            $ktpNpwpUrl = $request->hasFile('ktp_npwp_file')
                ? $store('ktp_npwp_file', 'KTP_NPWP')
                : null;
            $settlementData = [
                'method' => 'transfer',
                'bank' => trim((string) $request->input('bank')),
                'norek' => trim((string) $request->input('norek')),
                'namrek' => trim((string) $request->input('namrek')),
                'ktp_npwp_url' => $ktpNpwpUrl,
            ];
        }

        $timestamp = now()->format('d/m/Y H:i:s');
        $financial = $inspection['financial'];
        $fakturAmounts = app(ProgramReconciliationService::class)->fakturAmountsFromFinancial($financial);
        $baseEmail = strtolower(trim((string) $request->input('email'))) ?: ($masterDealer?->email ?: null);
        $multiProgramGroupId = $isMultiProgramSpread ? (string) Str::uuid() : null;

        $recordsSpec = $isMultiProgramSpread
            ? $cnItems
            : [[
                'program_name' => ($isMsi && $autoDetectPrograms && ! empty($cnItems[0]['program_name']))
                    ? $cnItems[0]['program_name']
                    : ($formData['program_name'] ?: ($inspection['cn_program_name'] ?? '')),
                'incentive' => $financial['incentive'] ?? null,
                'dpp' => $financial['dpp'] ?? null,
                'dpp_lain' => $financial['dpp_lain'] ?? 0.0,
                'ppn' => $financial['ppn'] ?? 0.0,
                'nilai_pph' => $financial['nilai_pph'] ?? null,
                'net_pay' => $financial['net_pay'] ?? null,
            ]];

        $createdSubmissions = [];
        $matchedCount = 0;
        $sheetResult = null;
        $reconciler = app(ProgramReconciliationService::class);

        foreach ($recordsSpec as $idx => $itemSpec) {
            $itemProgram = trim((string) ($itemSpec['program_name'] ?? $formData['program_name']));
            $hashString = "{$timestamp}|{$formData['region']}|{$formData['id_real']}|{$formData['dealer_name']}|{$itemProgram}|{$idx}|".uniqid();
            $rowHash = sha1($hashString);

            $rawData = array_filter([
                'source' => 'web_form',
                'faktur_amounts' => ($fakturAmounts['dpp'] !== null || $fakturAmounts['dpp_lain'] !== null || $fakturAmounts['ppn'] !== null) ? $fakturAmounts : null,
                'is_multi_program_item' => $isMultiProgramSpread ? true : null,
                'multi_program_group_id' => $multiProgramGroupId,
                'multi_program_item_index' => $isMultiProgramSpread ? $idx : null,
                'cn_items' => $isMultiProgramSpread ? $cnItems : null,
                'has_dealer_nota_merged' => $hasMergedDealerCn ? true : null,
                'dealer_credit_notes_count' => $hasMergedDealerCn && $request->filled('dealer_credit_notes_count')
                    ? (int) $request->input('dealer_credit_notes_count')
                    : null,
                'settlement' => $settlementData,
                'item_faktur_amounts' => $isMultiProgramSpread ? [
                    'dpp' => $itemSpec['dpp'] ?? null,
                    'dpp_lain' => $itemSpec['dpp_lain'] ?? null,
                    'ppn' => $itemSpec['ppn'] ?? null,
                ] : null,
                'inspection' => $inspection,
                'client_ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ], static fn ($value): bool => $value !== null);

            $itemSubmission = ProgramSubmission::create([
                'submission_timestamp' => $timestamp,
                'region' => $formData['region'],
                'id_real' => $formData['id_real'],
                'dealer_name' => $formData['dealer_name'],
                'program_name' => $itemProgram,
                'sales_name' => $formData['sales_name'],
                'whatsapp' => $formData['whatsapp'] ?: null,
                // Email yang diketik menggantikan; kosong berarti memakai email toko di Master Dealer
                'email' => $baseEmail,
                'credit_note_url' => $cnUrl,
                'agreement_url' => $agrUrl,
                'tax_invoice_url' => $taxUrl,
                'row_hash' => $rowHash,
                'cek_dokumen' => $inspection['cek_dokumen'],
                'status_potong_purchase' => $inspection['status_potong_purchase'],
                'keterangan' => $inspection['keterangan'],
                'doc_validation' => $inspection['doc_validation'],
                'incentive' => $itemSpec['incentive'] ?? null,
                'dpp' => $itemSpec['dpp'] ?? null,
                'dpp_lain' => $itemSpec['dpp_lain'] ?? 0.0,
                'ppn' => $itemSpec['ppn'] ?? 0.0,
                'nilai_pph' => $itemSpec['nilai_pph'] ?? null,
                'net_pay' => $itemSpec['net_pay'] ?? null,
                'cek_pajak_tarif_pph' => $financial['cek_pajak_tarif_pph'] ?? 0.0,
                'selisih' => $financial['selisih'] ?? 0.0,
                'no_faktur' => $financial['no_faktur'] ?? null,
                'tgl_faktur' => $financial['tgl_faktur'] ?? null,
                'note_pph' => $inspection['audit']['note_pph'] ?? 'ok',
                'raw_data' => $rawData,
            ]);

            $createdSubmissions[] = $itemSubmission;

            // Langsung cocokkan dengan Data Program agar status & tombol WA langsung tersedia tanpa menunggu cron / klik Lihat
            try {
                if ($reconciler->reconcileFromSubmission($itemSubmission) !== null) {
                    $matchedCount++;
                }
            } catch (\Throwable $e) {
                Log::warning("Auto-reconcile on submitForm failed for submission #{$itemSubmission->id}: ".$e->getMessage());
            }

            // Otomatis push data pengajuan ke Google Spreadsheet
            try {
                $sheetResult = $this->service->appendSubmissionToSpreadsheet($itemSubmission);
            } catch (\Throwable $e) {
                Log::warning('Push submission to Google Spreadsheet failed: '.$e->getMessage());
            }
        }

        $submission = $createdSubmissions[0];

        // Agreement yang baru diunggah menjadi agreement toko di Master Dealer (menggantikan yang lama)
        if ($usesMasterAgreement && $request->hasFile('agreement_file')) {
            $masterDealer?->rememberAgreement($agrUrl);
        }

        // Email toko mengisi Master Dealer hanya bila toko itu belum punya email
        $masterDealer?->rememberEmail($submission->email);

        return response()->json([
            'success' => true,
            'message' => $isMultiProgramSpread
                ? sprintf('Pengajuan Multi-Program berhasil dikirim (%d program disebar, %d cocok ke Data Program).', count($createdSubmissions), $matchedCount)
                : 'Pengajuan Program REALME berhasil dikirim dan diverifikasi AI.',
            'id' => $submission->id,
            'submission' => $submission,
            'submissions' => $createdSubmissions,
            'spread_count' => count($createdSubmissions),
            'matched_count' => $matchedCount,
            'is_clean' => $inspection['is_clean'],
            'status_potong_purchase' => $submission->status_potong_purchase,
            'cek_dokumen' => $submission->cek_dokumen,
            'doc_validation' => $submission->doc_validation,
            'spreadsheet_pushed' => $sheetResult['success'] ?? false,
        ]);
    }

    /**
     * Extract normalized program_names list from FormData or JSON input for MSI multi-program submissions.
     *
     * @return list<string>
     */
    private function extractProgramNamesInput(Request $request): array
    {
        $raw = $request->input('program_names', []);
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [$raw];
        }
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $v): string => trim((string) $v),
            $raw
        ), static fn (string $v): bool => $v !== '')));
    }

    /**
     * Check whether two uploaded files have the same filename+size or identical binary contents.
     */
    private function areUploadedFilesIdentical(UploadedFile $first, UploadedFile $second): bool
    {
        if ($first->getClientOriginalName() === $second->getClientOriginalName() && $first->getSize() === $second->getSize()) {
            return true;
        }

        $firstPath = $first->getRealPath();
        $secondPath = $second->getRealPath();
        if ($firstPath === false || $secondPath === false) {
            return false;
        }

        $sample = @file_get_contents($firstPath, false, null, 0, 512);
        if ($sample === false || trim($sample, "\0") === '') {
            return false;
        }

        return sha1_file($firstPath) === sha1_file($secondPath);
    }
}
