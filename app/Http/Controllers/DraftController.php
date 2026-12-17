<?php

namespace App\Http\Controllers;

use App\Area;
use App\Models\DataProgram;
use App\Models\Draft;
use App\Models\MasterProgram;
use App\Services\AreaContext;
use App\Services\CompanyContext;
use App\Services\DataProgramSyncService;
use App\Services\InvoiceCalculator;
use App\Services\InvoiceGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class DraftController extends Controller
{
    public function __construct(
        protected InvoiceCalculator $calculator,
        protected DataProgramSyncService $dpSyncService
    ) {}

    /**
     * Get paginated draft list with filters.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Draft::query()->with(['invoice', 'dataProgram']);

        // Search query
        $isMsi = ! app(CompanyContext::class)->isLegacy();
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search, $isMsi) {
                $q->where('dealer_code', 'like', "%{$search}%")
                    ->orWhere('dealer_name', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('cn_number', 'like', "%{$search}%")
                    ->orWhere('program_name', 'like', "%{$search}%")
                    ->orWhere('npwp_type', 'like', "%{$search}%");

                if ($isMsi) {
                    $q->orWhere('kode_bt', 'like', "%{$search}%")
                        ->orWhere('no_ref', 'like', "%{$search}%")
                        ->orWhere('dsa', 'like', "%{$search}%")
                        ->orWhere('rsm', 'like', "%{$search}%")
                        ->orWhere('region', 'like', "%{$search}%")
                        ->orWhere('item_name', 'like', "%{$search}%")
                        ->orWhere('address', 'like', "%{$search}%");
                }
            });
        }

        // Region filter
        if ($region = $request->input('region')) {
            $query->where('region', $region);
        }

        // RSM filter
        if ($rsm = $request->input('rsm')) {
            $query->where('rsm', $rsm);
        }

        // Dealer filter
        if ($dealer = $request->input('dealer')) {
            $query->where(function ($q) use ($dealer) {
                $q->where('dealer_code', $dealer)
                    ->orWhere('dealer_name', 'like', "%{$dealer}%");
            });
        }

        // Program filter
        if ($program = $request->input('program')) {
            $query->where('program_name', 'like', "%{$program}%");
        }

        // Invoice type filter (DSA / NPS FL)
        if ($type = $request->input('invoice_type')) {
            $query->where('invoice_type', $type);
        }

        // Status filter (ready, error, invoiced)
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        // Date filter
        if ($date = $request->input('date')) {
            $query->where('invoice_date', $date);
        }

        $readyIds = (clone $query)
            ->where('status', 'ready')
            ->orderByDesc('id')
            ->pluck('id')
            ->values();

        $perPage = min((int) $request->input('per_page', 15), 100);
        $drafts = $query->orderByDesc('id')->paginate($perPage);

        $programOptions = Draft::query()
            ->whereNotNull('program_name')
            ->where('program_name', '!=', '')
            ->distinct()
            ->orderBy('program_name')
            ->pluck('program_name')
            ->values();

        return response()->json([
            ...$drafts->toArray(),
            'ready_ids' => $readyIds,
            'ready_count' => $readyIds->count(),
            'filter_options' => [
                'programs' => $programOptions,
            ],
        ]);
    }

    /**
     * Get draft details with calculation comparison.
     */
    public function show($id): JsonResponse
    {
        $draft = Draft::with('invoice')->findOrFail($id);
        $comparison = $this->calculator->compare($draft);

        return response()->json([
            'draft' => $draft,
            'comparison' => $comparison,
        ]);
    }

    /**
     * Re-validate calculation against business rules.
     */
    public function validateDraft($id): JsonResponse
    {
        $draft = Draft::findOrFail($id);
        $comparison = $this->calculator->compare($draft);

        $notes = $draft->validation_notes ?? [];
        $notes['comparison'] = $comparison['fields'];
        $notes['is_matched'] = $comparison['is_matched'];
        $notes['calculated'] = $comparison['calculated'];

        // If invoice_type is invalid, keep error
        $invType = strtoupper(trim((string) $draft->invoice_type));
        if (! in_array($invType, ['DSA', 'NPS FL', 'REGULAR', 'REGULER'], true)) {
            $draft->status = 'error';
        } elseif ($draft->status !== 'invoiced') {
            $draft->status = 'ready';
        }

        $draft->validation_notes = $notes;
        $draft->save();

        return response()->json([
            'message' => 'Validasi berhasil dijalankan.',
            'draft' => $draft->load('invoice'),
            'comparison' => $comparison,
        ]);
    }

    /**
     * Store a manually created draft invoice.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'area' => ['nullable', Rule::in(array_column(Area::forCompany(), 'value'))],
            'dealer_name' => ['required', 'string', 'max:255'],
            'dealer_code' => ['nullable', 'string', 'max:100'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'max:100'],
            'kode_bt' => ['nullable', 'string', 'max:100'],
            'rsm' => ['nullable', 'string', 'max:100'],
            'real_qty' => ['nullable', 'numeric', 'min:0'],
            'npwp' => ['nullable', 'string', 'max:50'],
            'npwp_name' => ['nullable', 'string', 'max:255'],
            'npwp_type' => ['nullable', 'string', 'max:50'],
            'pph_type' => ['nullable', 'string', 'max:50'],
            'support_amount' => ['required', 'numeric', 'min:0'],
            'program_name' => ['required', 'string', 'max:255'],
            'program_code' => ['nullable', 'string', 'max:100'],
            'program_period' => ['nullable', 'string', 'max:100'],
            // No CN dipakai sebagai nomor invoice
            'cn_number' => ['required', 'string', 'max:100', Rule::unique('drafts', 'cn_number')->where('company_id', app(CompanyContext::class)->id()), Rule::unique('invoices', 'invoice_number')->where('company_id', app(CompanyContext::class)->id())],
            'no_ref' => ['nullable', 'string', 'max:100'],
            'invoice_date' => ['nullable', 'date'],
            'invoice_type' => ['nullable', 'string', 'max:50'],
            'dpp' => ['nullable', 'numeric'],
            'dpp_lain' => ['nullable', 'numeric'],
            'ppn' => ['nullable', 'numeric'],
            'pph' => ['nullable', 'numeric'],
            'netpay' => ['nullable', 'numeric'],
            'address' => ['nullable', 'string'],
            'email' => ['nullable', 'string', 'max:255'],
            'whatsapp' => ['nullable', 'string', 'max:50'],
            'item_code' => ['nullable', 'string', 'max:100'],
            'item_name' => ['nullable', 'string', 'max:255'],
            'ref_note' => ['nullable', 'string'],
        ], [
            'cn_number.required' => 'No CN wajib diisi karena dipakai sebagai nomor invoice.',
            'cn_number.unique' => 'No CN :input sudah dipakai draft atau invoice lain.',
        ]);

        $supportAmount = (float) $validated['support_amount'];
        $pphType = $validated['pph_type'] ?? 'BADAN';
        $npwpType = $validated['npwp_type'] ?? 'BADAN';
        $fallbackType = ! app(CompanyContext::class)->isLegacy() ? 'REGULAR' : 'NPS FL';
        $invoiceType = strtoupper(trim((string) ($validated['invoice_type'] ?? $fallbackType)));
        if (! in_array($invoiceType, ['DSA', 'NPS FL', 'REGULAR'], true)) {
            $invoiceType = $fallbackType;
        }

        // Draft masuk ke area halaman Draft yang sedang dibuka (default Jawa Barat)
        $draftArea = $validated['area'] ?? app(AreaContext::class)->resolve()->value;

        // Resolve program code (e.g. "PROGRAM 345") from Master Program when not supplied
        $validated['program_code'] = MasterProgram::normalizeCode($validated['program_code'] ?? null)
            ?? MasterProgram::where('name', trim($validated['program_name']))->value('code');

        // Calculate tax via InvoiceCalculator
        $calcResult = $this->calculator->calculateFromValues($supportAmount, $pphType, $npwpType);

        // Accept user-specified values if provided, otherwise fallback to calculator
        $dpp = array_key_exists('dpp', $validated) && $validated['dpp'] !== null ? (float) $validated['dpp'] : $calcResult['dpp'];
        $dppLain = array_key_exists('dpp_lain', $validated) && $validated['dpp_lain'] !== null ? (float) $validated['dpp_lain'] : $calcResult['dpp_lain'];
        $ppn = array_key_exists('ppn', $validated) && $validated['ppn'] !== null ? (float) $validated['ppn'] : $calcResult['ppn'];
        $pph = array_key_exists('pph', $validated) && $validated['pph'] !== null ? (float) $validated['pph'] : $calcResult['pph'];
        $netpay = array_key_exists('netpay', $validated) && $validated['netpay'] !== null ? (float) $validated['netpay'] : $calcResult['netpay'];

        $comparison = [
            'dpp' => ['excel' => $dpp, 'system' => $calcResult['dpp'], 'diff' => abs($dpp - $calcResult['dpp']), 'status' => abs($dpp - $calcResult['dpp']) <= 1 ? 'MATCH' : 'DIFFERENT'],
            'dpp_lain' => ['excel' => $dppLain, 'system' => $calcResult['dpp_lain'], 'diff' => abs($dppLain - $calcResult['dpp_lain']), 'status' => abs($dppLain - $calcResult['dpp_lain']) <= 1 ? 'MATCH' : 'DIFFERENT'],
            'ppn' => ['excel' => $ppn, 'system' => $calcResult['ppn'], 'diff' => abs($ppn - $calcResult['ppn']), 'status' => abs($ppn - $calcResult['ppn']) <= 1 ? 'MATCH' : 'DIFFERENT'],
            'pph' => ['excel' => $pph, 'system' => $calcResult['pph'], 'diff' => abs($pph - $calcResult['pph']), 'status' => abs($pph - $calcResult['pph']) <= 1 ? 'MATCH' : 'DIFFERENT'],
            'netpay' => ['excel' => $netpay, 'system' => $calcResult['netpay'], 'diff' => abs($netpay - $calcResult['netpay']), 'status' => abs($netpay - $calcResult['netpay']) <= 1 ? 'MATCH' : 'DIFFERENT'],
        ];

        // Sequential number
        $maxId = Draft::max('id') ?? 0;
        $no = (string) ($maxId + 1);

        $draftData = array_merge($validated, [
            'no' => $no,
            'area' => $draftArea,
            'real_qty' => $validated['real_qty'] ?? 1,
            'npwp_type' => $npwpType,
            'pph_type' => $pphType,
            'invoice_type' => $invoiceType,
            'invoice_date' => $validated['invoice_date'] ?? now()->toDateString(),
            'dpp' => $dpp,
            'dpp_lain' => $dppLain,
            'ppn' => $ppn,
            'pph' => $pph,
            'netpay' => $netpay,
            'status' => 'ready',
            'validation_notes' => [
                'is_matched' => true,
                'comparison' => $comparison,
                'calculated' => $calcResult,
                'errors' => [],
            ],
        ]);

        $draft = Draft::create($draftData);

        return response()->json([
            'success' => true,
            'message' => 'Draft invoice berhasil ditambahkan. Generate invoice terlebih dahulu agar data otomatis dikirim ke Data Program.',
            'data' => $draft->load(['invoice', 'dataProgram']),
        ], 201);
    }

    /**
     * Update a draft invoice (including switching tax category e.g. PKP -> BONUS or BADAN -> PRIBADI),
     * re-validate formula comparison, return status to Ready for optional invoice regeneration,
     * and sync linked invoice / PDF / Data Program if the draft was already invoiced.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $draft = Draft::with(['invoice', 'dataProgram'])->findOrFail($id);
        $companyId = app(CompanyContext::class)->id();
        $isLegacy = app(CompanyContext::class)->isLegacy();

        $cnRules = $isLegacy
            ? ['nullable', 'string', 'max:100']
            : [
                'sometimes',
                'required',
                'string',
                'max:100',
                Rule::unique('drafts', 'cn_number')->where('company_id', $companyId)->ignore($draft->id),
                Rule::unique('invoices', 'invoice_number')->where('company_id', $companyId)->ignore($draft->invoice?->id),
            ];

        $validated = $request->validate([
            'cn_number' => $cnRules,
            'no_ref' => ['nullable', 'string', 'max:100'],
            'dealer_name' => ['sometimes', 'required', 'string', 'max:255'],
            'dealer_code' => ['nullable', 'string', 'max:100'],
            'kode_bt' => ['nullable', 'string', 'max:100'],
            'region' => ['nullable', 'string', 'max:100'],
            'dsa' => ['nullable', 'string', 'max:150'],
            'rsm' => ['nullable', 'string', 'max:150'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'npwp' => ['nullable', 'string', 'max:100'],
            'npwp_name' => ['nullable', 'string', 'max:255'],
            'npwp_type' => ['nullable', 'string', 'max:50'],
            'pph_type' => ['nullable', 'string', 'max:50'],
            'support_amount' => ['nullable', 'numeric', 'min:0'],
            'dpp' => ['nullable', 'numeric', 'min:0'],
            'dpp_lain' => ['nullable', 'numeric', 'min:0'],
            'ppn' => ['nullable', 'numeric', 'min:0'],
            'pph' => ['nullable', 'numeric', 'min:0'],
            'netpay' => ['nullable', 'numeric', 'min:0'],
            'program_name' => ['nullable', 'string', 'max:255'],
            'program_code' => ['nullable', 'string', 'max:100'],
            'program_period' => ['nullable', 'string', 'max:100'],
            'invoice_date' => ['nullable', 'string', 'max:50'],
            'invoice_type' => ['nullable', 'string', 'max:50'],
            'item_name' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string'],
            'email' => ['nullable', 'string', 'max:255'],
            'whatsapp' => ['nullable', 'string', 'max:100'],
            'ref_note' => ['nullable', 'string'],
            'recalculate' => ['nullable', 'boolean'],
        ], [
            'cn_number.required' => 'No CN wajib diisi karena dipakai sebagai nomor invoice.',
            'cn_number.unique' => 'No CN :input sudah dipakai draft atau invoice lain.',
            'dealer_name.required' => 'Nama dealer wajib diisi.',
        ]);

        $fallbackType = $isLegacy ? 'NPS FL' : 'REGULAR';
        $invoiceType = strtoupper(trim((string) ($validated['invoice_type'] ?? $draft->invoice_type ?? $fallbackType)));
        if ($invoiceType === 'REGULER') {
            $invoiceType = 'REGULAR';
        }
        if (! in_array($invoiceType, ['DSA', 'NPS FL', 'REGULAR'], true)) {
            $invoiceType = $draft->invoice_type ?: $fallbackType;
        }

        $resolved = $this->calculator->resolveUpdatedTaxValues(
            $validated,
            [
                'npwp_type' => $draft->npwp_type,
                'pph_type' => $draft->pph_type,
                'support_amount' => $draft->support_amount,
                'dpp' => $draft->dpp,
                'dpp_lain' => $draft->dpp_lain,
                'ppn' => $draft->ppn,
                'pph' => $draft->pph,
                'netpay' => $draft->netpay,
            ],
            $isLegacy,
            $request->hasAny(['dpp', 'dpp_lain', 'ppn', 'pph', 'netpay'])
        );

        $programName = array_key_exists('program_name', $validated) ? $validated['program_name'] : $draft->program_name;
        $programCode = array_key_exists('program_code', $validated)
            ? (MasterProgram::normalizeCode($validated['program_code']) ?? $validated['program_code'])
            : ($draft->program_code ?: ($programName ? MasterProgram::where('name', trim((string) $programName))->value('code') : null));

        $previousCn = trim((string) $draft->cn_number);
        $previousNoRef = trim((string) $draft->no_ref);
        $wasInvoiced = $draft->status === 'invoiced' || $draft->invoice !== null;

        DB::transaction(function () use ($draft, $validated, $resolved, $invoiceType, $programName, $programCode, $previousCn, $previousNoRef): void {
            $draft->fill([
                'cn_number' => array_key_exists('cn_number', $validated) ? $validated['cn_number'] : $draft->cn_number,
                'no_ref' => array_key_exists('no_ref', $validated) ? $validated['no_ref'] : $draft->no_ref,
                'dealer_name' => $validated['dealer_name'] ?? $draft->dealer_name,
                'dealer_code' => array_key_exists('dealer_code', $validated) ? $validated['dealer_code'] : $draft->dealer_code,
                'kode_bt' => array_key_exists('kode_bt', $validated) ? $validated['kode_bt'] : $draft->kode_bt,
                'region' => array_key_exists('region', $validated) ? $validated['region'] : $draft->region,
                'dsa' => array_key_exists('dsa', $validated) ? $validated['dsa'] : $draft->dsa,
                'rsm' => array_key_exists('rsm', $validated) ? $validated['rsm'] : $draft->rsm,
                'customer_name' => array_key_exists('customer_name', $validated) && filled($validated['customer_name']) ? $validated['customer_name'] : $draft->customer_name,
                'npwp' => array_key_exists('npwp', $validated) ? $validated['npwp'] : $draft->npwp,
                'npwp_name' => array_key_exists('npwp_name', $validated) ? $validated['npwp_name'] : $draft->npwp_name,
                'npwp_type' => $resolved['npwp_type'],
                'pph_type' => $resolved['pph_type'],
                'support_amount' => $resolved['support_amount'],
                'dpp' => $resolved['dpp'],
                'dpp_lain' => $resolved['dpp_lain'],
                'ppn' => $resolved['ppn'],
                'pph' => $resolved['pph'],
                'netpay' => $resolved['netpay'],
                'program_name' => $programName,
                'program_code' => $programCode,
                'program_period' => array_key_exists('program_period', $validated) ? $validated['program_period'] : $draft->program_period,
                'invoice_date' => array_key_exists('invoice_date', $validated) ? $validated['invoice_date'] : $draft->invoice_date,
                'invoice_type' => $invoiceType,
                'item_name' => array_key_exists('item_name', $validated) ? $validated['item_name'] : $draft->item_name,
                'address' => array_key_exists('address', $validated) ? $validated['address'] : $draft->address,
                'email' => array_key_exists('email', $validated) ? $validated['email'] : $draft->email,
                'whatsapp' => array_key_exists('whatsapp', $validated) ? $validated['whatsapp'] : $draft->whatsapp,
                'ref_note' => array_key_exists('ref_note', $validated) ? $validated['ref_note'] : $draft->ref_note,
            ]);

            $comparison = $this->calculator->compare($draft);
            $notes = is_array($draft->validation_notes) ? $draft->validation_notes : [];
            $notes['comparison'] = $comparison['fields'];
            $notes['is_matched'] = $comparison['is_matched'];
            $notes['calculated'] = $comparison['calculated'];
            $notes['errors'] = [];
            $draft->validation_notes = $notes;

            // Kembalikan ke status 'ready' setelah edit (termasuk saat ganti Jenis NPWP) agar user bisa generate ulang invoice
            $draft->status = 'ready';

            $draft->save();

            // Bila draft sudah diterbitkan ke invoice, ikut perbarui invoice & Data Program terkait
            if ($draft->invoice) {
                $draft->invoice->update([
                    'invoice_number' => $draft->cn_number ?: $draft->invoice->invoice_number,
                    'cn_number' => $draft->cn_number ?: $draft->invoice->cn_number,
                    'no_ref' => $draft->no_ref,
                    'invoice_date' => $draft->invoice_date ?: $draft->invoice->invoice_date,
                    'invoice_type' => $invoiceType,
                    'dealer_name' => $draft->dealer_name,
                    'dealer_code' => $draft->dealer_code,
                    'dsa' => $draft->dsa,
                    'rsm' => $draft->rsm,
                    'customer_name' => $draft->customer_name ?: $draft->invoice->customer_name,
                    'npwp' => $draft->npwp,
                    'npwp_name' => $draft->npwp_name,
                    'npwp_type' => $draft->npwp_type,
                    'pph_type' => $draft->pph_type,
                    'support_amount' => $draft->support_amount,
                    'dpp' => $draft->dpp,
                    'dpp_lain' => $draft->dpp_lain,
                    'ppn' => $draft->ppn,
                    'pph' => $draft->pph,
                    'netpay' => $draft->netpay,
                    'item_name' => $draft->item_name,
                    'address' => $draft->address,
                    'program_name' => $draft->program_name,
                    'program_period' => $draft->program_period,
                    'ref_note' => $draft->ref_note,
                    'email' => $draft->email,
                    'whatsapp' => $draft->whatsapp,
                ]);
            }

            DataProgram::withoutGlobalScopes(['area', 'brand', 'company'])
                ->when($draft->company_id, fn ($q) => $q->where('company_id', $draft->company_id))
                ->where(fn ($q) => $q->where('draft_id', $draft->id)->orWhere('row_hash', sprintf('draft_%d', $draft->id)))
                ->get()
                ->each(function (DataProgram $dp) use ($draft, $previousCn, $previousNoRef): void {
                    $dpUpdates = [
                        'dealer_name' => $draft->dealer_name,
                        'kode_bt' => $draft->kode_bt ?: $draft->dealer_code,
                        'id_gs' => $draft->dealer_code,
                        'region' => $draft->region ?: $dp->region,
                        'program' => $draft->program_code ?: $dp->program,
                        'program_name' => $draft->program_name,
                        'periode' => $draft->program_period,
                        'npwp' => $draft->npwp,
                        'nama_npwp' => $draft->npwp_name,
                        'wajib_pajak' => $draft->npwp_type ?: $dp->wajib_pajak,
                        'trf_pph' => $draft->pph_type ?: $dp->trf_pph,
                        'incentive' => (float) $draft->support_amount,
                        'dpp' => (float) $draft->dpp,
                        'dpp_lain' => (float) $draft->dpp_lain,
                        'ppn' => (float) $draft->ppn,
                        'nilai_pph' => (float) $draft->pph,
                        'net_pay' => (float) $draft->netpay,
                        'noted' => $draft->ref_note,
                    ];

                    $remarkUpper = strtoupper(trim((string) $dp->msi_remark_ii));
                    if (in_array($remarkUpper, ['PKP', 'NON PKP', 'NON-PKP', 'PKP PRIBADI', 'PRIBADI PKP', 'NON PKP BADAN', 'NON-PKP BADAN', 'BADAN NON PKP', 'BONUS', 'REFUND'], true) && filled($draft->npwp_type)) {
                        $dpUpdates['msi_remark_ii'] = $draft->npwp_type;
                    }

                    if ((int) $draft->company_id !== 1) {
                        $dpUpdates = array_merge($dpUpdates, DataProgram::msiDraftReferenceUpdates($dp, $draft->cn_number, $draft->no_ref, $previousCn, $previousNoRef));
                        if (! DataProgram::isBlankReference($dp->noted)) {
                            unset($dpUpdates['noted']);
                        } elseif (DataProgram::isBlankReference($dpUpdates['noted'])) {
                            $reffnote = $this->dpSyncService->findDealerForDraft($draft)?->reffnote;
                            if (filled($reffnote)) {
                                $dpUpdates['noted'] = trim((string) $reffnote);
                            }
                        }
                    }

                    $dp->update($dpUpdates);
                });
        });

        if ($draft->invoice) {
            try {
                $pdfPath = app(InvoiceGenerator::class)->renderAndSavePdf($draft->invoice->fresh());
                $draft->invoice->update(['pdf_path' => $pdfPath]);
            } catch (\Throwable $e) {
                Log::warning("Gagal memperbarui PDF Invoice #{$draft->invoice->id} setelah edit Draft #{$draft->id}: {$e->getMessage()}");
            }
        }

        $freshDraft = $draft->fresh(['invoice', 'dataProgram']);

        return response()->json([
            'success' => true,
            'message' => $wasInvoiced
                ? 'Draft invoice berhasil diperbarui. Status dikembalikan ke Ready agar bisa di-generate ulang menjadi invoice.'
                : 'Draft invoice berhasil diperbarui.',
            'draft' => $freshDraft,
            'data' => $freshDraft,
            'comparison' => $this->calculator->compare($freshDraft),
        ]);
    }

    /**
     * Delete a draft invoice.
     */
    public function destroy($id): JsonResponse
    {
        $draft = Draft::with('invoice')->findOrFail($id);

        if ($draft->invoice) {
            return response()->json([
                'success' => false,
                'message' => 'Draft tidak dapat dihapus karena sudah diterbitkan menjadi invoice.',
            ], 422);
        }

        $draft->delete();

        return response()->json([
            'success' => true,
            'message' => 'Draft invoice berhasil dihapus.',
        ]);
    }

    /**
     * Delete multiple draft invoices at once (MSI only). Drafts that already have a linked invoice are skipped.
     */
    public function destroyBatch(Request $request): JsonResponse
    {
        abort_if(app(CompanyContext::class)->isLegacy(), 403, 'Fitur hapus massal draft hanya tersedia untuk PT Media Selular Indonesia (MSI).');

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', Rule::exists('drafts', 'id')->where('company_id', app(CompanyContext::class)->id())],
        ]);

        $drafts = Draft::with('invoice')->whereIn('id', $validated['ids'])->get();
        $deletableIds = $drafts->filter(fn (Draft $draft): bool => $draft->invoice === null)->pluck('id')->all();
        $skippedCount = $drafts->count() - count($deletableIds);

        if ($deletableIds === []) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada draft terpilih yang dapat dihapus karena semua sudah diterbitkan menjadi invoice.',
            ], 422);
        }

        DB::transaction(function () use ($deletableIds): void {
            Draft::whereIn('id', $deletableIds)->delete();
        });

        $deletedCount = count($deletableIds);
        $message = $skippedCount > 0
            ? "{$deletedCount} draft invoice berhasil dihapus ({$skippedCount} dilewati karena sudah memiliki invoice)."
            : "{$deletedCount} draft invoice berhasil dihapus.";

        return response()->json([
            'success' => true,
            'deleted_count' => $deletedCount,
            'skipped_count' => $skippedCount,
            'message' => $message,
        ]);
    }

    /**
     * Push a single draft to Data Program & Google Spreadsheet.
     */
    public function pushToDataProgram(int $id): JsonResponse
    {
        $draft = Draft::with('invoice')->findOrFail($id);

        if ($draft->status !== 'invoiced' && ! $draft->invoice) {
            return response()->json([
                'success' => false,
                'message' => 'Generate invoice terlebih dahulu sebelum mengirim draft ke Data Program.',
            ], 422);
        }

        $result = $this->dpSyncService->syncDraftToDataProgram($draft, true);

        return response()->json([
            'success' => true,
            'message' => 'Draft invoice berhasil dikirim ke Data Program & Google Spreadsheet.',
            'data_program' => $result['data_program'],
            'sheet_push' => $result['sheet_push'],
        ]);
    }

    /**
     * Push a batch of drafts to Data Program & Google Spreadsheet.
     */
    public function pushBatchToDataProgram(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', Rule::exists('drafts', 'id')->where('company_id', app(CompanyContext::class)->id())],
        ]);

        $drafts = Draft::whereIn('id', $validated['ids'])
            ->where(fn ($q) => $q->where('status', 'invoiced')->orWhereHas('invoice'))
            ->get();

        if ($drafts->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada draft terpilih yang sudah di-generate invoice-nya.',
            ], 422);
        }

        $syncedCount = 0;
        $dataPrograms = [];

        foreach ($drafts as $draft) {
            $res = $this->dpSyncService->syncDraftToDataProgram($draft, false);
            if ($res['success']) {
                $syncedCount++;
                $dataPrograms[] = $res['data_program'];
            }
        }

        $sheetPushResult = null;
        if (! empty($dataPrograms)) {
            try {
                $sheetPushResult = $this->dpSyncService->pushDraftsToSpreadsheet($dataPrograms);
            } catch (\Throwable $e) {
                Log::warning('Batch push drafts to spreadsheet failed: '.$e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'count' => $syncedCount,
            'message' => sprintf(
                'Berhasil mengirim %d draft ke Data Program%s.',
                $syncedCount,
                $sheetPushResult && ($sheetPushResult['success'] ?? false) ? ' dan Google Spreadsheet' : ''
            ),
            'sheet_push' => $sheetPushResult,
        ]);
    }
}
