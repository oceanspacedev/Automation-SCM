<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DataProgram;
use App\Models\ProgramApprovalLog;
use App\Models\TeamContact;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TeamContactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    public function test_tax_and_scm_team_members_can_be_added_edited_switched_off_and_deleted(): void
    {
        $id = $this->postJson('/api/team-contacts', ['team' => 'tax', 'name' => ' Rina ', 'whatsapp' => '081300000001'])
            ->assertCreated()
            ->assertJsonPath('message', 'Tim Pajak berhasil ditambahkan.')
            ->assertJsonPath('data.name', 'Rina')
            ->json('data.id');
        $this->postJson('/api/team-contacts', ['team' => 'scm', 'name' => 'Budi', 'whatsapp' => 'bukan nomor'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['whatsapp']);
        $this->postJson('/api/team-contacts', ['team' => 'keuangan', 'name' => 'Budi', 'whatsapp' => '081300000002'])
            ->assertJsonValidationErrors(['team']);

        $this->putJson("/api/team-contacts/{$id}", ['team' => 'ap', 'name' => 'Widiya', 'whatsapp' => '081223430503'])->assertOk();
        $this->assertDatabaseHas('team_contacts', ['id' => $id, 'team' => 'ap', 'name' => 'Widiya', 'whatsapp' => '081223430503', 'is_active' => true]);

        $this->patchJson("/api/team-contacts/{$id}/toggle-status")->assertOk()->assertJsonPath('data.is_active', false);

        // One list for every area
        $this->getJson('/api/team-contacts', ['X-Area' => 'jateng'])->assertOk()->assertJsonCount(1, 'data');

        $this->postJson('/api/team-contacts', ['team' => 'manager_scm', 'name' => 'Pak Hendra', 'whatsapp' => '081355551234'])
            ->assertCreated()
            ->assertJsonPath('message', 'Manager SCM berhasil ditambahkan.');

        $this->deleteJson("/api/team-contacts/{$id}")->assertOk();
        $this->assertDatabaseCount('team_contacts', 1);
    }

    public function test_the_tax_check_whatsapp_goes_to_every_active_member_of_the_tax_team(): void
    {
        config(['services.wag.token' => 'fake_token']);
        Http::fake(fn (Request $request) => $request['recipient']['value'] === '6281300000002'
            ? Http::response(['message' => 'Nomor tidak terdaftar'], 422)
            : Http::response(['data' => ['id' => 'msg_1']], 201));

        TeamContact::factory()->create(['name' => 'Rina', 'whatsapp' => '081300000001']);
        TeamContact::factory()->create(['name' => 'Andi', 'whatsapp' => '081300000002']);
        TeamContact::factory()->inactive()->create(['name' => 'Dodi', 'whatsapp' => '081300000003']);
        TeamContact::factory()->scm()->create(['name' => 'Sari', 'whatsapp' => '081300000004']);
        $row = DataProgram::create(['area' => 'jateng', 'row_hash' => 'dp_team', 'dealer_name' => 'CV SINAR', 'kode_bt' => 'BT01234']);

        $result = app(WhatsAppService::class)->sendDataProgramTaxCheckNotification($row);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('Rina (6281300000001)', $result['message']);
        $this->assertStringContainsString('Gagal ke Andi (6281300000002)', $result['message']);
        Http::assertSent(fn (Request $request) => $request['recipient']['value'] === '6281300000001' && str_contains($request['message']['text'], 'Halo Rina'));
        Http::assertSent(fn (Request $request) => $request['recipient']['value'] === '6281300000002' && str_contains($request['message']['text'], 'Halo Andi'));
        // Inactive members and the SCM team get nothing
        Http::assertNotSent(fn (Request $request) => in_array($request['recipient']['value'], ['6281300000003', '6281300000004'], true));
    }

    public function test_a_team_without_active_members_reports_that_its_number_is_missing(): void
    {
        config(['services.wag.token' => 'fake_token']);
        Http::fake();
        TeamContact::factory()->scm()->inactive()->create();
        $row = DataProgram::create(['area' => 'jabar', 'row_hash' => 'dp_team_2', 'dealer_name' => 'CV SINAR']);

        $result = app(WhatsAppService::class)->sendDataProgramScmNotification($row);

        $this->assertSame(['success' => false, 'message' => 'Nomor WhatsApp Tim SCM belum diisi di Master Tim Pajak, SCM & AP.', 'provider_id' => null], $result);
        Http::assertNothingSent();
    }

    public function test_msi_scm_team_contacts_can_be_scoped_by_brand_and_route_notifications_and_approval_history(): void
    {
        config(['services.wag.token' => 'fake_token']);

        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        $this->postJson('/api/team-contacts', [
            'team' => TeamContact::SCM,
            'brands' => ['Tecno', 'ITEL', 'villaon'],
            'name' => 'Ade Sumarna',
            'whatsapp' => '+6281936172924',
        ], ['X-Company' => 'msi'])
            ->assertCreated()
            ->assertJsonPath('data.brands', ['tecno', 'itel', 'villaon']);

        $this->postJson('/api/team-contacts', [
            'team' => TeamContact::SCM,
            'brands' => ['motopad', 'motorola'],
            'name' => 'Muhamad Taopik',
            'whatsapp' => '+6283873293784',
        ], ['X-Company' => 'msi'])
            ->assertCreated()
            ->assertJsonPath('data.brands', ['motopad', 'motorola']);

        // Empty array normalizes to null ("Semua Brand")
        $this->postJson('/api/team-contacts', [
            'team' => TeamContact::TAX,
            'brands' => [],
            'name' => 'Mirna Rosdiana',
            'whatsapp' => '+6285795425649',
        ], ['X-Company' => 'msi'])
            ->assertCreated()
            ->assertJsonPath('data.brands', null);

        $wa = app(WhatsAppService::class);

        app(CompanyContext::class)->run($msi->id, function () use ($wa): void {
            foreach (['tecno', 'itel', 'villaon'] as $brand) {
                Http::fake(['*/api/v1/messages' => Http::response(['data' => ['id' => "msg-{$brand}"]], 201)]);

                $row = DataProgram::create([
                    'area' => 'jabar',
                    'brand' => $brand,
                    'row_hash' => "dp_msi_{$brand}",
                    'dealer_name' => 'DEALER '.strtoupper($brand),
                    'kode_bt' => 'BT-'.strtoupper($brand),
                    'tf_status' => 'POTONG',
                    'status_potong_purchase' => 'BISA DI POTONG',
                    'status_potong_ar' => 'DISETUJUI',
                    'net_pay' => 150000,
                ]);

                $cutResult = $wa->sendDataProgramCutInfoToScm($row);
                $this->assertTrue($cutResult['success']);
                $this->assertStringContainsString('Ade Sumarna (6281936172924)', $cutResult['message']);
                $this->assertStringNotContainsString('Muhamad Taopik', $cutResult['message']);

                $transferResult = $wa->sendDataProgramTransferRequestToScm($row);
                $this->assertTrue($transferResult['success']);
                $this->assertStringContainsString('Ade Sumarna (6281936172924)', $transferResult['message']);

                Http::assertSent(fn (Request $request) => $request['recipient']['value'] === '6281936172924');
                Http::assertNotSent(fn (Request $request) => $request['recipient']['value'] === '6283873293784');

                $this->assertSame('Ade Sumarna +6281936172924', ProgramApprovalLog::teamRecipient($row, TeamContact::SCM));
                $this->assertSame('Mirna Rosdiana +6285795425649', ProgramApprovalLog::teamRecipient($row, TeamContact::TAX));
            }

            foreach (['motopad', 'motorola'] as $brand) {
                Http::fake(['*/api/v1/messages' => Http::response(['data' => ['id' => "msg-{$brand}"]], 201)]);

                $row = DataProgram::create([
                    'area' => 'jabar',
                    'brand' => $brand,
                    'row_hash' => "dp_msi_{$brand}",
                    'dealer_name' => 'DEALER '.strtoupper($brand),
                    'kode_bt' => 'BT-'.strtoupper($brand),
                    'tf_status' => 'TF',
                    'status_potong_purchase' => 'BISA DI POTONG',
                    'status_potong_ar' => 'DISETUJUI',
                    'net_pay' => 250000,
                ]);

                $cutResult = $wa->sendDataProgramCutInfoToScm($row);
                $this->assertTrue($cutResult['success']);
                $this->assertStringContainsString('Muhamad Taopik (6283873293784)', $cutResult['message']);
                $this->assertStringNotContainsString('Ade Sumarna', $cutResult['message']);

                $transferResult = $wa->sendDataProgramTransferRequestToScm($row);
                $this->assertTrue($transferResult['success']);
                $this->assertStringContainsString('Muhamad Taopik (6283873293784)', $transferResult['message']);

                Http::assertSent(fn (Request $request) => $request['recipient']['value'] === '6283873293784');
                Http::assertNotSent(fn (Request $request) => $request['recipient']['value'] === '6281936172924');

                $this->assertSame('Muhamad Taopik +6283873293784', ProgramApprovalLog::teamRecipient($row, TeamContact::SCM));
                $this->assertSame('Mirna Rosdiana +6285795425649', ProgramApprovalLog::teamRecipient($row, TeamContact::TAX));
            }
        });

        // Approval history shows only the matching brand's SCM contact on each row
        $tecnoSteps = $this->getJson('/api/data-program/approval-history', [
            'X-Company' => 'msi',
            'X-Brand' => 'tecno',
            'X-Area' => 'jabar',
        ])->assertOk()->json('data.0.steps');

        $tecnoScm = collect($tecnoSteps)->firstWhere('key', 'scm_cut');
        $this->assertSame('Ade Sumarna', $tecnoScm['person'] ?? null);

        $motopadSteps = $this->getJson('/api/data-program/approval-history', [
            'X-Company' => 'msi',
            'X-Brand' => 'motopad',
            'X-Area' => 'jabar',
        ])->assertOk()->json('data.0.steps');

        $motopadScm = collect($motopadSteps)->firstWhere('key', 'scm_transfer');
        $this->assertSame('Muhamad Taopik', $motopadScm['person'] ?? null);
    }

    public function test_legacy_cv_top_ignores_brands_and_sends_to_all_active_scm_contacts(): void
    {
        config(['services.wag.token' => 'fake_token']);
        Http::fake(['*/api/v1/messages' => Http::response(['data' => ['id' => 'msg-top']], 201)]);

        $this->postJson('/api/team-contacts', [
            'team' => TeamContact::SCM,
            'brands' => ['tecno'],
            'name' => 'SCM Satu',
            'whatsapp' => '081300000011',
        ])
            ->assertCreated()
            ->assertJsonPath('data.brands', null);

        TeamContact::factory()->scm()->create(['name' => 'SCM Dua', 'whatsapp' => '081300000012']);
        $row = DataProgram::create(['area' => 'jabar', 'brand' => 'motopad', 'row_hash' => 'dp_top_scm', 'dealer_name' => 'CV TOP DEALER']);

        $result = app(WhatsAppService::class)->sendDataProgramCutInfoToScm($row);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request) => $request['recipient']['value'] === '6281300000011');
        Http::assertSent(fn (Request $request) => $request['recipient']['value'] === '6281300000012');
    }

    public function test_migration_backfills_existing_msi_scm_contacts_for_ade_and_taopik(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        $adeId = DB::table('team_contacts')->insertGetId([
            'company_id' => $msi->id,
            'team' => TeamContact::SCM,
            'brands' => null,
            'name' => 'Ade Sumarna',
            'whatsapp' => '+6281936172924',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $taopikId = DB::table('team_contacts')->insertGetId([
            'company_id' => $msi->id,
            'team' => TeamContact::SCM,
            'brands' => null,
            'name' => 'Muhamad Taopik',
            'whatsapp' => '+6283873293784',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cvTopId = DB::table('team_contacts')->insertGetId([
            'company_id' => 1,
            'team' => TeamContact::SCM,
            'brands' => null,
            'name' => 'Ade Sumarna',
            'whatsapp' => '+6281936172924',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2027_01_02_105049_add_brands_to_team_contacts_table.php');
        $migration->up();

        $this->assertSame(['tecno', 'itel', 'villaon'], json_decode((string) DB::table('team_contacts')->where('id', $adeId)->value('brands'), true));
        $this->assertSame(['motopad', 'motorola'], json_decode((string) DB::table('team_contacts')->where('id', $taopikId)->value('brands'), true));
        $this->assertNull(DB::table('team_contacts')->where('id', $cvTopId)->value('brands'));
    }
}
