<?php

namespace Tests\Feature;

use App\Area;
use App\Models\ArContact;
use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\ProgramApprovalLog;
use App\Models\ProgramSubmission;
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
}
