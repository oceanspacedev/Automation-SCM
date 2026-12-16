<?php

namespace App\Jobs;

use App\Models\Invoice;
use App\Services\CompanyContext;
use App\Services\InvoiceGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class GenerateInvoicePdfsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    /**
     * Create a new job instance.
     *
     * @param  list<int>  $invoiceIds
     */
    public function __construct(
        public array $invoiceIds,
        public int $companyId,
    ) {}

    /**
     * Pre-render PDFs in the background for a chunk of batch-generated invoices.
     */
    public function handle(InvoiceGenerator $generator): void
    {
        if ($this->invoiceIds === []) {
            return;
        }

        app(CompanyContext::class)->run($this->companyId, function () use ($generator): void {
            $invoices = Invoice::withoutGlobalScopes(['area', 'brand'])
                ->with(['draft', 'company'])
                ->whereIn('id', $this->invoiceIds)
                ->whereNull('pdf_path')
                ->get();

            foreach ($invoices as $invoice) {
                try {
                    $pdfPath = $generator->renderAndSavePdf($invoice);
                    $invoice->forceFill(['pdf_path' => $pdfPath])->saveQuietly();
                } catch (\Throwable $e) {
                    Log::warning("Gagal merender PDF latar belakang untuk Invoice #{$invoice->id}: {$e->getMessage()}");
                }
            }
        });
    }
}
