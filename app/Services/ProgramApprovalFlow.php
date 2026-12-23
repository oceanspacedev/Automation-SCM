<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\DataProgram;
use App\Models\ProgramApprovalLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Where a Data Program row is in the approval flow: cut-ready → WhatsApp to telemarketing → dealer approves (or
 * postpones) → WhatsApp to AR → cut by AR → WhatsApp to the tax team → tax check → result to SCM. A claim the dealer
 * takes by bank transfer goes to the SCM team instead of AR: WhatsApp to SCM → transferred by SCM → the tax team as
 * usual. The stage comes from the row's status columns, so rows that went through the flow before it was recorded (or
 * were changed in the spreadsheet) still show; the recorded steps add when and who.
 */
class ProgramApprovalFlow
{
    /**
     * @var array<string, string>
     */
    public const STAGES = [
        'waiting_tax' => 'Menunggu Tim Pajak',
        'waiting_telemarketing' => 'Belum ke Telemarketing',
        'waiting_approval' => 'Menunggu dealer',
        'postponed' => 'Ditunda dealer',
        'approved' => 'Menunggu AR',
        'awaiting_transfer' => 'Menunggu transfer SCM',
        'cut' => 'Menunggu Tim Pajak (Pasca Potong)',
        'tax_checked' => 'Selesai',
    ];

    /**
     * Stages for the active company: MSI goes to Tim Pajak first right after BISA DI POTONG before AR/SCM.
     *
     * @return array<string, string>
     */
    public function stagesForCurrentCompany(): array
    {
        if (! Brand::usesMsiStyle()) {
            return self::STAGES;
        }

        return [
            'waiting_tax' => 'Menunggu Tim Pajak',
            'tax_rejected' => 'Reject & Ajukan Ulang',
            'approved' => 'Menunggu AR',
            'awaiting_transfer' => 'Menunggu transfer SCM',
            'postponed' => 'Ditunda dealer',
            'cut' => 'Menunggu Tim Pajak',
            'tax_checked' => 'Selesai',
        ];
    }

    private const READY = 'BISA DI POTONG';

    private const CUT = 'SUDAH POTONG';

    private const APPROVED = 'DEALER SETUJU (PROSES AR)';

    private const POSTPONED = 'PENDING DEALER';

    /**
     * Purchase statuses of a settled row: cut, or transferred by the SCM team.
     *
     * @var list<string>
     */
    private const SETTLED = [self::CUT, DataProgram::DONE_TRANSFER];

    /**
     * AR statuses of a settled row: "DONE" from the AR link, "SUDAH POTONG" from the spreadsheet, or transferred.
     *
     * @var list<string>
     */
    private const SETTLED_BY_AR = ['DONE', 'SUDAH POTONG', DataProgram::DONE_TRANSFER];

    /**
     * AR statuses of a row the dealer answered (cut, transfer or postponed) but that isn't settled yet.
     *
     * @var list<string>
     */
    private const ANSWERED = [self::APPROVED, DataProgram::TRANSFER_APPROVED, self::POSTPONED];

