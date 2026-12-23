<?php

namespace App\Models;

use App\Models\Concerns\BelongsToArea;
use App\Models\Concerns\BelongsToBrand;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class DataProgram extends Model
{
    use BelongsToArea, BelongsToBrand;
    use BelongsToCompany;

    /**
     * AR status after the dealer agreed (through telemarketing) to be paid by bank transfer instead of a cut: the SCM
     * team transfers, then the tax team checks, without AR.
     */
    public const TRANSFER_APPROVED = 'DEALER SETUJU (PROSES TRANSFER)';

    /**
     * Purchase & AR status of a claim the SCM team has transferred to the dealer.
     */
    public const DONE_TRANSFER = 'DONE TRANSFER';

    /**
     * Purchase status on PT MSI when the tax team rejects a claim and asks for resubmission.
     */
    public const TAX_REJECTED = 'REJECT / AJUKAN ULANG';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'incentive' => 'float',
            'dpp' => 'float',
            'dpp_lain' => 'float',
            'ppn' => 'float',
            'nilai_pph' => 'float',
            'net_pay' => 'float',
            'selisih' => 'float',
            'selisih_ppn' => 'float',
            'telemarketing_notified_at' => 'datetime',
            'telemarketing_reminder_count' => 'integer',
            'tax_notified_at' => 'datetime',
            'tax_checked_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Reconciliation history logs for this data program.
     */
    public function reconciliationLogs(): HasMany
    {
        return $this->hasMany(ProgramReconciliationLog::class, 'data_program_id')->orderByDesc('id');
    }

    /**
     * Recorded steps of the approval flow (WhatsApp to telemarketing, the dealer's answer, WhatsApp to AR, the cut).
     */
    public function approvalLogs(): HasMany
    {
        return $this->hasMany(ProgramApprovalLog::class, 'data_program_id')->withoutGlobalScopes(['area', 'brand'])->orderBy('id');
    }

    /**
     * Draft origin if created or synced from Draft.
     */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(Draft::class, 'draft_id')->withoutGlobalScopes(['area', 'brand', 'company']);
    }

    /**
     * Whether the claim is paid by bank transfer (through the SCM team) rather than cut from the dealer's orders: the
     * statuses tell once the dealer chose, before that the T/F column ("TF").
     */
    public function isTransfer(): bool
    {
        $purchase = strtoupper(trim((string) $this->status_potong_purchase));
        $ar = strtoupper(trim((string) $this->status_potong_ar));

        // Yang sudah selesai menang: ditransfer, lalu dipotong; baru pilihan yang masih berjalan
        if (in_array(self::DONE_TRANSFER, [$purchase, $ar], true)) {
            return true;
        }

        if ($purchase === 'SUDAH POTONG' || in_array($ar, ['DEALER SETUJU (PROSES AR)', 'DONE', 'SUDAH POTONG'], true)) {
            return false;
        }

        return $ar === self::TRANSFER_APPROVED || strtoupper(trim((string) $this->tf_status)) === 'TF';
    }

    /**
     * Whether this Data Program row follows the MSI workflow & approval flow
     * (all PT MSI rows, plus Motopad rows under CV TOP).
     */
    public function usesMsiFlow(): bool
    {
        return Brand::usesMsiStyle($this->brand, $this->company_id ? (int) $this->company_id : null);
    }

    /**
     * Tgl Input is the day the No PO/SJ came in: today when the number is filled or changed (unless a Tgl Input is set
     * with it), and with $whenMissing also when a row with a number has no Tgl Input yet (e.g. the same number imported
     * again after the dates were moved to Tgl Share CN).
     */
    public function stampInputDate(bool $whenMissing = false): void
    {
        if (blank($this->no_po_sj)) {
            return;
        }

        $dateGiven = $this->isDirty('tgl_input') && filled($this->tgl_input);

        if (($this->isDirty('no_po_sj') && ! $dateGiven) || ($whenMissing && blank($this->tgl_input))) {
            $this->tgl_input = now()->toDateString();
        }
    }

    /**
     * Check whether a grid reference cell (PO/SJ or transaction number) is empty or holds only a placeholder dash.
     */
    public static function isBlankReference(?string $value): bool
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' || $trimmed === '-';
    }

    /**
     * Build MSI PO/SJ (from No. CN) and No. Transaksi (from No. ref) attribute updates without clobbering manual edits.
     *
     * @return array{no_po_sj?: string, no_transaksi?: ?string}
     */
    public static function msiDraftReferenceUpdates(?self $existing, ?string $cnNumber, ?string $noRef, string $previousCn = '', string $previousNoRef = ''): array
    {
        $updates = [];
        $newCn = trim((string) $cnNumber);
        $currentNoPoSj = trim((string) $existing?->no_po_sj);
        if ($newCn !== '' && (self::isBlankReference($currentNoPoSj) || ($previousCn !== '' && $currentNoPoSj === $previousCn))) {
            $updates['no_po_sj'] = $newCn;
        }

        $newNoRef = trim((string) $noRef);
        $currentNoTransaksi = trim((string) $existing?->no_transaksi);
        $matchesPreviousRef = $previousNoRef !== '' && $currentNoTransaksi === $previousNoRef;
        if (self::isBlankReference($currentNoTransaksi) || $matchesPreviousRef) {
            if ($newNoRef !== '' || $matchesPreviousRef) {
                $updates['no_transaksi'] = $newNoRef !== '' ? $newNoRef : null;
            }
        }

        return $updates;
    }

    /**
     * Days since a date written as "2026-10-15", "15/10/2026" (day first), or "10/7/2026" (month first when $monthFirst
     * is true and the first number is <= 12).
     */
    public static function daysSince(?string $date, bool $monthFirst = false): ?int
    {
        $date = trim((string) $date);

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $date, $m)) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $date, $m)) {
            $first = (int) $m[1];
            $second = (int) $m[2];
            $year = (int) $m[3];
            [$month, $day] = ($monthFirst && $first <= 12) ? [$first, $second] : [$second, $first];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? max(0, (int) Carbon::create($year, $month, $day)->startOfDay()->diffInDays(now()->startOfDay())) : null;
    }

    /**
     * Date from which Lama Pending (DAY) is counted: in MSI uses Tanggal Program (M/d/Y) when filled, else Tgl Share CN.
     */
    public function pendingSourceDate(): ?string
    {
        if ((int) $this->company_id !== 1 && filled($this->msi_tanggal_program)) {
            return $this->msi_tanggal_program;
        }

        return $this->tgl_share_cn;
    }

    /**
     * Calendar days elapsed from pendingSourceDate() to today.
     */
    public function pendingDays(): ?int
    {
        $sourceDate = $this->pendingSourceDate();
        if (blank($sourceDate)) {
            return null;
        }

        $usesMsiTanggalProgram = (int) $this->company_id !== 1 && filled($this->msi_tanggal_program);

        return self::daysSince($sourceDate, monthFirst: $usesMsiTanggalProgram);
    }

    /**
     * Lama Pending is the difference in calendar days: Today() - Tanggal Program (MSI) / Tgl Share CN (CV TOP).
     * Equivalent to Excel formula: =DAYS(TODAY(), [Tgl Share CN]).
     */
    public function getLamaPendingAttribute($value): ?string
    {
        $days = $this->pendingDays();
        if ($days !== null) {
            return (string) $days;
        }

        return $value !== null && $value !== '' ? (string) $value : null;
    }

    /**
     * Keterangan aging text (LEBIH DARI 30 HARI / KURANG DARI 30 HARI).
     * Kept automatically in sync when empty or set to default aging status.
     */
    public function getKeteranganAttribute($value): ?string
    {
        if (empty($value) || in_array($value, ['LEBIH DARI 30 HARI', 'KURANG DARI 30 HARI'], true)) {
            $days = $this->pendingDays();
            if ($days !== null) {
                return self::agingKeterangan($days);
            }
        }

        return $value;
    }

    /**
     * The aging Keterangan for a number of pending days.
     */
    public static function agingKeterangan(int $days): string
    {
        return $days > 30 ? 'LEBIH DARI 30 HARI' : 'KURANG DARI 30 HARI';
    }

    /**
     * Explicit tax category strings accepted in MSI Remark II cells.
     *
     * @var list<string>
     */
    public const MSI_TAX_REMARKS = [
        'PKP',
        'NON PKP',
        'NON-PKP',
        'PKP PRIBADI',
        'PRIBADI PKP',
        'NON PKP BADAN',
        'NON-PKP BADAN',
        'BADAN NON PKP',
        'PKP PP.55',
        'PKP PP 55',
        'PKP PP55',
        'PP.55',
        'PP 55',
        'PP55',
        'BONUS',
        'REFUND',
    ];

    public static function isMsiTaxRemark(?string $value): bool
    {
        return in_array(strtoupper(trim((string) $value)), self::MSI_TAX_REMARKS, true);
    }

    /**
     * Resolve an MSI tax category (PKP, NON PKP, PKP PRIBADI, NON PKP BADAN, PKP PP.55, BONUS, REFUND) to its canonical
     * status, PPh rate bucket, and calculator inputs.
     *
     * @return array{category: string, npwp_type: string, pph_type: string, pph_column: ?string, has_dpp: bool, has_ppn: bool}|null
     */
    public static function resolveMsiTaxSpec(?string $primary, ?string $secondary = null): ?array
    {
        $first = strtoupper(trim((string) $primary));
        $second = strtoupper(trim((string) $secondary));
        $combined = trim($first.' '.$second);

        if ($combined === '' || $combined === '-') {
            return null;
        }

        $isPp55 = str_contains($combined, 'PP.55')
            || str_contains($combined, 'PP 55')
            || str_contains($combined, 'PP55')
            || str_contains($combined, 'PPH FINAL')
            || str_contains($second, '0,5%')
            || str_contains($second, '0.5%');

        $isNonPkp = str_contains($first, 'NON PKP')
            || str_contains($first, 'NON-PKP')
            || str_contains($second, 'NON PKP')
            || str_contains($second, 'NON-PKP')
            || str_contains($first, 'BADAN NON')
            || str_contains($second, 'BADAN NON');

        return match (true) {
            str_contains($first, 'REFUND') || str_contains($second, 'REFUND') => [
                'category' => 'REFUND',
                'npwp_type' => 'REFUND',
                'pph_type' => 'REFUND',
                'pph_column' => null,
                'has_dpp' => false,
                'has_ppn' => false,
            ],
            str_contains($first, 'BONUS') || str_contains($second, 'BONUS') || str_contains($second, '15%') => [
                'category' => 'BONUS',
                'npwp_type' => 'BONUS',
                'pph_type' => 'BONUS',
                'pph_column' => 'pph23_15',
                'has_dpp' => false,
                'has_ppn' => false,
            ],
            $isPp55 => [
                'category' => 'PKP PP.55',
                'npwp_type' => 'PKP PP.55',
                'pph_type' => 'PP.55',
                'pph_column' => 'pph_final_05',
                'has_dpp' => true,
                'has_ppn' => false,
            ],
            str_contains($combined, 'NON PKP BADAN') || str_contains($combined, 'NON-PKP BADAN') || str_contains($combined, 'BADAN NON PKP') || str_contains($first, 'BADAN NON') || str_contains($second, 'BADAN NON') => [
                'category' => 'NON PKP BADAN',
                'npwp_type' => 'NON PKP BADAN',
                'pph_type' => 'BADAN NON',
                'pph_column' => 'pph23_2',
                'has_dpp' => true,
                'has_ppn' => false,
            ],
            $isNonPkp => [
                'category' => 'NON PKP',
                'npwp_type' => 'NON PKP',
                'pph_type' => 'PRIBADI',
                'pph_column' => 'pph21',
                'has_dpp' => true,
                'has_ppn' => false,
            ],
            str_contains($combined, 'PKP PRIBADI') || str_contains($combined, 'PRIBADI PKP') => [
                'category' => 'PKP PRIBADI',
                'npwp_type' => 'PKP PRIBADI',
                'pph_type' => 'PRIBADI',
                'pph_column' => 'pph21',
                'has_dpp' => true,
                'has_ppn' => true,
            ],
            str_contains($combined, 'NON') || str_contains($combined, 'PRIBADI') || str_contains($combined, 'PPH 21') => [
                'category' => 'NON PKP',
                'npwp_type' => 'NON PKP',
                'pph_type' => 'PRIBADI',
                'pph_column' => 'pph21',
                'has_dpp' => true,
                'has_ppn' => false,
            ],
            str_contains($combined, 'PKP') || str_contains($combined, 'BADAN') || str_contains($combined, 'PPH 23') => [
                'category' => 'PKP',
                'npwp_type' => 'PKP',
                'pph_type' => 'BADAN',
                'pph_column' => 'pph23_2',
                'has_dpp' => true,
                'has_ppn' => true,
            ],
            default => null,
        };
    }

    /**
     * Split MSI financial/PPh values across PPH 23 2%, PPH 23 15%, PPH 21 2,5%, and PPH Final 0,5% columns based on Remark II / tax status.
     *
     * @return array{status: ?string, dpp: ?float, dpp_lain: ?float, ppn: ?float, pph23_2: ?float, pph23_15: ?float, pph21: ?float, pph_final_05: ?float}
     */
    public function msiTaxBreakdown(): array
    {
        $remarkSpec = $this->resolveRemarkTaxOnly();
        $spec = $remarkSpec ?? self::resolveMsiTaxSpec($this->wajib_pajak, $this->trf_pph);

        $positiveOrNull = static fn (mixed $val): ?float => (float) $val > 0 ? (float) $val : null;

        if (! $spec) {
            return [
                'status' => $this->wajib_pajak ?: null,
                'dpp' => $positiveOrNull($this->dpp),
                'dpp_lain' => $positiveOrNull($this->dpp_lain),
                'ppn' => $positiveOrNull($this->ppn),
                'pph23_2' => null,
                'pph23_15' => null,
                'pph21' => null,
                'pph_final_05' => null,
            ];
        }

        $pph = $positiveOrNull($this->nilai_pph);

        return [
            'status' => $spec['category'],
            'dpp' => $spec['has_dpp'] ? $positiveOrNull($this->dpp) : null,
            'dpp_lain' => $spec['has_ppn'] ? $positiveOrNull($this->dpp_lain) : null,
            'ppn' => $spec['has_ppn'] ? $positiveOrNull($this->ppn) : null,
            'pph23_2' => $spec['pph_column'] === 'pph23_2' ? $pph : null,
            'pph23_15' => $spec['pph_column'] === 'pph23_15' ? $pph : null,
            'pph21' => $spec['pph_column'] === 'pph21' ? $pph : null,
            'pph_final_05' => $spec['pph_column'] === 'pph_final_05' ? $pph : null,
        ];
    }

    /**
     * Resolve the active MSI PPh rate label (PPH 23 2%, PPH 23 15%, PPH 21 2,5%, or PPH Final 0,5%) and amount.
     *
     * @return array{label: string, amount: float, rate: ?string}
     */
    public function msiPphDisplay(): array
    {
        $breakdown = $this->msiTaxBreakdown();

        return match (true) {
            $breakdown['pph23_2'] !== null => ['label' => 'PPH 23 2%', 'amount' => $breakdown['pph23_2'], 'rate' => 'PPH 23 2%'],
            $breakdown['pph23_15'] !== null => ['label' => 'PPH 23 15%', 'amount' => $breakdown['pph23_15'], 'rate' => 'PPH 23 15%'],
            $breakdown['pph21'] !== null => ['label' => 'PPH 21 2,5%', 'amount' => $breakdown['pph21'], 'rate' => 'PPH 21 2,5%'],
            $breakdown['pph_final_05'] !== null => ['label' => 'PPH Final 0,5%', 'amount' => $breakdown['pph_final_05'], 'rate' => 'PPH Final 0,5%'],
            default => ['label' => 'PPh', 'amount' => (float) ($this->nilai_pph ?? 0), 'rate' => null],
        };
    }

    /**
     * Match Remark II only when it explicitly names one of the MSI tax categories (ignoring program titles stored there).
     *
     * @return array{category: string, npwp_type: string, pph_type: string, pph_column: ?string, has_dpp: bool, has_ppn: bool}|null
     */
    private function resolveRemarkTaxOnly(): ?array
    {
        $remark = strtoupper(trim((string) $this->msi_remark_ii));
        if (! self::isMsiTaxRemark($remark)) {
            return null;
        }

        return self::resolveMsiTaxSpec($remark);
    }

    /**
     * Resolve telemarketing name & WhatsApp number from this row, fallback to Master Dealer or Master Telemarketing.
     *
     * @return array{name: ?string, phone: ?string}
     */
    public function resolvedTelemarketingContact(): array
    {
        $clean = static fn (?string $value): ?string => filled($value) && trim($value) !== '-' ? trim($value) : null;

        $name = $clean($this->telemarketing);
        $phone = $clean($this->telemarketing_phone);

        if ($phone === null || $name === null) {
            $companyId = $this->company_id ? (int) $this->company_id : app(CompanyContext::class)->id();
            $dealerQuery = Dealer::withoutGlobalScopes(['area', 'brand']);
            if ($this->company_id) {
                $dealerQuery->withoutGlobalScope('company')->where('company_id', (int) $this->company_id);
            }
            if ($companyId !== 1 && filled($this->brand)) {
                $dealerQuery->where('brand', $this->brand);
            }

            $dealer = null;
            if ($clean($this->kode_bt) !== null) {
                $dealer = (clone $dealerQuery)->where('kode_bt', trim((string) $this->kode_bt))->first();
            }
            if ($dealer === null && $clean($this->dealer_name) !== null) {
                $dealer = (clone $dealerQuery)->where('dealer_name', trim((string) $this->dealer_name))->first();
            }

            if ($dealer !== null) {
                $name ??= $clean($dealer->telemarketing);
                $phone ??= $clean($dealer->telemarketing_phone);
            }
        }

        if ($phone === null || $name === null) {
            $region = strtoupper(trim((string) ($this->region ?: $this->big_region)));
            if ($region !== '' && $region !== '-') {
                $tmQuery = TelemarketingContact::query();
                $contactBrand = TelemarketingContact::resolveBrand(
                    $this->brand,
                    $this->company_id ? (int) $this->company_id : null,
                );
                if ($this->company_id) {
                    $tmQuery->withoutGlobalScope('company')->where('company_id', (int) $this->company_id);
                }

                $master = $tmQuery
                    ->when($contactBrand !== '', fn ($query) => $query->where('brand', $contactBrand))
                    ->where('region', $region)
                    ->where('is_active', true)
                    ->first();
                if ($master !== null) {
                    $name ??= $clean($master->name);
                    $phone ??= $clean($master->whatsapp);
                }
            }
        }

        return [
            'name' => $name,
            'phone' => $phone,
        ];
    }
}
