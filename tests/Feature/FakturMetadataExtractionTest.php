<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DataProgram;
use App\Models\ProgramSubmission;
use App\Models\User;
use App\Services\BrandContext;
use App\Services\CompanyContext;
use App\Services\DocumentAnalysisService;
use App\Services\ProgramReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FakturMetadataExtractionTest extends TestCase
{
    use RefreshDatabase;

    private function buildPdfWithStream(string $streamContent, bool $compress = true): string
    {
        $payload = $compress ? gzcompress($streamContent) : $streamContent;

        return "%PDF-1.4\n1 0 obj\n<< /Length ".strlen($payload)." >>\nstream\n{$payload}\nendstream\nendobj\n%%EOF";
    }

    public function test_extracts_coretax_17_digit_no_faktur_and_tgl_faktur_even_with_tj_kerning_splits(): void
    {
        $pdfStream = implode("\n", [
            'BT',
            '(Faktur Pajak) Tj',
            '[(Kode dan Nomor Seri Faktur Pajak: ) -10 (0400) -2 (260054) -3 (7302330)] TJ',
            '(Pengusaha Kena Pajak: CV. BENGKALIS PONSEL) Tj',
            '(NPWP: 0312345678900001) Tj',
            '(Harga Jual / Penggantian 1.000.000) Tj',
            '(Dasar Pengenaan Pajak 916.667) Tj',
            '(Jumlah PPN 110.000) Tj',
            '[(KOTA BENGKALIS, ) -5 (21 ) -2 (Des) -1 (ember ) -3 (2026)] TJ',
            '(Ditandatangani secara elektronik) Tj',
            'ET',
        ]);

        $pdfBytes = $this->buildPdfWithStream($pdfStream, compress: true);
        $service = app(DocumentAnalysisService::class);
        $extractedText = $service->extractPdfText($pdfBytes);
        $meta = $service->extractFakturMetaFromInfo(['text' => $extractedText]);

        $this->assertSame('04002600547302330', $meta['no_faktur']);
        $this->assertSame('21/12/2026', $meta['tgl_faktur']);
    }

    public function test_extracts_classic_efaktur_number_and_date_from_pdf_text(): void
    {
        $pdfStream = implode("\n", [
            'BT',
            '(Kode dan Nomor Seri Faktur Pajak : 010.008-26.12345678) Tj',
            '(JAKARTA SELATAN, 5 November 2026) Tj',
            '(Ditandatangani secara elektronik) Tj',
            'ET',
        ]);

        $service = app(DocumentAnalysisService::class);
        $text = $service->extractPdfText($this->buildPdfWithStream($pdfStream, compress: false));
        $meta = $service->extractFakturMetaFromInfo(['text' => $text]);

        $this->assertSame('010.008-26.12345678', $meta['no_faktur']);
        $this->assertSame('05/11/2026', $meta['tgl_faktur']);
    }

    public function test_inspect_document_files_rescues_no_faktur_and_tgl_faktur_from_pdf_when_ai_returns_null(): void
    {
        config([
            'services.ai_router.base_url' => 'https://ai.example.test/v1',
            'services.ai_router.api_key' => 'test-key',
            'services.ai_router.model' => 'test-model',
        ]);

        Http::fake([
            'https://ai.example.test/*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'dealer_name' => 'CV. BENGKALIS PONSEL',
                            'dealer_mismatch' => false,
                            'cn_program_name' => 'Key Model Sell Through Program - October 2026',
                            'cn_program_mismatch' => false,
                            'is_complete' => true,
                            'cek_dokumen' => 'LENGKAP',
                            'status_potong_purchase' => 'BISA DI POTONG',
                            'keterangan' => 'Lengkap',
                            'incentive' => 1110000,
                            'dpp' => 1000000,
                            'dpp_lain' => 916667,
                            'ppn' => 110000,
                            'nilai_pph' => 20000,
                            'net_pay' => 1090000,
                            'cek_pajak_tarif_pph' => 0,
                            'has_stamp' => true,
                            'has_signature' => true,
                            'has_npwp' => true,
                            'note_pph' => 'ok',
                            'no_faktur' => null,
                            'tgl_faktur' => null,
                            'faktur_dpp' => 1000000,
                            'faktur_dpp_lain' => 916667,
                            'faktur_ppn' => 110000,
                            'doc_validation' => [
                                'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                'faktur' => ['status' => 'valid', 'actual_type' => 'faktur', 'message' => 'OK'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        $cnPdf = $this->buildPdfWithStream('BT (INVOICE CREDIT NOTE CV. BENGKALIS PONSEL Key Model Sell Through Program - October 2026) Tj ET');
        $fakturPdf = $this->buildPdfWithStream('BT (Faktur Pajak) Tj (Kode dan Nomor Seri Faktur Pajak: 04002600998877665) Tj (KOTA BENGKALIS, 21 Desember 2026) Tj (Ditandatangani secara elektronik) Tj ET');

        $cnFile = UploadedFile::fake()->createWithContent('cn.pdf', $cnPdf);
        $fakturFile = UploadedFile::fake()->createWithContent('faktur.pdf', $fakturPdf);

        $msiId = (int) (Company::query()->where('slug', 'msi')->value('id') ?? 2);
        $result = app(CompanyContext::class)->run($msiId, function () use ($cnFile, $fakturFile): array {
            return app(DocumentAnalysisService::class)->inspectDocumentFiles([
                'dealer_name' => 'CV. BENGKALIS PONSEL',
                'program_name' => 'Key Model Sell Through Program - October 2026',
                'is_pkp' => true,
                'is_pkp_master' => true,
            ], [
                'cn' => $cnFile,
                'faktur' => $fakturFile,
            ]);
        });

        $this->assertSame('04002600998877665', $result['financial']['no_faktur']);
        $this->assertSame('21/12/2026', $result['financial']['tgl_faktur']);
    }

    public function test_reconciliation_and_data_program_index_recover_missing_no_faktur_and_tgl_fp(): void
    {
        $fakturPdf = $this->buildPdfWithStream('BT (Faktur Pajak) Tj (Kode dan Nomor Seri Faktur Pajak: 04002600776655443) Tj (PADANG, 21 Desember 2026) Tj (Ditandatangani secara elektronik) Tj ET');
        $fakturUrl = 'https://files.example.test/faktur-ardash.pdf';

        Http::fake([
            $fakturUrl => Http::response($fakturPdf, 200, ['Content-Type' => 'application/pdf']),
        ]);

        $msi = Company::query()->firstOrCreate(['slug' => 'msi'], ['name' => 'PT MEDIA SELULAR INDONESIA']);
        $admin = User::factory()->create(['role' => 'admin', 'company_slugs' => ['top', 'msi']]);

        app(CompanyContext::class)->run($msi->id, function () use ($fakturUrl): void {
            app(BrandContext::class)->run('tecno', function () use ($fakturUrl): void {
                $submission = ProgramSubmission::create([
                    'area' => 'jabar',
                    'brand' => 'tecno',
                    'row_hash' => 'ardash_sub_1',
                    'region' => 'SUMATERA BARAT',
                    'id_real' => '027.016',
                    'dealer_name' => 'PT ARDASH SUMBAR INDONESIA',
                    'program_name' => 'Key Model Sell Through Program - October 2026',
                    'dpp' => 1000000,
                    'ppn' => 110000,
                    'net_pay' => 1090000,
                    'credit_note_url' => 'https://files.example.test/cn-ardash.pdf',
                    'tax_invoice_url' => $fakturUrl,
                    'no_faktur' => null,
                    'tgl_faktur' => null,
                ]);

                $dp = DataProgram::create([
                    'area' => 'jabar',
                    'brand' => 'tecno',
                    'row_hash' => 'ardash_dp_1',
                    'region' => 'SUMATERA BARAT',
                    'kode_bt' => '027.016',
                    'dealer_name' => 'PT ARDASH SUMBAR INDONESIA',
                    'program_name' => 'Key Model Sell Through Program - October 2026',
                    'wajib_pajak' => 'PKP',
                    'dpp' => 1000000,
                    'ppn' => 110000,
                    'net_pay' => 1090000,
                    'cek_fp' => $fakturUrl,
                    'no_faktur_pajak' => null,
                ]);

                app(ProgramReconciliationService::class)->reconcileSingle($dp, $submission, force: true);

                $this->assertSame('04002600776655443', $submission->fresh()->no_faktur);
                $this->assertSame('21/12/2026', $submission->fresh()->tgl_faktur);
                $this->assertSame('04002600776655443', $dp->fresh()->no_faktur_pajak);

                // Juga cek fallback attachTglFp di DataProgramController ketika no_faktur_pajak di DB masih kosong tapi cek_fp cocok
                $dp->update(['no_faktur_pajak' => null]);
            });
        });

        $this->actingAs($admin)
            ->getJson('/api/data-program', ['X-Company' => 'msi', 'X-Brand' => 'tecno', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('items.0.no_faktur_pajak', '04002600776655443')
            ->assertJsonPath('items.0.tgl_fp', '21/12/2026');
    }

    public function test_faktur_backfill_command_fills_existing_blank_pkp_rows(): void
    {
        $fakturPdf = $this->buildPdfWithStream('BT (Faktur Pajak) Tj (Kode dan Nomor Seri Faktur Pajak: 04002600112233445) Tj (PEKANBARU, 21 Desember 2026) Tj (Ditandatangani secara elektronik) Tj ET');
        $fakturUrl = 'https://files.example.test/faktur-gunung-mas.pdf';

        Http::fake([
            $fakturUrl => Http::response($fakturPdf, 200, ['Content-Type' => 'application/pdf']),
        ]);

        $msi = Company::query()->firstOrCreate(['slug' => 'msi'], ['name' => 'PT MEDIA SELULAR INDONESIA']);

        $ids = app(CompanyContext::class)->run($msi->id, function () use ($fakturUrl): array {
            app(BrandContext::class)->run('tecno', function () use ($fakturUrl, &$subId, &$dpId): void {
                $sub = ProgramSubmission::create([
                    'area' => 'jabar',
                    'brand' => 'tecno',
                    'row_hash' => 'gunung_mas_sub',
                    'dealer_name' => 'PT. GUNUNG MAS SELULER SHOP',
                    'program_name' => 'Key Model Sell Through Program - October 2026',
                    'tax_invoice_url' => $fakturUrl,
                    'no_faktur' => null,
                    'tgl_faktur' => null,
                ]);
                $dp = DataProgram::create([
                    'area' => 'jabar',
                    'brand' => 'tecno',
                    'row_hash' => 'gunung_mas_dp',
                    'dealer_name' => 'PT. GUNUNG MAS SELULER SHOP',
                    'program_name' => 'Key Model Sell Through Program - October 2026',
                    'wajib_pajak' => 'PKP',
                    'cek_fp' => $fakturUrl,
                    'no_faktur_pajak' => null,
                ]);
                $subId = $sub->id;
                $dpId = $dp->id;
            });

            return ['sub' => $subId, 'dp' => $dpId];
        });

        $this->artisan('faktur:backfill', ['--company' => 'msi'])
            ->assertSuccessful();

        $this->assertDatabaseHas('program_submissions', [
            'id' => $ids['sub'],
            'no_faktur' => '04002600112233445',
            'tgl_faktur' => '21/12/2026',
        ]);

        $this->assertDatabaseHas('data_programs', [
            'id' => $ids['dp'],
            'no_faktur_pajak' => '04002600112233445',
        ]);
    }
}
