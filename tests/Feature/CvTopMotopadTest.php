<?php

namespace Tests\Feature;

use App\Area;
use App\Models\Brand;
use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\MasterProgram;
use App\Models\ProgramSubmission;
use App\Models\User;
use App\Services\BrandContext;
use App\Services\CompanyContext;
use App\Services\DocumentAnalysisService;
use App\Services\InvoiceGenerator;
use App\Services\ProgramReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CvTopMotopadTest extends TestCase
{
    use RefreshDatabase;

    public function test_motopad_brand_is_seeded_for_cv_top_and_uses_msi_style_without_affecting_realme(): void
    {
        $topId = Company::query()->where('slug', 'top')->value('id') ?? 1;

        $this->assertDatabaseHas('brands', [
            'company_id' => $topId,
            'slug' => 'motopad',
            'name' => 'Motopad',
            'is_active' => true,
        ]);

        app(CompanyContext::class)->run((int) $topId, function (): void {
            app(BrandContext::class)->run('realme', function (): void {
                $this->assertFalse(Brand::usesMsiStyle());
            });

            app(BrandContext::class)->run('motopad', function (): void {
                $this->assertTrue(Brand::usesMsiStyle());
            });
        });

        $this->assertStringEndsWith('/form/motopad', Brand::documentUploadUrl('motopad', Area::Jabar, (int) $topId));
    }

    public function test_cv_top_motopad_master_dealer_is_isolated_from_realme_and_uses_msi_format(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'company_slugs' => ['top', 'msi'],
        ]);

        // Dealer Realme CV TOP (legacy shared master, brand = '')
        Dealer::create([
            'area' => 'jabar',
            'kode_bt' => 'BT09001',
            'id_realme' => 'DL9001',
            'dealer_name' => 'TOKO REALME BANDUNG',
            'region' => 'BIG BANDUNG',
        ]);

        // Tambah Dealer MOTOPAD di CV TOP menggunakan format MSI
        $createRes = $this->actingAs($admin)
            ->postJson('/api/dealers', [
                'brand' => 'motopad',
                'kode_bt' => '550.001',
                'id_realme' => 'ID550001',
                'dealer_name' => 'TOKO MOTOPAD CV TOP',
                'alias' => 'MOTOPAD TOP',
                'sales_person' => 'SALES MOTOPAD TOP',
                'asm' => 'ASM TOP',
                'region' => 'JAWA BARAT',
                'city' => 'BANDUNG',
                'dealer_status' => 'ACTIVE',
                'dealer_category' => 'RETAIL',
                'npwp_type' => 'PKP',
                'rebate_phone' => '081200001111',
            ], ['X-Company' => 'top', 'X-Brand' => 'motopad', 'X-Area' => 'jabar']);

        $createRes->assertCreated()
            ->assertJsonPath('data.brand', 'motopad')
            ->assertJsonPath('data.kode_bt', '550.001')
            ->assertJsonPath('data.asm', 'ASM TOP');

        // Daftar MOTOPAD hanya menampilkan dealer MOTOPAD (tidak tercampur Realme)
        $this->actingAs($admin)
            ->getJson('/api/dealers', ['X-Company' => 'top', 'X-Brand' => 'motopad', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.dealer_name', 'TOKO MOTOPAD CV TOP');

        // Daftar Realme CV TOP tetap hanya menampilkan dealer Realme
        $this->actingAs($admin)
            ->getJson('/api/dealers', ['X-Company' => 'top', 'X-Brand' => 'realme', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.dealer_name', 'TOKO REALME BANDUNG');
    }

    public function test_cv_top_motopad_data_program_uses_msi_enrichment_and_status_options(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'company_slugs' => ['top', 'msi'],
        ]);

        app(CompanyContext::class)->run(1, function (): void {
            app(BrandContext::class)->run('motopad', function (): void {
                DataProgram::create([
                    'area' => 'jabar',
                    'brand' => 'motopad',
                    'kode_bt' => '550.001',
                    'dealer_name' => 'TOKO MOTOPAD CV TOP',
                    'program_name' => 'PROGRAM MOTOPAD DESEMBER 2026',
                    'region' => 'JAWA BARAT',
                    'incentive' => 1000000,
                    'dpp' => 900901,
                    'ppn' => 99099,
                    'nilai_pph' => 18018,
                    'net_pay' => 981982,
                    'wajib_pajak' => 'PKP',
                    'status_potong_purchase' => 'BELUM BISA POTONG',
                    'row_hash' => 'cv_top_motopad_dp_1',
                ]);
            });
        });

        $response = $this->actingAs($admin)
            ->getJson('/api/data-program', ['X-Company' => 'top', 'X-Brand' => 'motopad', 'X-Area' => 'jabar']);

        $response->assertOk()
            ->assertJsonPath('filter_options.status_purchase', ['DICEK PAJAK', 'APPROVED', 'REJECT & AJUKAN ULANG', 'BELUM BISA POTONG'])
            ->assertJsonPath('items.0.dealer_name', 'TOKO MOTOPAD CV TOP')
            ->assertJsonPath('items.0.msi_approval_label', 'BELUM BISA POTONG');
    }

    public function test_unified_motopad_public_form_switches_master_dealers_and_programs_between_cv_top_and_msi(): void
    {
        $msiId = Company::query()->where('slug', 'msi')->value('id') ?? 2;

        // Master Data MOTOPAD untuk CV TOP
        app(CompanyContext::class)->run(1, function (): void {
            app(BrandContext::class)->run('motopad', function (): void {
                Dealer::create([
                    'area' => 'jabar',
                    'brand' => 'motopad',
                    'kode_bt' => 'TOP.001',
                    'dealer_name' => 'DEALER MOTOPAD CV TOP',
                    'region' => 'BIG BANDUNG',
                    'sales_person' => 'SALES TOP',
                    'is_active' => true,
                ]);
                MasterProgram::create([
                    'brand' => 'motopad',
                    'name' => 'PROGRAM MOTOPAD CV TOP 2026',
                    'is_active' => true,
                ]);
            });
        });

        // Master Data MOTOPAD untuk PT MSI
        app(CompanyContext::class)->run((int) $msiId, function (): void {
            app(BrandContext::class)->run('motopad', function (): void {
                Dealer::create([
                    'area' => 'jabar',
                    'brand' => 'motopad',
                    'kode_bt' => 'MSI.001',
                    'dealer_name' => 'DEALER MOTOPAD PT MSI',
                    'region' => 'LAMPUNG',
                    'sales_person' => 'SALES MSI',
                    'is_active' => true,
                ]);
                MasterProgram::create([
                    'brand' => 'motopad',
                    'name' => 'PROGRAM MOTOPAD PT MSI 2026',
                    'is_active' => true,
                ]);
            });
        });

        // Pilih CV TOP -> hanya dapat Master Dealer & Master Program CV TOP MOTOPAD
        $this->getJson('/api/dealers/suggestions', ['X-Company' => 'top', 'X-Brand' => 'motopad', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.dealer_name', 'DEALER MOTOPAD CV TOP');

        $this->getJson('/api/program-submissions/form-options', ['X-Company' => 'top', 'X-Brand' => 'motopad', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('programs', ['PROGRAM MOTOPAD CV TOP 2026']);

        // Pilih PT MSI -> hanya dapat Master Dealer & Master Program PT MSI MOTOPAD
        $this->getJson('/api/dealers/suggestions', ['X-Company' => 'msi', 'X-Brand' => 'motopad', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.dealer_name', 'DEALER MOTOPAD PT MSI');

        $this->getJson('/api/program-submissions/form-options', ['X-Company' => 'msi', 'X-Brand' => 'motopad', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('programs', ['PROGRAM MOTOPAD PT MSI 2026']);
    }

    public function test_cv_top_motopad_draft_import_template_and_batch_delete_follow_msi_rules(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'company_slugs' => ['top', 'msi'],
        ]);

        // Template import draft CV TOP MOTOPAD memakai template MSI (bukan template CV TOP Realme)
        $motopadTemplate = $this->actingAs($admin)
            ->get('/api/drafts/import/template?company=top&brand=motopad');
        $motopadTemplate->assertOk();
        $this->assertStringContainsString('template_import_draft_msi', (string) $motopadTemplate->headers->get('content-disposition'));

        // Template import draft CV TOP Realme tetap memakai template CV TOP
        $realmeTemplate = $this->actingAs($admin)
            ->get('/api/drafts/import/template?company=top&brand=realme');
        $realmeTemplate->assertOk();
        $this->assertStringContainsString('template_import_draft_cv_top', (string) $realmeTemplate->headers->get('content-disposition'));

        // Batch delete draft diizinkan untuk CV TOP MOTOPAD, tetap 403 untuk CV TOP Realme
        $draft = Draft::create([
            'area' => 'jabar',
            'brand' => 'motopad',
            'kode_bt' => '550.001',
            'dealer_code' => '550.001',
            'dealer_name' => 'TOKO MOTOPAD CV TOP',
            'program_name' => 'PROGRAM MOTOPAD DESEMBER 2026',
            'cn_number' => '2612000999',
            'invoice_type' => 'REGULAR',
            'support_amount' => 1000000,
            'dpp' => 900901,
            'ppn' => 99099,
            'pph' => 18018,
            'netpay' => 981982,
        ]);

        $this->actingAs($admin)
            ->postJson('/api/drafts/delete-batch', ['ids' => [$draft->id]], ['X-Company' => 'top', 'X-Brand' => 'realme', 'X-Area' => 'jabar'])
            ->assertStatus(403);

        $this->actingAs($admin)
            ->postJson('/api/drafts/delete-batch', ['ids' => [$draft->id]], ['X-Company' => 'top', 'X-Brand' => 'motopad', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_dashboard_can_filter_separately_between_realme_and_motopad_on_cv_top(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'company_slugs' => ['top', 'msi'],
        ]);

        DataProgram::create([
            'area' => 'jabar',
            'brand' => 'realme',
            'kode_bt' => 'BT01001',
            'dealer_name' => 'TOKO REALME',
            'program_name' => 'PROGRAM REALME',
            'region' => 'BIG BANDUNG',
            'status_potong_purchase' => 'BISA DI POTONG',
            'row_hash' => 'dash_realme_1',
        ]);

        DataProgram::create([
            'area' => 'jabar',
            'brand' => 'motopad',
            'kode_bt' => '550.001',
            'dealer_name' => 'TOKO MOTOPAD',
            'program_name' => 'PROGRAM MOTOPAD',
            'region' => 'LAMPUNG',
            'status_potong_purchase' => 'SUDAH POTONG',
            'row_hash' => 'dash_motopad_1',
        ]);

        // Semua brand = 2 data program
        $this->actingAs($admin)
            ->getJson('/api/dashboard', ['X-Company' => 'top'])
            ->assertOk()
            ->assertJsonPath('program.totals.data_program', 2);

        // Filter Realme = hanya 1 data program (area Jawa Barat tampil)
        $this->actingAs($admin)
            ->getJson('/api/dashboard?brand=realme', ['X-Company' => 'top'])
            ->assertOk()
            ->assertJsonPath('program.totals.data_program', 1)
            ->assertJsonPath('program.totals.bisa_potong', 1)
            ->assertJsonPath('program.regions.0.area', 'Jawa Barat');

        // Filter Motopad = hanya 1 data program (tanpa label area Jawa Barat)
        // Dropdown available_regions khusus Motopad tidak mencampurkan region BIG Jabar/Jateng milik Realme
        $motopadDashboard = $this->actingAs($admin)
            ->getJson('/api/dashboard?brand=motopad', ['X-Company' => 'top'])
            ->assertOk()
            ->assertJsonPath('program.totals.data_program', 1)
            ->assertJsonPath('program.totals.sudah_potong', 1)
            ->assertJsonPath('program.regions.0.area', '')
            ->assertJsonPath('program.regions.0.region', 'LAMPUNG');

        $motopadRegions = $motopadDashboard->json('available_regions');
        $this->assertContains('JABODETABEK', $motopadRegions);
        $this->assertContains('SULAWESI SELATAN', $motopadRegions);
        $this->assertNotContains('JAWA BARAT', $motopadRegions);
        $this->assertNotContains('JAWA TENGAH', $motopadRegions);
        $this->assertNotContains('BIG BANDUNG', $motopadRegions);
        $this->assertNotContains('BIG CIREBON', $motopadRegions);
    }

    public function test_cv_top_invoice_displays_kode_bt_or_shop_code_from_draft_and_master_dealer_instead_of_dash(): void
    {
        Dealer::create([
            'area' => 'jabar',
            'brand' => 'motopad',
            'kode_bt' => '550.001',
            'dealer_name' => 'UTAMA TECNOLOGY COMPUTER',
            'region' => 'ACEH',
            'sales_person' => 'SALES ACEH',
        ]);

        // 1. Draft Motopad CV TOP dengan kode_bt (Shop Code) tetapi dealer_code kosong -> generate invoice mengisi dealer_code & tampil di PDF/preview
        $draft = Draft::create([
            'area' => 'jabar',
            'brand' => 'motopad',
            'kode_bt' => '550.001',
            'dealer_code' => null,
            'dealer_name' => 'UTAMA TECNOLOGY COMPUTER',
            'customer_name' => 'CV TOP SELULAR',
            'program_name' => 'PROGRAM MOTOPAD DESEMBER 2026',
            'cn_number' => '2612000777',
            'invoice_type' => 'REGULAR',
            'support_amount' => 1000000,
            'dpp' => 900901,
            'ppn' => 99099,
            'pph' => 18018,
            'netpay' => 981982,
            'status' => 'ready',
        ]);

        $invoice = app(InvoiceGenerator::class)->generate($draft, 'CV TOP SELULAR', renderPdf: false);
        $this->assertSame('550.001', $invoice->dealer_code);

        $html = view($invoice->templateView(), ['invoice' => $invoice->load('draft')])->render();
        $this->assertStringContainsString('UTAMA TECNOLOGY COMPUTER (550.001)', $html);

        // 2. Invoice lama yang dealer_code & draft.kode_bt kosong tetap menarik kode_bt / Shop Code dari Master Dealer CV TOP
        $draft->update(['kode_bt' => null]);
        $invoice->update(['dealer_code' => null]);
        $invoice->refresh()->load('draft');

        $this->assertSame('550.001', $invoice->displayDealerCode());
        $fallbackHtml = view($invoice->templateView(), ['invoice' => $invoice])->render();
        $this->assertStringContainsString('UTAMA TECNOLOGY COMPUTER (550.001)', $fallbackHtml);

        // 3. Brand Realme CV TOP tetap seperti semula (tidak diubah ke kode_bt jika dealer_code kosong)
        Dealer::create([
            'area' => 'jabar',
            'kode_bt' => 'BT09999',
            'dealer_name' => 'TOKO REALME TANPA CODE',
            'region' => 'BIG BANDUNG',
        ]);
        $realmeDraft = Draft::create([
            'area' => 'jabar',
            'brand' => 'realme',
            'kode_bt' => 'BT09999',
            'dealer_code' => null,
            'dealer_name' => 'TOKO REALME TANPA CODE',
            'customer_name' => 'CV TOP SELULAR',
            'program_name' => 'PROGRAM REALME 2026',
            'cn_number' => 'CN-REALME-999',
            'invoice_type' => 'NPS FL',
            'support_amount' => 500000,
            'dpp' => 500000,
            'ppn' => 0,
            'pph' => 10000,
            'netpay' => 490000,
            'status' => 'ready',
        ]);
        $realmeInvoice = app(InvoiceGenerator::class)->generate($realmeDraft, 'CV TOP SELULAR', renderPdf: false);
        $this->assertNull($realmeInvoice->dealer_code);
        $this->assertSame('-', $realmeInvoice->displayDealerCode());
    }

    public function test_motopad_agreement_is_optional_for_both_cv_top_and_msi_while_cv_top_realme_keeps_it_required(): void
    {
        $msiId = (int) (Company::query()->where('slug', 'msi')->value('id') ?? 2);

        $this->assertFalse(Brand::requiresAgreement('motopad', 1));
        $this->assertFalse(Brand::requiresAgreement('motopad', $msiId));
        $this->assertTrue(Brand::requiresAgreement('realme', 1));

        // 1. Motopad CV TOP Non-PKP tanpa Agreement -> LENGKAP & BISA DI POTONG
        app(CompanyContext::class)->run(1, function (): void {
            app(BrandContext::class)->run('motopad', function (): void {
                $submission = ProgramSubmission::create([
                    'area' => 'jabar',
                    'brand' => 'motopad',
                    'row_hash' => 'motopad_top_no_agr_sub',
                    'region' => 'SUMATERA BAG. UTARA',
                    'id_real' => 'BT10377',
                    'dealer_name' => 'DEA STAR PONSEL',
                    'program_name' => 'PROGRAM INSENTIF FL MOTOPAD NOVEMBER 2026',
                    'net_pay' => 30744,
                    'credit_note_url' => 'https://example.com/cn-motopad-top.pdf',
                    'agreement_url' => null,
                    'tax_invoice_url' => null,
                ]);

                $dp = DataProgram::create([
                    'area' => 'jabar',
                    'brand' => 'motopad',
                    'row_hash' => 'motopad_top_no_agr_dp',
                    'region' => 'SUMATERA BAG. UTARA',
                    'kode_bt' => 'BT10377',
                    'dealer_name' => 'DEA STAR PONSEL',
                    'program_name' => 'PROGRAM INSENTIF FL (SELL OUT) MOTOPAD NOVEMBER 2026',
                    'wajib_pajak' => 'NON PKP',
                    'net_pay' => 30744,
                    'ppn' => 0,
                ]);

                $completeness = app(DocumentAnalysisService::class)->evaluateCompleteness($submission);
                $this->assertTrue($completeness['is_complete']);
                $this->assertSame('LENGKAP', $completeness['cek_dokumen']);

                $result = app(ProgramReconciliationService::class)->reconcileSingle($dp, force: true);
                $this->assertTrue($result['success']);
                $this->assertFalse($result['requires_agreement']);
                $this->assertSame('BISA DI POTONG', $dp->fresh()->status_potong_purchase);
                $this->assertSame('LENGKAP', $dp->fresh()->cek_dokumen);
            });
        });

        // 2. Motopad PT MSI Non-PKP tanpa Agreement -> LENGKAP & BISA DI POTONG
        app(CompanyContext::class)->run($msiId, function (): void {
            app(BrandContext::class)->run('motopad', function (): void {
                $submission = ProgramSubmission::create([
                    'area' => 'jabar',
                    'brand' => 'motopad',
                    'row_hash' => 'motopad_msi_no_agr_sub',
                    'region' => 'LAMPUNG',
                    'id_real' => '550.009',
                    'dealer_name' => 'TOKO MOTOPAD MSI',
                    'program_name' => 'PROGRAM MOTOPAD MSI NOVEMBER 2026',
                    'net_pay' => 50000,
                    'credit_note_url' => 'https://example.com/cn-motopad-msi.pdf',
                    'agreement_url' => null,
                    'tax_invoice_url' => null,
                ]);

                $dp = DataProgram::create([
                    'area' => 'jabar',
                    'brand' => 'motopad',
                    'row_hash' => 'motopad_msi_no_agr_dp',
                    'region' => 'LAMPUNG',
                    'kode_bt' => '550.009',
                    'dealer_name' => 'TOKO MOTOPAD MSI',
                    'program_name' => 'PROGRAM MOTOPAD MSI NOVEMBER 2026',
                    'wajib_pajak' => 'NON PKP',
                    'net_pay' => 50000,
                    'ppn' => 0,
                ]);

                $result = app(ProgramReconciliationService::class)->reconcileSingle($dp, force: true);
                $this->assertTrue($result['success']);
                $this->assertFalse($result['requires_agreement']);
                $this->assertSame('BISA DI POTONG', $dp->fresh()->status_potong_purchase);
                $this->assertSame('LENGKAP', $dp->fresh()->cek_dokumen);
            });
        });

        // 3. Realme CV TOP Non-PKP tanpa Agreement -> tetap AGR BELUM ADA & BELUM BISA POTONG
        app(CompanyContext::class)->run(1, function (): void {
            app(BrandContext::class)->run('realme', function (): void {
                $submission = ProgramSubmission::create([
                    'area' => 'jabar',
                    'brand' => 'realme',
                    'row_hash' => 'realme_top_no_agr_sub',
                    'region' => 'BIG BANDUNG',
                    'id_real' => 'BT01234',
                    'dealer_name' => 'TOKO REALME BANDUNG',
                    'program_name' => 'PROGRAM DSA NOVEMBER 2026',
                    'net_pay' => 50000,
                    'credit_note_url' => 'https://example.com/cn-realme.pdf',
                    'agreement_url' => null,
                    'tax_invoice_url' => null,
                ]);

                $dp = DataProgram::create([
                    'area' => 'jabar',
                    'brand' => 'realme',
                    'row_hash' => 'realme_top_no_agr_dp',
                    'region' => 'BIG BANDUNG',
                    'kode_bt' => 'BT01234',
                    'dealer_name' => 'TOKO REALME BANDUNG',
                    'program_name' => 'PROGRAM DSA NOVEMBER 2026',
                    'wajib_pajak' => 'NON PKP',
                    'net_pay' => 50000,
                    'ppn' => 0,
                ]);

                $result = app(ProgramReconciliationService::class)->reconcileSingle($dp, force: true);
                $this->assertTrue($result['success']);
                $this->assertTrue($result['requires_agreement']);
                $this->assertSame('BELUM BISA POTONG', $dp->fresh()->status_potong_purchase);
                $this->assertSame('AGR BELUM ADA', $dp->fresh()->cek_dokumen);
            });
        });
    }
}
