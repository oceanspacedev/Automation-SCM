<?php

namespace Tests\Feature;

use App\Jobs\ImportDealerFile;
use App\Models\Brand;
use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\MasterProgram;
use App\Models\Region;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\DataProgramSyncService;
use App\Services\DataResetService;
use App\Services\DealerImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class DealerImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // API selain login, form publik & webhook butuh login
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        // File yang diunggah disimpan sementara di disk local sampai import di background selesai
        Storage::fake('local');
    }

    private const HEADER = ['ID Customer', 'Nama Customer', 'Alias', 'Alamat', 'ID GS', 'Nama GS', 'Status GS', 'NPWP/NIK', 'NAMA NPWP/NIK', 'Reffnote', 'Status DL', 'Nama Customer', 'Jenis NPWP', 'Telemarketing', 'No. WA Telemarketing', 'Big Area', 'SALES AREA'];

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function makeMasterFile(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('Master Dealer CV TOP')->fromArray([self::HEADER, ...$rows]);
        $path = tempnam(sys_get_temp_dir(), 'dealers').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    private function row(string $kodeBt, string $name, string $bigArea, string $reffnote = 'REALME - DP BANDUNG', string $statusGs = 'Enabled', string $idGs = 'DLAA0001'): array
    {
        return [$kodeBt, $name, 'ALIAS '.$name, 'JL. CONTOH', $idGs, 'GS '.$name, $statusGs, '3277030808650024', 'PEMILIK '.$name, $reffnote, '-', $name, 'PRIBADI', 'AKHMAD ZULFIKAR', '087778888837', $bigArea, 'AMIN BURHANUDIN'];
    }

    public function test_import_replaces_master_dealer_and_maps_areas_from_big_area_or_reffnote(): void
    {
        Dealer::create(['area' => 'jabar', 'id_realme' => 'DUMMY01', 'kode_bt' => 'BT99999', 'dealer_name' => 'DEALER DUMMY']);

        $file = $this->makeMasterFile([
            $this->row('BT02657', 'AWEI CELL', 'BIG BANDUNG'),
            $this->row('BTO5768', 'TOKO JOGJA', 'BIG JOGJA', 'REALME - DP SEMARANG', 'Disabled', 'DLCB2930'),
            $this->row('BT03000', 'TOKO SOLO', 'BIG SOLO', 'REALME - DP SEMARANG', 'Enabled', 'DLCB2930'),
            $this->row('BT04000', 'TOKO TANPA BIG AREA', '-', 'REALME - DP PURWOKERTO'),
            $this->row('BT05000', 'TOKO TANPA AREA', '-', '-'),
            $this->row('BT02657', 'AWEI CELL BARU', 'BIG BANDUNG'),
            // "BTO5760" & "BT05760" adalah dua toko berbeda: keduanya harus tetap ada
            $this->row('BTO5760', 'BARITO CELL', 'BIG TEGAL', 'REALME - DP PURWOKERTO'),
            $this->row('BT05760', 'CV TRANS JAYA ELEKTRONIK', 'BIG CPS', 'REALME - DP BANDUNG', 'Disabled'),
        ]);

        $this->artisan('dealers:import', ['file' => $file])->assertSuccessful();

        $this->assertDatabaseMissing('dealers', ['kode_bt' => 'BT99999']);
        $this->assertSame(6, Dealer::withoutGlobalScopes()->count());

        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BTO5760', 'dealer_name' => 'BARITO CELL', 'area' => 'jateng']);
        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT05760', 'dealer_name' => 'CV TRANS JAYA ELEKTRONIK', 'area' => 'jabar']);

        // Baris terakhir untuk kode BT dobel yang dipakai
        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT02657', 'dealer_name' => 'AWEI CELL BARU', 'area' => 'jabar', 'region' => 'BIG BANDUNG', 'telemarketing' => 'AKHMAD ZULFIKAR', 'telemarketing_phone' => '087778888837', 'sales_person' => 'AMIN BURHANUDIN', 'npwp_type' => 'PRIBADI']);

        // BTO… disimpan sebagai BT0…, JOGJA masuk Jawa Tengah, Disabled = nonaktif, ID GS boleh dipakai beberapa toko
        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT05768', 'area' => 'jateng', 'region' => 'BIG JOGJA', 'is_active' => false, 'id_realme' => 'DLCB2930']);
        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT03000', 'id_realme' => 'DLCB2930']);

        // Big Area kosong: area dari Reffnote, region dibiarkan kosong
        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT04000', 'area' => 'jateng', 'region' => null]);

        // Tanpa Big Area & Reffnote: dilewati dan dicatat di file
        $this->assertDatabaseMissing('dealers', ['kode_bt' => 'BT05000']);
        $this->assertFileExists(storage_path('app/dealer-import/dealer-belum-diimport.xlsx'));

        // Region dari Big Area otomatis masuk Master Region area masing-masing
        $this->assertTrue(Region::withoutGlobalScopes()->where(['area' => 'jateng', 'name' => 'BIG JOGJA'])->exists());
        $this->assertTrue(Region::withoutGlobalScopes()->where(['area' => 'jateng', 'name' => 'BIG SOLO'])->exists());
    }

    public function test_import_moves_big_karawang_and_big_cps_to_big_kcps(): void
    {
        foreach (['BIG KARAWANG', 'BIG CPS', 'BIG CISUKA', 'BIG BANDUNG'] as $name) {
            Region::withoutGlobalScopes()->firstOrCreate(['area' => 'jabar', 'name' => $name], ['is_active' => true]);
        }
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT70001', 'dealer_name' => 'TOKO KARAWANG LAMA', 'region' => 'BIG KARAWANG']);
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT70002', 'dealer_name' => 'TOKO CPS', 'region' => 'BIG CPS']);
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT70003', 'dealer_name' => 'TOKO BANDUNG', 'region' => 'BIG BANDUNG']);
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT70006', 'dealer_name' => 'TOKO CISUKA LAMA', 'region' => 'BIG CISUKA']);

        $file = $this->makeMasterFile([
            $this->row('BT70002', 'TOKO CPS', 'BIG KCPS'),
            $this->row('BT70004', 'TOKO FILE LAMA', 'Big Cps'),
            $this->row('BT70005', 'TOKO KARAWANG BARU', 'BIG KARAWANG', '-'),
            $this->row('BT70007', 'TOKO CISUKA BARU', 'BIG CISUKA', '-'),
        ]);

        $this->post('/api/dealers/import', ['file' => new UploadedFile($file, 'Master Customer CV TOP Big KCPS.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertAccepted()
            ->assertJsonPath('status.state', 'done');

        // Dari file (nama baru maupun lama) dan toko lama yang tidak ada di file: semuanya BIG KCPS di Jawa Barat
        foreach (['BT70001', 'BT70002', 'BT70004', 'BT70005', 'BT70006', 'BT70007'] as $kodeBt) {
            $this->assertDatabaseHas('dealers', ['kode_bt' => $kodeBt, 'area' => 'jabar', 'region' => 'BIG KCPS']);
        }
        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT70003', 'region' => 'BIG BANDUNG']);

        $this->assertDatabaseHas('regions', ['area' => 'jabar', 'name' => 'BIG KCPS', 'is_active' => true]);
        foreach (['BIG KARAWANG', 'BIG CPS', 'BIG CISUKA'] as $oldName) {
            $this->assertDatabaseHas('regions', ['name' => $oldName, 'is_active' => false]);
        }
        $this->assertDatabaseHas('regions', ['name' => 'BIG BANDUNG', 'is_active' => true]);
    }

    public function test_master_dealer_can_be_imported_from_the_web_without_removing_other_dealers(): void
    {
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT99999', 'dealer_name' => 'DEALER LAMA']);

        $file = $this->makeMasterFile([
            $this->row('BT02657', 'AWEI CELL', 'BIG BANDUNG'),
            $this->row('BT03000', 'TOKO SOLO', 'BIG SOLO', 'REALME - DP SEMARANG'),
            $this->row('BT05000', 'TOKO TANPA AREA', '-', '-'),
        ]);

        // Import berjalan di antrean (sync saat tes), jadi statusnya sudah selesai begitu respons kembali
        $this->post('/api/dealers/import', ['file' => new UploadedFile($file, 'Master Customer CV TOP.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertAccepted()
            ->assertJsonPath('status.state', 'done')
            ->assertJsonPath('status.type', 'dealers')
            ->assertJsonPath('status.file_name', 'Master Customer CV TOP.xlsx');

        $this->getJson('/api/dealers/import/status')
            ->assertOk()
            ->assertJsonPath('status.result.imported', 2)
            ->assertJsonPath('status.result.per_area', ['Jawa Barat' => 1, 'Jawa Tengah' => 1])
            ->assertJsonPath('status.result.skipped.0.kode_bt', 'BT05000')
            ->assertJsonPath('status.result.skipped.0.reason', 'Big Area & Reffnote kosong / tidak dikenal');
        $this->assertSame([], Storage::disk('local')->allFiles('dealer-import'));

        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT99999']);
        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT03000', 'area' => 'jateng']);

        $this->get('/api/dealers/import/skipped')->assertOk()->assertDownload('dealer-belum-diimport.xlsx');
    }

    public function test_exported_dealers_of_an_area_can_be_imported_again_unchanged(): void
    {
        $agreement = 'https://drive.google.com/open?id=1PhOk1VkVCQiFAmjqM9OmApTdbgF3SCmH';
        Dealer::create([
            'area' => 'jabar', 'kode_bt' => 'BT02657', 'dealer_name' => 'AWEI CELL', 'id_realme' => 'DLAA0001', 'npwp' => '3277030808650024',
            'npwp_type' => 'PRIBADI', 'telemarketing' => 'AKHMAD ZULFIKAR', 'telemarketing_phone' => '087778888837', 'region' => 'BIG BANDUNG', 'is_active' => false,
            'agreement_url' => $agreement, 'email' => 'awei.cell@gmail.com',
        ]);
        Dealer::create(['area' => 'jateng', 'kode_bt' => 'BT03000', 'dealer_name' => 'TOKO SOLO', 'region' => 'BIG SOLO']);

        $rows = $this->downloadedSpreadsheetRows($this->get('/api/dealers/export?area=jabar')->assertOk());

        $this->assertSame(self::HEADER[0], $rows[0][0]);
        $this->assertCount(2, $rows);
        $this->assertSame(['BT02657', 'AWEI CELL', 'DLAA0001', 'Disabled', '3277030808650024', '087778888837', 'BIG BANDUNG'], [$rows[1][0], $rows[1][1], $rows[1][4], $rows[1][6], $rows[1][7], $rows[1][12], $rows[1][13]]);

        // Email lalu Agreement di kolom terakhir: agreement berupa teks pendek "Link AGR" yang membuka dokumennya
        $this->assertSame(['Email', 'awei.cell@gmail.com'], [$rows[0][15], $rows[1][15]]);
        $file = $this->saveDownloadedSpreadsheet($this->get('/api/dealers/export?area=jabar'));
        $agreementCell = IOFactory::load($file)->getActiveSheet()->getCell('Q2');
        $this->assertSame('Agreement', $rows[0][16]);
        $this->assertSame('Link AGR', $agreementCell->getValue());
        $this->assertSame($agreement, $agreementCell->getHyperlink()->getUrl());

        // File export langsung bisa diimport ulang tanpa mengubah data (agreement toko tetap)
        $this->post('/api/dealers/import', ['file' => new UploadedFile($file, 'export.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertAccepted()
            ->assertJsonPath('status.result.imported', 1)
            ->assertJsonPath('status.result.skipped', []);

        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT02657', 'area' => 'jabar', 'npwp' => '3277030808650024', 'telemarketing_phone' => '087778888837', 'is_active' => false, 'agreement_url' => $agreement, 'email' => 'awei.cell@gmail.com']);
        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT03000', 'area' => 'jateng']);
    }

    public function test_dealer_import_rejects_files_that_are_not_the_master_dealer_excel(): void
    {
        $this->post('/api/dealers/import', ['file' => UploadedFile::fake()->create('dealer.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([['Kolom A', 'Kolom B'], ['x', 'y']]);
        $path = tempnam(sys_get_temp_dir(), 'dealers').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        // File lain baru ketahuan saat diproses di background: statusnya gagal dengan alasannya
        $this->post('/api/dealers/import', ['file' => new UploadedFile($path, 'lain.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertAccepted()
            ->assertJsonPath('status.state', 'failed')
            ->assertJsonPath('status.message', 'Kolom "ID CUSTOMER" tidak ditemukan di baris header file.');
        $this->assertSame([], Storage::disk('local')->allFiles('dealer-import'));
    }

    public function test_the_agreement_import_refuses_a_file_without_kode_bt_and_agrement(): void
    {
        $file = new UploadedFile($this->makeMasterFile([$this->row('BT02657', 'AWEI CELL', 'BIG BANDUNG')]), 'Master Customer CV TOP.xlsx', null, null, true);

        // Import Agreement dengan file CV TOP: ditolak, Master Dealer tidak berubah
        $this->post('/api/dealers/import', ['file' => $file, 'type' => 'agreements'], ['Accept' => 'application/json'])
            ->assertAccepted()
            ->assertJsonPath('status.type', 'agreements')
            ->assertJsonPath('status.state', 'failed')
            ->assertJsonPath('status.message', 'Bukan file agreement: tidak ada sheet dengan kolom Kode BT dan AGREMENT di 10 baris teratas.');
        $this->assertDatabaseMissing('dealers', ['kode_bt' => 'BT02657']);

        // Import Data Dealer dengan file yang sama: masuk sebagai data toko
        $this->post('/api/dealers/import', ['file' => $file, 'type' => 'dealers'], ['Accept' => 'application/json'])
            ->assertAccepted()
            ->assertJsonPath('status.type', 'dealers')
            ->assertJsonPath('status.state', 'done');
        $this->assertDatabaseHas('dealers', ['kode_bt' => 'BT02657']);
    }

    public function test_only_one_dealer_import_runs_at_a_time(): void
    {
        Queue::fake();
        $file = fn () => new UploadedFile($this->makeMasterFile([$this->row('BT02657', 'AWEI CELL', 'BIG BANDUNG')]), 'Master Customer CV TOP.xlsx', null, null, true);

        $this->post('/api/dealers/import', ['file' => $file()], ['Accept' => 'application/json'])
            ->assertAccepted()
            ->assertJsonPath('status.state', 'queued');
        Queue::assertPushed(ImportDealerFile::class);

        $this->post('/api/dealers/import', ['file' => $file()], ['Accept' => 'application/json'])
            ->assertStatus(409)
            ->assertJsonPath('status.state', 'queued');
        Queue::assertPushed(ImportDealerFile::class, 1);

        // Import yang statusnya tidak berubah lebih dari sejam dianggap berhenti, jadi import baru boleh mulai
        $this->travel(71)->minutes();
        $this->post('/api/dealers/import', ['file' => $file()], ['Accept' => 'application/json'])->assertAccepted();
        Queue::assertPushed(ImportDealerFile::class, 2);
    }

    public function test_dealer_kode_bt_is_required_unique_and_normalized(): void
    {
        $this->postJson('/api/dealers', ['dealer_name' => 'TOKO A'], ['X-Area' => 'jabar'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['kode_bt']);

        $this->postJson('/api/dealers', ['kode_bt' => 'bto1234', 'dealer_name' => 'TOKO A'], ['X-Area' => 'jabar'])
            ->assertCreated()
            ->assertJsonPath('data.kode_bt', 'BT01234');

        $this->postJson('/api/dealers', ['kode_bt' => 'BT01234', 'dealer_name' => 'TOKO B'], ['X-Area' => 'jabar'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['kode_bt']);
    }

    public function test_dealer_suggestions_include_stores_without_id_realme(): void
    {
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT07777', 'dealer_name' => 'TOKO TANPA GS', 'is_active' => true]);

        $this->getJson('/api/dealers/suggestions?query=BTO7777', ['X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('data.0.dealer_name', 'TOKO TANPA GS')
            ->assertJsonPath('data.0.id_realme', 'BT07777');

        // Toko yang kode BT-nya tetap ditulis "BTO…" (karena "BT0…" dipakai toko lain) tetap bisa dicari & dibuka
        Dealer::create(['area' => 'jateng', 'kode_bt' => 'BTO5760', 'id_realme' => 'DLCD6294', 'dealer_name' => 'BARITO CELL', 'is_active' => true]);

        $this->getJson('/api/dealers/suggestions?query=BTO5760', ['X-Area' => 'jateng'])
            ->assertOk()
            ->assertJsonPath('data.0.dealer_name', 'BARITO CELL');
        $this->getJson('/api/dealers/suggestions?query=DLCD6294', ['X-Area' => 'jateng'])
            ->assertJsonPath('data.0.kode_bt', 'BTO5760');
        $this->getJson('/api/dealers/lookup?id_realme=BTO5760')
            ->assertJsonPath('data.dealer_name', 'BARITO CELL');
    }

    public function test_dealer_suggestions_report_the_total_and_load_the_next_page_with_an_offset(): void
    {
        foreach (['TOKO C', 'TOKO A', 'TOKO B'] as $index => $name) {
            Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT0100'.$index, 'dealer_name' => $name, 'sales_person' => 'DODI PERMANA', 'is_active' => true]);
        }
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT01009', 'dealer_name' => 'TOKO TUTUP', 'is_active' => false]);

        // Jumlah toko yang ditampilkan form adalah semua toko aktif, bukan hanya halaman pertama
        $this->getJson('/api/dealers/suggestions?limit=2', ['X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.dealer_name', 'TOKO A')
            ->assertJsonPath('data.0.sales_person', 'DODI PERMANA');

        $this->getJson('/api/dealers/suggestions?limit=2&offset=2', ['X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.dealer_name', 'TOKO C');
    }

    public function test_data_program_takes_sales_and_telemarketing_from_master_dealer(): void
    {
        Http::fake();

        MasterProgram::create(['code' => 'PROGRAM 900', 'name' => 'PROGRAM DEALER TM TEST']);
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT02657', 'dealer_name' => 'AWEI CELL', 'telemarketing' => 'AKHMAD ZULFIKAR', 'telemarketing_phone' => '087778888837', 'sales_person' => null]);

        // Kode BT di draft ditulis "BTO…" tetap ketemu dealernya
        $draft = Draft::create(['area' => 'jabar', 'dealer_name' => 'AWEI CELL', 'kode_bt' => 'BTO2657', 'program_name' => 'PROGRAM DEALER TM TEST', 'support_amount' => 1000, 'status' => 'invoiced']);

        app(DataProgramSyncService::class)->syncDraftToDataProgram($draft, false);

        $dataProgram = DataProgram::withoutGlobalScopes()->where('draft_id', $draft->id)->first();
        $this->assertSame('AKHMAD ZULFIKAR', $dataProgram->telemarketing);
        $this->assertSame('087778888837', $dataProgram->telemarketing_phone);
        // Sales kosong di dealer dibiarkan kosong (Master Program tidak lagi menyimpan sales)
        $this->assertNull($dataProgram->sales_person);
    }

    public function test_msi_company_can_import_msi_master_dealer_csv_without_affecting_cv_top(): void
    {
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT99999', 'dealer_name' => 'CV TOP EXISTING', 'region' => 'BIG BANDUNG']);

        $csv = "\xEF\xBB\xBF".<<<'CSV'
,KODE CUST,ALIAS NAME,SALES,ASM,REGION,STATUS,KATEGORI DEALER,PROMOTOR,JUMLAH PROMOTOR,DEALER NAME,KOTA,AREA,IDE DCR,DEALER NAME DCR,R NOTE,TELEMARKETING,DEALER TYPE
ID4023897,007.002,PT ARTHA MULIA ENERGI (AK PHONE),AZWAR,AZWAR,JAMBI,DEALER AKTIF,RKA,PROMOTOR,2,PT ARTHA MULIA ENERGI,JAMBI,JAMBI,ID4023897,PT. ARTHA MULIA ENERGI, T-JAMBI ,  TRIA LESTARI  ,PKP
0,321.141,CV. CENTRAL JAYA TEKNOLOGI,MUKHLIS,EKI HERDIYAN,RIAU,DEALER AKTIF,IR DEALER,0,0,0,BENGKALIS,RIAU,,,,,PKP
0,320.959,NOVRI PONSEL,MUHAMMAD DZAKY,VACANT BENGKULU,BENGKULU,DEALER PASIF,IR DEALER,0,0,`,KAUR,BENGKULU,0,0, T-BENGKULU ,0,NON PKP
ID400373,022.010,JC MY PHONE,0,0,0,0,0,0,1,JIMMY CHEN,-,RIAU,ID400373,JC MY PHONE, T-PEKANBARU ,  DEA LESTARI  ,NON PKP
0,BT10312,ASIA PONSEL AIR MOLEK,0,0,0,0,0,0,0,0,0,0,0,0, T-PEKANBARU ,0,NON PKP
0,321.279,BOLANG CELL TUNGKAL JAYA,ARMA JAILANI,A DESWAN FIRNANDO,SUMATERA SELATAN,DEALER NOO,IR DEALER,0,0,0,MUSI BANYUASIN,SULSEL,,,,,
ID401844,RISM1,PT RETAIL INDONESIA SELALU MAJU CS,0,0,0,0,0,0,0,PT RETAIL INDONESIA SELALU MAJU CS,JAKARTA UTARA,JABO,ID401844,PT. RETAIL INDONESIA SELALU MAJU, T-JABODETABEK ,0,PKP
ID401844,RISM2,PT RETAIL INDONESIA SELALU MAJU JB,0,0,0,0,0,0,0,PT RETAIL INDONESIA SELALU MAJU JB,JAKARTA UTARA,JABO,ID401844,PT. RETAIL INDONESIA SELALU MAJU, T-JABODETABEK ,0,PKP
ID410953,003.019,"DAHSYAT CELL
",WANDITO,A DESWAN FIRNANDO,KEPULAUAN BANGKA BELITUNG,DEALER AKTIF,RKA,PROMOTOR,3,DAHSYAT CELL,PANGKAL PINANG,BANGKA,ID410953,DAHSYAT CELL, T-PALEMBANG ,  LINSI TRI OSI BILKIS  ,PKP
CSV;

        $path = tempnam(sys_get_temp_dir(), 'msi_dealers').'.csv';
        file_put_contents($path, $csv);

        try {
            $this->post('/api/dealers/import', [
                'file' => new UploadedFile($path, 'Master Dealer MSI.csv', 'text/csv', null, true),
                'replace_existing' => '1',
                'type' => 'dealers',
            ], ['Accept' => 'application/json', 'X-Company' => 'msi'])
                ->assertAccepted()
                ->assertJsonPath('status.message', null)
                ->assertJsonPath('status.state', 'done')
                ->assertJsonPath('status.result.imported', 9)
                ->assertJsonPath('status.result.skipped', []);

            // CV TOP data remains untouched
            $this->assertDatabaseHas('dealers', ['company_id' => 1, 'kode_bt' => 'BT99999', 'dealer_name' => 'CV TOP EXISTING']);
            $this->assertSame(1, Dealer::where('company_id', 1)->count());

            // MSI rows are cleanly parsed, cleaned, and normalized into MSI's unified national area with region filters
            $this->assertDatabaseHas('dealers', [
                'company_id' => 2,
                'area' => 'jabar',
                'kode_bt' => '007.002',
                'id_realme' => 'ID4023897',
                'dealer_name' => 'PT ARTHA MULIA ENERGI',
                'alias' => 'PT ARTHA MULIA ENERGI (AK PHONE)',
                'gs_name' => 'PT. ARTHA MULIA ENERGI',
                'region' => 'JAMBI',
                'address' => null,
                'reffnote' => 'T-JAMBI',
                'telemarketing' => 'TRIA LESTARI',
                'sales_person' => 'AZWAR',
                'asm' => 'AZWAR',
                'npwp_type' => 'PKP',
                'is_active' => true,
            ]);

            $this->assertDatabaseHas('dealers', [
                'company_id' => 2,
                'area' => 'jabar',
                'kode_bt' => '321.141',
                'id_realme' => null,
                'dealer_name' => 'CV. CENTRAL JAYA TEKNOLOGI',
                'region' => 'RIAU',
                'address' => null,
                'sales_person' => 'MUKHLIS',
                'asm' => 'EKI HERDIYAN',
                'npwp_type' => 'PKP',
            ]);

            $this->assertDatabaseHas('dealers', [
                'company_id' => 2,
                'area' => 'jabar',
                'kode_bt' => '320.959',
                'dealer_name' => 'NOVRI PONSEL',
                'region' => 'BENGKULU',
                'telemarketing' => null,
                'asm' => 'VACANT BENGKULU',
                'npwp_type' => 'NON PKP',
                'is_active' => true,
            ]);

            // Fallback REGION=0 -> AREA=RIAU and REGION=0/AREA=0 -> R NOTE=T-PEKANBARU
            $this->assertDatabaseHas('dealers', ['company_id' => 2, 'area' => 'jabar', 'kode_bt' => '022.010', 'dealer_name' => 'JIMMY CHEN', 'region' => 'RIAU', 'asm' => null, 'telemarketing' => 'DEA LESTARI']);
            $this->assertDatabaseHas('dealers', ['company_id' => 2, 'area' => 'jabar', 'kode_bt' => '321.141', 'region' => 'RIAU', 'telemarketing' => 'DEA LESTARI']);
            $this->assertDatabaseHas('dealers', ['company_id' => 2, 'area' => 'jabar', 'kode_bt' => 'BT10312', 'dealer_name' => 'ASIA PONSEL AIR MOLEK', 'region' => 'RIAU', 'telemarketing' => 'DEA LESTARI']);

            // REGION takes precedence over typo AREA=SULSEL
            $this->assertDatabaseHas('dealers', ['company_id' => 2, 'area' => 'jabar', 'kode_bt' => '321.279', 'dealer_name' => 'BOLANG CELL TUNGKAL JAYA', 'region' => 'SUMATERA SELATAN', 'asm' => 'A DESWAN FIRNANDO']);

            // MSI lists all 9 dealers nationally and supports filtering by region & ASM search
            $this->getJson('/api/dealers', ['X-Company' => 'msi'])
                ->assertOk()
                ->assertJsonPath('data.total', 9);
            $this->getJson('/api/dealers?search=EKI+HERDIYAN', ['X-Company' => 'msi'])
                ->assertOk()
                ->assertJsonPath('data.total', 1)
                ->assertJsonPath('data.data.0.kode_bt', '321.141')
                ->assertJsonPath('data.data.0.asm', 'EKI HERDIYAN');
            $this->getJson('/api/dealers?region=RIAU', ['X-Company' => 'msi'])
                ->assertOk()
                ->assertJsonPath('data.total', 3);
            $this->getJson('/api/dealers?region=SUMATERA+SELATAN', ['X-Company' => 'msi'])
                ->assertOk()
                ->assertJsonPath('data.total', 1)
                ->assertJsonPath('data.data.0.kode_bt', '321.279');

            // Shared IDE DCR across multiple KODE CUST branches
            $this->assertDatabaseHas('dealers', ['company_id' => 2, 'area' => 'jabar', 'kode_bt' => 'RISM1', 'id_realme' => 'ID401844', 'region' => 'JABODETABEK']);
            $this->assertDatabaseHas('dealers', ['company_id' => 2, 'area' => 'jabar', 'kode_bt' => 'RISM2', 'id_realme' => 'ID401844', 'region' => 'JABODETABEK']);

            // Multiline alias collapsed cleanly
            $this->assertDatabaseHas('dealers', ['company_id' => 2, 'area' => 'jabar', 'kode_bt' => '003.019', 'alias' => 'DAHSYAT CELL', 'region' => 'KEPULAUAN BANGKA BELITUNG']);

            // MSI regions registered under company_id = 2 only
            $this->assertTrue(Region::withoutGlobalScopes()->where(['company_id' => 2, 'area' => 'jabar', 'name' => 'SUMATERA SELATAN'])->exists());
            $this->assertFalse(Region::withoutGlobalScopes()->where(['company_id' => 1, 'name' => 'SUMATERA SELATAN'])->exists());

            // PKP check works natively from DEALER TYPE
            $pkpDealer = app(CompanyContext::class)->run(2, fn () => Dealer::withoutGlobalScope('area')->where('kode_bt', '007.002')->firstOrFail());
            $nonPkpDealer = app(CompanyContext::class)->run(2, fn () => Dealer::withoutGlobalScope('area')->where('kode_bt', '320.959')->firstOrFail());
            $this->assertTrue($pkpDealer->isPkp());
            $this->assertFalse($nonPkpDealer->isPkp());

            // CV TOP still strictly rejects MSI format headers
            $this->expectException(\Exception::class);
            $this->expectExceptionMessage('Kolom "ID CUSTOMER" tidak ditemukan di baris header file.');
            app(DealerImportService::class)->import($path, false);
        } finally {
            @unlink($path);
        }
    }

    public function test_msi_export_uses_msi_layout_while_cv_top_keeps_cv_top_layout(): void
    {
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT01001', 'dealer_name' => 'TOP STORE', 'region' => 'BIG BANDUNG']);
        app(CompanyContext::class)->run(2, fn () => Dealer::create([
            'area' => 'jabar',
            'kode_bt' => '007.002',
            'id_realme' => 'ID4023897',
            'dealer_name' => 'PT ARTHA MULIA ENERGI',
            'gs_name' => 'PT. ARTHA MULIA ENERGI DCR',
            'alias' => 'PT ARTHA MULIA ENERGI (AK PHONE)',
            'sales_person' => 'AZWAR',
            'asm' => 'EKI HERDIYAN',
            'region' => 'JAMBI',
            'dealer_status' => 'ACTIVE',
            'dealer_category' => 'RKA',
            'promotor' => 'PROMOTOR',
            'non_promotor' => '4',
            'npwp' => '0765581111331000',
            'city' => 'JAMBI',
            'daerah' => 'JAMBI',
            'reffnote' => 'T-JAMBI',
            'telemarketing' => 'TRIA LESTARI',
            'address' => 'JL KOLONEL ABUNJANI NO.73',
            'npwp_type' => 'PKP',
            'telemarketing_phone' => '+62 851-1776-3913',
            'rebate_phone' => '+62 819-3617-2924',
        ]));

        $msiRes = $this->get('/api/dealers/export', ['X-Company' => 'msi'])->assertOk();
        $msiPath = tempnam(sys_get_temp_dir(), 'msi_export').'.xlsx';
        $topRes = $this->get('/api/dealers/export')->assertOk();
        $topPath = tempnam(sys_get_temp_dir(), 'top_export').'.xlsx';

        try {
            file_put_contents($msiPath, $msiRes->streamedContent());
            file_put_contents($topPath, $topRes->streamedContent());

            $msiRows = IOFactory::load($msiPath)->getActiveSheet()->toArray();
            $msiHeaders = $msiRows[0];
            $topHeaders = IOFactory::load($topPath)->getActiveSheet()->toArray()[0];

            $this->assertSame([
                'NO',
                'KODE CUST',
                'ALIAS NAME',
                'SALES',
                'ASM',
                'REGION',
                'STATUS',
                'KATEGORI DEALER',
                'PROMOTOR',
                'NON PROMOTOR',
                'NPWP',
                'DEALER NAME',
                'KOTA',
                'DAERAH',
                'IDE DCR',
                'DEALER NAME',
                'R NOTE',
                'TELEMARKETING',
                'ALAMAT',
                'DEALER TYPE',
                'No. Tlp Telemarketing',
                'No. Tlp Rebate',
                'EMAIL',
                'AGREEMENT',
            ], $msiHeaders);

            $this->assertSame('1', (string) $msiRows[1][0]);
            $this->assertSame('007.002', $msiRows[1][1]);
            $this->assertSame('EKI HERDIYAN', $msiRows[1][4]);
            $this->assertSame('ACTIVE', $msiRows[1][6]);
            $this->assertSame('RKA', $msiRows[1][7]);
            $this->assertSame('PROMOTOR', $msiRows[1][8]);
            $this->assertSame('4', (string) $msiRows[1][9]);
            $this->assertSame('JAMBI', $msiRows[1][12]);
            $this->assertSame('JAMBI', $msiRows[1][13]);
            $this->assertSame('ID4023897', $msiRows[1][14]);
            $this->assertSame('PT. ARTHA MULIA ENERGI DCR', $msiRows[1][15]);
            $this->assertSame('+62 819-3617-2924', $msiRows[1][21]);

            // File export MSI bisa langsung diimport ulang tanpa kehilangan kolom
            $this->post('/api/dealers/import', [
                'file' => new UploadedFile($msiPath, 'master_dealer_msi.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                'replace_existing' => '1',
                'type' => 'dealers',
            ], ['Accept' => 'application/json', 'X-Company' => 'msi'])
                ->assertAccepted()
                ->assertJsonPath('status.state', 'done')
                ->assertJsonPath('status.result.imported', 1);

            $this->assertDatabaseHas('dealers', [
                'company_id' => 2,
                'kode_bt' => '007.002',
                'dealer_name' => 'PT ARTHA MULIA ENERGI',
                'gs_name' => 'PT. ARTHA MULIA ENERGI DCR',
                'dealer_status' => 'ACTIVE',
                'dealer_category' => 'RKA',
                'promotor' => 'PROMOTOR',
                'non_promotor' => '4',
                'city' => 'JAMBI',
                'daerah' => 'JAMBI',
                'rebate_phone' => '+62 819-3617-2924',
            ]);

            $this->assertSame('ID Customer', $topHeaders[0]);
            $this->assertNotContains('ASM', $topHeaders);
            $this->assertContains('ID GS', $topHeaders);
            $this->assertContains('Big Area', $topHeaders);
        } finally {
            @unlink($msiPath);
            @unlink($topPath);
        }
    }

    public function test_msi_xlsx_import_loads_only_master_dealer_sheet_and_ignores_extra_sheets(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Sheet1');
        $sheet1->fromArray([
            ['', 'KODE CUST', 'ALIAS NAME', 'SALES', 'ASM', 'REGION', 'STATUS', 'DEALER NAME', 'KOTA', 'AREA', 'IDE DCR', 'DEALER NAME DCR', 'R NOTE', 'TELEMARKETING', 'DEALER TYPE'],
            ['=K2', '007.002', 'ARTHA PHONE', 'AZWAR', 'EKI HERDIYAN', 'JAMBI', 'DEALER AKTIF', 'PT ARTHA MULIA', 'JAMBI', 'JAMBI', 'ID4023897', 'PT. ARTHA MULIA', 'T-JAMBI', 'TRIA', 'PKP'],
        ]);

        $extraSheet = $spreadsheet->createSheet();
        $extraSheet->setTitle('Sheet2');
        $extraSheet->fromArray([
            ['Kolom Lain', 'Data Besar'],
            ['X', 'Y'],
        ]);

        $path = tempnam(sys_get_temp_dir(), 'msi_multisheet').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        try {
            $this->post('/api/dealers/import', [
                'file' => new UploadedFile($path, 'DATA MASTER MSI.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                'replace_existing' => '1',
                'type' => 'dealers',
            ], ['Accept' => 'application/json', 'X-Company' => 'msi'])
                ->assertAccepted()
                ->assertJsonPath('status.state', 'done')
                ->assertJsonPath('status.result.imported', 1)
                ->assertJsonPath('status.result.skipped', []);

            $this->assertDatabaseHas('dealers', [
                'company_id' => 2,
                'kode_bt' => '007.002',
                'id_realme' => 'ID4023897',
                'dealer_name' => 'PT ARTHA MULIA',
                'sales_person' => 'AZWAR',
                'asm' => 'EKI HERDIYAN',
                'region' => 'JAMBI',
                'npwp_type' => 'PKP',
            ]);
        } finally {
            @unlink($path);
        }
    }

    public function test_msi_dealer_auto_fills_empty_telemarketing_from_same_region(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        app(CompanyContext::class)->run($msi->id, function (): void {
            Dealer::create(['area' => 'jabar', 'kode_bt' => '004.001', 'dealer_name' => 'TOKO 1', 'region' => 'BENGKULU', 'telemarketing' => 'DIKY NURFAUZI', 'telemarketing_phone' => '08120000001']);
            Dealer::create(['area' => 'jabar', 'kode_bt' => '004.002', 'dealer_name' => 'TOKO 2', 'region' => 'BENGKULU', 'telemarketing' => 'DIKY NURFAUZI']);
            Dealer::create(['area' => 'jabar', 'kode_bt' => '004.003', 'dealer_name' => 'TOKO 3', 'region' => 'BENGKULU', 'telemarketing' => 'TRIA LESTARI']);
        });

        // Adding a new Bengkulu dealer without telemarketing fills DIKY NURFAUZI (dominant in BENGKULU) automatically
        $this->postJson('/api/dealers', [
            'kode_bt' => '004.004',
            'dealer_name' => 'TOKO BENGKULU BARU',
            'region' => 'BENGKULU',
            'telemarketing' => null,
        ], ['X-Company' => 'msi'])
            ->assertCreated()
            ->assertJsonPath('data.telemarketing', 'DIKY NURFAUZI')
            ->assertJsonPath('data.telemarketing_phone', '08120000001');

        // Existing empty dealers in a new region also get filled once any dealer in that region receives a telemarketing name
        $blankJateng = app(CompanyContext::class)->run($msi->id, fn () => Dealer::create([
            'area' => 'jabar',
            'kode_bt' => '005.001',
            'dealer_name' => 'TOKO JATENG KOSONG',
            'region' => 'JAWA TENGAH',
            'telemarketing' => null,
        ]));

        $this->postJson('/api/dealers', [
            'kode_bt' => '005.002',
            'dealer_name' => 'TOKO JATENG TERISI',
            'region' => 'JAWA TENGAH',
            'telemarketing' => 'TYAS',
            'telemarketing_phone' => '08130000009',
        ], ['X-Company' => 'msi'])->assertCreated();

        $this->assertSame('TYAS', $blankJateng->fresh()->telemarketing);
        $this->assertSame('08130000009', $blankJateng->fresh()->telemarketing_phone);

        // CV TOP Selular stays untouched (does not auto-fill blank telemarketing by region)
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT90001', 'dealer_name' => 'TOKO TOP 1', 'region' => 'BIG BANDUNG', 'telemarketing' => 'SALSABILA']);
        $this->postJson('/api/dealers', [
            'kode_bt' => 'BT90002',
            'dealer_name' => 'TOKO TOP KOSONG',
            'region' => 'BIG BANDUNG',
            'telemarketing' => null,
        ])->assertCreated()
            ->assertJsonPath('data.telemarketing', null);
    }

    public function test_msi_dealers_are_separated_per_brand_while_cv_top_stays_shared(): void
    {
        $msi = Company::query()->firstOrCreate(['slug' => 'msi'], ['name' => 'PT MEDIA SELULAR INDONESIA']);

        // CV TOP shares dealers across brands (Realme & Oppo see the same shared master list)
        Brand::factory()->create(['slug' => 'oppo', 'name' => 'Oppo']);
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT111', 'dealer_name' => 'TOKO SHARED TOP', 'region' => 'BIG BANDUNG']);
        $this->assertDatabaseHas('dealers', ['company_id' => 1, 'kode_bt' => 'BT111', 'brand' => '']);
        $this->getJson('/api/dealers', ['X-Brand' => 'oppo'])
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.dealer_name', 'TOKO SHARED TOP');

        // Existing TECNO dealer in MSI and an ITEL dealer can share the same kode_bt independently
        app(CompanyContext::class)->run($msi->id, function (): void {
            Dealer::create(['brand' => 'tecno', 'area' => 'jabar', 'kode_bt' => '321.068', 'dealer_name' => 'TOKO TECNO SAJA', 'region' => 'RIAU']);
            Dealer::create(['brand' => 'itel', 'area' => 'jabar', 'kode_bt' => '321.068', 'dealer_name' => 'TOKO ITEL LAMA', 'region' => 'JAMBI']);
        });

        // Adding another store with the same kode_bt in VILLAON succeeds, while duplicating inside TECNO fails
        $this->postJson('/api/dealers', [
            'brand' => 'villaon',
            'kode_bt' => '321.068',
            'dealer_name' => 'TOKO VILLAON',
            'region' => 'LAMPUNG',
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertCreated()
            ->assertJsonPath('data.brand', 'villaon');

        $this->postJson('/api/dealers', [
            'brand' => 'tecno',
            'kode_bt' => '321.068',
            'dealer_name' => 'DUPLIKAT TECNO',
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('kode_bt');

        // Full replace import targeting ITEL must not erase TECNO or VILLAON dealers
        $csv = "KODE CUST,DEALER NAME,REGION\n321.068,TOKO ITEL BARU,SUMATERA UTARA\n009.001,TOKO ITEL KEDUA,ACEH\n";
        $path = tempnam(sys_get_temp_dir(), 'msi_itel').'.csv';
        file_put_contents($path, $csv);

        try {
            $this->post('/api/dealers/import', [
                'file' => new UploadedFile($path, 'Master ITEL.csv', 'text/csv', null, true),
                'replace_existing' => '1',
                'type' => 'dealers',
                'brand' => 'itel',
            ], ['Accept' => 'application/json', 'X-Company' => 'msi', 'X-Brand' => 'tecno'])
                ->assertAccepted()
                ->assertJsonPath('status.brand', 'itel')
                ->assertJsonPath('status.result.brand', 'itel')
                ->assertJsonPath('status.result.imported', 2);

            $this->getJson('/api/dealers', ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
                ->assertOk()
                ->assertJsonPath('data.total', 1)
                ->assertJsonPath('data.data.0.dealer_name', 'TOKO TECNO SAJA')
                ->assertJsonPath('regions.0', 'RIAU');

            $this->getJson('/api/dealers', ['X-Company' => 'msi', 'X-Brand' => 'itel'])
                ->assertOk()
                ->assertJsonPath('data.total', 2)
                ->assertJsonMissing(['dealer_name' => 'TOKO ITEL LAMA'])
                ->assertJsonFragment(['dealer_name' => 'TOKO ITEL BARU'])
                ->assertJsonFragment(['dealer_name' => 'TOKO ITEL KEDUA']);

            $this->getJson('/api/dealers/suggestions?query=TOKO', ['X-Company' => 'msi', 'X-Brand' => 'villaon'])
                ->assertOk()
                ->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.dealer_name', 'TOKO VILLAON');
        } finally {
            @unlink($path);
        }
    }

    public function test_msi_email_import_and_reset_scope_to_chosen_brand(): void
    {
        $msi = Company::query()->firstOrCreate(['slug' => 'msi'], ['name' => 'PT MEDIA SELULAR INDONESIA']);

        app(CompanyContext::class)->run($msi->id, function (): void {
            Dealer::create(['brand' => 'tecno', 'area' => 'jabar', 'kode_bt' => '010.001', 'dealer_name' => 'TOKO EMAIL SAMA']);
            Dealer::create(['brand' => 'itel', 'area' => 'jabar', 'kode_bt' => '010.001', 'dealer_name' => 'TOKO EMAIL SAMA']);
        });

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['KODE CUST', 'DEALER NAME', 'EMAIL'],
            ['010.001', 'TOKO EMAIL SAMA', 'tecno@example.com'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'msi_email_brand').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        try {
            $this->post('/api/dealers/import-emails', [
                'file' => new UploadedFile($path, 'Email TECNO.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                'brand' => 'tecno',
            ], ['Accept' => 'application/json', 'X-Company' => 'msi', 'X-Brand' => 'itel'])
                ->assertOk()
                ->assertJsonPath('data.filled', 1);

            $this->assertDatabaseHas('dealers', ['company_id' => $msi->id, 'brand' => 'tecno', 'kode_bt' => '010.001', 'email' => 'tecno@example.com']);
            $this->assertDatabaseHas('dealers', ['company_id' => $msi->id, 'brand' => 'itel', 'kode_bt' => '010.001', 'email' => null]);
        } finally {
            @unlink($path);
        }

        // Brand owning MSI dealers cannot be deleted via Master Brand, and DataReset isolates dealers per brand
        $tecnoBrand = app(CompanyContext::class)->run($msi->id, fn () => Brand::where('slug', 'tecno')->firstOrFail());
        $this->deleteJson("/api/brands/{$tecnoBrand->id}", [], ['X-Company' => 'msi'])->assertStatus(422);

        app(CompanyContext::class)->run($msi->id, function () use ($msi): void {
            $deleted = app(DataResetService::class)->reset(['dealers'], null, 'tecno');
            $this->assertSame(1, $deleted['dealers']);
            $this->assertDatabaseMissing('dealers', ['company_id' => $msi->id, 'brand' => 'tecno', 'kode_bt' => '010.001']);
            $this->assertDatabaseHas('dealers', ['company_id' => $msi->id, 'brand' => 'itel', 'kode_bt' => '010.001']);
        });
    }

    public function test_msi_master_customer_workbook_with_row_six_header_and_extra_sheet_imports_and_backfills_r_note(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        $existingDp = app(CompanyContext::class)->run($msi->id, fn (): DataProgram => DataProgram::create([
            'row_hash' => 'existing_msi_before_import',
            'area' => 'jabar',
            'brand' => 'tecno',
            'kode_bt' => '001.185',
            'id_gs' => 'ID4019675',
            'dealer_name' => 'CV ATHENS CELULLAR',
            'program_name' => 'Key Model',
            'noted' => null,
        ]));

        $spreadsheet = new Spreadsheet;
        $infoSheet = $spreadsheet->getActiveSheet();
        $infoSheet->setTitle('DATA INFORMASI');
        $infoSheet->fromArray([
            ['TELEMARKETING', 'NO TELEMARKETING'],
            ['TRIA LESTARI', '081224290502'],
        ]);

        $masterSheet = $spreadsheet->createSheet();
        $masterSheet->setTitle('MASTER CUSTOMER');
        $masterSheet->fromArray([
            [],
            [],
            [],
            [],
            ['', '', '', '', '', '', '', '', '', '', '', '', '', '', 'CODE PRINCIPAL'],
            ['NO', 'KODE CUST', 'ALIAS NAME', 'SALES', 'ASM', 'REGION', 'STATUS', 'KATEGORI DEALER', 'PROMOTOR', 'NON PROMOTOR', 'NPWP', ' DEALER NAME ', ' KOTA ', 'DAERAH', ' IDE DCR ', ' DEALER NAME  ', ' R NOTE ', ' TELEMARKETING ', 'ALAMAT', 'DEALER TYPE', 'No. Tlp Telemarketing', 'No. Tlp Rebate'],
            [1, '001.185', 'ATHENS CELL', 'ANDRY', 'RENDY', 'SUMSEL', 'DEALER AKTIF', 'SILVER', '0', '1', '0814552002306000', 'CV. ATHENS CELLULAR', 'PALEMBANG', 'SUMSEL', 'ID4019675', 'ATHENS DCR', 'T-PALEMBANG', 'TRIA', 'JL VETERAN NO 12', 'PKP', '081234567890', '089999999'],
        ]);

        $path = tempnam(sys_get_temp_dir(), 'msi_row6_master').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        try {
            $response = $this->post('/api/dealers/import', [
                'file' => new UploadedFile($path, 'MASTER DATA CUST (4).xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                'replace_existing' => '1',
                'brand' => 'tecno',
                'type' => 'dealers',
            ], ['Accept' => 'application/json', 'X-Company' => 'msi', 'X-Brand' => 'tecno'])
                ->assertAccepted();

            $this->assertSame('done', $response->json('status.state'), json_encode($response->json('status')));
            $response->assertJsonPath('status.result.imported', 1)
                ->assertJsonPath('status.result.skipped', []);

            $this->assertDatabaseHas('dealers', [
                'company_id' => $msi->id,
                'brand' => 'tecno',
                'kode_bt' => '001.185',
                'id_realme' => 'ID4019675',
                'dealer_name' => 'CV. ATHENS CELLULAR',
                'gs_name' => 'ATHENS DCR',
                'dealer_status' => 'DEALER AKTIF',
                'dealer_category' => 'SILVER',
                'promotor' => null,
                'non_promotor' => '1',
                'npwp' => '0814552002306000',
                'npwp_type' => 'PKP',
                'city' => 'PALEMBANG',
                'daerah' => 'SUMSEL',
                'reffnote' => 'T-PALEMBANG',
                'address' => 'JL VETERAN NO 12',
                'telemarketing_phone' => '081234567890',
                'rebate_phone' => '089999999',
                'region' => 'SUMATERA SELATAN',
            ]);

            $this->assertSame('T-PALEMBANG', $existingDp->fresh()->noted);

            $this->getJson('/api/dealers?search=T-PALEMBANG', ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
                ->assertOk()
                ->assertJsonPath('data.data.0.kode_bt', '001.185')
                ->assertJsonPath('data.data.0.reffnote', 'T-PALEMBANG');
        } finally {
            @unlink($path);
        }
    }
}
