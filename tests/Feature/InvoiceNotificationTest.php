<?php

namespace Tests\Feature;

use App\Jobs\SendInvoiceBatchJob;
use App\Mail\InvoiceMail;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Draft;
use App\Models\Invoice;
use App\Models\ProgramSubmission;
use App\Models\User;
use App\Models\WhatsAppLog;
use App\Services\DraftImportService;
use App\Services\InvoiceGenerator;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use ZipArchive;

class InvoiceNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // API selain login, form publik & webhook butuh login
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    public function test_import_draft_with_whatsapp_column(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        $headers = [
            'No.', 'Region', 'RSM', 'Dealer Code', 'Kode BT', 'Nama Cust by CSA',
            'Dealer Name', 'Realqty', 'NPWP', 'Nama NPWP', 'Jenis NPWP', 'Jenis Pph',
            'Support Amount', 'Dpp', 'Dpp Lain', 'Ppn', 'Pph', 'Netpay',
            'KODE ITEM', 'NAMA ITEM', 'Alamat', 'Email', 'No WhatsApp', 'Nama Program', 'Periode Program',
            'No CN', 'Tanggal Inv', 'REFNOTE', 'DSA/NPS FL',
        ];
        $sheet->fromArray([$headers], null, 'A1');

        $row1 = [
            '1', 'JABO', 'RSM01', 'DLR001', 'BT01', 'Cust WA',
            'PT Dealer WA', 10, '01.234.567.8-901.000', 'PT Dealer WA', 'BADAN', 'BADAN',
            10000000, 9009009, 8258258, 990991, 180180, 9819820,
            'ITM01', 'Barang Promo', 'Jl. Merdeka No 1', 'dealer@example.com', '081234567890',
            'Program Q1', 'Jan-Mar 2026', 'CN001', '2026-03-01', 'Ref Note', 'DSA',
        ];
        $sheet->fromArray([$row1], null, 'A2');

        $tempPath = tempnam(sys_get_temp_dir(), 'import_test_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        $uploadedFile = new UploadedFile($tempPath, 'test_draft.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        /** @var DraftImportService $importService */
        $importService = app(DraftImportService::class);
        $result = $importService->import($uploadedFile);

        $this->assertEquals(1, $result['success']);
        $this->assertDatabaseHas('drafts', [
            'dealer_code' => 'DLR001',
            'email' => 'dealer@example.com',
            'whatsapp' => '081234567890',
        ]);

        if (file_exists($tempPath)) {
            unlink($tempPath);
        }
    }

    public function test_generate_invoice_copies_whatsapp_from_draft(): void
    {
        $draft = Draft::create([
            'cn_number' => 'CN-NOTIF-001',
            'dealer_code' => 'DLR002',
            'dealer_name' => 'Toko Subur',
            'customer_name' => 'Subur Jaya',
            'support_amount' => 5000000,
            'dpp' => 4504505,
            'dpp_lain' => 0,
            'ppn' => 0,
            'pph' => 112613,
            'netpay' => 4391892,
            'pph_type' => 'PRIBADI',
            'npwp_type' => 'PRIBADI',
            'invoice_type' => 'NPS FL',
            'status' => 'ready',
            'email' => 'subur@example.com',
            'whatsapp' => '08987654321',
        ]);

        /** @var InvoiceGenerator $generator */
        $generator = app(InvoiceGenerator::class);
        $invoice = $generator->generate($draft);

        $this->assertEquals('subur@example.com', $invoice->email);
        $this->assertEquals('08987654321', $invoice->whatsapp);
        $this->assertDatabaseHas('invoices', [
            'id' => $invoice->id,
            'email' => 'subur@example.com',
            'whatsapp' => '08987654321',
        ]);
    }

    public function test_whatsapp_service_formats_phone_numbers(): void
    {
        /** @var WhatsAppService $service */
        $service = app(WhatsAppService::class);

        $this->assertEquals('628123456789', $service->formatPhone('08123456789'));
        $this->assertEquals('628123456789', $service->formatPhone('8123456789'));
        $this->assertEquals('628123456789', $service->formatPhone('+628123456789'));
        $this->assertEquals('628123456789', $service->formatPhone('0812-3456-789'));
        $this->assertEquals('628123456789', $service->formatPhone('628123456789'));
        $this->assertNull($service->formatPhone('123')); // too short
        $this->assertNull($service->formatPhone(null));
    }

    public function test_send_invoice_notification_sends_email_and_whatsapp(): void
    {
        Mail::fake();
        config(['services.wag.public_url' => 'https://cdn.example.com']);
        Http::fake([
            '*/api/v1/messages' => Http::response([
                'data' => [
                    'id' => 'waghub-msg-123',
                    'provider_message_id' => 'prov-456',
                    'status' => 'provider_accepted',
                ],
            ], 201),
        ]);

        $draft = Draft::create([
            'cn_number' => 'CN-NOTIF-002',
            'dealer_code' => 'DLR003',
            'dealer_name' => 'Dealer Sukses',
            'customer_name' => 'Sukses Abadi',
            'support_amount' => 1000000,
            'dpp' => 900901,
            'dpp_lain' => 0,
            'ppn' => 0,
            'pph' => 0,
            'netpay' => 900901,
            'invoice_type' => 'DSA',
            'status' => 'invoiced',
            'email' => 'sukses@example.com',
            'whatsapp' => '081234567890',
        ]);

        $invoice = Invoice::create([
            'invoice_number' => 'INV-2026-TEST01',
            'draft_id' => $draft->id,
            'invoice_type' => 'DSA',
            'dealer_code' => 'DLR003',
            'dealer_name' => 'Dealer Sukses',
            'customer_name' => 'Sukses Abadi',
            'support_amount' => 1000000,
            'dpp' => 900901,
            'dpp_lain' => 0,
            'ppn' => 0,
            'pph' => 0,
            'netpay' => 900901,
            'email' => 'sukses@example.com',
            'whatsapp' => '081234567890',
            'status' => 'generated',
        ]);

        $response = $this->postJson("/api/invoices/{$invoice->id}/send-email", [
            'email' => 'sukses@example.com',
            'whatsapp' => '081234567890',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        // Verify Email Sent
        Mail::assertSent(InvoiceMail::class, function ($mail) {
            return $mail->hasTo('sukses@example.com');
        });

        // Verify HTTP WhatsApp Sent
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/api/v1/messages') &&
                $request['recipient']['value'] === '6281234567890' &&
                $request['message']['type'] === 'document' &&
                ! empty($request['message']['attachment']['url']) &&
                $request['message']['attachment']['mime_type'] === 'application/pdf';
        });

        // Verify Database Updates
        $invoice->refresh();
        $this->assertEquals('sent', $invoice->status);
        $this->assertNotNull($invoice->email_sent_at);
        $this->assertNotNull($invoice->whatsapp_sent_at);

        // Verify Logs
        $this->assertDatabaseHas('email_logs', [
            'invoice_id' => $invoice->id,
            'recipient_email' => 'sukses@example.com',
            'status' => 'sent',
        ]);

        $this->assertDatabaseHas('whatsapp_logs', [
            'invoice_id' => $invoice->id,
            'recipient_phone' => '6281234567890',
            'status' => 'sent',
            'provider_message_id' => 'prov-456',
        ]);
    }

    public function test_batch_send_emails_each_dealer_and_whatsapps_one_zip_of_pdfs_per_region_to_telemarketing(): void
    {
        $this->fakeInvoiceChannels();
        Dealer::create(['kode_bt' => 'BT07238', 'dealer_name' => '6003 MOBILE', 'telemarketing' => 'Tele Bandung', 'telemarketing_phone' => '081111111111']);
        Dealer::create(['kode_bt' => 'BT07184', 'dealer_name' => '888 CELL', 'telemarketing' => 'Tele Cirebon', 'telemarketing_phone' => '082222222222']);
        Dealer::create(['kode_bt' => 'BT06910', 'dealer_name' => 'A1 CELL', 'telemarketing' => 'Tele Cirebon', 'telemarketing_phone' => '0822-2222-2222']);

        $invoices = [
            $this->regionInvoice('BANDUNG', 'BT07238', '6003 MOBILE', 'CN-REG-001', 'mobile6003@example.com'),
            $this->regionInvoice('CIREBON', 'BT07184', '888 CELL', 'CN-REG-002', 'cell888@example.com'),
            $this->regionInvoice('CIREBON', 'BT06910', 'A1 CELL', 'CN-REG-003', 'a1cell@example.com'),
        ];

        $this->postJson('/api/invoices/send-batch', ['ids' => array_map(fn (Invoice $invoice) => $invoice->id, $invoices)])
            ->assertOk()
            ->assertJson(['success' => true, 'sent' => 3, 'failed' => 0]);

        foreach (['mobile6003@example.com', 'cell888@example.com', 'a1cell@example.com'] as $email) {
            Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo($email));
        }

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['recipient']['value'] === '6282222222222'
            && $request['message']['attachment']['filename'] === 'Invoice Region CIREBON.zip'
            && $request['message']['attachment']['mime_type'] === 'application/zip'
            && str_contains($request['message']['text'], 'CN-REG-002')
            && str_contains($request['message']['text'], 'CN-REG-003')
            && ! str_contains($request['message']['text'], 'CN-REG-001')
            && str_contains($request['message']['text'], '/form/realme/jabar'));
        Http::assertSent(fn ($request) => $request['recipient']['value'] === '6281111111111'
            && $request['message']['attachment']['filename'] === 'Invoice Region BANDUNG.zip');

        // The CIREBON ZIP holds a separate one-page PDF per invoice and is downloadable via the public region route
        $cirebonZip = collect(Storage::disk('public')->files('invoices/regions'))->first(fn (string $path) => str_contains($path, 'cirebon'));
        $this->get('/invoices/regions/'.basename($cirebonZip))
            ->assertOk()
            ->assertHeader('content-type', 'application/zip');
        $zipPath = tempnam(sys_get_temp_dir(), 'region_zip');
        file_put_contents($zipPath, Storage::disk('public')->get($cirebonZip));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath));
        $pdfs = collect(range(0, $zip->numFiles - 1))->mapWithKeys(fn (int $index) => [$zip->getNameIndex($index) => $zip->getFromIndex($index)]);
        $zip->close();
        unlink($zipPath);

        $this->assertSame(['CN-REG-002 - 888 CELL - PROGRAM SEPTEMBER 2026.pdf', 'CN-REG-003 - A1 CELL - PROGRAM SEPTEMBER 2026.pdf'], $pdfs->keys()->sort()->values()->all());
        foreach ($pdfs as $pdf) {
            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertSame(1, preg_match_all('#/Type\s*/Page[^s]#', $pdf));
        }

        foreach ($invoices as $invoice) {
            $invoice->refresh();
            $this->assertSame('sent', $invoice->status);
            $this->assertNotNull($invoice->email_sent_at);
            $this->assertNotNull($invoice->whatsapp_sent_at);
        }
        $this->assertDatabaseHas('whatsapp_logs', ['invoice_id' => $invoices[2]->id, 'recipient_phone' => '6282222222222', 'status' => 'sent']);
    }

    public function test_resend_invoice_does_not_duplicate_data_program(): void
    {
        $this->fakeInvoiceChannels();
        Dealer::create(['kode_bt' => 'BT07238', 'dealer_name' => '6003 MOBILE', 'telemarketing_phone' => '081111111111']);
        $invoice = $this->regionInvoice('BANDUNG', 'BT07238', '6003 MOBILE', 'CN-RESEND-001', 'mobile6003@example.com');
        $invoice->update(['status' => 'sent', 'email_sent_at' => now(), 'whatsapp_sent_at' => now()]);

        $initialDataProgramCount = DataProgram::count();

        // Resend single invoice via POST /api/invoices/{id}/send
        $response = $this->postJson("/api/invoices/{$invoice->id}/send", [
            'email' => 'mobile6003@example.com',
            'resend' => true,
        ]);

        $response->assertOk()
            ->assertJson(['success' => true]);

        // Verify DataProgram count did not increase
        $this->assertSame($initialDataProgramCount, DataProgram::count());
        Mail::assertSent(InvoiceMail::class);
    }

    public function test_resend_batch_invoices_with_resend_flag(): void
    {
        $this->fakeInvoiceChannels();
        Dealer::create(['kode_bt' => 'BT07238', 'dealer_name' => '6003 MOBILE', 'telemarketing' => 'Tele Bandung', 'telemarketing_phone' => '081111111111']);
        $invoice = $this->regionInvoice('BANDUNG', 'BT07238', '6003 MOBILE', 'CN-RESEND-002', 'mobile6003@example.com');
        $invoice->update(['status' => 'sent', 'email_sent_at' => now(), 'whatsapp_sent_at' => now()]);

        $initialDataProgramCount = DataProgram::count();

        $response = $this->postJson('/api/invoices/send-batch', [
            'ids' => [$invoice->id],
            'resend' => true,
        ]);

        $response->assertOk()
            ->assertJson(['success' => true, 'sent' => 1]);

        $this->assertSame($initialDataProgramCount, DataProgram::count());
    }

    public function test_an_invoice_whose_draft_has_no_email_goes_to_the_store_email_in_master_dealer(): void
    {
        $this->fakeInvoiceChannels();
        Dealer::create(['kode_bt' => 'BT10240', 'id_realme' => 'DLNV4390', 'dealer_name' => 'MARS CELL CIMAHI', 'email' => 'toko1@example.com; owner1@example.com']);
        Dealer::create(['kode_bt' => 'BT07184', 'dealer_name' => '888 CELL', 'email' => 'master888@example.com']);
        $withoutEmail = $this->regionInvoice('BANDUNG', 'DLNV4390', 'MARS CELL CIMAHI', 'CN-REG-020', '');
        $withEmail = $this->regionInvoice('CIREBON', 'BT07184', '888 CELL', 'CN-REG-021', 'draft888@example.com');

        $this->postJson('/api/invoices/send-batch', ['ids' => [$withoutEmail->id, $withEmail->id]])
            ->assertOk()
            ->assertJson(['success' => true, 'sent' => 2]);

        // Draft kosong: email toko di Master Dealer (semua alamatnya); draft berisi: email draft tetap dipakai
        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('toko1@example.com') && $mail->hasTo('owner1@example.com'));
        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('draft888@example.com'));
        Mail::assertNotSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('master888@example.com'));
        $this->assertSame('toko1@example.com, owner1@example.com', $withoutEmail->refresh()->email);
    }

    public function test_sending_one_invoice_and_its_send_dialog_use_the_master_dealer_email_when_the_draft_has_none(): void
    {
        $this->fakeInvoiceChannels();
        Dealer::create(['kode_bt' => 'BT10240', 'id_realme' => 'DLNV4390', 'dealer_name' => 'MARS CELL CIMAHI', 'email' => 'reza25022003@gmail.com']);
        $invoice = $this->regionInvoice('BANDUNG', 'DLNV4390', 'MARS CELL CIMAHI', 'CN-REG-030', '');
        $invoice->update(['customer_name' => 'CV TOP SELULAR']);

        $this->getJson("/api/invoices/{$invoice->id}")->assertJsonPath('recipient_email', 'reza25022003@gmail.com');
        $this->getJson('/api/invoices')->assertJsonPath('data.0.recipient_email', 'reza25022003@gmail.com');

        $this->postJson("/api/invoices/{$invoice->id}/quick-send-email")->assertOk()->assertJson(['success' => true]);

        Mail::assertSent(InvoiceMail::class, function (InvoiceMail $mail): bool {
            $html = $mail->render();

            return $mail->hasTo('reza25022003@gmail.com')
                && str_contains($html, 'Kepada Yth.<br>MARS CELL CIMAHI,')
                && ! str_contains($html, 'Kepada Yth.<br>CV TOP SELULAR,');
        });
        $this->assertDatabaseHas('email_logs', ['invoice_id' => $invoice->id, 'recipient_email' => 'reza25022003@gmail.com', 'status' => 'sent']);
    }

    public function test_remind_upload_single_sends_whatsapp_to_telemarketing(): void
    {
        $this->fakeInvoiceChannels();
        Dealer::create(['kode_bt' => 'BT07238', 'dealer_name' => '6003 MOBILE', 'telemarketing' => 'Tele Bandung', 'telemarketing_phone' => '081111111111']);
        $invoice = $this->regionInvoice('BANDUNG', 'BT07238', '6003 MOBILE', 'CN-REMIND-001', 'mobile6003@example.com');

        $response = $this->postJson("/api/invoices/{$invoice->id}/remind-upload");

        $response->assertOk()
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/v1/messages')
            && $request['recipient']['value'] === '6281111111111'
            && str_contains($request['message']['text'], 'BELUM DI-UPLOAD'));
    }

    public function test_remind_upload_batch_sends_grouped_whatsapp_per_region(): void
    {
        $this->fakeInvoiceChannels();
        Dealer::create(['kode_bt' => 'BT07238', 'dealer_name' => '6003 MOBILE', 'telemarketing' => 'Tele Bandung', 'telemarketing_phone' => '081111111111']);
        $invoice1 = $this->regionInvoice('BANDUNG', 'BT07238', '6003 MOBILE', 'CN-REMIND-002', 'mobile6003@example.com');
        $invoice2 = $this->regionInvoice('BANDUNG', 'BT07238', '6003 MOBILE', 'CN-REMIND-003', 'mobile6003@example.com');

        $response = $this->postJson('/api/invoices/remind-upload-batch', [
            'ids' => [$invoice1->id, $invoice2->id],
        ]);

        $response->assertOk()
            ->assertJson(['success' => true, 'sent' => 2]);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/v1/messages')
            && $request['recipient']['value'] === '6281111111111'
            && str_contains($request['message']['text'], 'BELUM DI-UPLOAD')
            && str_contains($request['message']['text'], 'CN-REMIND-002')
            && str_contains($request['message']['text'], 'CN-REMIND-003'));
    }

    public function test_region_whatsapp_attachment_uses_a_public_mirror_when_the_app_is_opened_over_wifi(): void
    {
        $this->fakeInvoiceChannels();
        config(['services.wag.public_url' => 'http://127.0.0.1:8000', 'app.url' => 'http://localhost:8000']);
        Http::fake(['litterbox.catbox.moe/*' => Http::response('https://litter.catbox.moe/abc123.pdf')]);
        Dealer::create(['kode_bt' => 'BT07238', 'dealer_name' => '6003 MOBILE', 'telemarketing' => 'Tele Bandung', 'telemarketing_phone' => '081111111111']);
        $invoice = $this->regionInvoice('BANDUNG', 'BT07238', '6003 MOBILE', 'CN-REG-010', 'mobile6003@example.com');

        // Opened from another device on the same Wi-Fi: the request host is the laptop's private IP
        $this->postJson('http://192.168.30.254:8000/api/invoices/send-batch', ['ids' => [$invoice->id]])
            ->assertOk()
            ->assertJson(['success' => true, 'sent' => 1]);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/v1/messages')
            && $request['message']['attachment']['url'] === 'https://litter.catbox.moe/abc123.pdf');
    }

    public function test_batch_send_reports_an_invoice_whose_store_has_no_telemarketing_number(): void
    {
        $this->fakeInvoiceChannels();
        Dealer::create(['kode_bt' => 'BT07238', 'dealer_name' => '6003 MOBILE']);
        $invoice = $this->regionInvoice('BANDUNG', 'BT07238', '6003 MOBILE', 'CN-REG-009', 'mobile6003@example.com');

        $this->postJson('/api/invoices/send-batch', ['ids' => [$invoice->id]])
            ->assertOk()
            ->assertJson(['success' => true, 'sent' => 1])
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Nomor WA telemarketing belum ada di Master Dealer untuk invoice: CN-REG-009'));

        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('mobile6003@example.com'));
        Http::assertNothingSent();
        $this->assertNull($invoice->refresh()->whatsapp_sent_at);
    }

    /**
     * Fake the mailer, the public disk and the WhatsApp gateway (no other outgoing request allowed).
     */
    private function fakeInvoiceChannels(): void
    {
        Mail::fake();
        Storage::fake('public');
        config(['services.wag.token' => 'test-token', 'services.wag.public_url' => 'https://cdn.example.com']);
        Http::preventStrayRequests();
        Http::fake(['*/api/v1/messages' => Http::response(['data' => ['id' => 'waghub-msg-1', 'provider_message_id' => 'prov-1']], 201)]);
    }

    /**
     * A generated invoice from a draft row with its region, kode BT and dealer email (as in the draft file).
     */
    private function regionInvoice(string $region, string $kodeBt, string $dealerName, string $invoiceNumber, string $email): Invoice
    {
        $amounts = ['support_amount' => 1000000, 'dpp' => 900901, 'dpp_lain' => 0, 'ppn' => 0, 'pph' => 22523, 'netpay' => 878378];

        $draft = Draft::create([
            ...$amounts,
            'region' => $region,
            'kode_bt' => $kodeBt,
            'dealer_name' => $dealerName,
            'customer_name' => $dealerName,
            'cn_number' => $invoiceNumber,
            'invoice_type' => 'NPS FL',
            'status' => 'invoiced',
            'email' => $email,
        ]);

        return Invoice::create([
            ...$amounts,
            'invoice_number' => $invoiceNumber,
            'draft_id' => $draft->id,
            'invoice_type' => 'NPS FL',
            'dealer_code' => $kodeBt,
            'dealer_name' => $dealerName,
            'customer_name' => $dealerName,
            'program_name' => 'PROGRAM SEPTEMBER 2026',
            'email' => $email,
            'status' => 'generated',
        ]);
    }

    public function test_filter_invoices_by_upload_status(): void
    {
        $invUploaded = $this->regionInvoice('BANDUNG', 'BT0991', 'TOKO UPLOADED', 'INV-UPL-001', 'toko1@example.com');
        $invNotUploaded = $this->regionInvoice('BANDUNG', 'BT0992', 'TOKO NOT UPLOADED', 'INV-NOT-002', 'toko2@example.com');

        // Create matching submission for $invUploaded
        ProgramSubmission::create([
            'id_real' => 'BT0991',
            'dealer_name' => 'TOKO UPLOADED',
            'program_name' => 'PROGRAM SEPTEMBER 2026',
            'credit_note_url' => 'https://drive.google.com/file/d/test_cn_inv',
            'row_hash' => 'hash_inv_test_sub',
        ]);

        // 1. Filter: uploaded
        $resUploaded = $this->getJson('/api/invoices?upload_status=uploaded');
        $resUploaded->assertOk();
        $itemsUploaded = collect($resUploaded->json('data'))->pluck('invoice_number')->all();
        $this->assertContains('INV-UPL-001', $itemsUploaded);
        $this->assertNotContains('INV-NOT-002', $itemsUploaded);

        // 2. Filter: unuploaded
        $resUnuploaded = $this->getJson('/api/invoices?upload_status=unuploaded');
        $resUnuploaded->assertOk();
        $itemsUnuploaded = collect($resUnuploaded->json('data'))->pluck('invoice_number')->all();
        $this->assertNotContains('INV-UPL-001', $itemsUnuploaded);
        $this->assertContains('INV-NOT-002', $itemsUnuploaded);

        // 3. Filter: all
        $resAll = $this->getJson('/api/invoices');
        $resAll->assertOk();
        $itemsAll = collect($resAll->json('data'))->pluck('invoice_number')->all();
        $this->assertContains('INV-UPL-001', $itemsAll);
        $this->assertContains('INV-NOT-002', $itemsAll);
    }

    public function test_whatsapp_logs_can_be_listed_checked_and_updated_via_webhook(): void
    {
        config(['services.wag.token' => 'test-token', 'services.wag.url' => 'https://waghub.mekayastudio.com']);
        Http::preventStrayRequests();
        Http::fake([
            'https://waghub.mekayastudio.com/api/v1/messages/msg-wa-1' => Http::response([
                'data' => [
                    'id' => 'msg-wa-1',
                    'status' => 'delivered',
                    'provider_message_id' => 'wamid.12345',
                ],
            ], 200),
            'https://waghub.mekayastudio.com/api/v1/messages/msg-wa-2' => Http::response([
                'data' => [
                    'id' => 'msg-wa-2',
                    'status' => 'failed',
                    'error_message' => '404 downloading attachment',
                ],
            ], 200),
        ]);

        $invoice = $this->regionInvoice('SUMATERA SELATAN', '028.061', 'RULLY CELL', '2611000386', 'rully@example.com');

        $deliveredLog = WhatsAppLog::create([
            'invoice_id' => $invoice->id,
            'invoice_number' => '2611000386',
            'recipient_phone' => '6285117763913',
            'status' => 'sent',
            'provider_status' => 'queued',
            'message_id' => 'msg-wa-1',
            'provider_message_id' => 'msg-wa-1',
        ]);

        $failedLog = WhatsAppLog::create([
            'invoice_id' => $invoice->id,
            'invoice_number' => '2611000386',
            'recipient_phone' => '6281224290502',
            'status' => 'sent',
            'provider_status' => 'queued',
            'message_id' => 'msg-wa-2',
            'provider_message_id' => 'msg-wa-2',
        ]);

        // List & search by dealer name
        $this->getJson('/api/whatsapp-logs?search=RULLY')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // Check single log status -> delivered
        $this->postJson("/api/whatsapp-logs/{$deliveredLog->id}/check-status")
            ->assertOk()
            ->assertJsonPath('data.provider_status', 'delivered')
            ->assertJsonPath('data.provider_message_id', 'wamid.12345');

        $this->assertNotNull($deliveredLog->fresh()->delivered_at);

        // Batch check updates background failure from gateway
        $this->postJson('/api/whatsapp-logs/check-status', ['ids' => [$failedLog->id]])
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $failedLog->refresh();
        $this->assertSame('failed', $failedLog->status);
        $this->assertSame('failed', $failedLog->provider_status);
        $this->assertSame('404 downloading attachment', $failedLog->provider_error);

        // Filter by provider_status=delivered returns only deliveredLog
        $this->getJson('/api/whatsapp-logs?status=delivered')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $deliveredLog->id);

        // Webhook updates delivered -> read
        $this->postJson('/api/webhooks/whatsapp-status', [
            'id' => 'msg-wa-1',
            'status' => 'read',
        ])->assertOk()->assertJson(['success' => true, 'updated' => 1]);

        $this->assertSame('read', $deliveredLog->fresh()->provider_status);
    }

    public function test_async_batch_send_runs_in_background_reports_status_and_blocks_duplicate_runs(): void
    {
        $this->fakeInvoiceChannels();
        Cache::forget(SendInvoiceBatchJob::statusKey('jabar', 'realme'));

        Dealer::create(['kode_bt' => 'BT07238', 'dealer_name' => '6003 MOBILE', 'telemarketing' => 'Tele Bandung', 'telemarketing_phone' => '081111111111']);
        Dealer::create(['kode_bt' => 'BT07184', 'dealer_name' => '888 CELL', 'telemarketing' => 'Tele Cirebon', 'telemarketing_phone' => '082222222222']);

        $inv1 = $this->regionInvoice('BANDUNG', 'BT07238', '6003 MOBILE', 'CN-ASYNC-001', 'mobile6003@example.com');
        $inv2 = $this->regionInvoice('CIREBON', 'BT07184', '888 CELL', 'CN-ASYNC-002', 'cell888@example.com');

        $this->postJson('/api/invoices/send-batch', [
            'ids' => [$inv1->id, $inv2->id],
            'async' => true,
        ])
            ->assertAccepted()
            ->assertJsonPath('queued', true)
            ->assertJsonPath('status.state', 'done')
            ->assertJsonPath('status.result.sent', 2)
            ->assertJsonPath('status.result.failed', 0);

        $this->getJson('/api/invoices/send-status')
            ->assertOk()
            ->assertJsonPath('status.state', 'done')
            ->assertJsonPath('status.result.sent', 2);

        $inv1->refresh();
        $inv2->refresh();
        $this->assertSame('sent', $inv1->status);
        $this->assertNotNull($inv1->email_sent_at);
        $this->assertNotNull($inv1->whatsapp_sent_at);
        $this->assertSame('sent', $inv2->status);
        $this->assertNotNull($inv2->email_sent_at);
        $this->assertNotNull($inv2->whatsapp_sent_at);

        // Concurrent batch send while another job is running returns 409 Conflict instead of double-sending
        Cache::forever(SendInvoiceBatchJob::statusKey('jabar', 'realme'), [
            'state' => 'running',
            'total' => 65,
            'job' => 'active-job-token',
            'updated_at' => now()->toIso8601String(),
        ]);

        $inv3 = $this->regionInvoice('BANDUNG', 'BT07238', '6003 MOBILE', 'CN-ASYNC-003', 'mobile6003@example.com');

        $this->postJson('/api/invoices/send-batch', [
            'ids' => [$inv3->id],
            'async' => true,
        ])
            ->assertStatus(409)
            ->assertJsonPath('status.state', 'running');

        // Clearing active status allows quick-send-all async to process remaining unsent invoice
        Cache::forget(SendInvoiceBatchJob::statusKey('jabar', 'realme'));

        $this->postJson('/api/invoices/quick-send-all', ['async' => true])
            ->assertAccepted()
            ->assertJsonPath('queued', true)
            ->assertJsonPath('status.state', 'done')
            ->assertJsonPath('status.result.sent', 1);

        $this->assertSame('sent', $inv3->refresh()->status);
    }

    public function test_region_invoice_and_reminder_whatsapp_messages_include_program_name(): void
    {
        $service = app(WhatsAppService::class);

        $invWithProgram = $this->regionInvoice('SUMATERA BAG. UTARA', 'BT10377', 'DEA STAR PONSEL', 'MOTOPAD/XII/2026/0108', 'dea@example.com');
        $invWithProgram->update(['program_name' => 'PROGRAM INSENTIF FL (SELL OUT) MOTOPAD NOVEMBER 2026']);

        $invFromDraftProgram = $this->regionInvoice('BIG BANDUNG', 'BT07238', '6003 MOBILE', 'CN-REALME-001', 'mobile@example.com');
        $invFromDraftProgram->draft()->update(['program_name' => 'PROGRAM DSA DESEMBER 2026']);
        $invFromDraftProgram->update(['program_name' => null]);
        $invFromDraftProgram->load('draft');

        $regionMessage = $service->buildRegionInvoiceMessage(
            'SUMATERA BAG. UTARA',
            'SUBUR SIMANULLANG',
            collect([$invWithProgram, $invFromDraftProgram]),
            'https://staging-scm-customer.oceanspace.co.id/invoices/regions/test.zip',
        );

        $this->assertStringContainsString("Kepada Yth. SUBUR SIMANULLANG\n  PROGRAM INSENTIF FL (SELL OUT) MOTOPAD NOVEMBER 2026\n  PROGRAM DSA DESEMBER 2026\n\n1. MOTOPAD/XII/2026/0108 · DEA STAR PONSEL ·", $regionMessage);
        $this->assertSame(1, substr_count($regionMessage, 'PROGRAM INSENTIF FL (SELL OUT) MOTOPAD NOVEMBER 2026'));
        $this->assertSame(1, substr_count($regionMessage, 'PROGRAM DSA DESEMBER 2026'));
        $this->assertStringNotContainsString('Program:', $regionMessage);

        $reminderMessage = $service->buildRegionUploadReminderMessage(
            'SUMATERA BAG. UTARA',
            'SUBUR SIMANULLANG',
            collect([$invWithProgram, $invFromDraftProgram]),
            'https://staging-scm-customer.oceanspace.co.id/form/motopad',
        );

        $this->assertStringContainsString("\n  PROGRAM INSENTIF FL (SELL OUT) MOTOPAD NOVEMBER 2026\n  PROGRAM DSA DESEMBER 2026\n\n1. MOTOPAD/XII/2026/0108", $reminderMessage);
        $this->assertSame(1, substr_count($reminderMessage, 'PROGRAM INSENTIF FL (SELL OUT) MOTOPAD NOVEMBER 2026'));
        $this->assertStringNotContainsString('Program:', $reminderMessage);
    }

    public function test_large_region_invoice_whatsapp_caption_fits_within_950_chars_and_preserves_zip_and_upload_links(): void
    {
        $service = app(WhatsAppService::class);
        $zipUrl = 'https://scm-customer.oceanspace.co.id/invoices/regions/20261226-130937-jawa-tengah-abc123.zip';

        // 1. 12 invoice Motopad dengan program yang sama -> program tampil sekali di header, link ZIP & /form/motopad tetap utuh
        $sameProgramInvoices = collect();
        for ($i = 1; $i <= 12; $i++) {
            $inv = $this->regionInvoice('JAWA TENGAH', sprintf('BT%05d', $i), sprintf('TOKO PANJANG SEKALI SEMARANG %02d', $i), sprintf('26120003%02d', $i), "jateng{$i}@example.com");
            $inv->update([
                'brand' => 'motopad',
                'program_name' => 'PROGRAM INSENTIF FL (SELL OUT) MOTOPAD NOVEMBER 2026',
            ]);
            $sameProgramInvoices->push($inv->fresh('draft'));
        }

        $sameProgramMessage = $service->buildRegionInvoiceMessage('JAWA TENGAH', 'SEPTO ANDI PURNOMO', $sameProgramInvoices, $zipUrl);

        $this->assertLessThanOrEqual(WhatsAppService::MAX_DOCUMENT_CAPTION_LENGTH, mb_strlen($sameProgramMessage));
        $this->assertSame(1, substr_count($sameProgramMessage, 'PROGRAM INSENTIF FL (SELL OUT) MOTOPAD NOVEMBER 2026'));
        $this->assertStringContainsString($zipUrl, $sameProgramMessage);
        $this->assertStringContainsString('/form/motopad', $sameProgramMessage);
        $this->assertStringContainsString('invoice lainnya (lihat ZIP).', $sameProgramMessage);
        $this->assertStringNotContainsString('Program:', $sameProgramMessage);

        // 2. 10 invoice dengan program berbeda-beda -> caption tetap <= 950 karakter dan link ZIP + form upload tetap utuh
        $mixedProgramInvoices = collect();
        for ($i = 1; $i <= 10; $i++) {
            $inv = $this->regionInvoice('JAWA TIMUR', sprintf('BT9%04d', $i), sprintf('CV GRAND PRATAMA COMMUNICATION %02d', $i), sprintf('26120009%02d', $i), "jatim{$i}@example.com");
            $inv->update([
                'brand' => 'motopad',
                'program_name' => "PROGRAM INSENTIF SELL OUT BATCH {$i} NOVEMBER 2026",
            ]);
            $mixedProgramInvoices->push($inv->fresh('draft'));
        }

        $mixedMessage = $service->buildRegionInvoiceMessage('JAWA TIMUR', 'SURYO DANU KUSUMA', $mixedProgramInvoices, $zipUrl);

        $this->assertLessThanOrEqual(WhatsAppService::MAX_DOCUMENT_CAPTION_LENGTH, mb_strlen($mixedMessage));
        $this->assertStringContainsString($zipUrl, $mixedMessage);
        $this->assertStringContainsString('/form/motopad', $mixedMessage);
        $this->assertStringContainsString('invoice lainnya (lihat ZIP).', $mixedMessage);

        // 3. Single invoice dengan nama program sangat panjang -> link upload tetap utuh di bawah 950 karakter
        $longProgramInvoice = $this->regionInvoice('JAWA TENGAH', 'BT88888', 'DEALER SUPER PANJANG SEKALI', '2612000999', 'long@example.com');
        $longProgramInvoice->update([
            'brand' => 'motopad',
            'program_name' => str_repeat('PROGRAM INSENTIF FL SELL OUT MOTOPAD ', 12),
        ]);
        $singleMessage = $service->buildInvoiceMessage($longProgramInvoice->fresh('draft'), $zipUrl);
        $this->assertLessThanOrEqual(WhatsAppService::MAX_DOCUMENT_CAPTION_LENGTH, mb_strlen($singleMessage));
        $this->assertStringContainsString('/form/motopad', $singleMessage);
    }

    public function test_index_returns_all_matching_ids_across_pages_and_quick_send_all_respects_filters_for_cv_top_realme_and_motopad(): void
    {
        $this->fakeInvoiceChannels();

        // CV TOP Realme: 4 invoice dengan per_page=2 (2 halaman), 1 sudah terkirim, 1 beda program
        Dealer::create(['brand' => '', 'kode_bt' => 'BT-R1', 'dealer_name' => 'TOKO REALME', 'telemarketing' => 'Tele Jabar', 'telemarketing_phone' => '081111111111']);
        $realmeProgramAIds = [];
        for ($i = 1; $i <= 3; $i++) {
            $inv = $this->regionInvoice('BIG BANDUNG', 'BT-R1', 'TOKO REALME', sprintf('INV-RLM-%03d', $i), "realme{$i}@example.com");
            $inv->update(['program_name' => 'PROGRAM REALME A']);
            $realmeProgramAIds[] = $inv->id;
        }
        // Tandai 1 invoice sudah terkirim
        Invoice::whereKey($realmeProgramAIds[0])->update([
            'status' => 'sent',
            'email_sent_at' => now(),
            'whatsapp_sent_at' => now(),
        ]);
        $realmeOther = $this->regionInvoice('BIG BANDUNG', 'BT-R1', 'TOKO REALME', 'INV-RLM-999', 'realme999@example.com');
        $realmeOther->update(['program_name' => 'PROGRAM REALME B']);

        $listRealme = $this->getJson('/api/invoices?per_page=2', ['X-Company' => 'top', 'X-Brand' => 'realme', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonCount(4, 'matching_ids')
            ->assertJsonCount(3, 'unsent_ids')
            ->assertJsonCount(1, 'sent_ids')
            ->assertJsonPath('unsent_count', 3);

        $this->assertCount(4, $listRealme->json('unuploaded_ids'));

        // quick-send-all dengan filter program mengirim semua 2 unsent PROGRAM REALME A lintas halaman, tanpa menyentuh PROGRAM REALME B
        Cache::forget(SendInvoiceBatchJob::statusKey('jabar', 'realme', 1));
        $this->postJson('/api/invoices/quick-send-all', [
            'program' => 'PROGRAM REALME A',
            'async' => true,
        ], ['X-Company' => 'top', 'X-Brand' => 'realme', 'X-Area' => 'jabar'])
            ->assertAccepted()
            ->assertJsonPath('status.state', 'done')
            ->assertJsonPath('status.result.sent', 2);

        $this->assertSame('generated', $realmeOther->refresh()->status);
        $this->assertSame(3, Invoice::where('program_name', 'PROGRAM REALME A')->where('status', 'sent')->count());

        // CV TOP Motopad: 3 invoice dengan per_page=2 (2 halaman) -> semua 3 bisa dipilih & dikirim sekaligus
        Dealer::create(['brand' => 'motopad', 'kode_bt' => 'BT10418', 'dealer_name' => 'TEXAS CELL MEULABOH', 'region' => 'SUMATERA BAG. UTARA', 'telemarketing' => 'SUBUR', 'telemarketing_phone' => '082222222222']);
        for ($i = 1; $i <= 3; $i++) {
            $draft = Draft::create([
                'brand' => 'motopad',
                'area' => 'jabar',
                'region' => 'SUMATERA BAG. UTARA',
                'kode_bt' => 'BT10418',
                'dealer_code' => 'BT10418',
                'dealer_name' => 'TEXAS CELL MEULABOH',
                'customer_name' => 'CV TOP SELULAR',
                'cn_number' => sprintf('26110003%02d', $i),
                'invoice_type' => 'REGULAR',
                'program_name' => 'PROGRAM INSENTIF FL (SELL OUT) MOTOPAD',
                'support_amount' => 100000,
                'dpp' => 90090,
                'dpp_lain' => 0,
                'ppn' => 0,
                'pph' => 2252,
                'netpay' => 87838,
                'status' => 'invoiced',
                'email' => "motopad{$i}@example.com",
            ]);
            Invoice::create([
                'brand' => 'motopad',
                'area' => 'jabar',
                'draft_id' => $draft->id,
                'invoice_number' => sprintf('26110003%02d', $i),
                'invoice_type' => 'REGULAR',
                'dealer_code' => 'BT10418',
                'dealer_name' => 'TEXAS CELL MEULABOH',
                'customer_name' => 'CV TOP SELULAR',
                'program_name' => 'PROGRAM INSENTIF FL (SELL OUT) MOTOPAD',
                'support_amount' => 100000,
                'dpp' => 90090,
                'dpp_lain' => 0,
                'ppn' => 0,
                'pph' => 2252,
                'netpay' => 87838,
                'email' => "motopad{$i}@example.com",
                'status' => 'generated',
            ]);
        }

        $this->getJson('/api/invoices?per_page=2', ['X-Company' => 'top', 'X-Brand' => 'motopad', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonCount(3, 'matching_ids')
            ->assertJsonCount(3, 'unsent_ids')
            ->assertJsonPath('unsent_count', 3);

        Cache::forget(SendInvoiceBatchJob::statusKey('jabar', 'motopad', 1));
        $this->postJson('/api/invoices/quick-send-all', [
            'async' => true,
        ], ['X-Company' => 'top', 'X-Brand' => 'motopad', 'X-Area' => 'jabar'])
            ->assertAccepted()
            ->assertJsonPath('status.state', 'done')
            ->assertJsonPath('status.result.sent', 3);

        $this->assertSame(3, Invoice::withoutGlobalScopes(['area', 'brand'])->where('brand', 'motopad')->where('status', 'sent')->count());
    }
}
