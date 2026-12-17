<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\Invoice;
use App\Models\User;
use App\Services\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class DraftImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // API selain login, form publik & webhook butuh login
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    public function test_import_reports_rows_with_errors_without_saving_them_as_drafts(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        // 1. Headers matching required format
        $headers = [
            'No.', 'Region', 'RSM', 'Dealer Code', 'Kode BT', 'Nama Cust by CSA',
            'Dealer Name', 'Realqty', 'NPWP', 'Nama NPWP', 'Jenis NPWP', 'Jenis Pph',
            'Support Amount', 'Dpp', 'Dpp Lain', 'Ppn', 'Pph', 'Netpay',
            'KODE ITEM', 'NAMA ITEM', 'Alamat', 'Nama Program', 'Periode Program',
            'No CN', 'Tanggal Inv', 'REFNOTE', 'DSA/NPS FL',
        ];
        $sheet->fromArray([$headers], null, 'A1');

        // 2. Row 1: Valid DSA (BADAN)
        $row1 = [
            '1', 'JABO', 'RSM01', 'DLR001', 'BT01', 'Cust A',
            'PT Dealer A', 10, '01.234.567.8-901.000', 'PT Dealer A', 'BADAN', 'BADAN',
            10000000, 9009009, 8258258, 990991, 180180, 9819820,
            'ITM01', 'Barang Promo A', 'Jl. Merdeka No 1', 'Program Q1', 'Jan-Mar 2026',
            'CN001', '2026-03-01', 'Ref Note 1', 'DSA',
        ];

        // 3. Row 2: Valid NPS FL (PRIBADI)
        $row2 = [
            '2', 'JABO', 'RSM01', 'DLR002', 'BT02', 'Cust B',
            'Toko B', 5, '02.234.567.8-901.000', 'Toko B', 'PRIBADI', 'PRIBADI',
            5000000, 4504505, 0, 0, 112613, 4391892,
            'ITM02', 'Barang Promo B', 'Jl. Sudirman No 2', 'Program Q1', 'Jan-Mar 2026',
            'CN002', '2026-03-02', 'Ref Note 2', 'NPS FL',
        ];

        // 4. Row 3: Invalid DSA/NPS FL (reported as an error, not saved, and doesn't crash the import)
        $row3 = [
            '3', 'JABO', 'RSM01', 'DLR003', 'BT03', 'Cust C',
            'Toko C', 2, '03.234.567.8-901.000', 'Toko C', 'BADAN', 'BADAN',
            2000000, 1801802, 1651652, 198198, 36036, 1963964,
            'ITM03', 'Barang Promo C', 'Jl. Thamrin No 3', 'Program Q1', 'Jan-Mar 2026',
            'CN003', '2026-03-03', 'Ref Note 3', 'UNKNOWN', // Invalid type!
        ];

        $sheet->fromArray([$row1, $row2, $row3], null, 'A2');

        // Save to temporary file
        $tempPath = @tempnam(sys_get_temp_dir(), 'test_draft_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        $uploadedFile = new UploadedFile(
            $tempPath,
            'draft.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $response = $this->postJson('/api/drafts/import', [
            'file' => $uploadedFile,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'total_rows' => 3,
                'success' => 2,
                'failed' => 1,
            ],
        ]);

        $response->assertJsonPath('data.errors.0.row', 4);

        // Only the two valid rows become drafts
        $this->assertDatabaseCount('drafts', 2);
        $this->assertSame(['DLR001', 'DLR002'], Draft::orderBy('dealer_code')->pluck('dealer_code')->all());
        $this->assertSame(['ready'], Draft::distinct()->pluck('status')->all());

        @unlink($tempPath);
    }

    public function test_import_skips_rows_with_empty_or_already_used_cn_number(): void
    {
        Draft::create(['area' => 'jateng', 'dealer_name' => 'TOKO LAMA', 'support_amount' => 1000, 'cn_number' => '2608000045', 'status' => 'ready']);

        $spreadsheet = new Spreadsheet;
        $row = fn (string $dealer, ?string $cnNumber) => [$dealer, 1000000, 'PROGRAM DSA JULI 2026', $cnNumber, 'DSA'];
        $spreadsheet->getActiveSheet()->fromArray([
            ['Dealer Name', 'Support Amount', 'Nama Program', 'No CN', 'DSA/NPS FL'],
            $row('TOKO A', '2608000043'),
            $row('TOKO B', null),
            $row('TOKO C', '2608000043'),
            $row('TOKO D', '2608000045'),
        ]);
        $path = tempnam(sys_get_temp_dir(), 'draft_cn').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        $errors = $this->postJson('/api/drafts/import', ['file' => new UploadedFile($path, 'draft.xlsx', null, null, true)])
            ->assertOk()
            ->assertJsonPath('data.success', 1)
            ->assertJsonPath('data.failed', 3)
            ->json('data.errors');

        $this->assertSame([
            'No CN wajib diisi karena dipakai sebagai nomor invoice.',
            'No CN 2608000043 sudah dipakai baris 2 di file ini.',
            'No CN 2608000045 sudah dipakai draft TOKO LAMA (Jawa Tengah).',
        ], array_column($errors, 'error'));
        $this->assertSame(['TOKO A', 'TOKO LAMA'], Draft::withoutGlobalScopes()->orderBy('dealer_name')->pluck('dealer_name')->all());
        $this->assertSame('ready', Draft::where('dealer_name', 'TOKO A')->value('status'));
    }

    public function test_preview_lists_each_row_without_saving_any_draft(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['Dealer Code', 'Dealer Name', 'Support Amount', 'Netpay', 'Nama Program', 'No CN', 'DSA/NPS FL'],
            ['DLR001', 'TOKO A', 1000000, 500000, 'PROGRAM DSA JULI 2026', '2608000043', 'DSA'],
            ['DLR002', 'TOKO B', 1000000, 500000, 'PROGRAM DSA JULI 2026', null, 'DSA'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'draft_preview').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $file = fn () => new UploadedFile($path, 'draft.xlsx', null, null, true);

        $this->postJson('/api/drafts/import', ['file' => $file(), 'preview' => '1'])
            ->assertOk()
            ->assertJsonPath('data.success', 1)
            ->assertJsonPath('data.failed', 1)
            ->assertJsonPath('data.rows.0', [
                'row' => 2, 'status' => 'ready', 'dealer_code' => 'DLR001', 'dealer_name' => 'TOKO A',
                'program_name' => 'PROGRAM DSA JULI 2026', 'cn_number' => '2608000043', 'invoice_type' => 'DSA',
                'support_amount' => 1000000, 'netpay' => 500000, 'area' => 'Jawa Barat', 'formula_warning' => true,
                'errors' => [],
            ])
            ->assertJsonPath('data.rows.1.status', 'error')
            ->assertJsonPath('data.rows.1.errors', ['No CN wajib diisi karena dipakai sebagai nomor invoice.']);
        $this->assertDatabaseCount('drafts', 0);

        // Importing the same file afterwards saves the rows the preview showed as ready
        $this->postJson('/api/drafts/import', ['file' => $file()])
            ->assertOk()
            ->assertJsonMissingPath('data.rows');
        $this->assertSame(['TOKO A'], Draft::pluck('dealer_name')->all());
    }

    public function test_can_import_excel_with_numbering_row_on_top_and_headers_on_row_2(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        // Row 1: Numbers (like 1, 2, 3, 4, 5...) as shown in user screenshot
        $numberRow = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27];
        $sheet->fromArray([$numberRow], null, 'A1');

        // Row 2: Actual headers (like RSM, Dealer Code, Kode BT...)
        $headers = [
            'No.', 'Region', 'RSM', 'Dealer Code', 'Kode BT', 'Nama Cust by CSA',
            'Dealer Name', 'Realqty', 'NPWP', 'Nama NPWP', 'Jenis NPWP', 'Jenis Pph',
            'Support Amount', 'DPP', 'DPP Lain', 'PPN', 'PPh', 'Netpay',
            'KODE ITEM', 'NAMA ITEM', 'Alamat', 'Nama Program', 'Periode Program',
            'No CN', 'Tanggal Inv', 'REFNOTE', 'DSA/NPS FL',
        ];
        $sheet->fromArray([$headers], null, 'A2');

        // Row 3: Data row
        $row1 = [
            '1', 'JABO', 'RSM01', 'DLR-OFF-001', 'BT01', 'Customer Off',
            'PT Dealer Offset', 10, '01.234.567.8-901.000', 'PT Dealer Offset', 'BADAN', 'BADAN',
            10000000, 9009009, 8258258, 990991, 180180, 9819820,
            'ITM01', 'Barang Promo A', 'Jl. Merdeka No 1', 'Program Q1', 'Jan-Mar 2026',
            'CN001', '2026-03-01', 'Ref Note 1', 'DSA',
        ];
        $sheet->fromArray([$row1], null, 'A3');

        $tempPath = @tempnam(sys_get_temp_dir(), 'test_draft_offset_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        $uploadedFile = new UploadedFile(
            $tempPath,
            'draft_offset.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $response = $this->postJson('/api/drafts/import', [
            'file' => $uploadedFile,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'total_rows' => 1,
                'success' => 1,
                'failed' => 0,
            ],
        ]);

        $draft = Draft::where('dealer_code', 'DLR-OFF-001')->first();
        $this->assertNotNull($draft);
        $this->assertEquals('DSA', $draft->invoice_type);
        $this->assertEquals('ready', $draft->status);

        @unlink($tempPath);
    }

    public function test_can_import_excel_with_regular_invoice_type(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        $headers = [
            'NO', 'REGIONAL', 'RSM', 'DEALER CODE', 'KODE BT', 'CUSTOMER',
            'NAMA DEALER', 'TOP', 'NPWP', 'NAMA NPWP', 'TIPE BADAN USAHA', 'NPWP/NON NPWP',
            'SUPPORT CLAIM (INC)', 'DPP EXCL', 'DPP LAIN', 'PPN', 'PPH', 'NET PAY',
            'ITEM NO', 'ITEM DESCRIPTION', 'ALAMAT DEALER', 'NAMA PROGRAM', 'PERIODE PROGRAM',
            'No CN', 'Tanggal Inv', 'REFNOTE', 'DSA/NPS FL',
        ];
        $sheet->fromArray([$headers], null, 'A1');

        $row1 = [
            '1', 'JABO', 'RSM01', 'DLR-REG-01', 'BT01', 'Cust Regular',
            'Toko Regular', 0, '01.234.567.8-901.000', 'Toko Regular', 'BADAN', 'BADAN',
            10000000, 9009009, 8258258, 990991, 180180, 9819820,
            'ITM01', 'Barang Promo Regular', 'Jl. Sudirman 1', 'Program Regular', 'Jan-Mar 2026',
            'CN-REG-001', '2026-03-01', 'Ref Regular', 'REGULAR',
        ];
        $sheet->fromArray([$row1], null, 'A2');

        $tempPath = @tempnam(sys_get_temp_dir(), 'test_regular_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        $uploadedFile = new UploadedFile(
            $tempPath,
            'draft_regular.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $response = $this->postJson('/api/drafts/import', [
            'file' => $uploadedFile,
        ]);

        $response->assertStatus(200);
        $draft = Draft::where('dealer_code', 'DLR-REG-01')->first();
        $this->assertNotNull($draft);
        $this->assertEquals('REGULAR', $draft->invoice_type);
        $this->assertEquals('ready', $draft->status);

        @unlink($tempPath);
    }

    public function test_imported_draft_follows_the_area_of_its_store_in_master_dealer(): void
    {
        Dealer::create(['area' => 'jateng', 'kode_bt' => 'BT04850', 'id_realme' => 'DLBJ7072', 'dealer_name' => 'CV. BERKAH PANEN RAYA']);

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['No.', 'Region', 'RSM', 'Dealer Code', 'Kode BT', 'Nama Cust by CSA', 'Dealer Name', 'Realqty', 'NPWP', 'Nama NPWP', 'Jenis NPWP', 'Jenis Pph', 'Support Amount', 'Dpp', 'Dpp Lain', 'Ppn', 'Pph', 'Netpay', 'KODE ITEM', 'NAMA ITEM', 'Alamat', 'Nama Program', 'Periode Program', 'No CN', 'Tanggal Inv', 'REFNOTE', 'DSA/NPS FL'],
            // Kode BT ditulis "BTO…" di Excel tetap dikenali sebagai BT04850 milik Jawa Tengah
            ['1', 'SOLO', 'LOGAN', 'DLBJ7072', 'BTO4850', 'CV. BERKAH PANEN RAYA', 'CV BERKAH PANEN RAYA', null, '0312494602526000', 'CV. BERKAH PANEN RAYA', 'BADAN', '2.0%', 17000000, 15315315, 14039039, 1684685, 306306, 16693694, '38000016', 'MARKETING SERVICE FEE', 'JL. MOH. YAMIN', 'PROGRAM PEAKSEASON JULI 2026', 'Periode 1-31 Juli 2026', '2608000044', '10/14/2026', 'REALME - DP SEMARANG', 'NPS FL'],
            // Toko yang tidak ada di Master Dealer tetap ikut tab tempat import
            ['2', 'BANDUNG', 'RSM', 'DLXX0001', 'BT99999', 'TOKO BARU', 'TOKO BARU', null, '-', 'TOKO BARU', 'PRIBADI', '2.5%', 1000000, 900901, 0, 0, 22523, 878378, '38000017', 'MARKETING SERVICE FEE', 'JL. BANDUNG', 'PROGRAM PEAKSEASON JULI 2026', 'Periode 1-31 Juli 2026', '2608000046', '10/14/2026', 'REALME - DP BANDUNG', 'NPS FL'],
        ]);
        $tempPath = @tempnam(sys_get_temp_dir(), 'test_area_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        $response = $this->postJson('/api/drafts/import', [
            'file' => new UploadedFile($tempPath, 'draft_area.xlsx', null, null, true),
        ], ['X-Area' => 'jabar']);

        $response->assertOk()->assertJsonPath('data.moved_to_area', ['Jawa Tengah' => 1]);
        $this->assertSame('jateng', Draft::withoutGlobalScopes()->where('kode_bt', 'BTO4850')->value('area'));
        $this->assertSame('jabar', Draft::withoutGlobalScopes()->where('kode_bt', 'BT99999')->value('area'));

        @unlink($tempPath);
    }

    public function test_can_manually_create_draft_invoice(): void
    {
        $payload = [
            'dealer_code' => 'TEST-DLR-MANUAL',
            'dealer_name' => 'Toko Manual Sejahtera',
            'customer_name' => 'PT TOP TELEMARKETING',
            'region' => 'BIG BANDUNG',
            'kode_bt' => 'BT889',
            'program_name' => 'PROGRAM DSA MARET 2026',
            'program_period' => 'Maret 2026',
            'cn_number' => 'CN-MANUAL-001',
            'invoice_type' => 'NPS FL',
            'support_amount' => 10000000,
            'pph_type' => 'BADAN',
            'npwp_type' => 'BADAN',
            'real_qty' => 1,
        ];

        $response = $this->postJson('/api/drafts', $payload);

        $response->assertStatus(201);
        $response->assertJson([
            'success' => true,
            'data' => [
                'dealer_name' => 'Toko Manual Sejahtera',
                'dealer_code' => 'TEST-DLR-MANUAL',
                'status' => 'ready',
                'invoice_type' => 'NPS FL',
            ],
        ]);

        $created = Draft::where('dealer_code', 'TEST-DLR-MANUAL')->first();
        $this->assertNotNull($created);
        $this->assertEquals(10000000, (float) $created->support_amount);
        $this->assertEquals(9009009, (float) $created->dpp);
        $this->assertEquals(990991, (float) $created->ppn);
        $this->assertEquals(180180, (float) $created->pph);
        $this->assertEquals(9819820, (float) $created->netpay);
        $this->assertTrue($created->validation_notes['is_matched']);
    }

    public function test_can_delete_draft_invoice(): void
    {
        $draft = Draft::create([
            'no' => '999',
            'dealer_name' => 'Toko Hapus Test',
            'program_name' => 'PROGRAM TEST',
            'support_amount' => 1000000,
            'status' => 'ready',
        ]);

        $response = $this->deleteJson("/api/drafts/{$draft->id}");

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $this->assertDatabaseMissing('drafts', ['id' => $draft->id]);
    }

    public function test_import_extracts_dsa_salesperson_name_from_dsa_column_cleanly(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        $headers = [
            'No.', 'Region', 'RSM', 'Dealer Code', 'Kode BT', 'Nama Cust by CSA',
            'Dealer Name', 'Realqty', 'NPWP', 'Nama NPWP', 'Jenis NPWP', 'Jenis Pph',
            'Support Amount', 'Dpp', 'Dpp Lain', 'Ppn', 'Pph', 'Netpay',
            'KODE ITEM', 'NAMA ITEM', 'Alamat', 'Nama Program', 'Periode Program',
            'No CN', 'Tanggal Inv', 'REFNOTE', 'DSA/NPS FL',
        ];
        $sheet->fromArray([$headers], null, 'A1');

        $row1 = [
            '1', 'JABAR', 'JOSEPH', 'DLR010', 'BT010', 'CERMAT CELL',
            'CERMAT CELL', 1, '01.234.567.8-901.000', 'CERMAT CELL', 'BADAN', 'BADAN',
            210000, 189189, 173423, 20811, 3784, 206216,
            'ITM01', 'Barang Promo', 'Jl. Jabar', 'Program Realme', 'Nov 2026',
            'CN2611000222', '2026-11-14', 'Ref Note', '_DODI SUPRIATNA',
        ];
        $sheet->fromArray([$row1], null, 'A2');

        $tempPath = @tempnam(sys_get_temp_dir(), 'test_draft_dsa_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        $uploadedFile = new UploadedFile($tempPath, 'draft.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $response = $this->postJson('/api/drafts/import', [
            'file' => $uploadedFile,
            'invoice_type' => 'DSA',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'total_rows' => 1,
                'success' => 1,
                'failed' => 0,
            ],
        ]);

        $draft = Draft::where('cn_number', 'CN2611000222')->first();
        $this->assertNotNull($draft);
        $this->assertSame('JOSEPH', $draft->rsm);
        $this->assertSame('DODI SUPRIATNA', $draft->dsa);
        $this->assertSame('DSA', $draft->invoice_type);

        @unlink($tempPath);
    }

    public function test_msi_can_import_inv_tecno_multi_sheet_excel_with_non_pkp_pkp_wandito_and_tidak_ada_cn(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        app(CompanyContext::class)->run($msi->id, function () {
            Dealer::create([
                'area' => 'jabar',
                'kode_bt' => '004.046',
                'id_realme' => 'ID409841',
                'dealer_name' => 'BSC PONSEL',
                'npwp_type' => 'NON PKP',
                'region' => 'BENGKULU',
                'email' => 'bsc@example.com',
                'whatsapp' => '628111111111',
            ]);
        });

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Lembar1');
        $sheet->setCellValue('B1', 'INV TECNO');
        $sheet->setCellValue('B2', 'TRANSACTION');
        $sheet->setCellValue('H3', '(/1,11');

        $headers = [
            null, 'Shop Code', 'Shop Name', 'Sales', 'ASM', 'UFP', 'Region Code',
            'DPP', 'Remark', 'Remark I', 'Remark II', 'No. CN', 'TANGGAL INVOICE', 'ALAMAT',
        ];
        $sheet->fromArray([$headers], null, 'A4');

        // Row 5: NON PKP
        $sheet->fromArray([[
            1, '004.046', 'BSC PONSEL', 'ANGGA FRANSISKA', 'JOHAN ARIF', 120000, 'BENGKULU',
            108108.11, 'Marketing Service Fee September 2026 Key Model Sell Through Program BSC PONSEL',
            'September 2026 Key Model Sell Through Program', 'NON PKP', '2611000272', '2026-11-11', 'JL YOSS SUDARSO',
        ]], null, 'A5');

        // Row 6: Single-word Sales ("WANDITO") + PKP
        $sheet->fromArray([[
            2, '317.284', 'GOLDEN CELL BANGKA', 'WANDITO', 'A DESWAN FIRNANDO', 1000000, 'KEPULAUAN BANGKA BELITUNG',
            900900.90, 'Marketing Service Fee September 2026 GOLDEN CELL BANGKA',
            'September 2026 Key Model Sell Through Program', 'PKP', '2611000298', '2026-11-11', 'JL. Gajah Mada',
        ]], null, 'A6');

        // Row 7: No. CN = "Tidak ada" should fail cleanly
        $sheet->fromArray([[
            3, '320.694', 'JAYA ABADI CELL', 'VACANT', 'JOHAN ARIF', 60000, 'LAMPUNG',
            54054.05, 'Marketing Service Fee September 2026 JAYA ABADI CELL',
            'September 2026 Key Model Sell Through Program', 'NON PKP', 'Tidak ada', '2026-11-11', 'JL SUDIRMAN',
        ]], null, 'A7');

        // Second sheet named "Invoice" set as active sheet to verify importer ignores it and reads Lembar1
        $invoiceSheet = $spreadsheet->createSheet();
        $invoiceSheet->setTitle('Invoice');
        $invoiceSheet->setCellValue('B1', 'INVOICE');
        $spreadsheet->setActiveSheetIndex(1);

        $tempPath = @tempnam(sys_get_temp_dir(), 'test_msi_inv_tecno_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        $response = $this->postJson('/api/drafts/import', [
            'file' => new UploadedFile($tempPath, 'msi_inv_tecno.xlsx', null, null, true),
            'invoice_type' => 'REGULAR',
        ], ['X-Company' => 'msi']);

        $response->assertOk()
            ->assertJsonPath('data.total_rows', 3)
            ->assertJsonPath('data.success', 2)
            ->assertJsonPath('data.failed', 1)
            ->assertJsonPath('data.warning', 0)
            ->assertJsonPath('data.errors.0.error', 'No CN wajib diisi karena dipakai sebagai nomor invoice.');

        $nonPkpDraft = Draft::withoutGlobalScopes()->where('company_id', $msi->id)->where('cn_number', '2611000272')->first();
        $this->assertNotNull($nonPkpDraft);
        $this->assertSame('004.046', $nonPkpDraft->kode_bt);
        $this->assertSame('ID409841', $nonPkpDraft->dealer_code);
        $this->assertSame('PT MEDIA SELULAR INDONESIA', $nonPkpDraft->customer_name);
        $this->assertSame('ANGGA FRANSISKA', $nonPkpDraft->dsa);
        $this->assertSame('JOHAN ARIF', $nonPkpDraft->rsm);
        $this->assertSame('NON PKP', $nonPkpDraft->npwp_type);
        $this->assertSame('PRIBADI', $nonPkpDraft->pph_type);
        $this->assertSame('September 2026', $nonPkpDraft->program_period);
        $this->assertSame(0.0, (float) $nonPkpDraft->dpp_lain);
        $this->assertSame(0.0, (float) $nonPkpDraft->ppn);
        $this->assertSame(2703.0, (float) $nonPkpDraft->pph);
        $this->assertSame(105405.0, (float) $nonPkpDraft->netpay);
        $this->assertSame('bsc@example.com', $nonPkpDraft->email);

        $pkpDraft = Draft::withoutGlobalScopes()->where('company_id', $msi->id)->where('cn_number', '2611000298')->first();
        $this->assertNotNull($pkpDraft);
        $this->assertSame('WANDITO', $pkpDraft->dsa);
        $this->assertSame('PKP', $pkpDraft->npwp_type);
        $this->assertSame('BADAN', $pkpDraft->pph_type);
        $this->assertSame(825826.0, (float) $pkpDraft->dpp_lain);
        $this->assertSame(99099.0, (float) $pkpDraft->ppn);
        $this->assertSame(18018.0, (float) $pkpDraft->pph);
        $this->assertSame(981982.0, (float) $pkpDraft->netpay);

        @unlink($tempPath);
    }

    public function test_msi_csv_import_preserves_leading_zero_shop_code_and_ignores_embedded_invoice_block(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        $csvContent = implode("\n", [
            ',INV TECNO,,,,,,,,,,,',
            ',TRANSACTION,,,,,,,,,,,',
            ',,,,,,,(/1,11,,,,,',
            ',Shop Code,Shop Name,Sales,ASM,UFP,Region Code,DPP,Remark,Remark I,Remark II,No. CN,TANGGAL INVOICE,ALAMAT',
            '1,004.046,BSC PONSEL,ANGGA FRANSISKA,JOHAN ARIF,120000,BENGKULU,108108.11,Marketing Fee,Sept 2026 Program,NON PKP,2611000999,2026-11-11,JL YOSS SUDARSO',
            ',,,,,,,,,,,,,',
            ',INVOICE,,,,,,1,,,,,,',
            ',BSC PONSEL,,,,No.CN :,2611000999,,,,,,',
            'JL YOSS SUDARSO,,,,Tanggal :,2026-11-11,,,,,,,',
        ]);

        $tempPath = @tempnam(sys_get_temp_dir(), 'test_msi_csv_').'.csv';
        file_put_contents($tempPath, $csvContent);

        $response = $this->postJson('/api/drafts/import', [
            'file' => new UploadedFile($tempPath, 'msi_inv_tecno.csv', 'text/csv', null, true),
        ], ['X-Company' => 'msi']);

        $response->assertOk()
            ->assertJsonPath('data.total_rows', 1)
            ->assertJsonPath('data.success', 1)
            ->assertJsonPath('data.failed', 0);

        $draft = Draft::withoutGlobalScopes()->where('company_id', $msi->id)->where('cn_number', '2611000999')->first();
        $this->assertNotNull($draft);
        $this->assertSame('004.046', $draft->kode_bt);
        $this->assertSame('REGULAR', $draft->invoice_type);

        @unlink($tempPath);
    }

    public function test_draft_import_template_download_matches_company(): void
    {
        Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        $msiResponse = $this->get('/api/drafts/import/template?company=msi');
        $msiResponse->assertOk();
        $this->assertStringContainsString('template_import_draft_msi.xlsx', (string) $msiResponse->headers->get('Content-Disposition'));

        $cvTopResponse = $this->get('/api/drafts/import/template');
        $cvTopResponse->assertOk();
        $this->assertStringContainsString('template_import_draft_cv_top.xlsx', (string) $cvTopResponse->headers->get('Content-Disposition'));
    }

    public function test_msi_draft_index_searches_msi_columns_without_affecting_cv_top(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        Draft::create([
            'area' => 'jabar',
            'kode_bt' => 'BT-TOP-1',
            'dealer_code' => 'DLR-TOP-1',
            'dealer_name' => 'TOKO TOP',
            'dsa' => 'SALES TOP',
            'rsm' => 'RSM TOP',
            'support_amount' => 500000,
            'dpp' => 450450,
            'item_name' => 'REMARK TOP SPECIAL',
            'program_name' => 'PROGRAM TOP',
            'cn_number' => 'CN-TOP-1',
            'status' => 'ready',
        ]);

        app(CompanyContext::class)->run($msi->id, function () {
            Draft::create([
                'area' => 'jabar',
                'kode_bt' => '004.046',
                'dealer_code' => 'ID409841',
                'dealer_name' => 'BSC PONSEL',
                'dsa' => 'ANGGA FRANSISKA',
                'rsm' => 'JOHAN ARIF',
                'support_amount' => 120000,
                'region' => 'BENGKULU',
                'dpp' => 108108.11,
                'item_name' => 'Marketing Service Fee September 2026 BSC PONSEL',
                'program_name' => 'September 2026 Key Model Sell Through Program',
                'npwp_type' => 'NON PKP',
                'cn_number' => '2611000272',
                'invoice_date' => '2026-11-11',
                'address' => 'JL YOSS SUDARSO LUBUK LINGGAU',
                'status' => 'ready',
            ]);
        });

        // Search by MSI Shop Code (kode_bt), Sales (dsa), ASM (rsm), and Remark (item_name)
        foreach (['004.046', 'ANGGA FRANSISKA', 'JOHAN ARIF', 'Marketing Service Fee'] as $term) {
            $this->getJson('/api/drafts?search='.urlencode($term), ['X-Company' => 'msi'])
                ->assertOk()
                ->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.kode_bt', '004.046')
                ->assertJsonPath('data.0.dealer_name', 'BSC PONSEL')
                ->assertJsonPath('data.0.dsa', 'ANGGA FRANSISKA')
                ->assertJsonPath('data.0.rsm', 'JOHAN ARIF')
                ->assertJsonPath('data.0.npwp_type', 'NON PKP')
                ->assertJsonPath('data.0.address', 'JL YOSS SUDARSO LUBUK LINGGAU');
        }

        // CV TOP SELULAR keeps its existing search scope (does not match item_name)
        $this->getJson('/api/drafts?search='.urlencode('REMARK TOP SPECIAL'))
            ->assertOk()
            ->assertJsonPath('total', 0);

        $this->getJson('/api/drafts?search='.urlencode('DLR-TOP-1'))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.dealer_name', 'TOKO TOP');
    }

    public function test_msi_import_reads_no_ref_column_with_blank_and_filled_rows_and_searches_by_no_ref(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Lembar1');

        $headers = [
            null, 'Shop Code', 'Shop Name', 'Sales', 'ASM', 'UFP', 'Region Code',
            'DPP', 'Remark', 'Remark I', 'Remark II', 'No. CN', 'No. ref', 'TANGGAL INVOICE', 'ALAMAT',
        ];
        $sheet->fromArray([$headers], null, 'A4');

        // BONUS row: No. ref kosong
        $sheet->fromArray([[
            1, '004.046', 'BSC PONSEL', 'ANGGA FRANSISKA', 'JOHAN ARIF', 100000, 'JAMBI',
            100000, 'Reword Bonus Key Model Sell Through Program', 'Key Model Sell Through Program - October 2026', 'BONUS',
            '2612000418', '', '2026-12-14', 'JL IR.H.JUANDA',
        ]], null, 'A5');

        // NON PKP row: No. ref terisi
        $sheet->fromArray([[
            2, '317.284', 'GOLDEN CELL', 'WANDITO', 'A DESWAN FIRNANDO', 120000, 'BENGKULU',
            108108.11, 'MARKETING SERVICE FEE Key Model Sell Through Program', 'Key Model Sell Through Program - October 2026', 'NON PKP',
            '2612000060', '2612000090', '2026-12-14', 'JL FLAMBOYAN RAYA 9',
        ]], null, 'A6');

        $tempPath = @tempnam(sys_get_temp_dir(), 'test_msi_no_ref_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        $this->postJson('/api/drafts/import', [
            'file' => new UploadedFile($tempPath, 'msi_no_ref.xlsx', null, null, true),
            'invoice_type' => 'REGULAR',
            'preview' => '1',
        ], ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('data.rows.0.cn_number', '2612000418')
            ->assertJsonPath('data.rows.0.no_ref', null)
            ->assertJsonPath('data.rows.1.cn_number', '2612000060')
            ->assertJsonPath('data.rows.1.no_ref', '2612000090');

        $this->postJson('/api/drafts/import', [
            'file' => new UploadedFile($tempPath, 'msi_no_ref.xlsx', null, null, true),
            'invoice_type' => 'REGULAR',
        ], ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('data.total_rows', 2)
            ->assertJsonPath('data.success', 2)
            ->assertJsonPath('data.failed', 0);

        $bonusDraft = Draft::withoutGlobalScopes()->where('company_id', $msi->id)->where('cn_number', '2612000418')->firstOrFail();
        $nonPkpDraft = Draft::withoutGlobalScopes()->where('company_id', $msi->id)->where('cn_number', '2612000060')->firstOrFail();

        $this->assertNull($bonusDraft->no_ref);
        $this->assertSame('2612000090', $nonPkpDraft->no_ref);

        $this->getJson('/api/drafts?search=2612000090', ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.cn_number', '2612000060')
            ->assertJsonPath('data.0.no_ref', '2612000090');

        @unlink($tempPath);
    }

    public function test_can_update_draft_npwp_type_and_sync_invoice_and_data_program(): void
    {
        Storage::fake('public');

        $draft = Draft::create([
            'no' => '1',
            'region' => 'BIG BANDUNG',
            'dealer_code' => 'DLR-001',
            'kode_bt' => 'BT001',
            'dealer_name' => 'TOKO CV TOP',
            'customer_name' => 'CV TOP SELULAR',
            'npwp_type' => 'BADAN',
            'pph_type' => 'BADAN',
            'invoice_type' => 'REGULAR',
            'cn_number' => 'CN-EDIT-001',
            'invoice_date' => '2026-12-16',
            'program_name' => 'Program Desember 2026',
            'program_period' => 'Desember 2026',
            'support_amount' => 10000000,
            'dpp' => 9009009,
            'dpp_lain' => 8258258,
            'ppn' => 990991,
            'pph' => 180180,
            'netpay' => 9819820,
            'status' => 'invoiced',
        ]);

        $invoice = Invoice::create([
            'draft_id' => $draft->id,
            'invoice_number' => 'CN-EDIT-001',
            'cn_number' => 'CN-EDIT-001',
            'invoice_date' => '2026-12-16',
            'invoice_type' => 'REGULAR',
            'dealer_name' => 'TOKO CV TOP',
            'dealer_code' => 'DLR-001',
            'customer_name' => 'CV TOP SELULAR',
            'npwp_type' => 'BADAN',
            'pph_type' => 'BADAN',
            'support_amount' => 10000000,
            'dpp' => 9009009,
            'dpp_lain' => 8258258,
            'ppn' => 990991,
            'pph' => 180180,
            'netpay' => 9819820,
            'status' => 'generated',
        ]);

        $dp = DataProgram::create([
            'draft_id' => $draft->id,
            'row_hash' => "draft_{$draft->id}",
            'dealer_name' => 'TOKO CV TOP',
            'kode_bt' => 'BT001',
            'program_name' => 'Program Desember 2026',
            'wajib_pajak' => 'BADAN',
            'trf_pph' => 'BADAN',
            'incentive' => 10000000,
            'dpp' => 9009009,
            'dpp_lain' => 8258258,
            'ppn' => 990991,
            'nilai_pph' => 180180,
            'net_pay' => 9819820,
        ]);

        $this->putJson("/api/drafts/{$draft->id}", [
            'cn_number' => 'CN-EDIT-001',
            'dealer_name' => 'TOKO CV TOP',
            'dealer_code' => 'DLR-001',
            'kode_bt' => 'BT001',
            'npwp_type' => 'PRIBADI',
            'pph_type' => 'PRIBADI',
            'support_amount' => 10000000,
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('draft.npwp_type', 'PRIBADI')
            ->assertJsonPath('draft.pph_type', 'PRIBADI');

        $draft->refresh();
        $invoice->refresh();
        $dp->refresh();

        $this->assertSame('PRIBADI', $draft->npwp_type);
        $this->assertSame('ready', $draft->status);
        $this->assertEquals(9009009, (float) $draft->dpp);
        $this->assertEquals(0, (float) $draft->dpp_lain);
        $this->assertEquals(0, (float) $draft->ppn);
        $this->assertEquals(225225, (float) $draft->pph);
        $this->assertEquals(8783784, (float) $draft->netpay);

        $this->assertSame('PRIBADI', $invoice->npwp_type);
        $this->assertEquals(8783784, (float) $invoice->netpay);
        $this->assertNotNull($invoice->pdf_path);
        Storage::disk('public')->assertExists($invoice->pdf_path);

        $this->assertSame('PRIBADI', $dp->wajib_pajak);
        $this->assertSame('PRIBADI', $dp->trf_pph);
        $this->assertEquals(8783784, (float) $dp->net_pay);

        // Draft yang kembali Ready bisa di-generate ulang menjadi Invoice tanpa membuat duplikat
        $this->postJson("/api/invoices/generate/{$draft->id}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('invoice.id', $invoice->id)
            ->assertJsonPath('invoice.npwp_type', 'PRIBADI');

        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, DataProgram::count());
        $this->assertSame('invoiced', $draft->fresh()->status);
        $this->assertSame('generated', $invoice->fresh()->status);
        $this->assertEquals(8783784, (float) $invoice->fresh()->netpay);
    }

    public function test_drafts_index_returns_program_filter_options_and_filters_by_program_name(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        app(CompanyContext::class)->run($msi->id, function (): void {
            Draft::create([
                'cn_number' => '2612000101',
                'dealer_name' => 'TOKO ALPHA',
                'program_name' => 'October 2026 Key Model Sell Through',
                'support_amount' => 100000,
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);

            Draft::create([
                'cn_number' => '2612000102',
                'dealer_name' => 'TOKO BETA',
                'program_name' => 'November 2026 Display Bonus',
                'support_amount' => 200000,
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);

            Draft::create([
                'cn_number' => '2612000103',
                'dealer_name' => 'TOKO GAMMA',
                'program_name' => 'November 2026 Display Bonus',
                'support_amount' => 300000,
                'invoice_type' => 'REGULAR',
                'status' => 'invoiced',
            ]);
        });

        // Per-page 1 tetap mengembalikan seluruh ready_ids lintas halaman (tidak termasuk yang sudah invoiced)
        $allRes = $this->getJson('/api/drafts?per_page=1', ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('ready_count', 2)
            ->assertJsonPath('filter_options.programs', [
                'November 2026 Display Bonus',
                'October 2026 Key Model Sell Through',
            ]);
        $this->assertCount(2, $allRes->json('ready_ids'));

        $filteredRes = $this->getJson('/api/drafts?program='.urlencode('November 2026 Display Bonus'), ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('ready_count', 1)
            ->assertJsonPath('filter_options.programs', [
                'November 2026 Display Bonus',
                'October 2026 Key Model Sell Through',
            ]);
        $this->assertCount(1, $filteredRes->json('ready_ids'));
    }

    public function test_msi_can_batch_delete_selected_drafts_without_deleting_invoiced_or_allowing_cv_top(): void
    {
        // CV TOP tidak diizinkan menggunakan hapus massal draft (khusus MSI)
        $topDraft = Draft::create([
            'cn_number' => 'CN-TOP-DEL-1',
            'dealer_name' => 'TOKO TOP',
            'support_amount' => 100000,
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);
        $this->postJson('/api/drafts/delete-batch', ['ids' => [$topDraft->id]])
            ->assertForbidden();
        $this->assertDatabaseHas('drafts', ['id' => $topDraft->id]);

        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        [$d1, $d2, $invoicedDraft] = app(CompanyContext::class)->run($msi->id, function (): array {
            $first = Draft::create([
                'cn_number' => '2612900001',
                'dealer_name' => 'TOKO MSI 1',
                'support_amount' => 100000,
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);
            $second = Draft::create([
                'cn_number' => '2612900002',
                'dealer_name' => 'TOKO MSI 2',
                'support_amount' => 200000,
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);
            $third = Draft::create([
                'cn_number' => '2612900003',
                'dealer_name' => 'TOKO MSI 3',
                'support_amount' => 300000,
                'invoice_type' => 'REGULAR',
                'status' => 'invoiced',
            ]);
            Invoice::create([
                'draft_id' => $third->id,
                'invoice_number' => '2612900003',
                'cn_number' => '2612900003',
                'invoice_type' => 'REGULAR',
                'dealer_name' => 'TOKO MSI 3',
                'support_amount' => 300000,
                'status' => 'generated',
            ]);

            return [$first, $second, $third];
        });

        // Hapus 3 draft terpilih: 2 draft ready terhapus, 1 draft yang sudah punya invoice dilewati
        $this->postJson('/api/drafts/delete-batch', [
            'ids' => [$d1->id, $d2->id, $invoicedDraft->id],
        ], ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('deleted_count', 2)
            ->assertJsonPath('skipped_count', 1);

        $this->assertDatabaseMissing('drafts', ['id' => $d1->id]);
        $this->assertDatabaseMissing('drafts', ['id' => $d2->id]);
        $this->assertDatabaseHas('drafts', ['id' => $invoicedDraft->id]);
    }
}
