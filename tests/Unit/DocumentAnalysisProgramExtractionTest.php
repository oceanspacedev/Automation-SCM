<?php

namespace Tests\Unit;

use App\Services\DocumentAnalysisService;
use ReflectionMethod;
use Tests\TestCase;

class DocumentAnalysisProgramExtractionTest extends TestCase
{
    public function test_msi_invoice_table_header_is_not_captured_and_wrapped_program_description_is_extracted(): void
    {
        $ocrText = <<<'TEXT'
INVOICE
ONE CELLULER
No.CN : 2611000388
No. Deskripsi Jumlah Harga Satuan Total
1 Marketing Service Fee September 2026 Key Model Sell
Through Program ONE CELLULER
1 Rp 54.054 Rp 54.054
DPP : Rp 54.054
DPP LAIN : Rp 0
PPN 12% : Rp 0
JUMLAH : Rp 54.054
PPH 2,5% : Rp 1.351
NET PAY : Rp 52.703
TEXT;

        $service = app(DocumentAnalysisService::class);

        $docProgram = $service->extractProgramNameFromDoc([
            'has_file' => true,
            'text' => $ocrText,
            'name' => 'invoice.pdf',
        ]);

        $this->assertNull($docProgram);

        $extractItems = new ReflectionMethod(DocumentAnalysisService::class, 'extractMsiItemsFromText');
        $items = $extractItems->invoke($service, $ocrText, 'ONE CELLULER');

        $this->assertCount(1, $items);
        $this->assertSame('September 2026 Key Model Sell Through Program', $items[0]['clean_name']);
        $this->assertSame(54054.0, $items[0]['dpp']);
        $this->assertTrue(
            $service->isProgramNameMatching('September 2026 Key Model Sell Through Program', $items[0]['clean_name'])
        );
    }
}
