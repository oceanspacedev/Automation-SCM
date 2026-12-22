<?php

namespace App\Models;

use App\Models\Concerns\BelongsToArea;
use App\Models\Concerns\BelongsToBrand;
use App\Models\Concerns\BelongsToCompany;
use App\Services\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Invoice dari sebuah draft; area (Jawa Barat/Jawa Tengah) dan brandnya mengikuti draft tersebut.
 */
class Invoice extends Model
{
    use BelongsToArea, BelongsToBrand, HasFactory;
    use BelongsToCompany;

    protected $guarded = ['id'];

    protected $appends = ['is_uploaded_to_form'];

    protected $casts = [
        'support_amount' => 'decimal:2',
        'dpp' => 'decimal:2',
        'dpp_lain' => 'decimal:2',
        'ppn' => 'decimal:2',
        'pph' => 'decimal:2',
        'netpay' => 'decimal:2',
        'email_sent_at' => 'datetime',
        'whatsapp_sent_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(Draft::class)->withoutGlobalScopes(['area', 'brand', 'company']);
    }

    /**
     * Whether this invoice belongs to PT Media Selular Indonesia (MSI).
     */
    public function isMsi(): bool
    {
        if ($this->relationLoaded('company')) {
            return $this->company?->slug === 'msi';
        }

        if (! $this->company_id) {
            return false;
        }

        return Company::query()->whereKey($this->company_id)->value('slug') === 'msi';
    }

    /**
     * The Blade PDF/preview template used to render this invoice.
     */
    public function templateView(): string
    {
        if ($this->isMsi()) {
            return 'invoices.msi';
        }

        return match ($this->invoice_type) {
            'DSA' => 'invoices.dsa',
            'REGULAR', 'REGULER' => 'invoices.regular',
            default => 'invoices.nps-fl',
        };
    }

    public function emailLogs(): HasMany
    {
        return $this->hasMany(EmailLog::class);
    }

    public function whatsappLogs(): HasMany
    {
        return $this->hasMany(WhatsAppLog::class);
    }

    /**
     * Store record from Master Dealer.
     */
    public function dealer(): ?Dealer
    {
        $companyId = $this->company_id ? (int) $this->company_id : app(CompanyContext::class)->id();
        $usesMsiStyle = $companyId !== 1 || Brand::usesMsiStyle($this->brand);
        $targetBrand = $usesMsiStyle
            ? (filled($this->brand) ? $this->brand : null)
            : '';

        $baseQuery = fn () => Dealer::withoutGlobalScopes(['area', 'company', 'brand'])
            ->when($this->company_id, fn ($q) => $q->where('company_id', $this->company_id))
            ->when($targetBrand !== null, fn ($q) => $q->where('brand', $targetBrand));

        foreach (array_filter([$this->draft?->kode_bt, $this->dealer_code ?: $this->draft?->dealer_code]) as $code) {
            $trimmed = trim((string) $code);
            if ($trimmed === '' || $trimmed === '-') {
                continue;
            }

            $normalized = Dealer::normalizeKodeBt($trimmed);
            $byKodeBt = $baseQuery()
                ->whereIn('kode_bt', array_unique(array_filter([$normalized, strtoupper($trimmed)])))
                ->first();

            if ($byKodeBt) {
                return $byKodeBt;
            }

            $byIdReal = $baseQuery()->where('id_realme', strtoupper($trimmed))->get();
            if ($byIdReal->isNotEmpty()) {
                $targetName = strtoupper(trim((string) $this->dealer_name));

                return $byIdReal->first(fn (Dealer $d) => strtoupper(trim((string) $d->dealer_name)) === $targetName)
                    ?? $byIdReal->first();
            }
        }

        $dealerName = strtoupper(trim((string) $this->dealer_name));
        if ($dealerName !== '' && $dealerName !== '-') {
            return $baseQuery()
                ->whereRaw('UPPER(TRIM(dealer_name)) = ?', [$dealerName])
                ->first();
        }

        return null;
    }

    /**
     * Store code displayed next to the dealer name on CV TOP invoices:
     * Realme stays strictly on dealer_code; Motopad falls back to kode_bt / Shop Code from the draft or Master Dealer.
     */
    public function displayDealerCode(): string
    {
        if (! Brand::usesMsiStyle($this->brand)) {
            return $this->dealer_code ?? '-';
        }

        $clean = static function (?string $value): ?string {
            $trimmed = trim((string) $value);

            return ($trimmed === '' || $trimmed === '-') ? null : $trimmed;
        };

        return $clean($this->dealer_code)
            ?? $clean($this->draft?->kode_bt)
            ?? $clean($this->dealer()?->kode_bt)
            ?? '-';
    }

