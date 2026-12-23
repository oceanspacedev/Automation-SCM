<?php

namespace Tests\Feature;

use App\Models\ArContact;
use App\Models\DataProgram;
use App\Models\TeamContact;
use App\Models\User;
use App\Services\BrandContext;
use App\Services\CompanyContext;
use App\Services\DataProgramSyncService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProgramApprovalHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['X-Area' => 'jabar', 'X-Brand' => 'realme'];

    /**
     * Whether the fake WhatsApp gateway rejects messages to AR.
     */
    private bool $whatsAppToArFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['role' => 'admin', 'email' => 'admin@contoh.test']));
        // KTP / NPWP & bukti transfer disimpan di disk public palsu, tidak pernah ke S3 sungguhan
        Storage::fake('public');
        config([
            'services.wag.token' => 'fake_token',
            'services.wag.url' => 'https://waghub.mekayastudio.com',
            'services.auto_match.send_whatsapp' => true,
            'filesystems.disks.s3.key' => null,
        ]);

        // WA ke AR bisa dibuat gagal; Google Spreadsheet dan lainnya selalu berhasil
        Http::fake(fn (Request $request) => $this->whatsAppToArFails && str_starts_with((string) ($request['client_reference'] ?? ''), 'DP-CLAIM-AR')
            ? Http::response(['message' => 'Nomor tidak terdaftar'], 422)
            : Http::response(['success' => true, 'data' => ['id' => 'msg_1']], 200));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function dataProgram(array $attributes = [], string $rowHash = 'dp_approval'): DataProgram
    {
        return DataProgram::create($attributes + [
            'area' => 'jabar',
            'brand' => 'realme',
            'row_hash' => $rowHash,
            'dealer_name' => 'CV SINAR MAKMUR',
            'kode_bt' => 'BT07777',
            'program_name' => 'PROGRAM DSA JULI 2026',
            'region' => 'BIG BANDUNG',
            'telemarketing' => 'SALSABILA',
            'telemarketing_phone' => '081200000001',
            'net_pay' => 750000,
            'cek_dokumen' => 'LENGKAP',
            'status_potong_purchase' => 'BISA DI POTONG',
            'status_potong_ar' => 'BELUM POTONG',
        ]);
    }

    /**
     * Click the WhatsApp confirmation link of a row as telemarketing or AR.
     *
     * @param  array<string, string>  $data
     */
    private function confirm(DataProgram $row, string $role, array $data): TestResponse
    {
        app(BrandContext::class)->set(null);

        $params = [
            'id' => $row->id,
            'role' => $role,
            'company' => (int) $row->company_id !== 1 ? 'msi' : 'top',
        ];

        return $this->post(URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), $params), $data + ['role' => $role]);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function history(array $query = []): TestResponse
    {
        return $this->getJson('/api/data-program/approval-history?'.http_build_query($query), self::HEADERS)->assertOk();
    }

    public function test_each_step_from_the_whatsapp_to_tax_until_ap_is_recorded(): void
    {
        config(['services.google_sheets.enabled' => true]);
        Cache::put(DataProgramSyncService::CACHE_KEY_SPREADSHEET_URL, 'https://script.google.com/macros/s/test_token/exec');
        ArContact::factory()->create(['area' => 'jabar', 'name' => 'SITI AMINAH', 'whatsapp' => '081300000002']);
        $this->postJson('/api/team-contacts', ['team' => 'tax', 'name' => 'TIM PAJAK JABAR', 'whatsapp' => '081300000009'], self::HEADERS)->assertCreated();
        $this->postJson('/api/team-contacts', ['team' => 'scm', 'name' => 'TIM SCM JABAR', 'whatsapp' => '081300000008'], self::HEADERS)->assertCreated();
        $this->postJson('/api/team-contacts', ['team' => 'manager_scm', 'name' => 'MANAGER SCM JABAR', 'whatsapp' => '081300000007'], self::HEADERS)->assertCreated();
        $this->postJson('/api/team-contacts', ['team' => 'ap', 'name' => 'Widiya', 'whatsapp' => '081223430503'], self::HEADERS)->assertCreated();
        $row = $this->dataProgram(['nilai_pph' => 15000]);

        // 1. Kirim WA ke Tim Pajak terlebih dahulu sebelum ditawarkan ke Telemarketing/dealer
        $this->postJson("/api/data-program/{$row->id}/send-wa-tax", [], self::HEADERS)->assertOk();
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281300000009'
            && str_contains($request['message']['text'], 'CEK PAJAK KLAIM BISA DIPOTONG')
            && str_contains($request['message']['text'], "/dp/confirm/{$row->id}?")
            && str_contains($request['message']['text'], 'role=pajak'));
        $this->history()
            ->assertJsonPath('data.0.stage', 'waiting_tax')
            ->assertJsonPath('data.0.stage_label', 'Menunggu Tim Pajak')
            ->assertJsonPath('data.0.steps.*.key', ['ready', 'tax', 'tax_check', 'telemarketing', 'approval', 'ar', 'cut', 'scm_cut', 'scm_manager_cut', 'telemarketing_cut', 'ap'])
            ->assertJsonPath('data.0.steps.*.state', ['done', 'done', 'current', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting'])
            ->assertJsonPath('data.0.steps.*.person', ['Dokumen lengkap', 'TIM PAJAK JABAR', 'TIM PAJAK JABAR', 'SALSABILA', 'SALSABILA', 'SITI AMINAH', 'SITI AMINAH', 'TIM SCM JABAR', 'MANAGER SCM JABAR', 'SALSABILA', 'Widiya']);

        // Hanya link Tim Pajak yang bisa mengisi cek pajak
        $this->confirm($row, 'ar', ['action' => 'cek_pajak', 'cek_pajak_tarif' => '1'])->assertForbidden();
        $this->get(URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), ['id' => $row->id, 'role' => 'pajak']))
            ->assertOk()
            ->assertSee('Cek pajak klaim program (PPN & PPh)');

        // 2. Tim Pajak menyimpan cek pajak; penawaran otomatis terkirim ke WA Telemarketing
        $this->confirm($row, 'pajak', ['action' => 'cek_pajak', 'cek_pajak_tarif' => '16.500', 'selisih' => '-1.500', 'note_pph' => 'Kurang potong'])
            ->assertOk()
            ->assertSee('Cek pajak tersimpan')
            ->assertSee('WhatsApp penawaran terkirim ke Telemarketing');
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281200000001'
            && str_contains($request['message']['text'], 'role=telemarketing'));

        $row->refresh();
        $this->assertSame('16.500', $row->cek_pajak_tarif);
        $this->assertSame(-1500.0, $row->selisih);
        $this->assertSame('Kurang potong', $row->note_pph);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'script.google.com')
            && ($request['rows'][0]['note_pph'] ?? null) === 'Kurang potong'
            && ($request['rows'][0]['cek_pajak_tarif'] ?? null) === '16.500');

        $this->history()
            ->assertJsonPath('data.0.stage', 'waiting_approval')
            ->assertJsonPath('data.0.steps.*.state', ['done', 'done', 'done', 'done', 'current', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting'])
            ->assertJsonPath('data.0.steps.3.actor', 'Otomatis');

        // 3. Telemarketing menyetujui lewat link; WA ke AR terkirim otomatis
        $this->confirm($row, 'telemarketing', ['action' => 'setuju'])->assertOk();
        $this->history()
            ->assertJsonPath('data.0.stage', 'approved')
            ->assertJsonPath('data.0.steps.4.actor', 'Telemarketing (link WA)')
            ->assertJsonPath('data.0.steps.5.state', 'done')
            ->assertJsonPath('data.0.steps.5.actor', 'Otomatis')
            ->assertJsonPath('data.0.steps.6.state', 'current');

        // 4. AR memotong lewat link; bercabang otomatis: info sudah potong ke Tim SCM + Manager SCM + Telemarketing + hasil ke Tim AP (karena sudah dicek Tim Pajak)
        $this->confirm($row, 'ar', ['action' => 'potong', 'no_pembayaran' => 'PAY/2026/10/0001'])
            ->assertOk()
            ->assertSee('Info potong terkirim ke WhatsApp Tim SCM')
            ->assertSee('Info potong terkirim ke WhatsApp Manager SCM')
            ->assertSee('Info potong terkirim ke WhatsApp Telemarketing')
            ->assertSee('Hasil cek pajak terkirim ke WhatsApp Tim AP');
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281300000008'
            && str_contains($request['message']['text'], 'INFO KLAIM SUDAH DIPOTONG AR')
            && str_contains($request['message']['text'], 'PAY/2026/10/0001'));
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281300000007'
            && str_contains($request['message']['text'], 'INFO KLAIM SUDAH DIPOTONG AR')
            && str_contains($request['message']['text'], 'Halo MANAGER SCM JABAR'));
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281200000001'
            && str_contains($request['message']['text'], 'INFO KLAIM SUDAH DIPOTONG AR')
            && str_contains($request['message']['text'], '*Tgl Potong / No. Pembayaran:*')
            && str_contains($request['message']['text'], 'PAY/2026/10/0001'));
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281223430503'
            && str_contains($request['message']['text'], 'HASIL CEK PAJAK KLAIM')
            && str_contains($request['message']['text'], '*Note PPh:* Kurang potong')
            && str_contains($request['message']['text'], '*Selisih:* Rp -1.500'));

        $this->getJson("/api/data-program/{$row->id}/approval-history", self::HEADERS)
            ->assertOk()
            ->assertJsonPath('data.stage', 'tax_checked')
            ->assertJsonPath('data.steps.*.state', ['done', 'done', 'done', 'done', 'done', 'done', 'done', 'done', 'done', 'done', 'done'])
            ->assertJsonPath('data.steps.2.note', 'Cek Pajak: 16.500 · Selisih: -1.500 · Note PPh: Kurang potong')
            ->assertJsonPath('data.steps.6.note', 'No. Pembayaran: PAY/2026/10/0001')
            ->assertJsonPath('data.timeline.*.event', ['tax_notified', 'tax_checked', 'telemarketing_notified', 'approved', 'ar_notified', 'cut', 'scm_cut_notified', 'scm_manager_cut_notified', 'telemarketing_cut_notified', 'ap_notified'])
            ->assertJsonPath('data.timeline.0.recipient', 'TIM PAJAK JABAR 081300000009')
            ->assertJsonPath('data.timeline.1.actor', 'Tim Pajak (link WA)')
            ->assertJsonPath('data.timeline.4.recipient', 'SITI AMINAH 081300000002')
            ->assertJsonPath('data.timeline.5.actor', 'AR (link WA)')
            ->assertJsonPath('data.timeline.6.recipient', 'TIM SCM JABAR 081300000008')
            ->assertJsonPath('data.timeline.7.recipient', 'MANAGER SCM JABAR 081300000007')
            ->assertJsonPath('data.timeline.8.recipient', 'SALSABILA 081200000001')
            ->assertJsonPath('data.timeline.9.recipient', 'Widiya 081223430503')
            ->assertJsonPath('data.settlement', 'Sudah potong');
    }

    public function test_a_claim_the_dealer_takes_by_transfer_goes_to_scm_and_then_the_tax_team_without_ar(): void
    {
        ArContact::factory()->create(['area' => 'jabar', 'name' => 'SITI AMINAH', 'whatsapp' => '081300000002']);
        $this->postJson('/api/team-contacts', ['team' => 'tax', 'name' => 'TIM PAJAK JABAR', 'whatsapp' => '081300000009'], self::HEADERS)->assertCreated();
        $this->postJson('/api/team-contacts', ['team' => 'scm', 'name' => 'TIM SCM JABAR', 'whatsapp' => '081300000008'], self::HEADERS)->assertCreated();
        $this->postJson('/api/team-contacts', ['team' => 'manager_scm', 'name' => 'MANAGER SCM JABAR', 'whatsapp' => '081300000007'], self::HEADERS)->assertCreated();
        $this->postJson('/api/team-contacts', ['team' => 'ap', 'name' => 'Widiya', 'whatsapp' => '081223430503'], self::HEADERS)->assertCreated();
        $row = $this->dataProgram(['nilai_pph' => 15000, 'telemarketing_notified_at' => now()]);
        $link = fn (string $role) => URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), ['id' => $row->id, 'role' => $role]);

        // Telemarketing memilih transfer dan mengisi rekening dealer
        $this->get($link('telemarketing'))->assertOk()->assertSee('Dealer setuju ditransfer (kirim ke SCM)');
        $this->confirm($row, 'telemarketing', ['action' => 'setuju_transfer', 'bank' => 'BCA', 'norek' => '', 'namrek' => 'CV SINAR MAKMUR'])
            ->assertSessionHasErrors(['norek', 'ktp_npwp']);
        $this->confirm($row, 'telemarketing', ['action' => 'setuju_transfer', 'bank' => 'BCA', 'norek' => '1234567890', 'namrek' => 'CV SINAR MAKMUR', 'ktp_npwp' => UploadedFile::fake()->image('ktp.jpg')])
            ->assertOk()
            ->assertSee('Dealer setuju ditransfer')
            ->assertSee('WhatsApp terkirim ke Tim SCM');

        // WA ke Tim SCM berisi rekening & link konfirmasi transfer; AR tidak dikirimi
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281300000008'
            && str_contains($request['message']['text'], 'PERMINTAAN TRANSFER KLAIM')
            && str_contains($request['message']['text'], '*No. Rekening:* 1234567890')
            && str_contains($request['message']['text'], 'role=scm'));
        Http::assertNotSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281300000002');

        $row->refresh();
        $this->assertSame([DataProgram::TRANSFER_APPROVED, 'TF', 'BCA', '1234567890', 'CV SINAR MAKMUR'], [$row->status_potong_ar, $row->tf_status, $row->bank, $row->norek, $row->namrek]);
        // KTP / NPWP pemilik rekening masuk ke kolom Evid
        $this->assertStringContainsString('/storage/program_documents/', (string) $row->cek_evidance);
        $this->assertCount(1, Storage::disk('public')->files('program_documents'));
        $this->history(['stage' => 'awaiting_transfer'])
            ->assertJsonPath('data.0.stage_label', 'Menunggu transfer SCM')
            ->assertJsonPath('data.0.steps.*.key', ['ready', 'telemarketing', 'approval', 'scm_transfer', 'transferred', 'scm_manager_cut', 'telemarketing_cut', 'tax', 'tax_check', 'ap'])
            ->assertJsonPath('data.0.steps.*.state', ['done', 'done', 'done', 'done', 'current', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting'])
            ->assertJsonPath('data.0.steps.4.person', 'TIM SCM JABAR');

        // Hanya link Tim SCM yang bisa mengonfirmasi transfer
        $this->confirm($row, 'telemarketing', ['action' => 'transfer', 'no_pembayaran' => 'TRF-1'])->assertForbidden();
        $this->confirm($row, 'scm', ['action' => 'setuju'])->assertForbidden();
        $this->get($link('scm'))->assertOk()->assertSee('Konfirmasi transfer klaim')->assertSee('1234567890')->assertSee('KTP / NPWP')->assertSee($row->cek_evidance, false);

        // SCM mentransfer dengan bukti transfer; otomatis info ke Manager SCM, Telemarketing & WA ke Tim Pajak
        $this->confirm($row, 'scm', ['action' => 'transfer', 'no_pembayaran' => 'TRF/2026/11/0001'])
            ->assertSessionHasErrors('bukti_transfer');
        $this->confirm($row, 'scm', ['action' => 'transfer', 'no_pembayaran' => 'TRF/2026/11/0001', 'bukti_transfer' => UploadedFile::fake()->create('bukti-transfer.pdf', 30, 'application/pdf')])
            ->assertOk()
            ->assertSee('Transfer selesai dicatat')
            ->assertSee('Info transfer terkirim ke WhatsApp Manager SCM')
            ->assertSee('Info transfer terkirim ke WhatsApp Telemarketing')
            ->assertSee('WhatsApp terkirim ke Tim Pajak');
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281300000007'
            && str_contains($request['message']['text'], 'INFO KLAIM SUDAH DITRANSFER SCM')
            && str_contains($request['message']['text'], 'TRF/2026/11/0001'));
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281200000001'
            && str_contains($request['message']['text'], 'INFO KLAIM SUDAH DITRANSFER SCM')
            && str_contains($request['message']['text'], 'TRF/2026/11/0001'));
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281300000009'
            && str_contains($request['message']['text'], 'CEK PAJAK KLAIM SUDAH DITRANSFER')
            && str_contains($request['message']['text'], '*Tgl Transfer / No. Referensi:*'));

        $row->refresh();
        $this->assertSame([DataProgram::DONE_TRANSFER, DataProgram::DONE_TRANSFER, 'TRF/2026/11/0001'], [$row->status_potong_purchase, $row->status_potong_ar, $row->no_pembayaran]);
        // Bukti transfer masuk ke kolom Program 2 dan tampil di halaman Tim Pajak
        $this->assertStringContainsString('/storage/program_documents/', (string) $row->program_2);
        $this->get($link('pajak'))->assertOk()->assertSee('Cek pajak klaim yang sudah ditransfer')->assertSee('Bukti transfer')->assertSee($row->program_2, false);

        // Tim Pajak cek, terakhir hasilnya dikirim ke Tim AP
        $this->confirm($row, 'pajak', ['action' => 'cek_pajak', 'cek_pajak_tarif' => '15.000'])
            ->assertOk()
            ->assertSee('Hasil terkirim ke WhatsApp Tim AP');
        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281223430503'
            && str_contains($request['message']['text'], 'HASIL CEK PAJAK KLAIM')
            && str_contains($request['message']['text'], 'klaim yang sudah ditransfer berikut'));

        $this->getJson("/api/data-program/{$row->id}/approval-history", self::HEADERS)
            ->assertOk()
            ->assertJsonPath('data.stage', 'tax_checked')
            ->assertJsonPath('data.steps.*.state', ['done', 'done', 'done', 'done', 'done', 'done', 'done', 'done', 'done', 'done'])
            ->assertJsonPath('data.steps.4.note', 'No. Referensi: TRF/2026/11/0001')
            ->assertJsonPath('data.timeline.*.event', ['transfer_approved', 'scm_transfer_notified', 'transferred', 'scm_manager_cut_notified', 'telemarketing_cut_notified', 'tax_notified', 'tax_checked', 'ap_notified'])
            ->assertJsonPath('data.timeline.2.actor', 'Tim SCM (link WA)')
            ->assertJsonPath('data.timeline.3.label', 'Info sudah transfer ke Manager SCM')
            ->assertJsonPath('data.timeline.4.label', 'Info sudah transfer ke Telemarketing')
            ->assertJsonPath('data.settlement', 'Done transfer');
        $this->history()->assertJsonPath('data.0.settlement', 'Done transfer');

        // Alur baru CV TOP (Tim Pajak di awal -> Telemarketing -> SCM transfer -> Info Manager SCM -> Info Telemarketing -> Info ke AP)
        $taxFirstRow = $this->dataProgram(['nilai_pph' => 20000, 'tf_status' => 'TF'], 'row_transfer_tax_first');
        $this->postJson("/api/data-program/{$taxFirstRow->id}/send-wa-tax", [], self::HEADERS)->assertOk();
        $this->confirm($taxFirstRow, 'pajak', ['action' => 'cek_pajak', 'cek_pajak_tarif' => '20.000', 'selisih' => '0', 'note_pph' => 'OK'])->assertOk();
        $this->confirm($taxFirstRow, 'telemarketing', ['action' => 'setuju_transfer', 'bank' => 'BCA', 'norek' => '9876543210', 'namrek' => 'CV BARU', 'ktp_npwp' => UploadedFile::fake()->image('ktp2.jpg')])->assertOk();
        $this->confirm($taxFirstRow, 'scm', ['action' => 'transfer', 'no_pembayaran' => 'TRF/2026/12/0099', 'bukti_transfer' => UploadedFile::fake()->create('bukti2.pdf', 20, 'application/pdf')])
            ->assertOk()
            ->assertSee('Info transfer terkirim ke WhatsApp Manager SCM')
            ->assertSee('Info transfer terkirim ke WhatsApp Telemarketing')
            ->assertSee('Hasil cek pajak terkirim ke WhatsApp Tim AP');

        $this->getJson("/api/data-program/{$taxFirstRow->id}/approval-history", self::HEADERS)
            ->assertOk()
            ->assertJsonPath('data.stage', 'tax_checked')
            ->assertJsonPath('data.steps.*.key', ['ready', 'tax', 'tax_check', 'telemarketing', 'approval', 'scm_transfer', 'transferred', 'scm_manager_cut', 'telemarketing_cut', 'ap'])
            ->assertJsonPath('data.steps.*.state', ['done', 'done', 'done', 'done', 'done', 'done', 'done', 'done', 'done', 'done'])
            ->assertJsonPath('data.timeline.*.event', ['tax_notified', 'tax_checked', 'telemarketing_notified', 'transfer_approved', 'scm_transfer_notified', 'transferred', 'scm_manager_cut_notified', 'telemarketing_cut_notified', 'ap_notified']);
    }

    public function test_old_links_cannot_settle_a_claim_twice_or_switch_it_to_the_other_path(): void
    {
        ArContact::factory()->create(['area' => 'jabar', 'name' => 'SITI AMINAH', 'whatsapp' => '081300000002']);
        $this->postJson('/api/team-contacts', ['team' => 'scm', 'name' => 'TIM SCM JABAR', 'whatsapp' => '081300000008'], self::HEADERS)->assertCreated();
        $row = $this->dataProgram(['telemarketing_notified_at' => now()]);
        $link = fn (string $role) => URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), ['id' => $row->id, 'role' => $role]);
        $account = ['bank' => 'BCA', 'norek' => '1234567890', 'namrek' => 'CV SINAR MAKMUR', 'ktp_npwp' => UploadedFile::fake()->image('ktp.jpg')];

        // Potong atau transfer dipilih telemarketing, bukan AR; rekening tanpa angka/huruf ditolak
        $this->confirm($row, 'ar', ['action' => 'setuju_transfer'] + $account)->assertForbidden();
        $this->confirm($row, 'telemarketing', ['action' => 'setuju_transfer', 'bank' => '-', 'norek' => '-', 'namrek' => '-'])
            ->assertSessionHasErrors(['bank', 'norek', 'namrek']);

        // Sudah dipilih transfer: link AR tidak bisa memotong lagi
        $this->confirm($row, 'telemarketing', ['action' => 'setuju_transfer'] + $account)->assertOk();
        $this->confirm($row, 'ar', ['action' => 'potong', 'no_pembayaran' => 'PAY-1'])->assertStatus(409);
        $this->get($link('ar'))->assertOk()->assertSee('dialihkan ke transfer')->assertDontSee('Iya, sudah dipotong');

        // Sudah ditransfer: link telemarketing & SCM tidak bisa memproses ulang
        $this->confirm($row, 'scm', ['action' => 'transfer', 'no_pembayaran' => 'TRF-1', 'bukti_transfer' => UploadedFile::fake()->image('bukti-transfer.jpg')])->assertOk();
        $this->confirm($row, 'telemarketing', ['action' => 'setuju'])->assertStatus(409);
        $this->confirm($row, 'telemarketing', ['action' => 'setuju_transfer'] + $account)->assertStatus(409);
        $this->confirm($row, 'scm', ['action' => 'transfer', 'no_pembayaran' => 'TRF-2'])->assertStatus(409);
        $this->get($link('telemarketing'))->assertOk()->assertSee('sudah ditransfer')->assertDontSee('Dealer setuju ditransfer (kirim ke SCM)');

        $row->refresh();
        $this->assertSame([DataProgram::DONE_TRANSFER, DataProgram::DONE_TRANSFER, 'TRF-1'], [$row->status_potong_purchase, $row->status_potong_ar, $row->no_pembayaran]);
        Http::assertNotSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281300000002');
    }

    public function test_a_transfer_request_the_scm_team_did_not_get_can_be_sent_again_and_old_transferred_rows_show_their_stage(): void
    {
        $row = $this->dataProgram(['telemarketing_notified_at' => now()]);

        // Belum ada Tim SCM di Master: WA transfer gagal, langkahnya merah
        $this->confirm($row, 'telemarketing', ['action' => 'setuju_transfer', 'bank' => 'BRI', 'norek' => '0011-22-3344', 'namrek' => 'SINAR MAKMUR', 'ktp_npwp' => UploadedFile::fake()->create('npwp.pdf', 20, 'application/pdf')])
            ->assertOk()
            ->assertSee('WhatsApp ke Tim SCM gagal terkirim');
        $this->history()->assertJsonPath('data.0.steps.3.state', 'failed');
        $this->postJson("/api/data-program/{$row->id}/send-wa-tax", [], self::HEADERS)->assertStatus(422);

        $this->postJson('/api/team-contacts', ['team' => 'scm', 'name' => 'TIM SCM JABAR', 'whatsapp' => '081300000008'], self::HEADERS)->assertCreated();
        $this->postJson("/api/data-program/{$row->id}/send-wa-scm-transfer", [], self::HEADERS)->assertOk();
        $this->history()->assertJsonPath('data.0.steps.3.state', 'done')->assertJsonPath('data.0.steps.4.state', 'current');

        // Baris lama dari spreadsheet yang sudah DONE TRANSFER: menunggu Tim Pajak, dengan langkah SCM (bukan AR)
        $old = $this->dataProgram(['status_potong_purchase' => DataProgram::DONE_TRANSFER, 'status_potong_ar' => DataProgram::DONE_TRANSFER, 'tgl_potong_tf' => '10/1/2026'], 'row_9');
        $this->getJson("/api/data-program/{$old->id}/approval-history", self::HEADERS)
            ->assertJsonPath('data.stage', 'cut')
            ->assertJsonPath('data.steps.*.key', ['ready', 'telemarketing', 'approval', 'scm_transfer', 'transferred', 'scm_manager_cut', 'telemarketing_cut', 'tax', 'tax_check', 'ap'])
            ->assertJsonPath('data.steps.4.state', 'done');
        $this->postJson("/api/data-program/{$old->id}/send-wa-scm-transfer", [], self::HEADERS)->assertStatus(422);

        // Status transfer diisi manual tanpa rekening: SCM belum dikabari, dan WA-nya tidak dikirim sebelum rekening diisi
        $manual = $this->dataProgram(['status_potong_ar' => DataProgram::TRANSFER_APPROVED], 'row_10');
        $this->getJson("/api/data-program/{$manual->id}/approval-history", self::HEADERS)
            ->assertJsonPath('data.stage', 'awaiting_transfer')
            ->assertJsonPath('data.steps.3.state', 'current');
        $this->postJson("/api/data-program/{$manual->id}/send-wa-scm-transfer", [], self::HEADERS)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Rekening dealer (bank, no. rekening, atas nama) belum diisi.');
    }

    public function test_the_confirmation_page_opens_the_uploaded_cn_agreement_and_faktur(): void
    {
        $row = $this->dataProgram([
            'status_potong_purchase' => 'SUDAH POTONG',
            'status_potong_ar' => 'DONE',
            'wajib_pajak' => 'PRIBADI',
            'cn' => 'https://files.contoh.test/cn-2610000201.pdf',
            'agrement' => 'https://files.contoh.test/agreement-sinar.pdf',
            'cek_fp' => '-',
        ]);

        $this->get(URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), ['id' => $row->id, 'role' => 'pajak']))
            ->assertOk()
            ->assertSee('href="https://files.contoh.test/cn-2610000201.pdf"', false)
            ->assertSee('href="https://files.contoh.test/agreement-sinar.pdf"', false)
            ->assertSee('Faktur Pajak (tidak wajib)');

        // Toko PKP tanpa faktur: tertulis belum ada
        $row->update(['wajib_pajak' => 'BADAN']);
        $this->get(URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), ['id' => $row->id, 'role' => 'telemarketing']))
            ->assertOk()
            ->assertSee('href="https://files.contoh.test/cn-2610000201.pdf"', false)
            ->assertSee('Faktur Pajak (belum ada)')
            ->assertDontSee('tidak wajib');
    }

    public function test_a_tax_check_result_the_ap_team_did_not_get_can_be_sent_again_from_riwayat_approval(): void
    {
        $this->postJson('/api/team-contacts', ['team' => 'tax', 'name' => 'TIM PAJAK JABAR', 'whatsapp' => '081300000009'], self::HEADERS)->assertCreated();
        $row = $this->dataProgram(['status_potong_purchase' => 'SUDAH POTONG', 'status_potong_ar' => 'DONE', 'tax_notified_at' => now()]);

        // Nomor Tim AP belum diisi: cek pajak tetap tersimpan, WA ke Tim AP tercatat gagal
        $this->confirm($row, 'pajak', ['action' => 'cek_pajak', 'cek_pajak_tarif' => '15.000', 'selisih' => '0', 'note_pph' => 'OK'])
            ->assertOk()
            ->assertSee('WhatsApp ke Tim AP gagal terkirim');
        $this->history(['stage' => 'tax_checked'])->assertJsonPath('data.0.steps.10.state', 'failed');

        $this->postJson('/api/team-contacts', ['team' => 'ap', 'name' => 'Widiya', 'whatsapp' => '081223430503'], self::HEADERS)->assertCreated();
        $this->postJson('/api/team-contacts', ['team' => 'manager_scm', 'name' => 'MANAGER SCM', 'whatsapp' => '081300000007'], self::HEADERS)->assertCreated();
        $this->postJson("/api/data-program/{$row->id}/send-wa-ap", [], self::HEADERS)->assertOk();
        $this->history(['stage' => 'tax_checked'])
            ->assertJsonPath('data.0.steps.10.state', 'done')
            ->assertJsonPath('data.0.steps.10.actor', 'admin@contoh.test');

        // Kirim ulang info potong ke Manager SCM & Telemarketing juga dapat dipicu dari Riwayat Approval CV TOP
        $this->postJson("/api/data-program/{$row->id}/send-wa-scm-manager", [], self::HEADERS)->assertOk();
        $this->postJson("/api/data-program/{$row->id}/send-wa-telemarketing-cut", [], self::HEADERS)->assertOk();

        // Baris yang belum dicek Tim Pajak belum punya hasil untuk Tim AP
        $notChecked = $this->dataProgram(['status_potong_purchase' => 'SUDAH POTONG', 'status_potong_ar' => 'DONE'], 'dp_not_checked');
        $this->postJson("/api/data-program/{$notChecked->id}/send-wa-ap", [], self::HEADERS)->assertStatus(422);
    }

    public function test_a_whatsapp_to_the_tax_team_without_a_number_can_be_sent_again_from_riwayat_approval(): void
    {
        $row = $this->dataProgram(['status_potong_ar' => 'DEALER SETUJU (PROSES AR)', 'telemarketing_notified_at' => now()]);

        // Nomor Tim SCM, Manager SCM & Tim Pajak belum diisi: potong tetap tersimpan, cabang WA SCM/Manager SCM/Pajak gagal, info ke Telemarketing terkirim
        $this->confirm($row, 'ar', ['action' => 'potong', 'no_pembayaran' => 'PAY-2'])
            ->assertOk()
            ->assertSee('Info potong ke Tim SCM gagal terkirim')
            ->assertSee('Info potong ke Manager SCM gagal terkirim')
            ->assertSee('Info potong terkirim ke WhatsApp Telemarketing')
            ->assertSee('WhatsApp ke Tim Pajak gagal terkirim');
        $this->history(['stage' => 'cut'])->assertJsonPath('data.0.steps.*.state', ['done', 'done', 'done', 'done', 'done', 'failed', 'failed', 'done', 'failed', 'waiting', 'waiting']);

        $this->postJson('/api/team-contacts', ['team' => 'tax', 'name' => 'Tim Pajak', 'whatsapp' => 'bukan nomor'], self::HEADERS)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['whatsapp']);
        $this->postJson('/api/team-contacts', ['team' => 'tax', 'name' => 'Tim Pajak', 'whatsapp' => '081300000009'], self::HEADERS)->assertCreated();
        $this->postJson('/api/team-contacts', ['team' => 'scm', 'name' => 'Tim SCM', 'whatsapp' => '081300000008'], self::HEADERS)->assertCreated();
        $this->postJson('/api/team-contacts', ['team' => 'manager_scm', 'name' => 'Manager SCM', 'whatsapp' => '081300000007'], self::HEADERS)->assertCreated();
        // Satu Tim Pajak untuk semua area
        $this->getJson('/api/team-contacts', ['X-Area' => 'jateng'])->assertJsonPath('data.0.whatsapp', '081300000009');

        // Kirim ulang cabang info potong ke Tim SCM, Manager SCM & cabang cek PPh ke Tim Pajak
        $this->postJson("/api/data-program/{$row->id}/send-wa-scm", [], self::HEADERS)->assertOk();
        $this->postJson("/api/data-program/{$row->id}/send-wa-scm-manager", [], self::HEADERS)->assertOk();
        $this->postJson("/api/data-program/{$row->id}/send-wa-tax", [], self::HEADERS)->assertOk();
        $this->history(['stage' => 'cut'])
            ->assertJsonPath('data.0.steps.5.state', 'done')
            ->assertJsonPath('data.0.steps.5.actor', 'admin@contoh.test')
            ->assertJsonPath('data.0.steps.6.state', 'done')
            ->assertJsonPath('data.0.steps.6.actor', 'admin@contoh.test')
            ->assertJsonPath('data.0.steps.7.state', 'done')
            ->assertJsonPath('data.0.steps.8.state', 'done')
            ->assertJsonPath('data.0.steps.8.actor', 'admin@contoh.test')
            ->assertJsonPath('data.0.steps.9.state', 'current');

        // Baris yang BELUM BISA POTONG tidak bisa dikirim ke Tim SCM maupun Tim Pajak
        $notReady = $this->dataProgram(['status_potong_purchase' => 'BELUM BISA POTONG'], 'dp_not_ready');
        $this->postJson("/api/data-program/{$notReady->id}/send-wa-scm", [], self::HEADERS)->assertStatus(422);
        $this->postJson("/api/data-program/{$notReady->id}/send-wa-tax", [], self::HEADERS)->assertStatus(422);

        // Baris BISA DI POTONG yang belum dicek pajak bisa dikirim ke Tim Pajak, tetapi belum perlu info SCM
        $notCut = $this->dataProgram([], 'dp_not_cut');
        $this->postJson("/api/data-program/{$notCut->id}/send-wa-scm", [], self::HEADERS)->assertStatus(422);
        $this->postJson("/api/data-program/{$notCut->id}/send-wa-tax", [], self::HEADERS)->assertOk();
    }

    public function test_rows_are_grouped_by_stage_from_their_status_even_without_recorded_steps(): void
    {
        $this->dataProgram([], 'dp_1');
        $this->dataProgram(['tax_checked_at' => now()], 'dp_1b');
        $this->dataProgram(['telemarketing_notified_at' => now()], 'dp_2');
        $this->dataProgram(['status_potong_ar' => 'PENDING DEALER'], 'dp_3');
        $approved = $this->dataProgram(['status_potong_ar' => 'DEALER SETUJU (PROSES AR)'], 'dp_4');
        $cut = $this->dataProgram(['status_potong_purchase' => 'SUDAH POTONG', 'status_potong_ar' => 'DONE', 'tgl_potong_tf' => '10/20/2026', 'no_pembayaran' => 'PAY-1'], 'dp_5');
        // Dari spreadsheet: status AR "SUDAH POTONG" juga berarti sudah dipotong
        $this->dataProgram(['status_potong_ar' => 'SUDAH POTONG', 'tgl_potong_tf' => '08-Agu-2022'], 'dp_8');
        // Cek Pajak sudah diisi di spreadsheet: sudah dicek pajak
        $this->dataProgram(['status_potong_purchase' => 'SUDAH POTONG', 'status_potong_ar' => 'DONE', 'cek_pajak_tarif' => '15000'], 'dp_9');
        // Belum masuk alur, atau area lain
        $this->dataProgram(['status_potong_purchase' => 'BELUM BISA POTONG'], 'dp_6');
        $this->dataProgram(['area' => 'jateng'], 'dp_7');

        // Jumlah per tahap selalu sama dengan "Semua"
        $this->history()->assertJsonPath('counts', ['all' => 8, 'waiting_tax' => 1, 'waiting_telemarketing' => 1, 'waiting_approval' => 1, 'postponed' => 1, 'approved' => 1, 'awaiting_transfer' => 0, 'cut' => 2, 'tax_checked' => 1]);

        // Baris lama yang sudah disetujui: WA ke AR dianggap sudah terkirim saat itu, tinggal menunggu AR memotong
        $this->history(['stage' => 'approved'])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $approved->id)
            ->assertJsonPath('data.0.steps.*.state', ['done', 'done', 'done', 'done', 'current', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting']);
        $this->history(['stage' => 'postponed'])
            ->assertJsonPath('data.0.steps.*.state', ['done', 'done', 'postponed', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting'])
            // Region tanpa AR di Master AR: WA ke nomor AR default
            ->assertJsonPath('data.0.steps.3.person', 'Nomor AR default');
        $this->history(['stage' => 'waiting_tax'])->assertJsonPath('data.0.steps.*.state', ['done', 'current', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting']);
        $this->history(['stage' => 'waiting_telemarketing'])->assertJsonPath('data.0.steps.*.state', ['done', 'done', 'done', 'current', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting']);
        $cutRow = collect($this->history(['stage' => 'cut'])->assertJsonCount(2, 'data')->json('data'))->firstWhere('id', $cut->id);
        $this->assertSame('10/20/2026', $cutRow['steps'][4]['date']);
        $this->assertSame('No. Pembayaran: PAY-1', $cutRow['steps'][4]['note']);
        $this->assertSame('current', $cutRow['steps'][8]['state']);
        // Dicek di spreadsheet (bukan lewat link Tim Pajak): tidak ada WA hasil ke AP yang ditunggu
        $this->history(['stage' => 'tax_checked'])->assertJsonPath('data.0.steps.*.state', ['done', 'done', 'done', 'done', 'done', 'done', 'done', 'done', 'done', 'done', 'done']);
        $this->history(['search' => 'tidak ada'])->assertJsonCount(0, 'data');
    }

    public function test_a_whatsapp_to_ar_that_fails_after_the_dealer_approves_shows_until_it_is_sent_again(): void
    {
        $row = $this->dataProgram(['telemarketing_notified_at' => now()]);
        $this->whatsAppToArFails = true;

        $this->confirm($row, 'telemarketing', ['action' => 'setuju'])->assertOk();
        $this->history(['stage' => 'approved'])
            ->assertJsonPath('data.0.steps.*.state', ['done', 'done', 'done', 'failed', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting'])
            ->assertJsonPath('data.0.steps.3.actor', 'Otomatis');

        // Dikirim ulang manual dari halaman Data Program
        $this->whatsAppToArFails = false;
        $this->postJson("/api/data-program/{$row->id}/send-wa-ar", [], self::HEADERS)->assertOk();
        $this->history(['stage' => 'approved'])
            ->assertJsonPath('data.0.steps.3.state', 'done')
            ->assertJsonPath('data.0.steps.3.actor', 'admin@contoh.test')
            ->assertJsonPath('data.0.steps.4.state', 'current');
    }

    public function test_the_automatic_whatsapp_to_tax_and_telemarketing_is_recorded(): void
    {
        $this->postJson('/api/team-contacts', ['team' => 'tax', 'name' => 'TIM PAJAK JABAR', 'whatsapp' => '081300000009'], self::HEADERS)->assertCreated();
        $row = $this->dataProgram();

        // Tahap 1: cron mengabari Tim Pajak terlebih dahulu
        $this->artisan('program:notify-telemarketing')->assertSuccessful();

        $this->history()
            ->assertJsonPath('data.0.stage', 'waiting_tax')
            ->assertJsonPath('data.0.steps.1.state', 'done')
            ->assertJsonPath('data.0.steps.1.actor', 'Otomatis')
            ->assertJsonPath('data.0.steps.1.recipient', 'TIM PAJAK JABAR 081300000009')
            ->assertJsonPath('data.0.steps.2.state', 'current');

        // Tahap 2: setelah dicek pajak, cron mengabari Telemarketing
        $row->update(['tax_checked_at' => now()]);
        $this->artisan('program:notify-telemarketing')->assertSuccessful();

        $this->history()
            ->assertJsonPath('data.0.stage', 'waiting_approval')
            ->assertJsonPath('data.0.steps.3.state', 'done')
            ->assertJsonPath('data.0.steps.3.actor', 'Otomatis')
            ->assertJsonPath('data.0.steps.3.recipient', 'SALSABILA 081200000001');
    }

    public function test_rollback_approval_to_ar_resets_cut_status_and_records_audit_log(): void
    {
        Cache::put(DataProgramSyncService::CACHE_KEY_SPREADSHEET_URL, 'https://script.google.com/macros/s/test_token/exec');
        $row = $this->dataProgram([
            'status_potong_purchase' => 'SUDAH POTONG',
            'status_potong_ar' => 'DONE',
            'tgl_potong_tf' => '11/17/2026',
            'no_pembayaran' => 'PAY-ROLLBACK-01',
            'tax_notified_at' => now(),
        ]);

        $response = $this->postJson("/api/data-program/{$row->id}/approval-history/rollback", [
            'target_stage' => 'approved',
            'reason' => 'Faktur pajak tidak valid, perlu dicek ulang oleh AR',
        ], self::HEADERS);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.stage', 'approved')
            ->assertJsonPath('data.steps.*.state', ['done', 'done', 'done', 'done', 'current', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting']);

        $row->refresh();
        $this->assertSame('BISA DI POTONG', $row->status_potong_purchase);
        $this->assertSame('DEALER SETUJU (PROSES AR)', $row->status_potong_ar);
        $this->assertNull($row->no_pembayaran);
        $this->assertNull($row->tgl_potong_tf);
        $this->assertNull($row->tax_notified_at);

        $this->assertDatabaseHas('program_approval_logs', [
            'data_program_id' => $row->id,
            'event' => 'rolled_back',
        ]);
    }

    public function test_rollback_approval_to_awaiting_transfer_scm(): void
    {
        Cache::put(DataProgramSyncService::CACHE_KEY_SPREADSHEET_URL, 'https://script.google.com/macros/s/test_token/exec');
        $row = $this->dataProgram([
            'status_potong_purchase' => 'SUDAH POTONG',
            'status_potong_ar' => 'DONE',
            'tgl_potong_tf' => '11/17/2026',
            'no_pembayaran' => 'PAY-CUT-01',
        ]);

        $response = $this->postJson("/api/data-program/{$row->id}/approval-history/rollback", [
            'target_stage' => 'awaiting_transfer',
            'reason' => 'Dealer tidak ada order baru, dialihkan ke transfer via SCM',
        ], self::HEADERS);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.stage', 'awaiting_transfer');

        $row->refresh();
        $this->assertSame('BISA DI POTONG', $row->status_potong_purchase);
        $this->assertSame(DataProgram::TRANSFER_APPROVED, $row->status_potong_ar);
        $this->assertSame('TF', $row->tf_status);
        $this->assertTrue($row->isTransfer());
        $this->assertNull($row->no_pembayaran);

        $this->assertDatabaseHas('program_approval_logs', [
            'data_program_id' => $row->id,
            'event' => 'rolled_back',
        ]);
    }

    public function test_rollback_approval_to_postponed_or_initial(): void
    {
        Cache::put(DataProgramSyncService::CACHE_KEY_SPREADSHEET_URL, 'https://script.google.com/macros/s/test_token/exec');
        $row = $this->dataProgram([
            'status_potong_ar' => 'DEALER SETUJU (PROSES AR)',
            'telemarketing_notified_at' => now(),
        ]);

        // Rollback ke Ditunda Dealer
        $this->postJson("/api/data-program/{$row->id}/approval-history/rollback", [
            'target_stage' => 'postponed',
            'reason' => 'Dealer minta tunda potong',
        ], self::HEADERS)
            ->assertOk()
            ->assertJsonPath('data.stage', 'postponed');

        $row->refresh();
        $this->assertSame('PENDING DEALER', $row->status_potong_ar);

        // Rollback ke Belum ke Telemarketing (tetap sudah dicek pajak)
        $row->update(['tax_checked_at' => now()]);
        $this->postJson("/api/data-program/{$row->id}/approval-history/rollback", [
            'target_stage' => 'waiting_telemarketing',
            'reason' => 'Tawarkan ulang ke dealer',
        ], self::HEADERS)
            ->assertOk()
            ->assertJsonPath('data.stage', 'waiting_telemarketing')
            ->assertJsonPath('data.steps.*.state', ['done', 'done', 'done', 'current', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting']);

        $row->refresh();
        $this->assertSame('BELUM POTONG', $row->status_potong_ar);
        $this->assertNull($row->telemarketing_notified_at);
        $this->assertNotNull($row->tax_checked_at);

        // Rollback ke Awal (Menunggu Tim Pajak)
        $this->postJson("/api/data-program/{$row->id}/approval-history/rollback", [
            'target_stage' => 'waiting_tax',
            'reason' => 'Reset ke awal',
        ], self::HEADERS)
            ->assertOk()
            ->assertJsonPath('data.stage', 'waiting_tax')
            ->assertJsonPath('data.steps.*.state', ['done', 'current', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting', 'waiting']);

        $row->refresh();
        $this->assertSame('BELUM POTONG', $row->status_potong_ar);
        $this->assertNull($row->telemarketing_notified_at);
        $this->assertNull($row->tax_checked_at);
    }

    public function test_tax_team_can_return_claim_to_ar_from_confirmation_link(): void
    {
        Cache::put(DataProgramSyncService::CACHE_KEY_SPREADSHEET_URL, 'https://script.google.com/macros/s/test_token/exec');
        $row = $this->dataProgram([
            'status_potong_purchase' => 'SUDAH POTONG',
            'status_potong_ar' => 'DONE',
            'tgl_potong_tf' => '11/17/2026',
            'no_pembayaran' => 'PAY-TAX-REVISE',
        ]);

        $this->confirm($row, 'pajak', [
            'action' => 'kembalikan_ke_ar',
            'alasan_kembali' => 'Selisih PPh terlalu besar, harap hubungi dealer',
        ])->assertOk()->assertSee('Klaim dikembalikan ke Tim AR');

        $row->refresh();
        $this->assertSame('BISA DI POTONG', $row->status_potong_purchase);
        $this->assertSame('DEALER SETUJU (PROSES AR)', $row->status_potong_ar);
        $this->assertNull($row->no_pembayaran);

        $this->assertDatabaseHas('program_approval_logs', [
            'data_program_id' => $row->id,
            'event' => 'rolled_back',
            'actor' => 'Tim Pajak (link WA)',
        ]);
    }

    public function test_can_filter_approval_history_by_region(): void
    {
        $bandung = $this->dataProgram([
            'row_hash' => 'row_region_1',
            'dealer_name' => 'TOKO BANDUNG',
            'kode_bt' => 'BT10001',
            'region' => 'BIG BANDUNG',
        ]);
        $cirebon = $this->dataProgram([
            'row_hash' => 'row_region_2',
            'dealer_name' => 'TOKO CIREBON',
            'kode_bt' => 'BT10002',
            'region' => 'BIG CIREBON',
        ]);

        $this->postJson("/api/data-program/{$bandung->id}/send-wa-telemarketing", [], self::HEADERS)->assertOk();
        $this->postJson("/api/data-program/{$cirebon->id}/send-wa-telemarketing", [], self::HEADERS)->assertOk();

        $this->history(['region' => 'BIG BANDUNG'])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.dealer_name', 'TOKO BANDUNG')
            ->assertJsonPath('counts.all', 1)
            ->assertJsonPath('regions', ['BIG BANDUNG', 'BIG CIREBON']);
    }

    public function test_cv_top_pkp_tax_check_shows_and_saves_cek_ppn_selisih_ppn_and_note_ppn_while_non_pkp_hides_them(): void
    {
        config(['services.google_sheets.enabled' => true]);
        Cache::put(DataProgramSyncService::CACHE_KEY_SPREADSHEET_URL, 'https://script.google.com/macros/s/test_token/exec');
        $this->postJson('/api/team-contacts', ['team' => 'ap', 'name' => 'Widiya', 'whatsapp' => '081223430503'], self::HEADERS)->assertCreated();

        $pkpRow = $this->dataProgram([
            'row_hash' => 'row_cvtop_pkp',
            'dealer_name' => 'CV PUTRA AGUNG TASIK',
            'wajib_pajak' => 'BADAN',
            'ppn' => 586239,
            'nilai_pph' => 106589,
            'ket_faktur_pajak' => 'FP SESUAI',
            'status_potong_purchase' => 'SUDAH POTONG',
            'status_potong_ar' => 'DONE',
            'tgl_potong_tf' => '12/17/2026',
            'no_pembayaran' => '1226000930',
        ]);

        $nonPkpRow = $this->dataProgram([
            'row_hash' => 'row_cvtop_non_pkp',
            'kode_bt' => 'BT09900',
            'dealer_name' => 'TOKO PRIBADI NON PKP',
            'wajib_pajak' => 'PRIBADI',
            'ppn' => 0,
            'nilai_pph' => 50000,
            'status_potong_purchase' => 'SUDAH POTONG',
            'status_potong_ar' => 'DONE',
            'tgl_potong_tf' => '12/17/2026',
            'no_pembayaran' => '1226000931',
        ]);

        // Dealer PKP CV TOP menampilkan kolom Cek PPN, Selisih PPN, dan Note PPN
        $this->get(URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), ['id' => $pkpRow->id, 'role' => 'pajak']))
            ->assertOk()
            ->assertSee('name="cek_ppn"', false)
            ->assertSee('name="selisih_ppn"', false)
            ->assertSee('name="note_ppn"', false);

        // Dealer Non-PKP CV TOP tidak menampilkan kolom Cek PPN / Note PPN
        $this->get(URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), ['id' => $nonPkpRow->id, 'role' => 'pajak']))
            ->assertOk()
            ->assertDontSee('name="cek_ppn"', false)
            ->assertDontSee('name="note_ppn"', false);

        // Simpan cek pajak pada dealer PKP CV TOP: tersimpan ke cek_ppn, selisih_ppn, note_ppn tanpa menimpa ket_faktur_pajak
        $this->confirm($pkpRow, 'pajak', [
            'action' => 'cek_pajak',
            'cek_pajak_tarif' => '106589',
            'selisih' => '0',
            'note_pph' => 'OK',
            'cek_ppn' => '586239',
            'selisih_ppn' => '0',
            'note_ppn' => 'PPN sesuai faktur pajak',
        ])
            ->assertOk()
            ->assertSee('Cek PPN')
            ->assertSee('586239')
            ->assertSee('Note PPN')
            ->assertSee('PPN sesuai faktur pajak');

        $pkpRow->refresh();
        $this->assertSame('586239', $pkpRow->cek_ppn);
        $this->assertSame(0.0, $pkpRow->selisih_ppn);
        $this->assertSame('PPN sesuai faktur pajak', $pkpRow->note_ppn);
        $this->assertSame('FP SESUAI', $pkpRow->ket_faktur_pajak);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'script.google.com')
            && ($request['rows'][0]['cek_ppn'] ?? null) === '586239'
            && ($request['rows'][0]['note_ppn'] ?? null) === 'PPN sesuai faktur pajak');

        Http::assertSent(fn (Request $request) => ($request['recipient']['value'] ?? null) === '6281223430503'
            && str_contains($request['message']['text'], '*Cek PPN:* 586239')
            && str_contains($request['message']['text'], '*Selisih PPN:* Rp 0')
            && str_contains($request['message']['text'], '*Note PPN:* PPN sesuai faktur pajak'));
    }

    public function test_all_data_program_whatsapp_notifications_include_no_po_sj_for_cv_top_and_msi(): void
    {
        $wa = app(WhatsAppService::class);
        $url = 'https://contoh.test/dp/confirm/1';

        $cvTopDp = $this->dataProgram([
            'row_hash' => 'wa_po_sj_top',
            'no_po_sj' => 'PO-TOP-001',
            'status_potong_purchase' => 'BISA DI POTONG',
        ]);
        $msiDp = $this->dataProgram([
            'company_id' => 2,
            'brand' => 'tecno',
            'row_hash' => 'wa_po_sj_msi',
            'no_po_sj' => '2608023852',
            'status_potong_purchase' => 'BISA DI POTONG',
        ]);

        foreach ([[$cvTopDp, 'PO-TOP-001'], [$msiDp, '2608023852']] as [$dp, $expectedPoSj]) {
            $messages = [
                $wa->buildDataProgramTaxCheckMessage($dp, $url, 'Tim Pajak'),
                $wa->buildDataProgramCutInfoScmMessage($dp, 'Tim SCM'),
                $wa->buildDataProgramCutInfoTelemarketingMessage($dp, 'Telemarketing'),
                $wa->buildDataProgramApMessage($dp, 'Widiya'),
                $wa->buildDataProgramScmMessage($dp, 'Tim SCM'),
                $wa->buildDataProgramTransferRequestMessage($dp, $url, 'Tim SCM'),
                $wa->buildDataProgramClaimTelemarketingMessage($dp, $url),
                $wa->buildDataProgramClaimArMessage($dp, $url, 'Tim AR'),
                $wa->buildDataProgramTaxRejectedMessage($dp, 'Faktur salah', 'Telemarketing'),
            ];

            foreach ($messages as $message) {
                $this->assertStringContainsString("*No. PO/SJ:* {$expectedPoSj}", $message);
            }
        }
    }

    public function test_msi_keterangan_approval_syncs_with_tax_check_rejection_and_resubmission(): void
    {
        $msiHeaders = ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'];

        $row = app(CompanyContext::class)->run(2, function (): DataProgram {
            TeamContact::create([
                'team' => TeamContact::TAX,
                'name' => 'Tim Pajak MSI',
                'whatsapp' => '081200000099',
                'is_active' => true,
            ]);
            ArContact::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'regions' => ['JAWA BARAT'],
                'name' => 'Staff AR MSI',
                'whatsapp' => '081200000088',
                'is_active' => true,
            ]);

            return DataProgram::create([
                'area' => 'jabar',
                'brand' => 'tecno',
                'row_hash' => 'msi_approval_sync_test',
                'dealer_name' => 'TOKO MSI APPROVAL TEST',
                'kode_bt' => '320.777',
                'program_name' => 'PROGRAM TECNO SYNC',
                'region' => 'JAWA BARAT',
                'telemarketing' => 'TELE MSI',
                'telemarketing_phone' => '081200000077',
                'wajib_pajak' => 'PKP',
                'incentive' => 1000000,
                'dpp' => 900901,
                'ppn' => 99099,
                'nilai_pph' => 18018,
                'net_pay' => 981982,
                'no_po_sj' => 'PO-MSI-777',
                'cek_dokumen' => 'LENGKAP',
                'status_potong_purchase' => 'BISA DI POTONG',
                'status_potong_ar' => 'BELUM POTONG',
            ]);
        });

        // 1. Waiting for Tim Pajak -> KETERANGAN APPROVAL = DICEK PAJAK
        $this->getJson('/api/data-program?status_purchase=DICEK+PAJAK', $msiHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $row->id)
            ->assertJsonPath('items.0.msi_approval_label', 'DICEK PAJAK');

        // 2. Tim Pajak rejects -> REJECT & AJUKAN ULANG in Data Program & Riwayat Approval
        $this->confirm($row, 'pajak', [
            'action' => 'tolak_pajak',
            'alasan_tolak' => 'Faktur pajak tidak sesuai nominal',
        ])->assertOk();

        $this->assertSame(DataProgram::TAX_REJECTED, $row->fresh()->status_potong_purchase);

        $this->getJson('/api/data-program?status_purchase=REJECT+%26+AJUKAN+ULANG', $msiHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.msi_approval_label', 'REJECT & AJUKAN ULANG');

        $this->getJson('/api/data-program/approval-history?stage=tax_rejected', $msiHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stage', 'tax_rejected')
            ->assertJsonPath('data.0.stage_label', 'Reject & Ajukan Ulang')
            ->assertJsonPath('data.0.steps.3.state', 'failed');

        // CV TOP cannot invoke tolak_pajak
        $topRow = app(CompanyContext::class)->run(1, fn (): DataProgram => $this->dataProgram(['row_hash' => 'cv_top_no_tax_reject']));
        $this->confirm($topRow, 'pajak', [
            'action' => 'tolak_pajak',
            'alasan_tolak' => 'Harus ditolak di CV TOP',
        ])->assertForbidden();

        // 3. Resubmit to Tim Pajak -> returns to DICEK PAJAK & waiting_tax
        $this->postJson("/api/data-program/{$row->id}/send-wa-tax", [], $msiHeaders)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('BISA DI POTONG', $row->fresh()->status_potong_purchase);

        $this->getJson('/api/data-program?status_purchase=DICEK+PAJAK', $msiHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.msi_approval_label', 'DICEK PAJAK');

        $this->getJson('/api/data-program/approval-history?stage=waiting_tax', $msiHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stage', 'waiting_tax');

        // 4. Tim Pajak approves -> immediately switches to APPROVED
        $this->confirm($row->fresh(), 'pajak', [
            'action' => 'cek_pajak',
            'cek_ppn' => 'OK',
            'cek_pajak_tarif' => '18018',
            'selisih' => '0',
            'note_pph' => 'OK',
        ])->assertOk();

        $this->getJson('/api/data-program?status_purchase=APPROVED', $msiHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.msi_approval_label', 'APPROVED');
    }

    public function test_msi_approval_history_resolves_ar_name_by_each_rows_region(): void
    {
        $msiHeaders = ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'];

        app(CompanyContext::class)->run(2, function (): void {
            ArContact::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'regions' => ['BENGKULU', 'JAMBI', 'KEPULAUAN BANGKA BELITUNG', 'LAMPUNG', 'SUMATERA SELATAN'],
                'name' => 'Dewi Ernawati',
                'whatsapp' => '6285188440628',
                'is_active' => true,
            ]);
            ArContact::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'regions' => ['RIAU', 'SUMATERA BARAT'],
                'name' => 'Jenyver Mulidawati',
                'whatsapp' => '6285711452519',
                'is_active' => true,
            ]);
            ArContact::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'regions' => ['HEAD OFFICE', 'JAWA BARAT', 'JAWA TENGAH', 'JAWA TIMUR'],
                'name' => 'TUNISA',
                'whatsapp' => '6285624173885',
                'is_active' => true,
            ]);

            foreach ([
                ['dealer' => 'JACK CELL', 'region' => 'SUMATERA SELATAN', 'hash' => 'ar_region_sumsel'],
                ['dealer' => 'RIAU CELL', 'region' => 'RIAU', 'hash' => 'ar_region_riau'],
                ['dealer' => 'BANDUNG CELL', 'region' => 'JAWA BARAT', 'hash' => 'ar_region_jabar'],
            ] as $item) {
                DataProgram::create([
                    'area' => 'jabar',
                    'brand' => 'tecno',
                    'row_hash' => $item['hash'],
                    'dealer_name' => $item['dealer'],
                    'kode_bt' => '028.054',
                    'program_name' => 'PROGRAM REGION AR TEST',
                    'region' => $item['region'],
                    'net_pay' => 100000,
                    'status_potong_purchase' => 'BISA DI POTONG',
                    'status_potong_ar' => 'DEALER SETUJU (PROSES AR)',
                    'tax_checked_at' => now(),
                ]);
            }
        });

        $response = $this->getJson('/api/data-program/approval-history', $msiHeaders)->assertOk();
        $rowsByDealer = collect($response->json('data'))->keyBy('dealer_name');

        $this->assertSame('Dewi Ernawati', $rowsByDealer['JACK CELL']['ar']);
        $this->assertSame('Jenyver Mulidawati', $rowsByDealer['RIAU CELL']['ar']);
        $this->assertSame('TUNISA', $rowsByDealer['BANDUNG CELL']['ar']);

        $arStepPerson = fn (string $dealer): ?string => collect($rowsByDealer[$dealer]['steps'])
            ->firstWhere('key', 'cut')['person'] ?? null;

        $this->assertSame('Dewi Ernawati', $arStepPerson('JACK CELL'));
        $this->assertSame('Jenyver Mulidawati', $arStepPerson('RIAU CELL'));
        $this->assertSame('TUNISA', $arStepPerson('BANDUNG CELL'));
    }

    public function test_cv_top_motopad_uses_msi_approval_flow_while_realme_keeps_legacy_flow(): void
    {
        $motopadHeaders = ['X-Company' => 'top', 'X-Area' => 'jabar', 'X-Brand' => 'motopad'];
        $realmeHeaders = ['X-Company' => 'top', 'X-Area' => 'jabar', 'X-Brand' => 'realme'];

        TeamContact::create(['team' => TeamContact::TAX, 'name' => 'Tim Pajak Test', 'whatsapp' => '081200000010', 'is_active' => true]);
        TeamContact::create(['team' => TeamContact::SCM, 'name' => 'Tim SCM Test', 'whatsapp' => '081200000011', 'is_active' => true]);
        TeamContact::create(['team' => TeamContact::SCM_MANAGER, 'name' => 'Manager SCM Test', 'whatsapp' => '081200000012', 'is_active' => true]);
        TeamContact::create(['team' => TeamContact::AP, 'name' => 'Tim AP Test', 'whatsapp' => '081200000013', 'is_active' => true]);
        ArContact::create(['area' => 'nasional', 'name' => 'DINA', 'whatsapp' => '08999395939', 'is_active' => true]);
        ArContact::create(['area' => 'jabar', 'name' => 'KIKI', 'whatsapp' => '081200000014', 'is_active' => true]);

        $motopadRow = $this->dataProgram([
            'brand' => 'motopad',
            'region' => 'JABODETABEK',
            'dealer_name' => 'TOKO MOTOPAD CV TOP',
            'kode_bt' => '320.999',
            'program_name' => 'August 2026 Key Model Sell Through Program',
            'tf_status' => 'POTONG',
            'net_pay' => 977477,
            'tax_notified_at' => now(),
        ], 'dp_motopad_cv_top_flow');

        $realmeRow = $this->dataProgram([
            'brand' => 'realme',
            'region' => 'BIG BANDUNG',
            'dealer_name' => 'TOKO REALME CV TOP',
            'kode_bt' => 'BT09999',
            'program_name' => 'PROGRAM DSA AGUSTUS 2026',
            'net_pay' => 500000,
        ], 'dp_realme_cv_top_legacy');

        // 1. Motopad CV TOP memakai urutan 10 langkah MSI & stages MSI (termasuk tax_rejected, tanpa waiting_telemarketing)
        $motopadRes = $this->getJson('/api/data-program/approval-history', $motopadHeaders)->assertOk();
        $this->assertArrayHasKey('tax_rejected', $motopadRes->json('stages'));
        $this->assertArrayNotHasKey('waiting_telemarketing', $motopadRes->json('stages'));
        $this->assertSame(1, $motopadRes->json('counts.waiting_tax'));

        $motopadItem = $motopadRes->json('data.0');
        $this->assertSame('waiting_tax', $motopadItem['stage']);
        $this->assertSame('Menunggu Tim Pajak', $motopadItem['stage_label']);
        $this->assertSame(
            ['ready', 'approval', 'tax', 'tax_check', 'scm_cut', 'ar', 'cut', 'scm_manager_cut', 'telemarketing_cut', 'ap'],
            array_column($motopadItem['steps'], 'key')
        );
        $this->assertSame('DINA', collect($motopadItem['steps'])->firstWhere('key', 'cut')['person']);

        // 2. Tolak Tim Pajak & ajukan ulang berfungsi pada Motopad CV TOP
        $this->confirm($motopadRow->fresh(), 'pajak', [
            'action' => 'tolak_pajak',
            'alasan_tolak' => 'Nominal PPh tidak sesuai',
        ])->assertOk();
        $this->assertSame(DataProgram::TAX_REJECTED, $motopadRow->fresh()->status_potong_purchase);

        $this->postJson("/api/data-program/{$motopadRow->id}/send-wa-tax", [], $motopadHeaders)->assertOk();
        $this->assertSame('BISA DI POTONG', $motopadRow->fresh()->status_potong_purchase);

        // 3. Tim Pajak menyetujui -> otomatis diteruskan ke SCM & AR (DINA)
        $this->confirm($motopadRow->fresh(), 'pajak', [
            'action' => 'cek_pajak',
            'cek_ppn' => 'OK',
            'cek_pajak_tarif' => '2252',
            'selisih' => '0',
            'note_pph' => 'OK',
        ])->assertOk();
        $this->assertSame('DEALER SETUJU (PROSES AR)', $motopadRow->fresh()->status_potong_ar);

        // 4. AR memotong dengan No. Referensi CN -> otomatis info Manager SCM, Telemarketing, dan Tim AP
        $this->confirm($motopadRow->fresh(), 'ar', [
            'action' => 'potong',
            'no_pembayaran' => 'CN-MOTOPAD-001',
        ])->assertOk();
        $this->assertSame('CN-MOTOPAD-001', $motopadRow->fresh()->msi_no_referensi_cn);
        $this->assertSame('SUDAH POTONG', $motopadRow->fresh()->status_potong_purchase);

        // 5. Realme CV TOP tetap memakai alur lama (stages punya waiting_telemarketing, tidak ada tax_rejected, dan menolak tolak_pajak)
        $realmeRes = $this->getJson('/api/data-program/approval-history', $realmeHeaders)->assertOk();
        $this->assertArrayHasKey('waiting_telemarketing', $realmeRes->json('stages'));
        $this->assertArrayNotHasKey('tax_rejected', $realmeRes->json('stages'));

        $realmeItem = $realmeRes->json('data.0');
        $this->assertContains('telemarketing', array_column($realmeItem['steps'], 'key'));
        $this->assertSame('KIKI', collect($realmeItem['steps'])->firstWhere('key', 'cut')['person']);

        $this->confirm($realmeRow->fresh(), 'pajak', [
            'action' => 'tolak_pajak',
            'alasan_tolak' => 'Seharusnya ditolak 403',
        ])->assertStatus(403);
    }
}
