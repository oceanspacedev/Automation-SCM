<?php

namespace App\Http\Controllers;

use App\Models\DataProgram;
use App\Models\ProgramApprovalLog;
use App\Models\ProgramSubmission;
use App\Models\TeamContact;
use App\Services\DataProgramSyncService;
use App\Services\ProgramApprovalFlow;
use App\Services\ProgramDocumentStorage;
use App\Services\ProgramReconciliationService;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProgramClaimConfirmationController extends Controller
{
    /**
     * What each Data Program link may do: telemarketing records the dealer's choice (cut, transfer or postpone), AR
     * cuts (or postpones the cut), the SCM team confirms a transfer, the tax team saves the tax check.
     *
     * @var array<string, list<string>>
     */
    private const ROLE_ACTIONS = [
        'telemarketing' => ['setuju', 'setuju_transfer', 'tunda'],
        'ar' => ['potong', 'tunda'],
        'scm' => ['transfer'],
        'pajak' => ['cek_pajak', 'kembalikan_ke_ar', 'tolak_pajak'],
    ];

    /**
     * The approval stages (ProgramApprovalFlow) in which each action may run: the dealer's choice only before the claim
     * is settled, the cut only while AR is waiting, the transfer only while SCM is waiting, the tax check once settled.
     *
     * @var array<string, list<string>>
     */
    private const ACTION_STAGES = [
        'setuju' => ['waiting_tax', 'waiting_telemarketing', 'waiting_approval', 'postponed', 'approved', 'awaiting_transfer'],
        'setuju_transfer' => ['waiting_tax', 'waiting_telemarketing', 'waiting_approval', 'postponed', 'approved', 'awaiting_transfer'],
        'tunda' => ['waiting_tax', 'waiting_telemarketing', 'waiting_approval', 'postponed', 'approved', 'awaiting_transfer'],
        'potong' => ['approved'],
        'transfer' => ['awaiting_transfer'],
        'cek_pajak' => ['waiting_tax', 'waiting_telemarketing', 'cut', 'tax_checked'],
        'kembalikan_ke_ar' => ['cut', 'tax_checked'],
        'tolak_pajak' => ['waiting_tax'],
    ];

    public function __construct(
        protected WhatsAppService $waService,
        protected DataProgramSyncService $dpSyncService,
        protected ProgramReconciliationService $reconciliationService
    ) {}

    /**
     * Handle AR and Telemarketing confirmation click via secure signed URL for ProgramSubmission (Form Program).
     */
    public function confirm(Request $request, int|string $id): View
    {
        if (! $request->hasValidSignature()) {
            abort(403, 'Tautan konfirmasi tidak valid atau sudah kedaluwarsa (berlaku '.WhatsAppService::CONFIRM_LINK_DAYS.' hari). Silakan minta kirim ulang notifikasi ke WhatsApp Anda.');
        }

        $submission = ProgramSubmission::findOrFail($id);

        $role = $request->query('role') ?? $request->input('role');
        if (! $role) {
            $role = ($submission->status_potong_ar === 'DEALER SETUJU (PROSES AR)' || $request->query('action') === 'potong' || $request->input('action') === 'potong')
                ? 'ar'
                : 'telemarketing';
        }

        // Handle POST submission from interactive confirmation page
        if ($request->isMethod('post')) {
            $action = $request->input('action') ?? $request->query('action', 'setuju');
            $arNotification = null;
            $scmCutNotification = null;
            $scmManagerCutNotification = null;
            $telemarketingCutNotification = null;
            $telemarketingRejectNotification = null;
            $taxNotification = null;

            if ($action === 'setuju') {
                $submission->update([
                    'status_potong_ar' => 'DEALER SETUJU (PROSES AR)',
                ]);

                // Estafet Otomatis: Kirim notifikasi WA ke Tim AR
                try {
                    $arNotification = $this->waService->sendProgramClaimNotificationToAr($submission);
                    if (! ($arNotification['success'] ?? false)) {
                        Log::warning("Gagal auto-forward WA ke AR untuk submission ID {$submission->id}: ".($arNotification['message'] ?? 'Unknown error'));
                    } else {
                        Log::info("Berhasil auto-forward WA ke AR untuk submission ID {$submission->id}: ".($arNotification['message'] ?? ''));
                    }
                } catch (\Throwable $e) {
                    Log::warning("Gagal auto-forward WA ke AR untuk submission ID {$submission->id}: ".$e->getMessage());
                    $arNotification = [
                        'success' => false,
                        'message' => $e->getMessage(),
                    ];
                }

                // Cari dan sinkronkan DataProgram yang cocok jika ada
                $matchingDp = $this->reconciliationService->dataProgramForSubmission($submission);
                if ($matchingDp) {
                    $matchingDp->update(['status_potong_ar' => 'DEALER SETUJU (PROSES AR)']);
                    $this->pushDpToSpreadsheet($matchingDp);
                }
                ProgramApprovalLog::record($matchingDp, ProgramApprovalLog::APPROVED, actor: $this->linkActor($role), submission: $submission);
                ProgramApprovalLog::record($matchingDp, ProgramApprovalLog::AR_NOTIFIED, (bool) ($arNotification['success'] ?? false),
                    actor: ProgramApprovalLog::AUTOMATIC, recipient: ProgramApprovalLog::arRecipient($matchingDp), note: $arNotification['message'] ?? null, submission: $submission);
            } elseif ($action === 'potong') {
                $todayDate = date('n/j/Y');
                $submission->update([
                    'status_potong_purchase' => 'SUDAH POTONG',
                    'status_potong_ar' => 'DONE',
                    'tgl_potong_tf' => $todayDate,
                ]);

                $matchingDp = $this->reconciliationService->dataProgramForSubmission($submission);
                if ($matchingDp) {
                    $updateData = [
                        'status_potong_purchase' => 'SUDAH POTONG',
                        'status_potong_ar' => 'DONE',
                        'tgl_potong_tf' => $todayDate,
                    ];
                    if (empty($matchingDp->cn) && ! empty($submission->credit_note_file)) {
                        $updateData['cn'] = $submission->credit_note_file;
                    }
                    if (empty($matchingDp->agrement) && ! empty($submission->agreement_file)) {
                        $updateData['agrement'] = $submission->agreement_file;
                    }
                    if (empty($matchingDp->cek_fp) && ! empty($submission->tax_invoice_file)) {
                        $updateData['cek_fp'] = $submission->tax_invoice_file;
                    }
                    $matchingDp->update($updateData);
                    $this->pushDpToSpreadsheet($matchingDp);
                }
                ProgramApprovalLog::record($matchingDp, ProgramApprovalLog::CUT, actor: $this->linkActor($role), submission: $submission);
                $scmCutNotification = $matchingDp ? $this->notifyScmCut($matchingDp) : null;
                $scmManagerCutNotification = $matchingDp ? $this->notifyManagerScmCut($matchingDp) : null;
                $telemarketingCutNotification = $matchingDp ? $this->notifyTelemarketingCut($matchingDp) : null;
                $taxNotification = $matchingDp ? $this->notifyTaxTeam($matchingDp) : null;
            } elseif ($action === 'tunda') {
                $submission->update([
                    'status_potong_ar' => 'PENDING DEALER',
                ]);

                $matchingDp = $this->reconciliationService->dataProgramForSubmission($submission);
                if ($matchingDp) {
                    $matchingDp->update(['status_potong_ar' => 'PENDING DEALER']);
                    $this->pushDpToSpreadsheet($matchingDp);
                }
                ProgramApprovalLog::record($matchingDp, ProgramApprovalLog::POSTPONED, actor: $this->linkActor($role), submission: $submission);
            }

            return view('program_submissions.confirmed', [
                'submission' => $submission->fresh(),
                'action' => $action,
                'role' => $role,
                'arNotification' => $arNotification,
                'scmCutNotification' => $scmCutNotification,
                'scmManagerCutNotification' => $scmManagerCutNotification,
                'telemarketingCutNotification' => $telemarketingCutNotification,
                'taxNotification' => $taxNotification,
            ]);
        }

        // GET request: Display landing page with action buttons
        return view('program_submissions.confirm', [
            'submission' => $submission,
            'role' => $role,
        ]);
    }

    /**
     * Handle AR, Telemarketing and Tim Pajak confirmation click via secure signed URL for DataProgram.
     */
    public function confirmDataProgram(Request $request, int|string $id): View
    {
        if (! $request->hasValidSignature()) {
            abort(403, 'Tautan konfirmasi tidak valid atau sudah kedaluwarsa (berlaku '.WhatsAppService::CONFIRM_LINK_DAYS.' hari). Silakan minta kirim ulang notifikasi ke WhatsApp Anda.');
        }

        $dp = DataProgram::findOrFail($id);

        // Peran hanya dari tautan yang ditandatangani; tautan lama tanpa peran ditebak dari status (AR atau telemarketing)
        $role = $request->query('role');
        if (! $role) {
            $role = ($dp->status_potong_ar === 'DEALER SETUJU (PROSES AR)' || $request->query('action') === 'potong')
                ? 'ar'
                : 'telemarketing';
        }
        $stage = app(ProgramApprovalFlow::class)->stage($dp);

        // Handle POST submission from interactive confirmation page
        if ($request->isMethod('post')) {
            $action = $request->input('action') ?? $request->query('action', 'setuju');
            $arNotification = null;
            $telemarketingNotification = null;
            $scmCutNotification = null;
            $scmManagerCutNotification = null;
            $telemarketingCutNotification = null;
            $telemarketingRejectNotification = null;
            $taxNotification = null;
            $apNotification = null;
            $scmNotification = null;
            $scmTransferNotification = null;
            $wasSettledBeforeTaxCheck = in_array($stage, ['cut', 'tax_checked'], true);
            $alreadyTaxChecked = $dp->tax_checked_at !== null || ! in_array(trim((string) $dp->cek_pajak_tarif), ['', '-'], true);

            // Tiap tautan hanya untuk aksi perannya (potong / transfer dipilih telemarketing, transfer dikonfirmasi SCM)
            if (! in_array($action, self::ROLE_ACTIONS[$role] ?? [], true)) {
                abort(403, 'Aksi ini tidak tersedia untuk tautan ini.');
            }

            // Tautan lama tidak boleh memproses klaim yang sudah selesai atau dialihkan (mis. dipotong sekaligus ditransfer)
            if (! in_array($stage, self::ACTION_STAGES[$action], true)) {
                abort(409, 'Klaim ini sudah diproses atau dialihkan, jadi aksi ini tidak bisa dijalankan lagi.');
            }

            if ($action === 'setuju_transfer') {
                // Dealer memilih ditransfer: rekening & KTP/NPWP pemilik rekening diisi telemarketing, lalu diteruskan ke Tim SCM (tanpa AR)
                $validated = $request->validate([
                    'ktp_npwp' => [Rule::requiredIf(! $this->reconciliationService->isValidUrl($dp->cek_evidance)), 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
                    'bank' => ['required', 'string', 'max:100', 'regex:/[\pL\pN]/u'],
                    'norek' => ['required', 'string', 'max:100', 'regex:/^[\d\s.\-]+$/', function (string $attribute, mixed $value, \Closure $fail) {
                        if (strlen(preg_replace('/\D/', '', (string) $value)) < 5) {
                            $fail('No. rekening minimal 5 angka.');
                        }
                    }],
                    'namrek' => ['required', 'string', 'max:255', 'regex:/[\pL\pN]/u'],
                ], [
                    'bank.required' => 'Nama bank wajib diisi.',
                    'bank.regex' => 'Nama bank wajib diisi.',
                    'norek.required' => 'No. rekening wajib diisi.',
                    'norek.regex' => 'No. rekening hanya boleh berisi angka.',
                    'namrek.required' => 'Nama pemilik rekening wajib diisi.',
                    'namrek.regex' => 'Nama pemilik rekening wajib diisi.',
                    'ktp_npwp.required' => 'Foto KTP atau NPWP pemilik rekening wajib diunggah.',
                    'ktp_npwp.mimes' => 'KTP / NPWP harus berupa PDF atau gambar (JPG, PNG, WEBP).',
                    'ktp_npwp.max' => 'Ukuran file KTP / NPWP maksimal 15 MB.',
                    'ktp_npwp.uploaded' => 'File KTP / NPWP gagal diunggah. Coba lagi.',
                ]);

                $dp->update([
                    'status_potong_ar' => DataProgram::TRANSFER_APPROVED,
                    'tf_status' => 'TF',
                    'bank' => trim($validated['bank']),
                    'norek' => trim($validated['norek']),
                    'namrek' => trim($validated['namrek']),
                    // KTP / NPWP masuk ke kolom Evid
                    'cek_evidance' => $request->hasFile('ktp_npwp')
                        ? app(ProgramDocumentStorage::class)->store($request->file('ktp_npwp'), 'KTP_NPWP', (string) $dp->dealer_name, (string) ($dp->program_name ?: $dp->program))
                        : $dp->cek_evidance,
                ]);
                ProgramApprovalLog::record($dp, ProgramApprovalLog::TRANSFER_APPROVED, actor: $this->linkActor($role),
                    note: "Transfer ke {$dp->bank} {$dp->norek} a.n. {$dp->namrek}");

                $this->pushDpToSpreadsheet($dp);

                // Estafet Otomatis: Tim SCM mentransfer ke rekening dealer
                $scmTransferNotification = $this->notifyScmTransfer($dp);
            } elseif ($action === 'transfer') {
                $validated = $request->validate([
                    'no_pembayaran' => ['required', 'string', 'max:255'],
                    'bukti_transfer' => [Rule::requiredIf(! $this->reconciliationService->isValidUrl($dp->program_2)), 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
                ], [
                    'no_pembayaran.required' => 'No. referensi transfer wajib diisi sebelum menyelesaikan transfer.',
                    'no_pembayaran.max' => 'No. referensi transfer maksimal 255 karakter.',
                    'bukti_transfer.required' => 'Bukti transfer wajib diunggah sebelum menyelesaikan transfer.',
                    'bukti_transfer.mimes' => 'Bukti transfer harus berupa PDF atau gambar (JPG, PNG, WEBP).',
                    'bukti_transfer.max' => 'Ukuran file bukti transfer maksimal 15 MB.',
                    'bukti_transfer.uploaded' => 'File bukti transfer gagal diunggah. Coba lagi.',
                ]);

                $dp->update([
                    'status_potong_purchase' => DataProgram::DONE_TRANSFER,
                    'status_potong_ar' => DataProgram::DONE_TRANSFER,
                    'tgl_potong_tf' => date('n/j/Y'),
                    'no_pembayaran' => trim($validated['no_pembayaran']),
                    // Bukti transfer masuk ke kolom Program 2
                    'program_2' => $request->hasFile('bukti_transfer')
                        ? app(ProgramDocumentStorage::class)->store($request->file('bukti_transfer'), 'BUKTI_TF', (string) $dp->dealer_name, (string) ($dp->program_name ?: $dp->program))
                        : $dp->program_2,
                ]);
                ProgramApprovalLog::record($dp, ProgramApprovalLog::TRANSFERRED, actor: $this->linkActor($role), note: "No. Referensi: {$dp->no_pembayaran}");

                $this->pushDpToSpreadsheet($dp);

                // Alur setelah SCM transfer:
                // - CV TOP: info ke Manager SCM & Telemarketing, lalu terakhir hasil cek pajak ke Tim AP (atau ke Tim Pajak dulu bila belum dicek)
                // - MSI: tetap ke Tim AP & info ke Telemarketing (atau ke Tim Pajak dulu bila belum dicek)
                if ((int) $dp->company_id === 1) {
                    $scmManagerCutNotification = $this->notifyManagerScmCut($dp);
                    $telemarketingCutNotification = $this->notifyTelemarketingCut($dp);
                    if ($alreadyTaxChecked) {
                        $apNotification = $this->notifyApTeam($dp);
                    } else {
                        $taxNotification = $this->notifyTaxTeam($dp);
                    }
                } elseif ($alreadyTaxChecked) {
                    $apNotification = $this->notifyApTeam($dp);
                    $telemarketingCutNotification = $this->notifyTelemarketingCut($dp);
                } else {
                    $taxNotification = $this->notifyTaxTeam($dp);
                }
            } elseif ($action === 'setuju') {
                $dp->update([
                    'status_potong_ar' => 'DEALER SETUJU (PROSES AR)',
                    'tf_status' => 'POTONG',
                ]);
                ProgramApprovalLog::record($dp, ProgramApprovalLog::APPROVED, actor: $this->linkActor($role));

                // Estafet Otomatis: Kirim notifikasi WA ke Tim AR
                try {
                    $arNotification = $this->waService->sendDataProgramClaimNotificationToAr($dp);
                    if (! ($arNotification['success'] ?? false)) {
                        Log::warning("Gagal auto-forward WA ke AR untuk DataProgram ID {$dp->id}: ".($arNotification['message'] ?? 'Unknown error'));
                    } else {
                        Log::info("Berhasil auto-forward WA ke AR untuk DataProgram ID {$dp->id}: ".($arNotification['message'] ?? ''));
                    }
                } catch (\Throwable $e) {
                    Log::warning("Gagal auto-forward WA ke AR untuk DataProgram ID {$dp->id}: ".$e->getMessage());
                    $arNotification = [
                        'success' => false,
                        'message' => $e->getMessage(),
                    ];
                }
                ProgramApprovalLog::record($dp, ProgramApprovalLog::AR_NOTIFIED, (bool) ($arNotification['success'] ?? false),
                    actor: ProgramApprovalLog::AUTOMATIC, recipient: ProgramApprovalLog::arRecipient($dp), note: $arNotification['message'] ?? null);

                // Kirim perubahan status_potong_ar ke Google Spreadsheet
                $this->pushDpToSpreadsheet($dp);
            } elseif ($action === 'potong') {
                $isMsi = (int) $dp->company_id !== 1;
                $validated = $request->validate([
                    'no_pembayaran' => ['required', 'string', 'max:255'],
                    'tgl_potong_tf' => ['nullable', 'string', 'max:50'],
                ], [
                    'no_pembayaran.required' => ($isMsi ? 'No. Referensi CN' : 'No. Pembayaran').' wajib diisi sebelum menyelesaikan pemotongan.',
                    'no_pembayaran.max' => ($isMsi ? 'No. Referensi CN' : 'No. Pembayaran').' maksimal 255 karakter.',
                ]);

                $rawCutDate = trim((string) ($validated['tgl_potong_tf'] ?? ''));
                if ($rawCutDate !== '') {
                    $todayDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawCutDate)
                        ? Carbon::createFromFormat('Y-m-d', $rawCutDate)->format('n/j/Y')
                        : $rawCutDate;
                } else {
                    $todayDate = date('n/j/Y');
                }

                $reference = trim($validated['no_pembayaran']);
                $cutUpdate = [
                    'status_potong_purchase' => 'SUDAH POTONG',
                    'status_potong_ar' => 'DONE',
                    'tgl_potong_tf' => $todayDate,
                    'no_pembayaran' => $reference,
                ];
                if ($isMsi) {
                    $cutUpdate['msi_no_referensi_cn'] = $reference;
                }

                $dp->update($cutUpdate);
                $cutNote = $isMsi
                    ? "No. Referensi CN: {$dp->msi_no_referensi_cn} · Tgl Potong: {$dp->tgl_potong_tf}"
                    : "No. Pembayaran: {$dp->no_pembayaran}";
                ProgramApprovalLog::record($dp, ProgramApprovalLog::CUT, actor: $this->linkActor($role), note: $cutNote);

                // Kirim status SUDAH POTONG ke Google Spreadsheet
                $this->pushDpToSpreadsheet($dp);

                // Estafet otomatis setelah AR memotong:
                // 1) Info sudah potong ke Tim SCM (untuk CV TOP, atau MSI baris lama yang belum cek pajak di awal; di MSI alur baru sudah diinfokan setelah cek pajak)
                // 2) Info sudah potong ke Manager SCM & Telemarketing (CV TOP & MSI)
                // 3) Hasil cek pajak ke Tim AP bila sudah dicek Tim Pajak sebelumnya, atau ke Tim Pajak bila belum
                if (! $isMsi || ! $alreadyTaxChecked) {
                    $scmCutNotification = $this->notifyScmCut($dp);
                }
                $scmManagerCutNotification = $this->notifyManagerScmCut($dp);
                $telemarketingCutNotification = $this->notifyTelemarketingCut($dp);
                if ($alreadyTaxChecked) {
                    $apNotification = $this->notifyApTeam($dp);
                } else {
                    $taxNotification = $this->notifyTaxTeam($dp);
                }
            } elseif ($action === 'tunda') {
                $dp->update([
                    'status_potong_ar' => 'PENDING DEALER',
                ]);
                ProgramApprovalLog::record($dp, ProgramApprovalLog::POSTPONED, actor: $this->linkActor($role));

                // Kirim status PENDING DEALER ke Google Spreadsheet
                $this->pushDpToSpreadsheet($dp);
            } elseif ($action === 'cek_pajak') {
                $isMsi = (int) $dp->company_id !== 1;
                $isCvTopPkp = ! $isMsi && $this->reconciliationService->isPkp($dp);

                $validated = $request->validate([
                    'cek_ppn' => ['nullable', 'string', 'max:100'],
                    'selisih_ppn' => ['nullable', 'string', 'max:30', 'regex:/^[\s\-()Rp\d.,]*$/i'],
                    'note_ppn' => ['nullable', 'string', 'max:255'],
                    'cek_pajak_tarif' => ['required', 'string', 'max:100'],
                    'selisih' => ['nullable', 'string', 'max:30', 'regex:/^[\s\-()Rp\d.,]*$/i'],
                    'note_pph' => ['nullable', 'string', 'max:255'],
                ], [
                    'cek_ppn.max' => 'Cek PPN maksimal 100 karakter.',
                    'selisih_ppn.regex' => 'Selisih PPN hanya boleh berisi angka, mis. 0 atau -1.500.',
                    'note_ppn.max' => 'Note PPN maksimal 255 karakter.',
                    'cek_pajak_tarif.required' => 'Cek Pajak wajib diisi.',
                    'cek_pajak_tarif.max' => 'Cek Pajak maksimal 100 karakter.',
                    'selisih.regex' => 'Selisih hanya boleh berisi angka, mis. 0 atau -1.500.',
                    'note_pph.max' => 'Note PPh maksimal 255 karakter.',
                ]);

                $cekPpn = trim((string) ($validated['cek_ppn'] ?? ''));
                $selisihPpnRaw = trim((string) ($validated['selisih_ppn'] ?? ''));
                $notePpn = trim((string) ($validated['note_ppn'] ?? ''));
                $wasSettledBeforeCheck = in_array($stage, ['cut', 'tax_checked'], true);

                $taxUpdate = [
                    'cek_pajak_tarif' => trim($validated['cek_pajak_tarif']),
                    'selisih' => $this->dpSyncService->parseAmount($validated['selisih'] ?? null),
                    'note_pph' => trim((string) ($validated['note_pph'] ?? '')) ?: null,
                    'tax_checked_at' => now(),
                ];

                if ($isMsi) {
                    if ($cekPpn !== '') {
                        $taxUpdate['ket_faktur_pajak'] = $cekPpn;
                    }
                } elseif ($isCvTopPkp) {
                    $taxUpdate['cek_ppn'] = $cekPpn !== '' ? $cekPpn : null;
                    $taxUpdate['selisih_ppn'] = ($cekPpn !== '' || $selisihPpnRaw !== '')
                        ? $this->dpSyncService->parseAmount($selisihPpnRaw !== '' ? $selisihPpnRaw : null)
                        : null;
                    $taxUpdate['note_ppn'] = $notePpn !== '' ? $notePpn : null;
                }

                $dp->update($taxUpdate);

                $taxNote = implode(' · ', array_filter([
                    $isMsi && $cekPpn !== '' ? "Cek PPN: {$cekPpn}" : null,
                    $isCvTopPkp && filled($dp->cek_ppn) ? "Cek PPN: {$dp->cek_ppn}" : null,
                    $isCvTopPkp && $dp->selisih_ppn !== null ? 'Selisih PPN: '.number_format((float) $dp->selisih_ppn, 0, ',', '.') : null,
                    $isCvTopPkp && filled($dp->note_ppn) ? "Note PPN: {$dp->note_ppn}" : null,
                    "Cek PPh: {$dp->cek_pajak_tarif}",
                    'Selisih: '.number_format((float) $dp->selisih, 0, ',', '.'),
                    'Note PPh: '.($dp->note_pph ?: '-'),
                ]));
                ProgramApprovalLog::record($dp, ProgramApprovalLog::TAX_CHECKED, actor: $this->linkActor($role), note: $taxNote);

                // Khusus MSI: setelah Tim Pajak cek PPN & PPh sebelum potong/transfer, teruskan otomatis ke AR atau SCM
                if ((int) $dp->company_id !== 1 && ! $wasSettledBeforeCheck) {
                    if ($dp->isTransfer()) {
                        $dp->update([
                            'status_potong_ar' => DataProgram::TRANSFER_APPROVED,
                            'tf_status' => 'TF',
                        ]);
                        $this->pushDpToSpreadsheet($dp, withTaxCheck: true);
                        $scmTransferNotification = $this->notifyScmTransfer($dp);
                    } else {
                        $dp->update([
                            'status_potong_ar' => 'DEALER SETUJU (PROSES AR)',
                            'tf_status' => 'POTONG',
                        ]);
                        $this->pushDpToSpreadsheet($dp, withTaxCheck: true);
                        // Di MSI alur baru: setelah Tim Pajak cek PPN & PPh, infokan ke Tim SCM lalu teruskan ke Tim AR
                        $scmNotification = $this->notifyScm($dp);
                        $arNotification = $this->notifyArTeam($dp);
                    }
                } else {
                    // Kirim Cek Pajak, Selisih & Note PPh ke Google Spreadsheet
                    $this->pushDpToSpreadsheet($dp, withTaxCheck: true);

                    if ($wasSettledBeforeTaxCheck) {
                        // Baris sudah dipotong/ditransfer sebelum dicek pajak: hasil dikirim ke WA Tim AP (+ info ke Telemarketing bila transfer)
                        $apNotification = $this->notifyApTeam($dp);
                        if ($dp->isTransfer() && ! $dp->approvalLogs()->where('event', ProgramApprovalLog::TELEMARKETING_CUT_NOTIFIED)->where('success', true)->exists()) {
                            $telemarketingCutNotification = $this->notifyTelemarketingCut($dp);
                        }
                    } elseif ($dp->telemarketing_notified_at === null) {
                        // Alur baru CV TOP: setelah dicek Tim Pajak di awal, teruskan otomatis ke WA Telemarketing
                        $telemarketingNotification = $this->notifyTelemarketingTeam($dp);
                    }
                }
            } elseif ($action === 'kembalikan_ke_ar') {
                $validated = $request->validate([
                    'alasan_kembali' => ['required', 'string', 'max:500'],
                ], [
                    'alasan_kembali.required' => 'Alasan pengembalian ke AR wajib diisi.',
                    'alasan_kembali.max' => 'Alasan pengembalian maksimal 500 karakter.',
                ]);

                $alasan = trim($validated['alasan_kembali']);
                $dp->update([
                    'status_potong_purchase' => 'BISA DI POTONG',
                    'status_potong_ar' => 'DEALER SETUJU (PROSES AR)',
                    'no_pembayaran' => null,
                    ...((int) $dp->company_id !== 1 ? ['msi_no_referensi_cn' => null] : []),
                    'tgl_potong_tf' => null,
                    'tax_checked_at' => null,
                    'cek_pajak_tarif' => null,
                    'selisih' => 0,
                    'note_pph' => null,
                    'cek_ppn' => null,
                    'selisih_ppn' => null,
                    'note_ppn' => null,
                    'tax_notified_at' => null,
                    'scm_notified_at' => null,
                ]);

                ProgramApprovalLog::record(
                    $dp,
                    ProgramApprovalLog::ROLLED_BACK,
                    actor: $this->linkActor($role),
                    note: "Dikembalikan ke AR oleh Tim Pajak. Alasan: {$alasan}"
                );

                $this->pushDpToSpreadsheet($dp, withTaxCheck: true);
            } elseif ($action === 'tolak_pajak') {
                abort_if((int) $dp->company_id === 1, 403, 'Aksi penolakan pajak hanya berlaku untuk PT MSI.');

                $validated = $request->validate([
                    'alasan_tolak' => ['required', 'string', 'max:500'],
                ], [
                    'alasan_tolak.required' => 'Alasan penolakan wajib diisi.',
                    'alasan_tolak.max' => 'Alasan penolakan maksimal 500 karakter.',
                ]);

                $alasan = trim($validated['alasan_tolak']);
                $dp->update([
                    'status_potong_purchase' => DataProgram::TAX_REJECTED,
                    'status_potong_ar' => null,
                    'tax_checked_at' => null,
                    'cek_pajak_tarif' => null,
                    'selisih' => 0,
                    'note_pph' => null,
                    'ket_faktur_pajak' => null,
                    'scm_notified_at' => null,
                ]);

                ProgramApprovalLog::record(
                    $dp,
                    ProgramApprovalLog::TAX_REJECTED,
                    actor: $this->linkActor($role),
                    note: "Ditolak Tim Pajak: {$alasan}"
                );

                try {
                    $telemarketingRejectNotification = $this->waService->sendDataProgramTaxRejectedNotification($dp, $alasan);
                } catch (\Throwable $e) {
                    $telemarketingRejectNotification = ['success' => false, 'message' => $e->getMessage()];
                }

                $this->pushDpToSpreadsheet($dp, withTaxCheck: true);
            }

            return view('data_programs.confirmed', [
                'dp' => $dp->fresh(),
                'action' => $action,
                'role' => $role,
                'alasan' => $alasan ?? null,
                'wasSettledBeforeTaxCheck' => $wasSettledBeforeTaxCheck,
                'telemarketingNotification' => $telemarketingNotification,
                'arNotification' => $arNotification,
                'scmCutNotification' => $scmCutNotification,
                'scmManagerCutNotification' => $scmManagerCutNotification,
                'telemarketingCutNotification' => $telemarketingCutNotification,
                'telemarketingRejectNotification' => $telemarketingRejectNotification,
                'taxNotification' => $taxNotification,
                'apNotification' => $apNotification,
                'scmNotification' => $scmNotification,
                'scmTransferNotification' => $scmTransferNotification,
                'wasSettledBeforeCheck' => $wasSettledBeforeCheck ?? null,
            ]);
        }

        // GET request: Display landing page with action buttons
        return view('data_programs.confirm', [
            'dp' => $dp,
            'role' => $role,
            'stage' => $stage,
            'isPkp' => $this->reconciliationService->isPkp($dp),
            'documents' => $this->documentsOf($dp),
        ]);
    }

    /**
     * The claim's uploaded documents for the confirmation page: a link to open each one, or why it is missing
     * (Faktur Pajak is not required for a non-PKP store).
     *
     * @return list<array{label: string, url: ?string, note: string}>
     */
    protected function documentsOf(DataProgram $dp): array
    {
        $link = fn (?string $value) => $this->reconciliationService->isValidUrl($value) ? trim($value) : null;

        return [
            ['label' => 'CN', 'url' => $link($dp->cn), 'note' => 'Belum ada'],
            ['label' => 'Agreement', 'url' => $link($dp->agrement), 'note' => (int) $dp->company_id !== 1 ? 'Opsional' : 'Belum ada'],
            ['label' => 'Faktur Pajak', 'url' => $link($dp->cek_fp), 'note' => $this->reconciliationService->isPkp($dp) ? 'Belum ada' : 'Tidak wajib'],
            // KTP / NPWP pemilik rekening dan bukti transfer dari Tim SCM hanya untuk klaim yang ditransfer
            ...($dp->isTransfer() ? [
                ['label' => 'KTP / NPWP', 'url' => $link($dp->cek_evidance), 'note' => 'Belum ada'],
                ['label' => 'Bukti transfer', 'url' => $link($dp->program_2), 'note' => 'Belum ada'],
            ] : []),
        ];
    }

    /**
     * Who acted through a confirmation link, for the approval history (the link itself has no login).
     */
    protected function linkActor(?string $role): string
    {
        return ProgramApprovalLog::LINK_ACTORS[$role] ?? 'Link WA';
    }

    /**
     * Send WhatsApp notification to Tim AR after dealer / tax check approval, recording the attempt in approval history.
     *
     * @return array{success: bool, message: string}
     */
    protected function notifyArTeam(DataProgram $dp): array
    {
        try {
            $result = $this->waService->sendDataProgramClaimNotificationToAr($dp);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => $e->getMessage()];
        }

        if (! ($result['success'] ?? false)) {
            Log::warning("Gagal auto-forward WA ke AR untuk DataProgram ID {$dp->id}: ".($result['message'] ?? 'Unknown error'));
        }

        ProgramApprovalLog::record(
            $dp,
            ProgramApprovalLog::AR_NOTIFIED,
            (bool) ($result['success'] ?? false),
            actor: ProgramApprovalLog::AUTOMATIC,
            recipient: ProgramApprovalLog::arRecipient($dp),
            note: $result['message'] ?? null
        );

        return $result;
    }

    /**
     * After the tax team finishes checking PPh before the dealer offer (CV TOP), forward the claim offer to Telemarketing.
     * A failed WhatsApp is recorded and can be sent again from Data Program or Riwayat Approval.
     *
     * @return array{success: bool, message: string}
     */
    protected function notifyTelemarketingTeam(DataProgram $dp): array
    {
        try {
            $result = $this->waService->sendDataProgramClaimNotificationToTelemarketing($dp, $dp->telemarketing_phone);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => $e->getMessage()];
        }

        if ($result['success']) {
            $dp->forceFill(['telemarketing_notified_at' => now()])->save();
        } else {
            Log::warning("Gagal auto-forward WA ke Telemarketing untuk DataProgram ID {$dp->id}: {$result['message']}");
        }

        ProgramApprovalLog::record(
            $dp,
            ProgramApprovalLog::TELEMARKETING_NOTIFIED,
            $result['success'],
            actor: ProgramApprovalLog::AUTOMATIC,
            recipient: trim(($dp->telemarketing ?: '').' '.($dp->telemarketing_phone ?: '')) ?: null,
            note: $result['message']
        );

        return $result;
    }

    /**
     * After AR cuts a claim (or before AR/SCM/Telemarketing in the new flow), ask the tax team to check its PPh; a failed
     * WhatsApp is recorded and can be sent again from Riwayat Approval.
     *
     * @return array{success: bool, message: string}
     */
    protected function notifyTaxTeam(DataProgram $dp): array
    {
        try {
            $result = $this->waService->sendDataProgramTaxCheckNotification($dp);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => $e->getMessage()];
        }

        if ($result['success']) {
            $dp->forceFill(['tax_notified_at' => now()])->save();
        } else {
            Log::warning("Gagal kirim WA cek pajak untuk DataProgram ID {$dp->id}: {$result['message']}");
        }

        ProgramApprovalLog::record($dp, ProgramApprovalLog::TAX_NOTIFIED, $result['success'],
            actor: ProgramApprovalLog::AUTOMATIC, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::TAX), note: $result['message']);

        return $result;
    }

    /**
     * After the dealer chose a bank transfer, ask the SCM team to transfer the claim; a failed WhatsApp is recorded and
     * can be sent again from Riwayat Approval.
     *
     * @return array{success: bool, message: string}
     */
    protected function notifyScmTransfer(DataProgram $dp): array
    {
        try {
            $result = $this->waService->sendDataProgramTransferRequestToScm($dp);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => $e->getMessage()];
        }

        if (! $result['success']) {
            Log::warning("Gagal kirim WA permintaan transfer ke SCM untuk DataProgram ID {$dp->id}: {$result['message']}");
        }

        ProgramApprovalLog::record($dp, ProgramApprovalLog::SCM_TRANSFER_NOTIFIED, $result['success'],
            actor: ProgramApprovalLog::AUTOMATIC, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::SCM), note: $result['message']);

        return $result;
    }

    /**
     * After AR cuts a claim, inform the SCM team that the claim has been cut; a failed WhatsApp is recorded and can be
     * sent again from Riwayat Approval.
     *
     * @return array{success: bool, message: string}
     */
    protected function notifyScmCut(DataProgram $dp): array
    {
        try {
            $result = $this->waService->sendDataProgramCutInfoToScm($dp);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => $e->getMessage()];
        }

        if (! $result['success']) {
            Log::warning("Gagal kirim WA info potong ke SCM untuk DataProgram ID {$dp->id}: {$result['message']}");
        }

        ProgramApprovalLog::record($dp, ProgramApprovalLog::SCM_CUT_NOTIFIED, $result['success'],
            actor: ProgramApprovalLog::AUTOMATIC, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::SCM), note: $result['message']);

        return $result;
    }

    /**
     * After AR cuts an MSI claim, inform the SCM Manager that the claim has been cut; a failed WhatsApp is recorded and
     * can be sent again from Riwayat Approval.
     *
     * @return array{success: bool, message: string}
     */
    protected function notifyManagerScmCut(DataProgram $dp): array
    {
        try {
            $result = $this->waService->sendDataProgramCutInfoToManagerScm($dp);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => $e->getMessage()];
        }

        if (! $result['success']) {
            Log::warning("Gagal kirim WA info potong ke Manager SCM untuk DataProgram ID {$dp->id}: {$result['message']}");
        }

        ProgramApprovalLog::record($dp, ProgramApprovalLog::SCM_MANAGER_CUT_NOTIFIED, $result['success'],
            actor: ProgramApprovalLog::AUTOMATIC, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::SCM_MANAGER), note: $result['message']);

        return $result;
    }

    /**
     * After AR cuts an MSI claim, inform the dealer's Telemarketing contact; a failed WhatsApp is recorded and can be
     * sent again from Riwayat Approval.
     *
     * @return array{success: bool, message: string}
     */
    protected function notifyTelemarketingCut(DataProgram $dp): array
    {
        try {
            $result = $this->waService->sendDataProgramCutInfoToTelemarketing($dp);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => $e->getMessage()];
        }

        if (! $result['success']) {
            Log::warning("Gagal kirim WA info potong ke Telemarketing untuk DataProgram ID {$dp->id}: {$result['message']}");
        }

        ProgramApprovalLog::record($dp, ProgramApprovalLog::TELEMARKETING_CUT_NOTIFIED, $result['success'],
            actor: ProgramApprovalLog::AUTOMATIC, recipient: ProgramApprovalLog::telemarketingRecipient($dp), note: $result['message']);

        return $result;
    }

    /**
     * After the tax team saves their check, send its result to the AP team; a failed WhatsApp is recorded and can be
     * sent again from Riwayat Approval.
     *
     * @return array{success: bool, message: string}
     */
    protected function notifyApTeam(DataProgram $dp): array
    {
        try {
            $result = $this->waService->sendDataProgramApNotification($dp);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => $e->getMessage()];
        }

        if (! $result['success']) {
            Log::warning("Gagal kirim WA hasil cek pajak ke AP untuk DataProgram ID {$dp->id}: {$result['message']}");
        }

        ProgramApprovalLog::record($dp, ProgramApprovalLog::AP_NOTIFIED, $result['success'],
            actor: ProgramApprovalLog::AUTOMATIC, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::AP), note: $result['message']);

        return $result;
    }

    /**
     * After the tax team saves their check, send its result to the area's SCM team; a failed WhatsApp is recorded and
     * can be sent again from Riwayat Approval.
     *
     * @return array{success: bool, message: string}
     */
    protected function notifyScm(DataProgram $dp): array
    {
        try {
            $result = $this->waService->sendDataProgramScmNotification($dp);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => $e->getMessage()];
        }

        if (! $result['success']) {
            Log::warning("Gagal kirim WA hasil cek pajak ke SCM untuk DataProgram ID {$dp->id}: {$result['message']}");
        }

        ProgramApprovalLog::record($dp, ProgramApprovalLog::SCM_NOTIFIED, $result['success'],
            actor: ProgramApprovalLog::AUTOMATIC, recipient: ProgramApprovalLog::teamRecipient($dp, TeamContact::SCM), note: $result['message']);

        return $result;
    }

    /**
     * Push status update to Google Spreadsheet master (with the tax team's Cek Pajak, Selisih & Note PPh when asked).
     */
    protected function pushDpToSpreadsheet(DataProgram $dp, bool $withTaxCheck = false): void
    {
        try {
            $rowIndex = (int) str_replace('row_', '', (string) $dp->row_hash);
            $this->dpSyncService->pushUpdatesToSpreadsheet([[
                'row_index' => $rowIndex > 0 ? $rowIndex : null,
                'kode_bt' => $dp->kode_bt,
                'dealer_name' => $dp->dealer_name,
                'program' => $dp->program,
                'program_name' => $dp->program_name,
                'periode' => $dp->periode,
                'status_potong_purchase' => $dp->status_potong_purchase,
                'status_potong_ar' => $dp->status_potong_ar,
                'tgl_potong_tf' => $dp->tgl_potong_tf,
                'no_pembayaran' => $dp->no_pembayaran,
                'tf_status' => $dp->tf_status,
                'bank' => $dp->bank,
                'norek' => $dp->norek,
                'namrek' => $dp->namrek,
                'cek_dokumen' => $dp->cek_dokumen,
                'keterangan' => $dp->keterangan,
                'cn' => $dp->cn,
                'agrement' => $dp->agrement,
                'cek_fp' => $dp->cek_fp,
                'no_faktur_pajak' => $dp->no_faktur_pajak,
                'ket_faktur_pajak' => $dp->ket_faktur_pajak,
                'noted' => $dp->noted,
                ...($withTaxCheck ? [
                    'cek_pajak_tarif' => $dp->cek_pajak_tarif,
                    'selisih' => $dp->selisih,
                    'note_pph' => $dp->note_pph,
                    'cek_ppn' => $dp->cek_ppn,
                    'selisih_ppn' => $dp->selisih_ppn,
                    'note_ppn' => $dp->note_ppn,
                ] : []),
            ]], null, $dp->areaEnum(), $dp->brand);
        } catch (\Throwable $e) {
            Log::warning("Gagal push status potong ke spreadsheet untuk DP ID {$dp->id}: {$e->getMessage()}");
        }
    }
}
