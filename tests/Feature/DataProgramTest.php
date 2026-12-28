<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\ProgramReconciliationLog;
use App\Models\ProgramSubmission;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\DataProgramSyncService;
use App\Services\ProgramReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class DataProgramTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // API selain login, form publik & webhook butuh login
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    public function test_can_get_paginated_data_program(): void
    {
        DataProgram::create([
            'row_hash' => 'hash_1',
            'dealer_name' => 'CV OLIVIA',
            'kode_bt' => 'BT03429',
            'program_name' => 'Program Realme 8 Pro',
            'region' => 'BIG CIREBON 2',
            'incentive' => 200000,
            'dpp' => 180180,
            'ppn' => 19820,
            'nilai_pph' => 3604,
            'net_pay' => 196396,
            'status_potong_purchase' => 'SUDAH POTONG',
            'status_potong_ar' => 'SUDAH POTONG',
        ]);

        DataProgram::create([
            'row_hash' => 'hash_2',
            'dealer_name' => 'LIBRA CELL TALUN',
            'kode_bt' => 'BTO5334',
            'program_name' => 'Program Sell Out C11',
            'region' => 'BIG CIREBON 1',
            'incentive' => 150000,
            'net_pay' => 146250,
            'status_potong_purchase' => 'BELUM POTONG',
            'status_potong_ar' => 'BELUM POTONG',
        ]);

        $response = $this->getJson('/api/data-program');

        $response->assertOk()
            ->assertJsonStructure([
                'items',
                'pagination' => ['current_page', 'last_page', 'per_page', 'total'],
                'summary' => ['total_rows', 'total_net_pay', 'total_incentive'],
                'filter_options',
            ]);

        $this->assertEquals(2, $response->json('pagination.total'));
        $this->assertEquals(342646, $response->json('summary.total_net_pay'));
    }

    public function test_invoice_date_is_shown_only_for_pkp_rows_with_a_matching_invoice(): void
    {
        ProgramSubmission::create([
            'row_hash' => 'invoice-submission',
            'no_faktur' => '04002600506475112',
            'tgl_faktur' => '30/11/2026',
        ]);

        foreach (['PKP', 'NON PKP', 'BADAN'] as $status) {
            DataProgram::create([
                'row_hash' => $status,
                'wajib_pajak' => $status,
                'no_faktur_pajak' => $status === 'BADAN' ? 'another-invoice' : '04002600506475112',
            ]);
        }

        $this->getJson('/api/data-program?sort_dir=asc')->assertOk()
            ->assertJsonPath('items.0.tgl_fp', '30/11/2026')
            ->assertJsonPath('items.1.tgl_fp', null)
            ->assertJsonPath('items.2.tgl_fp', null);
    }

    public function test_can_filter_data_program_by_search_and_region(): void
    {
        DataProgram::create([
            'row_hash' => 'hash_1',
            'dealer_name' => 'CV OLIVIA',
            'kode_bt' => 'BT03429',
            'program_name' => 'Program Realme 8 Pro',
            'region' => 'BIG CIREBON 2',
            'net_pay' => 196396,
        ]);

        DataProgram::create([
            'row_hash' => 'hash_2',
            'dealer_name' => 'LIBRA CELL TALUN',
            'kode_bt' => 'BTO5334',
            'program_name' => 'Program Sell Out C11',
            'region' => 'BIG KARAWANG',
            'net_pay' => 146250,
        ]);

        $res1 = $this->getJson('/api/data-program?search=OLIVIA');
        $res1->assertOk();
        $this->assertEquals(1, $res1->json('pagination.total'));
        $this->assertEquals('CV OLIVIA', $res1->json('items.0.dealer_name'));

        $res2 = $this->getJson('/api/data-program?region=BIG KARAWANG');
        $res2->assertOk();
        $this->assertEquals(1, $res2->json('pagination.total'));
        $this->assertEquals('LIBRA CELL TALUN', $res2->json('items.0.dealer_name'));
    }

    public function test_can_search_data_program_by_no_po_no_po_sj_and_no_sj(): void
    {
        DataProgram::create([
            'row_hash' => 'hash_po_1',
            'dealer_name' => 'TOKO PO ONE',
            'kode_bt' => 'BT10001',
            'no_po' => 'PO-REG-001',
            'no_po_sj' => 'PO/SJ/2026/0099',
            'no_sj' => 'SJ-8877',
        ]);
        DataProgram::create([
            'row_hash' => 'hash_po_2',
            'dealer_name' => 'TOKO LAIN',
            'kode_bt' => 'BT10002',
            'no_po' => 'PO-OTHER',
            'no_po_sj' => 'PO/SJ/OTHER',
            'no_sj' => 'SJ-OTHER',
        ]);

        foreach (['PO-REG-001', 'PO/SJ/2026/0099', 'SJ-8877'] as $term) {
            $this->getJson('/api/data-program?search='.urlencode($term))
                ->assertOk()
                ->assertJsonPath('pagination.total', 1)
                ->assertJsonPath('items.0.dealer_name', 'TOKO PO ONE');
        }

        $csv = $this->get('/api/data-program/export?search='.urlencode('PO/SJ/2026/0099'))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('TOKO PO ONE', $csv);
        $this->assertStringNotContainsString('TOKO LAIN', $csv);
    }

    public function test_can_filter_data_program_by_dealer(): void
    {
        foreach (['CV OLIVIA' => 2, 'LIBRA CELL TALUN' => 1] as $dealer => $rows) {
            foreach (range(1, $rows) as $index) {
                DataProgram::create(['row_hash' => "hash_{$dealer}_{$index}", 'dealer_name' => $dealer, 'program_name' => "Program {$index}"]);
            }
        }

        $this->getJson('/api/data-program?dealer=CV OLIVIA')
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('items.*.dealer_name', ['CV OLIVIA', 'CV OLIVIA'])
            ->assertJsonPath('filter_options.dealers', ['CV OLIVIA', 'LIBRA CELL TALUN']);
    }

    public function test_amount_parser_correctly_handles_indonesian_formats(): void
    {
        $service = new DataProgramSyncService;

        $this->assertEquals(200000.0, $service->parseAmount('  200.000 '));
        $this->assertEquals(180180.0, $service->parseAmount('180.180'));
        $this->assertEquals(3604.0, $service->parseAmount('3.604'));
        $this->assertEquals(196396.0, $service->parseAmount('196.396'));
        $this->assertEquals(0.0, $service->parseAmount('-'));
        $this->assertEquals(0.0, $service->parseAmount(''));
        $this->assertEquals(0.0, $service->parseAmount('#REF!'));
        $this->assertEquals(-50000.0, $service->parseAmount('(50.000)'));
    }

    public function test_can_export_data_program_to_csv(): void
    {
        DataProgram::create([
            'row_hash' => 'hash_1',
            'dealer_name' => 'CV OLIVIA',
            'kode_bt' => 'BT03429',
            'program_name' => 'Program Realme 8 Pro',
            'region' => 'BIG CIREBON 2',
            'net_pay' => 196396,
        ]);

        $response = $this->get('/api/data-program/export');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('NAMA DEALER', $response->streamedContent());
        $this->assertStringContainsString('CV OLIVIA', $response->streamedContent());
    }

    public function test_can_export_data_program_to_excel(): void
    {
        ProgramSubmission::create([
            'row_hash' => 'export-invoice-sub',
            'no_faktur' => '04002600506475112',
            'tgl_faktur' => '30/11/2026',
        ]);

        DataProgram::create([
            'row_hash' => 'hash_excel_1',
            'dealer_name' => 'CV OLIVIA',
            'kode_bt' => 'BT03429',
            'program_name' => 'Program Realme 8 Pro',
            'region' => 'BIG CIREBON 2',
            'wajib_pajak' => 'PKP',
            'no_faktur_pajak' => '04002600506475112',
            'net_pay' => 196396,
            'program_2' => 'https://storage.completeselular.com/scm/CV%20OLIVIA/TF_123.pdf',
            'cn' => 'https://storage.completeselular.com/scm/CV%20OLIVIA/CN_123.pdf',
            'agrement' => 'https://storage.completeselular.com/scm/CV%20OLIVIA/AGR_123.pdf',
            'cek_fp' => 'https://storage.completeselular.com/scm/CV%20OLIVIA/FP_123.pdf',
            'cek_evidance' => 'https://storage.completeselular.com/scm/CV%20OLIVIA/KTP_123.pdf',
        ]);

        DataProgram::create([
            'row_hash' => 'hash_excel_2',
            'dealer_name' => 'TOKO NON PKP',
            'kode_bt' => 'BT03430',
            'wajib_pajak' => 'NON PKP',
            'no_faktur_pajak' => '04002600506475112',
        ]);

        $response = $this->get('/api/data-program/export?format=xlsx');

        $response->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $response->headers->get('Content-Type')
        );

        $rows = $this->downloadedSpreadsheetRows($response);
        $this->assertSame('NAMA DEALER', $rows[0][0]);
        $this->assertSame('NO FAKTUR PAJAK', $rows[0][22]);
        $this->assertSame('TGL FP', $rows[0][23]);
        $this->assertSame('CV OLIVIA', $rows[1][0]);
        $this->assertSame('BT03429', $rows[1][2]);
        $this->assertSame('30/11/2026', $rows[1][23]);
        $this->assertNull($rows[2][23]);
        $this->assertSame('Bukti TF', $rows[1][46]);
        $this->assertSame('CN', $rows[1][47]);
        $this->assertSame('Agreement', $rows[1][48]);
        $this->assertSame('Cek FP', $rows[1][49]);
        $this->assertSame('Cek Evidance', $rows[1][50]);

        $csv = $this->get('/api/data-program/export?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('TGL FP', $csv);
        $this->assertStringContainsString('30/11/2026', $csv);
    }

    public function test_can_receive_webhook_single_row(): void
    {
        $payload = [
            'row_index' => 5,
            'values' => [
                'DEALER TESTING REALTIME', // 0. Dealer
                'Program Realme C55',      // 1. Program
                'BT99999',                 // 2. Kode BT
                'Realme C55 Cashback',     // 3. Program Name
                'JAN-FEB 2026',            // 4. Periode
                'BIG JAKARTA',             // 5. Region
                'PO-001',                  // 6. No PO
                'GS-100',                  // 7. ID GS
                'SUPP-01',                 // 8. Kode Supplier
                'ACTIVE',                  // 9. Status DL
                'Budi',                    // 10. Sales Person
                'Siti',                    // 11. Telemarketing
                'YA',                      // 12. Wajib Pajak
                '2%',                      // 13. Trf PPh
                '500.000',                 // 14. Incentive
                '450.000',                 // 15. DPP
                '0',                       // 16. DPP Lain
                '49.500',                  // 17. PPN
                '9.000',                   // 18. Nilai PPh
                '490.500',                 // 19. Net Pay
                'SESUAI',                  // 20. Cek Pajak
                '0',                       // 21. Selisih
                'OK',                      // 22. Note PPh
                '010.000-26.00000001',     // 23. No Faktur Pajak
            ],
        ];

        $response = $this->postJson('/api/webhooks/data-program', $payload);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'saved_count' => 1,
            ]);

        $this->assertDatabaseHas('data_programs', [
            'dealer_name' => 'DEALER TESTING REALTIME',
            'kode_bt' => 'BT99999',
            'program_name' => 'Realme C55 Cashback',
            'region' => 'BIG JAKARTA',
            'net_pay' => 490500.0,
        ]);
    }

    public function test_can_receive_webhook_batch_rows(): void
    {
        $payload = [
            'start_row' => 10,
            'rows' => [
                [
                    'DEALER BATCH 1', 'Program A', 'BT111', 'Prog Name A',
                    '2026', 'BIG BANDUNG', '', '', '', '', '', '', '', '',
                    '100.000', '90.000', '0', '9.900', '1.800', '98.100',
                ],
                [
                    'DEALER BATCH 2', 'Program B', 'BT222', 'Prog Name B',
                    '2026', 'BIG SURABAYA', '', '', '', '', '', '', '', '',
                    '200.000', '180.000', '0', '19.800', '3.600', '196.200',
                ],
            ],
        ];

        $response = $this->postJson('/api/webhooks/data-program', $payload);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'saved_count' => 2,
            ]);

        $this->assertDatabaseHas('data_programs', [
            'dealer_name' => 'DEALER BATCH 1',
            'kode_bt' => 'BT111',
        ]);
        $this->assertDatabaseHas('data_programs', [
            'dealer_name' => 'DEALER BATCH 2',
            'kode_bt' => 'BT222',
        ]);
    }

    public function test_can_sync_from_google_apps_script_web_app_url(): void
    {
        config(['services.google_sheets.enabled' => true]);
        Http::fake([
            'script.google.com/macros/s/*' => Http::response([
                'success' => true,
                'total' => 1,
                'rows' => [
                    ['Header Dealer', 'Header Program', 'Header BT', 'Header Prog Name'],
                    [
                        'DEALER WEBAPP TEST', 'Program C', 'BT333', 'Prog Name C',
                        '2026', 'BIG MEDAN', '', '', '', '', '', '', '', '',
                        '300.000', '270.000', '0', '29.700', '5.400', '294.300',
                    ],
                ],
            ], 200),
        ]);

        $service = app(DataProgramSyncService::class);
        $result = $service->sync('https://script.google.com/macros/s/AKfycbwJRdSbhKwKWlU4T6Haxu1oWwiYQLef4c-IKYyAVd_sIAY2Z2UukEFQirWKox5qDebtXQ/exec');

        $this->assertEquals(1, $result['synced_count']);
        $this->assertDatabaseHas('data_programs', [
            'dealer_name' => 'DEALER WEBAPP TEST',
            'kode_bt' => 'BT333',
            'program_name' => 'Prog Name C',
            'region' => 'BIG MEDAN',
        ]);
    }

    public function test_can_reconcile_data_program_with_form_program(): void
    {
        DataProgram::create([
            'row_hash' => 'hash_reconcile_dp',
            'dealer_name' => 'CV MAJU JAYA',
            'kode_bt' => 'BT999',
            'program_name' => 'PROGRAM REALME AGUSTUS 2026',
            'periode' => 'Agustus 2026',
            'net_pay' => 1500000,
            'dpp' => 1350000,
            'cn' => null,
            'agrement' => null,
            'cek_fp' => null,
            'status_potong_purchase' => null,
        ]);

        ProgramSubmission::create([
            'row_hash' => 'hash_reconcile_sub',
            'dealer_name' => 'MAJU JAYA',
            'program_name' => 'PROGRAM REALME AGUSTUS 2026',
            'net_pay' => 1500000,
            'dpp' => 1350000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn_id',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr_id',
            'tax_invoice_url' => 'https://drive.google.com/open?id=test_fp_id',
            'submission_timestamp' => '2026-08-15 10:00:00',
        ]);

        $response = $this->postJson('/api/data-program/reconcile', [
            'year' => '2026',
            'limit' => 10,
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseHas('data_programs', [
            'dealer_name' => 'CV MAJU JAYA',
            'cn' => 'https://drive.google.com/open?id=test_cn_id',
            'agrement' => 'https://drive.google.com/open?id=test_agr_id',
            'cek_fp' => 'https://drive.google.com/open?id=test_fp_id',
            'status_potong_purchase' => 'BISA DI POTONG',
            'cek_dokumen' => 'LENGKAP',
        ]);
    }

    public function test_can_update_data_program_row_and_push_to_spreadsheet(): void
    {
        Http::fake([
            'script.google.com/macros/s/*' => Http::response([
                'success' => true,
                'updated_count' => 1,
            ], 200),
        ]);

        $dp = DataProgram::create([
            'row_hash' => 'hash_test_update_dp',
            'dealer_name' => 'DEALER TEST UPDATE',
            'kode_bt' => 'BT-UPDATE',
            'program_name' => 'PROGRAM UPDATE 2026',
            'status_potong_purchase' => null,
            'keterangan' => null,
        ]);

        $response = $this->putJson("/api/data-program/{$dp->id}", [
            'status_potong_purchase' => 'BISA DI POTONG',
            'keterangan' => 'Manual verification done',
            'push_to_sheet' => true,
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseHas('data_programs', [
            'id' => $dp->id,
            'status_potong_purchase' => 'BISA DI POTONG',
            'keterangan' => 'Manual verification done',
        ]);
    }

    public function test_update_supports_editing_missing_fields_and_auto_recalculates_aging(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_test_edit_empty_fields',
            'dealer_name' => 'CV MAJU SEJAHTERA',
            'kode_bt' => 'BT-MAJU',
            'program_name' => 'PROGRAM TARGET Q2',
        ]);

        $updatePayload = [
            'no_po' => 'PO-2026-999',
            'no_sj' => 'SJ-2026-888',
            'tgl_sj' => '2026-03-20',
            'tgl_share_cn' => '2026-03-01',
            'bank' => 'BCA',
            'norek' => '1234567890',
            'namrek' => 'CV MAJU SEJAHTERA',
            'sales_person' => 'Budi Santoso',
            'telemarketing' => 'Siti Rahma',
            'status_dl' => 'DL',
            'no_faktur_pajak' => '010.001-26.00000001',
            'ket_faktur_pajak' => 'Faktur Lengkap',
            'no_transaksi' => 'TRX-9988',
            'no_po_sj' => 'POSJ-1122',
            'info_bank' => 'Cabang Semarang',
            'pending_potongan' => 'Potong Q2',
            'noted' => 'Catatan revisi admin',
            'push_to_sheet' => false,
        ];

        $response = $this->putJson("/api/data-program/{$dp->id}", $updatePayload);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $dp->refresh();
        $this->assertEquals('PO-2026-999', $dp->no_po);
        $this->assertEquals('SJ-2026-888', $dp->no_sj);
        $this->assertEquals('2026-03-20', $dp->tgl_sj);
        $this->assertEquals('BCA', $dp->bank);
        $this->assertEquals('1234567890', $dp->norek);
        $this->assertEquals('CV MAJU SEJAHTERA', $dp->namrek);
        $this->assertEquals('Budi Santoso', $dp->sales_person);
        $this->assertEquals('Siti Rahma', $dp->telemarketing);
        $this->assertEquals('DL', $dp->status_dl);
        $this->assertEquals('010.001-26.00000001', $dp->no_faktur_pajak);
        $this->assertEquals('Catatan revisi admin', $dp->noted);
        $this->assertEquals('LEBIH DARI 30 HARI', $dp->keterangan);
        $this->assertTrue((int) $dp->lama_pending > 30);
    }

    public function test_filling_no_pembayaran_marks_claim_as_sudah_potong_and_notifies_tax_team(): void
    {
        Http::fake([
            '*waghub*' => Http::response(['success' => true, 'data' => ['id' => 'msg_tax']], 200),
        ]);

        $dp = DataProgram::create([
            'row_hash' => 'hash_test_ar_cut_auto',
            'dealer_name' => 'DEALER TEST AR CUT',
            'kode_bt' => 'BT-ARCUT',
            'program_name' => 'PROGRAM AR CUT 2026',
            'status_potong_purchase' => 'BISA DI POTONG',
            'status_potong_ar' => 'DEALER SETUJU (PROSES AR)',
        ]);

        $response = $this->putJson("/api/data-program/{$dp->id}", [
            'no_pembayaran' => 'PAY-2026-001',
            'push_to_sheet' => false,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $dp->refresh();
        $this->assertSame('SUDAH POTONG', $dp->status_potong_purchase);
        $this->assertSame('DONE', $dp->status_potong_ar);
        $this->assertSame('PAY-2026-001', $dp->no_pembayaran);
        $this->assertNotNull($dp->tgl_potong_tf);

        $this->assertDatabaseHas('program_approval_logs', [
            'data_program_id' => $dp->id,
            'event' => 'cut',
        ]);

        $this->assertDatabaseHas('program_approval_logs', [
            'data_program_id' => $dp->id,
            'event' => 'tax_notified',
        ]);
    }

    public function test_bulk_update_does_not_allow_no_pembayaran(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_bulk_reject_no_pembayaran',
            'dealer_name' => 'DEALER TEST',
            'kode_bt' => 'BT-TEST',
            'program_name' => 'PROGRAM TEST',
        ]);

        $response = $this->putJson('/api/data-program/bulk', [
            'field' => 'no_pembayaran',
            'rows' => [
                ['id' => $dp->id, 'value' => 'PAY-001'],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['field']);
    }

    public function test_a_row_with_a_long_faktur_link_can_be_edited_and_gets_a_telemarketing_number(): void
    {
        // Link faktur dari Form Program disimpan di "<dealer>/<program>/<nama file>", bisa lebih dari 255 karakter
        $fakturLink = 'https://s3.example.com/scm-documents/CV._CENTRA_JAYA_ABADI/PROGRAM_PEAKSEASON_SEPTEMBER_2026/faktur_1793400000_'
            .str_repeat('RX00282-DBDA3137-CV_TOP_SELULAR_', 6).'FAKTUR_PAJAK.pdf';
        $dp = DataProgram::create([
            'row_hash' => 'draft_44',
            'dealer_name' => 'CV. CENTRA JAYA ABADI',
            'kode_bt' => 'BT06707',
            'program_name' => 'PROGRAM PEAKSEASON SEPTEMBER 2026',
            'cek_fp' => $fakturLink,
        ]);

        $this->putJson("/api/data-program/{$dp->id}", [
            'cek_fp' => $fakturLink,
            'telemarketing' => 'REZA',
            'telemarketing_phone' => '081200000002',
            'push_to_sheet' => false,
        ])->assertOk();

        $dp->refresh();
        $this->assertSame($fakturLink, $dp->cek_fp);
        $this->assertSame('081200000002', $dp->telemarketing_phone);
    }

    public function test_bulk_update_fills_one_column_of_several_rows_and_pushes_them_in_one_request(): void
    {
        config(['services.google_sheets.enabled' => true]);
        Http::fake(['script.google.com/macros/s/*' => Http::response(['success' => true, 'updated_count' => 2])]);

        $first = DataProgram::create(['row_hash' => 'row_5', 'dealer_name' => 'CV OLIVIA']);
        $second = DataProgram::create(['row_hash' => 'row_6', 'dealer_name' => 'NEWCO CELL', 'keterangan' => 'Menunggu dealer']);

        $this->putJson('/api/data-program/bulk', [
            'field' => 'no_po',
            'rows' => [['id' => $first->id, 'value' => '2502200306'], ['id' => $second->id, 'value' => '2502200307']],
        ])->assertOk()->assertJsonPath('data.1.no_po', '2502200307');

        $this->assertSame('2502200306', $first->fresh()->no_po);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['action'] === 'update_rows'
            && array_column($request['rows'], 'row_index') === [5, 6]
            && array_column($request['rows'], 'no_po') === ['2502200306', '2502200307']);

        // Mengisi Tgl Share CN saja menghitung ulang Lama Pending tanpa menimpa Keterangan yang ditulis manual
        $this->putJson("/api/data-program/{$second->id}", ['tgl_share_cn' => '2026-03-01', 'push_to_sheet' => false])->assertOk();
        $this->assertSame('Menunggu dealer', $second->fresh()->keterangan);
        $this->assertGreaterThan(30, (int) $second->fresh()->lama_pending);
    }

    public function test_no_transaksi_can_be_filled_in_the_table_like_no_po(): void
    {
        config(['services.google_sheets.enabled' => true]);
        Http::fake(['script.google.com/macros/s/*' => Http::response(['success' => true, 'updated_count' => 1])]);
        $dp = DataProgram::create(['row_hash' => 'row_5', 'dealer_name' => 'CV OLIVIA']);

        $this->putJson('/api/data-program/bulk', ['field' => 'no_transaksi', 'rows' => [['id' => $dp->id, 'value' => 'TRS-2611-0042']]])
            ->assertOk()
            ->assertJsonPath('data.0.no_transaksi', 'TRS-2611-0042');

        $this->assertSame('TRS-2611-0042', $dp->fresh()->no_transaksi);
        Http::assertSent(fn ($request) => $request['action'] === 'update_rows' && $request['rows'][0]['no_transaksi'] === 'TRS-2611-0042');
    }

    public function test_filling_no_po_sj_in_the_table_sets_tgl_input_to_that_day(): void
    {
        Http::fake(['script.google.com/macros/s/*' => Http::response(['success' => true, 'updated_count' => 1])]);
        $this->travelTo('2026-11-11 10:00:00');
        $dp = DataProgram::create(['row_hash' => 'row_5', 'dealer_name' => 'ZONZON CELL', 'tgl_share_cn' => '2026-10-15']);

        $this->putJson('/api/data-program/bulk', ['field' => 'no_po_sj', 'rows' => [['id' => $dp->id, 'value' => '2610000373']]])->assertOk();
        $this->assertSame(['2026-11-11', '2026-10-15'], [$dp->fresh()->tgl_input, $dp->fresh()->tgl_share_cn]);

        // Mengosongkan No PO/SJ tidak mengubah Tgl Input
        $this->travelTo('2026-11-12 10:00:00');
        $this->putJson('/api/data-program/bulk', ['field' => 'no_po_sj', 'rows' => [['id' => $dp->id, 'value' => null]]])->assertOk();
        $this->assertSame('2026-11-11', $dp->fresh()->tgl_input);
    }

    public function test_editing_a_row_fills_tgl_input_for_a_new_no_po_sj_and_counts_pending_from_a_day_first_share_cn_date(): void
    {
        $this->travelTo('2026-11-11 10:00:00');
        $dp = DataProgram::create(['row_hash' => 'row_5', 'dealer_name' => 'ZONZON CELL']);

        // Modal Edit mengirim Tgl Input kosong: No PO/SJ baru membuat Tgl Input = hari ini
        $this->putJson("/api/data-program/{$dp->id}", ['no_po_sj' => '2610000373', 'tgl_input' => '', 'tgl_share_cn' => '05/10/2026', 'push_to_sheet' => false])->assertOk();

        $dp->refresh();
        $this->assertSame('2026-11-11', $dp->tgl_input);
        // 05/10/2026 = 5 Oktober (hari dulu), jadi 37 hari
        $this->assertSame(['37', 'LEBIH DARI 30 HARI'], [$dp->lama_pending, $dp->keterangan]);

        // Tanggal yang diisi sendiri bersama nomor baru tetap dipakai
        $this->putJson("/api/data-program/{$dp->id}", ['no_po_sj' => '2610000999', 'tgl_input' => '2026-11-05', 'push_to_sheet' => false])->assertOk();
        $this->assertSame('2026-11-05', $dp->fresh()->tgl_input);
    }

    public function test_existing_rows_move_their_draft_date_from_tgl_input_to_tgl_share_cn(): void
    {
        $fromDraft = DataProgram::create(['row_hash' => 'draft_1', 'dealer_name' => 'ZONZON CELL', 'tgl_input' => '2026-10-15']);
        $emptyShareCn = DataProgram::create(['row_hash' => 'row_6', 'dealer_name' => 'MJ CELL CIAMIS', 'tgl_input' => '15/10/2026', 'tgl_share_cn' => '']);
        $bothDates = DataProgram::create(['row_hash' => 'row_7', 'dealer_name' => 'PASIFIC', 'tgl_input' => '2026-11-01', 'tgl_share_cn' => '2026-10-15']);
        $noDate = DataProgram::create(['row_hash' => 'row_8', 'dealer_name' => 'D4 CELL']);

        (require database_path('migrations/2026_11_11_100838_move_data_program_input_date_to_share_cn_date.php'))->up();

        $this->assertSame([null, '2026-10-15'], [$fromDraft->fresh()->tgl_input, $fromDraft->fresh()->tgl_share_cn]);
        $this->assertSame([null, '15/10/2026'], [$emptyShareCn->fresh()->tgl_input, $emptyShareCn->fresh()->tgl_share_cn]);
        // Baris yang sudah punya Tgl Share CN tidak diubah
        $this->assertSame(['2026-11-01', '2026-10-15'], [$bothDates->fresh()->tgl_input, $bothDates->fresh()->tgl_share_cn]);
        $this->assertSame([null, null], [$noDate->fresh()->tgl_input, $noDate->fresh()->tgl_share_cn]);
    }

    public function test_bulk_update_only_accepts_po_and_sj_columns(): void
    {
        $dp = DataProgram::create(['row_hash' => 'row_5', 'dealer_name' => 'CV OLIVIA', 'dpp' => 450450]);

        foreach (['row_hash' => 'row_9', 'dpp' => 1] as $field => $value) {
            $this->putJson('/api/data-program/bulk', ['field' => $field, 'rows' => [['id' => $dp->id, 'value' => $value]]])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['field']);
        }

        $this->putJson('/api/data-program/bulk', ['field' => 'no_sj', 'rows' => [['id' => $dp->id, 'value' => str_repeat('9', 101)]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['rows.0.value']);

        $this->assertSame('row_5', $dp->fresh()->row_hash);
        $this->assertEquals(450450, $dp->fresh()->dpp);
    }

    public function test_reconciliation_fails_when_region_differs(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_reg_diff_dp',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'kode_bt' => 'BT03818',
            'program_name' => 'Cashback C11 Juli 2026',
            'region' => 'BIG KARAWANG 1',
            'net_pay' => 1000000,
            'dpp' => 900000,
        ]);

        ProgramSubmission::create([
            'row_hash' => 'hash_reg_diff_sub',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'id_real' => 'BT03818',
            'program_name' => 'Cashback C11 Juli 2026',
            'region' => 'BIG BANDUNG', // Beda Region!
            'net_pay' => 1000000,
            'dpp' => 900000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr',
            'tax_invoice_url' => 'https://drive.google.com/open?id=test_fp',
        ]);

        $service = app(ProgramReconciliationService::class);
        $result = $service->reconcileSingle($dp);

        $this->assertFalse($result['success']);
        $this->assertNull($dp->fresh()->cn);
    }

    public function test_big_kcps_matches_the_regions_it_replaced(): void
    {
        $service = app(ProgramReconciliationService::class);

        $this->assertTrue($service->isRegionMatch('BIG KCPS', 'BIG KARAWANG 1'));
        $this->assertTrue($service->isRegionMatch('BIG KARAWANG', 'BIG KCPS'));
        $this->assertTrue($service->isRegionMatch('BIG KCPS', null, 'BIG CPS'));
        $this->assertTrue($service->isRegionMatch('BIG KCPS', 'BIG CISUKA'));
        $this->assertFalse($service->isRegionMatch('BIG KCPS', 'BIG BANDUNG'));
        $this->assertFalse($service->isRegionMatch('BIG KARAWANG', 'BIG TASIK'));
    }

    public function test_reconciliation_fails_when_kode_bt_differs(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_bt_diff_dp',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'kode_bt' => 'BT03818',
            'program_name' => 'Cashback C11 Juli 2026',
            'region' => 'BIG KARAWANG 1',
            'net_pay' => 1000000,
            'dpp' => 900000,
        ]);

        ProgramSubmission::create([
            'row_hash' => 'hash_bt_diff_sub',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'id_real' => 'BT99999', // Beda BT!
            'program_name' => 'Cashback C11 Juli 2026',
            'region' => 'BIG KARAWANG',
            'net_pay' => 1000000,
            'dpp' => 900000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr',
            'tax_invoice_url' => 'https://drive.google.com/open?id=test_fp',
        ]);

        $service = app(ProgramReconciliationService::class);
        $result = $service->reconcileSingle($dp);

        $this->assertFalse($result['success']);
        $this->assertNull($dp->fresh()->cn);
    }

    public function test_reconciliation_fails_when_dealer_name_differs_even_with_same_kode_bt(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_dealer_diff_dp',
            'dealer_name' => 'M2 CELL', // Beda Dealer!
            'kode_bt' => 'BT03818',
            'program_name' => 'Cashback C11 Juli 2026',
            'region' => 'BIG KARAWANG 1',
            'net_pay' => 1000000,
            'dpp' => 900000,
        ]);

        ProgramSubmission::create([
            'row_hash' => 'hash_dealer_diff_sub',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'id_real' => 'BT03818',
            'program_name' => 'Cashback C11 Juli 2026',
            'region' => 'BIG KARAWANG',
            'net_pay' => 1000000,
            'dpp' => 900000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr',
            'tax_invoice_url' => 'https://drive.google.com/open?id=test_fp',
        ]);

        $service = app(ProgramReconciliationService::class);
        $result = $service->reconcileSingle($dp);

        $this->assertFalse($result['success']);
        $this->assertNull($dp->fresh()->cn);
    }

    public function test_reconciliation_fails_when_program_name_differs(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_prog_diff_dp',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'kode_bt' => 'BT03818',
            'program_name' => 'Price Protection Realme 12 5G', // Beda Program!
            'region' => 'BIG KARAWANG 1',
            'net_pay' => 1000000,
            'dpp' => 900000,
        ]);

        ProgramSubmission::create([
            'row_hash' => 'hash_prog_diff_sub',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'id_real' => 'BT03818',
            'program_name' => 'Cashback Sell Out C11',
            'region' => 'BIG KARAWANG',
            'net_pay' => 1000000,
            'dpp' => 900000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr',
            'tax_invoice_url' => 'https://drive.google.com/open?id=test_fp',
        ]);

        $service = app(ProgramReconciliationService::class);
        $result = $service->reconcileSingle($dp);

        $this->assertFalse($result['success']);
        $this->assertNull($dp->fresh()->cn);
    }

    public function test_form_id_realme_matches_the_id_gs_of_a_data_program_row(): void
    {
        // Data Program dari draft memakai kode BT; Form Program berisi ID Realme (ID GS) toko yang sama
        $dp = DataProgram::create([
            'row_hash' => 'draft_1', 'dealer_name' => '6003 MOBILE', 'kode_bt' => 'BT07238', 'id_gs' => 'DLUQ3270',
            'program_name' => 'PROGRAM PEAKSEASON JULI 2026', 'region' => 'BANDUNG', 'dpp' => 835701, 'net_pay' => 814808,
        ]);
        $submission = ProgramSubmission::create([
            'row_hash' => 'hash_id_gs_sub', 'dealer_name' => '6003 MOBILE', 'id_real' => 'DLUQ3270',
            'program_name' => 'PROGRAM PEAKSEASON JULI 2026', 'region' => 'BIG BANDUNG', 'dpp' => 835701, 'net_pay' => 814808,
        ]);
        // ID Realme toko lain tetap dianggap beda
        $otherStore = ProgramSubmission::create([
            'row_hash' => 'hash_other_gs_sub', 'dealer_name' => '6003 MOBILE', 'id_real' => 'DLXX0001',
            'program_name' => 'PROGRAM PEAKSEASON JULI 2026', 'region' => 'BIG BANDUNG',
        ]);

        $service = app(ProgramReconciliationService::class);

        $this->assertNotNull($service->evaluateMatchScore($dp, $submission));
        $this->assertNull($service->evaluateMatchScore($dp, $otherStore));
        $this->assertTrue($service->dataProgramForSubmission($submission)->is($dp));
        $this->assertSame($submission->id, $service->findMatchingSubmission($dp)?->id);
    }

    public function test_reconciliation_succeeds_when_all_four_criteria_match(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_all_match_dp',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'kode_bt' => 'BT03818',
            'program_name' => 'Program Cashback Sell Out C11 (21 - 31 JULI 2026)',
            'region' => 'BIG KARAWANG 1',
            'net_pay' => 1000000,
            'dpp' => 900000,
        ]);

        ProgramSubmission::create([
            'row_hash' => 'hash_all_match_sub',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'id_real' => 'BT03818',
            'program_name' => 'Program Cashback Sell Out C11 (21 - 31 JULI 2026)',
            'region' => 'BIG KARAWANG',
            'net_pay' => 1000000,
            'dpp' => 900000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr',
            'tax_invoice_url' => 'https://drive.google.com/open?id=test_fp',
        ]);

        $service = app(ProgramReconciliationService::class);
        $result = $service->reconcileSingle($dp);

        $this->assertTrue($result['success']);
        $this->assertEquals('BISA DI POTONG', $result['status']);
        $this->assertEquals('LENGKAP', $result['cek_dokumen']);
        $this->assertEquals('https://drive.google.com/open?id=test_cn', $dp->fresh()->cn);
        $this->assertEquals('https://drive.google.com/open?id=test_agr', $dp->fresh()->agrement);
        $this->assertEquals('https://drive.google.com/open?id=test_fp', $dp->fresh()->cek_fp);
    }

    public function test_reconcile_from_submission_succeeds_and_respects_strict_criteria(): void
    {
        Http::fake([
            'script.google.com/macros/s/*' => Http::response(['success' => true], 200),
        ]);

        $dp = DataProgram::create([
            'row_hash' => 'hash_reconcile_from_sub_dp',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'kode_bt' => 'BT03818',
            'program_name' => 'Program Cashback Sell Out C11 (21 - 31 JULI 2026)',
            'region' => 'BIG KARAWANG 1',
            'net_pay' => 1000000,
            'dpp' => 900000,
        ]);

        $sub = ProgramSubmission::create([
            'row_hash' => 'hash_reconcile_from_sub_sub',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'id_real' => 'BT03818',
            'program_name' => 'Program Cashback Sell Out C11 (21 - 31 JULI 2026)',
            'region' => 'BIG KARAWANG',
            'net_pay' => 1000000,
            'dpp' => 900000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn_from_sub',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr_from_sub',
            'tax_invoice_url' => 'https://drive.google.com/open?id=test_fp_from_sub',
        ]);

        $service = app(ProgramReconciliationService::class);
        $matchedDp = $service->reconcileFromSubmission($sub);

        $this->assertNotNull($matchedDp);
        $this->assertEquals($dp->id, $matchedDp->id);
        $this->assertEquals('BISA DI POTONG', $matchedDp->status_potong_purchase);
        $this->assertEquals('LENGKAP', $matchedDp->cek_dokumen);
        $this->assertEquals('https://drive.google.com/open?id=test_cn_from_sub', $dp->fresh()->cn);
    }

    public function test_non_pkp_can_be_cut_with_only_cn_and_agr_without_faktur(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_non_pkp_dp',
            'dealer_name' => 'LIBRA CELL TALUN',
            'kode_bt' => 'BT01111',
            'program_name' => 'Program Sell Out C11',
            'region' => 'BIG CIREBON 1',
            'wajib_pajak' => 'ORANG PRIBADI',
            'ppn' => 0,
            'net_pay' => 500000,
            'dpp' => 500000,
        ]);

        $sub = ProgramSubmission::create([
            'row_hash' => 'hash_non_pkp_sub',
            'dealer_name' => 'LIBRA CELL TALUN',
            'id_real' => 'BT01111',
            'program_name' => 'Program Sell Out C11',
            'region' => 'BIG CIREBON 1',
            'net_pay' => 500000,
            'dpp' => 500000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn_non_pkp',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr_non_pkp',
            'tax_invoice_url' => null, // Non PKP tidak ada faktur pajak
        ]);

        $service = app(ProgramReconciliationService::class);
        $result = $service->reconcileSingle($dp, $sub);

        $this->assertTrue($result['success']);
        $this->assertEquals('BISA DI POTONG', $result['status']);
        $this->assertEquals('LENGKAP', $result['cek_dokumen']);
        $this->assertEquals('https://drive.google.com/open?id=test_cn_non_pkp', $dp->fresh()->cn);
        $this->assertEquals('https://drive.google.com/open?id=test_agr_non_pkp', $dp->fresh()->agrement);
        $this->assertNull($dp->fresh()->cek_fp);
    }

    public function test_a_match_replaces_documents_left_by_the_same_stores_other_submission(): void
    {
        $doc = fn (string $name) => "https://drive.google.com/open?id={$name}";

        // Pengajuan Grace yang lain (invoice 3.190.258): dokumennya sempat tertinggal di baris Data Program ini
        ProgramSubmission::create([
            'row_hash' => 'hash_grace_other',
            'dealer_name' => 'CV. GRACE MANDIRI UTAMA',
            'id_real' => 'BT05875',
            'program_name' => 'PROGRAM SEPTEMBER 2026',
            'region' => 'BIG BANDUNG',
            'net_pay' => 3190258,
            'credit_note_url' => $doc('cn_3190258'),
            'agreement_url' => $doc('agr_3190258'),
            'tax_invoice_url' => $doc('fp_3190258'),
            'no_faktur' => '04002600000001',
        ]);
        $dp = DataProgram::create([
            'row_hash' => 'hash_grace_dp',
            'dealer_name' => 'CV. GRACE MANDIRI UTAMA',
            'kode_bt' => 'BT05875',
            'program_name' => 'PROGRAM BUNDLING R16 PRO 5G HARRY POTTER & T500 SEPT 2026',
            'region' => 'BIG BANDUNG',
            'wajib_pajak' => 'BADAN',
            'net_pay' => 1178378,
            'cn' => $doc('cn_3190258'),
            'agrement' => $doc('agr_3190258'),
            'cek_fp' => $doc('fp_3190258'),
            'no_faktur_pajak' => '04002600000001',
        ]);
        $matched = ProgramSubmission::create([
            'row_hash' => 'hash_grace_172',
            'dealer_name' => 'CV. GRACE MANDIRI UTAMA',
            'id_real' => 'BT05875',
            'program_name' => 'PROGRAM BUNDLING R16 PRO 5G HARRY POTTER & T500 SEPT 2026',
            'region' => 'BIG BANDUNG',
            'net_pay' => 1178378,
            'credit_note_url' => $doc('cn_1178378'),
            'agreement_url' => $doc('agr_1178378'),
            'tax_invoice_url' => $doc('fp_1178378'),
            'no_faktur' => '04002600000172',
        ]);

        $result = app(ProgramReconciliationService::class)->reconcileSingle($dp, $matched);

        $this->assertSame('BISA DI POTONG', $result['status']);
        $dp->refresh();
        $this->assertSame($doc('cn_1178378'), $dp->cn);
        $this->assertSame($doc('agr_1178378'), $dp->agrement);
        $this->assertSame($doc('fp_1178378'), $dp->cek_fp);
        $this->assertSame('04002600000172', $dp->no_faktur_pajak);
    }

    public function test_a_match_keeps_a_document_link_entered_by_hand(): void
    {
        $manualCn = 'https://drive.google.com/open?id=cn_diisi_manual';
        $dp = DataProgram::create([
            'row_hash' => 'hash_manual_dp',
            'dealer_name' => 'LIBRA CELL TALUN',
            'kode_bt' => 'BT01111',
            'program_name' => 'Program Sell Out C11',
            'region' => 'BIG CIREBON 1',
            'wajib_pajak' => 'ORANG PRIBADI',
            'net_pay' => 500000,
            'cn' => $manualCn,
        ]);
        $sub = ProgramSubmission::create([
            'row_hash' => 'hash_manual_sub',
            'dealer_name' => 'LIBRA CELL TALUN',
            'id_real' => 'BT01111',
            'program_name' => 'Program Sell Out C11',
            'region' => 'BIG CIREBON 1',
            'net_pay' => 500000,
            'credit_note_url' => 'https://drive.google.com/open?id=cn_dari_form',
            'agreement_url' => 'https://drive.google.com/open?id=agr_dari_form',
        ]);

        app(ProgramReconciliationService::class)->reconcileSingle($dp, $sub);

        $this->assertSame($manualCn, $dp->fresh()->cn);
        $this->assertSame('https://drive.google.com/open?id=agr_dari_form', $dp->fresh()->agrement);
    }

    public function test_pkp_badan_cannot_be_cut_without_faktur(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_pkp_badan_dp',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'kode_bt' => 'BT03818',
            'program_name' => 'Program Sell Out C11',
            'region' => 'BIG KARAWANG 1',
            'wajib_pajak' => 'BADAN',
            'ppn' => 110000,
            'net_pay' => 1000000,
            'dpp' => 900000,
        ]);

        $sub = ProgramSubmission::create([
            'row_hash' => 'hash_pkp_badan_sub',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'id_real' => 'BT03818',
            'program_name' => 'Program Sell Out C11',
            'region' => 'BIG KARAWANG',
            'net_pay' => 1000000,
            'dpp' => 900000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn_badan',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr_badan',
            'tax_invoice_url' => null, // Faktur belum ada
        ]);

        $service = app(ProgramReconciliationService::class);
        $result = $service->reconcileSingle($dp, $sub);

        $this->assertTrue($result['success']);
        $this->assertEquals('BELUM BISA POTONG', $result['status']);
        $this->assertEquals('FAKTUR BELUM ADA', $result['cek_dokumen']);
    }

    public function test_pkp_pribadi_cannot_be_cut_without_faktur(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_pkp_pribadi_dp',
            'dealer_name' => 'BINTANG CELL',
            'kode_bt' => 'BT02222',
            'program_name' => 'Program Sell Out C11',
            'region' => 'BIG KARAWANG 1',
            'wajib_pajak' => 'PRIBADI PKP',
            'ppn' => 50000,
            'net_pay' => 500000,
            'dpp' => 450000,
        ]);

        $sub = ProgramSubmission::create([
            'row_hash' => 'hash_pkp_pribadi_sub',
            'dealer_name' => 'BINTANG CELL',
            'id_real' => 'BT02222',
            'program_name' => 'Program Sell Out C11',
            'region' => 'BIG KARAWANG',
            'net_pay' => 500000,
            'dpp' => 450000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn_pribadi_pkp',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr_pribadi_pkp',
            'tax_invoice_url' => null, // Faktur belum ada
        ]);

        $service = app(ProgramReconciliationService::class);
        $result = $service->reconcileSingle($dp, $sub);

        $this->assertTrue($result['success']);
        $this->assertEquals('BELUM BISA POTONG', $result['status']);
        $this->assertEquals('FAKTUR BELUM ADA', $result['cek_dokumen']);
    }

    public function test_can_reconcile_single_row_via_api(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_single_row_test_dp',
            'dealer_name' => 'CV SINAR MAKMUR',
            'kode_bt' => 'BT07777',
            'program_name' => 'Program C67 4G',
            'region' => 'BIG BEKASI 1',
            'wajib_pajak' => 'PRIBADI NON PKP',
            'ppn' => 0,
            'net_pay' => 750000,
            'dpp' => 750000,
        ]);

        $sub = ProgramSubmission::create([
            'row_hash' => 'hash_single_row_test_sub',
            'dealer_name' => 'CV SINAR MAKMUR',
            'id_real' => 'BT07777',
            'program_name' => 'Program C67 4G',
            'region' => 'BIG BEKASI',
            'net_pay' => 750000,
            'dpp' => 750000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_single_cn',
            'agreement_url' => 'https://drive.google.com/open?id=test_single_agr',
        ]);

        $response = $this->postJson("/api/data-program/{$dp->id}/reconcile", [
            'force' => true,
            'push_to_sheet' => false,
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'matched' => true,
            ])
            ->assertJsonStructure([
                'success',
                'matched',
                'message',
                'data',
                'details' => [
                    'submission_id',
                    'status_potong_purchase',
                    'cek_dokumen',
                    'is_pkp',
                    'criteria_match' => ['region', 'kode_bt', 'dealer', 'program', 'financial'],
                ],
            ]);

        $this->assertEquals('BISA DI POTONG', $response->json('details.status_potong_purchase'));
        $this->assertEquals('LENGKAP', $response->json('details.cek_dokumen'));
        $this->assertFalse($response->json('details.is_pkp'));
        $this->assertTrue($response->json('details.criteria_match.region'));
        $this->assertTrue($response->json('details.criteria_match.kode_bt'));
        $this->assertTrue($response->json('details.criteria_match.dealer'));
        $this->assertTrue($response->json('details.criteria_match.program'));

        $dpFresh = $dp->fresh();
        $this->assertEquals('BISA DI POTONG', $dpFresh->status_potong_purchase);
        $this->assertEquals('https://drive.google.com/open?id=test_single_cn', $dpFresh->cn);
        $this->assertEquals('https://drive.google.com/open?id=test_single_agr', $dpFresh->agrement);
    }

    public function test_reconcile_row_auto_matches_submission_with_dpp_nilai_lain_calculation(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_dpp_nilai_lain_dp',
            'dealer_name' => 'PANGLIMA PONSEL _ CV ZABEELA BINTANG USAHA',
            'kode_bt' => 'BT05838',
            'id_gs' => 'DLKC0002',
            'program_name' => 'PROGRAM DSA OKTOBER 2026',
            'region' => 'BIG BANDUNG',
            'wajib_pajak' => 'BADAN PKP',
            'dpp' => 972973,
            'dpp_lain' => 891891.92,
            'ppn' => 107027,
            'nilai_pph' => 19459,
            'net_pay' => 1060541,
        ]);

        // Submission with AI-calculated net_pay using DPP Nilai Lain + PPN = 998919
        $sub = ProgramSubmission::create([
            'row_hash' => 'hash_dpp_nilai_lain_sub',
            'dealer_name' => 'PANGLIMA PONSEL _ CV ZABEELA BINTANG USAHA',
            'id_real' => 'DLKC0002',
            'program_name' => 'PROGRAM DSA OKTOBER 2026',
            'region' => 'BIG BANDUNG',
            'dpp' => 891892,
            'ppn' => 107027,
            'net_pay' => 998919,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn_zabeela',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr_zabeela',
            'tax_invoice_url' => 'https://drive.google.com/open?id=test_faktur_zabeela',
        ]);

        $response = $this->postJson("/api/data-program/{$dp->id}/reconcile", [
            'force' => true,
            'push_to_sheet' => false,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('matched', true)
            ->assertJsonPath('details.status_potong_purchase', 'BISA DI POTONG')
            ->assertJsonPath('details.cek_dokumen', 'LENGKAP')
            ->assertJsonPath('details.is_financial_match', true);

        $dp->refresh();
        $this->assertSame('BISA DI POTONG', $dp->status_potong_purchase);
        $this->assertSame('LENGKAP', $dp->cek_dokumen);

        $sub->refresh();
        $this->assertEquals(1060541.0, $sub->net_pay);
    }

    public function test_reconciliation_keeps_the_refnote_and_stores_the_match_note_separately(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_refnote_test_dp',
            'dealer_name' => 'CV SINAR MAKMUR',
            'kode_bt' => 'BT07777',
            'program_name' => 'Program C67 4G',
            'region' => 'BIG BANDUNG',
            'wajib_pajak' => 'PRIBADI NON PKP',
            'ppn' => 0,
            'net_pay' => 750000,
            'dpp' => 750000,
            'noted' => 'REALME - DP BANDUNG',
        ]);

        $submission = ProgramSubmission::create([
            'row_hash' => 'hash_refnote_test_sub',
            'dealer_name' => 'CV SINAR MAKMUR',
            'id_real' => 'BT07777',
            'program_name' => 'Program C67 4G',
            'region' => 'BANDUNG',
            'net_pay' => 750000,
            'dpp' => 750000,
            'credit_note_url' => 'https://drive.google.com/open?id=refnote_cn',
            'agreement_url' => 'https://drive.google.com/open?id=refnote_agr',
        ]);

        $this->postJson("/api/data-program/{$dp->id}/reconcile", ['force' => true, 'push_to_sheet' => false])
            ->assertOk()
            ->assertJsonPath('matched', true)
            ->assertJsonPath('data.noted', 'REALME - DP BANDUNG');

        $dp->refresh();
        $this->assertSame('REALME - DP BANDUNG', $dp->noted);
        $this->assertStringStartsWith("MATCH Test Program #{$submission->id}", $dp->match_note);
    }

    public function test_prioritizes_submission_with_complete_faktur_over_incomplete(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'hash_priority_test_dp',
            'dealer_name' => 'CV PRIMA PRESTASI ABADI',
            'kode_bt' => 'BT03663',
            'program_name' => 'PROGRAM PROMOTION NOTE 80 4+128 JUNI 2026',
            'region' => 'BIG KARAWANG',
            'sales_person' => 'Dimas Aji Pratama',
            'wajib_pajak' => 'BADAN',
            'ppn' => 9910,
            'net_pay' => 98197,
            'dpp' => 90090,
        ]);

        // Older submission with complete Faktur and matching sales person
        $sub1 = ProgramSubmission::create([
            'row_hash' => 'hash_priority_test_sub1',
            'dealer_name' => 'Cv prima prestasi abadi',
            'id_real' => 'BT03663',
            'program_name' => 'PROGRAM PROMOTION NOTE 80 4+128 JUNI 2026',
            'region' => 'BIG KARAWANG',
            'sales_name' => 'Dimas Aji Pratama',
            'net_pay' => 98197,
            'dpp' => 90090,
            'no_faktur' => '040.026-00.354504097',
            'credit_note_url' => 'https://drive.google.com/open?id=cn_complete',
            'agreement_url' => 'https://drive.google.com/open?id=agr_complete',
            'tax_invoice_url' => 'https://drive.google.com/open?id=faktur_complete',
        ]);

        // Newer submission with missing Faktur and different sales person
        $sub2 = ProgramSubmission::create([
            'row_hash' => 'hash_priority_test_sub2',
            'dealer_name' => 'CV. PRIMA PRESTASI ABADI',
            'id_real' => 'BT03663',
            'program_name' => 'PROGRAM PROMOTION NOTE 80 4+128 JUNI 2026',
            'region' => 'BIG KARAWANG',
            'sales_name' => 'MUHAMMAD RISWAN',
            'net_pay' => 98197,
            'dpp' => 90090,
            'credit_note_url' => 'https://drive.google.com/open?id=cn_incomplete',
            'agreement_url' => 'https://drive.google.com/open?id=agr_incomplete',
            'tax_invoice_url' => null, // Faktur missing!
        ]);

        $service = app(ProgramReconciliationService::class);
        $bestSub = $service->findMatchingSubmission($dp);

        // Must pick $sub1 because it has complete documents and matching sales person
        $this->assertEquals($sub1->id, $bestSub->id);

        $result = $service->reconcileSingle($dp, null, true);
        $this->assertEquals('BISA DI POTONG', $result['status']);
        $this->assertEquals('LENGKAP', $result['cek_dokumen']);
        $this->assertEquals('https://drive.google.com/open?id=faktur_complete', $dp->fresh()->cek_fp);
        $this->assertEquals('040.026-00.354504097', $dp->fresh()->no_faktur_pajak);
    }

    public function test_can_send_wa_to_telemarketing_for_data_program(): void
    {
        config([
            'services.wag.token' => 'fake_token',
            'services.wag.url' => 'https://waghub.mekayastudio.com',
            'services.wag.telemarketing_phone' => '081234567890',
        ]);

        Http::fake([
            'https://waghub.mekayastudio.com/api/v1/messages' => Http::response([
                'success' => true,
                'data' => ['id' => 'msg_123', 'provider_message_id' => 'prov_123'],
            ], 200),
        ]);

        $dp = DataProgram::create([
            'row_hash' => 'hash_wa_tm_1',
            'dealer_name' => 'CV PRIMA PRESTASI ABADI',
            'kode_bt' => 'BT03663',
            'program_name' => 'PROGRAM PROMOTION NOTE 80',
            'status_potong_purchase' => 'BISA DI POTONG',
            'net_pay' => 98197,
        ]);

        $response = $this->postJson("/api/data-program/{$dp->id}/send-wa-telemarketing");

        $response->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        Http::assertSent(function ($request) {
            return str_contains($request['message']['text'], 'PEMBERITAHUAN KLAIM BISA DIPOTONG')
                && str_contains($request['message']['text'], 'BT03663')
                && str_contains($request['message']['text'], 'Tautan ini aktif selama 30 hari');
        });
    }

    public function test_telemarketing_confirmation_link_stays_valid_for_30_days(): void
    {
        config(['services.wag.token' => 'fake_token', 'services.wag.url' => 'https://waghub.mekayastudio.com']);
        Http::fake(['https://waghub.mekayastudio.com/api/v1/messages' => Http::response(['success' => true, 'data' => ['id' => 'msg_123']], 200)]);

        $dp = DataProgram::create([
            'row_hash' => 'hash_wa_tm_link',
            'dealer_name' => 'CV PRIMA PRESTASI ABADI',
            'kode_bt' => 'BT03663',
            'program_name' => 'PROGRAM PROMOTION NOTE 80',
            'status_potong_purchase' => 'BISA DI POTONG',
            'net_pay' => 98197,
        ]);

        $this->postJson("/api/data-program/{$dp->id}/send-wa-telemarketing")->assertOk();

        $confirmUrl = null;
        Http::assertSent(function ($request) use (&$confirmUrl) {
            preg_match('#https?://\S+/dp/confirm/\S+#', $request['message']['text'], $match);
            $confirmUrl = $match[0] ?? null;

            return $confirmUrl !== null;
        });

        $this->travel(29)->days();
        $this->get($confirmUrl)->assertOk();

        $this->travel(2)->days();
        $this->get($confirmUrl)->assertForbidden();
    }

    public function test_telemarketing_can_confirm_setuju_and_forward_to_ar(): void
    {
        config([
            'services.wag.token' => 'fake_token',
            'services.wag.url' => 'https://waghub.mekayastudio.com',
            'services.wag.ar_phone' => '081224290502',
        ]);

        Cache::put(DataProgramSyncService::CACHE_KEY_SPREADSHEET_URL, 'https://script.google.com/macros/s/test_token/exec');

        Http::fake([
            'https://waghub.mekayastudio.com/*' => Http::response([
                'success' => true,
                'data' => ['id' => 'msg_ar_123'],
            ], 200),
            'https://script.google.com/macros/s/*' => Http::response([
                'success' => true,
                'updated_count' => 1,
            ], 200),
        ]);

        $dp = DataProgram::create([
            'row_hash' => 'hash_confirm_tm_1',
            'dealer_name' => 'CV PRIMA PRESTASI ABADI',
            'kode_bt' => 'BT03663',
            'program' => 'PROGRAM 347',
            'program_name' => 'PROGRAM PROMOTION NOTE 80',
            'status_potong_purchase' => 'BISA DI POTONG',
            'net_pay' => 98197,
        ]);

        $signedUrl = URL::temporarySignedRoute(
            'data-programs.confirm',
            now()->addDays(7),
            ['id' => $dp->id, 'role' => 'telemarketing']
        );

        $response = $this->post($signedUrl, [
            'action' => 'setuju',
            'role' => 'telemarketing',
        ]);

        $response->assertOk()
            ->assertViewIs('data_programs.confirmed')
            ->assertSee('Dealer setuju dipotong');

        $this->assertEquals('DEALER SETUJU (PROSES AR)', $dp->fresh()->status_potong_ar);

        // WA sent to AR
        Http::assertSent(function ($request) {
            if (str_contains($request->url(), 'waghub.mekayastudio.com')) {
                $body = $request->data();
                $text = $body['message']['text'] ?? '';

                return str_contains($text, 'PEMBERITAHUAN POTONG KLAIM (TIM AR)');
            }

            return false;
        });
    }

    public function test_ar_can_confirm_potong_and_update_spreadsheet(): void
    {
        config(['services.google_sheets.enabled' => true]);
        Cache::put(DataProgramSyncService::CACHE_KEY_SPREADSHEET_URL, 'https://script.google.com/macros/s/test_token/exec');

        Http::fake([
            'https://script.google.com/macros/s/*' => Http::response([
                'success' => true,
                'updated_count' => 1,
            ], 200),
        ]);

        $dp = DataProgram::create([
            'row_hash' => 'hash_confirm_ar_1',
            'dealer_name' => 'CV PRIMA PRESTASI ABADI',
            'kode_bt' => 'BT03663',
            'program' => 'PROGRAM 347',
            'program_name' => 'PROGRAM PROMOTION NOTE 80',
            'status_potong_purchase' => 'BISA DI POTONG',
            'status_potong_ar' => 'DEALER SETUJU (PROSES AR)',
            'net_pay' => 98197,
        ]);

        $signedUrl = URL::temporarySignedRoute(
            'data-programs.confirm',
            now()->addDays(7),
            ['id' => $dp->id, 'role' => 'ar']
        );

        $response = $this->post($signedUrl, [
            'action' => 'potong',
            'role' => 'ar',
            'no_pembayaran' => 'PAY/2026/10/0001',
        ]);

        $response->assertOk()
            ->assertViewIs('data_programs.confirmed')
            ->assertSee('Pemotongan selesai diproses');

        $fresh = $dp->fresh();
        $this->assertEquals('SUDAH POTONG', $fresh->status_potong_purchase);
        $this->assertEquals('DONE', $fresh->status_potong_ar);
        $this->assertNotNull($fresh->tgl_potong_tf);
        $this->assertEquals('PAY/2026/10/0001', $fresh->no_pembayaran);

        // Spreadsheet pushed
        Http::assertSent(function ($request) {
            if (str_contains($request->url(), 'script.google.com/macros/s/')) {
                $payload = $request->data();

                return ($payload['action'] ?? '') === 'update_rows'
                    && ($payload['rows'][0]['status_potong_purchase'] ?? '') === 'SUDAH POTONG'
                    && ($payload['rows'][0]['status_potong_ar'] ?? '') === 'DONE'
                    && ($payload['rows'][0]['no_pembayaran'] ?? '') === 'PAY/2026/10/0001';
            }

            return false;
        });
    }

    public function test_ar_cannot_confirm_potong_without_no_pembayaran(): void
    {
        Http::fake();

        $dp = DataProgram::create([
            'row_hash' => 'hash_confirm_ar_2',
            'dealer_name' => 'WIJAYA CELL',
            'kode_bt' => 'DLGM0478',
            'status_potong_purchase' => 'BISA DI POTONG',
            'status_potong_ar' => 'DEALER SETUJU (PROSES AR)',
        ]);

        $signedUrl = URL::temporarySignedRoute(
            'data-programs.confirm',
            now()->addDays(7),
            ['id' => $dp->id, 'role' => 'ar']
        );

        $response = $this->from($signedUrl)->post($signedUrl, [
            'action' => 'potong',
            'role' => 'ar',
            'no_pembayaran' => '',
        ]);

        $response->assertRedirect($signedUrl)
            ->assertSessionHasErrors('no_pembayaran');

        $fresh = $dp->fresh();
        $this->assertEquals('BISA DI POTONG', $fresh->status_potong_purchase);
        $this->assertNull($fresh->no_pembayaran);
        Http::assertNothingSent();
    }

    public function test_reconcile_creates_reconciliation_logs(): void
    {
        $user = User::factory()->create();

        $dp = DataProgram::create([
            'row_hash' => 'hash_log_test_1',
            'dealer_name' => 'PT SUMBER BERKAT JAYA',
            'kode_bt' => 'BT99001',
            'program_name' => 'PROGRAM PROMO LEBARAN',
            'net_pay' => 500000,
            'region' => 'JAWA TIMUR',
        ]);

        $sub = ProgramSubmission::create([
            'row_hash' => 'hash_sub_test_1',
            'dealer_name' => 'PT SUMBER BERKAT JAYA',
            'id_real' => 'BT99001',
            'program_name' => 'PROGRAM PROMO LEBARAN',
            'net_pay' => 500000,
            'region' => 'JAWA TIMUR',
            'credit_note_url' => 'https://drive.google.com/cn1',
            'agreement_url' => 'https://drive.google.com/agr1',
            'tax_invoice_url' => 'https://drive.google.com/faktur1',
        ]);

        $response = $this->actingAs($user)->postJson("/api/data-program/{$dp->id}/reconcile", [
            'push_to_sheet' => false,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('matched', true);

        $this->assertDatabaseHas('program_reconciliation_logs', [
            'data_program_id' => $dp->id,
            'program_submission_id' => $sub->id,
            'status' => 'MATCHED',
            'dealer_name' => 'PT SUMBER BERKAT JAYA',
            'kode_bt' => 'BT99001',
            'triggered_by' => 'manual_row',
        ]);
    }

    public function test_reconciliation_logs_endpoint_returns_data_and_stats(): void
    {
        $user = User::factory()->create();

        ProgramReconciliationLog::create([
            'dealer_name' => 'DEALER TEST A',
            'kode_bt' => 'BT1001',
            'program_name' => 'PROGRAM A',
            'status' => 'MATCHED',
            'dp_amount' => 100000,
            'submission_amount' => 100000,
            'selisih' => 0,
            'triggered_by' => 'manual_batch',
        ]);

        ProgramReconciliationLog::create([
            'dealer_name' => 'DEALER TEST B',
            'kode_bt' => 'BT1002',
            'program_name' => 'PROGRAM B',
            'status' => 'NOMINAL_MISMATCH',
            'dp_amount' => 200000,
            'submission_amount' => 150000,
            'selisih' => 50000,
            'triggered_by' => 'manual_batch',
        ]);

        $response = $this->actingAs($user)->getJson('/api/data-program/reconciliation-logs?status=MATCHED');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.dealer_name', 'DEALER TEST A')
            ->assertJsonPath('stats.matched', 1)
            ->assertJsonPath('stats.nominal_mismatch', 1);
    }

    public function test_sync_deletes_rows_that_are_removed_or_emptied_in_spreadsheet(): void
    {
        DataProgram::create([
            'row_hash' => 'row_2',
            'dealer_name' => 'DEALER TO KEEP',
            'program_name' => 'PROGRAM 1',
        ]);

        DataProgram::create([
            'row_hash' => 'row_3',
            'dealer_name' => 'DEALER TO DELETE',
            'program_name' => 'PROGRAM 2',
        ]);

        DataProgram::create([
            'row_hash' => 'row_4',
            'dealer_name' => 'OLD TAIL DEALER',
            'program_name' => 'PROGRAM 3',
        ]);

        config(['services.google_sheets.enabled' => true]);

        Http::fake([
            'script.google.com/macros/s/*' => Http::response([
                'success' => true,
                'rows' => [
                    ['Header Dealer', 'Header Program', 'Header BT', 'Header Prog Name'],
                    ['DEALER TO KEEP', 'Program 1', 'BT01', 'Prog Name 1'],
                    // Row 3 is empty/cleared in spreadsheet:
                    ['', '', '', ''],
                ],
            ], 200),
        ]);

        $service = app(DataProgramSyncService::class);
        $result = $service->sync('https://script.google.com/macros/s/AKfycbwJRdSbhKwKWlU4T6Haxu1oWwiYQLef4c-IKYyAVd_sIAY2Z2UukEFQirWKox5qDebtXQ/exec');

        $this->assertDatabaseHas('data_programs', [
            'row_hash' => 'row_2',
            'dealer_name' => 'DEALER TO KEEP',
        ]);

        // Row 3 (cleared) and Row 4 (beyond sheet length) should be deleted!
        $this->assertDatabaseMissing('data_programs', [
            'row_hash' => 'row_3',
        ]);
        $this->assertDatabaseMissing('data_programs', [
            'row_hash' => 'row_4',
        ]);
    }

    public function test_webhook_deletes_row_when_emptied_or_action_delete(): void
    {
        DataProgram::create([
            'row_hash' => 'row_5',
            'dealer_name' => 'DEALER TO BE EMPTIED',
            'program_name' => 'PROGRAM X',
        ]);

        DataProgram::create([
            'row_hash' => 'row_6',
            'dealer_name' => 'DEALER EXPLICIT DELETE',
            'program_name' => 'PROGRAM Y',
        ]);

        $service = app(DataProgramSyncService::class);

        // 1. Cleared row via webhook values
        $res1 = $service->saveWebhookPayload([
            'row_index' => 5,
            'values' => ['', '', '', ''],
        ]);

        $this->assertEquals(1, $res1['deleted_count']);
        $this->assertDatabaseMissing('data_programs', ['row_hash' => 'row_5']);

        // 2. Explicit action delete
        $res2 = $service->saveWebhookPayload([
            'action' => 'delete',
            'row_index' => 6,
        ]);

        $this->assertEquals(1, $res2['deleted_count']);
        $this->assertDatabaseMissing('data_programs', ['row_hash' => 'row_6']);
    }

    public function test_get_data_program_url_returns_configured_urls(): void
    {
        $response = $this->getJson('/api/data-program/url');

        $response->assertOk()
            ->assertJsonStructure(['url', 'webapp_url']);

        $this->assertStringContainsString('1AFEAxjycq50heaxJeAH9YjpVWFs3GeprplJDOJMzjSU', $response->json('url'));
    }

    public function test_map_row_to_data_skips_header_and_title_rows(): void
    {
        $service = app(DataProgramSyncService::class);

        // Title row
        $titleRow = array_pad(['MASTER DATA PROGRAM & DOKUMEN'], 56, '');
        $this->assertNull($service->mapRowToData($titleRow, 1));

        // Header row
        $headerRow = array_pad(['NAMA DEALER', 'PROGRAM', 'Kode BT', 'NAMA PROGRAM'], 56, '');
        $this->assertNull($service->mapRowToData($headerRow, 4));

        // Valid data row
        $dataRow = array_pad(['CV OLIVIA', 'PROGRAM 1', 'BT03429', 'Program Realme 8 Pro'], 56, '');
        $mapped = $service->mapRowToData($dataRow, 5);
        $this->assertNotNull($mapped);
        $this->assertSame('row_5', $mapped['row_hash']);
        $this->assertSame('CV OLIVIA', $mapped['dealer_name']);
    }

    public function test_lama_pending_and_keterangan_are_automatically_calculated_from_tgl_share_cn(): void
    {
        $this->travelTo('2026-11-21 10:00:00');

        $dp1 = DataProgram::create([
            'row_hash' => 'hash_pending_1',
            'dealer_name' => 'DEALER PENDING 10 HARI',
            'tgl_share_cn' => '2026-11-11',
            'lama_pending' => null,
            'keterangan' => null,
        ]);

        $this->assertSame('10', $dp1->lama_pending);
        $this->assertSame('KURANG DARI 30 HARI', $dp1->keterangan);

        $dp2 = DataProgram::create([
            'row_hash' => 'hash_pending_2',
            'dealer_name' => 'DEALER PENDING 35 HARI',
            'tgl_share_cn' => '17/10/2026', // Format d/m/Y (17 Oktober ke 21 November = 35 hari)
            'lama_pending' => '0',
            'keterangan' => 'KURANG DARI 30 HARI',
        ]);

        $this->assertSame('35', $dp2->lama_pending);
        $this->assertSame('LEBIH DARI 30 HARI', $dp2->keterangan);
    }

    public function test_command_program_update_pending_recalculates_and_persists_pending_days(): void
    {
        $this->travelTo('2026-11-21 10:00:00');

        $dp = DataProgram::create([
            'row_hash' => 'hash_pending_cmd',
            'dealer_name' => 'DEALER CMD',
            'tgl_share_cn' => '2026-11-01',
            'lama_pending' => '0',
            'keterangan' => 'KURANG DARI 30 HARI',
        ]);

        $this->artisan('program:update-pending')->assertSuccessful();

        $this->assertDatabaseHas('data_programs', [
            'id' => $dp->id,
            'lama_pending' => '20',
            'keterangan' => 'KURANG DARI 30 HARI',
        ]);
    }

    public function test_reconcile_pkp_rejects_faktur_pajak_with_nominal_mismatch_even_when_cn_matches(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'dp_fp_mismatch_1',
            'dealer_name' => 'CV BINTANG CELL',
            'kode_bt' => 'BT10001',
            'program_name' => 'MARKETING SERVICE FEE PROGRAM PEAKSEASON SEPTEMBER 2026',
            'region' => 'BIG BANDUNG',
            'incentive' => 560593,
            'dpp' => 505039,
            'dpp_lain' => 462952,
            'ppn' => 55554,
            'nilai_pph' => 10101,
            'net_pay' => 550492,
            'status_potong_purchase' => 'BELUM POTONG',
            'status_potong_ar' => 'BELUM POTONG',
        ]);

        $submission = ProgramSubmission::create([
            'submission_timestamp' => now()->format('d/m/Y H:i:s'),
            'region' => 'BIG BANDUNG',
            'id_real' => 'BT10001',
            'dealer_name' => 'CV BINTANG CELL',
            'program_name' => 'MARKETING SERVICE FEE PROGRAM PEAKSEASON SEPTEMBER 2026',
            'sales_name' => 'SALES TEST',
            'is_pkp' => true,
            'dpp' => 505039,
            'dpp_lain' => 462952,
            'ppn' => 55554,
            'net_pay' => 550492,
            'credit_note_url' => 'https://example.com/cn.pdf',
            'agreement_url' => 'https://example.com/agreement.pdf',
            'tax_invoice_url' => 'https://example.com/faktur.pdf',
            'status' => 'approved',
            'row_hash' => 'sub_fp_mismatch_1',
            'raw_data' => [
                'faktur_amounts' => [
                    'dpp' => 454990.09,
                    'dpp_lain' => 417074.00,
                    'ppn' => 50049.00,
                ],
            ],
        ]);

        $res = $this->postJson("/api/data-program/{$dp->id}/reconcile");
        $res->assertOk();
        $res->assertJsonPath('details.is_faktur_match', false);
        $res->assertJsonPath('details.criteria_match.faktur_financial', false);
        $res->assertJsonPath('details.faktur_comparison.matches', false);

        $dp->refresh();

        $this->assertSame('BELUM BISA POTONG', $dp->status_potong_purchase);
        $this->assertSame('FP TIDAK SESUAI', $dp->ket_faktur_pajak);
    }

    public function test_reconcile_pkp_accepts_faktur_pajak_with_small_rounding_difference(): void
    {
        $dp = DataProgram::create([
            'row_hash' => 'dp_fp_rounding_1',
            'dealer_name' => 'CV CAHAYA CELL',
            'kode_bt' => 'BT20002',
            'program_name' => 'MARKETING SERVICE FEE PROGRAM PEAKSEASON SEPTEMBER 2026',
            'region' => 'BIG BANDUNG',
            'incentive' => 505039,
            'dpp' => 454990,
            'dpp_lain' => 417074,
            'ppn' => 50049,
            'nilai_pph' => 9100,
            'net_pay' => 495939,
            'status_potong_purchase' => 'BELUM POTONG',
            'status_potong_ar' => 'BELUM POTONG',
        ]);

        $submission = ProgramSubmission::create([
            'submission_timestamp' => now()->format('d/m/Y H:i:s'),
            'region' => 'BIG BANDUNG',
            'id_real' => 'BT20002',
            'dealer_name' => 'CV CAHAYA CELL',
            'program_name' => 'MARKETING SERVICE FEE PROGRAM PEAKSEASON SEPTEMBER 2026',
            'sales_name' => 'SALES TEST',
            'is_pkp' => true,
            'dpp' => 454990,
            'dpp_lain' => 417074,
            'ppn' => 50049,
            'net_pay' => 495939,
            'credit_note_url' => 'https://example.com/cn2.pdf',
            'agreement_url' => 'https://example.com/agreement2.pdf',
            'tax_invoice_url' => 'https://example.com/faktur2.pdf',
            'status' => 'approved',
            'row_hash' => 'sub_fp_rounding_1',
            'raw_data' => [
                'faktur_amounts' => [
                    'dpp' => 454990.09,
                    'dpp_lain' => 417074.80,
                    'ppn' => 50050.00,
                ],
            ],
        ]);

        $res = $this->postJson("/api/data-program/{$dp->id}/reconcile");
        $res->assertOk();
        $res->assertJsonPath('details.is_faktur_match', true);
        $res->assertJsonPath('details.criteria_match.faktur_financial', true);
        $res->assertJsonPath('details.faktur_comparison.matches', true);

        $dp->refresh();

        $this->assertSame('BISA DI POTONG', $dp->status_potong_purchase);
        $this->assertSame('FP SESUAI', $dp->ket_faktur_pajak);
    }

    public function test_msi_export_contains_single_cek_column_next_to_r_note(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        app(CompanyContext::class)->run($msi->id, function (): void {
            DataProgram::create([
                'row_hash' => 'msi_export_single_cek',
                'area' => 'jabar',
                'brand' => 'tecno',
                'kode_bt' => '001.185',
                'dealer_name' => 'CV ATHENS CELLULAR',
                'namrek' => 'CV ATHENS',
                'no_uid' => 'UID-2026-001',
                'msi_cek_1' => 'OK',
                'msi_cek_2' => 'UNUSED',
                'noted' => 'T-PALEMBANG',
            ]);
        });

        $response = $this->get('/api/data-program/export?format=csv', ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'])
            ->assertOk();

        $csv = $response->streamedContent();
        $lines = preg_split("/\r\n|\n|\r/", trim($csv));
        $headers = str_getcsv($lines[0] ?? '');
        $row = str_getcsv($lines[1] ?? '');

        $uidIndex = array_search('NO UID', $headers, true);
        $this->assertNotFalse($uidIndex);
        $this->assertSame('NAMA PEMILIK BANK', $headers[$uidIndex - 1] ?? null);
        $this->assertSame('CEK PAJAK', $headers[$uidIndex + 1] ?? null);
        $this->assertSame('UID-2026-001', $row[$uidIndex] ?? null);

        $cekCount = count(array_filter($headers, static fn (string $h): bool => $h === 'CEK'));
        $this->assertSame(1, $cekCount);

        $cekIndex = array_search('CEK', $headers, true);
        $this->assertNotFalse($cekIndex);
        $this->assertSame('CEK PAJAK', $headers[$cekIndex - 1] ?? null);
        $this->assertSame('R-NOTE', $headers[$cekIndex + 1] ?? null);
        $this->assertSame('OK', $row[$cekIndex] ?? null);
        $this->assertSame('T-PALEMBANG', $row[$cekIndex + 1] ?? null);
    }

    public function test_npwp_column_from_master_dealer_appears_between_remark_ii_and_status_for_motopad_cv_top_and_all_msi_brands(): void
    {
        // 1. CV TOP Motopad: NPWP diambil dari Master Dealer dan muncul di antara REMARK II dan STATUS
        Dealer::create([
            'brand' => 'motopad',
            'area' => 'jabar',
            'kode_bt' => 'BT10419',
            'dealer_name' => 'RF PONSEL PASAR GN TUA',
            'npwp' => '01.234.567.8-901.000',
            'npwp_type' => 'PKP',
        ]);
        DataProgram::create([
            'row_hash' => 'cv_top_motopad_npwp_col',
            'area' => 'jabar',
            'brand' => 'motopad',
            'kode_bt' => 'BT10419',
            'dealer_name' => 'RF PONSEL PASAR GN TUA',
            'program_name' => 'PROGRAM INSENTIF FL (SELL OUT) MOTOPAD OKTOBER 2026',
            'wajib_pajak' => 'PKP',
            'npwp' => null,
        ]);

        $this->getJson('/api/data-program', ['X-Company' => 'top', 'X-Area' => 'jabar', 'X-Brand' => 'motopad'])
            ->assertOk()
            ->assertJsonPath('items.0.npwp', '01.234.567.8-901.000');

        $motopadCsv = $this->get('/api/data-program/export?format=csv', ['X-Company' => 'top', 'X-Area' => 'jabar', 'X-Brand' => 'motopad'])
            ->assertOk()
            ->streamedContent();
        $motopadLines = preg_split("/\r\n|\n|\r/", trim($motopadCsv));
        $motopadHeaders = str_getcsv($motopadLines[0] ?? '');
        $motopadRow = str_getcsv($motopadLines[1] ?? '');

        $npwpIndex = array_search('NPWP', $motopadHeaders, true);
        $this->assertNotFalse($npwpIndex);
        $this->assertSame('REMARK II', $motopadHeaders[$npwpIndex - 1] ?? null);
        $this->assertSame('STATUS', $motopadHeaders[$npwpIndex + 1] ?? null);
        $this->assertSame('01.234.567.8-901.000', $motopadRow[$npwpIndex] ?? null);

        // 2. PT MSI (cek beberapa brand: tecno & itel)
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        foreach (['tecno' => '02.345.678.9-012.000', 'itel' => '03.456.789.0-123.000'] as $brandSlug => $expectedNpwp) {
            app(CompanyContext::class)->run($msi->id, function () use ($brandSlug, $expectedNpwp): void {
                Dealer::create([
                    'brand' => $brandSlug,
                    'area' => 'jabar',
                    'kode_bt' => '028.028',
                    'dealer_name' => 'CV ATHENS CELLULAR',
                    'npwp' => $expectedNpwp,
                    'npwp_type' => 'PKP',
                ]);
                DataProgram::create([
                    'row_hash' => "msi_{$brandSlug}_npwp_col",
                    'area' => 'jabar',
                    'brand' => $brandSlug,
                    'kode_bt' => '028.028',
                    'dealer_name' => 'CV ATHENS CELLULAR',
                    'program_name' => 'PROGRAM MSI TEST',
                    'wajib_pajak' => 'PKP',
                    'npwp' => null,
                ]);
            });

            $this->getJson('/api/data-program', ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => $brandSlug])
                ->assertOk()
                ->assertJsonPath('items.0.npwp', $expectedNpwp);

            $msiCsv = $this->get('/api/data-program/export?format=csv', ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => $brandSlug])
                ->assertOk()
                ->streamedContent();
            $msiLines = preg_split("/\r\n|\n|\r/", trim($msiCsv));
            $msiHeaders = str_getcsv($msiLines[0] ?? '');
            $msiRow = str_getcsv($msiLines[1] ?? '');

            $msiNpwpIdx = array_search('NPWP', $msiHeaders, true);
            $this->assertNotFalse($msiNpwpIdx);
            $this->assertSame('REMARK II', $msiHeaders[$msiNpwpIdx - 1] ?? null);
            $this->assertSame('STATUS', $msiHeaders[$msiNpwpIdx + 1] ?? null);
            $this->assertSame($expectedNpwp, $msiRow[$msiNpwpIdx] ?? null);
        }
    }
}
