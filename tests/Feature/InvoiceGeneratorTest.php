<?php

namespace Tests\Feature;

use App\Jobs\GenerateInvoicePdfsJob;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\Invoice;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\InvoiceGenerator;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InvoiceGeneratorTest extends TestCase
{
    use RefreshDatabase;

    private InvoiceGenerator $generator;

    protected function setUp(): void
    {
        parent::setUp();

        // API selain login, form publik & webhook butuh login
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->generator = app(InvoiceGenerator::class);
    }

    public function test_can_generate_dsa_invoice_from_draft(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-001',
            'dealer_code' => 'DLR001',
            'dealer_name' => 'PT Mitra Sejahtera',
            'customer_name' => 'John Doe',
            'support_amount' => 10000000,
            'pph_type' => 'BADAN',
            'npwp_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        $invoice = $this->generator->generate($draft);

        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertEquals('DSA', $invoice->invoice_type);
        $this->assertSame('CN-GEN-001', $invoice->invoice_number);
        $this->assertEquals(9009009, $invoice->dpp);
        $this->assertEquals(8258258, $invoice->dpp_lain);
        $this->assertEquals(990991, $invoice->ppn);
        $this->assertEquals(180180, $invoice->pph);
        $this->assertEquals(9819820, $invoice->netpay);

        // Verify draft updated to invoiced
        $this->assertEquals('invoiced', $draft->fresh()->status);
    }

    public function test_dsa_invoice_reads_dsa_instead_of_rsm(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-DSA-001',
            'dealer_code' => 'DLR003',
            'dealer_name' => 'CERMAT CELL',
            'customer_name' => 'CERMAT CELL',
            'rsm' => 'JOSEPH',
            'dsa' => 'DODI SUPRIATNA',
            'support_amount' => 1000000,
            'pph_type' => 'BADAN',
            'npwp_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        $invoice = $this->generator->generate($draft);

        $this->assertSame('DODI SUPRIATNA', $invoice->dsa);
        $this->assertSame('DODI SUPRIATNA', $invoice->dsa_name);
        $this->assertSame('JOSEPH', $invoice->rsm);

        $html = view('invoices.dsa', ['invoice' => $invoice])->render();
        $this->assertStringContainsString('DODI SUPRIATNA', $html);
        $this->assertStringContainsString('Nama DSA :', $html);
        $this->assertStringContainsString('Mohon lakukan transfer ke rekening bank berikut:', $html);
        $this->assertStringContainsString('Saldo program dapat digunakan maksimal 30 hari sejak tanggal terbit.', $html);

        $htmlNps = view('invoices.nps-fl', ['invoice' => $invoice])->render();
        $this->assertStringContainsString('Nama NPS FL :', $htmlNps);
        $this->assertStringContainsString('Mohon lakukan transfer ke rekening bank berikut:', $htmlNps);
        $this->assertStringContainsString('Saldo program dapat digunakan maksimal 30 hari sejak tanggal terbit.', $htmlNps);
    }

    public function test_can_generate_nps_fl_invoice_from_draft(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-002',
            'dealer_code' => 'DLR002',
            'dealer_name' => 'CV Maju Lancar',
            'support_amount' => 5000000,
            'pph_type' => 'PRIBADI',
            'npwp_type' => 'PRIBADI',
            'invoice_type' => 'NPS FL',
            'status' => 'ready',
        ]);

        $invoice = $this->generator->generate($draft);

        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertEquals('NPS FL', $invoice->invoice_type);
        $this->assertEquals('invoiced', $draft->fresh()->status);
    }

    public function test_cannot_generate_duplicate_invoice_from_same_draft(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-003',
            'dealer_code' => 'DLR003',
            'dealer_name' => 'PT Makmur Sentosa',
            'support_amount' => 10000000,
            'pph_type' => 'BADAN',
            'npwp_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        // First generation succeeds
        $this->generator->generate($draft);

        // Second generation must throw Exception
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('sudah pernah di-generate');

        $this->generator->generate($draft->fresh());
    }

    public function test_invalid_invoice_type_fails(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-004',
            'dealer_code' => 'DLR004',
            'support_amount' => 1000000,
            'pph_type' => 'BADAN',
            'invoice_type' => 'INVALID_TYPE',
            'status' => 'ready',
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Tipe invoice tidak valid');

        $this->generator->generate($draft);
    }

    public function test_invoice_preview_route(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-005',
            'dealer_code' => 'DLR005',
            'dealer_name' => 'PT Sukses Mandiri',
            'support_amount' => 10000000,
            'pph_type' => 'BADAN',
            'npwp_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        $invoice = $this->generator->generate($draft);

        $response = $this->get("/invoices/{$invoice->id}/preview");
        $response->assertStatus(200);
        $response->assertSee('INVOICE');
        $response->assertSee('Nama DSA');
        $response->assertSee($invoice->invoice_number);
    }

    public function test_can_use_cn_number_as_invoice_number(): void
    {
        $draft = Draft::create([
            'dealer_code' => 'DLCB0369',
            'dealer_name' => 'MAJU HARDWARE',
            'customer_name' => 'CV TOP SELULAR',
            'support_amount' => 835701,
            'dpp' => 835701,
            'dpp_lain' => 766059,
            'ppn' => 91927,
            'pph' => 16714,
            'netpay' => 910914,
            'item_code' => '38000016',
            'item_name' => 'MARKETING SERVICE FEE',
            'cn_number' => '2608000043',
            'invoice_date' => '9/10/2026',
            'invoice_type' => 'NPS FL',
            'rsm' => '0',
            'status' => 'ready',
        ]);

        $invoice = $this->generator->generate($draft);

        $this->assertEquals('2608000043', $invoice->invoice_number);
        $this->assertEquals('CV TOP SELULAR', $invoice->customer_name);
        $this->assertStringContainsString('Pekalipan', $invoice->customer_address);
        $this->assertEquals('31.352.339.1-426.000', $invoice->customer_npwp);
    }

    public function test_invoice_is_not_generated_without_an_unused_cn_number(): void
    {
        $draftData = ['dealer_name' => 'MAJU HARDWARE', 'support_amount' => 1000000, 'invoice_type' => 'DSA', 'status' => 'ready'];
        $this->generator->generate(Draft::create([...$draftData, 'cn_number' => '2608000043']));

        $draftWithoutCn = Draft::create($draftData);
        $draftWithUsedCn = Draft::create([...$draftData, 'cn_number' => '2608000043']);

        $this->postJson('/api/invoices/generate-all', ['ids' => [$draftWithoutCn->id, $draftWithUsedCn->id]])
            ->assertJsonPath('generated_count', 0)
            ->assertJsonPath('failed_count', 2);

        $this->assertSame(1, Invoice::count());
        $this->assertSame('ready', $draftWithoutCn->fresh()->status);
        $this->assertSame('ready', $draftWithUsedCn->fresh()->status);
    }

    public function test_can_bulk_generate_invoices_for_all_ready_drafts(): void
    {
        Draft::create([
            'cn_number' => 'CN-GEN-006',
            'dealer_code' => 'DLR010',
            'dealer_name' => 'Dealer A',
            'support_amount' => 1000000,
            'pph_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        Draft::create([
            'cn_number' => 'CN-GEN-007',
            'dealer_code' => 'DLR011',
            'dealer_name' => 'Dealer B',
            'support_amount' => 2000000,
            'pph_type' => 'PRIBADI',
            'invoice_type' => 'NPS FL',
            'status' => 'ready',
        ]);

        Draft::create([
            'cn_number' => 'CN-GEN-008',
            'dealer_code' => 'DLR012',
            'dealer_name' => 'Dealer C',
            'support_amount' => 3000000,
            'invoice_type' => 'NPS FL',
            'status' => 'error',
        ]);

        $response = $this->postJson('/api/invoices/generate-all');
        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'generated_count' => 2,
        ]);

        $this->assertEquals(2, Invoice::count());
        $this->assertEquals(2, Draft::where('status', 'invoiced')->count());
        $this->assertEquals(1, Draft::where('status', 'error')->count());
    }

    public function test_can_bulk_generate_invoices_for_selected_drafts_only(): void
    {
        $draft1 = Draft::create([
            'cn_number' => 'CN-GEN-009',
            'dealer_code' => 'DLR020',
            'dealer_name' => 'Dealer Selected 1',
            'support_amount' => 1000000,
            'pph_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        $draft2 = Draft::create([
            'cn_number' => 'CN-GEN-010',
            'dealer_code' => 'DLR021',
            'dealer_name' => 'Dealer Selected 2',
            'support_amount' => 2000000,
            'pph_type' => 'PRIBADI',
            'invoice_type' => 'NPS FL',
            'status' => 'ready',
        ]);

        $draft3 = Draft::create([
            'cn_number' => 'CN-GEN-011',
            'dealer_code' => 'DLR022',
            'dealer_name' => 'Dealer Not Selected',
            'support_amount' => 1500000,
            'pph_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        // Only generate for draft1 and draft2
        $response = $this->postJson('/api/invoices/generate-batch', [
            'ids' => [$draft1->id, $draft2->id],
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'generated_count' => 2,
        ]);

        $this->assertEquals('invoiced', $draft1->fresh()->status);
        $this->assertEquals('invoiced', $draft2->fresh()->status);
        // draft3 must remain ready
        $this->assertEquals('ready', $draft3->fresh()->status);
        $this->assertEquals(2, Invoice::count());
    }

    public function test_can_generate_invoice_with_cv_top_bill_to(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-012',
            'dealer_code' => 'DLR030',
            'dealer_name' => 'Toko Pelanggan',
            'customer_name' => 'CV OKEY MEGAH PERKASA', // Originally customer is toko
            'support_amount' => 5000000,
            'pph_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        $invoice = $this->generator->generate($draft, 'CV TOP');

        $this->assertEquals('CV TOP SELULAR', $invoice->customer_name);
        $this->assertStringContainsString('Pekalipan', $invoice->customer_address);
        $this->assertEquals('31.352.339.1-426.000', $invoice->customer_npwp);
    }

    public function test_can_generate_invoice_with_pt_rism_bill_to(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-013',
            'dealer_code' => 'DLR031',
            'dealer_name' => 'Toko Pelanggan 2',
            'customer_name' => 'CV OKEY MEGAH PERKASA',
            'support_amount' => 5000000,
            'pph_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        $invoice = $this->generator->generate($draft, 'PT RISM');

        $this->assertEquals('PT RETAIL INDONESIA SELALU MAJU', $invoice->customer_name);
        $this->assertStringContainsString('MANGGA DUA SQUARE', $invoice->customer_address);
        $this->assertEquals('61.186.183.2-044.000', $invoice->customer_npwp);
    }

    public function test_can_generate_invoice_with_pt_msi_bill_to(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-014',
            'dealer_code' => 'DLR032',
            'dealer_name' => 'Toko Pelanggan 3',
            'customer_name' => 'CV OKEY MEGAH PERKASA',
            'support_amount' => 5000000,
            'pph_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        $invoice = $this->generator->generate($draft, 'PT MSI');

        $this->assertEquals('PT MEDIA SELULAR INDONESIA', $invoice->customer_name);
        $this->assertStringContainsString('Kedawung', $invoice->customer_address);
        $this->assertEquals('01.555.666.7-011.000', $invoice->customer_npwp);
    }

    public function test_api_generate_single_with_bill_to(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-015',
            'dealer_code' => 'DLR033',
            'dealer_name' => 'Toko Pelanggan 4',
            'customer_name' => 'Customer Biasa',
            'support_amount' => 3000000,
            'pph_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        $response = $this->postJson("/api/invoices/generate/{$draft->id}", [
            'bill_to' => 'PT RISM',
        ]);

        $response->assertStatus(200);
        $invoice = Invoice::where('draft_id', $draft->id)->first();
        $this->assertNotNull($invoice);
        $this->assertEquals('PT RETAIL INDONESIA SELALU MAJU', $invoice->customer_name);
    }

    public function test_api_generate_all_with_bill_to(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-016',
            'dealer_code' => 'DLR034',
            'dealer_name' => 'Toko Pelanggan 5',
            'customer_name' => 'Customer Biasa',
            'support_amount' => 3000000,
            'pph_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        $response = $this->postJson('/api/invoices/generate-all', [
            'ids' => [$draft->id],
            'bill_to' => 'CV TOP',
        ]);

        $response->assertStatus(200);
        $invoice = Invoice::where('draft_id', $draft->id)->first();
        $this->assertNotNull($invoice);
        $this->assertEquals('CV TOP SELULAR', $invoice->customer_name);
    }

    public function test_bill_to_options_endpoint(): void
    {
        $response = $this->getJson('/api/bill-to-options');

        $response->assertStatus(200);
        $response->assertJsonFragment(['code' => 'CV TOP']);
        $response->assertJsonFragment(['code' => 'PT RISM']);
        $response->assertJsonFragment(['code' => 'PT MSI']);
    }

    public function test_can_generate_regular_invoice_from_draft(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-017',
            'dealer_code' => 'DLR035',
            'dealer_name' => 'CV Sumber Rezeki',
            'customer_name' => 'Pelanggan Regular',
            'support_amount' => 6000000,
            'pph_type' => 'BADAN',
            'npwp_type' => 'BADAN',
            'invoice_type' => 'REGULAR',
            'status' => 'ready',
        ]);

        $invoice = $this->generator->generate($draft);

        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertEquals('REGULAR', $invoice->invoice_type);
        $this->assertEquals('invoiced', $draft->fresh()->status);
    }

    public function test_regular_invoice_preview_does_not_display_nama_dsa_or_nama_nps_fl(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-GEN-018',
            'dealer_code' => 'DLR036',
            'dealer_name' => 'CV Sejahtera Abadi',
            'customer_name' => 'Pelanggan Regular 2',
            'support_amount' => 4500000,
            'pph_type' => 'BADAN',
            'npwp_type' => 'BADAN',
            'invoice_type' => 'REGULAR',
            'status' => 'ready',
        ]);

        $invoice = $this->generator->generate($draft);

        $response = $this->get("/invoices/{$invoice->id}/preview");
        $response->assertStatus(200);
        $response->assertSee('INVOICE');
        $response->assertSee('Nomor Invoice');
        $response->assertSee('Tanggal Invoice');
        $response->assertDontSee('Nama DSA');
        $response->assertDontSee('Nama NPS FL');
        $response->assertSee($invoice->invoice_number);
    }

    public function test_msi_invoice_uses_msi_template_while_cv_top_remains_unchanged(): void
    {
        $cvTop = Company::query()->firstOrCreate(
            ['slug' => 'top'],
            ['name' => 'CV TOP SELULAR', 'default_brand' => 'realme']
        );
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA', 'default_brand' => 'itel']
        );

        $msiInvoice = app(CompanyContext::class)->run($msi->id, function () {
            Customer::create([
                'code' => 'PT MSI',
                'name' => 'PT MEDIA SELULAR INDONESIA',
                'address' => "Jalan Tuparev Rt.004 Rw.001 Kedawung Cirebon,\nJawa Barat, 45153",
                'npwp' => '0317377463426600',
                'phone' => '+62 819-3617-2924',
                'is_active' => true,
            ]);

            Dealer::create([
                'area' => 'jabar',
                'kode_bt' => '004.046',
                'id_realme' => 'ID409841',
                'dealer_name' => 'BSC PONSEL',
                'region' => 'BENGKULU',
                'sales_person' => 'ANGGA FRANSISKA',
                'asm' => 'VACANT BENGKULU',
            ]);

            $msiDraft = Draft::create([
                'area' => 'jabar',
                'brand' => 'itel',
                'cn_number' => '2611000272',
                'dealer_code' => 'ID409841',
                'kode_bt' => '004.046',
                'dealer_name' => 'BSC PONSEL',
                'address' => 'JL YOSS SUDARSO LUBUK LINGGAU, TABA JEMEKEH KEC',
                'region' => 'BENGKULU',
                'dsa' => 'ANGGA FRANSISKA',
                'customer_name' => 'PT MEDIA SELULAR INDONESIA',
                'item_name' => 'Marketing Service Fee September 2026 Key Model Sell Through Program BSC PONSEL',
                'program_name' => 'Key Model Sell Through Program',
                'program_period' => 'September 2026',
                'real_qty' => 3,
                'support_amount' => 120000,
                'dpp' => 108108,
                'dpp_lain' => 0,
                'ppn' => 0,
                'pph' => 2703,
                'netpay' => 105405,
                'pph_type' => 'PRIBADI',
                'npwp_type' => 'PRIBADI',
                'invoice_type' => 'REGULAR',
                'invoice_date' => '2026-11-11',
                'status' => 'ready',
            ]);

            return $this->generator->generate($msiDraft, 'PT MSI');
        });

        $this->assertSame('invoices.msi', $msiInvoice->templateView());
        $this->assertSame('+62 819-3617-2924', $msiInvoice->customer_phone);

        $preview = $this->get("/invoices/{$msiInvoice->id}/preview?company=msi");
        $preview->assertStatus(200);
        $preview->assertSee('No.CN');
        $preview->assertSee('2611000272');
        $preview->assertSee('11/11/2026');
        $preview->assertSee('PO. No.');
        $preview->assertSee('Reference');
        $preview->assertSee('004.046');
        $preview->assertSee('REGION');
        $preview->assertSee('BENGKULU');
        $preview->assertSee('Ditujukan Kepada:');
        $preview->assertSee('PT MEDIA SELULAR INDONESIA');
        $preview->assertSee('Tlp : +62 819-3617-2924');
        $preview->assertSee('ANGGA FRANSISKA');
        $preview->assertSee('Harga Satuan');
        $preview->assertSee('PPH 2,5% :');
        $preview->assertSee('Rabu, 11/11/2026');
        $preview->assertSee('Saldo program dapat digunakan maksimal 30 hari sejak tanggal terbit.');

        $topInvoice = app(CompanyContext::class)->run($cvTop->id, function () {
            $topDraft = Draft::create([
                'cn_number' => 'CN-TOP-KEEP-001',
                'dealer_code' => 'DLR999',
                'dealer_name' => 'CV TOP PARTNER',
                'support_amount' => 1000000,
                'pph_type' => 'BADAN',
                'npwp_type' => 'BADAN',
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);

            return $this->generator->generate($topDraft, 'CV TOP');
        });
        $this->assertSame('invoices.regular', $topInvoice->templateView());
    }

    public function test_download_zip_groups_generated_invoices_into_region_folders_and_isolates_company(): void
    {
        Storage::fake('public');

        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        app(CompanyContext::class)->run($msi->id, function () {
            Customer::create([
                'code' => 'PT MSI',
                'name' => 'PT MEDIA SELULAR INDONESIA',
                'address' => 'Jalan Tuparev Cirebon',
                'npwp' => '0317377463426600',
                'is_active' => true,
            ]);

            $draftA = Draft::create([
                'area' => 'jabar',
                'cn_number' => '2611000272',
                'dealer_code' => 'ID409841',
                'dealer_name' => 'BSC PONSEL',
                'region' => 'BENGKULU',
                'program_name' => 'Sell Through',
                'support_amount' => 120000,
                'pph_type' => 'PRIBADI',
                'npwp_type' => 'NON PKP',
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);

            $draftB = Draft::create([
                'area' => 'jabar',
                'cn_number' => '2611000273',
                'dealer_code' => 'ID409842',
                'dealer_name' => 'JAYA CELL',
                'region' => 'LAMPUNG',
                'program_name' => 'Sell Through',
                'support_amount' => 150000,
                'pph_type' => 'PRIBADI',
                'npwp_type' => 'NON PKP',
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);

            $draftNoRegion = Draft::create([
                'area' => 'jabar',
                'cn_number' => '2611000274',
                'dealer_code' => 'ID409843',
                'dealer_name' => 'TANPA REG CELL',
                'region' => null,
                'program_name' => 'Sell Through',
                'support_amount' => 100000,
                'pph_type' => 'PRIBADI',
                'npwp_type' => 'NON PKP',
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);

            $this->generator->generate($draftA, 'PT MSI');
            $this->generator->generate($draftB, 'PT MSI');
            $this->generator->generate($draftNoRegion, 'PT MSI');
        });

        // CV TOP invoice must not leak into MSI ZIP
        Draft::create([
            'cn_number' => 'CN-TOP-ONLY-1',
            'dealer_code' => 'DLR-TOP',
            'dealer_name' => 'TOKO TOP',
            'region' => 'CIREBON',
            'program_name' => 'Program TOP',
            'support_amount' => 1000000,
            'pph_type' => 'BADAN',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);
        $topDraft = Draft::where('cn_number', 'CN-TOP-ONLY-1')->firstOrFail();
        $this->generator->generate($topDraft, 'CV TOP');

        $response = $this->get('/api/invoices/download-zip', ['X-Company' => 'msi', 'X-Area' => 'jabar']);
        $response->assertOk();
        $this->assertStringContainsString('application/zip', (string) $response->headers->get('Content-Type'));

        $tmpZip = tempnam(sys_get_temp_dir(), 'test_zip_');
        file_put_contents($tmpZip, $response->getContent());

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tmpZip) === true);

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($tmpZip);

        $this->assertSame([
            'BENGKULU/2611000272 - BSC PONSEL - Sell Through.pdf',
            'LAMPUNG/2611000273 - JAYA CELL - Sell Through.pdf',
            'TANPA REGION/2611000274 - TANPA REG CELL - Sell Through.pdf',
        ], $entries);
    }

    public function test_download_zip_returns_422_when_no_invoices_match(): void
    {
        $this->getJson('/api/invoices/download-zip?search=NON_EXISTENT_CN_999')
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_bulk_generate_queues_pdf_rendering_prevents_in_batch_duplicate_cn_and_caches_on_demand_download(): void
    {
        Queue::fake();
        Storage::fake('public');

        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA', 'default_brand' => 'itel']
        );

        app(CompanyContext::class)->run($msi->id, function (): void {
            Customer::create([
                'code' => 'PT MSI',
                'name' => 'PT MEDIA SELULAR INDONESIA',
                'address' => 'Jalan Tuparev Cirebon',
                'npwp' => '0317377463426600',
                'is_active' => true,
            ]);

            Dealer::create([
                'area' => 'jabar',
                'kode_bt' => '004.046',
                'id_realme' => 'ID409841',
                'dealer_name' => 'BSC PONSEL',
                'sales_person' => 'ANGGA FRANSISKA',
            ]);

            Draft::create([
                'area' => 'jabar',
                'brand' => 'itel',
                'cn_number' => '2612000101',
                'no_ref' => '2612000201',
                'kode_bt' => '004.046',
                'dealer_code' => 'ID409841',
                'dealer_name' => 'BSC PONSEL',
                'program_name' => 'Program Batch A',
                'support_amount' => 120000,
                'npwp_type' => 'NON PKP',
                'pph_type' => 'PRIBADI',
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);

            Draft::create([
                'area' => 'jabar',
                'brand' => 'itel',
                'cn_number' => '2612000102',
                'kode_bt' => '004.047',
                'dealer_code' => 'ID409842',
                'dealer_name' => 'SECOND CELL',
                'dsa' => 'SALES DUA',
                'program_name' => 'Program Batch A',
                'support_amount' => 150000,
                'npwp_type' => 'PKP',
                'pph_type' => 'BADAN',
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);

            // Duplikat CN di batch yang sama harus tetap ditolak
            Draft::create([
                'area' => 'jabar',
                'brand' => 'itel',
                'cn_number' => '2612000101',
                'kode_bt' => '004.048',
                'dealer_name' => 'DUPLICATE CN CELL',
                'program_name' => 'Program Batch A',
                'support_amount' => 100000,
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);
        });

        $this->postJson('/api/invoices/generate-all', ['bill_to' => 'PT MSI'], ['X-Company' => 'msi', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('generated_count', 2)
            ->assertJsonPath('failed_count', 1);

        $inv1 = Invoice::withoutGlobalScopes()->where('company_id', $msi->id)->where('invoice_number', '2612000101')->firstOrFail();
        $inv2 = Invoice::withoutGlobalScopes()->where('company_id', $msi->id)->where('invoice_number', '2612000102')->firstOrFail();

        $this->assertSame('ANGGA FRANSISKA', $inv1->dsa);
        $this->assertNull($inv1->pdf_path);
        $this->assertNull($inv2->pdf_path);

        Queue::assertPushed(GenerateInvoicePdfsJob::class, function (GenerateInvoicePdfsJob $job) use ($inv1, $inv2, $msi): bool {
            return $job->companyId === $msi->id
                && $job->invoiceIds === [$inv1->id, $inv2->id];
        });

        // Download on-demand sebelum queue worker jalan tetap berhasil dan meng-cache pdf_path
        $this->get("/invoices/{$inv1->id}/pdf?company=msi")->assertOk();
        $inv1->refresh();
        $this->assertNotNull($inv1->pdf_path);
        Storage::disk('public')->assertExists($inv1->pdf_path);

        // Jalankan job background -> merender invoice tersisa (inv2) tanpa error
        (new GenerateInvoicePdfsJob([$inv1->id, $inv2->id], $msi->id))->handle($this->generator);
        $inv2->refresh();
        $this->assertNotNull($inv2->pdf_path);
        Storage::disk('public')->assertExists($inv2->pdf_path);
    }

    public function test_invoices_index_returns_program_options_and_filters_by_program_name(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        app(CompanyContext::class)->run($msi->id, function (): void {
            $draft1 = Draft::create([
                'area' => 'jabar',
                'brand' => 'tecno',
                'cn_number' => 'INV-PROG-001',
                'kode_bt' => '001.101',
                'dealer_code' => '001.101',
                'dealer_name' => 'TOKO ALPHA',
                'program_name' => 'Key Model Sell Through October 2026',
                'program_period' => 'Oktober 2026',
                'support_amount' => 100000,
                'invoice_type' => 'REGULAR',
                'status' => 'invoiced',
            ]);

            $draft2 = Draft::create([
                'area' => 'jabar',
                'brand' => 'tecno',
                'cn_number' => 'INV-PROG-002',
                'kode_bt' => '001.102',
                'dealer_code' => '001.102',
                'dealer_name' => 'TOKO BETA',
                'program_name' => 'Bonus Sell Out November 2026',
                'program_period' => 'November 2026',
                'support_amount' => 150000,
                'invoice_type' => 'REGULAR',
                'status' => 'invoiced',
            ]);

            Invoice::create([
                'draft_id' => $draft1->id,
                'area' => 'jabar',
                'brand' => 'tecno',
                'invoice_number' => 'INV-PROG-001',
                'cn_number' => 'INV-PROG-001',
                'invoice_date' => '2026-12-16',
                'invoice_type' => 'REGULAR',
                'dealer_name' => 'TOKO ALPHA',
                'dealer_code' => '001.101',
                'customer_name' => 'PT MEDIA SELULAR INDONESIA',
                'program_name' => 'Key Model Sell Through October 2026',
                'program_period' => 'Oktober 2026',
                'support_amount' => 100000,
                'netpay' => 98000,
                'status' => 'generated',
            ]);

            Invoice::create([
                'draft_id' => $draft2->id,
                'area' => 'jabar',
                'brand' => 'tecno',
                'invoice_number' => 'INV-PROG-002',
                'cn_number' => 'INV-PROG-002',
                'invoice_date' => '2026-12-16',
                'invoice_type' => 'REGULAR',
                'dealer_name' => 'TOKO BETA',
                'dealer_code' => '001.102',
                'customer_name' => 'PT MEDIA SELULAR INDONESIA',
                'program_name' => 'Bonus Sell Out November 2026',
                'program_period' => 'November 2026',
                'support_amount' => 150000,
                'netpay' => 147000,
                'status' => 'generated',
            ]);
        });

        $headers = ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'];

        $this->getJson('/api/invoices', $headers)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('filter_options.programs', [
                'Bonus Sell Out November 2026',
                'Key Model Sell Through October 2026',
            ]);

        $this->getJson('/api/invoices?program='.urlencode('Key Model Sell Through October 2026'), $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice_number', 'INV-PROG-001')
            ->assertJsonPath('data.0.program_name', 'Key Model Sell Through October 2026');

        $this->getJson('/api/invoices?search=November', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice_number', 'INV-PROG-002');
    }
}