    /**
     * Where the invoice is emailed: the Email from its draft (kept on the invoice), or the store's email in Master
     * Dealer when the draft has none. Null when neither holds a valid address.
     */
    public function dealerEmail(): ?string
    {
        foreach ([fn () => $this->email, fn () => $this->draft?->email, fn () => $this->dealer()?->email] as $source) {
            if ($addresses = self::emailAddresses($source())) {
                return implode(', ', $addresses);
            }
        }

        return null;
    }

    /**
     * The valid addresses in an email field, which may hold several ("toko@contoh.com, owner@contoh.com").
     *
     * @return list<string>
     */
    public static function emailAddresses(?string $emails): array
    {
        return array_values(array_filter(
            preg_split('/[,;\s]+/', strtolower(trim((string) $emails)), -1, PREG_SPLIT_NO_EMPTY),
            fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        ));
    }

    /**
     * The address the invoice will be emailed to (see dealerEmail()), for the send dialog and detail view.
     */
    protected function recipientEmail(): Attribute
    {
        return Attribute::get(fn () => $this->dealerEmail());
    }

    /**
     * Check whether this invoice has had its claim documents uploaded to Form Program.
     */
    public function isUploadedToForm(): bool
    {
        $kodeBt = $this->dealer_code ?: $this->draft?->kode_bt;
        if (! empty($kodeBt)) {
            $hasSubmission = ProgramSubmission::withoutGlobalScopes(['area', 'brand'])
                ->where('id_real', $kodeBt)
                ->where('program_name', $this->program_name)
                ->where(function ($q) {
                    $q->whereNotNull('credit_note_url')->orWhereNotNull('agreement_url');
                })
                ->exists();

            if ($hasSubmission) {
                return true;
            }
        }

        $dp = DataProgram::withoutGlobalScopes(['area', 'brand'])
            ->where(function ($q) {
                $q->where('cn', $this->invoice_number);
                if ($this->draft_id) {
                    $q->orWhere('draft_id', $this->draft_id);
                }
            })
            ->first();

        if ($dp) {
            if (! empty($dp->cn) && filter_var($dp->cn, FILTER_VALIDATE_URL)) {
                return true;
            }
            if (! empty($dp->agrement) && filter_var($dp->agrement, FILTER_VALIDATE_URL)) {
                return true;
            }
            if (in_array(strtoupper(trim((string) $dp->cek_dokumen)), ['LENGKAP', 'TIDAK LENGKAP', 'TTD / CAP SALAH', 'BELUM VALIDASI'], true)) {
                return true;
            }
        }

        return false;
    }

    public function getIsUploadedToFormAttribute(): bool
    {
        return array_key_exists('is_uploaded_to_form', $this->attributes)
            ? (bool) $this->attributes['is_uploaded_to_form']
            : $this->isUploadedToForm();
    }

    /**
     * Scope query to invoices that have their claim documents uploaded to Form Program.
     */
    public function scopeWhereUploadedToForm(Builder $query): Builder
    {
        return $query->where(function (Builder $outer) {
            $outer->whereExists(function ($sub) {
                $sub->selectRaw(1)->from('program_submissions')->whereColumn('program_submissions.company_id', 'invoices.company_id')
                    ->whereColumn('program_submissions.id_real', 'invoices.dealer_code')
                    ->whereColumn('program_submissions.program_name', 'invoices.program_name')
                    ->where(fn ($q) => $q->whereNotNull('program_submissions.credit_note_url')->orWhereNotNull('program_submissions.agreement_url'));
            })->orWhereExists(function ($dp) {
                $dp->selectRaw(1)->from('data_programs')->whereColumn('data_programs.company_id', 'invoices.company_id')
                    ->where(function ($q) {
                        $q->whereColumn('data_programs.cn', 'invoices.invoice_number')
                            ->orWhere(function ($dq) {
                                $dq->whereNotNull('invoices.draft_id')
                                    ->whereColumn('data_programs.draft_id', 'invoices.draft_id');
                            });
                    })
                    ->where(function ($q) {
                        $q->whereIn('data_programs.cek_dokumen', ['LENGKAP', 'TIDAK LENGKAP', 'TTD / CAP SALAH', 'BELUM VALIDASI'])
                            ->orWhere('data_programs.cn', 'like', 'http%')
                            ->orWhere('data_programs.agrement', 'like', 'http%');
                    });
            });
        });
    }

