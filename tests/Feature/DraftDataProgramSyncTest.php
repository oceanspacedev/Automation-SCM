<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\MasterProgram;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\DataProgramSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DraftDataProgramSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // API selain login, form publik & webhook butuh login
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    public function test_draft_program_code_is_resolved_from_master_program_and_sent_to_data_program(): void
    {
        Http::fake();

        MasterProgram::create([
            'code' => 'PROGRAM 345',
            'name' => 'PROGRAM DSA SEPTEMBER 2026',
            'period' => 'Periode 1-30 September 2026',
        ]);

        $draftId = $this->postJson('/api/drafts', [
            'cn_number' => 'CN-DP-001',
            'dealer_name' => 'SUMBER JAYA CELL',
            'support_amount' => 1000000,
            'program_name' => 'PROGRAM DSA SEPTEMBER 2026',
            'invoice_type' => 'DSA',
        ])->assertCreated()->assertJsonPath('data.program_code', 'PROGRAM 345')->json('data.id');

        $this->postJson("/api/invoices/generate/{$draftId}")->assertOk();

        $this->assertDatabaseHas('data_programs', [
            'draft_id' => $draftId,
            'program' => 'PROGRAM 345',
            'program_name' => 'PROGRAM DSA SEPTEMBER 2026',
        ]);
    }

    public function test_sales_and_telemarketing_from_master_dealer_are_filled_in_data_program(): void
    {
        Http::fake();

        MasterProgram::create(['code' => 'PROGRAM 351', 'name' => 'PROGRAM DSA AGUSTUS 2026 SALES TEST']);
        Dealer::create([
            'area' => 'jabar',
            'kode_bt' => 'BT04051',
            'dealer_name' => 'CV MAJU BERSAMA',
            'sales_person' => 'ANDI',
            'telemarketing' => 'SITI',
            'telemarketing_phone' => '081234567890',
        ]);

        $draftId = $this->postJson('/api/drafts', [
            'cn_number' => 'CN-DP-002',
            'dealer_name' => 'CV MAJU BERSAMA',
            'kode_bt' => 'BT04051',
            'support_amount' => 1000000,
            'program_name' => 'PROGRAM DSA AGUSTUS 2026 SALES TEST',
            'invoice_type' => 'DSA',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/invoices/generate/{$draftId}")->assertOk();

        $this->assertDatabaseHas('data_programs', [
            'draft_id' => $draftId,
            'program' => 'PROGRAM 351',
            'sales_person' => 'ANDI',
            'telemarketing' => 'SITI',
            'telemarketing_phone' => '081234567890',
        ]);
    }

    public function test_existing_draft_without_program_code_gets_code_from_master_program_on_sync(): void
    {
        Http::fake();

        MasterProgram::create([
            'code' => 'PROGRAM 342',
            'name' => 'PROGRAM DSA AGUSTUS 2026 TEST',
            'period' => 'Periode 1-31 Agustus 2026',
        ]);

        $draft = Draft::create([
            'cn_number' => 'CN-DP-003',
            'dealer_name' => 'GLOBAL CELL KUDUS',
            'support_amount' => 1000000,
            'program_name' => 'PROGRAM DSA AGUSTUS 2026 TEST',
            'invoice_type' => 'REGULAR',
            'status' => 'invoiced',
        ]);

        $this->postJson("/api/drafts/{$draft->id}/push-to-data-program")->assertOk();

        $this->assertDatabaseHas('data_programs', [
            'draft_id' => $draft->id,
            'program' => 'PROGRAM 342',
            'periode' => 'Periode 1-31 Agustus 2026',
        ]);
        $this->assertEquals('PROGRAM 342', $draft->fresh()->program_code);
    }

    public function test_draft_is_synced_to_data_program_only_after_invoice_is_generated(): void
    {
        Http::fake();

        $payload = [
            'dealer_name' => 'PT ABADI ELEKTRONIK',
            'dealer_code' => 'DLR0099',
            'customer_name' => 'CUST001',
            'region' => 'JABODETABEK',
            'kode_bt' => 'BT8899',
            'support_amount' => 10000000,
            'program_name' => 'PROGRAM CASHBACK MARET',
            'program_period' => 'Maret 2026',
            'cn_number' => 'CN-2026-001',
            'invoice_date' => '2026-03-15',
            'invoice_type' => 'NPS FL',
            'pph_type' => 'BADAN',
            'npwp_type' => 'BADAN',
            'npwp' => '01.234.567.8-901.000',
            'npwp_name' => 'PT ABADI ELEKTRONIK',
            'ref_note' => 'Catatan khusus draft',
        ];

        $response = $this->postJson('/api/drafts', $payload);

        $response->assertStatus(201);
        $draftId = $response->json('data.id');
        $this->assertNotNull($draftId);
        $this->assertDatabaseMissing('data_programs', ['draft_id' => $draftId]);

        $this->postJson("/api/invoices/generate/{$draftId}")
            ->assertOk()
            ->assertJsonPath('success', true);

        // Verify DataProgram record created
        $dp = DataProgram::where('draft_id', $draftId)->first();
        $this->assertNotNull($dp);
        $this->assertEquals('draft_'.$draftId, $dp->row_hash);
        $this->assertEquals('PT ABADI ELEKTRONIK', $dp->dealer_name);
        $this->assertNull($dp->program); // Tidak ada di Master Program, jadi kode program dikosongkan (bukan tipe invoice)
        $this->assertEquals('BT8899', $dp->kode_bt);
        $this->assertEquals('PROGRAM CASHBACK MARET', $dp->program_name);
        $this->assertEquals('Maret 2026', $dp->periode);
        $this->assertEquals('JABODETABEK', $dp->region);
        $this->assertEquals('JABODETABEK', $dp->big_region);
        $this->assertEquals('DLR0099', $dp->id_gs);
        $this->assertNull($dp->kode_supplier); // kode_supplier tidak diisi dari draft karena sudah ada dealer_name
        $this->assertEquals('BADAN', $dp->wajib_pajak);
        $this->assertEquals('BADAN', $dp->trf_pph);
        $this->assertEquals(10000000, $dp->incentive);
        // Tanggal draft masuk menjadi Tgl Share CN; Tgl Input menunggu import No PO/SJ
        $this->assertEquals('2026-03-15', $dp->tgl_share_cn);
        $this->assertNull($dp->tgl_input);
        $this->assertEquals('Catatan khusus draft', $dp->noted);
        $this->assertContains($dp->keterangan, ['LEBIH DARI 30 HARI', 'KURANG DARI 30 HARI']);
        $this->assertNull($dp->cn); // CN di Data Program berasal dari matching Form Program
        $this->assertEquals('BELUM MATCH TEST', $dp->cek_dokumen);
        $this->assertEquals('BELUM BISA POTONG', $dp->status_potong_purchase);
        $this->assertEquals('BELUM POTONG', $dp->status_potong_ar);

        // Columns not in draft remain null
        $this->assertNull($dp->no_po);
        $this->assertNull($dp->sales_person);
        $this->assertNull($dp->no_sj);
        $this->assertNull($dp->agrement);

        // Relation on Draft works
        $draft = Draft::find($draftId);
        $this->assertNotNull($draft->dataProgram);
        $this->assertEquals($dp->id, $draft->dataProgram->id);
    }

    public function test_single_draft_can_be_pushed_to_data_program(): void
    {
        Http::fake();

        $draft = Draft::create([
            'cn_number' => 'CN-DP-004',
            'no' => '1',
            'dealer_name' => 'SUMBER JAYA CELL',
            'dealer_code' => 'DLR055',
            'region' => 'JAWA TENGAH',
            'kode_bt' => 'BT7766',
            'program_name' => 'PROGRAM TARGET Q1',
            'program_period' => 'Jan-Mar 2026',
            'support_amount' => 5000000,
            'dpp' => 4504505,
            'dpp_lain' => 4129129,
            'ppn' => 495495,
            'pph' => 90090,
            'netpay' => 4909910,
            'status' => 'invoiced',
        ]);

        $response = $this->postJson("/api/drafts/{$draft->id}/push-to-data-program");

        $response->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('data_programs', [
            'draft_id' => $draft->id,
            'dealer_name' => 'SUMBER JAYA CELL',
            'kode_bt' => 'BT7766',
            'program_name' => 'PROGRAM TARGET Q1',
        ]);
    }

    public function test_batch_drafts_can_be_pushed_to_data_program(): void
    {
        Http::fake();

        $d1 = Draft::create([
            'cn_number' => 'CN-DP-005',
            'dealer_name' => 'DEALER A',
            'dealer_code' => 'D01',
            'support_amount' => 1000000,
            'program_name' => 'PROGRAM A',
            'status' => 'invoiced',
        ]);
        $d2 = Draft::create([
            'cn_number' => 'CN-DP-006',
            'dealer_name' => 'DEALER B',
            'dealer_code' => 'D02',
            'support_amount' => 2000000,
            'program_name' => 'PROGRAM B',
            'status' => 'invoiced',
        ]);

        $response = $this->postJson('/api/drafts/push-batch-to-data-program', [
            'ids' => [$d1->id, $d2->id],
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('count', 2);

        $this->assertDatabaseHas('data_programs', ['draft_id' => $d1->id, 'dealer_name' => 'DEALER A']);
        $this->assertDatabaseHas('data_programs', ['draft_id' => $d2->id, 'dealer_name' => 'DEALER B']);
    }

    public function test_push_to_data_program_is_idempotent_and_updates_existing_record(): void
    {
        Http::fake();

        $draft = Draft::create([
            'cn_number' => 'CN-DP-007',
            'dealer_name' => 'TOKO MAKMUR',
            'dealer_code' => 'DLR099',
            'support_amount' => 3000000,
            'program_name' => 'PROGRAM AWAL',
            'status' => 'invoiced',
        ]);

        // Push first time
        $this->postJson("/api/drafts/{$draft->id}/push-to-data-program")->assertStatus(200);
        $this->assertEquals(1, DataProgram::where('draft_id', $draft->id)->count());

        // Update draft details
        $draft->update([
            'program_name' => 'PROGRAM REVISI',
            'support_amount' => 3500000,
        ]);

        // Push second time
        $this->postJson("/api/drafts/{$draft->id}/push-to-data-program")->assertStatus(200);

        // Assert record updated without creating duplicates
        $this->assertEquals(1, DataProgram::where('draft_id', $draft->id)->count());
        $freshDp = DataProgram::where('draft_id', $draft->id)->first();
        $this->assertEquals('PROGRAM REVISI', $freshDp->program_name);
        $this->assertEquals(3500000, $freshDp->incentive);
    }

    public function test_pushing_a_draft_again_keeps_its_tgl_share_cn_and_tgl_input(): void
    {
        Http::fake();
        $this->travelTo('2026-11-11 10:00:00');

        $draft = Draft::create([
            'cn_number' => 'CN-DP-010',
            'dealer_name' => 'TOKO MAKMUR',
            'dealer_code' => 'DLR099',
            'support_amount' => 3000000,
            'program_name' => 'PROGRAM AWAL',
            'invoice_date' => '01/10/2026',
            'status' => 'invoiced',
        ]);

        $this->postJson("/api/drafts/{$draft->id}/push-to-data-program")->assertOk();
        $dp = DataProgram::where('draft_id', $draft->id)->first();
        // Tanggal draft "01/10/2026" (hari dulu) = 1 Oktober: 41 hari
        $this->assertSame(['01/10/2026', null, '41', 'LEBIH DARI 30 HARI'], [$dp->tgl_share_cn, $dp->tgl_input, $dp->lama_pending, $dp->keterangan]);

        // Tgl Share CN diubah manual & Tgl Input dari import No PO/SJ: dikirim ulang, keduanya tetap
        $dp->update(['tgl_share_cn' => '2026-10-20', 'tgl_input' => '2026-11-05']);
        $this->postJson("/api/drafts/{$draft->id}/push-to-data-program")->assertOk();

        $dp->refresh();
        $this->assertSame(['2026-10-20', '2026-11-05', '22'], [$dp->tgl_share_cn, $dp->tgl_input, $dp->lama_pending]);
    }

    public function test_batch_invoice_generation_auto_syncs_drafts_to_data_program(): void
    {
        Http::fake();

        $d1 = Draft::create([
            'cn_number' => 'CN-DP-008',
            'dealer_name' => 'DEALER A',
            'dealer_code' => 'D01',
            'support_amount' => 1000000,
            'program_name' => 'PROGRAM A',
            'invoice_type' => 'NPS FL',
            'status' => 'ready',
        ]);
        $d2 = Draft::create([
            'cn_number' => 'CN-DP-009',
            'dealer_name' => 'DEALER B',
            'dealer_code' => 'D02',
            'support_amount' => 2000000,
            'program_name' => 'PROGRAM B',
            'invoice_type' => 'NPS FL',
            'status' => 'ready',
        ]);

        $this->postJson('/api/invoices/generate-all', ['ids' => [$d1->id, $d2->id]])
            ->assertOk()
            ->assertJsonPath('generated_count', 2);

        $this->assertDatabaseHas('data_programs', ['draft_id' => $d1->id, 'dealer_name' => 'DEALER A']);
        $this->assertDatabaseHas('data_programs', ['draft_id' => $d2->id, 'dealer_name' => 'DEALER B']);
    }

    public function test_draft_without_invoice_cannot_be_pushed_to_data_program(): void
    {
        Http::fake();

        $draft = Draft::create([
            'cn_number' => 'CN-DP-010',
            'dealer_name' => 'TOKO BELUM INVOICE',
            'dealer_code' => 'DLR100',
            'support_amount' => 1000000,
            'program_name' => 'PROGRAM X',
            'status' => 'ready',
        ]);

        $this->postJson("/api/drafts/{$draft->id}/push-to-data-program")->assertStatus(422);
        $this->postJson('/api/drafts/push-batch-to-data-program', ['ids' => [$draft->id]])->assertStatus(422);

        $this->assertDatabaseMissing('data_programs', ['draft_id' => $draft->id]);
    }

    public function test_deleting_invoice_deletes_associated_data_program_and_resets_draft_status(): void
    {
        Http::fake();

        $draft = Draft::create([
            'cn_number' => 'CN-DEL-001',
            'dealer_name' => 'DEALER TO DELETE',
            'dealer_code' => 'DLR-DEL-1',
            'support_amount' => 1500000,
            'program_name' => 'PROGRAM DEL',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);

        $res = $this->postJson("/api/invoices/generate/{$draft->id}")->assertOk();
        $invoiceId = $res->json('invoice.id');

        $this->assertDatabaseHas('invoices', ['id' => $invoiceId]);
        $this->assertDatabaseHas('data_programs', ['draft_id' => $draft->id]);
        $this->assertSame('invoiced', $draft->fresh()->status);

        $this->deleteJson("/api/invoices/{$invoiceId}")->assertOk();

        $this->assertDatabaseMissing('invoices', ['id' => $invoiceId]);
        $this->assertDatabaseMissing('data_programs', ['draft_id' => $draft->id]);
        $this->assertSame('ready', $draft->fresh()->status);
    }

    public function test_batch_delete_invoices_deletes_all_associated_data_programs_and_resets_draft_statuses(): void
    {
        Http::fake();

        $d1 = Draft::create([
            'cn_number' => 'CN-DEL-002',
            'dealer_name' => 'DEALER DEL 2',
            'dealer_code' => 'DLR-DEL-2',
            'support_amount' => 1000000,
            'program_name' => 'PROGRAM DEL 2',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);
        $d2 = Draft::create([
            'cn_number' => 'CN-DEL-003',
            'dealer_name' => 'DEALER DEL 3',
            'dealer_code' => 'DLR-DEL-3',
            'support_amount' => 2000000,
            'program_name' => 'PROGRAM DEL 3',
            'invoice_type' => 'NPS FL',
            'status' => 'ready',
        ]);

        $inv1Id = $this->postJson("/api/invoices/generate/{$d1->id}")->assertOk()->json('invoice.id');
        $inv2Id = $this->postJson("/api/invoices/generate/{$d2->id}")->assertOk()->json('invoice.id');

        $this->assertDatabaseHas('data_programs', ['draft_id' => $d1->id]);
        $this->assertDatabaseHas('data_programs', ['draft_id' => $d2->id]);

        $response = $this->postJson('/api/invoices/delete-batch', [
            'ids' => [$inv1Id, $inv2Id],
        ]);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'deleted_count' => 2,
        ]);

        $this->assertDatabaseMissing('invoices', ['id' => $inv1Id]);
        $this->assertDatabaseMissing('invoices', ['id' => $inv2Id]);
        $this->assertDatabaseMissing('data_programs', ['draft_id' => $d1->id]);
        $this->assertDatabaseMissing('data_programs', ['draft_id' => $d2->id]);
        $this->assertSame('ready', $d1->fresh()->status);
        $this->assertSame('ready', $d2->fresh()->status);
    }

    public function test_msi_data_program_returns_marketing_service_fee_remark_without_affecting_cv_top(): void
    {
        Http::fake();

        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        app(CompanyContext::class)->run($msi->id, function (): void {
            Customer::create([
                'code' => 'PT MSI',
                'name' => 'PT MEDIA SELULAR INDONESIA',
                'address' => 'Jalan Tuparev Cirebon',
                'npwp' => '0317377463426600',
                'is_active' => true,
            ]);

            $draft = Draft::create([
                'cn_number' => '2611000272',
                'kode_bt' => '004.046',
                'dealer_code' => 'ID409841',
                'dealer_name' => 'BSC PONSEL',
                'support_amount' => 120000,
                'item_name' => 'MARKETING SERVICE FEE Key Model SO Nov 2025 BSC PONSEL',
                'program_name' => 'PROGRAM Key Model SO Nov 2025',
                'invoice_type' => 'REGULAR',
                'invoice_date' => '2026-01-01',
                'status' => 'ready',
            ]);

            $this->postJson("/api/invoices/generate/{$draft->id}", ['bill_to' => 'PT MSI'], ['X-Company' => 'msi'])
                ->assertOk();
        });

        $this->getJson('/api/data-program', ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('items.0.msi_remark', 'MARKETING SERVICE FEE Key Model SO Nov 2025 BSC PONSEL')
            ->assertJsonPath('items.0.msi_tanggal_program', '1/1/2026')
            ->assertJsonPath('items.0.msi_remark_ii', 'PROGRAM Key Model SO Nov 2025');

        // CV TOP SELULAR keeps aging text in keterangan
        $topDraft = Draft::create([
            'cn_number' => 'CN-TOP-REMARK-1',
            'dealer_name' => 'TOKO TOP',
            'dealer_code' => 'DLR-TOP',
            'support_amount' => 1000000,
            'program_name' => 'PROGRAM TOP',
            'invoice_type' => 'DSA',
            'invoice_date' => now()->toDateString(),
            'status' => 'ready',
        ]);

        $this->postJson("/api/invoices/generate/{$topDraft->id}")->assertOk();
        $this->getJson('/api/data-program')
            ->assertOk()
            ->assertJsonPath('items.0.keterangan', 'KURANG DARI 30 HARI');
    }

    public function test_msi_draft_can_be_edited_from_pkp_to_bonus_and_syncs_invoiced_records(): void
    {
        Http::fake();
        Storage::fake('public');

        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        $draft = app(CompanyContext::class)->run($msi->id, function (): Draft {
            Customer::create([
                'code' => 'PT MSI',
                'name' => 'PT MEDIA SELULAR INDONESIA',
                'address' => 'Jalan Tuparev Cirebon',
                'npwp' => '0317377463426600',
                'is_active' => true,
            ]);

            return Draft::create([
                'cn_number' => '2611000888',
                'kode_bt' => '004.888',
                'dealer_code' => 'ID409888',
                'dealer_name' => 'TOKO DRAFT PKP',
                'program_name' => 'PROGRAM OKTOBER',
                'support_amount' => 1110000,
                'npwp_type' => 'PKP',
                'pph_type' => 'BADAN',
                'dpp' => 1000000,
                'dpp_lain' => 916667,
                'ppn' => 110000,
                'pph' => 20000,
                'netpay' => 1090000,
                'invoice_type' => 'REGULAR',
                'invoice_date' => '2026-10-08',
                'status' => 'ready',
            ]);
        });

        // 1. Ubah PKP -> BONUS langsung pada draft (sebelum generate invoice)
        $this->putJson("/api/drafts/{$draft->id}", [
            'npwp_type' => 'BONUS',
            'support_amount' => 1000000,
            'recalculate' => true,
        ], ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('draft.npwp_type', 'BONUS')
            ->assertJsonPath('draft.pph_type', 'BONUS')
            ->assertJsonPath('comparison.is_matched', true);

        $draft->refresh();
        $this->assertSame('ready', $draft->status);
        $this->assertEquals(1000000.0, (float) $draft->dpp);
        $this->assertEquals(0.0, (float) $draft->dpp_lain);
        $this->assertEquals(0.0, (float) $draft->ppn);
        $this->assertEquals(150000.0, (float) $draft->pph);
        $this->assertEquals(850000.0, (float) $draft->netpay);

        // 2. Generate invoice dari draft tersebut, lalu edit lagi nominalnya via Edit Draft -> Invoice & Data Program ikut terbarui
        $this->postJson("/api/invoices/generate/{$draft->id}", ['bill_to' => 'PT MSI'], ['X-Company' => 'msi'])
            ->assertOk();

        $this->putJson("/api/drafts/{$draft->id}", [
            'npwp_type' => 'PKP',
            'support_amount' => 1110000,
            'recalculate' => true,
        ], ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('draft.npwp_type', 'PKP')
            ->assertJsonPath('draft.pph_type', 'BADAN');

        $draft->refresh();
        $invoice = $draft->invoice()->withoutGlobalScope('company')->firstOrFail();
        $this->assertSame('PKP', $invoice->npwp_type);
        $this->assertSame('BADAN', $invoice->pph_type);
        $this->assertEquals(1000000.0, (float) $invoice->dpp);
        $this->assertEquals(20000.0, (float) $invoice->pph);
        Storage::disk('public')->assertExists($invoice->pdf_path);

        $dp = DataProgram::withoutGlobalScopes(['area', 'brand', 'company'])->where('draft_id', $draft->id)->firstOrFail();
        $this->assertSame('PKP', $dp->wajib_pajak);
        $this->assertSame('BADAN', $dp->trf_pph);
        $this->assertEquals(20000.0, (float) $dp->nilai_pph);
    }

    public function test_editing_draft_rejects_duplicate_cn_number_and_allows_cv_top(): void
    {
        // CV TOP SELULAR juga dapat menggunakan endpoint edit draft (ganti Jenis NPWP dll.)
        $topDraft = Draft::create([
            'cn_number' => 'CN-DRAFT-TOP-1',
            'dealer_name' => 'DEALER TOP',
            'support_amount' => 500000,
            'program_name' => 'PROGRAM A',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);
        $this->putJson("/api/drafts/{$topDraft->id}", ['npwp_type' => 'BONUS', 'pph_type' => 'BONUS'])
            ->assertOk()
            ->assertJsonPath('draft.npwp_type', 'BONUS')
            ->assertJsonPath('draft.status', 'ready');

        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        $secondId = app(CompanyContext::class)->run($msi->id, function (): int {
            Draft::create([
                'cn_number' => 'CN-DRAFT-1',
                'dealer_name' => 'DEALER 1',
                'support_amount' => 500000,
                'program_name' => 'PROGRAM A',
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);
            $second = Draft::create([
                'cn_number' => 'CN-DRAFT-2',
                'dealer_name' => 'DEALER 2',
                'support_amount' => 500000,
                'program_name' => 'PROGRAM A',
                'invoice_type' => 'REGULAR',
                'status' => 'ready',
            ]);

            return $second->id;
        });

        $this->putJson("/api/drafts/{$secondId}", [
            'cn_number' => 'CN-DRAFT-1',
        ], ['X-Company' => 'msi'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cn_number']);
    }

    public function test_msi_invoice_sync_copies_cn_to_no_po_sj_and_no_ref_to_no_transaksi_without_affecting_cv_top(): void
    {
        Http::fake();
        Storage::fake('public');

        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        [$nonPkpDraft, $bonusDraft] = app(CompanyContext::class)->run($msi->id, function (): array {
            Customer::create([
                'code' => 'PT MSI',
                'name' => 'PT MEDIA SELULAR INDONESIA',
                'address' => 'Jalan Tuparev Cirebon',
                'npwp' => '0317377463426600',
                'is_active' => true,
            ]);

            $nonPkp = Draft::create([
                'cn_number' => '2612000060',
                'no_ref' => '2612000090',
                'kode_bt' => '317.284',
                'dealer_code' => 'ID409901',
                'dealer_name' => 'GOLDEN CELL',
                'program_name' => 'Key Model Sell Through Program - October 2026',
                'support_amount' => 120000,
                'npwp_type' => 'NON PKP',
                'pph_type' => 'PRIBADI',
                'invoice_type' => 'REGULAR',
                'invoice_date' => '2026-12-14',
                'status' => 'ready',
            ]);

            $bonus = Draft::create([
                'cn_number' => '2612000418',
                'no_ref' => null,
                'kode_bt' => '004.046',
                'dealer_code' => 'ID409841',
                'dealer_name' => 'BSC PONSEL',
                'program_name' => 'Key Model Sell Through Program - October 2026',
                'support_amount' => 100000,
                'npwp_type' => 'BONUS',
                'pph_type' => 'BONUS',
                'invoice_type' => 'REGULAR',
                'invoice_date' => '2026-12-14',
                'status' => 'ready',
            ]);

            return [$nonPkp, $bonus];
        });

        $this->postJson("/api/invoices/generate/{$nonPkpDraft->id}", ['bill_to' => 'PT MSI'], ['X-Company' => 'msi'])
            ->assertOk()
            ->assertJsonPath('invoice.no_ref', '2612000090');

        $this->postJson("/api/invoices/generate/{$bonusDraft->id}", ['bill_to' => 'PT MSI'], ['X-Company' => 'msi'])
            ->assertOk();

        $nonPkpDp = DataProgram::withoutGlobalScopes()->where('draft_id', $nonPkpDraft->id)->firstOrFail();
        $bonusDp = DataProgram::withoutGlobalScopes()->where('draft_id', $bonusDraft->id)->firstOrFail();

        $this->assertSame('2612000060', $nonPkpDp->no_po_sj);
        $this->assertSame('2612000090', $nonPkpDp->no_transaksi);
        $this->assertNull($nonPkpDp->noted);

        $this->assertSame('2612000418', $bonusDp->no_po_sj);
        $this->assertNull($bonusDp->no_transaksi);

        // Mengedit No. CN & No. ref di Draft memperbarui PO/SJ & No. Transaksi selama belum diubah manual di Data Program
        $this->putJson("/api/drafts/{$nonPkpDraft->id}", [
            'cn_number' => '2612000061',
            'no_ref' => '2612000091',
        ], ['X-Company' => 'msi'])->assertOk();

        $nonPkpDp->refresh();
        $this->assertSame('2612000061', $nonPkpDp->no_po_sj);
        $this->assertSame('2612000091', $nonPkpDp->no_transaksi);
        $this->assertSame('2612000091', $nonPkpDraft->invoice()->withoutGlobalScope('company')->firstOrFail()->no_ref);

        // Jika PO/SJ atau No Transaksi sudah diubah manual di Data Program, push ulang draft tidak menimpanya
        $nonPkpDp->update(['no_po_sj' => 'PO-MANUAL-1', 'no_transaksi' => 'TRX-MANUAL-1']);
        $this->postJson("/api/drafts/{$nonPkpDraft->id}/push-to-data-program", [], ['X-Company' => 'msi'])->assertOk();

        $nonPkpDp->refresh();
        $this->assertSame('PO-MANUAL-1', $nonPkpDp->no_po_sj);
        $this->assertSame('TRX-MANUAL-1', $nonPkpDp->no_transaksi);

        // CV TOP SELULAR tidak ikut terisi otomatis dari CN
        $topDraft = Draft::create([
            'cn_number' => 'CN-TOP-PO-TEST',
            'dealer_name' => 'TOKO TOP',
            'support_amount' => 500000,
            'program_name' => 'PROGRAM TOP',
            'invoice_type' => 'DSA',
            'status' => 'ready',
        ]);
        $this->postJson("/api/invoices/generate/{$topDraft->id}")->assertOk();
        $topDp = DataProgram::where('draft_id', $topDraft->id)->firstOrFail();
        $this->assertNull($topDp->no_po_sj);
        $this->assertNull($topDp->no_transaksi);
    }

    public function test_batch_generate_all_preloads_master_program_dealer_and_msi_references(): void
    {
        Http::fake();
        Storage::fake('public');

        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        app(CompanyContext::class)->run($msi->id, function (): void {
            Customer::create([
                'code' => 'PT MSI',
                'name' => 'PT MEDIA SELULAR INDONESIA',
                'address' => 'Jalan Tuparev Cirebon',
                'npwp' => '0317377463426600',
                'is_active' => true,
            ]);

            MasterProgram::create([
                'brand' => 'tecno',
                'code' => 'PROGRAM 901',
                'name' => 'Key Model Sell Through Program',
                'period' => 'Oktober 2026',
            ]);

            Dealer::create([
                'area' => 'jabar',
                'brand' => 'tecno',
                'kode_bt' => '320.092',
                'id_realme' => 'ID427497',
                'dealer_name' => '3G CELL',
                'sales_person' => 'WANDITO',
                'telemarketing' => 'LINSI TRI OSI BILKIS',
                'telemarketing_phone' => '081224290502',
            ]);

            Draft::create([
                'area' => 'jabar',
                'brand' => 'tecno',
                'cn_number' => '2612000301',
                'no_ref' => '2612000401',
                'kode_bt' => '320.092',
                'dealer_code' => 'ID427497',
                'dealer_name' => '3G CELL',
                'program_name' => 'Key Model Sell Through Program',
                'support_amount' => 120000,
                'npwp_type' => 'NON PKP',
                'pph_type' => 'PRIBADI',
                'invoice_type' => 'REGULAR',
                'invoice_date' => '2026-12-14',
                'status' => 'ready',
            ]);

            Draft::create([
                'area' => 'jabar',
                'brand' => 'tecno',
                'cn_number' => '2612000302',
                'no_ref' => null,
                'kode_bt' => '320.092',
                'dealer_code' => 'ID427497',
                'dealer_name' => '3G CELL',
                'program_name' => 'Key Model Sell Through Program',
                'support_amount' => 100000,
                'npwp_type' => 'BONUS',
                'pph_type' => 'BONUS',
                'invoice_type' => 'REGULAR',
                'invoice_date' => '2026-12-14',
                'status' => 'ready',
            ]);
        });

        $this->postJson('/api/invoices/generate-all', ['bill_to' => 'PT MSI'], ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonPath('generated_count', 2)
            ->assertJsonPath('failed_count', 0);

        $dps = DataProgram::withoutGlobalScopes()->where('company_id', $msi->id)->orderBy('id')->get();
        $this->assertCount(2, $dps);
        $this->assertSame('PROGRAM 901', $dps[0]->program);
        $this->assertSame('LINSI TRI OSI BILKIS', $dps[0]->telemarketing);
        $this->assertSame('2612000301', $dps[0]->no_po_sj);
        $this->assertSame('2612000401', $dps[0]->no_transaksi);
        $this->assertSame('2612000302', $dps[1]->no_po_sj);
        $this->assertNull($dps[1]->no_transaksi);
    }

    public function test_msi_r_note_syncs_from_master_dealer_and_preserves_cv_top_and_manual_edits(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        app(CompanyContext::class)->run($msi->id, function (): void {
            Dealer::create([
                'area' => 'jabar',
                'brand' => 'tecno',
                'kode_bt' => '001.185',
                'id_realme' => 'ID4019675',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'reffnote' => 'T-PALEMBANG',
                'sales_person' => 'ANDRY',
                'telemarketing' => 'TRIA LESTARI',
                'telemarketing_phone' => '081224290502',
            ]);

            MasterProgram::create([
                'brand' => 'tecno',
                'code' => 'PROGRAM 902',
                'name' => 'August 2026 Key Model',
                'period' => 'Agustus 2026',
            ]);

            $draft = Draft::create([
                'area' => 'jabar',
                'brand' => 'tecno',
                'cn_number' => '2612000501',
                'no_ref' => null,
                'kode_bt' => '001.185',
                'dealer_code' => 'ID4019675',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'program_name' => 'August 2026 Key Model',
                'support_amount' => 150000,
                'npwp_type' => 'PKP',
                'pph_type' => 'BADAN',
                'invoice_type' => 'REGULAR',
                'invoice_date' => '2026-12-15',
                'ref_note' => null,
                'status' => 'ready',
            ]);

            $result = app(DataProgramSyncService::class)->syncDraftToDataProgram($draft, false);
            $dp = $result['data_program']->fresh();

            $this->assertSame('T-PALEMBANG', $dp->noted);

            $this->putJson("/api/drafts/{$draft->id}", [
                'cn_number' => '2612000501',
                'no_ref' => '2612000601',
                'dealer_code' => 'ID4019675',
                'kode_bt' => '001.185',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'program_name' => 'August 2026 Key Model',
                'support_amount' => 150000,
                'npwp_type' => 'PKP',
                'pph_type' => 'BADAN',
                'invoice_type' => 'REGULAR',
            ], ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'])
                ->assertOk();

            $this->assertSame('T-PALEMBANG', $dp->fresh()->noted);
            $this->assertSame('2612000601', $dp->fresh()->no_transaksi);

            // Manual R-NOTE edit in Data Program is not overwritten on re-sync
            $dp->update(['noted' => 'MANUAL-NOTE']);
            app(DataProgramSyncService::class)->syncDraftToDataProgram($draft->fresh(), false);
            $this->assertSame('MANUAL-NOTE', $dp->fresh()->noted);

            // Legacy/existing empty MSI row gets R-NOTE in listing response via enrichMsiRows
            $legacyEmptyDp = DataProgram::create([
                'row_hash' => 'existing_msi_rnote_empty',
                'area' => 'jabar',
                'brand' => 'tecno',
                'kode_bt' => '001.185',
                'id_gs' => 'ID4019675',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'program_name' => 'July 2026 Key Model',
                'noted' => null,
            ]);

            $response = $this->getJson('/api/data-program', ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'])
                ->assertOk();

            $itemsById = collect($response->json('items'))->keyBy('id');
            $this->assertSame('T-PALEMBANG', $itemsById->get($legacyEmptyDp->id)['noted'] ?? null);
        });

        // CV TOP keeps noted driven solely by draft.ref_note (unaffected by dealer.reffnote)
        app(CompanyContext::class)->run(1, function (): void {
            Dealer::create([
                'area' => 'jabar',
                'brand' => 'realme',
                'kode_bt' => 'BT999999',
                'dealer_name' => 'CV TOP STORE',
                'reffnote' => 'DP BANDUNG',
            ]);

            $cvTopDraft = Draft::create([
                'area' => 'jabar',
                'brand' => 'realme',
                'cn_number' => 'CN-CVTOP-1',
                'kode_bt' => 'BT999999',
                'dealer_code' => 'ID9999',
                'dealer_name' => 'CV TOP STORE',
                'program_name' => 'CV Top Program',
                'support_amount' => 100000,
                'npwp_type' => 'PKP',
                'pph_type' => 'BADAN',
                'invoice_type' => 'REGULAR',
                'invoice_date' => '2026-12-15',
                'ref_note' => null,
                'status' => 'ready',
            ]);

            $cvTopResult = app(DataProgramSyncService::class)->syncDraftToDataProgram($cvTopDraft, false);
            $this->assertNull($cvTopResult['data_program']->noted);
        });
    }
}
