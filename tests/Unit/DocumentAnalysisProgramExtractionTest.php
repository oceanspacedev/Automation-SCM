<?php

namespace Tests\Unit;

use App\Services\DocumentAnalysisService;
use Illuminate\Http\UploadedFile;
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

    public function test_scanner_app_filenames_and_bill_to_text_never_override_dealer_name(): void
    {
        $service = app(DocumentAnalysisService::class);

        foreach (['Pdfgallery', 'PDF Gallery', 'CamScanner', 'WhatsApp Image', 'Adobe Scan 2026', 'Dokumen Baru'] as $appName) {
            $this->assertNull($service->dealerNameOrNull($appName), $appName);
        }

        $this->assertSame('CV. ERA MOBILE ABADI', $service->dealerNameOrNull('CV. ERA MOBILE ABADI'));

        $billToOnlyText = <<<'TEXT'
INVOICE
CV. ERA MOBILE ABADI
No.CN : 2612000293
Reference : 003.001
Ditujukan Kepada: PT MEDIA SELULAR INDONESIA
TEXT;

        $this->assertNull($service->extractDealerNameFromCn([
            'has_file' => true,
            'text' => $billToOnlyText,
            'name' => 'CN_1797663153_PDFGallery_20261219_134359.pdf',
        ]));

        foreach ([
            'PDFGallery_20261219_135233.pdf',
            'CamScanner 19-12-2026.pdf',
            'WhatsApp Image 2026-12-19 at 14.03.11.jpeg',
            'Adobe Scan 19 Dec 2026.pdf',
        ] as $scannerFilename) {
            $this->assertNull($service->extractDealerNameFromCn([
                'has_file' => true,
                'text' => '',
                'name' => $scannerFilename,
            ]), $scannerFilename);
            $this->assertNull($service->extractDealerNameFromAgr([
                'has_file' => true,
                'text' => '',
                'name' => $scannerFilename,
            ]), $scannerFilename);
        }

        $this->assertSame('Newco Cell', $service->extractDealerNameFromCn([
            'has_file' => true,
            'text' => '',
            'name' => 'CN_NEWCO_CELL.pdf',
        ]));

        config(['services.openai_compatible.api_key' => null]);

        $cnUpload = UploadedFile::fake()->createWithContent(
            'CN_1797663153_PDFGallery_20261219_134359.pdf',
            "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% {$billToOnlyText}\n%%EOF\n"
        );

        $inspection = $service->inspectDocumentFiles([
            'program_name' => 'Key Model Sell Through Program - October 2026',
            'region' => 'KEPULAUAN BANGKA BELITUNG',
            'id_real' => '003.001',
            'dealer_name' => 'CV. ERA MOBILE ABADI',
            'sales_name' => 'WANDITO',
            'is_pkp' => false,
        ], [
            'cn' => $cnUpload,
        ]);

        $this->assertNull($inspection['dealer_name']);
        $this->assertFalse($inspection['dealer_mismatch']);
    }
}