    /**
     * Scope query to invoices that have NOT had their claim documents uploaded to Form Program.
     */
    public function scopeWhereNotUploadedToForm(Builder $query): Builder
    {
        return $query->whereNot(function (Builder $outer) {
            $outer->whereExists(function ($sub) {
                $sub->selectRaw(1)->from('program_submissions')->whereColumn('program_submissions.company_id', 'invoices.company_id')
                    ->whereColumn('program_submissions.id_real', 'invoices.dealer_code')
                    ->whereColumn('program_submissions.program_name', 'invoices.program_name')
                    ->where(fn ($q) => $q->whereNotNull('program_submissions.credit_note_url')->orWhereNotNull('program_submissions.agreement_url'));
            })->orWhereExists(function ($dp) {
                $dp->selectRaw(1)->from('data_programs')->whereColumn('data_programs.company_id', 'invoices.company_id')
                    ->where(function ($q) {
                        $q->whereColumn('data_programs.cn', 'invoices.invoice_number')
                            ->orWhere(function ($dq) {
                                $dq->whereNotNull('invoices.draft_id')
                                    ->whereColumn('data_programs.draft_id', 'invoices.draft_id');
                            });
                    })
                    ->where(function ($q) {
                        $q->whereIn('data_programs.cek_dokumen', ['LENGKAP', 'TIDAK LENGKAP', 'TTD / CAP SALAH', 'BELUM VALIDASI'])
                            ->orWhere('data_programs.cn', 'like', 'http%')
                            ->orWhere('data_programs.agrement', 'like', 'http%');
                    });
            });
        });
    }

    /**
     * Display name of the invoice's brand (e.g. "Realme").
     */
    public function brandName(): string
    {
        return Brand::nameFor($this->brand);
    }

    /**
     * Link where the dealer uploads this program's documents (CN, Agreement, Faktur Pajak).
     */
    public function documentUploadUrl(): string
    {
        return Brand::documentUploadUrl($this->brand, $this->areaEnum(), $this->company_id);
    }

    public function getTerbilangAttribute(): string
    {
        return self::numberToWords((int) round($this->netpay)).' Rupiah';
    }

    /**
     * Nama DSA / NPS FL yang ditampilkan di invoice.
     * Mengambil dari kolom dsa invoice, fallback ke draft->dsa, atau ke sales_person di Master Dealer.
     */
    public function getDsaNameAttribute(): ?string
    {
        if (! empty($this->attributes['dsa'])) {
            return $this->attributes['dsa'];
        }

        if (! empty($this->draft?->dsa)) {
            return $this->draft->dsa;
        }

        return $this->dealer()?->sales_person;
    }

    public static function numberToWords(int|float $number): string
    {
        $number = (int) abs($number);
        $words = ['', 'Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam', 'Tujuh', 'Delapan', 'Sembilan', 'Sepuluh', 'Sebelas'];

        if ($number < 12) {
            $result = $words[$number];
        } elseif ($number < 20) {
            $result = self::numberToWords($number - 10).' Belas';
        } elseif ($number < 100) {
            $result = self::numberToWords(intdiv($number, 10)).' Puluh '.self::numberToWords($number % 10);
        } elseif ($number < 200) {
            $result = 'Seratus '.self::numberToWords($number - 100);
        } elseif ($number < 1000) {
            $result = self::numberToWords(intdiv($number, 100)).' Ratus '.self::numberToWords($number % 100);
        } elseif ($number < 2000) {
            $result = 'Seribu '.self::numberToWords($number - 1000);
        } elseif ($number < 1000000) {
            $result = self::numberToWords(intdiv($number, 1000)).' Ribu '.self::numberToWords($number % 1000);
        } elseif ($number < 1000000000) {
            $result = self::numberToWords(intdiv($number, 1000000)).' Juta '.self::numberToWords($number % 1000000);
        } elseif ($number < 1000000000000) {
            $result = self::numberToWords(intdiv($number, 1000000000)).' Miliar '.self::numberToWords($number % 1000000000);
        } else {
            $result = self::numberToWords(intdiv($number, 1000000000000)).' Triliun '.self::numberToWords($number % 1000000000000);
        }

        return trim(preg_replace('/\s+/', ' ', $result));
    }
}
