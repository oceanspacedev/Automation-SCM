<?php

namespace Tests\Feature;

use App\Jobs\ImportDealerFile;
use App\Models\Customer;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\EmailAccount;
use App\Models\GoogleToken;
use App\Models\Invoice;
use App\Models\ProgramSubmission;
use App\Models\TelemarketingContact;
use App\Models\User;
use App\Services\CompanyCache;
use App\Services\CompanyContext;
use App\Services\CustomerLookupService;
use App\Services\DataResetService;
use App\Services\DealerImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CompanyIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function msi(callable $callback): mixed
    {
        return app(CompanyContext::class)->run(2, $callback(...));
    }

    public function test_users_only_open_the_companies_assigned_to_them(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $this->getJson('/api/companies', ['X-Company' => 'msi'])->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['slug' => 'msi', 'name' => 'PT MEDIA SELULAR INDONESIA']);
        $this->getJson('/api/drafts', ['X-Company' => 'msi'])->assertOk();
        $this->getJson('/api/drafts')->assertOk();

        $topOnly = User::factory()->create(['role' => 'scm', 'company_slugs' => ['top']]);
        $this->actingAs($topOnly);
        $this->getJson('/api/companies')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'top');
        $this->getJson('/api/drafts', ['X-Company' => 'msi'])->assertForbidden();
        $this->getJson('/api/drafts', ['X-Company' => 'unknown'])->assertNotFound();
        $this->getJson('/api/drafts')->assertOk();

        $msiOnly = User::factory()->create(['role' => 'ar', 'company_slugs' => ['msi']]);
        $this->actingAs($msiOnly);
        $this->getJson('/api/companies', ['X-Company' => 'top'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'msi');
        $this->getJson('/api/drafts', ['X-Company' => 'top'])->assertForbidden();
        $this->getJson('/api/drafts', ['X-Company' => 'msi'])->assertOk();

        $both = User::factory()->create(['role' => 'pajak', 'company_slugs' => ['top', 'msi']]);
        $this->actingAs($both);
        $this->getJson('/api/companies')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/data-program', ['X-Company' => 'top'])->assertOk();
        $this->getJson('/api/data-program', ['X-Company' => 'msi'])->assertOk();
    }

    public function test_msi_data_program_keeps_both_check_columns_independent(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $row = $this->msi(fn () => DataProgram::create(['row_hash' => 'msi-grid', 'kode_bt' => 'SHOP-01']));
        $this->msi(fn () => Dealer::create(['kode_bt' => 'SHOP-01', 'dealer_name' => 'Dealer MSI', 'asm' => 'Ayu']));
        foreach (['msi_cek_1' => 'A', 'msi_cek_2' => 'B'] as $field => $value) {
            $payload = ['field' => $field, 'rows' => [['id' => $row->id, 'value' => $value]]];
            $this->putJson('/api/data-program/bulk', $payload, ['X-Company' => 'msi'])->assertOk();
            $this->putJson('/api/data-program/bulk', $payload, ['X-Company' => 'top'])->assertUnprocessable();
        }
        $this->getJson('/api/data-program', ['X-Company' => 'msi'])->assertOk()
            ->assertJsonPath('items.0.asm', 'Ayu')
            ->assertJsonPath('items.0.msi_cek_1', 'A')
            ->assertJsonPath('items.0.msi_cek_2', 'B');
    }

    public function test_brand_lists_and_public_lookup_follow_the_requested_company(): void
    {
        $this->getJson('/api/brands')->assertJsonPath('data.0.slug', 'realme');
        $brands = $this->getJson('/api/brands?company=msi')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['itel', 'tecno', 'villaon', 'motorola', 'motopad'], array_column($brands, 'slug'));

        $this->actingAs(User::factory()->create(['role' => 'scm', 'company_slugs' => ['top', 'msi']]));
        $this->getJson('/api/drafts', ['X-Company' => 'msi', 'X-Brand' => 'realme'])->assertUnprocessable();
        $this->getJson('/api/drafts', ['X-Company' => 'top', 'X-Brand' => 'itel'])->assertUnprocessable();
    }

    public function test_master_codes_can_repeat_between_companies_and_updates_cannot_cross_the_boundary(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $top = $this->postJson('/api/dealers', ['kode_bt' => 'BT001', 'dealer_name' => 'Top Dealer'])
            ->assertCreated()->json('data.id');
        $msi = $this->postJson('/api/dealers', ['kode_bt' => 'BT001', 'dealer_name' => 'MSI Dealer', 'company_id' => 1], ['X-Company' => 'msi'])
            ->assertCreated()->json('data.id');
        $this->assertDatabaseHas('dealers', ['id' => $top, 'company_id' => 1, 'dealer_name' => 'Top Dealer']);
        $this->assertDatabaseHas('dealers', ['id' => $msi, 'company_id' => 2]);
        $this->deleteJson("/api/dealers/{$top}", [], ['X-Company' => 'msi'])->assertNotFound();
        $this->putJson("/api/dealers/{$top}", ['kode_bt' => 'BT001', 'dealer_name' => 'Changed'], ['X-Company' => 'msi'])->assertNotFound();
        $this->postJson('/api/dealers', ['kode_bt' => 'BT001', 'dealer_name' => 'Duplicate'], ['X-Company' => 'msi'])
            ->assertUnprocessable()->assertJsonValidationErrors('kode_bt');
    }

    public function test_same_cn_generates_separate_invoices_and_pdf_files_without_cross_company_access(): void
    {
        Http::fake();
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['role' => 'scm', 'company_slugs' => ['top', 'msi']]));
        $payload = ['cn_number' => 'CN-100', 'dealer_name' => 'Dealer', 'support_amount' => 1000000, 'program_name' => 'Program', 'invoice_type' => 'DSA'];
        $top = $this->postJson('/api/drafts', $payload)->assertCreated()->json('data.id');
        $msi = $this->postJson('/api/drafts', $payload, ['X-Company' => 'msi'])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('drafts', ['id' => $msi, 'company_id' => 2, 'brand' => 'itel']);
        $this->postJson("/api/invoices/generate/{$top}")->assertOk();
        $this->msi(fn () => Customer::create(['code' => 'PT MSI', 'name' => 'PT MSI', 'is_active' => true]));
        $this->postJson("/api/invoices/generate/{$msi}", ['bill_to' => 'PT MSI'], ['X-Company' => 'msi'])->assertOk();
        $topInvoice = Invoice::firstOrFail();
        $msiInvoice = $this->msi(fn () => Invoice::firstOrFail());
        $this->assertNotSame($topInvoice->pdf_path, $msiInvoice->pdf_path);
        Storage::disk('public')->assertExists([$topInvoice->pdf_path, $msiInvoice->pdf_path]);
        $this->getJson("/api/invoices/{$topInvoice->id}", ['X-Company' => 'msi'])->assertNotFound();
        $this->get("/invoices/{$msiInvoice->id}/preview?company=msi")->assertOk();
        $this->get("/invoices/{$msiInvoice->id}/preview")->assertNotFound();
        $this->postJson('/api/invoices/delete-batch', ['ids' => [$topInvoice->id]], ['X-Company' => 'msi'])
            ->assertUnprocessable();
        $this->assertDatabaseHas('invoices', ['id' => $topInvoice->id]);
        $this->msi(fn () => DataProgram::query()->update(['cek_dokumen' => 'LENGKAP']));
        $this->assertSame(0, Invoice::whereUploadedToForm()->count());
        $this->assertSame(1, Invoice::whereNotUploadedToForm()->count());
        $this->assertSame(1, $this->msi(fn () => Invoice::whereUploadedToForm()->count()));
        $this->msi(fn () => app(DataResetService::class)->reset(['drafts', 'invoices'], null, null));
        $this->assertDatabaseHas('drafts', ['id' => $top]);
        $this->assertDatabaseMissing('drafts', ['id' => $msi]);
    }

    public function test_settings_and_queued_import_status_are_isolated_and_failure_restores_context(): void
    {
        Queue::fake();
        Storage::fake('local');
        CompanyCache::forever('setting', 'top-value');
        $this->msi(function (): void {
            $this->assertNull(CompanyCache::get('setting'));
            CompanyCache::forever('setting', 'msi-value');
            ImportDealerFile::start(UploadedFile::fake()->create('msi.xlsx'), false, 'SCM', 'dealers');
            $this->assertSame('queued', ImportDealerFile::status()['state']);
        });
        $this->assertNull(ImportDealerFile::status());
        $this->assertSame('top-value', CompanyCache::get('setting'));
        Queue::assertPushed(ImportDealerFile::class, function (ImportDealerFile $job): bool {
            $this->assertSame(2, $job->companyId);
            $restored = unserialize(serialize($job));
            $restored->failed(new \RuntimeException('Worker stopped'));
            $this->assertSame(1, app(CompanyContext::class)->id());
            $this->assertNull(ImportDealerFile::status());
            $this->assertSame('failed', $this->msi(fn () => ImportDealerFile::status()['state']));

            return true;
        });
    }

    public function test_replace_import_does_not_replace_the_other_company_dealers(): void
    {
        Dealer::create(['kode_bt' => 'BT001', 'dealer_name' => 'Top Dealer']);
        $this->msi(fn () => Dealer::create(['kode_bt' => 'OLD', 'dealer_name' => 'Old MSI']));
        $sheet = new Spreadsheet;
        $sheet->getActiveSheet()->fromArray([
            ['ID Customer', 'Nama Customer', 'Big Area', 'Reffnote'],
            ['BT001', 'MSI Dealer', 'JABAR', 'REALME - DP BANDUNG'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'msi-import').'.xlsx';
        try {
            (new Xlsx($sheet))->save($path);
            $this->msi(fn () => app(DealerImportService::class)->import($path, true));
        } finally {
            @unlink($path);
        }
        $this->assertDatabaseHas('dealers', ['company_id' => 1, 'kode_bt' => 'BT001', 'dealer_name' => 'Top Dealer']);
        $this->assertDatabaseHas('dealers', ['company_id' => 2, 'kode_bt' => 'BT001', 'dealer_name' => 'MSI Dealer']);
        $this->assertDatabaseMissing('dealers', ['company_id' => 2, 'kode_bt' => 'OLD']);
    }

    public function test_msi_does_not_fall_back_to_legacy_customer_identity_or_phone_numbers(): void
    {
        config(['services.wag.ar_phone' => '62811111111']);
        $this->msi(function (): void {
            $this->assertSame([], CustomerLookupService::getBillToOptions());
            $this->assertNull(CustomerLookupService::getBillTo('CV TOP'));
            $this->assertSame('-', CustomerLookupService::lookup('PT MSI')['npwp']);
            $this->assertSame('', config('services.wag.ar_phone'));
            Customer::create(['code' => 'PT MSI', 'name' => 'PT MSI', 'is_active' => true]);
            $this->assertSame('PT MSI', CustomerLookupService::getBillToOptions()[0]['name']);
        });
        $this->assertSame('62811111111', config('services.wag.ar_phone'));
        $this->assertFalse(Customer::where('code', 'PT MSI')->exists());
    }

    public function test_full_spreadsheet_sync_and_background_commands_only_change_their_company(): void
    {
        Http::fake();
        $top = DataProgram::create(['row_hash' => 'row_2', 'dealer_name' => 'TOP', 'tgl_share_cn' => '01/11/2026', 'lama_pending' => '0']);
        $this->postJson('/api/webhooks/data-program?company=msi', [
            'start_row' => 2, 'is_full_sync' => true,
            'rows' => [['MSI DEALER', 'PROGRAM 1', 'BT001', 'PROGRAM DSA AGUSTUS 2026', '2026', 'BIG BANDUNG']],
        ])->assertOk()->assertJsonPath('saved_count', 1);
        $this->assertDatabaseHas('data_programs', ['id' => $top->id, 'company_id' => 1, 'dealer_name' => 'TOP']);
        $this->assertDatabaseHas('data_programs', ['company_id' => 2, 'row_hash' => 'row_2', 'dealer_name' => 'MSI DEALER']);
        $msi = $this->msi(fn () => DataProgram::firstOrFail());
        $this->msi(fn () => $msi->update(['tgl_share_cn' => '01/11/2026', 'lama_pending' => '0']));
        $this->travelTo(now()->setDate(2026, 11, 25));
        $this->artisan('company:run', ['company' => 'msi', 'task' => 'pending'])->assertSuccessful();
        $this->assertSame('0', $top->fresh()->getRawOriginal('lama_pending'));
        $this->assertSame('24', $this->msi(fn () => $msi->fresh()->getRawOriginal('lama_pending')));
        $this->assertSame(1, app(CompanyContext::class)->id());
    }

    public function test_disconnecting_msi_google_account_keeps_the_top_account(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $top = GoogleToken::create(['account_email' => 'top@example.com', 'access_token' => 'top-token']);
        $msi = $this->msi(fn () => GoogleToken::create(['account_email' => 'msi@example.com', 'access_token' => 'msi-token']));
        $this->postJson('/api/google/disconnect', [], ['X-Company' => 'msi'])->assertOk();
        $this->assertDatabaseHas('google_tokens', ['id' => $top->id]);
        $this->assertDatabaseMissing('google_tokens', ['id' => $msi->id]);
    }

    public function test_msi_data_program_export_excludes_cv_top_and_uses_msi_layout(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        DataProgram::create([
            'row_hash' => 'top-export-1',
            'brand' => 'realme',
            'area' => 'jabar',
            'kode_bt' => 'BT05875',
            'dealer_name' => 'CV. GRACE MANDIRI UTAMA',
            'program_name' => 'PROGRAM SO REALME STORE',
            'net_pay' => 500000,
        ]);

        $this->msi(function (): void {
            Dealer::create([
                'area' => 'jabar',
                'kode_bt' => '028.061',
                'dealer_name' => 'RULLY CELL',
                'asm' => 'A DESWAN FIRNANDO',
            ]);

            $draft = Draft::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'cn_number' => '2612000101',
                'kode_bt' => '028.061',
                'dealer_name' => 'RULLY CELL',
                'item_name' => 'MARKETING SERVICE FEE TECNO RULLY CELL',
                'program_name' => 'PROGRAM TECNO DESEMBER 2026',
                'invoice_type' => 'REGULAR',
                'invoice_date' => '2026-12-09',
                'support_amount' => 120000,
                'status' => 'invoiced',
            ]);

            DataProgram::create([
                'row_hash' => 'msi-tecno-1',
                'brand' => 'tecno',
                'area' => 'jabar',
                'draft_id' => $draft->id,
                'kode_bt' => '028.061',
                'dealer_name' => 'RULLY CELL',
                'sales_person' => 'AGUS IZHA MAHENDRA',
                'telemarketing' => 'TRIA LESTARI',
                'region' => 'SUMATERA SELATAN',
                'program_name' => 'PROGRAM TECNO DESEMBER 2026',
                'wajib_pajak' => 'PRIBADI',
                'trf_pph' => 'PRIBADI',
                'incentive' => 120000,
                'dpp' => 108108.11,
                'nilai_pph' => 2702.70,
                'net_pay' => 105405.41,
                'status_potong_purchase' => 'BISA DI POTONG',
            ]);

            DataProgram::create([
                'row_hash' => 'msi-itel-1',
                'brand' => 'itel',
                'area' => 'jabar',
                'kode_bt' => '028.999',
                'dealer_name' => 'ITEL ONLY STORE',
                'program_name' => 'PROGRAM ITEL',
            ]);
        });

        $msiExcel = $this->get('/api/data-program/export?company=msi&area=jabar&brand=tecno&format=xlsx')->assertOk();
        $this->assertStringContainsString('data_program_msi_', (string) $msiExcel->headers->get('Content-Disposition'));
        $rows = $this->downloadedSpreadsheetRows($msiExcel);

        $this->assertCount(2, $rows);
        $this->assertSame('CODE SHOP', $rows[0][0]);
        $this->assertSame('DEALER', $rows[0][1]);
        $this->assertSame('ASM', $rows[0][3]);
        $this->assertSame('PPH 23 2%', $rows[0][10]);
        $this->assertSame('PPH 23 15%', $rows[0][11]);
        $this->assertSame('PPH 21 2,5%', $rows[0][12]);
        $this->assertSame('PPH FINAL 0,5%', $rows[0][13]);
        $this->assertSame('028.061', $rows[1][0]);
        $this->assertSame('RULLY CELL', $rows[1][1]);
        $this->assertSame('A DESWAN FIRNANDO', $rows[1][3]);
        $this->assertNull($rows[1][10]);
        $this->assertNull($rows[1][11]);
        $this->assertEquals(2702.70, $rows[1][12]);
        $this->assertNull($rows[1][13]);
        $this->assertSame('MARKETING SERVICE FEE TECNO RULLY CELL', $rows[1][15]);
        $this->assertSame('12/9/2026', $rows[1][16]);
        $this->assertSame('NON PKP', $rows[1][18]);
        $this->assertSame('2612000101', $rows[1][22]);
        $this->assertSame('TANGGAL FAKTUR PAJAK', $rows[0][24]);
        $this->assertNull($rows[1][24]);
        $this->assertSame('KETERANGAN APPROVAL', $rows[0][25]);
        $this->assertSame('DICEK PAJAK', $rows[1][25]);
        $this->assertSame('PO / SJ', $rows[0][27]);
        $this->assertSame('NO TRANSAKSI', $rows[0][28]);
        $this->assertSame('KTP', $rows[0][33]);
        $this->assertSame('BANK', $rows[0][34]);
        $this->assertSame('NO REKENING', $rows[0][35]);
        $this->assertSame('NAMA PEMILIK BANK', $rows[0][36]);
        $this->assertNull($rows[1][27]);
        $this->assertNull($rows[1][28]);

        // DAY di MSI dihitung dari TANGGAL PROGRAM (msi_tanggal_program, format M/d/Y seperti 10/7/2026 -> 66 hari)
        $this->travelTo(now()->setDate(2026, 12, 12));
        $msiRow = $this->msi(fn () => DataProgram::where('row_hash', 'msi-tecno-1')->firstOrFail());
        $this->putJson('/api/data-program/bulk', [
            'field' => 'msi_tanggal_program',
            'rows' => [['id' => $msiRow->id, 'value' => '10/7/2026']],
        ], ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonPath('data.0.lama_pending', '66');

        $msiCsv = $this->get('/api/data-program/export?company=msi&area=jabar&brand=tecno&format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('CODE SHOP', $msiCsv);
        $this->assertStringContainsString('RULLY CELL', $msiCsv);
        $this->assertStringNotContainsString('CV. GRACE MANDIRI UTAMA', $msiCsv);
        $this->assertStringNotContainsString('ITEL ONLY STORE', $msiCsv);

        $topCsv = $this->get('/api/data-program/export?company=top&area=jabar&brand=realme&format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('NAMA DEALER', $topCsv);
        $this->assertStringContainsString('CV. GRACE MANDIRI UTAMA', $topCsv);
        $this->assertStringNotContainsString('RULLY CELL', $topCsv);

        // Baris PKP MSI menampilkan Tanggal Faktur Pajak dari tgl_faktur ProgramSubmission (API & export)
        $this->msi(function (): void {
            ProgramSubmission::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'row_hash' => 'msi-sub-fp-1',
                'dealer_name' => 'CV LAMPUNG PKP',
                'no_faktur' => '04002600540999888',
                'tgl_faktur' => '11/11/2026',
                'ppn' => 99099,
            ]);
            DataProgram::create([
                'row_hash' => 'msi-tecno-pkp-fp',
                'brand' => 'tecno',
                'area' => 'jabar',
                'kode_bt' => '028.777',
                'dealer_name' => 'CV LAMPUNG PKP',
                'wajib_pajak' => 'PKP',
                'no_faktur_pajak' => '04002600540999888',
                'ppn' => 99099,
            ]);
        });

        $this->getJson('/api/data-program?search=04002600540999888', ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonPath('items.0.tgl_fp', '11/11/2026');

        $pkpExport = $this->get('/api/data-program/export?company=msi&area=jabar&brand=tecno&search=04002600540999888&format=xlsx')->assertOk();
        $pkpRows = $this->downloadedSpreadsheetRows($pkpExport);
        $this->assertSame('11/11/2026', $pkpRows[1][24]);
    }

    public function test_msi_email_accounts_and_whatsapp_invoice_delivery_work_without_top_sender_error(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        EmailAccount::create([
            'name' => 'Rebate. MSI',
            'email' => 'ade@mediaselulerindonesia.com',
            'is_default' => true,
            'is_active' => true,
        ]);

        // MSI seeds its own company-scoped email accounts (never returning empty or leaking TOP IDs)
        $msiAccountsResponse = $this->getJson('/api/email-accounts', ['X-Company' => 'msi'])->assertOk();
        $msiAccounts = $msiAccountsResponse->json('data');
        $this->assertNotEmpty($msiAccounts);
        $this->assertSame('ade@mediaselulerindonesia.com', $msiAccounts[0]['email']);
        $this->assertNotSame(EmailAccount::firstOrFail()->id, $msiAccounts[0]['id']);

        config([
            'services.wag.token' => 'test-wag-token',
            'services.wag.public_url' => 'https://example.test',
        ]);

        Http::fake([
            'https://waghub.mekayastudio.com/api/v1/messages' => Http::response([
                'data' => ['provider_message_id' => 'wa-msi-123'],
            ], 200),
        ]);

        $invoice = $this->msi(function (): Invoice {
            Dealer::create([
                'kode_bt' => '028.061',
                'dealer_name' => 'RULLY CELL',
                'region' => 'SUMATERA SELATAN',
            ]);

            TelemarketingContact::create([
                'brand' => 'tecno',
                'region' => 'SUMATERA SELATAN',
                'name' => 'TRIA LESTARI',
                'whatsapp' => '085117763913',
                'is_active' => true,
            ]);

            $draft = Draft::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'kode_bt' => '028.061',
                'dealer_name' => 'RULLY CELL',
                'region' => 'SUMATERA SELATAN',
                'whatsapp' => '081224290502',
                'support_amount' => 120000,
                'dpp' => 108108,
                'netpay' => 105405,
                'status' => 'invoiced',
            ]);

            return Invoice::create([
                'draft_id' => $draft->id,
                'invoice_number' => '2611000386',
                'invoice_type' => 'REGULAR',
                'brand' => 'tecno',
                'area' => 'jabar',
                'dealer_code' => '028.061',
                'dealer_name' => 'RULLY CELL',
                'netpay' => 105405,
                'whatsapp' => '081224290502',
                'status' => 'generated',
            ]);
        });

        // WhatsApp-only send works even when email is blank and no valid MSI email sender_id is passed
        $this->postJson("/api/invoices/{$invoice->id}/send", [
            'sender_id' => 1, // CV TOP's sender_id
            'email' => null,
            'whatsapp' => '081224290502',
        ], ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('whatsapp_logs', [
            'company_id' => 2,
            'invoice_id' => $invoice->id,
            'recipient_phone' => '6281224290502',
            'status' => 'sent',
        ]);

        // Batch send falls back to TelemarketingContact::forRegion when Dealer::telemarketing_phone is empty
        Storage::fake('public');
        $this->postJson('/api/invoices/send-batch', [
            'ids' => [$invoice->id],
            'resend' => true,
        ], ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('whatsapp_logs', [
            'company_id' => 2,
            'invoice_id' => $invoice->id,
            'recipient_phone' => '6285117763913',
            'status' => 'sent',
        ]);
    }

    public function test_msi_data_program_splits_pph_columns_and_recalculates_six_remark_ii_tax_categories(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'company_slugs' => ['top', 'msi']]));

        $row = $this->msi(fn (): DataProgram => DataProgram::create([
            'row_hash' => 'msi-tax-1',
            'brand' => 'tecno',
            'area' => 'jabar',
            'kode_bt' => '028.061',
            'dealer_name' => 'RULLY CELL',
            'incentive' => 100000,
        ]));

        $expectedCases = [
            'PKP' => ['dpp' => 90090.0, 'dpp_lain' => 82583.0, 'ppn' => 9910.0, 'pph23_2' => 1802.0, 'pph23_15' => null, 'pph21' => null, 'pph_final_05' => null, 'net_pay' => 98198.0],
            'NON PKP' => ['dpp' => 90090.0, 'dpp_lain' => null, 'ppn' => null, 'pph23_2' => null, 'pph23_15' => null, 'pph21' => 2252.0, 'pph_final_05' => null, 'net_pay' => 87838.0],
            'PKP PRIBADI' => ['dpp' => 90090.0, 'dpp_lain' => 82583.0, 'ppn' => 9910.0, 'pph23_2' => null, 'pph23_15' => null, 'pph21' => 2252.0, 'pph_final_05' => null, 'net_pay' => 97748.0],
            'NON PKP BADAN' => ['dpp' => 90090.0, 'dpp_lain' => null, 'ppn' => null, 'pph23_2' => 1802.0, 'pph23_15' => null, 'pph21' => null, 'pph_final_05' => null, 'net_pay' => 88288.0],
            'PKP PP.55' => ['dpp' => 90090.0, 'dpp_lain' => null, 'ppn' => null, 'pph23_2' => null, 'pph23_15' => null, 'pph21' => null, 'pph_final_05' => 450.0, 'net_pay' => 89640.0],
            'BONUS' => ['dpp' => null, 'dpp_lain' => null, 'ppn' => null, 'pph23_2' => null, 'pph23_15' => 15000.0, 'pph21' => null, 'pph_final_05' => null, 'net_pay' => 85000.0],
            'REFUND' => ['dpp' => null, 'dpp_lain' => null, 'ppn' => null, 'pph23_2' => null, 'pph23_15' => null, 'pph21' => null, 'pph_final_05' => null, 'net_pay' => 100000.0],
        ];

        foreach ($expectedCases as $remark => $expected) {
            $res = $this->putJson('/api/data-program/bulk', [
                'field' => 'msi_remark_ii',
                'rows' => [['id' => $row->id, 'value' => $remark]],
            ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])->assertOk();

            $item = $res->json('data.0');
            $this->assertSame($remark, $item['msi_tax_status']);
            $this->assertEquals($expected['dpp'], $item['msi_dpp_display']);
            $this->assertEquals($expected['dpp_lain'], $item['msi_dpp_lain_display']);
            $this->assertEquals($expected['ppn'], $item['msi_ppn_display']);
            $this->assertEquals($expected['pph23_2'], $item['msi_pph23_2']);
            $this->assertEquals($expected['pph23_15'], $item['msi_pph23_15']);
            $this->assertEquals($expected['pph21'], $item['msi_pph21']);
            $this->assertEquals($expected['pph_final_05'], $item['msi_pph_final_05']);
            $this->assertEquals($expected['net_pay'], $item['net_pay']);
        }

        // NON PKP paired with PRIBADI pph_type (as synced from Draft) must stay NON PKP, never misclassified as PKP PRIBADI
        $nonPkpRow = $this->msi(fn (): DataProgram => DataProgram::create([
            'row_hash' => 'msi-tax-non-pkp-pribadi',
            'brand' => 'tecno',
            'area' => 'jabar',
            'kode_bt' => '028.054',
            'dealer_name' => 'JACK CELL',
            'program_name' => 'September 2026 Key Model Sell Through Program',
            'msi_remark_ii' => 'September 2026 Key Model Sell Through Program',
            'wajib_pajak' => 'NON PKP',
            'trf_pph' => 'PRIBADI',
            'incentive' => 90000,
            'dpp' => 81081.08,
            'dpp_lain' => 0,
            'ppn' => 0,
            'nilai_pph' => 2027,
            'net_pay' => 79054,
        ]));

        $breakdown = $nonPkpRow->msiTaxBreakdown();
        $this->assertSame('NON PKP', $breakdown['status']);
        $this->assertNull($breakdown['ppn']);
        $this->assertSame(2027.0, $breakdown['pph21']);
    }

    public function test_msi_invoice_search_matches_shop_code_and_includes_draft_kode_bt(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'company_slugs' => ['top', 'msi']]));

        $this->msi(function (): void {
            $draft = Draft::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'kode_bt' => '319.349',
                'dealer_code' => 'ID424203',
                'dealer_name' => 'PAGARUYUNG PONSEL',
                'support_amount' => 100000,
                'status' => 'invoiced',
            ]);

            Invoice::create([
                'draft_id' => $draft->id,
                'invoice_number' => '2611000900',
                'invoice_type' => 'REGULAR',
                'brand' => 'tecno',
                'area' => 'jabar',
                'dealer_code' => 'ID424203',
                'dealer_name' => 'PAGARUYUNG PONSEL',
                'netpay' => 98198,
                'status' => 'generated',
            ]);
        });

        $this->getJson('/api/invoices?search=319.349', ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.draft.kode_bt', '319.349');
    }
}
