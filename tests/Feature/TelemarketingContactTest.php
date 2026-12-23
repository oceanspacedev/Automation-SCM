<?php

namespace Tests\Feature;

use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Region;
use App\Models\TelemarketingContact;
use App\Models\User;
use App\Services\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class TelemarketingContactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    private function msi(callable $callback): mixed
    {
        return app(CompanyContext::class)->run(2, $callback(...));
    }

    public function test_saving_master_telemarketing_syncs_msi_dealers_data_programs_and_user(): void
    {
        Dealer::create([
            'area' => 'jabar',
            'kode_bt' => 'BT-TOP-1',
            'dealer_name' => 'TOP DEALER',
            'region' => 'SUMATERA SELATAN',
            'telemarketing' => 'OLD TOP',
            'telemarketing_phone' => '08111111111',
        ]);

        $this->msi(function (): void {
            Region::create(['brand' => 'tecno', 'area' => 'jabar', 'name' => 'SUMATERA SELATAN', 'is_active' => true]);
            Region::create(['brand' => 'tecno', 'area' => 'jabar', 'name' => 'LAMPUNG', 'is_active' => true]);

            Dealer::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'kode_bt' => '028.028',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'region' => 'SUMATERA SELATAN',
                'telemarketing' => 'OLD NAME',
                'telemarketing_phone' => '081224290502',
            ]);
            Dealer::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'kode_bt' => '028.999',
                'dealer_name' => 'LAMPUNG STORE',
                'region' => 'LAMPUNG',
                'telemarketing' => 'LAMPUNG TELE',
                'telemarketing_phone' => '081299998888',
            ]);

            DataProgram::create([
                'row_hash' => 'msi-sumsel-open',
                'brand' => 'tecno',
                'area' => 'jabar',
                'kode_bt' => '028.028',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'region' => 'SUMATERA SELATAN',
                'status_potong_purchase' => 'BISA DI POTONG',
                'telemarketing' => 'OLD NAME',
                'telemarketing_phone' => '081224290502',
            ]);
            DataProgram::create([
                'row_hash' => 'msi-sumsel-done',
                'brand' => 'tecno',
                'area' => 'jabar',
                'kode_bt' => '028.028',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'region' => 'SUMATERA SELATAN',
                'status_potong_purchase' => 'SUDAH POTONG',
                'telemarketing' => 'HISTORICAL NAME',
                'telemarketing_phone' => '081200000000',
            ]);
        });

        $createRes = $this->postJson('/api/telemarketing-masters', [
            'region' => 'sumatera selatan',
            'name' => 'TRIA LESTARI',
            'whatsapp' => '081377778888',
            'is_active' => true,
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])->assertCreated();

        $createRes->assertJsonPath('data.brand', 'tecno')
            ->assertJsonPath('data.region', 'SUMATERA SELATAN')
            ->assertJsonPath('sync.dealers_updated', 1)
            ->assertJsonPath('sync.data_programs_updated', 1)
            ->assertJsonPath('sync.user_action', 'created');

        // CV TOP dealer was not touched
        $this->assertDatabaseHas('dealers', [
            'company_id' => 1,
            'kode_bt' => 'BT-TOP-1',
            'telemarketing' => 'OLD TOP',
            'telemarketing_phone' => '08111111111',
        ]);

        // MSI dealer & unsettled DataProgram synced; settled DataProgram & other region untouched
        $this->assertDatabaseHas('dealers', [
            'company_id' => 2,
            'kode_bt' => '028.028',
            'telemarketing' => 'TRIA LESTARI',
            'telemarketing_phone' => '081377778888',
        ]);
        $this->assertDatabaseHas('dealers', [
            'company_id' => 2,
            'kode_bt' => '028.999',
            'telemarketing' => 'LAMPUNG TELE',
        ]);
        $this->assertDatabaseHas('data_programs', [
            'company_id' => 2,
            'row_hash' => 'msi-sumsel-open',
            'telemarketing' => 'TRIA LESTARI',
            'telemarketing_phone' => '081377778888',
        ]);
        $this->assertDatabaseHas('data_programs', [
            'company_id' => 2,
            'row_hash' => 'msi-sumsel-done',
            'telemarketing' => 'HISTORICAL NAME',
            'telemarketing_phone' => '081200000000',
        ]);

        // Telemarketing user created & visible in Data Program contacts dropdown
        $this->assertDatabaseHas('users', [
            'name' => 'TRIA LESTARI',
            'whatsapp' => '6281377778888',
            'role' => 'telemarketing',
            'is_active' => 1,
        ]);
        $this->getJson('/api/telemarketing-contacts', ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonFragment(['name' => 'TRIA LESTARI', 'whatsapp' => '6281377778888']);

        // Duplicate region within the same MSI brand is rejected
        $this->postJson('/api/telemarketing-masters', [
            'region' => 'SUMATERA SELATAN',
            'name' => 'LAINNYA',
            'whatsapp' => '081300001111',
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])->assertUnprocessable()->assertJsonValidationErrors(['region']);

        // Updating name & phone updates the synced dealer, unsettled DataProgram, and existing User without duplicating
        $contactId = $createRes->json('data.id');
        $this->putJson("/api/telemarketing-masters/{$contactId}", [
            'region' => 'SUMATERA SELATAN',
            'name' => 'TRIA LESTARI BARU',
            'whatsapp' => '081399990000',
            'is_active' => true,
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])->assertOk()->assertJsonPath('sync.user_action', 'updated');

        $this->assertSame(1, User::where('role', 'telemarketing')->count());
        $this->assertDatabaseHas('users', [
            'name' => 'TRIA LESTARI BARU',
            'whatsapp' => '6281399990000',
            'role' => 'telemarketing',
        ]);
        $this->assertDatabaseHas('dealers', [
            'company_id' => 2,
            'kode_bt' => '028.028',
            'telemarketing' => 'TRIA LESTARI BARU',
            'telemarketing_phone' => '081399990000',
        ]);

        // New MSI dealer in SUMATERA SELATAN (same brand) created with blank telemarketing inherits Master Telemarketing
        $this->postJson('/api/dealers', [
            'kode_bt' => '028.777',
            'dealer_name' => 'TOKO BARU SUMSEL',
            'region' => 'SUMATERA SELATAN',
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])->assertCreated();

        $this->assertDatabaseHas('dealers', [
            'company_id' => 2,
            'kode_bt' => '028.777',
            'telemarketing' => 'TRIA LESTARI BARU',
            'telemarketing_phone' => '081399990000',
        ]);
    }

    public function test_can_list_export_toggle_delete_and_enforce_permissions(): void
    {
        $this->msi(fn () => TelemarketingContact::create([
            'brand' => 'itel',
            'region' => 'JAMBI',
            'name' => 'SINTA',
            'whatsapp' => '081211112222',
            'is_active' => true,
        ]));

        $this->getJson('/api/telemarketing-masters', ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.region', 'JAMBI');

        // Company isolation: CV TOP does not see MSI contacts
        $this->getJson('/api/telemarketing-masters', ['X-Company' => 'top'])
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $rows = $this->downloadedSpreadsheetRows(
            $this->get('/api/telemarketing-masters/export?company=msi')->assertOk()
        );
        $this->assertSame([
            ['REGION', 'NAMA TELEMARKETING', 'NO WHATSAPP', 'STATUS'],
            ['JAMBI', 'SINTA', '081211112222', 'Aktif'],
        ], $rows);

        $id = $this->msi(fn () => TelemarketingContact::firstOrFail()->id);

        $this->patchJson("/api/telemarketing-masters/{$id}/toggle-status", [], ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        // Non-admin/non-SCM cannot mutate Master Telemarketing
        $teleUser = User::factory()->create(['role' => 'telemarketing', 'company_slugs' => ['msi']]);
        $this->actingAs($teleUser);
        $this->postJson('/api/telemarketing-masters', [
            'region' => 'RIAU',
            'name' => 'TEST',
            'whatsapp' => '081234567890',
        ], ['X-Company' => 'msi'])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->deleteJson("/api/telemarketing-masters/{$id}", [], ['X-Company' => 'msi'])->assertOk();
        $this->assertDatabaseMissing('telemarketing_contacts', ['id' => $id]);
    }

    public function test_can_import_master_telemarketing_excel_and_sync_dealers_and_users(): void
    {
        $this->msi(function (): void {
            Dealer::create(['area' => 'jabar', 'kode_bt' => '001.001', 'dealer_name' => 'TOKO RIAU', 'region' => 'RIAU']);
            Dealer::create(['area' => 'jabar', 'kode_bt' => '001.002', 'dealer_name' => 'TOKO JAMBI', 'region' => 'JAMBI']);
            Dealer::create(['area' => 'jabar', 'kode_bt' => '001.003', 'dealer_name' => 'TOKO SUMSEL', 'region' => 'SUMATERA SELATAN']);
        });

        $sheet = new Spreadsheet;
        $active = $sheet->getActiveSheet();
        $active->fromArray([
            ['REGION', 'NAMA TELEMARKETING', 'NO WHATSAPP', 'STATUS'],
            ['RIAU', 'DEA LESTARI', '+62 851-1774-2291', 'Aktif'],
            ['JAMBI', 'TRIA LESTARI', '085117763913', 'Aktif'],
            ['SUMATERA SELATAN', 'TRIA LESTARI', '085117763913', 'Aktif'],
        ]);
        $active->getCell('C3')->setValueExplicit('085117763913', DataType::TYPE_STRING);
        $active->getCell('C4')->setValueExplicit('085117763913', DataType::TYPE_STRING);

        $path = tempnam(sys_get_temp_dir(), 'tele_import').'.xlsx';
        try {
            (new Xlsx($sheet))->save($path);
            $file = new UploadedFile($path, 'master_telemarketing_msi.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

            $this->post('/api/telemarketing-masters/import', ['file' => $file], ['Accept' => 'application/json', 'X-Company' => 'msi'])
                ->assertOk()
                ->assertJsonPath('data.created', 3)
                ->assertJsonPath('data.dealers_updated', 3)
                ->assertJsonPath('data.users_created', 2);
        } finally {
            @unlink($path);
        }

        $this->assertDatabaseHas('dealers', ['company_id' => 2, 'kode_bt' => '001.001', 'telemarketing' => 'DEA LESTARI', 'telemarketing_phone' => '+62 851-1774-2291']);
        $this->assertDatabaseHas('dealers', ['company_id' => 2, 'kode_bt' => '001.002', 'telemarketing' => 'TRIA LESTARI', 'telemarketing_phone' => '085117763913']);
        $this->assertDatabaseHas('dealers', ['company_id' => 2, 'kode_bt' => '001.003', 'telemarketing' => 'TRIA LESTARI', 'telemarketing_phone' => '085117763913']);
        $this->assertSame(2, User::where('role', 'telemarketing')->count());
        $this->assertDatabaseHas('users', ['name' => 'DEA LESTARI', 'whatsapp' => '6285117742291']);
        $this->assertDatabaseHas('users', ['name' => 'TRIA LESTARI', 'whatsapp' => '6285117763913']);
    }

    public function test_msi_master_telemarketing_is_isolated_per_brand(): void
    {
        $this->msi(function (): void {
            Dealer::create(['brand' => 'tecno', 'area' => 'jabar', 'kode_bt' => 'T-001', 'dealer_name' => 'TECNO STORE', 'region' => 'LAMPUNG', 'telemarketing' => 'OLD TECNO', 'telemarketing_phone' => '081100000001']);
            Dealer::create(['brand' => 'motopad', 'area' => 'jabar', 'kode_bt' => 'M-001', 'dealer_name' => 'MOTOPAD STORE', 'region' => 'LAMPUNG', 'telemarketing' => 'OLD MOTOPAD', 'telemarketing_phone' => '081100000002']);

            DataProgram::create(['brand' => 'tecno', 'area' => 'jabar', 'row_hash' => 'tm-iso-tecno', 'dealer_name' => 'TECNO STORE', 'region' => 'LAMPUNG', 'status_potong_purchase' => 'BISA DI POTONG', 'telemarketing' => 'OLD TECNO', 'telemarketing_phone' => '081100000001']);
            DataProgram::create(['brand' => 'motopad', 'area' => 'jabar', 'row_hash' => 'tm-iso-motopad', 'dealer_name' => 'MOTOPAD STORE', 'region' => 'LAMPUNG', 'status_potong_purchase' => 'BISA DI POTONG', 'telemarketing' => 'OLD MOTOPAD', 'telemarketing_phone' => '081100000002']);
        });

        // Region LAMPUNG bisa punya telemarketing berbeda untuk tecno dan motopad
        $this->postJson('/api/telemarketing-masters', [
            'region' => 'LAMPUNG',
            'name' => 'TM TECNO',
            'whatsapp' => '081300001111',
            'is_active' => true,
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertCreated()
            ->assertJsonPath('data.brand', 'tecno')
            ->assertJsonPath('sync.dealers_updated', 1)
            ->assertJsonPath('sync.data_programs_updated', 1);

        // Sync tecno tidak menyentuh dealer / data_program motopad
        $this->assertDatabaseHas('dealers', ['company_id' => 2, 'kode_bt' => 'T-001', 'telemarketing' => 'TM TECNO', 'telemarketing_phone' => '081300001111']);
        $this->assertDatabaseHas('dealers', ['company_id' => 2, 'kode_bt' => 'M-001', 'telemarketing' => 'OLD MOTOPAD', 'telemarketing_phone' => '081100000002']);
        $this->assertDatabaseHas('data_programs', ['company_id' => 2, 'row_hash' => 'tm-iso-tecno', 'telemarketing' => 'TM TECNO']);
        $this->assertDatabaseHas('data_programs', ['company_id' => 2, 'row_hash' => 'tm-iso-motopad', 'telemarketing' => 'OLD MOTOPAD']);

        $this->postJson('/api/telemarketing-masters', [
            'region' => 'LAMPUNG',
            'name' => 'TM MOTOPAD',
            'whatsapp' => '081300002222',
            'is_active' => true,
        ], ['X-Company' => 'msi', 'X-Brand' => 'motopad'])
            ->assertCreated()
            ->assertJsonPath('data.brand', 'motopad')
            ->assertJsonPath('sync.dealers_updated', 1)
            ->assertJsonPath('sync.data_programs_updated', 1);

        $this->assertDatabaseHas('dealers', ['company_id' => 2, 'kode_bt' => 'M-001', 'telemarketing' => 'TM MOTOPAD', 'telemarketing_phone' => '081300002222']);
        $this->assertDatabaseHas('dealers', ['company_id' => 2, 'kode_bt' => 'T-001', 'telemarketing' => 'TM TECNO', 'telemarketing_phone' => '081300001111']);

        // List & export terisolasi per brand
        $this->getJson('/api/telemarketing-masters', ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'TM TECNO');

        $this->getJson('/api/telemarketing-masters', ['X-Company' => 'msi', 'X-Brand' => 'motopad'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'TM MOTOPAD');

        $motopadRows = $this->downloadedSpreadsheetRows(
            $this->get('/api/telemarketing-masters/export?company=msi&brand=motopad')->assertOk()
        );
        $this->assertSame([
            ['REGION', 'NAMA TELEMARKETING', 'NO WHATSAPP', 'STATUS'],
            ['LAMPUNG', 'TM MOTOPAD', '081300002222', 'Aktif'],
        ], $motopadRows);

        // TelemarketingContact::forRegion & Dealer::defaultTelemarketingForRegion mengikuti brand
        $this->msi(function (): void {
            $this->assertSame('TM TECNO', TelemarketingContact::forRegion('LAMPUNG', 'tecno')?->name);
            $this->assertSame('TM MOTOPAD', TelemarketingContact::forRegion('LAMPUNG', 'motopad')?->name);
            $this->assertSame('TM TECNO', Dealer::defaultTelemarketingForRegion('LAMPUNG', 'tecno')['telemarketing'] ?? null);
            $this->assertSame('TM MOTOPAD', Dealer::defaultTelemarketingForRegion('LAMPUNG', 'motopad')['telemarketing'] ?? null);
        });
    }
}