    /**
     * Rows that entered the flow: ready to be cut, already settled, sent to telemarketing, or answered by the dealer.
     *
     * @param  Builder<DataProgram>  $query
     * @return Builder<DataProgram>
     */
    public function inFlow(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereIn('status_potong_purchase', [self::READY, DataProgram::TAX_REJECTED, ...self::SETTLED])
            ->orWhereIn('status_potong_ar', [...self::ANSWERED, ...self::SETTLED_BY_AR])
            ->orWhereNotNull('tax_notified_at')
            ->orWhereNotNull('tax_checked_at')
            ->orWhereNotNull('telemarketing_notified_at'));
    }

    /**
     * The rows of one stage; the same rules as stage(), so the counts match the rows' labels.
     *
     * @param  Builder<DataProgram>  $query
     * @return Builder<DataProgram>
     */
    public function whereStage(Builder $query, string $stage): Builder
    {
        $notCut = fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('status_potong_purchase')->orWhereNotIn('status_potong_purchase', self::SETTLED))
            ->where(fn (Builder $q) => $q->whereNull('status_potong_ar')->orWhereNotIn('status_potong_ar', self::SETTLED_BY_AR));
        $unanswered = fn (Builder $q) => $notCut($q)->where(fn (Builder $q) => $q->whereNull('status_potong_ar')->orWhereNotIn('status_potong_ar', self::ANSWERED));
        $cut = fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereIn('status_potong_purchase', self::SETTLED)->orWhereIn('status_potong_ar', self::SETTLED_BY_AR));
        $taxChecked = fn (Builder $q) => $q->whereNotNull('tax_checked_at')
            ->orWhere(fn (Builder $q) => $q->whereNotNull('cek_pajak_tarif')->whereNotIn('cek_pajak_tarif', ['', '-']));

        $msiBrands = Brand::MSI_STYLE_BRANDS;
        $isMsiSql = fn (Builder $q) => $q->where('company_id', '!=', 1)->orWhereIn('brand', $msiBrands);
        $isLegacySql = fn (Builder $q) => $q->where('company_id', 1)
            ->where(fn (Builder $b) => $b->whereNull('brand')->orWhereNotIn('brand', $msiBrands));

        return match ($stage) {
            'tax_checked' => $cut($query)->where($taxChecked),
            'cut' => $cut($query)->whereNot($taxChecked),
            'approved' => $notCut($query->where('status_potong_ar', self::APPROVED)),
            'awaiting_transfer' => $notCut($query->where('status_potong_ar', DataProgram::TRANSFER_APPROVED)),
            'postponed' => $notCut($query->where('status_potong_ar', self::POSTPONED)),
            'tax_rejected' => $notCut($query->where($isMsiSql)->where('status_potong_purchase', DataProgram::TAX_REJECTED)),
            'waiting_tax' => $unanswered($query)
                ->whereNot($taxChecked)
                ->whereNull('telemarketing_notified_at')
                ->where(fn (Builder $q) => $q->where($isLegacySql)
                    ->orWhere(fn (Builder $msi) => $msi->where($isMsiSql)
                        ->where(fn (Builder $notRejected) => $notRejected->whereNull('status_potong_purchase')->orWhere('status_potong_purchase', '!=', DataProgram::TAX_REJECTED))
                        ->where(fn (Builder $ready) => $ready->where('status_potong_purchase', self::READY)->orWhereNotNull('tax_notified_at')))),
            'waiting_approval' => $unanswered($query->whereNotNull('telemarketing_notified_at')),
            'waiting_telemarketing' => $unanswered($query->where($isLegacySql)->whereNull('telemarketing_notified_at')->where($taxChecked)),
            default => $query,
        };
    }

    public function stage(DataProgram $row): string
    {
        $ar = strtoupper(trim((string) $row->status_potong_ar));
        $purchase = strtoupper(trim((string) $row->status_potong_purchase));

        if (in_array($purchase, self::SETTLED, true) || in_array($ar, self::SETTLED_BY_AR, true)) {
            return $this->taxChecked($row) ? 'tax_checked' : 'cut';
        }

        if ($ar === self::APPROVED) {
            return 'approved';
        }
        if ($ar === DataProgram::TRANSFER_APPROVED) {
            return 'awaiting_transfer';
        }
        if ($ar === self::POSTPONED) {
            return 'postponed';
        }

        if ($row->usesMsiFlow()) {
            if ($purchase === DataProgram::TAX_REJECTED) {
                return 'tax_rejected';
            }
            if ($this->taxChecked($row)) {
                return $row->isTransfer() ? 'awaiting_transfer' : 'approved';
            }
            if ($purchase === self::READY || $row->tax_notified_at !== null) {
                return 'waiting_tax';
            }
        }

        if ($row->telemarketing_notified_at !== null) {
            return 'waiting_approval';
        }

        return $this->taxChecked($row) ? 'waiting_telemarketing' : 'waiting_tax';
    }

    /**
     * Resolve the PT MSI "KETERANGAN APPROVAL" badge/export label in sync with the Riwayat Approval flow:
     * - REJECT & AJUKAN ULANG when rejected by the tax team
     * - APPROVED once checked by the tax team (or settled / forwarded to AR or SCM)
     * - DICEK PAJAK while waiting for the tax team (ready / resubmitted / notified)
     * - Otherwise falls back to raw status_potong_purchase (e.g. BELUM BISA POTONG).
     */
    public function msiApprovalLabel(DataProgram $row): ?string
    {
        $purchase = strtoupper(trim((string) $row->status_potong_purchase));
        $ar = strtoupper(trim((string) $row->status_potong_ar));

        if ($purchase === DataProgram::TAX_REJECTED) {
            return 'REJECT & AJUKAN ULANG';
        }

        if ($this->taxChecked($row)
            || in_array($purchase, self::SETTLED, true)
            || in_array($ar, [...self::ANSWERED, ...self::SETTLED_BY_AR], true)
        ) {
            return 'APPROVED';
        }

        if ($purchase === self::READY || $row->tax_notified_at !== null) {
            return 'DICEK PAJAK';
        }

        return $row->status_potong_purchase ?: null;
    }

    /**
     * Whether the tax team checked the row: through their link, or Cek Pajak already filled (e.g. in the spreadsheet).
     */
    private function taxChecked(DataProgram $row): bool
    {
        return $row->tax_checked_at !== null || ! in_array(trim((string) $row->cek_pajak_tarif), ['', '-'], true);
    }

    /**
     * The steps of the row, each done, current, waiting, failed (a WhatsApp that didn't go out) or postponed, with the
     * person in charge. After AR cuts a claim, it branches: an informational WhatsApp to the SCM team and a PPh check
     * request to the tax team; after the tax team finishes checking PPh, the result goes to the AP team.
     *
     * @param  Collection<int, ProgramApprovalLog>  $logs  the row's recorded steps
     * @param  string|null  $arName  the AR of the row's area in Master AR (null: the default AR number)
     * @param  string|null  $taxName  the tax team in Master Tim Pajak, SCM & AP (null: not named yet)
     * @param  string|null  $scmName  the SCM team in Master Tim Pajak, SCM & AP (null: not named yet)
     * @param  string|null  $apName  the AP team in Master Tim Pajak, SCM & AP (null: not named yet)
     * @param  string|null  $scmManagerName  the SCM Manager in Master Tim Pajak, SCM & AP (null: not named yet)
     * @return list<array{key: string, label: string, state: string, at: ?string, date: ?string, person: ?string, role: ?string, actor: ?string, recipient: ?string, note: ?string}>
     */
    public function steps(DataProgram $row, Collection $logs, ?string $arName = null, ?string $taxName = null, ?string $scmName = null, ?string $apName = null, ?string $scmManagerName = null): array
    {
        $stage = $this->stage($row);
        $isCut = in_array($stage, ['cut', 'tax_checked'], true);
        $answered = $isCut || in_array($stage, ['approved', 'awaiting_transfer', 'postponed'], true);
        $latest = fn (string $event, ?bool $success = null) => $logs
            ->filter(fn (ProgramApprovalLog $log) => $log->event === $event && ($success === null || $log->success === $success))
            ->sortByDesc('id')
            ->first();

        $telemarketing = $latest(ProgramApprovalLog::TELEMARKETING_NOTIFIED, true);
        $telemarketingFailed = $latest(ProgramApprovalLog::TELEMARKETING_NOTIFIED);
        $answer = $logs->filter(fn (ProgramApprovalLog $log) => in_array($log->event, [ProgramApprovalLog::APPROVED, ProgramApprovalLog::TRANSFER_APPROVED, ProgramApprovalLog::POSTPONED], true))->sortByDesc('id')->first();
        $scmAfterTax = $latest(ProgramApprovalLog::SCM_NOTIFIED, true);
        $scmAfterTaxAttempt = $latest(ProgramApprovalLog::SCM_NOTIFIED);
        $scmCut = $latest(ProgramApprovalLog::SCM_CUT_NOTIFIED, true);
        $scmCutAttempt = $latest(ProgramApprovalLog::SCM_CUT_NOTIFIED);
        $scmManagerCut = $latest(ProgramApprovalLog::SCM_MANAGER_CUT_NOTIFIED, true);
        $scmManagerCutAttempt = $latest(ProgramApprovalLog::SCM_MANAGER_CUT_NOTIFIED);
        $telemarketingCut = $latest(ProgramApprovalLog::TELEMARKETING_CUT_NOTIFIED, true);
        $telemarketingCutAttempt = $latest(ProgramApprovalLog::TELEMARKETING_CUT_NOTIFIED);
        $tax = $latest(ProgramApprovalLog::TAX_NOTIFIED, true);
        $taxAttempt = $latest(ProgramApprovalLog::TAX_NOTIFIED);
        $taxCheck = $latest(ProgramApprovalLog::TAX_CHECKED);
        $ap = $latest(ProgramApprovalLog::AP_NOTIFIED, true);
        $apAttempt = $latest(ProgramApprovalLog::AP_NOTIFIED);
        $legacyScm = $latest(ProgramApprovalLog::SCM_NOTIFIED, true);

        $telemarketingName = trim((string) $row->telemarketing) ?: null;
        $arName = trim((string) $arName) ?: 'Nomor AR default';
        $taxName = trim((string) $taxName) ?: 'Tim Pajak';
        $scmName = trim((string) $scmName) ?: 'Tim SCM';
        $scmManagerName = trim((string) $scmManagerName) ?: 'Manager SCM';
        $apName = trim((string) $apName) ?: 'Tim AP';

        $isTransfer = $row->isTransfer();
        $directFromForm = $telemarketing === null && $row->telemarketing_notified_at === null && $answer?->actor === 'Form Program';
        $isMsiTaxFirst = $row->usesMsiFlow() && ($directFromForm || $row->tax_notified_at !== null || in_array($stage, ['waiting_tax', 'tax_rejected'], true) || in_array(strtoupper(trim((string) $row->tf_status)), ['POTONG', 'TF'], true));
        $taxChecked = $this->taxChecked($row);
        $taxReject = $latest(ProgramApprovalLog::TAX_REJECTED);
        $isTaxRejected = $stage === 'tax_rejected';
        // Dicek lewat link Tim Pajak (bukan Cek Pajak yang sudah terisi di spreadsheet): hasilnya dikirim ke Tim AP
        $checkedThroughLink = $taxChecked && $row->tax_checked_at !== null;
        if ($telemarketingName === null) {
            $telemarketingName = $row->resolvedTelemarketingContact()['name'];
        }
        $taxCheckNote = $taxChecked
            ? trim(implode(' · ', array_filter([
                filled($row->ket_faktur_pajak) ? "Cek PPN: {$row->ket_faktur_pajak}" : null,
                'Cek PPh: '.($row->cek_pajak_tarif ?: '-'),
                'Selisih: '.number_format((float) $row->selisih, 0, ',', '.'),
                $row->note_pph ? "Note PPh: {$row->note_pph}" : null,
            ])))
            : null;

        if ($isMsiTaxFirst) {
            $scmInfoLog = $scmAfterTax ?? $scmCut;
            $scmInfoAttempt = $scmAfterTaxAttempt ?? $scmCutAttempt;

            $steps = [
                $this->step('ready', 'Klaim bisa dipotong', true, note: $row->cek_dokumen ? "Cek dokumen: {$row->cek_dokumen}" : null,
                    person: $row->cek_dokumen ? 'Dokumen '.strtolower(trim($row->cek_dokumen)) : null),
                $this->step('approval', 'Metode dipilih di Form Program', true,
                    log: $answer, person: 'Form Program',
                    note: $answer?->note ?: ($isTransfer ? 'Transfer ke rekening dealer' : 'Potong tagihan')),
                $this->step('tax', 'Notifikasi WhatsApp ke Tim Pajak', $tax !== null || $row->tax_notified_at !== null || $taxChecked || $isTaxRejected,
                    log: $tax ?? ($taxAttempt?->success === false ? $taxAttempt : null),
                    at: $tax?->created_at?->toIso8601String() ?? $row->tax_notified_at?->toIso8601String(),
                    failed: $tax === null && $row->tax_notified_at === null && ! $taxChecked && ! $isTaxRejected && $taxAttempt?->success === false,
                    person: $taxName, role: 'Pajak'),
                $this->step('tax_check', $isTaxRejected ? 'Ditolak Tim Pajak (Ajukan Ulang)' : 'Dicek Tim Pajak (PPN & PPh)', $taxChecked && ! $isTaxRejected,
                    log: $isTaxRejected ? $taxReject : $taxCheck,
                    note: $isTaxRejected ? ($taxReject?->note ?: 'Ditolak Tim Pajak, silakan ajukan ulang.') : $taxCheckNote,
                    at: $isTaxRejected
                        ? $taxReject?->created_at?->toIso8601String()
                        : ($taxCheck?->created_at?->toIso8601String() ?? $row->tax_checked_at?->toIso8601String()),
                    failed: $isTaxRejected,
                    person: $taxName, role: 'Pajak'),
                // Info ke Tim SCM langsung setelah Tim Pajak selesai mengecek PPN & PPh (sebelum AR memotong)
                ...(! $isTransfer ? [
                    $this->step('scm_cut', 'Info hasil cek pajak ke Tim SCM', $taxChecked && ($scmInfoLog !== null || ($scmInfoAttempt === null && $isCut)),
                        log: $taxChecked ? ($scmInfoLog ?? ($scmInfoAttempt?->success === false ? $scmInfoAttempt : null)) : null,
                        failed: $taxChecked && $scmInfoLog === null && $scmInfoAttempt?->success === false,
                        person: $scmName, role: 'SCM'),
                ] : []),
                ...($isTransfer
                    ? $this->transferSteps($row, $latest, $stage, $isCut, $scmName)
                    : $this->cutSteps($row, $latest, $stage, $isCut, $arName)),
                ...(! $isTransfer ? [
                    $this->step('scm_manager_cut', 'Info sudah potong ke Manager SCM', $isCut && ($scmManagerCut !== null || $scmManagerCutAttempt === null),
                        log: $isCut ? ($scmManagerCut ?? ($scmManagerCutAttempt?->success === false ? $scmManagerCutAttempt : null)) : null,
                        failed: $isCut && $scmManagerCut === null && $scmManagerCutAttempt?->success === false,
                        person: $scmManagerName, role: 'Manager SCM'),
                    $this->step('telemarketing_cut', 'Info sudah potong ke Telemarketing', $isCut && ($telemarketingCut !== null || $telemarketingCutAttempt === null),
                        log: $isCut ? ($telemarketingCut ?? ($telemarketingCutAttempt?->success === false ? $telemarketingCutAttempt : null)) : null,
                        failed: $isCut && $telemarketingCut === null && $telemarketingCutAttempt?->success === false,
                        person: $telemarketingName, role: 'Telemarketing'),
                ] : []),
                $this->step('ap', 'Notifikasi WhatsApp ke Tim AP', $isCut && $taxChecked && ($ap !== null || $legacyScm !== null || ! $checkedThroughLink),
                    log: ($isCut && $taxChecked) ? ($ap ?? ($apAttempt?->success === false ? $apAttempt : $legacyScm)) : null,
                    failed: $ap === null && $legacyScm === null && $isCut && $checkedThroughLink && $apAttempt?->success === false,
                    person: $apName, role: 'AP'),
                ...($isTransfer ? [
                    $this->step('telemarketing_cut', 'Info sudah transfer ke Telemarketing', $isCut && ($telemarketingCut !== null || $telemarketingCutAttempt === null),
                        log: $isCut ? ($telemarketingCut ?? ($telemarketingCutAttempt?->success === false ? $telemarketingCutAttempt : null)) : null,
                        failed: $isCut && $telemarketingCut === null && $telemarketingCutAttempt?->success === false,
                        person: $telemarketingName, role: 'Telemarketing'),
                ] : []),
            ];
        } else {
            $cutLog = $latest(ProgramApprovalLog::CUT);
            $transferredLog = $latest(ProgramApprovalLog::TRANSFERRED);
            $settlementLogId = $cutLog?->id ?? $transferredLog?->id;

            // Baris lama yang sudah jalan sebelum alur Tim Pajak dipindah ke awal (atau selesai dengan urutan lama)
            $isLegacyPostTaxOrder = $directFromForm
                || (! $taxChecked && ($telemarketing !== null || $row->telemarketing_notified_at !== null || $answered || $isCut))
                || ($isCut && $taxChecked && $settlementLogId !== null && ($taxCheck?->id ?? $tax?->id ?? 0) > $settlementLogId);

            $readyStep = $this->step('ready', 'Klaim bisa dipotong', true, note: $row->cek_dokumen ? "Cek dokumen: {$row->cek_dokumen}" : null,
                person: $row->cek_dokumen ? 'Dokumen '.strtolower(trim($row->cek_dokumen)) : null);

            $taxReady = $isLegacyPostTaxOrder ? $isCut : true;
            $taxStep = $this->step('tax', 'Notifikasi WhatsApp ke Tim Pajak', $taxReady && ($tax !== null || $row->tax_notified_at !== null || $taxChecked),
                log: $taxReady ? ($tax ?? ($taxAttempt?->success === false ? $taxAttempt : null)) : null,
                at: $taxReady ? ($tax?->created_at?->toIso8601String() ?? $row->tax_notified_at?->toIso8601String()) : null,
                failed: $tax === null && $row->tax_notified_at === null && $taxReady && ! $taxChecked && $taxAttempt?->success === false,
                person: $taxName, role: 'Pajak');
            $taxCheckStep = $this->step('tax_check', 'Dicek Tim Pajak', $taxChecked, log: $taxCheck,
                note: $taxChecked ? 'Cek Pajak: '.($row->cek_pajak_tarif ?: '-').' · Selisih: '.number_format((float) $row->selisih, 0, ',', '.').($row->note_pph ? " · Note PPh: {$row->note_pph}" : '') : null,
                at: $taxCheck?->created_at?->toIso8601String() ?? $row->tax_checked_at?->toIso8601String(),
                person: $taxName, role: 'Pajak');

            $dealerSteps = $directFromForm
                ? [
                    $this->step('approval', 'Metode dipilih di Form Program', true,
                        log: $answer, person: 'Form Program',
                        note: $answer?->note ?: ($isTransfer ? 'Transfer ke rekening dealer' : 'Potong tagihan')),
                ]
                : [
                    $this->step('telemarketing', 'Notifikasi WhatsApp ke Telemarketing', $telemarketing !== null || $row->telemarketing_notified_at !== null || $answered,
                        log: $telemarketing ?? ($telemarketingFailed?->success === false ? $telemarketingFailed : null),
                        at: $telemarketing?->created_at?->toIso8601String() ?? $row->telemarketing_notified_at?->toIso8601String(),
                        failed: $telemarketing === null && $row->telemarketing_notified_at === null && ! $answered && ($isLegacyPostTaxOrder || $taxChecked) && $telemarketingFailed?->success === false,
                        person: $telemarketingName, role: 'Telemarketing'),
                    $this->step('approval', $stage === 'postponed' ? 'Ditunda dealer' : 'Persetujuan dealer', $isCut || in_array($stage, ['approved', 'awaiting_transfer'], true),
                        log: $answer, postponed: $stage === 'postponed', person: $telemarketingName, role: 'Telemarketing',
                        note: $row->telemarketing_reminder_count > 0 ? "{$row->telemarketing_reminder_count} pengingat terkirim ke telemarketing" : null),
                ];

            $settlementSteps = $isTransfer
                ? $this->transferSteps($row, $latest, $stage, $isCut, $scmName)
                : $this->cutSteps($row, $latest, $stage, $isCut, $arName);

            // Cabang info pasca penyelesaian:
            // - Potong AR: Info ke SCM -> Info Manager SCM -> Info Telemarketing -> (terakhir) Info ke AP
            // - Transfer SCM: Info Manager SCM -> Info Telemarketing -> (terakhir) Info ke AP
            $postSettlementInfoSteps = $isTransfer
                ? [
                    $this->step('scm_manager_cut', 'Info sudah transfer ke Manager SCM', $isCut && ($scmManagerCut !== null || $scmManagerCutAttempt === null),
                        log: $isCut ? ($scmManagerCut ?? ($scmManagerCutAttempt?->success === false ? $scmManagerCutAttempt : null)) : null,
                        failed: $isCut && $scmManagerCut === null && $scmManagerCutAttempt?->success === false,
                        person: $scmManagerName, role: 'Manager SCM'),
                    $this->step('telemarketing_cut', 'Info sudah transfer ke Telemarketing', $isCut && ($telemarketingCut !== null || $telemarketingCutAttempt === null),
                        log: $isCut ? ($telemarketingCut ?? ($telemarketingCutAttempt?->success === false ? $telemarketingCutAttempt : null)) : null,
                        failed: $isCut && $telemarketingCut === null && $telemarketingCutAttempt?->success === false,
                        person: $telemarketingName, role: 'Telemarketing'),
                ]
                : [
                    $this->step('scm_cut', 'Info sudah potong ke Tim SCM', $isCut && ($scmCut !== null || $scmCutAttempt === null),
                        log: $isCut ? ($scmCut ?? ($scmCutAttempt?->success === false ? $scmCutAttempt : null)) : null,
                        failed: $isCut && $scmCut === null && $scmCutAttempt?->success === false,
                        person: $scmName, role: 'SCM'),
                    $this->step('scm_manager_cut', 'Info sudah potong ke Manager SCM', $isCut && ($scmManagerCut !== null || $scmManagerCutAttempt === null),
                        log: $isCut ? ($scmManagerCut ?? ($scmManagerCutAttempt?->success === false ? $scmManagerCutAttempt : null)) : null,
                        failed: $isCut && $scmManagerCut === null && $scmManagerCutAttempt?->success === false,
                        person: $scmManagerName, role: 'Manager SCM'),
                    $this->step('telemarketing_cut', 'Info sudah potong ke Telemarketing', $isCut && ($telemarketingCut !== null || $telemarketingCutAttempt === null),
                        log: $isCut ? ($telemarketingCut ?? ($telemarketingCutAttempt?->success === false ? $telemarketingCutAttempt : null)) : null,
                        failed: $isCut && $telemarketingCut === null && $telemarketingCutAttempt?->success === false,
                        person: $telemarketingName, role: 'Telemarketing'),
                ];

            // Hasil cek pajak dikirim otomatis ke Tim AP sebagai langkah terakhir setelah penyelesaian & info
            $apReady = $isCut && $taxChecked;
            $apStep = $this->step('ap', 'Notifikasi WhatsApp ke Tim AP', $apReady && ($ap !== null || $legacyScm !== null || ! $checkedThroughLink),
                log: $apReady ? ($ap ?? ($apAttempt?->success === false ? $apAttempt : $legacyScm)) : null,
                failed: $apReady && $ap === null && $legacyScm === null && $checkedThroughLink && $apAttempt?->success === false,
                person: $apName, role: 'AP');

            $steps = $isLegacyPostTaxOrder
                ? [$readyStep, ...$dealerSteps, ...$settlementSteps, ...$postSettlementInfoSteps, $taxStep, $taxCheckStep, $apStep]
                : [$readyStep, $taxStep, $taxCheckStep, ...$dealerSteps, ...$settlementSteps, ...$postSettlementInfoSteps, $apStep];
        }

        // Langkah pertama yang belum selesai adalah posisi baris saat ini.
        // Cabang info potong ke SCM berjalan paralel setelah AR memotong sehingga kegagalannya tidak menghalangi langkah Tim Pajak.
        $halt = false;
        foreach ($steps as $index => $step) {
            if ($halt) {
                $steps[$index]['state'] = 'waiting';

                continue;
            }

            if (in_array($step['key'], ['scm_cut', 'scm_manager_cut', 'telemarketing_cut'], true)) {
                continue;
            }

            if ($step['state'] === 'waiting') {
                $steps[$index]['state'] = 'current';
                $halt = true;

                continue;
            }

            if (in_array($step['state'], ['failed', 'postponed'], true)) {
                $halt = true;
            }
        }

        return $steps;
    }

    /**
     * The AR steps of a claim cut from the dealer's orders: the WhatsApp to the area's AR and the cut.
     *
     * @param  \Closure(string, ?bool=): ?ProgramApprovalLog  $latest
     * @return list<array<string, mixed>>
     */
    private function cutSteps(DataProgram $row, \Closure $latest, string $stage, bool $isCut, string $arName): array
    {
        $ar = $latest(ProgramApprovalLog::AR_NOTIFIED, true);
        $arAttempt = $latest(ProgramApprovalLog::AR_NOTIFIED);
        $cut = $latest(ProgramApprovalLog::CUT);

        return [
            // WA ke AR terkirim otomatis saat dealer setuju; baris lama tanpa catatan dianggap sudah terkirim
            $this->step('ar', 'Notifikasi WhatsApp ke AR', $ar !== null || $isCut || ($stage === 'approved' && $arAttempt === null),
                log: $ar ?? ($arAttempt?->success === false ? $arAttempt : null),
                failed: $ar === null && $stage === 'approved' && $arAttempt?->success === false,
                person: $arName, role: 'AR'),
            $this->step('cut', 'Dipotong oleh AR', $isCut, log: $cut,
                note: $cut?->note ?? ($row->no_pembayaran ? "No. Pembayaran: {$row->no_pembayaran}" : null),
                at: $cut?->created_at?->toIso8601String(), date: $cut ? null : ($row->tgl_potong_tf ?: null),
                person: $arName, role: 'AR'),
        ];
    }

    /**
     * The SCM steps of a claim paid by transfer, in place of AR: the WhatsApp asking the SCM team to transfer, and the
     * transfer.
     *
     * @param  \Closure(string, ?bool=): ?ProgramApprovalLog  $latest
     * @return list<array<string, mixed>>
     */
    private function transferSteps(DataProgram $row, \Closure $latest, string $stage, bool $isCut, string $scmName): array
    {
        $request = $latest(ProgramApprovalLog::SCM_TRANSFER_NOTIFIED, true);
        $requestAttempt = $latest(ProgramApprovalLog::SCM_TRANSFER_NOTIFIED);
        $transferred = $latest(ProgramApprovalLog::TRANSFERRED);

        return [
            // Status transfer yang diisi manual belum mengabari SCM: langkah ini menunggu sampai WA-nya terkirim
            $this->step('scm_transfer', 'Notifikasi WhatsApp ke Tim SCM (transfer)', $request !== null || $isCut,
                log: $request ?? ($requestAttempt?->success === false ? $requestAttempt : null),
                failed: $request === null && $stage === 'awaiting_transfer' && $requestAttempt?->success === false,
                person: $scmName, role: 'SCM'),
            $this->step('transferred', 'Ditransfer oleh Tim SCM', $isCut, log: $transferred,
                note: $transferred?->note ?? ($row->no_pembayaran ? "No. Referensi: {$row->no_pembayaran}" : null),
                at: $transferred?->created_at?->toIso8601String(), date: $transferred ? null : ($row->tgl_potong_tf ?: null),
                person: $scmName, role: 'SCM'),
        ];
    }

    /**
     * @return array{key: string, label: string, state: string, at: ?string, date: ?string, person: ?string, role: ?string, actor: ?string, recipient: ?string, note: ?string}
     */
    private function step(
        string $key,
        string $label,
        bool $done,
        ?ProgramApprovalLog $log = null,
        ?string $at = null,
        ?string $note = null,
        ?string $date = null,
        bool $failed = false,
        bool $postponed = false,
        ?string $person = null,
        ?string $role = null,
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'state' => match (true) {
                $postponed => 'postponed',
                $done => 'done',
                $failed => 'failed',
                default => 'waiting',
            },
            'at' => $at ?? $log?->created_at?->toIso8601String(),
            'date' => $date,
            'person' => $person,
            'role' => $role,
            'actor' => $log?->actor,
            'recipient' => $log?->recipient,
            'note' => $note ?? $log?->note,
        ];
    }
}
