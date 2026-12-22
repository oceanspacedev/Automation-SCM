<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class InvoiceGenerator
{
    protected InvoiceCalculator $calculator;

    public function __construct(InvoiceCalculator $calculator)
    {
        $this->calculator = $calculator;
    }

    /**
     * Generate an Invoice from an eligible Draft.
     *
     * @param  array{bill_to?: ?array<string, mixed>, dealers?: Collection<int, Dealer>, used_invoice_numbers?: array<string, bool>}  $preloaded
     *
     * @throws Exception
     */
    public function generate(Draft $draft, ?string $billTo = null, bool $renderPdf = true, array $preloaded = []): Invoice
    {
        return DB::transaction(function () use ($draft, $billTo, $renderPdf, $preloaded) {
            // Lock draft row for update to prevent concurrent duplicate generation
            $lockedDraft = Draft::where('id', $draft->id)->lockForUpdate()->firstOrFail();

            // 1. Check if already invoiced (draft yang diedit kembali ke 'ready' diizinkan generate ulang menimpa invoice lama)
            if ($lockedDraft->status === 'invoiced') {
                throw new Exception("Draft #{$lockedDraft->id} sudah pernah di-generate menjadi invoice.");
            }

            $existingInvoice = $lockedDraft->invoice()->first();

            // 2. Validate invoice type (DSA / NPS FL / REGULAR)
            $invoiceType = strtoupper(trim((string) $lockedDraft->invoice_type));
            if ($invoiceType === 'REGULER') {
                $invoiceType = 'REGULAR';
            }
            if (! in_array($invoiceType, ['DSA', 'NPS FL', 'REGULAR'], true)) {
                throw new Exception("Tipe invoice tidak valid ('{$lockedDraft->invoice_type}'). Harus 'DSA', 'NPS FL', atau 'REGULAR'.");
            }

            // 3. Calculate values using system business rules
            $calc = $this->calculator->calculate($lockedDraft);

            // Prefer draft values if already populated (> 0), otherwise use calculated values
            $dpp = ((float) $lockedDraft->dpp > 0) ? (float) $lockedDraft->dpp : $calc['dpp'];
            $dppLain = ((float) $lockedDraft->dpp_lain > 0) ? (float) $lockedDraft->dpp_lain : $calc['dpp_lain'];
            $ppn = ((float) $lockedDraft->ppn > 0) ? (float) $lockedDraft->ppn : $calc['ppn'];
            $pph = ((float) $lockedDraft->pph > 0) ? (float) $lockedDraft->pph : $calc['pph'];
            $netpay = ((float) $lockedDraft->netpay > 0) ? (float) $lockedDraft->netpay : $calc['netpay'];
            $supportAmount = ((float) $lockedDraft->support_amount > 0) ? (float) $lockedDraft->support_amount : $calc['support_amount'];

            // 4. Nomor invoice = No CN dari file draft yang diupload, jadi wajib diisi & belum dipakai invoice lain
            $invoiceNumber = trim((string) $lockedDraft->cn_number);
            if ($invoiceNumber === '') {
                throw new Exception('No CN belum diisi. Nomor invoice diambil dari No CN di file draft.');
            }
            $usedInvoiceNumbers = $preloaded['used_invoice_numbers'] ?? null;
            $invoiceNumberTaken = is_array($usedInvoiceNumbers)
                ? (isset($usedInvoiceNumbers[$invoiceNumber]) && ($existingInvoice?->invoice_number !== $invoiceNumber))
                : Invoice::withoutGlobalScopes(['area', 'brand'])
                    ->where('invoice_number', $invoiceNumber)
                    ->when($existingInvoice, fn ($q) => $q->where('id', '!=', $existingInvoice->id))
                    ->exists();
            if ($invoiceNumberTaken) {
                throw new Exception("No CN {$invoiceNumber} sudah dipakai invoice lain. Periksa lagi No CN di file draft.");
            }

            // Customer lookup for Bill To information (resolved once when provided by batch caller)
            $selectedBillTo = array_key_exists('bill_to', $preloaded)
                ? $preloaded['bill_to']
                : CustomerLookupService::getBillTo($billTo);
            if (! app(CompanyContext::class)->isLegacy() && ! $selectedBillTo) {
                throw new Exception('Pilih Bill To dari Master Badan Usaha perusahaan ini terlebih dahulu.');
            }
            if (! empty($billTo) && $selectedBillTo) {
                $customerName = $selectedBillTo['name'];
                $customerAddress = ! empty($selectedBillTo['address']) && $selectedBillTo['address'] !== '-'
                    ? $selectedBillTo['address']
                    : null;
                $customerNpwp = ! empty($selectedBillTo['npwp']) && $selectedBillTo['npwp'] !== '-'
                    ? $selectedBillTo['npwp']
                    : null;
                $customerPhone = ! empty($selectedBillTo['phone']) && $selectedBillTo['phone'] !== '-'
                    ? $selectedBillTo['phone']
                    : null;
            } else {
                $customerInfo = CustomerLookupService::lookup($lockedDraft->customer_name);
                $customerName = $customerInfo['name'] ?? $lockedDraft->customer_name;
                $customerAddress = ! empty($customerInfo['address']) && $customerInfo['address'] !== '-'
                    ? $customerInfo['address']
                    : null;
                $customerNpwp = ! empty($customerInfo['npwp']) && $customerInfo['npwp'] !== '-'
                    ? $customerInfo['npwp']
                    : null;
                $customerPhone = ! empty($customerInfo['phone']) && $customerInfo['phone'] !== '-'
                    ? $customerInfo['phone']
                    : null;
            }

            $cleanCode = static function (?string $value): ?string {
                $trimmed = trim((string) $value);

                return ($trimmed === '' || $trimmed === '-') ? null : $trimmed;
            };

            $usesMsiStyle = Brand::usesMsiStyle($lockedDraft->brand);
            $dealer = null;
            $dsaName = $lockedDraft->dsa;
            $resolvedDealerCode = $usesMsiStyle
                ? ($cleanCode($lockedDraft->dealer_code) ?? $cleanCode($lockedDraft->kode_bt))
                : $lockedDraft->dealer_code;

            if (empty($dsaName) || ($usesMsiStyle && $resolvedDealerCode === null)) {
                $dealer = $this->resolveDealerForDraft($lockedDraft, $preloaded['dealers'] ?? null);
                if (empty($dsaName)) {
                    $dsaName = $dealer?->sales_person;
                }
                if ($usesMsiStyle && $resolvedDealerCode === null) {
                    $resolvedDealerCode = $cleanCode($dealer?->kode_bt);
                }
            }

            // 5. Create or regenerate Invoice record in-place (preserving invoice_id, logs, and DataProgram link)
            $invoiceAttributes = [
                'area' => $lockedDraft->areaEnum()->value,
                'brand' => $lockedDraft->brand,
                'invoice_number' => $invoiceNumber,
                'draft_id' => $lockedDraft->id,
                'invoice_type' => $invoiceType,
                'rsm' => $lockedDraft->rsm,
                'dsa' => $dsaName,
                'dealer_code' => $resolvedDealerCode,
                'dealer_name' => $lockedDraft->dealer_name,
                'customer_name' => $customerName,
                'customer_address' => $customerAddress,
                'customer_npwp' => $customerNpwp,
                'customer_phone' => $customerPhone,
                'npwp' => $lockedDraft->npwp,
                'npwp_name' => $lockedDraft->npwp_name,
                'npwp_type' => $lockedDraft->npwp_type,
                'pph_type' => $lockedDraft->pph_type,
                'support_amount' => $supportAmount,
                'dpp' => $dpp,
                'dpp_lain' => $dppLain,
                'ppn' => $ppn,
                'pph' => $pph,
                'netpay' => $netpay,
                'item_code' => $lockedDraft->item_code,
                'item_name' => $lockedDraft->item_name,
                'address' => $lockedDraft->address,
                'email' => $lockedDraft->email,
                'whatsapp' => $lockedDraft->whatsapp,
                'program_name' => $lockedDraft->program_name,
                'program_period' => $lockedDraft->program_period,
                'cn_number' => $lockedDraft->cn_number,
                'no_ref' => $lockedDraft->no_ref,
                'invoice_date' => $lockedDraft->invoice_date ?: date('d/m/Y'),
                'ref_note' => $lockedDraft->ref_note,
                'status' => 'generated',
            ];

            if ($existingInvoice) {
                $existingInvoice->update([
                    ...$invoiceAttributes,
                    'email_sent_at' => null,
                    'whatsapp_sent_at' => null,
                ]);
                $invoice = $existingInvoice->fresh();
            } else {
                $invoice = Invoice::create($invoiceAttributes);
            }

            // 6. Generate PDF file synchronously unless deferred to background batch job
            if ($renderPdf) {
                $pdfPath = $this->renderAndSavePdf($invoice);
                $invoice->update(['pdf_path' => $pdfPath]);
            }

            // 7. Update draft status
            $lockedDraft->update(['status' => 'invoiced']);

            return $invoice;
        });
    }

    /**
     * Resolve Master Dealer for a draft using preloaded batch records when available.
     *
     * @param  Collection<int, Dealer>|null  $preloadedDealers
     */
    private function resolveDealerForDraft(Draft $draft, ?Collection $preloadedDealers = null): ?Dealer
    {
        $usesMsiStyle = Brand::usesMsiStyle($draft->brand);
        $targetBrand = $usesMsiStyle ? (filled($draft->brand) ? (string) $draft->brand : null) : '';
        $draftDealerName = strtoupper(trim((string) $draft->dealer_name));

        if ($preloadedDealers !== null) {
            return $preloadedDealers->first(function (Dealer $dealer) use ($draft, $targetBrand, $draftDealerName): bool {
                if ($targetBrand !== null && (string) $dealer->brand !== $targetBrand) {
                    return false;
                }

                if ((filled($draft->kode_bt) && $dealer->kode_bt === $draft->kode_bt)
                    || (filled($draft->dealer_code) && $dealer->id_realme === $draft->dealer_code)) {
                    return true;
                }

                return ! filled($draft->kode_bt)
                    && ! filled($draft->dealer_code)
                    && $draftDealerName !== ''
                    && strtoupper(trim((string) $dealer->dealer_name)) === $draftDealerName;
            });
        }

        $query = Dealer::withoutGlobalScopes(['area', 'brand'])
            ->when($targetBrand !== null, fn ($q) => $q->where('brand', $targetBrand));

        if (filled($draft->kode_bt) || filled($draft->dealer_code)) {
            $byCode = (clone $query)
                ->where(function ($q) use ($draft): void {
                    if (filled($draft->kode_bt)) {
                        $q->where('kode_bt', $draft->kode_bt);
                    }
                    if (filled($draft->dealer_code)) {
                        filled($draft->kode_bt)
                            ? $q->orWhere('id_realme', $draft->dealer_code)
                            : $q->where('id_realme', $draft->dealer_code);
                    }
                })
                ->first();
            if ($byCode) {
                return $byCode;
            }
        }

        if ($draftDealerName !== '' && $draftDealerName !== '-') {
            return $query->whereRaw('UPPER(TRIM(dealer_name)) = ?', [$draftDealerName])->first();
        }

        return null;
    }

    /**
     * Render and save PDF using DomPDF.
     *
     * @return string Relative storage path
     */
    public function renderAndSavePdf(Invoice $invoice): string
    {
        $filename = "invoices/{$invoice->company_id}/{$invoice->id}.pdf";
        Storage::disk('public')->put($filename, $this->renderPdf($invoice));

        return $filename;
    }

    /**
     * One ZIP holding the PDF of each invoice, e.g. all invoices of a region for its telemarketing. Each PDF is
     * named after its invoice, dealer and program.
     *
     * @param  iterable<Invoice>  $invoices
     */
    public function renderZip(iterable $invoices): string
    {
        return $this->buildZip($invoices, fn (Invoice $invoice): string => $this->pdfFilename($invoice));
    }

    /**
     * One ZIP holding invoice PDFs grouped into folders by region, e.g. "BENGKULU/2611000272 - BSC PONSEL - ...pdf".
     *
     * @param  iterable<Invoice>  $invoices
     */
    public function renderZipByRegion(iterable $invoices): string
    {
        return $this->buildZip($invoices, function (Invoice $invoice): string {
            $region = $invoice->draft?->region ?: $invoice->dealer()?->region;
            $folder = $this->sanitizeArchiveSegment($region ?: 'TANPA REGION', true) ?: 'TANPA REGION';

            return "{$folder}/{$this->pdfFilename($invoice)}";
        });
    }

    /**
     * Assemble a ZIP archive from invoices using a caller-provided relative archive path per invoice.
     *
     * @param  iterable<Invoice>  $invoices
     * @param  callable(Invoice): string  $entryPathResolver
     */
    private function buildZip(iterable $invoices, callable $entryPathResolver): string
    {
        $path = tempnam(sys_get_temp_dir(), 'invoices');
        $zip = new ZipArchive;

        try {
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('File ZIP invoice tidak bisa dibuat.');
            }

            $usedPaths = [];
            foreach ($invoices as $invoice) {
                $entryPath = $this->uniqueArchivePath($entryPathResolver($invoice), $usedPaths);
                $zip->addFromString($entryPath, $this->storedOrRenderedPdf($invoice));
            }
            $zip->close();

            return file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Prevent filename collisions within the same ZIP folder when multiple invoices resolve to the same entry name.
     *
     * @param  array<string, bool>  $usedPaths
     */
    private function uniqueArchivePath(string $entryPath, array &$usedPaths): string
    {
        if (! isset($usedPaths[$entryPath])) {
            $usedPaths[$entryPath] = true;

            return $entryPath;
        }

        $dotPos = strrpos($entryPath, '.');
        $base = $dotPos !== false ? substr($entryPath, 0, $dotPos) : $entryPath;
        $ext = $dotPos !== false ? substr($entryPath, $dotPos) : '';
        $counter = 2;

        do {
            $candidate = "{$base} ({$counter}){$ext}";
            $counter++;
        } while (isset($usedPaths[$candidate]));

        $usedPaths[$candidate] = true;

        return $candidate;
    }

    /**
     * Strip characters disallowed in ZIP directory/file names.
     */
    private function sanitizeArchiveSegment(string $value, bool $uppercase = false): string
    {
        $clean = Str::squish(preg_replace('#[\x00-\x1F\\\\/:*?"<>|]+#', ' ', $value) ?? '');
        $clean = trim($clean, '. ');

        return $uppercase ? strtoupper($clean) : $clean;
    }

    /**
     * The invoice's PDF saved when it was generated, or render and cache it on demand when missing.
     */
    public function storedOrRenderedPdf(Invoice $invoice): string
    {
        $disk = Storage::disk('public');

        if ($invoice->pdf_path && $disk->exists($invoice->pdf_path)) {
            return $disk->get($invoice->pdf_path);
        }

        $pdf = $this->renderPdf($invoice);
        $filename = "invoices/{$invoice->company_id}/{$invoice->id}.pdf";
        $disk->put($filename, $pdf);
        if ($invoice->pdf_path !== $filename) {
            $invoice->forceFill(['pdf_path' => $filename])->saveQuietly();
        }

        return $pdf;
    }

    /**
     * File name of an invoice's PDF inside a ZIP: invoice number, dealer and program, without characters a file name
     * can't hold, e.g. "2610000357 - MAJU HARDWARE - PROGRAM PEAKSEASON SEPTEMBER 2026.pdf".
     */
    private function pdfFilename(Invoice $invoice): string
    {
        $parts = array_filter([$invoice->invoice_number, $invoice->dealer_name, $invoice->program_name], 'filled');
        $name = $this->sanitizeArchiveSegment(implode(' - ', $parts)) ?: "invoice-{$invoice->id}";

        return "{$name}.pdf";
    }

    private function renderPdf(Invoice $invoice): string
    {
        return Pdf::loadView($this->viewName($invoice), ['invoice' => $invoice])
            ->setPaper('a4', 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => false,
                'defaultFont' => 'sans-serif',
            ])
            ->output();
    }

    /**
     * The Blade layout of an invoice by its type.
     */
    private function viewName(Invoice $invoice): string
    {
        return $invoice->templateView();
    }
}
