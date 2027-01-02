<?php

namespace Tests\Feature;

use App\Console\Commands\AutoAnalyzeProgramAiCommand;
use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\ProgramSubmission;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\DocumentAnalysisService;
use App\Services\ProgramSubmissionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class ProgramSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_list_program_submissions_with_filtering(): void
    {
        $user = User::factory()->create();

        ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11 2021 Series',
            'sales_name' => 'M RISWAN',
            'credit_note_url' => 'https://drive.google.com/open?id=123',
            'agreement_url' => 'https://drive.google.com/open?id=456',
            'tax_invoice_url' => 'https://drive.google.com/open?id=789',
            'row_hash' => 'hash_test_1',
        ]);

        ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 14:02:11',
            'region' => 'BIG BANDUNG',
            'id_real' => 'IDME00575',
            'dealer_name' => 'Samudra Komunika',
            'program_name' => 'Refund Realme 9 4G Series',
            'sales_name' => 'SANDY ARJAYAN',
            'row_hash' => 'hash_test_2',
        ]);

        // 1. Fetch all
        $response = $this->actingAs($user)->getJson('/api/program-submissions');
        $response->assertStatus(200);
        $response->assertJsonPath('total_submissions', 2);
        $this->assertCount(2, $response->json('submissions.data'));

        // 2. Filter by region
        $response = $this->actingAs($user)->getJson('/api/program-submissions?region=BIG+KARAWANG');
        $response->assertStatus(200);
        $this->assertCount(1, $response->json('submissions.data'));
        $this->assertEquals('Abadi Cell', $response->json('submissions.data.0.dealer_name'));

        // 3. Search by dealer name
        $response = $this->actingAs($user)->getJson('/api/program-submissions?search=Samudra');
        $response->assertStatus(200);
        $this->assertCount(1, $response->json('submissions.data'));
        $this->assertEquals('Samudra Komunika', $response->json('submissions.data.0.dealer_name'));

        // 4. Check programs dropdown list in response
        $this->assertContains('Program SO C11 2021 Series', $response->json('programs'));
        $this->assertContains('Refund Realme 9 4G Series', $response->json('programs'));

        // 5. Filter by program name
        $response = $this->actingAs($user)->getJson('/api/program-submissions?program='.urlencode('Program SO C11 2021 Series'));
        $response->assertStatus(200);
        $this->assertCount(1, $response->json('submissions.data'));
        $this->assertEquals('Program SO C11 2021 Series', $response->json('submissions.data.0.program_name'));
        $this->assertEquals('Abadi Cell', $response->json('submissions.data.0.dealer_name'));
    }

    public function test_can_receive_webhook_from_google_form(): void
    {
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'is_complete' => true,
                                'cek_dokumen' => 'LENGKAP',
                                'status_potong_purchase' => 'BISA DI POTONG',
                                'keterangan' => 'Semua dokumen lengkap',
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $payload = [
            'namedValues' => [
                'Timestamp' => ['10/10/2022 12:48:07'],
                'REGION' => ['BIG KARAWANG'],
                'ID REAL' => ['IDME00567'],
                'NAMA DEALER' => ['K Cell'],
                'NAMA PROGRAM' => ['Refund C30 Series Periode 16'],
                'NAMA SALES' => ['M RISWAN'],
                'DOKUMEN CREDIT NOTE' => ['https://drive.google.com/open?id=test_cn'],
                'AGREEMENT' => ['https://drive.google.com/open?id=test_agr'],
                'FAKTUR PAJAK' => ['https://drive.google.com/open?id=test_tax'],
            ],
        ];

        $response = $this->postJson('/api/webhooks/form-program', $payload);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $this->assertDatabaseHas('program_submissions', [
            'id_real' => 'IDME00567',
            'dealer_name' => 'K Cell',
            'region' => 'BIG KARAWANG',
            'cek_dokumen' => 'LENGKAP',
            'status_potong_purchase' => 'BISA DI POTONG',
        ]);
    }

    public function test_service_can_process_sheet_rows(): void
    {
        $service = app(ProgramSubmissionService::class);

        $rows = [
            ['Timestamp', 'REGION', 'ID REAL', 'NAMA DEALER', 'NAMA PROGRAM', 'NAMA SALES', 'DOKUMEN CREDIT NOTE', 'AGREEMENT', 'FAKTUR PAJAK'],
            ['10/10/2022 12:35:41', 'BIG KARAWANG', 'IDME00652', 'Abadi Cell', 'Program SO C11', 'M RISWAN', 'https://drive.google.com/cn1', 'https://drive.google.com/agr1', 'https://drive.google.com/tax1'],
            ['10/10/2022 12:38:05', 'BIG KARAWANG', 'IDME01412', 'DMS Cell', 'Refund C30', 'M RISWAN', 'https://drive.google.com/cn2', 'https://drive.google.com/agr2', null],
        ];

        $result = $service->processSheetRows($rows);

        $this->assertEquals(2, $result['total_rows']);
        $this->assertEquals(2, $result['new_count']);
        $this->assertDatabaseCount('program_submissions', 2);

        $first = ProgramSubmission::where('id_real', 'IDME00652')->first();
        $this->assertNotNull($first);
        $this->assertEquals('Abadi Cell', $first->dealer_name);
        $this->assertEquals('https://drive.google.com/cn1', $first->credit_note_url);
    }

    public function test_can_save_webapp_url_config(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/program-submissions/config', [
            'url' => 'https://script.google.com/macros/s/test_token/exec',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $service = app(ProgramSubmissionService::class);
        $this->assertEquals('https://script.google.com/macros/s/test_token/exec', $service->getWebAppUrl());
    }

    public function test_can_update_manual_tracking_columns_and_status_potong(): void
    {
        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11 2021 Series',
            'sales_name' => 'M RISWAN',
            'row_hash' => 'hash_test_update',
        ]);

        $payload = [
            'no_po_sj' => 'PO/2026/09/001',
            'no_transaksi' => 'TRX-998822',
            'tgl_input' => '16/09/2026',
            'tgl_share_cn' => '16/09/2026',
            'lama_pending' => '2',
            'keterangan' => 'Menunggu faktur pajak',
            'cek_dokumen' => 'AGR SUDAH ADA',
            'status_potong_purchase' => 'SUDAH POTONG',
            'status_potong_ar' => 'DONE',
            'tgl_potong_tf' => '16/09/2026',
        ];

        $response = $this->actingAs($user)->patchJson("/api/program-submissions/{$submission->id}", $payload);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $this->assertDatabaseHas('program_submissions', [
            'id' => $submission->id,
            'no_po_sj' => 'PO/2026/09/001',
            'no_transaksi' => 'TRX-998822',
            'status_potong_purchase' => 'SUDAH POTONG',
            'cek_dokumen' => 'AGR SUDAH ADA',
        ]);
    }

    public function test_can_filter_by_status_purchase(): void
    {
        $user = User::factory()->create();

        ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'dealer_name' => 'Toko 1',
            'status_potong_purchase' => 'BELUM BISA POTONG',
            'row_hash' => 'hash_f_1',
        ]);

        ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'dealer_name' => 'Toko 2',
            'status_potong_purchase' => 'SUDAH POTONG',
            'row_hash' => 'hash_f_2',
        ]);

        $response = $this->actingAs($user)->getJson('/api/program-submissions?status_purchase=SUDAH+POTONG');
        $response->assertStatus(200);
        $this->assertCount(1, $response->json('submissions.data'));
        $this->assertEquals('Toko 2', $response->json('submissions.data.0.dealer_name'));
    }

    public function test_can_filter_by_keterangan(): void
    {
        $user = User::factory()->create();

        ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'dealer_name' => 'Toko 30 Plus',
            'keterangan' => 'LEBIH DARI 30 HARI',
            'row_hash' => 'hash_k_1',
        ]);

        ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'dealer_name' => 'Toko 30 Minus',
            'keterangan' => 'KURANG DARI 30 HARI',
            'row_hash' => 'hash_k_2',
        ]);

        $response = $this->actingAs($user)->getJson('/api/program-submissions?keterangan=LEBIH+DARI+30+HARI');
        $response->assertStatus(200);
        $this->assertCount(1, $response->json('submissions.data'));
        $this->assertEquals('Toko 30 Plus', $response->json('submissions.data.0.dealer_name'));
        $this->assertContains('LEBIH DARI 30 HARI', $response->json('keterangan_options'));
    }

    public function test_can_analyze_submission_with_ai(): void
    {
        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'dealer_name' => 'Complete Dealer Cell',
            'credit_note_url' => 'https://drive.google.com/cn1',
            'agreement_url' => 'https://drive.google.com/agr1',
            'tax_invoice_url' => 'https://drive.google.com/faktur1',
            'row_hash' => 'hash_complete_test',
        ]);

        Http::fake([
            '*/chat/completions' => Http::response([
                'id' => 'chatcmpl-test-123',
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'is_complete' => true,
                                'cek_dokumen' => 'LENGKAP',
                                'status_potong_purchase' => 'BISA DI POTONG',
                                'keterangan' => 'Semua dokumen (Credit Note, Agreement, dan Faktur Pajak) lengkap dan siap diproses potong.',
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson("/api/program-submissions/{$submission->id}/analyze-ai");
        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'cek_dokumen' => 'LENGKAP',
                'status_potong_purchase' => 'BISA DI POTONG',
            ],
        ]);

        $this->assertDatabaseHas('program_submissions', [
            'id' => $submission->id,
            'cek_dokumen' => 'LENGKAP',
            'status_potong_purchase' => 'BISA DI POTONG',
        ]);
    }

    public function test_can_analyze_submission_with_missing_docs_ai(): void
    {
        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'PT Incomplete Dealer',
            'ppn' => 50000,
            'credit_note_url' => 'https://drive.google.com/cn1',
            'agreement_url' => '',
            'tax_invoice_url' => '',
            'row_hash' => 'hash_incomplete_test',
        ]);

        Http::fake([
            '*/chat/completions' => Http::response([
                'id' => 'chatcmpl-test-456',
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'is_complete' => false,
                                'cek_dokumen' => 'AGR & FAKTUR BELUM ADA',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'keterangan' => 'Dokumen Agreement dan Faktur Pajak belum diunggah.',
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson("/api/program-submissions/{$submission->id}/analyze-ai");
        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'cek_dokumen' => 'FAKTUR BELUM ADA',
                'status_potong_purchase' => 'BELUM BISA POTONG',
            ],
        ]);

        $this->assertDatabaseHas('program_submissions', [
            'id' => $submission->id,
            'cek_dokumen' => 'FAKTUR BELUM ADA',
            'status_potong_purchase' => 'BELUM BISA POTONG',
        ]);
    }

    public function test_can_get_and_save_ai_config(): void
    {
        $user = User::factory()->create();

        $saveResponse = $this->actingAs($user)->postJson('/api/program-submissions/ai-config', [
            'base_url' => 'https://router.rizqis.com/v1',
            'api_key' => 'sk-test-key-1234567890',
            'model' => 'ag/gemini-3.7-flash-low',
        ]);

        $saveResponse->assertStatus(200);
        $saveResponse->assertJson(['success' => true]);

        $getResponse = $this->actingAs($user)->getJson('/api/program-submissions/ai-config');
        $getResponse->assertStatus(200);
        $getResponse->assertJson([
            'config' => [
                'base_url' => 'https://router.rizqis.com/v1',
                'model' => 'ag/gemini-3.7-flash-low',
                'has_key' => true,
            ],
        ]);
    }

    public function test_can_get_ai_status_with_running_indicator(): void
    {
        $user = User::factory()->create();

        Cache::put(AutoAnalyzeProgramAiCommand::CACHE_KEY_STATUS, [
            'is_running' => true,
            'started_at' => now()->toIso8601String(),
            'total' => 10,
            'processed' => 3,
            'success' => 3,
            'failed' => 0,
            'current_dealer' => 'Abadi Cell',
            'last_heartbeat' => time(),
        ], 300);

        $response = $this->actingAs($user)->getJson('/api/program-submissions/ai-status');
        $response->assertStatus(200);
        $response->assertJson([
            'is_running' => true,
            'running_info' => [
                'is_running' => true,
                'total' => 10,
                'processed' => 3,
                'current_dealer' => 'Abadi Cell',
            ],
        ]);
    }

    public function test_can_export_program_submissions_to_excel(): void
    {
        $user = User::factory()->create();

        ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11 2021 Series',
            'sales_name' => 'M RISWAN',
            'row_hash' => 'hash_test_export_1',
        ]);

        $response = $this->actingAs($user)->get('/api/program-submissions/export');

        $response->assertStatus(200);
        $this->assertStringContainsString('spreadsheetml.sheet', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('attachment; filename="form_program_', (string) $response->headers->get('content-disposition'));
    }

    public function test_can_send_wa_notification_to_ar(): void
    {
        $user = User::factory()->create();

        config([
            'services.wag.token' => 'fake-test-token',
            'services.wag.ar_phone' => '081224290502',
        ]);

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11 2021 Series',
            'sales_name' => 'M RISWAN',
            'status_potong_purchase' => 'BISA DI POTONG',
            'row_hash' => 'hash_test_wa_ar',
        ]);

        Http::fake([
            '*/api/v1/messages' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'msg-12345',
                    'provider_message_id' => 'wamid-12345',
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson("/api/program-submissions/{$submission->id}/send-wa-ar");
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/api/v1/messages') &&
                $request['recipient']['value'] === '6281224290502' &&
                str_contains($request['message']['text'], 'UNTUK TIM AR') &&
                str_contains($request['message']['text'], '/p/confirm/');
        });
    }

    public function test_can_send_wa_notification_to_telemarketing(): void
    {
        config([
            'services.wag.token' => 'fake-test-token',
            'services.wag.telemarketing_phone' => '081234567890',
        ]);

        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11 2021 Series',
            'status_potong_purchase' => 'BISA DI POTONG',
            'net_pay' => 439189,
            'row_hash' => 'hash_test_send_wa_tm',
        ]);

        Http::fake([
            'https://waghub.mekayastudio.com/api/v1/messages' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'msg-tm-12345',
                    'provider_message_id' => 'wamid-tm-12345',
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson("/api/program-submissions/{$submission->id}/send-wa-telemarketing");
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/api/v1/messages') &&
                $request['recipient']['value'] === '6281234567890' &&
                str_contains($request['message']['text'], 'INFO TELEMARKETING') &&
                str_contains($request['message']['text'], 'BISA DI POTONG') &&
                str_contains($request['message']['text'], '439.189') &&
                str_contains($request['message']['text'], 'role=telemarketing') &&
                str_contains($request['message']['text'], '/p/confirm/');
        });
    }

    public function test_telemarketing_can_confirm_dealer_setuju_via_signed_url(): void
    {
        config([
            'services.wag.token' => 'fake-token-test',
            'services.wag.ar_phone' => '081224290502',
        ]);

        Http::fake([
            'https://waghub.mekayastudio.com/api/v1/messages' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'msg-ar-forward-123',
                    'provider_message_id' => 'wamid-ar-123',
                ],
            ], 201),
        ]);

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11 2021 Series',
            'status_potong_purchase' => 'BISA DI POTONG',
            'net_pay' => 500000,
            'row_hash' => 'hash_test_confirm_tm_setuju',
        ]);

        $signedUrl = URL::temporarySignedRoute(
            'program-submissions.confirm',
            now()->addDays(7),
            ['id' => $submission->id, 'role' => 'telemarketing']
        );

        // 1. GET request should display the interactive page with "Iya" and "Tidak" buttons, WITHOUT modifying the database
        $getResponse = $this->get($signedUrl);
        $getResponse->assertStatus(200);
        $getResponse->assertSee('Konfirmasi Klaim Program');
        $getResponse->assertSee('Iya, Dealer Setuju (Ajukan ke AR)');
        $getResponse->assertSee('Tidak / Tunda (Dealer Belum Order)');

        $this->assertDatabaseHas('program_submissions', [
            'id' => $submission->id,
            'status_potong_ar' => null,
        ]);

        // 2. POST request with action=setuju simulates clicking the "Iya" button
        $postResponse = $this->post($signedUrl, [
            'action' => 'setuju',
        ]);
        $postResponse->assertStatus(200);
        $postResponse->assertSee('Dealer Setuju Dipotong!');
        $postResponse->assertSee('STATUS AR: DEALER SETUJU (PROSES AR)');
        $postResponse->assertSee('WhatsApp Berhasil Terkirim ke AR');

        $this->assertDatabaseHas('program_submissions', [
            'id' => $submission->id,
            'status_potong_ar' => 'DEALER SETUJU (PROSES AR)',
        ]);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/api/v1/messages') &&
                $request['recipient']['value'] === '6281224290502' &&
                str_contains($request['message']['text'], 'UNTUK TIM AR') &&
                str_contains($request['message']['text'], 'role=ar') &&
                str_contains($request['message']['text'], '500.000');
        });
    }

    public function test_ar_can_confirm_potong_via_signed_url(): void
    {
        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11 2021 Series',
            'status_potong_purchase' => 'BISA DI POTONG',
            'row_hash' => 'hash_test_confirm_1',
        ]);

        $signedUrl = URL::temporarySignedRoute(
            'program-submissions.confirm',
            now()->addDays(7),
            ['id' => $submission->id, 'role' => 'ar']
        );

        // 1. GET request should display the interactive page without updating database
        $getResponse = $this->get($signedUrl);
        $getResponse->assertStatus(200);
        $getResponse->assertSee('Konfirmasi Pemotongan Klaim');
        $getResponse->assertSee('Iya, Sudah Dipotong (Selesai)');

        $this->assertDatabaseHas('program_submissions', [
            'id' => $submission->id,
            'status_potong_purchase' => 'BISA DI POTONG',
        ]);

        // 2. POST request with action=potong executes the update
        $postResponse = $this->post($signedUrl, [
            'action' => 'potong',
        ]);
        $postResponse->assertStatus(200);
        $postResponse->assertSee('Konfirmasi Berhasil!');
        $postResponse->assertSee('STATUS: SUDAH POTONG');

        $this->assertDatabaseHas('program_submissions', [
            'id' => $submission->id,
            'status_potong_purchase' => 'SUDAH POTONG',
            'status_potong_ar' => 'DONE',
            'tgl_potong_tf' => date('n/j/Y'),
        ]);
    }

    public function test_cannot_confirm_with_invalid_signature(): void
    {
        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:32:55',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'status_potong_purchase' => 'BISA DI POTONG',
            'row_hash' => 'hash_test_invalid_sig',
        ]);

        // Access without valid signature
        $response = $this->get("/p/confirm/{$submission->id}?action=potong&signature=invalid_hash");
        $response->assertStatus(403);
    }

    public function test_can_update_and_export_financial_and_tax_audit_columns(): void
    {
        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2026 10:00:00',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00999',
            'dealer_name' => 'Mitra Komunika',
            'program_name' => 'Cashback Realme 12',
            'credit_note_url' => 'https://drive.google.com/open?id=cn123',
            'agreement_url' => 'https://drive.google.com/open?id=agr123',
            'tax_invoice_url' => 'https://drive.google.com/open?id=tax123',
            'row_hash' => 'hash_fin_test_1',
        ]);

        // 1. Update financial columns
        $updatePayload = [
            'incentive' => 700000,
            'dpp' => 630631,
            'dpp_lain' => 0,
            'ppn' => 0,
            'nilai_pph' => 15766,
            'net_pay' => 614865,
            'cek_pajak_tarif_pph' => 14640,
            'note_pph' => 'CAP?',
            'no_faktur' => '010.000-24.12345678',
            'tgl_faktur' => '15/05/2026',
        ];

        $res = $this->actingAs($user)->patchJson("/api/program-submissions/{$submission->id}", $updatePayload);
        $res->assertStatus(200);
        $res->assertJson(['success' => true]);

        $this->assertDatabaseHas('program_submissions', [
            'id' => $submission->id,
            'incentive' => 700000,
            'dpp' => 630631,
            'net_pay' => 614865,
            'selisih' => 1126.00, // 15766 - 14640
            'note_pph' => 'CAP?',
            'no_faktur' => '010.000-24.12345678',
            'tgl_faktur' => '15/05/2026',
        ]);

        // 2. Fetch list and assert columns returned
        $listRes = $this->actingAs($user)->getJson('/api/program-submissions');
        $listRes->assertStatus(200);
        $listRes->assertJsonFragment([
            'id' => $submission->id,
            'incentive' => 700000,
            'dpp' => 630631,
            'note_pph' => 'CAP?',
            'no_faktur' => '010.000-24.12345678',
        ]);

        // 3. Export Excel
        $exportRes = $this->actingAs($user)->get('/api/program-submissions/export');
        $exportRes->assertStatus(200);
        $this->assertTrue(str_contains($exportRes->headers->get('content-disposition'), '.xlsx'));
    }

    public function test_non_pkp_reconstructs_gross_incentive_and_net_pay(): void
    {
        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2026 10:00:00',
            'region' => 'CIREBON',
            'id_real' => 'B100969',
            'dealer_name' => 'LESTARI CELL CIGASONG',
            'program_name' => 'PROGRAM DSA AGUSTUS 2026',
            'sales_name' => 'AAB ABDURAHMAN',
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr',
            'tax_invoice_url' => null,
            'row_hash' => 'hash_lestari_test',
        ]);

        // Fake AI Router returning DPP 450450 from CN
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'is_complete' => false,
                                'cek_dokumen' => 'FAKTUR BELUM ADA',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'keterangan' => 'Faktur belum ada',
                                'dpp' => 450450,
                                'nilai_pph' => 11261,
                                'has_stamp' => true,
                                'has_signature' => false,
                                'has_npwp' => true,
                                'note_pph' => 'TTD?',
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        Cache::put('ai_router_config', [
            'base_url' => 'https://router.example.com/v1',
            'api_key' => 'test-key',
            'model' => 'test-model',
        ]);

        $response = $this->actingAs($user)->postJson("/api/program-submissions/{$submission->id}/analyze-ai");
        $response->assertStatus(200);

        $submission->refresh();

        // 450.450 * 1.11 = 499.999,5 rounded to thousands => 500.000
        $this->assertEquals(500000.0, $submission->incentive);
        $this->assertEquals(450450.0, $submission->dpp);
        $this->assertEquals(11261.0, $submission->nilai_pph);
        // Net pay: 450450 - 11261 = 439189
        $this->assertEquals(439189.0, $submission->net_pay);
        // Cek pajak diset 0.0 karena verifikasi pajak dilakukan oleh tim pajak internal
        $this->assertEquals(0.0, $submission->cek_pajak_tarif_pph);
        $this->assertEquals(0.0, $submission->selisih);
        $this->assertEquals('TTD?', $submission->note_pph);
    }

    public function test_detects_swapped_and_invalid_documents_and_locks_status(): void
    {
        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2026 10:00:00',
            'region' => 'CIREBON',
            'id_real' => 'B100970',
            'dealer_name' => 'BERKAH CELL',
            'program_name' => 'PROGRAM DSA AGUSTUS 2026',
            'sales_name' => 'AAB ABDURAHMAN',
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr',
            'tax_invoice_url' => 'https://drive.google.com/open?id=test_tax',
            'row_hash' => 'hash_swapped_test',
        ]);

        // Fake AI Router returning swapped documents (CN has Agreement, Agr has CN)
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'is_complete' => true,
                                'cek_dokumen' => 'LENGKAP',
                                'status_potong_purchase' => 'BISA DI POTONG',
                                'keterangan' => 'Semua dokumen ada tapi tertukar',
                                'dpp' => 500000,
                                'nilai_pph' => 12500,
                                'doc_validation' => [
                                    'cn' => [
                                        'status' => 'swapped',
                                        'actual_type' => 'agr',
                                        'message' => 'File di kolom CN adalah dokumen Agreement',
                                    ],
                                    'agr' => [
                                        'status' => 'swapped',
                                        'actual_type' => 'cn',
                                        'message' => 'File di kolom Agr adalah dokumen Credit Note',
                                    ],
                                    'faktur' => [
                                        'status' => 'valid',
                                        'actual_type' => 'faktur',
                                        'message' => 'Valid Faktur Pajak',
                                    ],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        Cache::put('ai_router_config', [
            'base_url' => 'https://router.example.com/v1',
            'api_key' => 'test-key',
            'model' => 'test-model',
        ]);

        $response = $this->actingAs($user)->postJson("/api/program-submissions/{$submission->id}/analyze-ai");
        $response->assertStatus(200);

        $submission->refresh();

        // Must lock status to BELUM BISA POTONG due to swapped documents
        $this->assertEquals('BELUM BISA POTONG', $submission->status_potong_purchase);
        $this->assertStringContainsString('TERTUKAR', $submission->cek_dokumen);
        $this->assertIsArray($submission->doc_validation);
        $this->assertEquals('swapped', $submission->doc_validation['cn']['status']);
        $this->assertEquals('agr', $submission->doc_validation['cn']['actual_type']);
        // Agreement tidak dianalisis (diambil dari data master)
        $this->assertArrayNotHasKey('agr', $submission->doc_validation);
        $this->assertEquals('valid', $submission->doc_validation['faktur']['status']);
    }

    public function test_missing_faktur_marked_as_faktur_belum_ada_not_tidak_sesuai(): void
    {
        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2026 10:00:00',
            'region' => 'CIREBON',
            'id_real' => 'B100971',
            'dealer_name' => 'PT MANDIRI CELL PKP',
            'program_name' => 'PROGRAM DSA AGUSTUS 2026',
            'sales_name' => 'AAB ABDURAHMAN',
            'ppn' => 100000,
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr',
            'tax_invoice_url' => '',
            'row_hash' => 'hash_empty_faktur_test',
        ]);

        // Even if AI mistakenly returned 'invalid' for empty faktur
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'is_complete' => false,
                                'cek_dokumen' => 'DOKUMEN TIDAK SESUAI (FAKTUR)',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'keterangan' => 'Faktur tidak diunggah',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'CN valid'],
                                    'agr' => ['status' => 'valid', 'actual_type' => 'agr', 'message' => 'Agr valid'],
                                    'faktur' => ['status' => 'invalid', 'actual_type' => 'other', 'message' => 'Faktur kosong'],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        Cache::put('ai_router_config', [
            'base_url' => 'https://router.example.com/v1',
            'api_key' => 'test-key',
            'model' => 'test-model',
        ]);

        $response = $this->actingAs($user)->postJson("/api/program-submissions/{$submission->id}/analyze-ai");
        $response->assertStatus(200);

        $submission->refresh();

        // Must be FAKTUR BELUM ADA, NOT DOKUMEN TIDAK SESUAI
        $this->assertEquals('FAKTUR BELUM ADA', $submission->cek_dokumen);
        $this->assertEquals('BELUM BISA POTONG', $submission->status_potong_purchase);
        $this->assertEquals('empty', $submission->doc_validation['faktur']['status']);
    }

    public function test_sync_deletes_submissions_removed_from_spreadsheet(): void
    {
        $service = app(ProgramSubmissionService::class);

        // Pre-create 2 submissions
        $sub1 = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:35:41',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11',
            'row_hash' => sha1('10/10/2022 12:35:41|BIG KARAWANG|IDME00652|Abadi Cell|Program SO C11'),
        ]);

        $sub2 = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:38:05',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME01412',
            'dealer_name' => 'DMS Cell',
            'program_name' => 'Refund C30',
            'row_hash' => sha1('10/10/2022 12:38:05|BIG KARAWANG|IDME01412|DMS Cell|Refund C30'),
        ]);

        // Sheet now only contains Abadi Cell (DMS Cell was deleted in spreadsheet)
        $rows = [
            ['Timestamp', 'REGION', 'ID REAL', 'NAMA DEALER', 'NAMA PROGRAM', 'NAMA SALES', 'DOKUMEN CREDIT NOTE', 'AGREEMENT', 'FAKTUR PAJAK'],
            ['10/10/2022 12:35:41', 'BIG KARAWANG', 'IDME00652', 'Abadi Cell', 'Program SO C11', 'M RISWAN', 'https://drive.google.com/cn1', 'https://drive.google.com/agr1', 'https://drive.google.com/tax1'],
        ];

        $result = $service->processSheetRows($rows, 0);

        $this->assertEquals(1, $result['total_rows']);
        $this->assertEquals(1, $result['deleted_count']);
        $this->assertDatabaseHas('program_submissions', ['id' => $sub1->id]);
        $this->assertDatabaseMissing('program_submissions', ['id' => $sub2->id]);
    }

    public function test_service_imports_submissions_with_empty_dealer_name_if_documents_exist(): void
    {
        $service = app(ProgramSubmissionService::class);

        $rows = [
            ['Timestamp', 'REGION', 'ID REAL', 'NAMA DEALER', 'NAMA PROGRAM', 'NAMA SALES', 'DOKUMEN CREDIT NOTE', 'AGREEMENT', 'FAKTUR PAJAK'],
            ['10/10/2022 12:35:41', 'BIG KARAWANG', '', '', '', 'M RISWAN', 'https://drive.google.com/cn_anon', 'https://drive.google.com/agr_anon', null],
        ];

        $result = $service->processSheetRows($rows, 0);

        $this->assertEquals(1, $result['total_rows']);
        $this->assertEquals(1, $result['new_count']);

        $submission = ProgramSubmission::where('sales_name', 'M RISWAN')->first();
        $this->assertNotNull($submission);
        $this->assertEquals('[Belum Ada Nama Dealer]', $submission->dealer_name);
        $this->assertEquals('[Belum Ada Nama Program]', $submission->program_name);
        $this->assertEquals('https://drive.google.com/cn_anon', $submission->credit_note_url);
    }

    public function test_can_update_dealer_name_and_document_urls_and_sets_manual_edit_flag(): void
    {
        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:35:41',
            'region' => 'BIG KARAWANG',
            'id_real' => '',
            'dealer_name' => '[Belum Ada Nama Dealer]',
            'program_name' => 'Program C11',
            'credit_note_url' => 'https://drive.google.com/cn_old',
            'row_hash' => 'hash_test_manual_1',
            'is_manual_edit' => false,
        ]);

        $payload = [
            'dealer_name' => 'Bintang Terang Cell',
            'id_real' => 'IDME00999',
            'credit_note_url' => 'https://drive.google.com/cn_new',
        ];

        $response = $this->actingAs($user)->patchJson("/api/program-submissions/{$submission->id}", $payload);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $submission->refresh();
        $this->assertEquals('Bintang Terang Cell', $submission->dealer_name);
        $this->assertEquals('IDME00999', $submission->id_real);
        $this->assertEquals('https://drive.google.com/cn_new', $submission->credit_note_url);
        $this->assertTrue($submission->is_manual_edit);
    }

    public function test_sync_preserves_admin_manual_edits_from_spreadsheet_overwrite(): void
    {
        $service = app(ProgramSubmissionService::class);

        $rowHash = sha1('10/10/2022 12:35:41|BIG KARAWANG|IDME00652|Abadi Cell|Program SO C11');

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:35:41',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652_FIXED',
            'dealer_name' => 'Abadi Cell (Nama Benar Hasil Edit Admin)',
            'program_name' => 'Program SO C11 (Diperbaiki)',
            'credit_note_url' => 'https://drive.google.com/cn_fixed',
            'row_hash' => $rowHash,
            'is_manual_edit' => true,
        ]);

        // Incoming sheet row still has the old/broken data
        $rows = [
            ['Timestamp', 'REGION', 'ID REAL', 'NAMA DEALER', 'NAMA PROGRAM', 'NAMA SALES', 'DOKUMEN CREDIT NOTE', 'AGREEMENT', 'FAKTUR PAJAK'],
            ['10/10/2022 12:35:41', 'BIG KARAWANG', 'IDME00652', 'Abadi Cell', 'Program SO C11', 'M RISWAN', 'https://drive.google.com/cn_broken', 'https://drive.google.com/agr1', 'https://drive.google.com/tax1'],
        ];

        $service->processSheetRows($rows, 0);

        $submission->refresh();
        // Admin's manual corrections MUST NOT be overwritten by the sheet sync
        $this->assertEquals('Abadi Cell (Nama Benar Hasil Edit Admin)', $submission->dealer_name);
        $this->assertEquals('IDME00652_FIXED', $submission->id_real);
        $this->assertEquals('Program SO C11 (Diperbaiki)', $submission->program_name);
        $this->assertEquals('https://drive.google.com/cn_fixed', $submission->credit_note_url);
    }

    public function test_can_delete_submission_and_sync_does_not_resurrect_it(): void
    {
        $user = User::factory()->create();
        $service = app(ProgramSubmissionService::class);

        $rowHash = sha1('10/10/2022 12:35:41|BIG KARAWANG|IDME00652|Spam Toko|Program SO C11');

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:35:41',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Spam Toko',
            'program_name' => 'Program SO C11',
            'row_hash' => $rowHash,
        ]);

        // 1. Delete via API
        $response = $this->actingAs($user)->deleteJson("/api/program-submissions/{$submission->id}");
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $this->assertSoftDeleted('program_submissions', ['id' => $submission->id]);

        // 2. Run sync where spreadsheet still contains the deleted spam row
        $rows = [
            ['Timestamp', 'REGION', 'ID REAL', 'NAMA DEALER', 'NAMA PROGRAM', 'NAMA SALES', 'DOKUMEN CREDIT NOTE', 'AGREEMENT', 'FAKTUR PAJAK'],
            ['10/10/2022 12:35:41', 'BIG KARAWANG', 'IDME00652', 'Spam Toko', 'Program SO C11', 'M RISWAN', 'https://drive.google.com/cn1', 'https://drive.google.com/agr1', 'https://drive.google.com/tax1'],
        ];

        $service->processSheetRows($rows, 0);

        // It should still be soft-deleted, not resurrected in active submissions!
        $this->assertSoftDeleted('program_submissions', ['id' => $submission->id]);
        $this->assertEquals(0, ProgramSubmission::count());
    }

    public function test_msi_form_program_delete_is_restricted_to_admin(): void
    {
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA']
        );

        $submission = app(CompanyContext::class)->run($msi->id, function (): ProgramSubmission {
            return ProgramSubmission::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'id_real' => '028.001',
                'dealer_name' => 'TOKO HAPUS MSI',
                'program_name' => 'Program Delete Test',
                'row_hash' => 'msi_delete_admin_only_test',
            ]);
        });

        // Non-admin MSI user ditolak (403)
        $scmUser = User::factory()->create([
            'role' => 'scm',
            'company_slugs' => ['msi'],
            'permissions' => ['form_program' => ['view' => true, 'create' => true, 'edit' => true, 'delete' => true]],
        ]);
        $this->actingAs($scmUser)
            ->deleteJson("/api/program-submissions/{$submission->id}", [], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertForbidden();

        $this->assertDatabaseHas('program_submissions', ['id' => $submission->id, 'deleted_at' => null]);

        // Admin MSI berhasil menghapus (soft delete)
        $adminUser = User::factory()->create([
            'role' => 'admin',
            'company_slugs' => ['top', 'msi'],
        ]);
        $this->actingAs($adminUser)
            ->deleteJson("/api/program-submissions/{$submission->id}", [], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSoftDeleted('program_submissions', ['id' => $submission->id]);
    }

    public function test_can_swap_swapped_documents(): void
    {
        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:35:41',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11',
            'credit_note_url' => 'https://drive.google.com/cn_url',
            'agreement_url' => 'https://drive.google.com/faktur_in_agr_col',
            'tax_invoice_url' => 'https://drive.google.com/agr_in_faktur_col',
            'doc_validation' => [
                'agr' => ['status' => 'swapped', 'detected_type' => 'faktur', 'message' => 'File di kolom Agr terdeteksi berisi Faktur Pajak'],
                'faktur' => ['status' => 'swapped', 'detected_type' => 'agr', 'message' => 'File di kolom Faktur terdeteksi berisi Agreement'],
            ],
            'cek_dokumen' => 'DOKUMEN TIDAK SESUAI',
            'status_potong_purchase' => 'BELUM BISA POTONG',
            'row_hash' => 'hash_test_swap_1',
        ]);

        $response = $this->actingAs($user)->postJson("/api/program-submissions/{$submission->id}/swap-docs", [
            'type' => 'agr_faktur',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $submission->refresh();
        $this->assertEquals('https://drive.google.com/agr_in_faktur_col', $submission->agreement_url);
        $this->assertEquals('https://drive.google.com/faktur_in_agr_col', $submission->tax_invoice_url);
        $this->assertEquals('valid', $submission->doc_validation['agr']['status']);
        $this->assertEquals('valid', $submission->doc_validation['faktur']['status']);
        $this->assertEquals('LENGKAP', $submission->cek_dokumen);
        $this->assertEquals('BISA DI POTONG', $submission->status_potong_purchase);
        $this->assertTrue($submission->is_manual_edit);
    }

    public function test_can_update_whatsapp_number_on_program_submission(): void
    {
        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:35:41',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11',
            'row_hash' => 'hash_test_update_wa',
        ]);

        $response = $this->actingAs($user)->patchJson("/api/program-submissions/{$submission->id}", [
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'Program SO C11',
            'whatsapp' => '081224290502',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $submission->refresh();
        $this->assertEquals('081224290502', $submission->whatsapp);
        $this->assertEquals('081224290502', $submission->effective_whatsapp);
    }

    public function test_can_send_wa_doc_error_notification(): void
    {
        config([
            'services.wag.token' => 'fake-test-token',
        ]);

        $user = User::factory()->create();

        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2022 12:35:41',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'CV. PRIMA PRESTASI ABADI',
            'program_name' => 'PROGRAM PROMOTION NOTE 80',
            'sales_name' => 'MUHAMMAD RISWAN',
            'whatsapp' => '081224290502',
            'credit_note_url' => 'https://drive.google.com/cn_ok',
            'agreement_url' => 'https://drive.google.com/agr_salah',
            'doc_validation' => [
                'cn' => ['status' => 'valid'],
                'agr' => [
                    'status' => 'invalid',
                    'message' => 'Dokumen Agreement tidak sesuai atau salah file',
                    'detected_type' => 'unknown',
                ],
            ],
            'row_hash' => 'hash_test_send_wa_doc_err',
        ]);

        Http::fake([
            'https://waghub.mekayastudio.com/api/v1/messages' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'msg-doc-err-12345',
                    'provider_message_id' => 'wamid-doc-err-12345',
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson("/api/program-submissions/{$submission->id}/send-wa-doc-error", [
            'phone' => '081224290502',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'recipient_phone' => '6281224290502',
        ]);
        $this->assertNotEmpty($response->json('wa_url'));
        $this->assertStringContainsString('6281224290502', $response->json('wa_url'));

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/api/v1/messages') &&
                $request['recipient']['value'] === '6281224290502' &&
                str_contains($request['message']['text'], 'perbaikan dokumen') &&
                str_contains($request['message']['text'], 'CV. PRIMA PRESTASI ABADI') &&
                str_contains($request['message']['text'], 'Agreement') &&
                str_contains($request['message']['text'], 'sesuaikan nama program dengan isi CN') &&
                str_contains($request['message']['text'], 'upload dokumen ulang yang sesuai') &&
                str_contains($request['message']['text'], 'Catatan Dokumen') &&
                str_contains($request['message']['text'], 'dipisah satu per satu') &&
                ! str_contains($request['message']['text'], '*');
        });
    }

    public function test_non_pkp_with_only_cn_and_agr_is_bisa_di_potong(): void
    {
        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2026 12:35:41',
            'region' => 'BIG CIREBON',
            'id_real' => 'NEWCO CELL',
            'dealer_name' => 'NEWCO CELL',
            'program_name' => 'PROGRAM PROMOTION NOTE 80 4+128 JUNI 2026',
            'sales_name' => 'AAB ABDURAHMAN',
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn_valid',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr_valid',
            'tax_invoice_url' => '',
            'ppn' => 0,
            'row_hash' => 'hash_test_non_pkp_two_docs',
        ]);

        $eval = app(DocumentAnalysisService::class)->evaluateCompleteness($submission);

        $this->assertTrue($eval['is_complete']);
        $this->assertEquals('BISA DI POTONG', $eval['status_potong_purchase']);
        $this->assertEquals('LENGKAP', $eval['cek_dokumen']);
    }

    public function test_pkp_with_only_cn_and_agr_cannot_be_cut_without_faktur(): void
    {
        $submission = ProgramSubmission::create([
            'submission_timestamp' => '10/10/2026 12:35:41',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'PT KOSAMBI DISTRINDO',
            'program_name' => 'PROGRAM PROMOTION NOTE 80 4+128 JUNI 2026',
            'sales_name' => 'MUHAMMAD RISWAN',
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn_valid',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr_valid',
            'tax_invoice_url' => '',
            'ppn' => 148649, // PKP because PPN > 0
            'row_hash' => 'hash_test_pkp_without_faktur',
        ]);

        $eval = app(DocumentAnalysisService::class)->evaluateCompleteness($submission);

        $this->assertFalse($eval['is_complete']);
        $this->assertEquals('BELUM BISA POTONG', $eval['status_potong_purchase']);
        $this->assertEquals('FAKTUR BELUM ADA', $eval['cek_dokumen']);
    }

    public function test_faktur_requirement_on_public_form_follows_master_dealer_npwp_type(): void
    {
        $aiResult = fn (float $ppn) => Http::response(['choices' => [['message' => ['content' => json_encode([
            'dealer_name' => 'LA FAMILY SUBANG',
            'cn_program_name' => 'PROGRAM DSA JANUARI 2026',
            'ppn' => $ppn,
            'doc_validation' => ['cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Credit Note valid']],
        ])]]]]);
        Http::fake(['*/chat/completions' => Http::sequence()->pushResponse($aiResult(110000))->pushResponse($aiResult(0))]);
        Cache::put(DocumentAnalysisService::CACHE_KEY_CONFIG, ['base_url' => 'https://router.example.com/v1', 'api_key' => 'test-key', 'model' => 'test-model']);

        // Dua toko memakai ID Realme yang sama; nama dealer menentukan tokonya
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT03941', 'id_realme' => 'DLJH1517', 'dealer_name' => 'LA FAMILY SUBANG', 'npwp_type' => 'PRIBADI']);
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT03942', 'id_realme' => 'DLJH1517', 'dealer_name' => 'LA FAMILY CABANG', 'npwp_type' => 'BADAN']);
        $form = [
            'program_name' => 'PROGRAM DSA JANUARI 2026',
            'region' => 'BIG KARAWANG',
            'sales_name' => 'M RISWAN',
            'credit_note_file' => UploadedFile::fake()->createWithContent('CN_LA_FAMILY.pdf', '%PDF-1.4 credit note'),
        ];

        // PRIBADI: Faktur Pajak tidak wajib walau CN mencantumkan PPN atau form mengaku PKP
        $this->post('/api/program-submissions/pre-validate', [...$form, 'id_real' => 'DLJH1517', 'dealer_name' => 'LA FAMILY SUBANG', 'is_pkp' => '1'], ['Accept' => 'application/json', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('data.cek_dokumen', 'LENGKAP');

        // BADAN: Faktur Pajak wajib walau CN tanpa PPN
        $this->post('/api/program-submissions/pre-validate', [...$form, 'id_real' => 'DLJH1517', 'kode_bt' => 'BT03942', 'dealer_name' => 'LA FAMILY SUBANG'], ['Accept' => 'application/json', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('data.cek_dokumen', 'FAKTUR BELUM ADA');
    }

    public function test_document_inspection_retries_with_fallback_model_when_main_model_errors(): void
    {
        config(['services.openai_compatible.fallback_model' => 'model-cadangan']);
        Cache::put(DocumentAnalysisService::CACHE_KEY_CONFIG, ['base_url' => 'https://router.example.com/v1', 'api_key' => 'test-key', 'model' => 'model-utama']);
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push(['error' => ['message' => 'Requested entity was not found.']], 404)
            ->push(['choices' => [['message' => ['content' => json_encode(['dpp' => 450450, 'nilai_pph' => 11261, 'net_pay' => 439189])]]]]),
        ]);

        $result = app(DocumentAnalysisService::class)->inspectDocumentFiles(['dealer_name' => 'LA FAMILY SUBANG'], [
            'cn' => UploadedFile::fake()->createWithContent('CN_LA_FAMILY.pdf', '%PDF-1.4 credit note'),
        ]);

        $this->assertEquals(450450, $result['financial']['dpp']);
        $this->assertEquals(439189, $result['financial']['net_pay']);
        Http::assertSentInOrder([
            fn ($request) => $request['model'] === 'model-utama',
            fn ($request) => $request['model'] === 'model-cadangan',
        ]);
    }

    public function test_heuristic_reads_letter_spaced_amounts_and_stored_filename_of_credit_note(): void
    {
        // Teks PDF ekspor Excel terbaca per huruf: "D P P : 4 5 0 . 4 5 0"
        $spacedLine = fn (string $line) => '['.implode(' ', array_map(fn (string $char) => "({$char})", str_split($line))).'] TJ';
        $pdf = "%PDF-1.4\n".implode("\n", array_map($spacedLine, ['DPP : 450.450', 'DPP LAIN : -', 'PPN 12 % : -', 'PPH : 11.261', 'Net Pay : 439.189']));
        Http::fake(['storage.example.com/*' => Http::response($pdf)]);

        $result = app(DocumentAnalysisService::class)->heuristicDocumentInspection(['dealer_name' => 'LA FAMILY SUBANG'], [
            'cn' => 'https://storage.example.com/scm/CN_1791951794_INVOICE-PROGRAM_DSA_JANUARI_2026-LA_FAMILY_SUBANG__DLJH1517__-_Telemarketing_Big_Karawang__1_.pdf',
        ]);

        $this->assertSame('LA FAMILY SUBANG', $result['dealer_name']);
        $this->assertFalse($result['dealer_mismatch']);
        $this->assertSame('PROGRAM DSA JANUARI 2026', $result['cn_program_name']);
        $this->assertEquals(450450, $result['dpp']);
        $this->assertEquals(0, $result['ppn']);
        $this->assertEquals(11261, $result['nilai_pph']);
        $this->assertEquals(439189, $result['net_pay']);
        $this->assertEquals(500000, $result['incentive']);
    }

    public function test_stored_submission_pkp_status_follows_master_dealer_npwp_type(): void
    {
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT03941', 'id_realme' => 'DLJH1517', 'dealer_name' => 'LA FAMILY SUBANG', 'npwp_type' => 'PRIBADI']);

        $submission = ProgramSubmission::create([
            'area' => 'jabar',
            'id_real' => 'DLJH1517',
            'dealer_name' => 'LA FAMILY SUBANG',
            'program_name' => 'PROGRAM DSA JANUARI 2026',
            'credit_note_url' => 'https://drive.google.com/open?id=test_cn_valid',
            'agreement_url' => 'https://drive.google.com/open?id=test_agr_valid',
            'ppn' => 110000,
            'row_hash' => 'hash_test_master_pribadi',
        ]);

        $this->assertSame('LENGKAP', app(DocumentAnalysisService::class)->evaluateCompleteness($submission)['cek_dokumen']);
    }

    public function test_can_get_public_form_options(): void
    {
        ProgramSubmission::create([
            'submission_timestamp' => '10/10/2026 12:35:41',
            'region' => 'BIG BANDUNG',
            'id_real' => 'IDME001',
            'dealer_name' => 'Dealer Bandung',
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'sales_name' => 'JEJE ROHIMAN',
            'row_hash' => 'hash_test_options_1',
        ]);

        $response = $this->getJson('/api/program-submissions/form-options');
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'programs',
            'regions',
            'sales',
        ]);

        $this->assertContains('BIG BANDUNG', $response->json('regions'));
        $this->assertContains('PROGRAM DSA FEBRUARI 2026', $response->json('programs'));
        $this->assertContains('JEJE ROHIMAN', $response->json('sales'));
    }

    public function test_public_form_sales_list_comes_from_master_dealer_and_past_submissions(): void
    {
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT01001', 'dealer_name' => 'TOKO A', 'sales_person' => ' dodi permana ', 'is_active' => true]);
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT01002', 'dealer_name' => 'TOKO B', 'sales_person' => 'JEJE ROHIMAN', 'is_active' => true]);
        Dealer::create(['area' => 'jabar', 'kode_bt' => 'BT01003', 'dealer_name' => 'TOKO TUTUP', 'sales_person' => 'SALES LAMA', 'is_active' => false]);
        Dealer::create(['area' => 'jateng', 'kode_bt' => 'BT01004', 'dealer_name' => 'TOKO SOLO', 'sales_person' => 'ZULI PURNOMO', 'is_active' => true]);

        foreach (['JEJE ROHIMAN', 'HASAN NURDIN'] as $index => $salesName) {
            ProgramSubmission::create([
                'submission_timestamp' => '10/10/2026 12:35:41',
                'region' => 'BIG BANDUNG',
                'id_real' => 'IDME00'.$index,
                'dealer_name' => 'Dealer Bandung',
                'program_name' => 'PROGRAM DSA FEBRUARI 2026',
                'sales_name' => $salesName,
                'row_hash' => 'hash_test_sales_'.$index,
            ]);
        }

        // Sales toko aktif di area ini, digabung dengan sales dari pengajuan, tanpa nama ganda
        $this->getJson('/api/program-submissions/form-options')
            ->assertOk()
            ->assertJsonPath('sales', ['DODI PERMANA', 'HASAN NURDIN', 'JEJE ROHIMAN']);
    }

    public function test_can_pre_validate_documents_and_detect_swap(): void
    {
        Storage::fake('public');

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'is_complete' => false,
                                'cek_dokumen' => 'DOKUMEN TERTUKAR (CN ↔ AGR)',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'keterangan' => 'Dokumen tertukar posisi upload.',
                                'doc_validation' => [
                                    'cn' => [
                                        'status' => 'swapped',
                                        'actual_type' => 'agr',
                                        'message' => 'File di slot Credit Note adalah dokumen Agreement',
                                    ],
                                    'agr' => [
                                        'status' => 'swapped',
                                        'actual_type' => 'cn',
                                        'message' => 'File di slot Agreement adalah dokumen Credit Note',
                                    ],
                                    'faktur' => [
                                        'status' => 'empty',
                                        'actual_type' => 'none',
                                        'message' => 'Faktur Pajak tidak diunggah',
                                    ],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $fakeAgrFileInCnSlot = UploadedFile::fake()->create('agreement_resmi_2026.pdf', 50, 'application/pdf');
        $fakeCnFileInAgrSlot = UploadedFile::fake()->create('credit_note_inv_123.pdf', 50, 'application/pdf');

        $response = $this->post('/api/program-submissions/pre-validate', [
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'region' => 'BIG KARAWANG',
            'id_real' => 'IDME00652',
            'dealer_name' => 'Abadi Cell',
            'sales_name' => 'M RISWAN',
            'credit_note_file' => $fakeAgrFileInCnSlot,
            'agreement_file' => $fakeCnFileInAgrSlot,
        ], ['Accept' => 'application/json']);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $this->assertTrue($response->json('data.has_swapped'));
        $this->assertEquals('swapped', $response->json('data.doc_validation.cn.status'));
        $this->assertNull($response->json('data.doc_validation.agr'));
        $this->assertEquals('BELUM BISA POTONG', $response->json('data.status_potong_purchase'));
    }

    public function test_the_bill_to_company_on_an_invoice_is_never_read_as_the_dealer(): void
    {
        $service = app(DocumentAnalysisService::class);

        foreach (['CV. TOP SELULAR', 'TOP SELULAR', 'cv top selular', 'PT MEDIA SELULAR INDONESIA', 'PT MEDIA SELULER INDONESIA', 'PT RETAIL INDONESIA SELALU MAJU', '-', ''] as $notADealer) {
            $this->assertNull($service->dealerNameOrNull($notADealer), $notADealer);
        }
        $this->assertSame('CV. Grace Mandiri Utama', $service->dealerNameOrNull(' CV. Grace Mandiri Utama '));
        $this->assertSame('NEWCO CELL', $service->dealerNameOrNull('NEWCO CELL'));
    }

    /**
     * The AI reading an invoice without a program name ("MARKETING SERVICE FEE") from CV. GRACE MANDIRI UTAMA.
     */
    private function fakeInvoiceWithoutProgram(?string $cnProgramName = null): void
    {
        Http::fake([
            '*/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode([
                'dealer_name' => 'CV. GRACE MANDIRI UTAMA',
                'dealer_mismatch' => false,
                'cn_program_name' => $cnProgramName,
                'cn_program_mismatch' => false,
                'is_complete' => true,
                'cek_dokumen' => 'LENGKAP',
                'status_potong_purchase' => 'BISA DI POTONG',
                'keterangan' => 'Dokumen lengkap.',
                'dpp' => 2926842,
                'dpp_lain' => 2682939,
                'ppn' => 321953,
                'nilai_pph' => 58537,
                'net_pay' => 3190258,
                'doc_validation' => ['cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK']],
            ])]]]], 200),
        ]);
    }

    /**
     * The Data Program row of CV. GRACE MANDIRI UTAMA whose amounts are the invoice's.
     */
    private function graceDataProgram(string $programName, float $netPay = 3190258): DataProgram
    {
        return DataProgram::create([
            'row_hash' => 'hash_grace_'.Str::random(6),
            'dealer_name' => 'CV. GRACE MANDIRI UTAMA',
            'kode_bt' => 'BT05875',
            'id_gs' => 'DLDC6074',
            'program_name' => $programName,
            'region' => 'BIG BANDUNG',
            'dpp' => 2926842,
            'dpp_lain' => 2682939,
            'ppn' => 321953,
            'nilai_pph' => 58537,
            'net_pay' => $netPay,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function graceForm(string $programName): array
    {
        return [
            'program_name' => $programName,
            'region' => 'BIG BANDUNG',
            'id_real' => 'DLDC6074',
            'dealer_name' => 'CV. GRACE MANDIRI UTAMA',
            'sales_name' => 'SANDY ARJAYAN',
            'credit_note_file' => UploadedFile::fake()->create('CN_1794383404_INVOICE209GRACE.pdf', 50, 'application/pdf'),
        ];
    }

    public function test_a_cn_without_a_program_name_must_be_sent_for_the_program_of_its_amounts_in_data_program(): void
    {
        Storage::fake('public');
        $this->fakeInvoiceWithoutProgram();
        $this->graceDataProgram('PROGRAM BUNDLING R16 PRO 5G HARRY POTTER & T500 SEPT 2026');

        $this->post('/api/program-submissions/pre-validate', $this->graceForm('PROGRAM SEPTEMBER 2026'), ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.dp_program_mismatch', true)
            ->assertJsonPath('data.dp_program_name', 'PROGRAM BUNDLING R16 PRO 5G HARRY POTTER & T500 SEPT 2026');

        $this->post('/api/program-submissions/submit-form', [
            ...$this->graceForm('PROGRAM SEPTEMBER 2026'),
            'email' => 'gracemandiriutama@example.com',
            'agreement_file' => UploadedFile::fake()->create('AGR_GRACE.pdf', 50, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('error_type', 'DP_PROGRAM_MISMATCH')
            ->assertJsonPath('dp_program_name', 'PROGRAM BUNDLING R16 PRO 5G HARRY POTTER & T500 SEPT 2026');

        $this->assertSame(0, ProgramSubmission::count());
    }

    public function test_a_cn_without_a_program_name_passes_for_the_program_of_its_amounts_or_amounts_not_in_data_program(): void
    {
        Storage::fake('public');
        $this->fakeInvoiceWithoutProgram();
        $this->graceDataProgram('PROGRAM BUNDLING R16 PRO 5G HARRY POTTER & T500 SEPT 2026');
        $this->graceDataProgram('PROGRAM SEPTEMBER 2026', 1178378);

        // Program yang dipilih memang program untuk nominal ini
        $this->post('/api/program-submissions/pre-validate', $this->graceForm('PROGRAM BUNDLING R16 PRO 5G HARRY POTTER & T500 SEPT 2026'), ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.dp_program_mismatch', false);

        // Nominal ini belum ada di Data Program toko lain: tidak ada yang bisa dibandingkan
        DataProgram::query()->update(['kode_bt' => 'BT99999', 'id_gs' => 'DLZZ0001']);
        $this->post('/api/program-submissions/pre-validate', $this->graceForm('PROGRAM SEPTEMBER 2026'), ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.dp_program_mismatch', false);
    }

    public function test_a_cn_that_names_its_program_keeps_the_existing_check(): void
    {
        Storage::fake('public');
        $this->fakeInvoiceWithoutProgram('PROGRAM SEPTEMBER 2026');
        $this->graceDataProgram('PROGRAM BUNDLING R16 PRO 5G HARRY POTTER & T500 SEPT 2026');

        $this->post('/api/program-submissions/pre-validate', $this->graceForm('PROGRAM SEPTEMBER 2026'), ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.cn_program_name', 'PROGRAM SEPTEMBER 2026')
            ->assertJsonPath('data.cn_program_mismatch', false)
            ->assertJsonPath('data.dp_program_mismatch', false);
    }

    public function test_marketing_service_fee_is_not_a_program_name(): void
    {
        $service = app(DocumentAnalysisService::class);

        $this->assertNull($service->programNameOrNull('MARKETING SERVICE FEE'));
        $this->assertNull($service->programNameOrNull(' - '));
        $this->assertSame('PROGRAM SEPTEMBER 2026', $service->programNameOrNull('PROGRAM SEPTEMBER 2026'));
    }

    public function test_pre_validate_does_not_flag_the_dealer_when_the_ai_reads_the_bill_to_company(): void
    {
        Storage::fake('public');

        // Invoice dari dealer untuk "Attention: CV. TOP SELULAR": AI keliru mengambil penerima tagihan sebagai dealer
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'dealer_name' => 'CV. TOP SELULAR',
                            'dealer_mismatch' => true,
                            'cn_program_name' => null,
                            'cn_program_mismatch' => false,
                            'is_complete' => false,
                            'cek_dokumen' => 'NAMA DEALER TIDAK SESUAI (CN)',
                            'status_potong_purchase' => 'BELUM BISA POTONG',
                            'keterangan' => "Nama dealer di formulir ('CV. GRACE MANDIRI UTAMA') berbeda dengan dokumen Credit Note ('CV. TOP SELULAR').",
                            'net_pay' => 3190258,
                            'doc_validation' => [
                                'cn' => ['status' => 'invalid', 'actual_type' => 'cn', 'message' => "Nama dealer di dokumen ('CV. TOP SELULAR') berbeda dengan Form ('CV. GRACE MANDIRI UTAMA')."],
                                'faktur' => ['status' => 'empty', 'actual_type' => 'none', 'message' => 'Faktur Pajak tidak diunggah'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        $response = $this->post('/api/program-submissions/pre-validate', [
            'program_name' => 'PROGRAM SEPTEMBER 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'DLDC6074',
            'dealer_name' => 'CV. GRACE MANDIRI UTAMA',
            'sales_name' => 'SANDY ARJAYAN',
            'credit_note_file' => UploadedFile::fake()->create('CN_1794383404_INVOICE209GRACE.pdf', 50, 'application/pdf'),
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonPath('success', true);
        // Nama file "CN_1794383404_INVOICE209GRACE.pdf" juga tidak dibaca sebagai nama toko
        $this->assertFalse($response->json('data.dealer_mismatch'));
        $this->assertNull($response->json('data.dealer_name'));
        $this->assertSame('valid', $response->json('data.doc_validation.cn.status'));
        $this->assertStringNotContainsString('DEALER', (string) $response->json('data.cek_dokumen'));
    }

    public function test_can_submit_public_program_form(): void
    {
        Storage::fake('public');
        // Dokumen masuk SeaweedFS / S3 (dipalsukan, tidak menyentuh storage asli)
        config(['filesystems.disks.s3.key' => 'test-key', 'filesystems.disks.s3.bucket' => 'scm']);
        Storage::fake('s3');

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'is_complete' => true,
                                'cek_dokumen' => 'LENGKAP',
                                'status_potong_purchase' => 'BISA DI POTONG',
                                'keterangan' => 'Semua dokumen lengkap dan valid',
                                'dealer_name' => 'Toko Jaya Selular',
                                'cn_program_name' => 'PROGRAM DSA FEBRUARI 2026',
                                'has_stamp' => true,
                                'has_signature' => true,
                                'has_npwp' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen CN valid.'],
                                    'faktur' => ['status' => 'empty', 'actual_type' => 'none', 'message' => 'Faktur tidak diperlukan untuk Non-PKP.'],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $cnFile = UploadedFile::fake()->create('credit_note_toko_jaya.pdf', 50, 'application/pdf');
        $agrFile = UploadedFile::fake()->create('agreement_toko_jaya.pdf', 50, 'application/pdf');

        $response = $this->postJson('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'IDME00789',
            'dealer_name' => 'Toko Jaya Selular',
            'sales_name' => 'SANDY ARJAYAN',
            'email' => 'toko@contoh.test',
            'whatsapp' => '081234567890',
            'credit_note_file' => $cnFile,
            'agreement_file' => $agrFile,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $this->assertDatabaseHas('program_submissions', [
            'dealer_name' => 'Toko Jaya Selular',
            'id_real' => 'IDME00789',
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'region' => 'BIG BANDUNG',
            'sales_name' => 'SANDY ARJAYAN',
            'whatsapp' => '081234567890',
        ]);

        $submission = ProgramSubmission::where('id_real', 'IDME00789')->first();
        $this->assertNotNull($submission);
        $this->assertCount(2, Storage::disk('s3')->files('Toko Jaya Selular/PROGRAM DSA FEBRUARI 2026'));
        $this->assertStringContainsString('Toko Jaya Selular/PROGRAM DSA FEBRUARI 2026/CN_', $submission->credit_note_url);
        $this->assertStringContainsString('Toko Jaya Selular/PROGRAM DSA FEBRUARI 2026/AGR_', $submission->agreement_url);
    }

    public function test_public_form_documents_fall_back_to_local_storage_when_the_s3_upload_fails(): void
    {
        Storage::fake('public');
        config(['filesystems.disks.s3.key' => 'test-key', 'filesystems.disks.s3.bucket' => 'scm']);
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'is_complete' => true,
                                'cek_dokumen' => 'LENGKAP',
                                'status_potong_purchase' => 'BISA DI POTONG',
                                'keterangan' => 'Semua dokumen lengkap dan valid',
                                'dealer_name' => 'Toko Jaya Selular',
                                'cn_program_name' => 'PROGRAM DSA FEBRUARI 2026',
                                'has_stamp' => true,
                                'has_signature' => true,
                                'has_npwp' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen CN valid.'],
                                    'faktur' => ['status' => 'empty', 'actual_type' => 'none', 'message' => 'Faktur tidak diperlukan untuk Non-PKP.'],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);
        // Disk S3 tidak melempar error: unggahan yang gagal mengembalikan false
        $failingS3 = Mockery::mock(FilesystemAdapter::class);
        $failingS3->shouldReceive('putFileAs')->andReturn(false);
        Storage::set('s3', $failingS3);

        $this->postJson('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'IDME00790',
            'dealer_name' => 'Toko Jaya Selular',
            'sales_name' => 'SANDY ARJAYAN',
            'email' => 'toko@contoh.test',
            'credit_note_file' => UploadedFile::fake()->create('credit_note_toko_jaya.pdf', 50, 'application/pdf'),
            'agreement_file' => UploadedFile::fake()->create('agreement_toko_jaya.pdf', 50, 'application/pdf'),
        ])->assertOk();

        $submission = ProgramSubmission::where('id_real', 'IDME00790')->firstOrFail();
        $this->assertStringContainsString('/storage/program_documents/', $submission->credit_note_url);
        Storage::disk('public')->assertExists(Str::after($submission->credit_note_url, '/storage/'));
        Storage::disk('public')->assertExists(Str::after($submission->agreement_url, '/storage/'));
    }

    public function test_cannot_submit_public_program_form_with_swapped_or_invalid_documents(): void
    {
        Storage::fake('public');

        Http::fake([
            'https://router.rizqis.com/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'is_complete' => false,
                                'cek_dokumen' => 'DOKUMEN TERTUKAR (CN (AGR), AGR (CN))',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'keterangan' => 'Dokumen tertukar.',
                                'doc_validation' => [
                                    'cn' => [
                                        'status' => 'swapped',
                                        'actual_type' => 'agr',
                                        'message' => 'File di slot Credit Note terdeteksi berisi Dokumen Agreement.',
                                    ],
                                    'agr' => [
                                        'status' => 'swapped',
                                        'actual_type' => 'cn',
                                        'message' => 'File di slot Agreement terdeteksi berisi Dokumen Credit Note.',
                                    ],
                                    'faktur' => [
                                        'status' => 'empty',
                                        'actual_type' => 'none',
                                        'message' => 'Faktur Pajak tidak diunggah',
                                    ],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        // CN slot contains Agreement, AGR slot contains CN
        $swappedCnFile = UploadedFile::fake()->create('agreement_toko_jaya.pdf', 50, 'application/pdf');
        $swappedAgrFile = UploadedFile::fake()->create('credit_note_toko_jaya.pdf', 50, 'application/pdf');

        $response = $this->post('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'IDME00789',
            'dealer_name' => 'Toko Jaya Selular',
            'sales_name' => 'SANDY ARJAYAN',
            'email' => 'toko@contoh.test',
            'whatsapp' => '081234567890',
            'credit_note_file' => $swappedCnFile,
            'agreement_file' => $swappedAgrFile,
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422);
        $response->assertJsonPath('success', false);
        $this->assertEquals('DOC_SWAPPED', $response->json('error_type'));

        // Ensure database does NOT contain this dirty submission
        $this->assertDatabaseMissing('program_submissions', [
            'dealer_name' => 'Toko Jaya Selular',
            'id_real' => 'IDME00789',
        ]);
    }

    public function test_cannot_submit_public_program_form_if_id_real_is_hyphen(): void
    {
        Storage::fake('public');

        $cnFile = UploadedFile::fake()->createWithContent('credit_note_toko_jaya.pdf', '%PDF-1.4 CN Toko Jaya');
        $agrFile = UploadedFile::fake()->createWithContent('agreement_toko_jaya.pdf', '%PDF-1.4 Agreement Toko Jaya');

        $response = $this->postJson('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => '-',
            'dealer_name' => 'Toko Jaya',
            'sales_name' => 'SANDY ARJAYAN',
            'email' => 'toko@contoh.test',
            'credit_note_file' => $cnFile,
            'agreement_file' => $agrFile,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('id_real');
    }

    public function test_public_form_autofills_dealer_name_from_credit_note_when_input_is_hyphen(): void
    {
        Storage::fake('public');
        config(['services.ai_router.api_key' => null, 'services.openai_compatible.api_key' => '']);
        Cache::forget(DocumentAnalysisService::CACHE_KEY_CONFIG);

        $cnFile = UploadedFile::fake()->createWithContent('credit_note_newco_cell.pdf', '%PDF-1.4 CN NEWCO CELL');
        $agrFile = UploadedFile::fake()->createWithContent('agreement_newco_cell.pdf', '%PDF-1.4 Agreement Newco Cell');

        $response = $this->postJson('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'IDME00999',
            'dealer_name' => '-', // User entered '-' to auto-read from CN
            'sales_name' => 'SANDY ARJAYAN',
            'email' => 'toko@contoh.test',
            'credit_note_file' => $cnFile,
            'agreement_file' => $agrFile,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $this->assertDatabaseHas('program_submissions', [
            'id_real' => 'IDME00999',
            'dealer_name' => 'Newco Cell',
        ]);
    }

    public function test_public_form_blocks_mismatched_dealer_name_unless_hyphen_is_used(): void
    {
        Storage::fake('public');
        config(['services.ai_router.api_key' => null, 'services.openai_compatible.api_key' => '']);
        Cache::forget(DocumentAnalysisService::CACHE_KEY_CONFIG);

        $cnFile = UploadedFile::fake()->createWithContent('credit_note_newco_cell.pdf', '%PDF-1.4 CN NEWCO CELL');
        $agrFile = UploadedFile::fake()->createWithContent('agreement_newco_cell.pdf', '%PDF-1.4 Agreement Newco Cell');

        // 1. Entering a different dealer name 'Ocean Cell' should be blocked
        $response = $this->postJson('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'IDME00998',
            'dealer_name' => 'Ocean Cell',
            'sales_name' => 'SANDY ARJAYAN',
            'email' => 'toko@contoh.test',
            'credit_note_file' => $cnFile,
            'agreement_file' => $agrFile,
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('success', false);
        $this->assertEquals('DEALER_MISMATCH', $response->json('error_type'));
        $this->assertDatabaseMissing('program_submissions', [
            'id_real' => 'IDME00998',
        ]);
    }

    public function test_can_filter_submissions_by_web_form_source(): void
    {
        $user = User::factory()->create();

        // 1. Spreadsheet source
        ProgramSubmission::create([
            'submission_timestamp' => '10/10/2026 12:00:00',
            'region' => 'BIG BANDUNG',
            'id_real' => 'IDME_SHEET_1',
            'dealer_name' => 'Sheet Dealer',
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'sales_name' => 'SANDY',
            'row_hash' => 'hash_sheet_test_1',
            'raw_data' => null,
        ]);

        // 2. Web form source
        ProgramSubmission::create([
            'submission_timestamp' => '10/10/2026 12:30:00',
            'region' => 'BIG CIREBON',
            'id_real' => 'IDME_WEB_1',
            'dealer_name' => 'Web Form Dealer',
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'sales_name' => 'AAB',
            'row_hash' => 'hash_web_test_1',
            'raw_data' => [
                'source' => 'web_form',
            ],
        ]);

        $response = $this->actingAs($user)->getJson('/api/program-submissions?source=web_form');
        $response->assertStatus(200);

        $data = $response->json('submissions.data');
        $this->assertNotEmpty($data);
        $ids = array_column($data, 'id_real');
        $this->assertContains('IDME_WEB_1', $ids);
        $this->assertNotContains('IDME_SHEET_1', $ids);
        $this->assertGreaterThanOrEqual(1, $response->json('web_form_total'));
    }

    public function test_get_and_save_spreadsheet_config(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $getRes = $this->getJson('/api/program-submissions/config');
        $getRes->assertOk()
            ->assertJsonStructure(['webapp_url', 'spreadsheet_url']);

        $postRes = $this->postJson('/api/program-submissions/config', [
            'url' => 'https://script.google.com/macros/s/test_custom_token/exec',
            'spreadsheet_url' => 'https://docs.google.com/spreadsheets/d/1rDYiHsNR43H44g2xyV-igyp1Ijv_jp8v8FblAMHqof8/edit?gid=0#gid=0',
        ]);

        $postRes->assertOk()
            ->assertJson([
                'success' => true,
                'configured_webapp_url' => 'https://script.google.com/macros/s/test_custom_token/exec',
                'configured_spreadsheet_url' => 'https://docs.google.com/spreadsheets/d/1rDYiHsNR43H44g2xyV-igyp1Ijv_jp8v8FblAMHqof8/edit?gid=0#gid=0',
            ]);
    }

    public function test_push_single_submission_to_spreadsheet(): void
    {
        config(['services.google_sheets.enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        Http::fake([
            'script.google.com/macros/s/*' => Http::response([
                'success' => true,
                'row' => 2,
            ], 200),
        ]);

        $sub = ProgramSubmission::create([
            'row_hash' => 'hash_test_push_sub',
            'submission_timestamp' => '02/10/2026 14:00:00',
            'region' => 'BIG BANDUNG',
            'id_real' => 'REAL-PUSH-1',
            'dealer_name' => 'DEALER PUSH TEST',
            'program_name' => 'PROGRAM REALME TEST',
            'sales_name' => 'SALES TEST',
            'whatsapp' => '081234567890',
            'credit_note_url' => 'https://example.com/cn.pdf',
            'agreement_url' => 'https://example.com/agr.pdf',
            'tax_invoice_url' => 'https://example.com/fp.pdf',
        ]);

        $res = $this->postJson("/api/program-submissions/{$sub->id}/push-spreadsheet");
        $res->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        Http::assertSent(function ($request) use ($sub) {
            $data = $request->data();

            return str_contains($request->url(), 'script.google.com/macros/s/') &&
                   $data['id_real'] === $sub->id_real &&
                   $data['dealer_name'] === $sub->dealer_name &&
                   count($data['row']) === 11;
        });
    }

    public function test_agreement_document_is_not_analyzed_or_sent_to_ai(): void
    {
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'dealer_name' => 'NEWCO CELL',
                            'cn_program_name' => 'PROGRAM DSA JULI 2026',
                            'status_potong_purchase' => 'BISA DI POTONG',
                            'cek_dokumen' => 'LENGKAP',
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        Cache::put('ai_router_config', [
            'base_url' => 'https://router.example.com/v1',
            'api_key' => 'test-key',
            'model' => 'test-model',
        ]);

        // Agreement dari dealer & program lain tetap lolos karena Agreement diambil dari data master
        $result = app(DocumentAnalysisService::class)->inspectDocumentFiles([
            'dealer_name' => 'NEWCO CELL',
            'program_name' => 'PROGRAM DSA JULI 2026',
        ], [
            'cn' => UploadedFile::fake()->createWithContent('CN_NEWCO_CELL.pdf', '%PDF-1.4 credit note'),
            'agr' => UploadedFile::fake()->createWithContent('AGR_OCEAN_CELL_PROGRAM_RENO_8.pdf', '%PDF-1.4 agreement'),
        ]);

        $this->assertFalse($result['agr_dealer_mismatch']);
        $this->assertFalse($result['agr_program_mismatch']);
        $this->assertArrayNotHasKey('agr', $result['doc_validation']);
        $this->assertSame('BISA DI POTONG', $result['status_potong_purchase']);
        $this->assertStringNotContainsString('AGR', $result['cek_dokumen']);

        Http::assertSent(fn ($request) => ! str_contains(json_encode($request->data()), 'AGREEMENT (AGR)'));
    }

    public function test_submit_form_succeeds_when_agreement_dealer_and_program_match(): void
    {
        Storage::fake('public');
        config(['services.ai_router.api_key' => '']);
        config(['services.openai_compatible.api_key' => '']);
        Cache::forget(DocumentAnalysisService::CACHE_KEY_CONFIG);

        $cnFile = UploadedFile::fake()->create('CN_NEWCO_CELL.pdf', 100, 'application/pdf');
        $agrFile = UploadedFile::fake()->create('AGR_PROGRAM_DSA_JULI_2026_NEWCO_CELL.pdf', 100, 'application/pdf');

        $response = $this->post('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM DSA JULI 2026',
            'region' => 'BIG CIREBON',
            'id_real' => 'BT2026',
            'dealer_name' => 'NEWCO CELL',
            'sales_name' => 'A HASYIM AKBAR',
            'email' => 'toko@contoh.test',
            'credit_note_file' => $cnFile,
            'agreement_file' => $agrFile,
        ], ['Accept' => 'application/json']);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);
    }

    public function test_submit_form_allows_minor_dealer_name_typos_such_as_newcoo_vs_newco(): void
    {
        Storage::fake('public');
        config(['services.ai_router.api_key' => '']);
        config(['services.openai_compatible.api_key' => '']);
        Cache::forget(DocumentAnalysisService::CACHE_KEY_CONFIG);

        $cnFile = UploadedFile::fake()->create('INVOICE-PROGRAM DSA JULI 2026-NEWCO CELL (DLKS2217).pdf', 100, 'application/pdf');
        $agrFile = UploadedFile::fake()->create('Agreement Realme CV Top-PKP (7) NEWCOO PROGRAM DSA JULI 2026.pdf', 100, 'application/pdf');

        $response = $this->post('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM DSA JULI 2026',
            'region' => 'BIG CIREBON',
            'id_real' => 'DLKS2217',
            'dealer_name' => 'NEWCOO CELL',
            'sales_name' => 'A HASYIM AKBAR',
            'email' => 'toko@contoh.test',
            'credit_note_file' => $cnFile,
            'agreement_file' => $agrFile,
        ], ['Accept' => 'application/json']);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);
    }

    public function test_dealer_name_matching_handles_minor_typos_and_extra_letters(): void
    {
        $service = app(DocumentAnalysisService::class);

        // Matching cases (missing/extra O, double letters, minor typos)
        $this->assertTrue($service->isDealerNameMatching('NEWCOO CELL', 'NEWCO CELL'));
        $this->assertTrue($service->isDealerNameMatching('NEWCO CELL', 'NEWCOO CELL'));
        $this->assertTrue($service->isDealerNameMatching('NEWCOOOO CELL', 'NEWCO CELL'));
        $this->assertTrue($service->isDealerNameMatching('NEWCOO', 'NEWCO'));
        $this->assertTrue($service->isDealerNameMatching('CV NEWCO CELL', 'NEWCO CELL'));
        $this->assertTrue($service->isDealerNameMatching('NEWCO CELLULAR', 'NEWCO CELL'));
        $this->assertTrue($service->isDealerNameMatching('SAMSUNG CELL', 'SAMSUN CELL'));

        // Non-matching cases (completely different dealers)
        $this->assertFalse($service->isDealerNameMatching('NEWCO CELL', 'OCEAN CELL'));
        $this->assertFalse($service->isDealerNameMatching('OCEAN CELL', 'NEWCO CELL'));
        $this->assertFalse($service->isDealerNameMatching('BINTANG CELL', 'NEWCO CELL'));
    }

    public function test_inspect_document_files_overrides_ai_mismatch_when_typo_matches(): void
    {
        Cache::flush();
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'NEWCO CELL',
                                'dealer_mismatch' => true,
                                'cn_program_name' => 'PROGRAM DSA JULI 2026',
                                'cn_program_mismatch' => false,
                                'is_complete' => false,
                                'cek_dokumen' => 'NAMA DEALER TIDAK SESUAI (CN)',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'keterangan' => "Nama dealer di formulir ('NEWCOO CELL') berbeda dengan dokumen Credit Note ('NEWCO CELL').",
                                'has_stamp' => true,
                                'has_signature' => true,
                                'has_npwp' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => [
                                        'status' => 'invalid',
                                        'actual_type' => 'cn',
                                        'message' => "Nama dealer di dokumen ('NEWCO CELL') berbeda dengan Form ('NEWCOO CELL').",
                                    ],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $service = app(DocumentAnalysisService::class);

        $cnFile = UploadedFile::fake()->create('CN_NEWCO_CELL.pdf', 100, 'application/pdf');
        $agrFile = UploadedFile::fake()->create('AGR_NEWCO_CELL.pdf', 100, 'application/pdf');

        $result = $service->inspectDocumentFiles([
            'dealer_name' => 'NEWCOO CELL',
            'program_name' => 'PROGRAM DSA JULI 2026',
        ], [
            'cn' => $cnFile,
            'agr' => $agrFile,
        ]);

        $this->assertFalse($result['dealer_mismatch']);
        $this->assertFalse($result['agr_dealer_mismatch']);
        $this->assertEquals('valid', $result['doc_validation']['cn']['status']);
        $this->assertArrayNotHasKey('agr', $result['doc_validation']);
    }

    public function test_detects_and_rejects_merged_or_duplicate_documents(): void
    {
        $service = app(DocumentAnalysisService::class);

        $cnFile = UploadedFile::fake()->create('dokumen_gabung.pdf', 100, 'application/pdf');
        $agrFile = UploadedFile::fake()->create('dokumen_gabung.pdf', 100, 'application/pdf');

        $result = $service->heuristicDocumentInspection([
            'dealer_name' => 'Abadi Cell',
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
        ], [
            'cn' => $cnFile,
            'agr' => $agrFile,
        ]);

        $this->assertTrue($result['has_invalid']);
        $this->assertEquals('invalid', $result['doc_validation']['cn']['status']);
        $this->assertEquals('merged', $result['doc_validation']['cn']['actual_type']);
        $this->assertEquals('invalid', $result['doc_validation']['agr']['status']);
        $this->assertEquals('merged', $result['doc_validation']['agr']['actual_type']);
        $this->assertStringContainsString('DIGABUNG', $result['cek_dokumen']);
        $this->assertEquals('BELUM BISA POTONG', $result['status_potong_purchase']);
    }

    public function test_pre_validate_detects_cn_dealer_and_program_mismatch(): void
    {
        $service = app(DocumentAnalysisService::class);

        // Upload CN file named with OCCEAN SPACE and PROGRAM DSA FERUARI
        $cnFile = UploadedFile::fake()->create('CN_OCCEAN_SPACE_PROGRAM_DSA_FERUARI.pdf', 100, 'application/pdf');

        $result = $service->heuristicDocumentInspection([
            'dealer_name' => 'rez',
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
        ], [
            'cn' => $cnFile,
            'agr' => null,
            'faktur' => null,
        ]);

        $this->assertTrue($result['dealer_mismatch'], 'Dealer mismatch should be true when rez vs OCCEAN SPACE');
        $this->assertTrue($result['cn_program_mismatch'], 'CN program mismatch should be true when FEBRUARI 2026 vs FERUARI');
        $this->assertEquals('invalid', $result['doc_validation']['cn']['status']);
        $this->assertEqualsIgnoringCase('OCCEAN SPACE', $result['dealer_name']);
        $this->assertEqualsIgnoringCase('PROGRAM DSA FERUARI', $result['cn_program_name']);
        $this->assertStringContainsString('DEALER & PROGRAM TIDAK SESUAI', $result['cek_dokumen']);
    }

    public function test_submit_form_blocks_when_cn_dealer_and_program_mismatched(): void
    {
        Storage::fake('public');
        config(['services.ai_router.api_key' => '']);
        config(['services.openai_compatible.api_key' => '']);
        Cache::forget(DocumentAnalysisService::CACHE_KEY_CONFIG);

        $cnFile = UploadedFile::fake()->create('CN_OCCEAN_SPACE_PROGRAM_DSA_FERUARI.pdf', 100, 'application/pdf');
        $agrFile = UploadedFile::fake()->create('AGR_OCCEAN_SPACE.pdf', 100, 'application/pdf');

        $response = $this->postJson('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM DSA FEBRUARI 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'IDME12345',
            'dealer_name' => 'rez',
            'sales_name' => 'AGUS',
            'email' => 'toko@contoh.test',
            'credit_note_file' => $cnFile,
            'agreement_file' => $agrFile,
        ]);

        $response->assertStatus(422);
        $this->assertFalse($response->json('success'));
        $this->assertStringContainsString('tidak sesuai dengan dokumen Credit Note', $response->json('message'));
    }

    public function test_standard_document_filenames_are_read_as_clean_dealer_and_program_names(): void
    {
        $service = app(DocumentAnalysisService::class);
        $doc = fn (string $name) => ['has_file' => true, 'name' => $name, 'text' => ''];

        $cn = $doc('INVOICE-PROGRAM DSA JANUARI 2026-LA FAMILY SUBANG (DLJH1517) - Telemarketing Big Karawang (1).pdf');
        $this->assertSame('LA FAMILY SUBANG', $service->extractDealerNameFromCn($cn));
        $this->assertSame('PROGRAM DSA JANUARI 2026', $service->extractProgramNameFromDoc($cn));

        // Program yang mengandung tanda hubung tetap utuh
        $this->assertSame('PROGRAM ST Q2 REALME MEI-JUNI 2026', $service->extractProgramNameFromDoc($doc('INVOICE-PROGRAM ST Q2 REALME MEI-JUNI 2026-TOKO ABC (X1).pdf')));

        // Bagian "Telemarketing ..." & kata "Realme" bukan nama dealer
        $this->assertSame('Cv Top', $service->extractDealerNameFromAgr($doc('Agreement Realme CV Top - Telemarketing Big Karawang.pdf')));

        // Nama program MSI yang kata "Program"-nya di tengah (tidak terpotong jadi "Program October 2026")
        $msiNamed = $doc('Key Model Sell Out Program - October 2026.pdf');
        $this->assertSame('KEY MODEL SELL OUT PROGRAM-OCTOBER 2026', $service->extractProgramNameFromDoc($msiNamed));
        $this->assertTrue($service->isProgramNameMatching('Key Model Sell Out Program – October 2026', $service->extractProgramNameFromDoc($msiNamed)));

        $msiUnderscore = $doc('CN_Key_Model_Sell_Out_Program_October_2026.pdf');
        $this->assertSame('KEY MODEL SELL OUT PROGRAM OCTOBER 2026', $service->extractProgramNameFromDoc($msiUnderscore));
        $this->assertTrue($service->isProgramNameMatching('Key Model Sell Out Program – October 2026', $service->extractProgramNameFromDoc($msiUnderscore)));

        // Teks invoice MSI dengan "Program - October 2026" di tengah kalimat tidak terpotong menjadi "October 2026 ..."
        $msiTextDoc = [
            'has_file' => true,
            'name' => 'CamScanner 22-12-2026.pdf',
            'text' => 'INVOICE MAXIMUS PONSEL INHUL MARKETING SERVICE FEE Key Model Sell Out Program - October 2026 MAXIMUS PONSEL INHUL',
        ];
        $this->assertSame('Key Model Sell Out Program - October 2026', $service->extractProgramNameFromDoc($msiTextDoc));

        // Nama file generik "Program October 2026.pdf" tetap cocok untuk bulan/tahun yang sama, tapi tetap menolak bulan berbeda atau Sell Through vs Sell Out
        $this->assertTrue($service->isProgramNameMatching('Key Model Sell Out Program – October 2026', 'Program October 2026'));
        $this->assertFalse($service->isProgramNameMatching('Key Model Sell Out Program – September 2026', 'Program October 2026'));
        $this->assertFalse($service->isProgramNameMatching('Key Model Sell Out Program – October 2026', 'Key Model Sell Through Program – October 2026'));
    }

    public function test_document_inspection_reuses_ai_result_for_same_documents_and_input(): void
    {
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'is_complete' => true,
                            'cek_dokumen' => 'LENGKAP',
                            'status_potong_purchase' => 'BISA DI POTONG',
                            'keterangan' => 'OK',
                            'dpp' => 450450,
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        Cache::put('ai_router_config', [
            'base_url' => 'https://router.example.com/v1',
            'api_key' => 'test-key',
            'model' => 'test-model',
        ]);

        $payload = fn (string $dealerName) => [
            'program_name' => 'PROGRAM DSA AGUSTUS 2026',
            'region' => 'BIG CIREBON',
            'id_real' => 'IDME00123',
            'dealer_name' => $dealerName,
            'sales_name' => 'ANDI',
            'credit_note_file' => UploadedFile::fake()->createWithContent('cn.pdf', '%PDF-1.4 credit note'),
            'agreement_file' => UploadedFile::fake()->createWithContent('agr.pdf', '%PDF-1.4 agreement'),
        ];

        // Cek saat klik Kirim lalu disimpan: dokumen & isian sama -> AI cukup dipanggil sekali
        $this->post('/api/program-submissions/pre-validate', $payload('BERKAH CELL'), ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/program-submissions/pre-validate', $payload('BERKAH CELL'), ['Accept' => 'application/json'])->assertOk();
        Http::assertSentCount(1);

        // Isian berubah -> dicek ulang ke AI
        $this->post('/api/program-submissions/pre-validate', $payload('BERKAH CELLULAR'), ['Accept' => 'application/json'])->assertOk();
        Http::assertSentCount(2);
    }

    public function test_inspect_document_files_without_signature_sets_belum_bisa_potong_and_ttd_belum_ada(): void
    {
        Cache::flush();
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'NAZMY CELL GARUT',
                                'dealer_mismatch' => false,
                                'cn_program_name' => 'PROGRAM DSA OKTOBER 2026',
                                'cn_program_mismatch' => false,
                                'is_complete' => false,
                                'cek_dokumen' => 'TTD BELUM ADA',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'keterangan' => 'Dokumen Credit Note / Invoice belum ditandatangani oleh pihak dealer.',
                                'dpp' => 315315,
                                'dpp_lain' => 0,
                                'ppn' => 0,
                                'nilai_pph' => 7883,
                                'net_pay' => 307432,
                                'has_stamp' => false,
                                'has_signature' => false,
                                'has_npwp' => true,
                                'note_pph' => 'CAP? TTD?',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen diunggah'],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $service = app(DocumentAnalysisService::class);
        $result = $service->inspectDocumentFiles([
            'dealer_name' => 'NAZMY CELL GARUT',
            'program_name' => 'PROGRAM DSA OKTOBER 2026',
        ], [
            'cn' => UploadedFile::fake()->create('CN_NAZMY.pdf', 100, 'application/pdf'),
        ]);

        $this->assertFalse($result['is_clean']);
        $this->assertSame('BELUM BISA POTONG', $result['status_potong_purchase']);
        $this->assertSame('TTD BELUM ADA', $result['cek_dokumen']);
        $this->assertFalse($result['audit']['has_signature']);
        $this->assertStringContainsString('TTD?', $result['audit']['note_pph']);
        $this->assertSame('invalid', $result['doc_validation']['cn']['status']);
    }

    public function test_inspect_document_files_handles_dpp_nilai_lain_and_corrects_net_pay(): void
    {
        Cache::flush();
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'PANGLIMA PONSEL _ CV ZABEELA BINTANG USAHA',
                                'dealer_mismatch' => false,
                                'cn_program_name' => 'PROGRAM DSA OKTOBER 2026',
                                'cn_program_mismatch' => false,
                                'is_complete' => true,
                                'cek_dokumen' => 'LENGKAP',
                                'status_potong_purchase' => 'BISA DI POTONG',
                                'keterangan' => 'Dokumen lengkap',
                                'dpp' => 891892,
                                'dpp_lain' => 891892,
                                'ppn' => 107027,
                                'nilai_pph' => 19459,
                                'net_pay' => 998919, // Angka salah dari AI
                                'has_stamp' => true,
                                'has_signature' => true,
                                'has_npwp' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen diunggah'],
                                    'faktur' => ['status' => 'valid', 'actual_type' => 'faktur', 'message' => 'Dokumen diunggah'],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $service = app(DocumentAnalysisService::class);
        $result = $service->inspectDocumentFiles([
            'dealer_name' => 'PANGLIMA PONSEL _ CV ZABEELA BINTANG USAHA',
            'program_name' => 'PROGRAM DSA OKTOBER 2026',
            'dpp' => 972973,
            'dpp_lain' => 891891.92,
            'ppn' => 107027,
            'nilai_pph' => 19459,
            'net_pay' => 1060541,
        ], [
            'cn' => UploadedFile::fake()->create('CN_ZABEELA.pdf', 100, 'application/pdf'),
            'faktur' => UploadedFile::fake()->create('FAKTUR_ZABEELA.pdf', 100, 'application/pdf'),
        ]);

        $this->assertEquals(972973.0, $result['financial']['dpp']);
        $this->assertEquals(1060541.0, $result['financial']['net_pay']);
    }

    public function test_inspect_document_files_accepts_signature_over_stamp_pattern(): void
    {
        Cache::flush();
        // Dokumen dengan pola tanda tangan dan cap toko (seperti BERKAT CELL PURWAKARTA):
        // Diakui sah dengan has_stamp: true, has_signature: true, note_pph: 'ok', status: 'BISA DI POTONG'
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'BERKAT CELL PURWAKARTA',
                                'dealer_mismatch' => false,
                                'cn_program_name' => 'PROGRAM DSA OKTOBER 2026',
                                'cn_program_mismatch' => false,
                                'is_complete' => true,
                                'cek_dokumen' => 'LENGKAP',
                                'status_potong_purchase' => 'BISA DI POTONG',
                                'keterangan' => 'Dokumen Credit Note lengkap dan valid.',
                                'dpp' => 486486,
                                'dpp_lain' => 0,
                                'ppn' => 0,
                                'nilai_pph' => 12162,
                                'net_pay' => 474324,
                                'has_stamp' => true,
                                'has_signature' => true,
                                'has_npwp' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen Credit Note terverifikasi.'],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $service = app(DocumentAnalysisService::class);
        $result = $service->inspectDocumentFiles([
            'dealer_name' => 'BERKAT CELL PURWAKARTA',
            'program_name' => 'PROGRAM DSA OKTOBER 2026',
            'dpp' => 486486,
            'net_pay' => 474324,
        ], [
            'cn' => UploadedFile::fake()->create('CN_BERKAT.pdf', 100, 'application/pdf'),
        ]);

        // Dokumen dengan tanda tangan menimpa cap toko wajib diakui sah dan bisa dipotong
        $this->assertTrue($result['is_clean']);
        $this->assertSame('BISA DI POTONG', $result['status_potong_purchase']);
        $this->assertSame('LENGKAP', $result['cek_dokumen']);
        $this->assertTrue($result['audit']['has_signature']);
        $this->assertTrue($result['audit']['has_stamp']);
        $this->assertSame('ok', $result['audit']['note_pph']);
        $this->assertSame('valid', $result['doc_validation']['cn']['status']);
    }

    public function test_inspect_document_files_accepts_stamp_only_document_without_handwritten_signature(): void
    {
        Cache::flush();
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'PT AGRES INFO TEKNOLOGI',
                                'dealer_mismatch' => false,
                                'cn_program_name' => 'INSENTIF FL SO MOTOPAD OKTOBER 2026',
                                'cn_program_mismatch' => false,
                                'is_complete' => true,
                                'cek_dokumen' => 'LENGKAP',
                                'status_potong_purchase' => 'BISA DI POTONG',
                                'keterangan' => 'Dokumen memiliki cap resmi toko.',
                                'dpp' => 26923423,
                                'dpp_lain' => 0,
                                'ppn' => 0,
                                'nilai_pph' => 538468,
                                'net_pay' => 26384955,
                                'has_stamp' => true,
                                'has_signature' => false,
                                'has_npwp' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen Credit Note terverifikasi.'],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $service = app(DocumentAnalysisService::class);
        $result = $service->inspectDocumentFiles([
            'dealer_name' => 'PT AGRES INFO TEKNOLOGI',
            'program_name' => 'INSENTIF FL SO MOTOPAD OKTOBER 2026',
        ], [
            'cn' => UploadedFile::fake()->create('CN_AGRES_STAMPED.pdf', 100, 'application/pdf'),
        ]);

        $this->assertTrue($result['is_clean']);
        $this->assertSame('BISA DI POTONG', $result['status_potong_purchase']);
        $this->assertSame('LENGKAP', $result['cek_dokumen']);
        $this->assertTrue($result['audit']['has_stamp']);
        $this->assertSame('valid', $result['doc_validation']['cn']['status']);
    }

    public function test_inspect_document_files_blocks_raw_unsigned_system_dompdf_even_if_ai_hallucinates_signature(): void
    {
        Cache::flush();
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'PT.AGRES INFO TEKNOLOGI',
                                'dealer_mismatch' => false,
                                'cn_program_name' => 'INSENTIF FL SO MOTOPAD OKTOBER 2026',
                                'cn_program_mismatch' => false,
                                'is_complete' => true,
                                'cek_dokumen' => 'LENGKAP',
                                'status_potong_purchase' => 'BISA DI POTONG',
                                'keterangan' => 'Dokumen lengkap.',
                                'dpp' => 26923423,
                                'dpp_lain' => 0,
                                'ppn' => 0,
                                'nilai_pph' => 538468,
                                'net_pay' => 26384955,
                                'has_stamp' => true,
                                'has_signature' => true,
                                'has_npwp' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen Credit Note terverifikasi.'],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $dompdfBytes = Pdf::loadHTML(
            '<html><body><h1>INVOICE</h1><p>PT.AGRES INFO TEKNOLOGI</p><p>Ditujukan Kepada: PT MEDIA SELULAR INDONESIA</p></body></html>'
        )->output();

        $service = app(DocumentAnalysisService::class);
        $this->assertTrue($service->isUnsignedSystemGeneratedPdf($dompdfBytes));

        $result = $service->inspectDocumentFiles([
            'dealer_name' => 'PT.AGRES INFO TEKNOLOGI',
            'program_name' => 'INSENTIF FL SO MOTOPAD OKTOBER 2026',
        ], [
            'cn' => UploadedFile::fake()->createWithContent('CN_RAW_DOMPDF.pdf', $dompdfBytes),
        ]);

        $this->assertFalse($result['is_clean']);
        $this->assertTrue($result['has_invalid']);
        $this->assertSame('BELUM BISA POTONG', $result['status_potong_purchase']);
        $this->assertSame('TTD BELUM ADA', $result['cek_dokumen']);
        $this->assertFalse($result['audit']['has_signature']);
        $this->assertFalse($result['audit']['has_stamp']);
        $this->assertSame('invalid', $result['doc_validation']['cn']['status']);
    }

    public function test_inspect_document_files_blocks_when_ai_vision_fails_with_503_instead_of_approving_unsigned_cn(): void
    {
        Cache::flush();
        Cache::put(DocumentAnalysisService::CACHE_KEY_CONFIG, [
            'base_url' => 'https://router.example.com/v1',
            'api_key' => 'test-key',
            'model' => 'test-model',
        ]);
        Http::fake(['*' => Http::response(['error' => 'Service Unavailable'], 503)]);

        $service = app(DocumentAnalysisService::class);
        $result = $service->inspectDocumentFiles([
            'dealer_name' => 'PT. DISTRIBUTOR GADGET INDONESIA',
            'program_name' => 'INSENTIF FL SO MOTOPAD NOVEMBER 2026',
        ], [
            'cn' => UploadedFile::fake()->createWithContent('CN_DGI.pdf', '%PDF-1.4 scanned content without signature'),
        ]);

        $this->assertFalse($result['is_clean']);
        $this->assertTrue($result['has_invalid']);
        $this->assertSame('BELUM BISA POTONG', $result['status_potong_purchase']);
        $this->assertSame('VERIFIKASI TTD GAGAL', $result['cek_dokumen']);
        $this->assertSame('invalid', $result['doc_validation']['cn']['status']);
    }

    public function test_msi_unsigned_invoice_with_signed_dealer_invoice_passes_verification(): void
    {
        Cache::flush();
        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'PT. CHANDRA MEGA PONSELINDO',
                                'dealer_mismatch' => false,
                                'cn_program_name' => 'INSENTIF FL SO MOTOPAD NOVEMBER 2026',
                                'cn_program_mismatch' => false,
                                'is_complete' => false,
                                'cek_dokumen' => 'TTD BELUM ADA',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'keterangan' => 'Belum ada TTD',
                                'dpp' => 81081,
                                'dpp_lain' => 0,
                                'ppn' => 0,
                                'nilai_pph' => 1622,
                                'net_pay' => 79459,
                                'has_stamp' => false,
                                'has_signature' => false,
                                'has_npwp' => true,
                                'note_pph' => 'TTD? CAP?',
                                'doc_validation' => [
                                    'cn' => ['status' => 'invalid', 'actual_type' => 'cn', 'message' => 'Dokumen Credit Note / Invoice belum ada tanda tangan maupun cap/stempel dari pihak dealer.'],
                                ],
                            ]),
                        ],
                    ]],
                ], 200)
                ->push([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'has_signature' => true,
                                'has_stamp' => true,
                            ]),
                        ],
                    ]],
                ], 200),
        ]);

        $dompdfBytes = Pdf::loadHTML('<html><body><h1>INVOICE</h1><p>PT. CHANDRA MEGA PONSELINDO</p></body></html>')->output();
        $dealerPdf = UploadedFile::fake()->createWithContent('invoice_toko_ttd.pdf', '%PDF-1.4 scanned signed dealer invoice');

        $result = app(DocumentAnalysisService::class)->inspectDocumentFiles([
            'dealer_name' => 'PT. CHANDRA MEGA PONSELINDO',
            'program_name' => 'INSENTIF FL SO MOTOPAD NOVEMBER 2026',
        ], [
            'cn' => UploadedFile::fake()->createWithContent('CN_MSI_RAW.pdf', $dompdfBytes),
            'dealer_cns' => [$dealerPdf],
        ]);

        $this->assertTrue($result['is_clean']);
        $this->assertFalse($result['has_invalid']);
        $this->assertSame('BISA DI POTONG', $result['status_potong_purchase']);
        $this->assertSame('LENGKAP', $result['cek_dokumen']);
        $this->assertTrue($result['audit']['has_signature']);
        $this->assertTrue($result['audit']['has_stamp']);
        $this->assertSame('ok', $result['audit']['note_pph']);
        $this->assertSame('valid', $result['doc_validation']['cn']['status']);
    }

    public function test_msi_unsigned_invoice_with_unsigned_dealer_invoice_is_rejected(): void
    {
        Cache::flush();
        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'PT. AGRES INFO TEKNOLOGI',
                                'dealer_mismatch' => false,
                                'cn_program_name' => 'INSENTIF FL SO MOTOPAD OKTOBER 2026',
                                'cn_program_mismatch' => false,
                                'is_complete' => false,
                                'cek_dokumen' => 'TTD BELUM ADA',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'dpp' => 26923423,
                                'dpp_lain' => 0,
                                'ppn' => 0,
                                'nilai_pph' => 538468,
                                'net_pay' => 26384955,
                                'has_stamp' => false,
                                'has_signature' => false,
                                'has_npwp' => true,
                                'note_pph' => 'TTD? CAP?',
                                'doc_validation' => [
                                    'cn' => ['status' => 'invalid', 'actual_type' => 'cn', 'message' => 'Belum ada TTD.'],
                                ],
                            ]),
                        ],
                    ]],
                ], 200)
                ->push([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'has_signature' => false,
                                'has_stamp' => false,
                            ]),
                        ],
                    ]],
                ], 200),
        ]);

        $dompdfBytes = Pdf::loadHTML('<html><body><h1>INVOICE</h1><p>PT. AGRES INFO TEKNOLOGI</p></body></html>')->output();
        $dealerPdf = UploadedFile::fake()->createWithContent('invoice_toko_kosong.pdf', '%PDF-1.4 dealer invoice without signature');

        $result = app(DocumentAnalysisService::class)->inspectDocumentFiles([
            'dealer_name' => 'PT. AGRES INFO TEKNOLOGI',
            'program_name' => 'INSENTIF FL SO MOTOPAD OKTOBER 2026',
        ], [
            'cn' => UploadedFile::fake()->createWithContent('CN_MSI_RAW.pdf', $dompdfBytes),
            'dealer_cns' => [$dealerPdf],
        ]);

        $this->assertFalse($result['is_clean']);
        $this->assertTrue($result['has_invalid']);
        $this->assertSame('BELUM BISA POTONG', $result['status_potong_purchase']);
        $this->assertSame('TTD BELUM ADA', $result['cek_dokumen']);
        $this->assertFalse($result['audit']['has_signature']);
        $this->assertFalse($result['audit']['has_stamp']);
        $this->assertSame('invalid', $result['doc_validation']['cn']['status']);
    }

    public function test_pribadi_pkp_faktur_pajak_matches_npwp_name_and_allows_pre_validate_and_submit(): void
    {
        Storage::fake('public');
        Cache::flush();

        Dealer::create([
            'kode_bt' => 'BT08644',
            'id_realme' => 'DLBC8644',
            'dealer_name' => 'MITRA PONSEL',
            'region' => 'CIKAMPEK',
            'npwp' => '6172022007910001',
            'npwp_name' => 'JULIANTO',
            'npwp_type' => 'PRIBADI PKP',
            'email' => 'mitraponsel@contoh.test',
            'is_active' => true,
        ]);

        // Simulasi AI yang keliru membandingkan Nama PKP (JULIANTO) dengan nama toko (MITRA PONSEL)
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'MITRA PONSEL',
                                'dealer_mismatch' => false,
                                'cn_program_name' => 'PROGRAM DSA OKTOBER 2026',
                                'cn_program_mismatch' => false,
                                'is_complete' => false,
                                'cek_dokumen' => 'DOKUMEN TIDAK SESUAI (FAKTUR)',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'keterangan' => 'Nama PKP pada Faktur Pajak (JULIANTO) tidak sesuai dengan nama dealer (MITRA PONSEL).',
                                'dpp' => 405405,
                                'dpp_lain' => 371621,
                                'ppn' => 44595,
                                'nilai_pph' => 10135,
                                'net_pay' => 439865,
                                'no_faktur' => '04002600489926455',
                                'tgl_faktur' => '16/11/2026',
                                'has_stamp' => true,
                                'has_signature' => true,
                                'has_npwp' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen Credit Note terverifikasi.'],
                                    'faktur' => [
                                        'status' => 'invalid',
                                        'actual_type' => 'faktur',
                                        'message' => 'Nama PKP pada Faktur Pajak (JULIANTO) tidak sesuai dengan nama dealer (MITRA PONSEL).',
                                    ],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
            '*' => Http::response(['success' => true], 200),
        ]);

        $cnFile = UploadedFile::fake()->create('CN_MITRA_PONSEL.pdf', 100, 'application/pdf');
        $agrFile = UploadedFile::fake()->create('AGR_MITRA_PONSEL.pdf', 100, 'application/pdf');
        $fakturFile = UploadedFile::fake()->create('OutputTaxInvoice-6172022007910001.pdf', 100, 'application/pdf');

        $preValidate = $this->post('/api/program-submissions/pre-validate', [
            'program_name' => 'PROGRAM DSA OKTOBER 2026',
            'region' => 'CIKAMPEK',
            'id_real' => 'DLBC8644',
            'kode_bt' => 'BT08644',
            'dealer_name' => 'MITRA PONSEL',
            'sales_name' => 'JULIANTO',
            'is_pkp' => true,
            'credit_note_file' => $cnFile,
            'tax_invoice_file' => $fakturFile,
        ], ['Accept' => 'application/json']);

        $preValidate->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.is_clean', true)
            ->assertJsonPath('data.has_invalid', false)
            ->assertJsonPath('data.status_potong_purchase', 'BISA DI POTONG')
            ->assertJsonPath('data.cek_dokumen', 'LENGKAP')
            ->assertJsonPath('data.doc_validation.faktur.status', 'valid');

        // Pastikan data jenis_npwp, nama_npwp, dan npwp dari Master Dealer ikut dikirim ke AI
        Http::assertSent(function ($request) {
            $userText = (string) ($request['messages'][1]['content'][0]['text'] ?? '');

            return str_contains($userText, '"jenis_npwp":"PRIBADI PKP"')
                && str_contains($userText, '"nama_npwp":"JULIANTO"')
                && str_contains($userText, '"npwp":"6172022007910001"');
        });

        $submit = $this->postJson('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM DSA OKTOBER 2026',
            'region' => 'CIKAMPEK',
            'id_real' => 'DLBC8644',
            'kode_bt' => 'BT08644',
            'dealer_name' => 'MITRA PONSEL',
            'sales_name' => 'JULIANTO',
            'whatsapp' => '081213361551',
            'is_pkp' => true,
            'credit_note_file' => $cnFile,
            'agreement_file' => $agrFile,
            'tax_invoice_file' => $fakturFile,
        ]);

        $submit->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status_potong_purchase', 'BISA DI POTONG')
            ->assertJsonPath('doc_validation.faktur.status', 'valid');
    }

    public function test_pribadi_pkp_faktur_pajak_rejects_mismatched_npwp_name(): void
    {
        Storage::fake('public');
        Cache::flush();

        Dealer::create([
            'kode_bt' => 'BT08645',
            'id_realme' => 'DLBC8645',
            'dealer_name' => 'MITRA PONSEL',
            'region' => 'CIKAMPEK',
            'npwp' => '6172022007910001',
            'npwp_name' => 'JULIANTO',
            'npwp_type' => 'PRIBADI PKP',
            'is_active' => true,
        ]);

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'MITRA PONSEL',
                                'dealer_mismatch' => false,
                                'cn_program_name' => 'PROGRAM DSA OKTOBER 2026',
                                'cn_program_mismatch' => false,
                                'faktur_pkp_name' => 'BUDI SANTOSO',
                                'faktur_npwp' => '9999999999999999',
                                'is_complete' => true,
                                'cek_dokumen' => 'LENGKAP',
                                'status_potong_purchase' => 'BISA DI POTONG',
                                'keterangan' => 'Lengkap',
                                'dpp' => 405405,
                                'ppn' => 44595,
                                'nilai_pph' => 10135,
                                'net_pay' => 439865,
                                'has_stamp' => true,
                                'has_signature' => true,
                                'has_npwp' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen CN valid.'],
                                    'faktur' => ['status' => 'valid', 'actual_type' => 'faktur', 'message' => 'Dokumen Faktur valid.'],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $preValidate = $this->post('/api/program-submissions/pre-validate', [
            'program_name' => 'PROGRAM DSA OKTOBER 2026',
            'region' => 'CIKAMPEK',
            'id_real' => 'DLBC8645',
            'kode_bt' => 'BT08645',
            'dealer_name' => 'MITRA PONSEL',
            'sales_name' => 'JULIANTO',
            'is_pkp' => true,
            'credit_note_file' => UploadedFile::fake()->create('CN_MITRA_PONSEL.pdf', 100, 'application/pdf'),
            'tax_invoice_file' => UploadedFile::fake()->create('FAKTUR_ORANG_LAIN.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json']);

        $preValidate->assertOk()
            ->assertJsonPath('data.is_clean', false)
            ->assertJsonPath('data.has_invalid', true)
            ->assertJsonPath('data.status_potong_purchase', 'BELUM BISA POTONG')
            ->assertJsonPath('data.doc_validation.faktur.status', 'invalid');

        $this->assertStringContainsString('BUDI SANTOSO', (string) $preValidate->json('data.doc_validation.faktur.message'));
        $this->assertStringContainsString('JULIANTO', (string) $preValidate->json('data.doc_validation.faktur.message'));
    }

    public function test_faktur_pajak_matches_via_npwp_number_including_15_vs_16_digit_and_nitku(): void
    {
        Cache::flush();
        $service = app(DocumentAnalysisService::class);

        $this->assertTrue($service->isNpwpMatching('6172022007910001', '6172022007910001'));
        $this->assertTrue($service->isNpwpMatching('6172022007910001000000', '6172022007910001'));
        $this->assertTrue($service->isNpwpMatching('31.352.339.1-426.000', '0313523391426000'));
        $this->assertFalse($service->isNpwpMatching('6172022007910001', '9999999999999999'));
        $this->assertFalse($service->isNpwpMatching('0000000000000000', '0000000000000000'));

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'MITRA PONSEL',
                                'dealer_mismatch' => false,
                                'cn_program_name' => 'PROGRAM DSA OKTOBER 2026',
                                'cn_program_mismatch' => false,
                                'faktur_pkp_name' => 'JULIANTO',
                                'faktur_npwp' => '6172022007910001000000',
                                'cn_npwp' => '6172022007910001',
                                'is_complete' => false,
                                'cek_dokumen' => 'DOKUMEN TIDAK SESUAI (FAKTUR)',
                                'status_potong_purchase' => 'BELUM BISA POTONG',
                                'keterangan' => 'Nama PKP pada Faktur Pajak (JULIANTO) tidak sesuai dengan nama dealer (MITRA PONSEL).',
                                'dpp' => 405405,
                                'ppn' => 44595,
                                'nilai_pph' => 10135,
                                'net_pay' => 439865,
                                'has_stamp' => true,
                                'has_signature' => true,
                                'has_npwp' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen CN valid.'],
                                    'faktur' => [
                                        'status' => 'invalid',
                                        'actual_type' => 'faktur',
                                        'message' => 'Nama PKP pada Faktur Pajak (JULIANTO) tidak sesuai dengan nama dealer (MITRA PONSEL).',
                                    ],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        // Bahkan jika nama_npwp belum terisi di Master Dealer, kecocokan NPWP antara CN & Faktur Pajak tetap meloloskan Faktur
        $result = $service->inspectDocumentFiles([
            'dealer_name' => 'MITRA PONSEL',
            'program_name' => 'PROGRAM DSA OKTOBER 2026',
            'npwp_type' => 'PRIBADI PKP',
            'is_pkp_master' => true,
        ], [
            'cn' => UploadedFile::fake()->create('CN_MITRA.pdf', 100, 'application/pdf'),
            'faktur' => UploadedFile::fake()->create('FAKTUR_MITRA.pdf', 100, 'application/pdf'),
        ]);

        $this->assertTrue($result['is_clean']);
        $this->assertSame('BISA DI POTONG', $result['status_potong_purchase']);
        $this->assertSame('valid', $result['doc_validation']['faktur']['status']);
    }

    public function test_extract_faktur_amounts_from_coretax_pdf_text(): void
    {
        $coretaxText = <<<'TEXT'
Faktur Pajak
No. Kode Barang/Jasa Nama Barang Kena Pajak / Jasa Kena Pajak Harga Jual / Penggantian / Uang Muka / Termin
(Rp)
1 000000 MARKETING SERVICE FEE PROGRAM PEAKSEASON SEPTEMBER 2026 Rp 454.990,09 x 1,00 Lainnya 454.990,09
Harga Jual / Penggantian / Uang Muka / Termin 454.990,00
Dikurangi Potongan Harga 0,00
Dikurangi Uang Muka yang telah diterima
Dasar Pengenaan Pajak 417.074,00
Jumlah PPN (Pajak Pertambahan Nilai) 50.049,00
Jumlah PPnBM (Pajak Penjualan atas Barang Mewah) 0,00
TEXT;

        $service = app(DocumentAnalysisService::class);
        $amounts = $service->extractFakturAmountsFromInfo(['text' => $coretaxText]);

        $this->assertSame(454990.0, $amounts['dpp']);
        $this->assertSame(417074.0, $amounts['dpp_lain']);
        $this->assertSame(50049.0, $amounts['ppn']);
    }

    public function test_pre_validate_and_submit_form_reject_faktur_pajak_with_nominal_mismatch(): void
    {
        Storage::fake('s3');

        DataProgram::create([
            'row_hash' => 'dp_preval_fp_mismatch',
            'dealer_name' => 'CV BINTANG CELL',
            'kode_bt' => 'BT10001',
            'program_name' => 'PROGRAM PEAKSEASON SEPTEMBER 2026',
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

        $this->partialMock(DocumentAnalysisService::class, function ($mock): void {
            $mock->shouldReceive('inspectDocumentFiles')->andReturn([
                'is_clean' => true,
                'has_swapped' => false,
                'has_merged' => false,
                'has_invalid' => false,
                'swap_details' => [],
                'cek_dokumen' => 'LENGKAP',
                'status_potong_purchase' => 'BISA DI POTONG',
                'keterangan' => '',
                'dealer_name' => 'CV BINTANG CELL',
                'dealer_mismatch' => false,
                'cn_program_name' => 'PROGRAM PEAKSEASON SEPTEMBER 2026',
                'cn_program_mismatch' => false,
                'doc_validation' => [
                    'cn' => ['status' => 'valid', 'message' => 'OK'],
                    'agreement' => ['status' => 'valid', 'message' => 'OK'],
                    'faktur' => ['status' => 'valid', 'message' => 'OK'],
                ],
                'financial' => [
                    'dpp' => 505039.0,
                    'dpp_lain' => 462952.0,
                    'ppn' => 55554.0,
                    'net_pay' => 550492.0,
                    'faktur_dpp' => 454990.09,
                    'faktur_dpp_lain' => 417074.00,
                    'faktur_ppn' => 50049.00,
                ],
            ]);
        });

        $payload = [
            'program_name' => 'PROGRAM PEAKSEASON SEPTEMBER 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'BT10001',
            'kode_bt' => 'BT10001',
            'dealer_name' => 'CV BINTANG CELL',
            'sales_name' => 'SALES TEST',
            'whatsapp' => '081234567890',
            'email' => 'dealer@example.com',
            'is_pkp' => '1',
            'credit_note_file' => UploadedFile::fake()->create('cn.pdf', 50, 'application/pdf'),
            'agreement_file' => UploadedFile::fake()->create('agreement.pdf', 50, 'application/pdf'),
            'tax_invoice_file' => UploadedFile::fake()->create('faktur.pdf', 50, 'application/pdf'),
        ];

        $preRes = $this->postJson('/api/program-submissions/pre-validate', $payload);
        $preRes->assertOk();
        $preRes->assertJsonPath('data.faktur_mismatch', true);
        $preRes->assertJsonPath('data.is_clean', false);
        $preRes->assertJsonPath('data.doc_validation.faktur.status', 'invalid');

        $submitRes = $this->postJson('/api/program-submissions/submit-form', [
            ...$payload,
            'credit_note_file' => UploadedFile::fake()->create('cn.pdf', 50, 'application/pdf'),
            'agreement_file' => UploadedFile::fake()->create('agreement.pdf', 50, 'application/pdf'),
            'tax_invoice_file' => UploadedFile::fake()->create('faktur.pdf', 50, 'application/pdf'),
        ]);
        $submitRes->assertUnprocessable();
        $submitRes->assertJsonPath('error_type', 'DOC_INVALID');
    }

    public function test_pre_validate_accepts_faktur_pajak_with_small_rounding_difference(): void
    {
        DataProgram::create([
            'row_hash' => 'dp_preval_fp_rounding',
            'dealer_name' => 'CV CAHAYA CELL',
            'kode_bt' => 'BT20002',
            'program_name' => 'PROGRAM PEAKSEASON SEPTEMBER 2026',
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

        $this->partialMock(DocumentAnalysisService::class, function ($mock): void {
            $mock->shouldReceive('inspectDocumentFiles')->andReturn([
                'is_clean' => true,
                'has_swapped' => false,
                'has_merged' => false,
                'has_invalid' => false,
                'swap_details' => [],
                'cek_dokumen' => 'LENGKAP',
                'status_potong_purchase' => 'BISA DI POTONG',
                'keterangan' => '',
                'dealer_name' => 'CV CAHAYA CELL',
                'dealer_mismatch' => false,
                'cn_program_name' => 'PROGRAM PEAKSEASON SEPTEMBER 2026',
                'cn_program_mismatch' => false,
                'doc_validation' => [
                    'cn' => ['status' => 'valid', 'message' => 'OK'],
                    'agreement' => ['status' => 'valid', 'message' => 'OK'],
                    'faktur' => ['status' => 'valid', 'message' => 'OK'],
                ],
                'financial' => [
                    'dpp' => 454990.0,
                    'dpp_lain' => 417074.0,
                    'ppn' => 50049.0,
                    'net_pay' => 495939.0,
                    'faktur_dpp' => 454990.09,
                    'faktur_dpp_lain' => 417074.50,
                    'faktur_ppn' => 50050.00,
                ],
            ]);
        });

        $preRes = $this->postJson('/api/program-submissions/pre-validate', [
            'program_name' => 'PROGRAM PEAKSEASON SEPTEMBER 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'BT20002',
            'dealer_name' => 'CV CAHAYA CELL',
            'sales_name' => 'SALES TEST',
            'is_pkp' => '1',
            'credit_note_file' => UploadedFile::fake()->create('cn.pdf', 50, 'application/pdf'),
            'agreement_file' => UploadedFile::fake()->create('agreement.pdf', 50, 'application/pdf'),
            'tax_invoice_file' => UploadedFile::fake()->create('faktur.pdf', 50, 'application/pdf'),
        ]);

        $preRes->assertOk();
        $preRes->assertJsonPath('data.faktur_mismatch', false);
        $preRes->assertJsonPath('data.is_clean', true);
        $preRes->assertJsonPath('data.doc_validation.faktur.status', 'valid');
    }

    public function test_rejects_identical_file_uploaded_with_different_names_for_cn_and_faktur_pajak(): void
    {
        config(['services.ai_router.api_key' => null, 'services.ai.api_key' => null]);

        $sharedContent = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
        $cnFile = UploadedFile::fake()->createWithContent('cn_renamed.pdf', $sharedContent);
        $taxFile = UploadedFile::fake()->createWithContent('faktur_renamed.pdf', $sharedContent);

        $preRes = $this->postJson('/api/program-submissions/pre-validate', [
            'program_name' => 'PROGRAM PEAKSEASON SEPTEMBER 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'BT20003',
            'dealer_name' => 'CV. CENTRA JAYA ABADI',
            'sales_name' => 'SALES TEST',
            'is_pkp' => '1',
            'credit_note_file' => $cnFile,
            'tax_invoice_file' => $taxFile,
        ]);

        $preRes->assertOk();
        $preRes->assertJsonPath('data.has_merged', true);
        $preRes->assertJsonPath('data.is_clean', false);
        $this->assertStringStartsWith('DOKUMEN DIGABUNG', (string) $preRes->json('data.cek_dokumen'));

        $submitRes = $this->postJson('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM PEAKSEASON SEPTEMBER 2026',
            'region' => 'BIG BANDUNG',
            'id_real' => 'BT20003',
            'dealer_name' => 'CV. CENTRA JAYA ABADI',
            'sales_name' => 'SALES TEST',
            'whatsapp' => '081234567890',
            'is_pkp' => '1',
            'credit_note_file' => UploadedFile::fake()->createWithContent('cn_renamed.pdf', $sharedContent),
            'tax_invoice_file' => UploadedFile::fake()->createWithContent('faktur_renamed.pdf', $sharedContent),
        ]);

        $submitRes->assertUnprocessable();
        $submitRes->assertJsonPath('error_type', 'MERGED_DOCUMENTS');
    }

    public function test_heuristic_fallback_marks_single_file_containing_both_cn_and_faktur_pajak_as_merged(): void
    {
        Http::fake(['*' => Http::response([], 500)]);

        $stream = "BT\n/F1 12 Tf\n72 720 Td\n(CREDIT NOTE CV. CENTRA JAYA ABADI FAKTUR PAJAK Pengusaha Kena Pajak 04002600507432489) Tj\nET";
        $len = strlen($stream);
        $minimalPdf = "%PDF-1.4\n"
            ."1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
            ."2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n"
            ."3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >> endobj\n"
            ."4 0 obj << /Length {$len} >> stream\n{$stream}\nendstream endobj\n"
            ."5 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> endobj\n"
            ."xref\n0 6\n0000000000 65535 f \n0000000009 00000 n \n0000000058 00000 n \n0000000115 00000 n \n0000000241 00000 n \n0000000400 00000 n \n"
            ."trailer << /Size 6 /Root 1 0 R >>\nstartxref\n468\n%%EOF";

        $cnFile = UploadedFile::fake()->createWithContent('lampiran.pdf', $minimalPdf);

        $result = app(DocumentAnalysisService::class)->inspectDocumentFiles([
            'program_name' => 'PROGRAM TEST',
            'dealer_name' => 'CV. CENTRA JAYA ABADI',
            'is_pkp' => true,
        ], [
            'cn' => $cnFile,
        ]);

        $this->assertTrue($result['has_merged']);
        $this->assertFalse($result['is_clean']);
        $this->assertSame('invalid', $result['doc_validation']['cn']['status']);
        $this->assertSame('merged', $result['doc_validation']['cn']['actual_type']);
        $this->assertStringStartsWith('DOKUMEN DIGABUNG', $result['cek_dokumen']);
    }

    public function test_web_form_submissions_index_returns_web_form_programs_and_filters_by_program(): void
    {
        $user = User::factory()->create();

        ProgramSubmission::create([
            'submission_timestamp' => '10/12/2026 09:57:54',
            'region' => 'SUMATERA SELATAN',
            'id_real' => 'ID403680',
            'dealer_name' => 'ATHEN CELLULAR',
            'program_name' => 'AUGUST 2026 KEY MODEL SELL THROUGH PROGRAM',
            'row_hash' => 'web_form_prog_1',
            'raw_data' => ['source' => 'web_form'],
        ]);

        ProgramSubmission::create([
            'submission_timestamp' => '10/12/2026 09:57:54',
            'region' => 'SUMATERA SELATAN',
            'id_real' => 'ID403680',
            'dealer_name' => 'ATHEN CELLULAR',
            'program_name' => 'JULY 2026 KEY MODEL SELL OUT PROGRAM',
            'row_hash' => 'web_form_prog_2',
            'raw_data' => ['source' => 'web_form'],
        ]);

        ProgramSubmission::create([
            'submission_timestamp' => '10/12/2026 09:57:54',
            'region' => 'SUMATERA SELATAN',
            'id_real' => 'ID403680',
            'dealer_name' => 'ATHEN CELLULAR',
            'program_name' => 'SPREADSHEET ONLY PROGRAM',
            'row_hash' => 'sheet_only_prog_3',
            'raw_data' => ['source' => 'spreadsheet'],
        ]);

        $this->actingAs($user)
            ->getJson('/api/program-submissions?source=web_form')
            ->assertOk()
            ->assertJsonCount(2, 'submissions.data')
            ->assertJsonPath('programs', [
                'AUGUST 2026 KEY MODEL SELL THROUGH PROGRAM',
                'JULY 2026 KEY MODEL SELL OUT PROGRAM',
            ]);

        $this->actingAs($user)
            ->getJson('/api/program-submissions?source=web_form&program='.urlencode('JULY 2026 KEY MODEL SELL OUT PROGRAM'))
            ->assertOk()
            ->assertJsonCount(1, 'submissions.data')
            ->assertJsonPath('submissions.data.0.program_name', 'JULY 2026 KEY MODEL SELL OUT PROGRAM');
    }

    public function test_backfill_migration_replaces_scanner_app_dealer_names_from_master_dealer(): void
    {
        $msiCompanyId = Company::query()->where('slug', 'msi')->value('id') ?? 2;

        $brokenSubmissionId = null;
        $validSubmissionId = null;

        app(CompanyContext::class)->run((int) $msiCompanyId, function () use (&$brokenSubmissionId, &$validSubmissionId): void {
            Dealer::create([
                'area' => 'nasional',
                'brand' => 'tecno',
                'region' => 'KEPULAUAN BANGKA BELITUNG',
                'kode_bt' => '003.001',
                'id_realme' => '003.001',
                'dealer_name' => 'CV. ERA MOBILE ABADI',
                'sales_person' => 'WANDITO',
            ]);

            $broken = ProgramSubmission::create([
                'area' => 'nasional',
                'brand' => 'tecno',
                'submission_timestamp' => '19/12/2026 13:52:33',
                'region' => 'KEPULAUAN BANGKA BELITUNG',
                'id_real' => '003.001',
                'dealer_name' => 'Pdfgallery',
                'program_name' => 'Key Model Sell Through Program - October 2026',
                'sales_name' => 'WANDITO',
                'row_hash' => 'pdfgallery_broken_1',
                'raw_data' => [
                    'source' => 'web_form',
                    'dealer_name' => 'Pdfgallery',
                ],
            ]);
            $brokenSubmissionId = $broken->id;

            $valid = ProgramSubmission::create([
                'area' => 'nasional',
                'brand' => 'tecno',
                'submission_timestamp' => '19/12/2026 14:00:00',
                'region' => 'KEPULAUAN BANGKA BELITUNG',
                'id_real' => '003.001',
                'dealer_name' => 'CV. ERA MOBILE ABADI',
                'program_name' => 'Agustus 2026 Key Model Sell Out Program',
                'sales_name' => 'WANDITO',
                'row_hash' => 'pdfgallery_valid_2',
                'raw_data' => [
                    'source' => 'web_form',
                    'dealer_name' => 'CV. ERA MOBILE ABADI',
                ],
            ]);
            $validSubmissionId = $valid->id;
        });

        $migration = require base_path('database/migrations/2026_12_19_143709_backfill_scanner_dealer_names_on_program_submissions.php');
        $migration->up();

        $repaired = ProgramSubmission::withoutGlobalScopes(['area', 'brand', 'company'])->findOrFail($brokenSubmissionId);
        $untouched = ProgramSubmission::withoutGlobalScopes(['area', 'brand', 'company'])->findOrFail($validSubmissionId);

        $this->assertSame('CV. ERA MOBILE ABADI', $repaired->dealer_name);
        $this->assertSame('CV. ERA MOBILE ABADI', $repaired->raw_data['dealer_name'] ?? null);
        $this->assertSame('CV. ERA MOBILE ABADI', $untouched->dealer_name);
    }

    public function test_msi_only_admin_can_update_program_submission_fields(): void
    {
        $msiCompanyId = Company::query()->where('slug', 'msi')->value('id') ?? 2;
        $submissionId = null;

        app(CompanyContext::class)->run((int) $msiCompanyId, function () use (&$submissionId): void {
            Dealer::create([
                'area' => 'nasional',
                'brand' => 'tecno',
                'region' => 'LAMPUNG',
                'kode_bt' => '017.078',
                'id_realme' => '017.078',
                'dealer_name' => 'TOKO LAMPUNG JAYA',
                'sales_person' => 'AAN FEBRIAN PRATAMA',
            ]);

            $submission = ProgramSubmission::create([
                'area' => 'nasional',
                'brand' => 'tecno',
                'submission_timestamp' => '19/12/2026 22:18:34',
                'region' => 'LAMPUNG',
                'id_real' => '017.078',
                'dealer_name' => 'Cell Key Model Sell Through',
                'program_name' => 'Program - October 2026',
                'sales_name' => 'AAN FEBRIAN PRATAMA',
                'whatsapp' => '082180114111',
                'row_hash' => 'msi_edit_admin_1',
                'raw_data' => [
                    'source' => 'web_form',
                    'dealer_name' => 'Cell Key Model Sell Through',
                    'program_name' => 'Program - October 2026',
                    'kode_bt' => '017.078',
                ],
            ]);
            $submissionId = $submission->id;
        });

        $scmUser = User::factory()->create([
            'role' => 'scm',
            'company_slugs' => ['top', 'msi'],
        ]);

        $this->actingAs($scmUser)
            ->patchJson("/api/program-submissions/{$submissionId}", [
                'dealer_name' => 'TOKO LAMPUNG JAYA',
            ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertStatus(403);

        $adminUser = User::factory()->create([
            'role' => 'admin',
            'company_slugs' => ['top', 'msi'],
        ]);

        $response = $this->actingAs($adminUser)
            ->patchJson("/api/program-submissions/{$submissionId}", [
                'region' => 'SUMATERA SELATAN',
                'id_real' => '017.078',
                'dealer_name' => 'TOKO LAMPUNG JAYA',
                'program_name' => 'Key Model Sell Through Program - October 2026',
                'sales_name' => 'AAN FEBRIAN PRATAMA',
                'whatsapp' => '082180114112',
                'email' => 'toko@lampung.test',
                'incentive' => 500000,
                'dpp' => 500000,
                'nilai_pph' => 12500,
                'net_pay' => 487500,
                'no_faktur' => '04002600540999888',
                'tgl_faktur' => '19/12/2026',
            ], ['X-Company' => 'msi', 'X-Brand' => 'tecno']);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('submission.dealer_name', 'TOKO LAMPUNG JAYA')
            ->assertJsonPath('submission.program_name', 'Key Model Sell Through Program - October 2026')
            ->assertJsonPath('submission.region', 'SUMATERA SELATAN')
            ->assertJsonPath('submission.email', 'toko@lampung.test');

        $updated = ProgramSubmission::withoutGlobalScopes(['area', 'brand', 'company'])->findOrFail($submissionId);
        $this->assertSame('TOKO LAMPUNG JAYA', $updated->dealer_name);
        $this->assertSame('TOKO LAMPUNG JAYA', $updated->raw_data['dealer_name'] ?? null);
        $this->assertSame('Key Model Sell Through Program - October 2026', $updated->raw_data['program_name'] ?? null);
        $this->assertSame('SUMATERA SELATAN', $updated->region);
        $this->assertTrue((bool) $updated->is_manual_edit);
    }
}
