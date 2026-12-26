<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateInvoicePdfsJob;
use App\Jobs\SendInvoiceBatchJob;
use App\Mail\InvoiceMail;
use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\EmailAccount;
use App\Models\EmailLog;
use App\Models\GoogleToken;
use App\Models\Invoice;
use App\Models\ProgramSubmission;
use App\Models\TelemarketingContact;
use App\Models\WhatsAppLog;
use App\Services\AreaContext;
use App\Services\BrandContext;
use App\Services\CompanyContext;
use App\Services\CustomerLookupService;
use App\Services\DataProgramSyncService;
use App\Services\GoogleMailService;
use App\Services\InvoiceBatchSendService;
use App\Services\InvoiceGenerator;
use App\Services\InvoiceRegionSender;
use App\Services\WhatsAppService;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceController extends Controller
{
    public function __construct(
        protected InvoiceGenerator $generator,
        protected WhatsAppService $whatsAppService,
        protected GoogleMailService $googleMailService,
        protected DataProgramSyncService $dpSyncService,
        protected InvoiceBatchSendService $batchSendService
    ) {}

    /**
     * Delete an invoice, its associated Data Program record, and return draft status to ready.
     */
    public function destroy(int $id): JsonResponse
    {
        $record = Invoice::findOrFail($id);
        DB::transaction(function () use ($record): void {
            if ($record->draft_id) {
                DataProgram::withoutGlobalScopes(['area', 'brand'])
                    ->where(function ($q) use ($record) {
                        $q->where('draft_id', $record->draft_id)
                            ->orWhere('row_hash', sprintf('draft_%d', $record->draft_id));
                        if (! empty($record->invoice_number)) {
                            $q->orWhere('cn', $record->invoice_number);
                        }
                    })
                    ->delete();
            } elseif (! empty($record->invoice_number)) {
                DataProgram::withoutGlobalScopes(['area', 'brand'])->where('cn', $record->invoice_number)->delete();
            }

            $record->draft?->update(['status' => 'ready']);
            $record->delete();
        });

        return response()->json(['success' => true, 'message' => 'Invoice dan data program terkait berhasil dihapus.']);
    }

    /**
     * Delete multiple invoices, associated Data Program records, and return draft statuses to ready.
     */
    public function destroyBatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', Rule::exists('invoices', 'id')->where('company_id', app(CompanyContext::class)->id())],
        ]);

        $count = count($validated['ids']);

        DB::transaction(function () use ($validated): void {
            $invoices = Invoice::whereIn('id', $validated['ids'])->get();
            $draftIds = [];
            $rowHashes = [];
            $cnNumbers = [];

            foreach ($invoices as $inv) {
                if ($inv->draft_id) {
                    $draftIds[] = $inv->draft_id;
                    $rowHashes[] = sprintf('draft_%d', $inv->draft_id);
                }
                if (! empty($inv->invoice_number)) {
                    $cnNumbers[] = $inv->invoice_number;
                }
            }

            if (! empty($draftIds) || ! empty($cnNumbers)) {
                DataProgram::withoutGlobalScopes(['area', 'brand'])
                    ->where(function ($q) use ($draftIds, $rowHashes, $cnNumbers) {
                        $hasCondition = false;
                        if (! empty($draftIds)) {
                            $q->whereIn('draft_id', $draftIds);
                            $hasCondition = true;
                        }
                        if (! empty($rowHashes)) {
                            $hasCondition ? $q->orWhereIn('row_hash', $rowHashes) : $q->whereIn('row_hash', $rowHashes);
                            $hasCondition = true;
                        }
                        if (! empty($cnNumbers)) {
                            $hasCondition ? $q->orWhereIn('cn', $cnNumbers) : $q->whereIn('cn', $cnNumbers);
                        }
                    })
                    ->delete();
            }

            if (! empty($draftIds)) {
                Draft::withoutGlobalScopes(['area', 'brand'])->whereIn('id', $draftIds)->update(['status' => 'ready']);
            }

            Invoice::whereIn('id', $validated['ids'])->delete();
        });

        return response()->json([
            'success' => true,
            'message' => "Berhasil menghapus {$count} invoice beserta data di Data Program.",
            'deleted_count' => $count,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = Invoice::query()->with('draft');
        $this->applyIndexFilters($query, $request);

        $matchingRows = (clone $query)
            ->orderByDesc('id')
            ->get(['id', 'status', 'email_sent_at', 'whatsapp_sent_at']);

        $matchingIds = $matchingRows->pluck('id')->values();
        $unsentIds = $matchingRows
            ->filter(fn (Invoice $inv): bool => $inv->status !== 'sent' && ($inv->email_sent_at === null || $inv->whatsapp_sent_at === null))
            ->pluck('id')
            ->values();
        $sentIds = $matchingIds->diff($unsentIds)->values();
        $unuploadedIds = (clone $query)
            ->whereNotUploadedToForm()
            ->orderByDesc('id')
            ->pluck('id')
            ->values();

        $perPage = min((int) $request->input('per_page', 15), 100);
        $invoices = $query->orderByDesc('id')->paginate($perPage);

        $collection = $invoices->getCollection();
        if ($collection->isNotEmpty()) {
            $kodeBts = $collection->map(fn (Invoice $i) => $i->dealer_code ?: $i->draft?->kode_bt)->filter()->unique()->all();
            $programNames = $collection->pluck('program_name')->filter()->unique()->all();
            $invNumbers = $collection->pluck('invoice_number')->filter()->unique()->all();
            $draftIds = $collection->pluck('draft_id')->filter()->unique()->all();

            $uploadedSubmissions = ProgramSubmission::withoutGlobalScopes(['area', 'brand'])
                ->whereIn('id_real', $kodeBts)
                ->whereIn('program_name', $programNames)
                ->where(fn ($q) => $q->whereNotNull('credit_note_url')->orWhereNotNull('agreement_url'))
                ->get(['id_real', 'program_name'])
                ->mapWithKeys(fn ($s) => ["{$s->id_real}|{$s->program_name}" => true])
                ->all();

            $uploadedDpCns = DataProgram::withoutGlobalScopes(['area', 'brand'])
                ->where(function ($q) use ($invNumbers, $draftIds) {
                    $q->whereIn('cn', $invNumbers);
                    if (! empty($draftIds)) {
                        $q->orWhereIn('draft_id', $draftIds);
                    }
                })
                ->where(function ($q) {
                    $q->where(fn ($sub) => $sub->where('cek_dokumen', '!=', 'BELUM MATCH TEST')->whereNotNull('cek_dokumen'))
                        ->orWhere(fn ($sub) => $sub->whereNotNull('cn')->where('cn', 'like', 'http%'))
                        ->orWhere(fn ($sub) => $sub->whereNotNull('agrement')->where('agrement', 'like', 'http%'));
                })
                ->pluck('cn')
                ->flip()
                ->all();

            $collection->each(function (Invoice $inv) use ($uploadedSubmissions, $uploadedDpCns) {
                $kodeBt = $inv->dealer_code ?: $inv->draft?->kode_bt;
                $key = "{$kodeBt}|{$inv->program_name}";
                $isUploaded = isset($uploadedSubmissions[$key]) || isset($uploadedDpCns[$inv->invoice_number]);
                $inv->setAttribute('is_uploaded_to_form', $isUploaded);
            });
        }

        // Email tujuan untuk dialog kirim: email draft, atau email toko di Master Dealer bila draft kosong
        $invoices->getCollection()->each->append('recipient_email');

        $programOptions = Invoice::query()
            ->whereNotNull('program_name')
            ->where('program_name', '!=', '')
            ->distinct()
            ->orderBy('program_name')
            ->pluck('program_name')
            ->values();

        return response()->json([
            ...$invoices->toArray(),
            'matching_ids' => $matchingIds,
            'unsent_ids' => $unsentIds,
            'sent_ids' => $sentIds,
            'unuploaded_ids' => $unuploadedIds,
            'unsent_count' => $unsentIds->count(),
            'filter_options' => [
                'programs' => $programOptions,
            ],
        ]);
    }

    /**
     * Invoice detail.
     */
    public function show($id): JsonResponse
    {
        $invoice = Invoice::with('draft')->findOrFail($id)->append('recipient_email');

        return response()->json($invoice);
    }

    /**
     * Get list of standard Bill To options.
     */
    public function billToOptions(): JsonResponse
    {
        return response()->json(CustomerLookupService::getBillToOptions());
    }

    /**
     * Get list of active sender email accounts for dropdown.
     */
    public function emailAccounts(): JsonResponse
    {
        $defaultList = app(CompanyContext::class)->isLegacy() ? [
            [
                'name' => 'Rebate. MSI',
                'email' => 'ade@mediaselulerindonesia.com',
                'is_default' => true,
                'is_active' => true,
            ],
            [
                'name' => 'Program CS',
                'email' => 'admin.scm@completeselular.com',
                'is_default' => false,
                'is_active' => true,
            ],
            [
                'name' => 'Program MSI',
                'email' => 'admin.scm@mediaselulerindonesia.com',
                'is_default' => false,
                'is_active' => true,
            ],
            [
                'name' => 'Program SMI',
                'email' => 'admin.scm@satumediaindonesia.com',
                'is_default' => false,
                'is_active' => true,
            ],
            [
                'name' => 'Program Top',
                'email' => 'admin.scm@topselular.com',
                'is_default' => false,
                'is_active' => true,
            ],
        ] : [
            [
                'name' => 'Rebate. MSI',
                'email' => 'ade@mediaselulerindonesia.com',
                'is_default' => true,
                'is_active' => true,
            ],
            [
                'name' => 'Program MSI',
                'email' => 'admin.scm@mediaselulerindonesia.com',
                'is_default' => false,
                'is_active' => true,
            ],
        ];

        try {
            if (Schema::hasTable('email_accounts')) {
                // Auto-seed default accounts if table is empty (e.g. fresh production)
                if (EmailAccount::count() === 0) {
                    foreach ($defaultList as $acc) {
                        EmailAccount::create($acc);
                    }
                }

                // If Google account is connected, ensure it exists in email_accounts
                $googleToken = GoogleToken::latest()->first();
                if ($googleToken && ! empty($googleToken->account_email)) {
                    $existing = EmailAccount::where('email', $googleToken->account_email)->first();
                    if ($existing) {
                        if (! $existing->is_active) {
                            $existing->update(['is_active' => true]);
                        }
                    } else {
                        EmailAccount::create([
                            'name' => 'Google Workspace',
                            'email' => $googleToken->account_email,
                            'is_default' => false,
                            'is_active' => true,
                        ]);
                    }
                }

                $accounts = EmailAccount::where('is_active', true)
                    ->orderByDesc('is_default')
                    ->orderBy('id')
                    ->get(['id', 'name', 'email', 'is_default']);

                if ($accounts->isNotEmpty()) {
                    return response()->json([
                        'data' => $accounts,
                    ]);
                }
            }
        } catch (\Throwable) {
            // Fallback gracefully below
        }

        $fallback = array_map(function ($acc, $idx) {
            return [
                'id' => $idx + 1,
                'name' => $acc['name'],
                'email' => $acc['email'],
                'is_default' => $acc['is_default'],
            ];
        }, $defaultList, array_keys($defaultList));

        return response()->json([
            'data' => $fallback,
        ]);
    }

    /**
     * Resolve active email sender account.
     */
    protected function resolveSender(?int $senderId = null): EmailAccount
    {
        if ($senderId) {
            $sender = EmailAccount::where('id', $senderId)->where('is_active', true)->first();
            if ($sender) {
                return $sender;
            }
        }

        $defaultSender = EmailAccount::where('is_default', true)->where('is_active', true)->first();
        if ($defaultSender) {
            return $defaultSender;
        }

        $activeSender = EmailAccount::where('is_active', true)->first();
        if ($activeSender) {
            return $activeSender;
        }

        return new EmailAccount([
            'id' => 0,
            'name' => 'Rebate. MSI',
            'email' => 'ade@mediaselularindonesia.com',
            'is_default' => true,
            'is_active' => true,
        ]);
    }

    /**
     * Generate invoice from Draft.
     */
    public function generate(Request $request, $draftId): JsonResponse
    {
        $draft = Draft::findOrFail($draftId);
        $billTo = $request->input('bill_to');

        try {
            $invoice = $this->generator->generate($draft, $billTo);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $dpResult = null;
        try {
            $dpResult = $this->dpSyncService->syncDraftToDataProgram($draft->refresh(), true);
        } catch (\Throwable $e) {
            Log::warning('Auto sync invoiced draft to data program failed: '.$e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => "Invoice {$invoice->invoice_number} berhasil dibuat.".($dpResult ? ' Data otomatis dikirim ke Data Program.' : ' Namun gagal mengirim ke Data Program.'),
            'invoice' => $invoice,
            'data_program_sync' => $dpResult,
        ]);
    }

    /**
     * Generate invoices for all ready drafts (bulk generate).
     */
    public function generateAll(Request $request): JsonResponse
    {
        set_time_limit(300);

        $query = Draft::where('status', 'ready');
        $billTo = $request->input('bill_to');

        if ($request->has('ids') && is_array($request->input('ids')) && count($request->input('ids')) > 0) {
            $query->whereIn('id', $request->input('ids'));
        }

        $drafts = $query->get();

        if ($drafts->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada draft dengan status Ready untuk diterbitkan.',
                'generated_count' => 0,
            ], 422);
        }

        $billToData = CustomerLookupService::getBillTo($billTo);
        $cnNumbers = $drafts->pluck('cn_number')->map(fn ($cn) => trim((string) $cn))->filter()->unique()->values();
        $usedInvoiceNumbers = [];
        foreach ($cnNumbers->chunk(400) as $cnChunk) {
            foreach (Invoice::withoutGlobalScopes(['area', 'brand'])->whereIn('invoice_number', $cnChunk->all())->pluck('invoice_number') as $existingCn) {
                $usedInvoiceNumbers[trim((string) $existingCn)] = true;
            }
        }

        $missingSalesDrafts = $drafts->filter(fn (Draft $d): bool => empty($d->dsa));
        $dealerCodes = $missingSalesDrafts->flatMap(fn (Draft $d): array => array_filter([
            $d->kode_bt,
            Dealer::normalizeKodeBt($d->kode_bt),
            $d->dealer_code,
            Dealer::normalizeKodeBt($d->dealer_code),
        ]))->unique()->values();
        $preloadedDealers = collect();
        foreach ($dealerCodes->chunk(400) as $codeChunk) {
            $codes = $codeChunk->all();
            $preloadedDealers = $preloadedDealers->merge(
                Dealer::withoutGlobalScopes(['area', 'brand'])
                    ->where(fn (Builder $q) => $q->whereIn('kode_bt', $codes)->orWhereIn('id_realme', $codes))
                    ->get(['id', 'brand', 'kode_bt', 'id_realme', 'sales_person'])
            );
        }

        $successCount = 0;
        $failedCount = 0;
        $errors = [];
        $generatedDrafts = [];
        $generatedInvoiceIds = [];

        foreach ($drafts as $draft) {
            try {
                // PDF batch di-render di queue agar ratusan draft langsung selesai tanpa timeout HTTP
                $invoice = $this->generator->generate($draft, $billTo, renderPdf: false, preloaded: [
                    'bill_to' => $billToData,
                    'dealers' => $preloadedDealers,
                    'used_invoice_numbers' => $usedInvoiceNumbers,
                ]);
                $usedInvoiceNumbers[$invoice->invoice_number] = true;
                $draft->forceFill(['status' => 'invoiced'])->syncOriginalAttribute('status');
                $generatedInvoiceIds[] = $invoice->id;
                $generatedDrafts[] = $draft;
                $successCount++;
            } catch (Exception $e) {
                $failedCount++;
                $errors[] = "Draft #{$draft->id} ({$draft->dealer_name}): {$e->getMessage()}";
            }
        }

        $dataPrograms = $this->dpSyncService->syncDraftsToDataProgram($generatedDrafts, true);

        if ($generatedInvoiceIds !== []) {
            $companyId = app(CompanyContext::class)->id();
            foreach (array_chunk($generatedInvoiceIds, 25) as $chunk) {
                GenerateInvoicePdfsJob::dispatch($chunk, $companyId);
            }
        }

        $message = "Berhasil menerbitkan {$successCount} invoice.";
        if ($dataPrograms !== []) {
            $message .= ' '.count($dataPrograms).' data otomatis dikirim ke Data Program.';
        }
        if ($failedCount > 0) {
            $message .= " {$failedCount} draft gagal diproses.";
        }

        return response()->json([
            'success' => $successCount > 0,
            'message' => $message,
            'generated_count' => $successCount,
            'failed_count' => $failedCount,
            'errors' => $errors,
        ]);
    }

    /**
     * HTML Preview of the invoice (using exact same Blade PDF template).
     */
    public function preview($id)
    {
        $invoice = Invoice::with('draft')->findOrFail($id);

        return view($invoice->templateView(), ['invoice' => $invoice]);
    }

    /**
     * Download generated invoices as a ZIP archive grouped into folders by Region.
     */
    public function downloadZip(Request $request): Response|JsonResponse
    {
        $query = Invoice::query()->with(['draft', 'company']);

        $rawIds = $request->input('ids');
        $ids = is_array($rawIds)
            ? array_filter(array_map('intval', $rawIds))
            : (is_string($rawIds) && trim($rawIds) !== ''
                ? array_filter(array_map('intval', explode(',', $rawIds)))
                : []);

        if ($ids !== []) {
            $query->whereIn('id', $ids);
        } else {
            $this->applyIndexFilters($query, $request);
        }

        $invoices = $query->orderBy('id')->get();

        if ($invoices->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada invoice yang dapat diunduh.',
            ], 422);
        }

        $companySlug = Company::query()->whereKey(app(CompanyContext::class)->id())->value('slug') ?: 'invoice';
        $filename = sprintf('invoices-%s-per-region-%s.zip', Str::slug($companySlug), now()->format('Ymd-His'));

        return response($this->generator->renderZipByRegion($invoices), 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * Apply the index page search & filter criteria consistently for listing and ZIP downloads.
     */
    private function applyIndexFilters(Builder $query, Request $request): void
    {
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('dealer_code', 'like', "%{$search}%")
                    ->orWhere('dealer_name', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('cn_number', 'like', "%{$search}%")
                    ->orWhere('program_name', 'like', "%{$search}%")
                    ->orWhereHas('draft', fn ($d) => $d->where('kode_bt', 'like', "%{$search}%")->orWhere('program_name', 'like', "%{$search}%"));
            });
        }

        if ($program = trim((string) $request->input('program'))) {
            $query->where(function ($q) use ($program): void {
                $q->where('program_name', $program)
                    ->orWhereHas('draft', fn ($d) => $d->where('program_name', $program));
            });
        }

        if ($type = $request->input('invoice_type')) {
            $query->where('invoice_type', $type);
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($uploadStatus = $request->input('upload_status')) {
            if ($uploadStatus === 'uploaded' || $uploadStatus === 'yes') {
                $query->whereUploadedToForm();
            } elseif ($uploadStatus === 'unuploaded' || $uploadStatus === 'no') {
                $query->whereNotUploadedToForm();
            }
        }

        if ($date = $request->input('date')) {
            $query->where('invoice_date', $date);
        }
    }

    /**
     * Download or stream PDF.
     */
    public function downloadPdf($id)
    {
        $invoice = Invoice::with(['draft', 'company'])->findOrFail($id);
        $this->generator->storedOrRenderedPdf($invoice);

        return Storage::disk('public')->download(
            $invoice->pdf_path,
            "{$invoice->invoice_number}.pdf"
        );
    }

    /**
     * Serve a generated region invoice ZIP archive directly through Laravel so WhatsApp delivery does not rely on the storage symlink.
     */
    public function downloadRegionArchive(string $filename): StreamedResponse
    {
        $path = 'invoices/regions/'.basename($filename);
        abort_unless(Storage::disk('public')->exists($path), 404);

        return Storage::disk('public')->download($path, basename($filename), [
            'Content-Type' => 'application/zip',
        ]);
    }

    /**
     * Send invoice notification via Email and/or WhatsApp.
     */
    public function sendEmail(Request $request, $id): JsonResponse
    {
        $invoice = Invoice::with('draft')->findOrFail($id);
        $wasAlreadySent = (bool) ($invoice->email_sent_at || $invoice->whatsapp_sent_at);

        // Email dari draft dulu; bila kosong, ambil email toko dari Master Dealer
        $emails = Invoice::emailAddresses($request->input('email') ?: $invoice->dealerEmail());
        $email = implode(', ', $emails);
        $rawWhatsapp = $request->input('whatsapp') ?: ($invoice->whatsapp ?? $invoice->draft?->whatsapp);
        $whatsapp = $this->whatsAppService->formatPhone($rawWhatsapp);

        $hasValidEmail = $emails !== [];
        $hasValidWhatsapp = ! empty($whatsapp);

        if (! $hasValidEmail && ! $hasValidWhatsapp) {
            return response()->json([
                'success' => false,
                'message' => 'Alamat email atau nomor WhatsApp yang valid belum tersedia.',
            ], 422);
        }

        // Only validate/resolve email sender when an email will actually be sent
        $sender = null;
        if ($hasValidEmail) {
            if ($request->filled('sender_id')) {
                $senderCheck = EmailAccount::where('id', $request->input('sender_id'))->where('is_active', true)->first();
                if (! $senderCheck) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Akun pengirim tidak valid atau tidak aktif.',
                    ], 422);
                }
                $sender = $senderCheck;
            } else {
                $sender = $this->resolveSender();
            }
        }

        $sentChannels = [];
        $failedChannels = [];
        $updates = [];

        // 1. Send Email if recipient email is available
        if ($hasValidEmail) {
            try {
                $subject = $request->input('subject');
                $customMessage = $request->input('message');
                $cc = (array) $request->input('cc', []);

                if ($this->googleMailService->isConnected()) {
                    $this->googleMailService->sendInvoiceMail(
                        invoice: $invoice,
                        sender: $sender,
                        to: $email,
                        cc: $cc,
                        subject: $subject,
                        customMessage: $customMessage
                    );
                } else {
                    Mail::to($emails)->send(new InvoiceMail(
                        invoice: $invoice,
                        senderEmail: $sender->email,
                        senderName: $sender->name,
                        customSubject: $subject,
                        customMessage: $customMessage,
                        ccEmails: $cc
                    ));
                }

                $updates['email_sent_at'] = now();
                $updates['email'] = $email;

                EmailLog::create([
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'sender_email' => $sender->email,
                    'sender_name' => $sender->name,
                    'recipient_email' => $email,
                    'status' => 'sent',
                ]);

                $sentChannels[] = "Email ({$email}) via {$sender->name}";
            } catch (Exception $e) {
                EmailLog::create([
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'sender_email' => $sender->email,
                    'sender_name' => $sender->name,
                    'recipient_email' => $email,
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                ]);

                $failedChannels[] = 'Email ('.$e->getMessage().')';
            }
        }

        // 2. Send WhatsApp if recipient phone is available
        if ($hasValidWhatsapp) {
            $waResult = $this->whatsAppService->sendInvoiceMessage($invoice, $whatsapp);
            if ($waResult['success']) {
                $updates['whatsapp_sent_at'] = now();
                $updates['whatsapp'] = $whatsapp;
                $sentChannels[] = "WhatsApp ({$whatsapp})";
            } else {
                $failedChannels[] = 'WhatsApp ('.$waResult['message'].')';
            }
        }

        if (! empty($sentChannels)) {
            $updates['status'] = 'sent';
            $invoice->update($updates);

            $actionText = $wasAlreadySent ? 'berhasil dikirim ulang ke' : 'berhasil dikirim ke';
            $msg = "Invoice {$invoice->invoice_number} {$actionText} ".implode(' & ', $sentChannels).'.';
            if (! empty($failedChannels)) {
                $msg .= ' (Gagal pada: '.implode(', ', $failedChannels).')';
            }

            return response()->json([
                'success' => true,
                'message' => $msg,
                'sent_channels' => $sentChannels,
                'failed_channels' => $failedChannels,
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Gagal mengirim invoice: '.implode('; ', $failedChannels),
        ], 500);
    }

    /**
     * Quick-send invoice to the email and WhatsApp stored in the invoice (from draft).
     * No user input required.
     */
    public function quickSendEmail($id): JsonResponse
    {
        return $this->sendEmail(new Request, $id);
    }

    /**
     * Progress and result of the latest background batch invoice delivery for the active area & brand.
     */
    public function sendStatus(AreaContext $areaContext, BrandContext $brandContext): JsonResponse
    {
        return response()->json([
            'success' => true,
            'status' => SendInvoiceBatchJob::status($areaContext->resolve()->value, $brandContext->resolve(), app(CompanyContext::class)->id()),
        ]);
    }

    /**
     * Send the selected invoices: email to each dealer, WhatsApp to telemarketing as one PDF per region.
     */
    public function sendBatch(Request $request, InvoiceRegionSender $regionSender, AreaContext $areaContext, BrandContext $brandContext): JsonResponse
    {
        $ids = $request->input('ids', []);
        if (empty($ids) || ! is_array($ids)) {
            return response()->json([
                'success' => false,
                'message' => 'Pilih setidaknya satu invoice untuk dikirim.',
            ], 422);
        }

        $resend = $request->boolean('resend', false);
        $invoices = Invoice::with('draft')->whereIn('id', $ids)->orderBy('id')->get();

        if ($invoices->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Invoice yang dipilih tidak ditemukan.',
            ], 422);
        }

        $hasUnsent = $invoices->contains(fn (Invoice $inv) => $inv->status !== 'sent' || ! $inv->email_sent_at || ! $inv->whatsapp_sent_at);
        $effectiveResend = $resend || ! $hasUnsent;
        $senderId = $request->filled('sender_id') ? (int) $request->input('sender_id') : null;

        if ($request->boolean('async')) {
            return $this->queueBatchSend($invoices, $senderId, $effectiveResend, $request, $areaContext, $brandContext);
        }

        return $this->sendInvoices($invoices, $this->resolveSender($senderId), $regionSender, resend: $effectiveResend);
    }

    /**
     * Send every unsent invoice matching active filters: email to each dealer, WhatsApp to telemarketing as one ZIP per region.
     */
    public function quickSendAll(Request $request, InvoiceRegionSender $regionSender, AreaContext $areaContext, BrandContext $brandContext): JsonResponse
    {
        $query = $this->unsentInvoices();
        $this->applyIndexFilters($query, $request);
        $invoices = $query->get();

        if ($invoices->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada invoice yang belum dikirim.',
            ], 422);
        }

        $senderId = $request->filled('sender_id') ? (int) $request->input('sender_id') : null;

        if ($request->boolean('async')) {
            return $this->queueBatchSend($invoices, $senderId, false, $request, $areaContext, $brandContext);
        }

        return $this->sendInvoices($invoices, $this->resolveSender($senderId), $regionSender, resend: false);
    }

    /**
     * Dispatch a background batch invoice delivery job for the active area & brand.
     *
     * @param  Collection<int, Invoice>  $invoices
     */
    private function queueBatchSend(Collection $invoices, ?int $senderId, bool $resend, Request $request, AreaContext $areaContext, BrandContext $brandContext): JsonResponse
    {
        $companyId = app(CompanyContext::class)->id();
        $area = $areaContext->resolve()->value;
        $brand = $brandContext->resolve();
        $startedBy = (string) ($request->user()?->email ?? '');

        if (! SendInvoiceBatchJob::start($invoices->pluck('id')->all(), $senderId, $resend, $area, $brand, $startedBy, $companyId)) {
            return response()->json([
                'success' => false,
                'message' => 'Pengiriman batch invoice sebelumnya masih berjalan. Tunggu sampai selesai, lalu coba lagi.',
                'status' => SendInvoiceBatchJob::status($area, $brand, $companyId),
            ], 409);
        }

        return response()->json([
            'success' => true,
            'queued' => true,
            'message' => "Pengiriman {$invoices->count()} invoice sedang diproses di background.",
            'status' => SendInvoiceBatchJob::status($area, $brand, $companyId),
        ], 202);
    }

    /**
     * Invoices not sent yet (no email or no WhatsApp sent so far), in the order they were generated.
     *
     * @return Builder<Invoice>
     */
    private function unsentInvoices(): Builder
    {
        return Invoice::with('draft')
            ->where(fn (Builder $q) => $q->whereNull('email_sent_at')->orWhereNull('whatsapp_sent_at'))
            ->where('status', '!=', 'sent')
            ->orderBy('id');
    }

    /**
     * Email each invoice to its dealer (the draft's Email), and WhatsApp the invoices to telemarketing: the invoices of
     * one region with the same telemarketing number go together as one ZIP, one invoice per page. A channel already
     * sent for an invoice is skipped unless $resend is true.
     *
     * @param  Collection<int, Invoice>  $invoices
     */
    private function sendInvoices(Collection $invoices, EmailAccount $sender, InvoiceRegionSender $regionSender, bool $resend = false): JsonResponse
    {
        @set_time_limit(0);

        $result = $this->batchSendService->send($invoices, $sender, resend: $resend);

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'sent' => $result['sent'],
            'failed' => $result['failed'],
            'whatsapp_files' => $result['whatsapp_files'],
        ], $result['success'] ? 200 : 422);
    }

    /**
     * Send WhatsApp upload reminder to telemarketing for a single invoice.
     */
    public function remindUpload(Request $request, $id): JsonResponse
    {
        $invoice = Invoice::with('draft')->findOrFail($id);

        $result = $this->whatsAppService->sendInvoiceUploadReminderToTelemarketing($invoice, $request->input('phone'));

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Pengingat upload dokumen untuk invoice {$invoice->invoice_number} berhasil dikirim ke WhatsApp Telemarketing.",
            'provider_id' => $result['provider_id'] ?? null,
        ]);
    }

    /**
     * Send batch WhatsApp upload reminder to telemarketing per region for selected invoices.
     */
    public function remindUploadBatch(Request $request): JsonResponse
    {
        $ids = $request->input('ids', []);
        if (empty($ids) || ! is_array($ids)) {
            return response()->json([
                'success' => false,
                'message' => 'Pilih setidaknya satu invoice untuk diingatkan.',
            ], 422);
        }

        $invoices = Invoice::with('draft')->whereIn('id', $ids)->get();
        if ($invoices->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Invoice tidak ditemukan.',
            ], 422);
        }

        $groups = [];
        $withoutPhone = [];

        foreach ($invoices as $invoice) {
            $dealer = $invoice->dealer();
            $region = strtoupper(trim((string) ($invoice->draft?->region ?: $dealer?->region))) ?: 'TANPA REGION';
            $contact = empty($dealer?->telemarketing_phone)
                ? TelemarketingContact::forRegion($region, $invoice->brand, $invoice->company_id ? (int) $invoice->company_id : null)
                : null;
            $phone = $this->whatsAppService->formatPhone($dealer?->telemarketing_phone ?: $contact?->whatsapp);

            if (! $phone) {
                $withoutPhone[] = $invoice->invoice_number;

                continue;
            }

            $key = "{$region}|{$phone}";
            $groups[$key] ??= [
                'region' => $region,
                'phone' => $phone,
                'name' => trim((string) ($dealer?->telemarketing ?: $contact?->name)) ?: null,
                'invoices' => collect(),
            ];
            $groups[$key]['invoices']->push($invoice);
        }

        $sentCount = 0;
        $failedCount = 0;
        $fileResults = [];

        foreach ($groups as $group) {
            $uploadUrl = $group['invoices']->first()->documentUploadUrl();
            $text = $this->whatsAppService->buildRegionUploadReminderMessage($group['region'], $group['name'], $group['invoices'], $uploadUrl);
            $clientRef = 'REMIND-UP-REG-'.Str::slug($group['region']).'-'.now()->format('His');

            $res = $this->whatsAppService->sendTextMessage($group['phone'], $text, $clientRef);

            foreach ($group['invoices'] as $inv) {
                WhatsAppLog::create([
                    'invoice_id' => $inv->id,
                    'invoice_number' => $inv->invoice_number,
                    'recipient_phone' => $group['phone'],
                    'status' => $res['success'] ? 'sent' : 'failed',
                    'provider_status' => $res['provider_status'] ?? ($res['success'] ? 'queued' : 'failed'),
                    'provider_message_id' => $res['provider_id'] ?? null,
                    'message_id' => $res['message_id'] ?? null,
                    'error_message' => $res['success'] ? null : $res['message'],
                ]);
            }

            if ($res['success']) {
                $sentCount += $group['invoices']->count();
            } else {
                $failedCount += $group['invoices']->count();
            }

            $fileResults[] = [
                'region' => $group['region'],
                'phone' => $group['phone'],
                'count' => $group['invoices']->count(),
                'success' => $res['success'],
                'message' => $res['message'],
            ];
        }

        $parts = [];
        if ($sentCount > 0) {
            $parts[] = "Pengingat berhasil dikirim untuk {$sentCount} invoice.";
        }
        if ($failedCount > 0) {
            $parts[] = "Gagal mengirim pengingat untuk {$failedCount} invoice.";
        }
        if (! empty($withoutPhone)) {
            $parts[] = 'Nomor WA telemarketing belum ada di Master Dealer untuk: '.implode(', ', array_slice($withoutPhone, 0, 5)).(count($withoutPhone) > 5 ? '…' : '').'.';
        }

        return response()->json([
            'success' => $sentCount > 0,
            'message' => implode(' ', $parts),
            'sent' => $sentCount,
            'failed' => $failedCount,
            'results' => $fileResults,
        ], $sentCount > 0 ? 200 : 422);
    }

    /**
     * Email an invoice to its dealer (via Gmail API when connected), recorded in the email history.
     *
     * @param  list<string>  $emails
     */
    private function emailInvoice(Invoice $invoice, EmailAccount $sender, array $emails): bool
    {
        $email = implode(', ', $emails);

        try {
            if ($this->googleMailService->isConnected()) {
                $this->googleMailService->sendInvoiceMail(invoice: $invoice, sender: $sender, to: $email);
            } else {
                Mail::to($emails)->send(new InvoiceMail(invoice: $invoice, senderEmail: $sender->email, senderName: $sender->name));
            }

            $error = null;
        } catch (Exception $e) {
            $error = $e->getMessage();
        }

        EmailLog::create([
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'sender_email' => $sender->email,
            'sender_name' => $sender->name,
            'recipient_email' => $email,
            'status' => $error === null ? 'sent' : 'failed',
            'error_message' => $error,
        ]);

        return $error === null;
    }

    /**
     * A short list of invoice numbers for a message: the first five, then how many more.
     *
     * @param  list<string>  $invoiceNumbers
     */
    private function invoiceNumberList(array $invoiceNumbers): string
    {
        $more = count($invoiceNumbers) - 5;

        return implode(', ', array_slice($invoiceNumbers, 0, 5)).($more > 0 ? " dan {$more} lainnya" : '');
    }

    /**
     * WhatsApp sending history with gateway delivery tracking.
     */
    public function whatsAppLogs(Request $request): JsonResponse
    {
        $perPage = min((int) $request->input('per_page', 20), 100);

        $logs = WhatsAppLog::with('invoice:id,invoice_number,dealer_name,invoice_type')
            ->when($request->input('date'), fn ($q, $d) => $q->whereDate('created_at', $d))
            ->when($request->input('status'), function ($q, $s): void {
                if (in_array($s, ['queued', 'delivered', 'read'], true)) {
                    $q->where('provider_status', $s);
                } else {
                    $q->where('status', $s);
                }
            })
            ->when($request->input('search'), function ($q, $s): void {
                $q->where(function ($sub) use ($s): void {
                    $sub->where('invoice_number', 'like', "%{$s}%")
                        ->orWhere('recipient_phone', 'like', "%{$s}%")
                        ->orWhere('provider_message_id', 'like', "%{$s}%")
                        ->orWhere('message_id', 'like', "%{$s}%")
                        ->orWhereHas('invoice', fn ($inv) => $inv->where('dealer_name', 'like', "%{$s}%"));
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($logs);
    }

    /**
     * Check live delivery status for a single WhatsApp log against WAGHub.
     */
    public function checkWhatsAppLogStatus(int|string $id): JsonResponse
    {
        $log = WhatsAppLog::with('invoice:id,invoice_number,dealer_name,invoice_type')->findOrFail($id);
        $result = $this->whatsAppService->syncLogStatus($log);

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'data' => $result['log']->load('invoice:id,invoice_number,dealer_name,invoice_type'),
        ], $result['success'] ? 200 : 422);
    }

    /**
     * Check live delivery status for selected or recent pending WhatsApp logs (up to 20).
     */
    public function checkWhatsAppLogsBatch(Request $request): JsonResponse
    {
        $ids = array_values(array_filter((array) $request->input('ids', [])));
        $query = WhatsAppLog::with('invoice:id,invoice_number,dealer_name,invoice_type')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($ids !== []) {
            $query->whereIn('id', array_slice($ids, 0, 20));
        } else {
            $query->where('status', 'sent')
                ->where(function ($q): void {
                    $q->whereNull('provider_status')
                        ->orWhereIn('provider_status', ['queued', 'pending', 'sent']);
                })
                ->limit(10);
        }

        $logs = $query->get();
        if ($logs->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada log WhatsApp yang perlu dicek statusnya.',
            ], 422);
        }

        $checked = 0;
        $updated = 0;
        $lastMessage = '';
        foreach ($logs as $log) {
            $checked++;
            $res = $this->whatsAppService->syncLogStatus($log);
            $lastMessage = $res['message'];
            if ($res['success']) {
                $updated++;
            }
        }

        return response()->json([
            'success' => $updated > 0,
            'message' => $updated > 0
                ? "Berhasil memeriksa {$updated} dari {$checked} log WhatsApp."
                : ($lastMessage ?: 'Status gateway belum tersedia untuk log yang dipilih.'),
            'checked' => $checked,
            'updated' => $updated,
        ], $updated > 0 ? 200 : 422);
    }

    /**
     * Receive WAGHub delivery status webhook callbacks.
     */
    public function whatsAppStatusWebhook(Request $request): JsonResponse
    {
        $updated = $this->whatsAppService->applyStatusWebhook($request->all());

        return response()->json([
            'success' => true,
            'updated' => $updated,
        ]);
    }

    /**
     * Email sending history, grouped by date.
     */
    public function emailLogs(Request $request): JsonResponse
    {
        $perPage = min((int) $request->input('per_page', 20), 100);

        $logs = EmailLog::with('invoice:id,invoice_number,dealer_name,invoice_type')
            ->when($request->input('date'), fn ($q, $d) => $q->whereDate('created_at', $d))
            ->when($request->input('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->input('search'), function ($q, $s) {
                $q->where(function ($sub) use ($s) {
                    $sub->where('invoice_number', 'like', "%{$s}%")
                        ->orWhere('recipient_email', 'like', "%{$s}%");
                });
            })
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return response()->json($logs);
    }
}
