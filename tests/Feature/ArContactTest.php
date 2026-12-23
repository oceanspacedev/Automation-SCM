<?php

namespace Tests\Feature;

use App\Area;
use App\Models\ArContact;
use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\ProgramApprovalLog;
use App\Models\ProgramSubmission;
use App\Models\Region;
use App\Models\User;
use App\Services\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ArContactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // API selain login, form publik & webhook butuh login
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    public function test_cv_top_master_ar_stays_one_ar_per_area(): void
    {
        $this->postJson('/api/ar-contacts', ['area' => 'jabar', 'name' => 'RINA', 'whatsapp' => '081234567890'])
            ->assertCreated()
            ->assertJsonPath('data.area', 'jabar')
            ->assertJsonPath('data.regions', null);

        // CV TOP tetap satu AR per area (tidak terpengaruh fitur multi-region MSI)
        $this->postJson('/api/ar-contacts', ['area' => 'jabar', 'regions' => ['BIG BANDUNG'], 'name' => 'DEWI', 'whatsapp' => '081111111111'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['area']);

        $this->postJson('/api/ar-contacts', ['area' => 'jateng', 'name' => 'DEWI', 'whatsapp' => 'nomor wa'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['whatsapp']);

        $this->postJson('/api/ar-contacts', ['area' => 'jateng', 'name' => 'DEWI', 'whatsapp' => '081111111111'])
            ->assertCreated();

        // Satu halaman untuk kedua area, apa pun area yang sedang dibuka
        $this->getJson('/api/ar-contacts', ['X-Area' => 'jateng'])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'RINA')
            ->assertJsonPath('data.1.name', 'DEWI')
            ->assertJsonMissingPath('region_options');

        $rows = $this->downloadedSpreadsheetRows($this->get('/api/ar-contacts/export')->assertOk());
        $this->assertSame([
            ['AREA', 'NAMA AR', 'NO WHATSAPP', 'STATUS'],
            ['Jawa Barat', 'RINA', '081234567890', 'Aktif'],
            ['Jawa Tengah', 'DEWI', '081111111111', 'Aktif'],
        ], $rows);
    }

    public function test_msi_national_multiple_ar_staff_with_regions_reject_overlap_and_route_claims(): void
    {
        config(['services.wag.token' => 'fake-token-test', 'services.wag.ar_phone' => '081224290502']);
        Http::fake(['*/api/v1/messages' => Http::response(['data' => ['id' => 'msg-1']], 201)]);

        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        app(CompanyContext::class)->run($msi->id, function (): void {
            Dealer::create(['area' => 'jabar', 'kode_bt' => '001.001', 'dealer_name' => 'TOKO SUMATERA', 'region' => 'LAMPUNG']);
            Dealer::create(['area' => 'jabar', 'kode_bt' => '001.002', 'dealer_name' => 'TOKO JAKARTA', 'region' => 'DKI JAKARTA']);
            Dealer::create(['area' => 'jabar', 'kode_bt' => '001.003', 'dealer_name' => 'TOKO BALI', 'region' => 'BALI']);
        });

        // 3 staff AR Nasional di PT MSI dengan pembagian beberapa region masing-masing
        $this->postJson('/api/ar-contacts', [
            'area' => 'jabar',
            'regions' => ['sumatera selatan', 'LAMPUNG', 'BENGKULU'],
            'name' => 'AR SUMATERA',
            'whatsapp' => '081111111101',
        ], ['X-Company' => 'msi'])
            ->assertCreated()
            ->assertJsonPath('data.regions', ['SUMATERA SELATAN', 'LAMPUNG', 'BENGKULU']);

        $this->postJson('/api/ar-contacts', [
            'area' => 'jabar',
            'regions' => ['DKI JAKARTA', 'JAWA BARAT', 'BANTEN'],
            'name' => 'AR JAWA BARAT',
            'whatsapp' => '081111111102',
        ], ['X-Company' => 'msi'])->assertCreated();

        $this->postJson('/api/ar-contacts', [
            'area' => 'jabar',
            'regions' => ['JAWA TIMUR', 'BALI'],
            'name' => 'AR TIMUR',
            'whatsapp' => '081111111103',
        ], ['X-Company' => 'msi'])->assertCreated();

        // Tidak boleh bentrok region dengan AR MSI lain
        $this->postJson('/api/ar-contacts', [
            'area' => 'jabar',
            'regions' => ['LAMPUNG', 'ACEH'],
            'name' => 'AR BENTROK',
            'whatsapp' => '081111111104',
        ], ['X-Company' => 'msi'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['regions']);

        // List + region_options + search by region + export Excel MSI
        $listRes = $this->getJson('/api/ar-contacts', ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonCount(3, 'data');
        $this->assertContains('LAMPUNG', $listRes->json('region_options.jabar'));
        $this->assertContains('DKI JAKARTA', $listRes->json('region_options.jabar'));
        $this->assertContains('BALI', $listRes->json('region_options.jabar'));

        $this->getJson('/api/ar-contacts?search=LAMPUNG', ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'AR SUMATERA');

        $rows = $this->downloadedSpreadsheetRows($this->get('/api/ar-contacts/export', ['X-Company' => 'msi'])->assertOk());
        $this->assertSame([
            ['AREA', 'REGION', 'NAMA AR', 'NO WHATSAPP', 'STATUS'],
            ['Nasional', 'DKI JAKARTA, JAWA BARAT, BANTEN', 'AR JAWA BARAT', '081111111102', 'Aktif'],
            ['Nasional', 'SUMATERA SELATAN, LAMPUNG, BENGKULU', 'AR SUMATERA', '081111111101', 'Aktif'],
            ['Nasional', 'JAWA TIMUR, BALI', 'AR TIMUR', '081111111103', 'Aktif'],
        ], $rows);

        app(CompanyContext::class)->run($msi->id, function (): void {
            $sumateraDp = DataProgram::create(['area' => 'jabar', 'row_hash' => 'msi_sum_1', 'dealer_name' => 'TOKO SUMATERA', 'region' => 'LAMPUNG']);
            $jakartaDp = DataProgram::create(['area' => 'jabar', 'row_hash' => 'msi_jkt_1', 'dealer_name' => 'TOKO JAKARTA', 'region' => 'DKI JAKARTA']);
            $baliDp = DataProgram::create(['area' => 'jabar', 'row_hash' => 'msi_bli_1', 'dealer_name' => 'TOKO BALI', 'region' => 'BALI']);
            $papuaDp = DataProgram::create(['area' => 'jabar', 'row_hash' => 'msi_pap_1', 'dealer_name' => 'TOKO PAPUA', 'region' => 'PAPUA']);

            $this->assertSame('AR SUMATERA 081111111101', ProgramApprovalLog::arRecipient($sumateraDp));
            $this->assertSame('AR JAWA BARAT 081111111102', ProgramApprovalLog::arRecipient($jakartaDp));
            $this->assertSame('AR TIMUR 081111111103', ProgramApprovalLog::arRecipient($baliDp));
            $this->assertSame('Nomor AR default', ProgramApprovalLog::arRecipient($papuaDp));

            $arForBali = ArContact::forArea(Area::Jabar, 'BALI');
            $this->assertNotNull($arForBali);
            $this->assertSame('AR TIMUR', $arForBali->name);
        });
    }

    public function test_dealer_setuju_is_forwarded_to_the_ar_of_the_area(): void
    {
        config(['services.wag.token' => 'fake-token-test', 'services.wag.ar_phone' => '081224290502']);
        Http::fake(['*/api/v1/messages' => Http::response(['data' => ['id' => 'msg-1']], 201)]);

        ArContact::factory()->create(['name' => 'RINA', 'whatsapp' => '081234567890']);
        ArContact::factory()->forArea(Area::Jateng)->inactive()->create(['name' => 'DEWI', 'whatsapp' => '081111111111']);

        // Region apa pun di Jawa Barat ke AR Jawa Barat
        $dp = DataProgram::create(['area' => 'jabar', 'row_hash' => 'row_5', 'dealer_name' => 'NEWCO CELL', 'region' => 'BIG KARAWANG', 'big_region' => 'BIG CIREBON']);
        $this->post(URL::temporarySignedRoute('data-programs.confirm', now()->addDays(7), ['id' => $dp->id, 'role' => 'telemarketing']), ['action' => 'setuju'])
            ->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/messages')
            && $request['recipient']['value'] === '6281234567890'
            && str_contains($request['message']['text'], 'Halo RINA'));

        // AR Jawa Tengah nonaktif: pengajuan Jawa Tengah ke nomor AR default
        $submission = ProgramSubmission::create(['area' => 'jateng', 'region' => 'SOLO', 'dealer_name' => 'ABADI CELL', 'row_hash' => 'hash_ar_default']);
        $this->post(URL::temporarySignedRoute('program-submissions.confirm', now()->addDays(7), ['id' => $submission->id, 'role' => 'telemarketing']), ['action' => 'setuju'])
            ->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/messages')
            && $request['recipient']['value'] === '6281224290502'
            && str_contains($request['message']['text'], 'Halo Tim AR'));
    }

    public function test_cv_top_motopad_nasional_master_region_and_ar_routing_for_kiki_serin_dina(): void
    {
        config(['services.wag.token' => 'fake-token-test', 'services.wag.ar_phone' => '081224290502']);
        Http::fake(['*/api/v1/messages' => Http::response(['data' => ['id' => 'msg-1']], 201)]);

        // 1. Master Region Nasional CV TOP sudah ter-seed 8 region Nasional (Dina) & terpisah dari Jawa Barat/Jateng
        $nasionalRes = $this->getJson('/api/regions', ['X-Area' => 'nasional'])->assertOk();
        $nasionalNames = collect($nasionalRes->json('data'))->pluck('name')->all();
        foreach (Region::CV_TOP_MOTOPAD_DEFAULT_REGIONS as $regionName) {
            $this->assertContains($regionName, $nasionalNames);
        }
        $this->assertNotContains('JAWA BARAT', $nasionalNames);
        $this->assertNotContains('JAWA TENGAH', $nasionalNames);

        // Tambah region baru ke Master Region Nasional tidak mencemari Jawa Barat (Realme)
        $createdRegion = $this->postJson('/api/regions', ['name' => 'KALIMANTAN BARAT'], ['X-Area' => 'nasional'])
            ->assertCreated()
            ->assertJsonPath('data.area', 'nasional')
            ->assertJsonPath('data.name', 'KALIMANTAN BARAT');

        $jabarNames = collect($this->getJson('/api/regions', ['X-Area' => 'jabar'])->assertOk()->json('data'))->pluck('name')->all();
        $this->assertNotContains('KALIMANTAN BARAT', $jabarNames);
        $this->assertNotContains('JABODETABEK', $jabarNames);

        // Toggle & hapus region Nasional berjalan normal
        $this->patchJson('/api/regions/'.$createdRegion->json('data.id').'/toggle-status', [], ['X-Area' => 'nasional'])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
        $this->deleteJson('/api/regions/'.$createdRegion->json('data.id'), [], ['X-Area' => 'nasional'])
            ->assertOk();

        // Form options Motopad CV TOP hanya mengambil region Nasional (bukan Jawa Barat / Jawa Tengah milik Realme)
        $motopadFormRegions = $this->getJson('/api/program-submissions/form-options', ['X-Company' => 'top', 'X-Brand' => 'motopad', 'X-Area' => 'jabar'])
            ->assertOk()
            ->json('regions');
        $this->assertContains('JABODETABEK', $motopadFormRegions);
        $this->assertContains('SULAWESI SELATAN', $motopadFormRegions);
        $this->assertNotContains('JAWA BARAT', $motopadFormRegions);
        $this->assertNotContains('JAWA TENGAH', $motopadFormRegions);
        $this->assertNotContains('BIG BANDUNG', $motopadFormRegions);

        // 2. Master AR CV TOP mendukung 3 area: Jawa Barat (KIKI - Realme), Jawa Tengah (SERIN - Realme), Nasional (DINA - Motopad)
        $this->postJson('/api/ar-contacts', ['area' => 'jabar', 'name' => 'KIKI', 'whatsapp' => '081100000001'])->assertCreated();
        $this->postJson('/api/ar-contacts', ['area' => 'jateng', 'name' => 'SERIN', 'whatsapp' => '081100000002'])->assertCreated();
        $this->postJson('/api/ar-contacts', ['area' => 'nasional', 'name' => 'DINA', 'whatsapp' => '081100000003'])
            ->assertCreated()
            ->assertJsonPath('data.area', 'nasional');

        // Nasional tetap 1 AR di CV TOP (duplikat ditolak)
        $this->postJson('/api/ar-contacts', ['area' => 'nasional', 'name' => 'DUPLIKAT', 'whatsapp' => '081100000099'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['area']);

        // Search "nasional" & Export Excel menampilkan label Nasional
        $this->getJson('/api/ar-contacts?search=nasional')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'DINA');

        $rows = $this->downloadedSpreadsheetRows($this->get('/api/ar-contacts/export')->assertOk());
        $this->assertSame([
            ['AREA', 'NAMA AR', 'NO WHATSAPP', 'STATUS'],
            ['Jawa Barat', 'KIKI', '081100000001', 'Aktif'],
            ['Jawa Tengah', 'SERIN', '081100000002', 'Aktif'],
            ['Nasional', 'DINA', '081100000003', 'Aktif'],
        ], $rows);

        // 3. Routing WA & Riwayat Approval Motopad CV TOP seluruhnya ke AR Nasional (DINA)
        foreach (Region::CV_TOP_MOTOPAD_DEFAULT_REGIONS as $region) {
            $dp = DataProgram::create([
                'area' => 'jabar',
                'brand' => 'motopad',
                'row_hash' => 'motopad_ar_'.md5($region),
                'dealer_name' => 'TOKO '.$region,
                'region' => $region,
                'status_potong_purchase' => 'BISA DI POTONG',
            ]);

            $this->assertSame('DINA 081100000003', ProgramApprovalLog::arRecipient($dp), "Region {$region}");
        }

        // Verifikasi Riwayat Approval Motopad CV TOP menampilkan DINA di setiap baris
        $approvalItems = collect(
            $this->getJson('/api/data-program/approval-history?per_page=50', ['X-Company' => 'top', 'X-Brand' => 'motopad', 'X-Area' => 'jabar'])
                ->assertOk()
                ->json('data')
        )->keyBy('region');

        foreach (Region::CV_TOP_MOTOPAD_DEFAULT_REGIONS as $region) {
            $this->assertSame('DINA', $approvalItems->get($region)['ar'] ?? null, "Riwayat Approval AR untuk {$region}");
        }

        // Verifikasi pengiriman WA konfirmasi setuju Motopad (SULAWESI SELATAN) ke DINA
        $sulselDp = DataProgram::withoutGlobalScopes(['area', 'brand'])->where('region', 'SULAWESI SELATAN')->firstOrFail();
        $this->post(URL::temporarySignedRoute('data-programs.confirm', now()->addDays(7), ['id' => $sulselDp->id, 'role' => 'telemarketing']), ['action' => 'setuju'])
            ->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/messages')
            && $request['recipient']['value'] === '6281100000003'
            && str_contains($request['message']['text'], 'Halo DINA'));

        // Realme CV TOP tetap ikut area (Jawa Barat -> KIKI, Jawa Tengah -> SERIN)
        $realmeJabar = DataProgram::create([
            'area' => 'jabar',
            'brand' => 'realme',
            'row_hash' => 'realme_jabar_keep',
            'dealer_name' => 'TOKO REALME BANDUNG',
            'region' => 'BIG BANDUNG',
        ]);
        $realmeJateng = DataProgram::create([
            'area' => 'jateng',
            'brand' => 'realme',
            'row_hash' => 'realme_jateng_keep',
            'dealer_name' => 'TOKO REALME SEMARANG',
            'region' => 'BIG SEMARANG',
        ]);
        $this->assertSame('KIKI 081100000001', ProgramApprovalLog::arRecipient($realmeJabar));
        $this->assertSame('SERIN 081100000002', ProgramApprovalLog::arRecipient($realmeJateng));
    }

    public function test_msi_master_ar_is_isolated_per_brand(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        $this->postJson('/api/ar-contacts', [
            'area' => 'jabar',
            'regions' => ['LAMPUNG'],
            'name' => 'AR TECNO',
            'whatsapp' => '081100001111',
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertCreated()
            ->assertJsonPath('data.brand', 'tecno');

        // Region yang sama boleh punya AR berbeda di brand berbeda (motopad)
        $this->postJson('/api/ar-contacts', [
            'area' => 'jabar',
            'regions' => ['LAMPUNG'],
            'name' => 'AR MOTOPAD',
            'whatsapp' => '081100002222',
        ], ['X-Company' => 'msi', 'X-Brand' => 'motopad'])
            ->assertCreated()
            ->assertJsonPath('data.brand', 'motopad');

        // Duplikat region dalam brand yang sama tetap ditolak
        $this->postJson('/api/ar-contacts', [
            'area' => 'jabar',
            'regions' => ['LAMPUNG'],
            'name' => 'AR TECNO BENTROK',
            'whatsapp' => '081100003333',
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['regions']);

        // List & export terisolasi per brand
        $this->getJson('/api/ar-contacts', ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'AR TECNO');

        $this->getJson('/api/ar-contacts', ['X-Company' => 'msi', 'X-Brand' => 'motopad'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'AR MOTOPAD');

        $tecnoRows = $this->downloadedSpreadsheetRows(
            $this->get('/api/ar-contacts/export?company=msi&brand=tecno')->assertOk()
        );
        $this->assertSame([
            ['AREA', 'REGION', 'NAMA AR', 'NO WHATSAPP', 'STATUS'],
            ['Nasional', 'LAMPUNG', 'AR TECNO', '081100001111', 'Aktif'],
        ], $tecnoRows);

        // Routing klaim & riwayat approval mengikuti brand masing-masing baris
        app(CompanyContext::class)->run($msi->id, function (): void {
            $tecnoDp = DataProgram::create([
                'area' => 'jabar',
                'brand' => 'tecno',
                'row_hash' => 'msi_brand_ar_tecno',
                'dealer_name' => 'TOKO TECNO LAMPUNG',
                'region' => 'LAMPUNG',
            ]);
            $motopadDp = DataProgram::create([
                'area' => 'jabar',
                'brand' => 'motopad',
                'row_hash' => 'msi_brand_ar_motopad',
                'dealer_name' => 'TOKO MOTOPAD LAMPUNG',
                'region' => 'LAMPUNG',
            ]);

            $this->assertSame('AR TECNO 081100001111', ProgramApprovalLog::arRecipient($tecnoDp));
            $this->assertSame('AR MOTOPAD 081100002222', ProgramApprovalLog::arRecipient($motopadDp));
        });
    }
}
