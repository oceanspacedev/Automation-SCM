<?php

namespace Tests\Feature;

use App\Area;
use App\Models\ArContact;
use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\ProgramApprovalLog;
use App\Models\ProgramSubmission;
use App\Models\TeamContact;
use App\Models\User;
use App\Services\AutoMatchService;
use App\Services\CompanyContext;
use App\Services\ProgramApprovalFlow;
use App\Services\ProgramReconciliationService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MsiMultiProgramSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private function createMinimalPdf(string $text): UploadedFile
    {
        $content = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% {$text}\n%%EOF\n";

        return UploadedFile::fake()->createWithContent(str()->slug(substr($text, 0, 20)).'.pdf', $content);
    }

    public function test_msi_multi_program_invoice_spreads_to_available_data_programs_and_validates_combined_faktur(): void
    {
        Storage::fake('public');
        Cache::flush();
        config([
            'services.openai_compatible.api_key' => 'test-key',
            'services.openai_compatible.base_url' => 'https://ai.test/v1',
        ]);

        app(CompanyContext::class)->run(2, function (): void {
            Dealer::create([
                'kode_bt' => 'BTAT001',
                'id_realme' => 'DLAT001',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'region' => 'PALEMBANG',
                'npwp' => '0123456789123000',
                'npwp_name' => 'CV ATHENS CELULLAR',
                'npwp_type' => 'BADAN',
                'email' => 'athens@contoh.test',
                'is_active' => true,
            ]);

            // Hanya 2 dari 3 program yang sudah ada di Data Program saat dealer upload (item ke-3 menyusul nanti)
            DataProgram::create([
                'row_hash' => 'msi_dp_july_sell_out',
                'brand' => 'itel',
                'area' => Area::Jabar->value,
                'dealer_name' => 'CV ATHENS CELULLAR',
                'kode_bt' => 'BTAT001',
                'program_name' => 'PROGRAM KEY MODEL SELL OUT JULI 2026',
                'region' => 'PALEMBANG',
                'incentive' => 620000,
                'dpp' => 558559,
                'dpp_lain' => 512012,
                'ppn' => 61441,
                'nilai_pph' => 11171,
                'net_pay' => 608829,
                'status_potong_purchase' => 'BELUM POTONG',
                'status_potong_ar' => 'BELUM POTONG',
            ]);

            DataProgram::create([
                'row_hash' => 'msi_dp_aug_sell_out',
                'brand' => 'itel',
                'area' => Area::Jabar->value,
                'dealer_name' => 'CV ATHENS CELULLAR',
                'kode_bt' => 'BTAT001',
                'program_name' => 'PROGRAM KEY MODEL SELL OUT AGUSTUS 2026',
                'region' => 'PALEMBANG',
                'incentive' => 160000,
                'dpp' => 144144,
                'dpp_lain' => 132132,
                'ppn' => 15856,
                'nilai_pph' => 2883,
                'net_pay' => 157117,
                'status_potong_purchase' => 'BELUM POTONG',
                'status_potong_ar' => 'BELUM POTONG',
            ]);
        });

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'dealer_name' => 'CV ATHENS CELULLAR',
                            'dealer_mismatch' => false,
                            'cn_program_name' => 'JULY 2026 KEY MODEL SELL OUT',
                            'cn_program_mismatch' => false,
                            'cn_items' => [
                                ['program_name' => 'MARKETING SERVICE FEE JULY 2026 KEY MODEL SELL OUT PROGRAM CV ATHENS CELULLAR', 'dpp' => 558559],
                                ['program_name' => 'MARKETING SERVICE FEE AUGUST 2026 KEY MODEL SELL OUT PROGRAM CV ATHENS CELULLAR', 'dpp' => 144144],
                                ['program_name' => 'MARKETING SERVICE FEE AUGUST 2026 KEY MODEL SELL THROUGH PROGRAM CV ATHENS CELULLAR', 'dpp' => 54054],
                            ],
                            'is_complete' => true,
                            'cek_dokumen' => 'LENGKAP',
                            'status_potong_purchase' => 'BISA DI POTONG',
                            'keterangan' => 'Lengkap',
                            'dpp' => 756757,
                            'dpp_lain' => 693694,
                            'ppn' => 83243,
                            'nilai_pph' => 15135,
                            'net_pay' => 824865,
                            'no_faktur' => '04002600507432489',
                            'tgl_faktur' => '19/10/2026',
                            'faktur_dpp' => 756757,
                            'faktur_dpp_lain' => 693694,
                            'faktur_ppn' => 83243,
                            'faktur_pkp_name' => 'CV ATHENS CELULLAR',
                            'faktur_npwp' => '0123456789123000',
                            'has_stamp' => true,
                            'has_signature' => true,
                            'has_npwp' => true,
                            'note_pph' => 'ok',
                            'doc_validation' => [
                                'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                'faktur' => ['status' => 'valid', 'actual_type' => 'faktur', 'message' => 'OK'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
            '*' => Http::response(['success' => true], 200),
        ]);

        $headers = ['X-Company' => 'msi', 'X-Brand' => 'itel'];
        $payload = [
            'program_name' => '',
            'auto_detect_programs' => '1',
            'region' => 'PALEMBANG',
            'id_real' => 'BTAT001',
            'dealer_name' => 'CV ATHENS CELULLAR',
            'sales_name' => 'SALES TEST',
            'whatsapp' => '081234567890',
            'is_pkp' => '1',
            'credit_note_file' => $this->createMinimalPdf('invoice-athens-3-programs'),
            'agreement_file' => $this->createMinimalPdf('agr-athens'),
            'tax_invoice_file' => $this->createMinimalPdf('faktur-athens-756757'),
        ];

        $preRes = $this->postJson('/api/program-submissions/pre-validate', $payload, $headers);
        $preRes->assertOk()
            ->assertJsonPath('data.is_clean', true)
            ->assertJsonPath('data.faktur_mismatch', false)
            ->assertJsonCount(3, 'data.cn_items');

        $submitPayload = $payload;
        $submitPayload['credit_note_file'] = $this->createMinimalPdf('invoice-athens-3-programs');
        $submitPayload['agreement_file'] = $this->createMinimalPdf('agr-athens');
        $submitPayload['tax_invoice_file'] = $this->createMinimalPdf('faktur-athens-756757');

        $submitRes = $this->postJson('/api/program-submissions/submit-form', $submitPayload, $headers);
        $submitRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('spread_count', 3)
            ->assertJsonPath('matched_count', 2);

        app(CompanyContext::class)->run(2, function (): void {
            $submissions = ProgramSubmission::query()->where('brand', 'itel')->orderBy('id')->get();
            $this->assertCount(3, $submissions);

            // File CN & Faktur sama persis antar ketiga record Form Program
            $this->assertSame($submissions[0]->credit_note_url, $submissions[1]->credit_note_url);
            $this->assertSame($submissions[0]->credit_note_url, $submissions[2]->credit_note_url);
            $this->assertSame($submissions[0]->tax_invoice_url, $submissions[1]->tax_invoice_url);

            $dp1 = DataProgram::query()->where('row_hash', 'msi_dp_july_sell_out')->firstOrFail();
            $dp2 = DataProgram::query()->where('row_hash', 'msi_dp_aug_sell_out')->firstOrFail();

            $this->assertSame('BISA DI POTONG', $dp1->status_potong_purchase);
            $this->assertSame('LENGKAP', $dp1->cek_dokumen);
            $this->assertSame('FP SESUAI', $dp1->ket_faktur_pajak);
            $this->assertSame($submissions[0]->credit_note_url, $dp1->cn);

            $this->assertSame('BISA DI POTONG', $dp2->status_potong_purchase);
            $this->assertSame('LENGKAP', $dp2->cek_dokumen);
            $this->assertSame('FP SESUAI', $dp2->ket_faktur_pajak);
            $this->assertSame($submissions[1]->credit_note_url, $dp2->cn);

            // Saat Data Program ke-3 menyusul masuk, auto-reconcile langsung menempelkan invoice yang sama
            $dp3 = DataProgram::create([
                'row_hash' => 'msi_dp_aug_sell_through',
                'brand' => 'itel',
                'area' => Area::Jabar->value,
                'dealer_name' => 'CV ATHENS CELULLAR',
                'kode_bt' => 'BTAT001',
                'program_name' => 'PROGRAM KEY MODEL SELL THROUGH AGUSTUS 2026',
                'region' => 'PALEMBANG',
                'incentive' => 60000,
                'dpp' => 54054,
                'dpp_lain' => 49550,
                'ppn' => 5946,
                'nilai_pph' => 1081,
                'net_pay' => 58919,
                'status_potong_purchase' => 'BELUM POTONG',
                'status_potong_ar' => 'BELUM POTONG',
            ]);

            $matched = app(ProgramReconciliationService::class)->reconcileFromSubmission($submissions[2]);
            $this->assertNotNull($matched);
            $this->assertSame($dp3->id, $matched->id);

            $dp3->refresh();
            $this->assertSame('BISA DI POTONG', $dp3->status_potong_purchase);
            $this->assertSame('FP SESUAI', $dp3->ket_faktur_pajak);
            $this->assertSame($submissions[2]->credit_note_url, $dp3->cn);
        });
    }

    public function test_msi_rejects_combined_faktur_pajak_when_total_differs_from_sum_of_programs(): void
    {
        Cache::flush();
        config([
            'services.openai_compatible.api_key' => 'test-key',
            'services.openai_compatible.base_url' => 'https://ai.test/v1',
        ]);

        app(CompanyContext::class)->run(2, function (): void {
            Dealer::create([
                'kode_bt' => 'BTAT002',
                'id_realme' => 'DLAT002',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'region' => 'PALEMBANG',
                'npwp_type' => 'BADAN',
                'email' => 'athens2@contoh.test',
                'is_active' => true,
            ]);

            DataProgram::create([
                'row_hash' => 'msi_dp_mismatch_1',
                'brand' => 'itel',
                'area' => Area::Jabar->value,
                'dealer_name' => 'CV ATHENS CELULLAR',
                'kode_bt' => 'BTAT002',
                'program_name' => 'PROGRAM KEY MODEL SELL OUT JULI 2026',
                'region' => 'PALEMBANG',
                'dpp' => 558559,
                'dpp_lain' => 512012,
                'ppn' => 61441,
                'nilai_pph' => 11171,
                'net_pay' => 608829,
            ]);
        });

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'dealer_name' => 'CV ATHENS CELULLAR',
                            'dealer_mismatch' => false,
                            'cn_program_mismatch' => false,
                            'cn_items' => [
                                ['program_name' => 'JULY 2026 KEY MODEL SELL OUT', 'dpp' => 558559],
                                ['program_name' => 'AUGUST 2026 KEY MODEL SELL OUT', 'dpp' => 144144],
                            ],
                            'is_complete' => true,
                            'cek_dokumen' => 'LENGKAP',
                            'status_potong_purchase' => 'BISA DI POTONG',
                            'dpp' => 702703,
                            'ppn' => 77297,
                            'nilai_pph' => 14054,
                            'net_pay' => 765946,
                            'faktur_dpp' => 500000,
                            'faktur_ppn' => 55000,
                            'has_stamp' => true,
                            'has_signature' => true,
                            'has_npwp' => true,
                            'note_pph' => 'ok',
                            'doc_validation' => [
                                'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                'faktur' => ['status' => 'valid', 'actual_type' => 'faktur', 'message' => 'OK'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        $res = $this->postJson('/api/program-submissions/pre-validate', [
            'auto_detect_programs' => '1',
            'region' => 'PALEMBANG',
            'id_real' => 'BTAT002',
            'dealer_name' => 'CV ATHENS CELULLAR',
            'sales_name' => 'SALES TEST',
            'is_pkp' => '1',
            'credit_note_file' => $this->createMinimalPdf('cn-athens-mismatch'),
            'tax_invoice_file' => $this->createMinimalPdf('fp-athens-wrong-500k'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'itel']);

        $res->assertOk()
            ->assertJsonPath('data.faktur_mismatch', true)
            ->assertJsonPath('data.is_clean', false)
            ->assertJsonPath('data.doc_validation.faktur.status', 'invalid');
    }

    public function test_legacy_cv_top_selular_prohibits_msi_multi_program_inputs(): void
    {
        $res = $this->postJson('/api/program-submissions/submit-form', [
            'program_names' => ['PROGRAM A', 'PROGRAM B'],
            'auto_detect_programs' => '1',
            'region' => 'BIG BANDUNG',
            'id_real' => 'BT001',
            'dealer_name' => 'TOKO TEST',
            'sales_name' => 'SALES TEST',
            'email' => 'toko@contoh.test',
            'credit_note_file' => $this->createMinimalPdf('top-cn'),
            'agreement_file' => $this->createMinimalPdf('top-agr'),
        ], ['X-Company' => 'top']);

        $res->assertUnprocessable()
            ->assertJsonValidationErrors(['program_name', 'program_names', 'auto_detect_programs']);
    }

    public function test_msi_manual_multi_select_programs_accepts_matching_items_and_rejects_missing_program(): void
    {
        Storage::fake('public');
        Cache::flush();
        config([
            'services.openai_compatible.api_key' => 'test-key',
            'services.openai_compatible.base_url' => 'https://ai.test/v1',
        ]);

        app(CompanyContext::class)->run(2, function (): void {
            Dealer::create([
                'kode_bt' => 'BTAT003',
                'id_realme' => 'DLAT003',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'region' => 'PALEMBANG',
                'npwp_type' => 'BADAN',
                'email' => 'athens3@contoh.test',
                'is_active' => true,
            ]);
        });

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'dealer_name' => 'CV ATHENS CELULLAR',
                            'dealer_mismatch' => false,
                            'cn_program_mismatch' => false,
                            'cn_items' => [
                                ['program_name' => 'PROGRAM KEY MODEL SELL OUT JULI 2026', 'dpp' => 558559],
                                ['program_name' => 'PROGRAM KEY MODEL SELL OUT AGUSTUS 2026', 'dpp' => 144144],
                            ],
                            'is_complete' => true,
                            'cek_dokumen' => 'LENGKAP',
                            'status_potong_purchase' => 'BISA DI POTONG',
                            'dpp' => 702703,
                            'ppn' => 77297,
                            'nilai_pph' => 14054,
                            'net_pay' => 765946,
                            'has_stamp' => true,
                            'has_signature' => true,
                            'has_npwp' => true,
                            'note_pph' => 'ok',
                            'doc_validation' => [
                                'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                'faktur' => ['status' => 'valid', 'actual_type' => 'faktur', 'message' => 'OK'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
            '*' => Http::response(['success' => true], 200),
        ]);

        $matchRes = $this->postJson('/api/program-submissions/pre-validate', [
            'program_names' => [
                'PROGRAM KEY MODEL SELL OUT JULI 2026',
                'PROGRAM KEY MODEL SELL OUT AGUSTUS 2026',
            ],
            'region' => 'PALEMBANG',
            'id_real' => 'BTAT003',
            'dealer_name' => 'CV ATHENS CELULLAR',
            'sales_name' => 'SALES TEST',
            'is_pkp' => '1',
            'credit_note_file' => $this->createMinimalPdf('cn-athens-manual-2'),
            'tax_invoice_file' => $this->createMinimalPdf('fp-athens-manual-2'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'itel']);

        $matchRes->assertOk()
            ->assertJsonPath('data.is_clean', true)
            ->assertJsonPath('data.cn_program_mismatch', false)
            ->assertJsonCount(2, 'data.cn_items');

        $mismatchRes = $this->postJson('/api/program-submissions/pre-validate', [
            'program_names' => [
                'PROGRAM KEY MODEL SELL OUT JULI 2026',
                'PROGRAM DSA DESEMBER 2026',
            ],
            'region' => 'PALEMBANG',
            'id_real' => 'BTAT003',
            'dealer_name' => 'CV ATHENS CELULLAR',
            'sales_name' => 'SALES TEST',
            'is_pkp' => '1',
            'credit_note_file' => $this->createMinimalPdf('cn-athens-manual-mismatch'),
            'tax_invoice_file' => $this->createMinimalPdf('fp-athens-manual-mismatch'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'itel']);

        $mismatchRes->assertOk()
            ->assertJsonPath('data.cn_program_mismatch', true)
            ->assertJsonPath('data.is_clean', false);
    }

    public function test_msi_pkp_stores_merged_cn_pdf_while_ai_analyzes_only_msi_invoice_and_keeps_cv_top_isolated(): void
    {
        Cache::flush();
        Storage::fake('public');
        config([
            'filesystems.disks.s3.key' => null,
            'filesystems.disks.s3.bucket' => null,
            'services.openai_compatible.api_key' => 'test-key',
            'services.openai_compatible.base_url' => 'https://ai.test/v1',
        ]);

        app(CompanyContext::class)->run(2, function (): void {
            Dealer::create([
                'brand' => 'tecno',
                'kode_bt' => '320.999',
                'id_realme' => 'DLHJ001',
                'dealer_name' => 'HJ PONSEL',
                'region' => 'RIAU',
                'npwp_type' => 'PKP',
                'email' => 'hj@contoh.test',
                'is_active' => true,
            ]);
        });

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'dealer_name' => 'HJ PONSEL',
                            'dealer_mismatch' => false,
                            'cn_program_mismatch' => false,
                            'extracted_cn_program_name' => 'PROGRAM KEY MODEL SELL THROUGH SEPTEMBER 2026',
                            'incentive' => 100000,
                            'dpp' => 90090,
                            'dpp_lain' => 82583,
                            'ppn' => 9910,
                            'nilai_pph' => 1802,
                            'net_pay' => 98198,
                            'has_stamp' => true,
                            'has_signature' => true,
                            'has_npwp' => true,
                            'note_pph' => 'ok',
                            'doc_validation' => [
                                'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                'faktur' => ['status' => 'valid', 'actual_type' => 'faktur', 'message' => 'OK'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
            '*' => Http::response(['success' => true], 200),
        ]);

        $msiInvoiceBytes = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% MSI_ONLY_INVOICE_CONTENT\n%%EOF\n";
        $msiInvoicePdf = UploadedFile::fake()->createWithContent('msi-only-invoice.pdf', $msiInvoiceBytes);
        $mergedPdfBytes = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% MERGED_MSI_PLUS_HJ_PONSEL_NOTA\n%%EOF\n";
        $mergedPdf = UploadedFile::fake()->createWithContent('CN_PKP_HJ_PONSEL.pdf', $mergedPdfBytes);
        $fakturPdf = $this->createMinimalPdf('FAKTUR_HJ_PONSEL');
        $agrPdf = $this->createMinimalPdf('AGR_HJ_PONSEL');

        $res = $this->postJson('/api/program-submissions/submit-form', [
            'program_names' => ['PROGRAM KEY MODEL SELL THROUGH SEPTEMBER 2026'],
            'region' => 'RIAU',
            'id_real' => '320.999',
            'dealer_name' => 'HJ PONSEL',
            'sales_name' => 'SALES TEST',
            'is_pkp' => '1',
            'credit_note_file' => $msiInvoicePdf,
            'merged_credit_note_file' => $mergedPdf,
            'dealer_credit_notes_count' => 2,
            'tax_invoice_file' => $fakturPdf,
            'agreement_file' => $agrPdf,
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno']);

        $res->assertOk()
            ->assertJsonPath('success', true);

        // AI request receives the MSI invoice file, never the merged dealer nota file
        Http::assertSent(function ($request) use ($msiInvoiceBytes, $mergedPdfBytes): bool {
            if (! str_contains($request->url(), 'chat/completions')) {
                return false;
            }
            $body = $request->body();

            return str_contains($body, base64_encode($msiInvoiceBytes))
                && ! str_contains($body, base64_encode($mergedPdfBytes));
        });

        app(CompanyContext::class)->run(2, function () use ($mergedPdfBytes): void {
            $submission = ProgramSubmission::query()->where('brand', 'tecno')->where('dealer_name', 'HJ PONSEL')->firstOrFail();
            $this->assertTrue((bool) ($submission->raw_data['has_dealer_nota_merged'] ?? false));
            $this->assertSame(2, $submission->raw_data['dealer_credit_notes_count'] ?? null);

            $relativePath = ltrim(str_replace(url('storage').'/', '', (string) $submission->credit_note_url), '/');
            Storage::disk('public')->assertExists($relativePath);
            $this->assertSame($mergedPdfBytes, Storage::disk('public')->get($relativePath));
        });

        // CV TOP SELULAR rejects merged_credit_note_file cleanly
        $this->postJson('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM TEST',
            'region' => 'BIG BANDUNG',
            'id_real' => 'BTTOP01',
            'dealer_name' => 'TOKO TOP',
            'sales_name' => 'SALES TOP',
            'email' => 'top@contoh.test',
            'credit_note_file' => $this->createMinimalPdf('CN_TOP'),
            'merged_credit_note_file' => UploadedFile::fake()->createWithContent('CN_PKP_TOP.pdf', $mergedPdfBytes),
            'agreement_file' => $this->createMinimalPdf('AGR_TOP'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['merged_credit_note_file']);
    }

    public function test_msi_non_pkp_stores_merged_cn_and_dealer_invoice_while_ai_analyzes_only_msi_invoice(): void
    {
        Storage::fake('public');
        Cache::flush();
        config([
            'services.openai_compatible.api_key' => 'test-key',
            'services.openai_compatible.base_url' => 'https://ai.test/v1',
            'services.wag.token' => 'fake-wag-token',
        ]);

        app(CompanyContext::class)->run(2, function (): void {
            Dealer::create([
                'brand' => 'tecno',
                'region' => 'RIAU',
                'kode_bt' => '320.888',
                'dealer_name' => 'TOKO NON PKP JAYA',
                'email' => 'nonpkp@contoh.test',
                'npwp_type' => 'NON PKP',
                'is_active' => true,
            ]);
            DataProgram::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'kode_bt' => '320.888',
                'dealer_name' => 'TOKO NON PKP JAYA',
                'program_name' => 'PROGRAM NON PKP TEST',
                'region' => 'RIAU',
                'wajib_pajak' => 'NON PKP',
                'incentive' => 500000,
                'dpp' => 500000,
                'ppn' => 0,
                'nilai_pph' => 12500,
                'net_pay' => 487500,
                'row_hash' => sha1('msi-non-pkp-merged-test'),
            ]);
        });

        Http::fake([
            'https://ai.test/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'is_clean' => true,
                            'has_swapped' => false,
                            'has_merged' => false,
                            'has_invalid' => false,
                            'dealer_name' => 'TOKO NON PKP JAYA',
                            'cn_program_name' => 'PROGRAM NON PKP TEST',
                            'financial' => [
                                'incentive' => 500000,
                                'dpp' => 500000,
                                'ppn' => 0,
                                'nilai_pph' => 12500,
                                'net_pay' => 487500,
                            ],
                            'cn_items' => [[
                                'program_name' => 'PROGRAM NON PKP TEST',
                                'incentive' => 500000,
                                'dpp' => 500000,
                                'ppn' => 0,
                                'nilai_pph' => 12500,
                                'net_pay' => 487500,
                            ]],
                            'doc_validation' => [
                                'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
            '*' => Http::response(['success' => true], 200),
        ]);

        $msiInvoiceBytes = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% MSI_NON_PKP_CN_ONLY\n%%EOF\n";
        $msiInvoicePdf = UploadedFile::fake()->createWithContent('msi-non-pkp-cn.pdf', $msiInvoiceBytes);
        $mergedPdfBytes = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% MERGED_NON_PKP_CN_PLUS_INVOICE_TOKO\n%%EOF\n";
        $mergedPdf = UploadedFile::fake()->createWithContent('CN_TOKO_TOKO_NON_PKP_JAYA.pdf', $mergedPdfBytes);

        $res = $this->postJson('/api/program-submissions/submit-form', [
            'program_names' => ['PROGRAM NON PKP TEST'],
            'region' => 'RIAU',
            'id_real' => '320.888',
            'dealer_name' => 'TOKO NON PKP JAYA',
            'sales_name' => 'SALES TEST',
            'is_pkp' => '0',
            'credit_note_file' => $msiInvoicePdf,
            'merged_credit_note_file' => $mergedPdf,
            'dealer_credit_notes_count' => 1,
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno']);

        $res->assertOk()
            ->assertJsonPath('success', true);

        // AI receives only the MSI CN file, never the merged invoice toko PDF
        Http::assertSent(function ($request) use ($msiInvoiceBytes, $mergedPdfBytes): bool {
            if (! str_contains($request->url(), 'chat/completions')) {
                return false;
            }
            $body = $request->body();

            return str_contains($body, base64_encode($msiInvoiceBytes))
                && ! str_contains($body, base64_encode($mergedPdfBytes));
        });

        app(CompanyContext::class)->run(2, function () use ($mergedPdfBytes): void {
            $submission = ProgramSubmission::query()
                ->where('brand', 'tecno')
                ->where('dealer_name', 'TOKO NON PKP JAYA')
                ->firstOrFail();

            $this->assertTrue((bool) ($submission->raw_data['has_dealer_nota_merged'] ?? false));
            $this->assertSame(1, $submission->raw_data['dealer_credit_notes_count'] ?? null);

            $relativePath = ltrim(str_replace(url('storage').'/', '', (string) $submission->credit_note_url), '/');
            Storage::disk('public')->assertExists($relativePath);
            $this->assertSame($mergedPdfBytes, Storage::disk('public')->get($relativePath));
        });
    }

    public function test_msi_potong_selected_in_form_routes_directly_to_ar_without_telemarketing_while_cv_top_is_untouched(): void
    {
        Storage::fake('public');
        Cache::flush();
        config([
            'services.openai_compatible.api_key' => 'test-key',
            'services.openai_compatible.base_url' => 'https://ai.test/v1',
            'services.wag.token' => 'fake-wag-token',
        ]);

        app(CompanyContext::class)->run(2, function (): void {
            ArContact::create([
                'brand' => 'tecno',
                'area' => Area::Jabar->value,
                'name' => 'AR MSI',
                'whatsapp' => '081311112222',
                'is_active' => true,
            ]);

            TeamContact::create([
                'team' => TeamContact::TAX,
                'name' => 'TIM PAJAK MSI',
                'whatsapp' => '081377778888',
                'is_active' => true,
            ]);

            TeamContact::create([
                'team' => TeamContact::SCM,
                'name' => 'TIM SCM MSI',
                'whatsapp' => '081355556666',
                'is_active' => true,
            ]);

            TeamContact::create([
                'team' => TeamContact::AP,
                'name' => 'TIM AP MSI',
                'whatsapp' => '081399990000',
                'is_active' => true,
            ]);
            TeamContact::create([
                'team' => TeamContact::SCM_MANAGER,
                'name' => 'MANAGER SCM MSI',
                'whatsapp' => '081388887777',
                'is_active' => true,
            ]);

            Dealer::create([
                'brand' => 'tecno',
                'kode_bt' => '028.028',
                'id_realme' => 'ID403660',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'region' => 'SUMATERA SELATAN',
                'npwp_type' => 'NON PKP',
                'telemarketing' => 'TRIA LESTARI',
                'telemarketing_phone' => '085117763913',
                'email' => 'athens@contoh.test',
                'is_active' => true,
            ]);

            DataProgram::create([
                'row_hash' => 'msi_dp_direct_potong',
                'brand' => 'tecno',
                'area' => Area::Jabar->value,
                'dealer_name' => 'CV ATHENS CELULLAR',
                'kode_bt' => '028.028',
                'program_name' => 'July 2026 Key Model Sell Out Program',
                'region' => 'SUMATERA SELATAN',
                'telemarketing' => 'TRIA LESTARI',
                'telemarketing_phone' => '085117763913',
                'incentive' => 620000,
                'wajib_pajak' => 'NON PKP',
                'trf_pph' => 'PRIBADI',
                'dpp' => 558559,
                'nilai_pph' => 11171,
                'net_pay' => 547388,
                'status_potong_purchase' => 'BELUM BISA POTONG',
                'status_potong_ar' => 'BELUM POTONG',
            ]);
        });

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'dealer_name' => 'CV ATHENS CELULLAR',
                            'dealer_mismatch' => false,
                            'cn_program_name' => 'July 2026 Key Model Sell Out Program',
                            'cn_program_mismatch' => false,
                            'is_complete' => true,
                            'cek_dokumen' => 'LENGKAP',
                            'status_potong_purchase' => 'BISA DI POTONG',
                            'keterangan' => 'Lengkap',
                            'dpp' => 558559,
                            'nilai_pph' => 11171,
                            'net_pay' => 547388,
                            'has_stamp' => true,
                            'has_signature' => true,
                            'doc_validation' => [
                                'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                'agreement' => ['status' => 'valid', 'actual_type' => 'agreement', 'message' => 'OK'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
            '*/api/v1/messages' => Http::response(['data' => ['id' => 'wa-msg-1']], 201),
            '*' => Http::response(['success' => true], 200),
        ]);

        $this->postJson('/api/program-submissions/submit-form', [
            'program_names' => ['July 2026 Key Model Sell Out Program'],
            'region' => 'SUMATERA SELATAN',
            'id_real' => '028.028',
            'dealer_name' => 'CV ATHENS CELULLAR',
            'sales_name' => 'FERI DAHLER',
            'is_pkp' => '0',
            'settlement_method' => 'potong',
            'credit_note_file' => $this->createMinimalPdf('CN_ATHENS_POTONG'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('matched_count', 1);

        // WA sent straight to Tim Pajak (6281377778888) first, NOT to AR (6281311112222) or Telemarketing (6285117763913)
        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && $req['recipient']['value'] === '6281377778888'
            && str_contains((string) ($req['message']['text'] ?? ''), '*PPH 21 2,5%:* Rp 11.171'));
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && in_array($req['recipient']['value'], ['6281311112222', '6285117763913'], true));

        $dpId = app(CompanyContext::class)->run(2, function (): int {
            $dp = DataProgram::query()->where('row_hash', 'msi_dp_direct_potong')->firstOrFail();
            $this->assertSame('BISA DI POTONG', $dp->status_potong_purchase);
            $this->assertSame('BELUM POTONG', $dp->status_potong_ar);
            $this->assertSame('POTONG', $dp->tf_status);
            $this->assertNull($dp->telemarketing_notified_at);
            $this->assertNotNull($dp->tax_notified_at);
            $this->assertNull($dp->tax_checked_at);

            $notifySummary = app(AutoMatchService::class)->notifyTelemarketing();
            $this->assertSame(0, $notifySummary['notified']);

            $logs = $dp->approvalLogs()->get();
            $steps = app(ProgramApprovalFlow::class)->steps($dp, $logs, 'AR MSI', taxName: 'TIM PAJAK MSI');
            $this->assertFalse(collect($steps)->contains('key', 'telemarketing'));
            $this->assertSame('Metode dipilih di Form Program', $steps[1]['label']);
            $this->assertSame('tax', $steps[2]['key']);
            $this->assertSame('tax_check', $steps[3]['key']);
            $this->assertSame('scm_cut', $steps[4]['key']);
            $this->assertSame('ar', $steps[5]['key']);
            $this->assertSame('waiting_tax', app(ProgramApprovalFlow::class)->stage($dp));

            return $dp->id;
        });

        // Tim Pajak checks PPN & PPh first -> automatically informs Tim SCM and forwards to Tim AR
        $pajakUrl = URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), [
            'id' => $dpId,
            'company' => 'msi',
            'role' => 'pajak',
        ]);
        $this->get($pajakUrl)->assertOk()->assertSee('Cek PPN')->assertSee('PPH 21 2,5%');
        $this->post($pajakUrl, [
            'action' => 'cek_pajak',
            'cek_ppn' => 'PPN sesuai faktur pajak',
            'cek_pajak_tarif' => '2%',
            'selisih' => '0',
            'note_pph' => 'PPh 23 OK',
        ])->assertOk()
            ->assertSee('Info hasil cek pajak terkirim ke WhatsApp Tim SCM')
            ->assertSee('WhatsApp diteruskan ke Tim AR');

        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && $req['recipient']['value'] === '6281355556666'
            && str_contains((string) ($req['message']['text'] ?? ''), 'HASIL CEK PAJAK KLAIM')
            && str_contains((string) ($req['message']['text'] ?? ''), 'diteruskan ke Tim AR'));
        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && $req['recipient']['value'] === '6281311112222');

        app(CompanyContext::class)->run(2, function () use ($dpId): void {
            $dp = DataProgram::query()->findOrFail($dpId);
            $this->assertNotNull($dp->tax_checked_at);
            $this->assertSame('PPN sesuai faktur pajak', $dp->ket_faktur_pajak);
            $this->assertSame('2%', $dp->cek_pajak_tarif);
            $this->assertSame('DEALER SETUJU (PROSES AR)', $dp->status_potong_ar);
            $this->assertSame('approved', app(ProgramApprovalFlow::class)->stage($dp));
            $this->assertSame(1, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::SCM_NOTIFIED)->where('success', true)->count());

            $steps = app(ProgramApprovalFlow::class)->steps($dp, $dp->approvalLogs()->get(), 'AR MSI', taxName: 'TIM PAJAK MSI', scmName: 'TIM SCM MSI', apName: 'TIM AP MSI');
            $this->assertSame('done', collect($steps)->firstWhere('key', 'tax_check')['state']);
            $this->assertSame('done', collect($steps)->firstWhere('key', 'scm_cut')['state']);
            $this->assertSame('done', collect($steps)->firstWhere('key', 'ar')['state']);
            $this->assertSame('current', collect($steps)->firstWhere('key', 'cut')['state']);
        });

        // Tim AR cuts after tax check -> saves msi_no_referensi_cn & tgl_potong_tf, informs Manager SCM + Telemarketing + Tim AP
        $arUrl = URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), [
            'id' => $dpId,
            'company' => 'msi',
            'role' => 'ar',
        ]);
        $this->get($arUrl)->assertOk()->assertSee('No. Referensi CN')->assertSee('Tanggal Potong');
        $this->post($arUrl, [
            'action' => 'potong',
            'no_pembayaran' => '20210910147',
            'tgl_potong_tf' => '2026-12-12',
        ])->assertOk()
            ->assertSee('No. Referensi CN')
            ->assertSee('20210910147')
            ->assertSee('12/12/2026')
            ->assertSee('Info potong terkirim ke WhatsApp Manager SCM')
            ->assertSee('Info potong terkirim ke WhatsApp Telemarketing')
            ->assertSee('Hasil terkirim ke WhatsApp Tim AP');

        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && $req['recipient']['value'] === '6281388887777'
            && str_contains((string) ($req['message']['text'] ?? ''), 'SUDAH DIPOTONG AR')
            && str_contains((string) ($req['message']['text'] ?? ''), '*Tgl Potong / No. Referensi CN:* 12/12/2026 / 20210910147'));
        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && $req['recipient']['value'] === '6285117763913'
            && str_contains((string) ($req['message']['text'] ?? ''), 'SUDAH DIPOTONG AR')
            && str_contains((string) ($req['message']['text'] ?? ''), '*Tgl Potong / No. Referensi CN:* 12/12/2026 / 20210910147')
            && str_contains((string) ($req['message']['text'] ?? ''), '*PPH 21 2,5%:* Rp 11.171')
            && ! str_contains((string) ($req['message']['text'] ?? ''), '/dp/confirm/'));
        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && $req['recipient']['value'] === '6281399990000'
            && str_contains((string) ($req['message']['text'] ?? ''), 'HASIL CEK PAJAK KLAIM')
            && str_contains((string) ($req['message']['text'] ?? ''), '*Tgl Potong / No. Referensi CN:* 12/12/2026 / 20210910147')
            && str_contains((string) ($req['message']['text'] ?? ''), '*PPH 21 2,5%:* Rp 11.171'));

        app(CompanyContext::class)->run(2, function (): void {
            $pkpDp = new DataProgram([
                'company_id' => 2,
                'wajib_pajak' => 'PKP',
                'trf_pph' => 'BADAN',
                'dpp' => 54054,
                'dpp_lain' => 49550,
                'ppn' => 5946,
                'nilai_pph' => 1081,
                'net_pay' => 58919,
            ]);
            $msg = app(WhatsAppService::class)->buildDataProgramTaxCheckMessage($pkpDp, 'http://test');
            $this->assertStringContainsString('*PPH 23 2%:* Rp 1.081', $msg);
        });

        app(CompanyContext::class)->run(2, function () use ($dpId): void {
            $dp = DataProgram::query()->findOrFail($dpId);
            $this->assertSame('SUDAH POTONG', $dp->status_potong_purchase);
            $this->assertSame('DONE', $dp->status_potong_ar);
            $this->assertSame('20210910147', $dp->no_pembayaran);
            $this->assertSame('20210910147', $dp->msi_no_referensi_cn);
            $this->assertSame('12/12/2026', $dp->tgl_potong_tf);
            $this->assertSame('tax_checked', app(ProgramApprovalFlow::class)->stage($dp));
            $this->assertSame(1, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::TAX_NOTIFIED)->count());
            $this->assertSame(1, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::SCM_NOTIFIED)->where('success', true)->count());
            $this->assertSame(0, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::SCM_CUT_NOTIFIED)->count());
            $this->assertSame(1, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::SCM_MANAGER_CUT_NOTIFIED)->where('success', true)->count());
            $this->assertSame(1, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::TELEMARKETING_CUT_NOTIFIED)->where('success', true)->count());
            $this->assertSame(1, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::AP_NOTIFIED)->where('success', true)->count());

            $steps = app(ProgramApprovalFlow::class)->steps($dp, $dp->approvalLogs()->get(), 'AR MSI', taxName: 'TIM PAJAK MSI', scmName: 'TIM SCM MSI', apName: 'TIM AP MSI', scmManagerName: 'MANAGER SCM MSI');
            $scmStep = collect($steps)->firstWhere('key', 'scm_cut');
            $scmMgrStep = collect($steps)->firstWhere('key', 'scm_manager_cut');
            $tmStep = collect($steps)->firstWhere('key', 'telemarketing_cut');
            $apStep = collect($steps)->firstWhere('key', 'ap');
            $this->assertNotNull($scmStep);
            $this->assertSame('done', $scmStep['state']);
            $this->assertNotNull($scmMgrStep);
            $this->assertSame('done', $scmMgrStep['state']);
            $this->assertSame('MANAGER SCM MSI', $scmMgrStep['person']);
            $this->assertNotNull($tmStep);
            $this->assertSame('done', $tmStep['state']);
            $this->assertNotNull($apStep);
            $this->assertSame('done', $apStep['state']);
        });

        // CV TOP SELULAR rejects settlement_method and keeps its original flow untouched
        $this->postJson('/api/program-submissions/submit-form', [
            'program_name' => 'PROGRAM TEST',
            'region' => 'BIG BANDUNG',
            'id_real' => 'BTTOP01',
            'dealer_name' => 'TOKO TOP',
            'sales_name' => 'SALES TOP',
            'email' => 'top@contoh.test',
            'settlement_method' => 'potong',
            'credit_note_file' => $this->createMinimalPdf('CN_TOP'),
            'agreement_file' => $this->createMinimalPdf('AGR_TOP'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['settlement_method']);
    }

    public function test_msi_transfer_selected_in_form_routes_directly_to_scm_with_bank_and_ktp(): void
    {
        Storage::fake('public');
        Cache::flush();
        config([
            'services.openai_compatible.api_key' => 'test-key',
            'services.openai_compatible.base_url' => 'https://ai.test/v1',
            'services.wag.token' => 'fake-wag-token',
        ]);

        app(CompanyContext::class)->run(2, function (): void {
            TeamContact::create([
                'team' => TeamContact::TAX,
                'name' => 'TIM PAJAK MSI',
                'whatsapp' => '081377778888',
                'is_active' => true,
            ]);

            TeamContact::create([
                'team' => TeamContact::SCM,
                'name' => 'TIM SCM MSI',
                'whatsapp' => '081355556666',
                'is_active' => true,
            ]);

            TeamContact::create([
                'team' => TeamContact::AP,
                'name' => 'TIM AP MSI',
                'whatsapp' => '081399990000',
                'is_active' => true,
            ]);
            TeamContact::create([
                'team' => TeamContact::SCM_MANAGER,
                'name' => 'MANAGER SCM MSI',
                'whatsapp' => '081388887777',
                'is_active' => true,
            ]);

            Dealer::create([
                'brand' => 'tecno',
                'kode_bt' => '028.028',
                'id_realme' => 'ID403660',
                'dealer_name' => 'CV ATHENS CELULLAR',
                'region' => 'SUMATERA SELATAN',
                'npwp_type' => 'NON PKP',
                'telemarketing' => 'TRIA LESTARI',
                'telemarketing_phone' => '085117763913',
                'email' => 'athens@contoh.test',
                'is_active' => true,
            ]);

            DataProgram::create([
                'row_hash' => 'msi_dp_direct_transfer',
                'brand' => 'tecno',
                'area' => Area::Jabar->value,
                'dealer_name' => 'CV ATHENS CELULLAR',
                'kode_bt' => '028.028',
                'program_name' => 'August 2026 Key Model Sell Out Program',
                'region' => 'SUMATERA SELATAN',
                'telemarketing' => 'TRIA LESTARI',
                'telemarketing_phone' => '085117763913',
                'incentive' => 160000,
                'dpp' => 144144,
                'nilai_pph' => 2883,
                'net_pay' => 141261,
                'status_potong_purchase' => 'BELUM BISA POTONG',
                'status_potong_ar' => 'BELUM POTONG',
            ]);
        });

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'dealer_name' => 'CV ATHENS CELULLAR',
                            'dealer_mismatch' => false,
                            'cn_program_name' => 'August 2026 Key Model Sell Out Program',
                            'cn_program_mismatch' => false,
                            'is_complete' => true,
                            'cek_dokumen' => 'LENGKAP',
                            'status_potong_purchase' => 'BISA DI POTONG',
                            'keterangan' => 'Lengkap',
                            'dpp' => 144144,
                            'nilai_pph' => 2883,
                            'net_pay' => 141261,
                            'has_stamp' => true,
                            'has_signature' => true,
                            'doc_validation' => [
                                'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                'agreement' => ['status' => 'valid', 'actual_type' => 'agreement', 'message' => 'OK'],
                            ],
                        ]),
                    ],
                ]],
            ], 200),
            '*/api/v1/messages' => Http::response(['data' => ['id' => 'wa-msg-2']], 201),
            '*' => Http::response(['success' => true], 200),
        ]);

        // Selecting transfer without bank/KTP is rejected for Non-PKP dealer
        $this->postJson('/api/program-submissions/submit-form', [
            'program_names' => ['August 2026 Key Model Sell Out Program'],
            'region' => 'SUMATERA SELATAN',
            'id_real' => '028.028',
            'dealer_name' => 'CV ATHENS CELULLAR',
            'sales_name' => 'FERI DAHLER',
            'is_pkp' => '0',
            'settlement_method' => 'transfer',
            'credit_note_file' => $this->createMinimalPdf('CN_ATHENS_TF_MISSING'),
            'agreement_file' => $this->createMinimalPdf('AGR_ATHENS_TF_MISSING'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank', 'norek', 'namrek', 'ktp_npwp_file']);

        // MSI PKP dealer selecting transfer WITHOUT KTP/NPWP file is allowed (optional for PKP)
        app(CompanyContext::class)->run(2, function (): void {
            Dealer::create([
                'brand' => 'tecno',
                'kode_bt' => '028.099',
                'dealer_name' => 'PT PKP TRANSFER TEST',
                'region' => 'SUMATERA SELATAN',
                'npwp_type' => 'PKP',
                'email' => 'pkptransfer@contoh.test',
                'is_active' => true,
            ]);
        });
        $this->postJson('/api/program-submissions/submit-form', [
            'program_names' => ['August 2026 Key Model Sell Out Program'],
            'region' => 'SUMATERA SELATAN',
            'id_real' => '028.099',
            'dealer_name' => 'PT PKP TRANSFER TEST',
            'sales_name' => 'FERI DAHLER',
            'is_pkp' => '1',
            'settlement_method' => 'transfer',
            'bank' => 'BCA',
            'norek' => '0213245999',
            'namrek' => 'PT PKP TRANSFER TEST',
            'credit_note_file' => $this->createMinimalPdf('CN_PKP_TF_NO_KTP'),
            'tax_invoice_file' => $this->createMinimalPdf('FP_PKP_TF_NO_KTP'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertJsonMissingValidationErrors(['ktp_npwp_file']);

        $this->postJson('/api/program-submissions/submit-form', [
            'program_names' => ['August 2026 Key Model Sell Out Program'],
            'region' => 'SUMATERA SELATAN',
            'id_real' => '028.028',
            'dealer_name' => 'CV ATHENS CELULLAR',
            'sales_name' => 'FERI DAHLER',
            'is_pkp' => '0',
            'settlement_method' => 'transfer',
            'bank' => 'BCA',
            'norek' => '0213245888',
            'namrek' => 'CV ATHENS CELULLAR',
            'ktp_npwp_file' => $this->createMinimalPdf('KTP_ATHENS'),
            'credit_note_file' => $this->createMinimalPdf('CN_ATHENS_TF'),
            'agreement_file' => $this->createMinimalPdf('AGR_ATHENS_TF'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('matched_count', 1);

        // WA sent straight to Tim Pajak (6281377778888) first, NOT to SCM (6281355556666) or Telemarketing (6285117763913)
        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && $req['recipient']['value'] === '6281377778888');
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && in_array($req['recipient']['value'], ['6281355556666', '6285117763913'], true));

        $dpId = app(CompanyContext::class)->run(2, function (): int {
            $dp = DataProgram::query()->where('row_hash', 'msi_dp_direct_transfer')->firstOrFail();
            $this->assertSame('BISA DI POTONG', $dp->status_potong_purchase);
            $this->assertSame('BELUM POTONG', $dp->status_potong_ar);
            $this->assertSame('TF', $dp->tf_status);
            $this->assertSame('BCA', $dp->bank);
            $this->assertSame('0213245888', $dp->norek);
            $this->assertSame('CV ATHENS CELULLAR', $dp->namrek);
            $this->assertNotEmpty($dp->cek_evidance);
            $this->assertNull($dp->telemarketing_notified_at);
            $this->assertNotNull($dp->tax_notified_at);

            $logs = $dp->approvalLogs()->get();
            $steps = app(ProgramApprovalFlow::class)->steps($dp, $logs, scmName: 'TIM SCM MSI', taxName: 'TIM PAJAK MSI');
            $this->assertFalse(collect($steps)->contains('key', 'telemarketing'));
            $this->assertSame('waiting_tax', app(ProgramApprovalFlow::class)->stage($dp));

            return $dp->id;
        });

        // Pastikan kolom KTP, BANK, NO REKENING, NAMA PEMILIK BANK ikut muncul di API & export Data Program MSI
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson('/api/data-program?search=CV+ATHENS', ['X-Company' => 'msi', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('items.0.bank', 'BCA')
            ->assertJsonPath('items.0.norek', '0213245888')
            ->assertJsonPath('items.0.namrek', 'CV ATHENS CELULLAR');

        $this->putJson('/api/data-program/bulk', [
            'field' => 'bank',
            'rows' => [['id' => $dpId, 'value' => 'MANDIRI']],
        ], ['X-Company' => 'msi', 'X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('data.0.bank', 'MANDIRI');
        $this->putJson('/api/data-program/bulk', [
            'field' => 'bank',
            'rows' => [['id' => $dpId, 'value' => 'BCA']],
        ], ['X-Company' => 'msi', 'X-Area' => 'jabar'])->assertOk();

        // Tim Pajak checks PPN & PPh first -> automatically forwards to Tim SCM
        $pajakUrl = URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), [
            'id' => $dpId,
            'company' => 'msi',
            'role' => 'pajak',
        ]);
        $this->post($pajakUrl, [
            'action' => 'cek_pajak',
            'cek_ppn' => 'PPN OK',
            'cek_pajak_tarif' => '2%',
            'selisih' => '0',
        ])->assertOk();

        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && $req['recipient']['value'] === '6281355556666');

        app(CompanyContext::class)->run(2, function () use ($dpId): void {
            $dp = DataProgram::query()->findOrFail($dpId);
            $this->assertSame(DataProgram::TRANSFER_APPROVED, $dp->status_potong_ar);
            $this->assertSame('awaiting_transfer', app(ProgramApprovalFlow::class)->stage($dp));
            $this->assertSame(1, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::SCM_TRANSFER_NOTIFIED)->where('success', true)->count());

            $steps = app(ProgramApprovalFlow::class)->steps($dp, $dp->approvalLogs()->get(), scmName: 'TIM SCM MSI', taxName: 'TIM PAJAK MSI', apName: 'TIM AP MSI');
            $this->assertSame(['ready', 'approval', 'tax', 'tax_check', 'scm_transfer', 'transferred', 'ap', 'telemarketing_cut'], collect($steps)->pluck('key')->all());
            $this->assertSame(['done', 'done', 'done', 'done', 'done', 'current', 'waiting', 'waiting'], collect($steps)->pluck('state')->all());
        });

        // Tim SCM marks transfer done -> sends final result to Tim AP and transfer info to Telemarketing
        $scmUrl = URL::temporarySignedRoute('data-programs.confirm', now()->addDay(), [
            'id' => $dpId,
            'company' => 'msi',
            'role' => 'scm',
        ]);
        $this->post($scmUrl, [
            'action' => 'transfer',
            'no_pembayaran' => 'TRF-MSI-001',
            'bukti_transfer' => $this->createMinimalPdf('BUKTI_TF_MSI'),
        ])->assertOk()
            ->assertSee('Hasil terkirim ke WhatsApp Tim AP')
            ->assertSee('Info transfer terkirim ke WhatsApp Telemarketing');

        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && $req['recipient']['value'] === '6281399990000'
            && str_contains((string) ($req['message']['text'] ?? ''), 'HASIL CEK PAJAK KLAIM'));
        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/messages')
            && $req['recipient']['value'] === '6285117763913'
            && str_contains((string) ($req['message']['text'] ?? ''), 'SUDAH DITRANSFER SCM')
            && str_contains((string) ($req['message']['text'] ?? ''), 'TRF-MSI-001')
            && ! str_contains((string) ($req['message']['text'] ?? ''), '/dp/confirm/'));

        app(CompanyContext::class)->run(2, function () use ($dpId): void {
            $dp = DataProgram::query()->findOrFail($dpId);
            $this->assertSame(DataProgram::DONE_TRANSFER, $dp->status_potong_ar);
            $this->assertSame('tax_checked', app(ProgramApprovalFlow::class)->stage($dp));
            $this->assertSame(1, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::TAX_NOTIFIED)->count());
            $this->assertSame(1, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::TELEMARKETING_CUT_NOTIFIED)->where('success', true)->count());
            $this->assertSame(1, ProgramApprovalLog::where('data_program_id', $dp->id)->where('event', ProgramApprovalLog::AP_NOTIFIED)->where('success', true)->count());

            $steps = app(ProgramApprovalFlow::class)->steps($dp, $dp->approvalLogs()->get(), scmName: 'TIM SCM MSI', taxName: 'TIM PAJAK MSI', apName: 'TIM AP MSI');
            $this->assertSame(['done', 'done', 'done', 'done', 'done', 'done', 'done', 'done'], collect($steps)->pluck('state')->all());
        });
    }

    public function test_msi_ket_tgl_status_is_filled_from_form_submission_date_without_affecting_cv_top(): void
    {
        Storage::fake('public');
        Cache::flush();

        // Non-MSI (CV TOP): msi_ket_tgl_status harus tetap null setelah rekonsiliasi
        $topDp = DataProgram::create([
            'area' => 'jabar',
            'kode_bt' => 'BT-TOP-99',
            'dealer_name' => 'TOKO TOP STATUS',
            'program_name' => 'PROGRAM TOP STATUS',
            'region' => 'BIG BANDUNG',
            'net_pay' => 500000,
            'dpp' => 500000,
            'wajib_pajak' => 'NON PKP',
            'row_hash' => 'dp_top_status_test',
        ]);
        $topSub = ProgramSubmission::create([
            'area' => 'jabar',
            'submission_timestamp' => '05/12/2026 09:30:00',
            'region' => 'BIG BANDUNG',
            'id_real' => 'BT-TOP-99',
            'dealer_name' => 'TOKO TOP STATUS',
            'program_name' => 'PROGRAM TOP STATUS',
            'sales_name' => 'SALES TOP',
            'credit_note_url' => 'https://example.com/cn-top.pdf',
            'agreement_url' => 'https://example.com/agr-top.pdf',
            'net_pay' => 500000,
            'dpp' => 500000,
            'row_hash' => 'sub_top_status_test',
        ]);

        app(ProgramReconciliationService::class)->reconcileSingle($topDp, $topSub);
        $this->assertNull($topDp->fresh()->msi_ket_tgl_status);

        // MSI: msi_ket_tgl_status terisi M/d/Y dari submission_timestamp (05/12/2026 -> 12/5/2026, bukan 5/12/2026)
        $msi = Company::query()->firstOrCreate(
            ['slug' => 'msi'],
            ['name' => 'PT MEDIA SELULAR INDONESIA', 'default_brand' => 'itel']
        );

        app(CompanyContext::class)->run($msi->id, function (): void {
            $msiDp = DataProgram::create([
                'area' => 'jabar',
                'brand' => 'itel',
                'kode_bt' => '004.777',
                'dealer_name' => 'TOKO MSI STATUS',
                'program_name' => 'PROGRAM MSI STATUS',
                'region' => 'BENGKULU',
                'net_pay' => 105405,
                'dpp' => 108108,
                'wajib_pajak' => 'NON PKP',
                'row_hash' => 'dp_msi_status_test',
            ]);

            $msiSub = ProgramSubmission::create([
                'area' => 'jabar',
                'brand' => 'itel',
                'submission_timestamp' => '05/12/2026 09:30:00',
                'region' => 'BENGKULU',
                'id_real' => '004.777',
                'dealer_name' => 'TOKO MSI STATUS',
                'program_name' => 'PROGRAM MSI STATUS',
                'sales_name' => 'ANGGA FRANSISKA',
                'credit_note_url' => 'https://example.com/cn-msi.pdf',
                'net_pay' => 105405,
                'dpp' => 108108,
                'row_hash' => 'sub_msi_status_test',
            ]);

            app(ProgramReconciliationService::class)->reconcileSingle($msiDp, $msiSub);
            $this->assertSame('12/5/2026', $msiDp->fresh()->msi_ket_tgl_status);

            // Jika kolom di grid diubah manual, reconcile ulang (force=false) tidak menimpanya
            $msiDp->update(['msi_ket_tgl_status' => '12/6/2026']);
            app(ProgramReconciliationService::class)->reconcileSingle($msiDp->fresh(), $msiSub, force: false);
            $this->assertSame('12/6/2026', $msiDp->fresh()->msi_ket_tgl_status);

            // Submit langsung via form publik MSI saat Data Program baru dibuat juga langsung mengisi tanggal hari ini (n/j/Y)
            $this->travelTo('2026-12-15 16:50:00');
            $dpForm = DataProgram::create([
                'area' => 'jabar',
                'brand' => 'itel',
                'kode_bt' => '004.888',
                'dealer_name' => 'TOKO FORM SUBMIT',
                'program_name' => 'Key Model Sell Through Program',
                'region' => 'JAMBI',
                'net_pay' => 105405,
                'dpp' => 108108,
                'wajib_pajak' => 'NON PKP',
                'row_hash' => 'dp_msi_form_submit_test',
            ]);

            config([
                'services.openai_compatible.api_key' => 'test-key',
                'services.openai_compatible.base_url' => 'https://ai.test/v1',
                'services.wag.token' => 'fake-wag-token',
            ]);

            Http::fake([
                'https://ai.test/*' => Http::response([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'TOKO FORM SUBMIT',
                                'program_name' => 'Key Model Sell Through Program',
                                'incentive' => 120000,
                                'dpp' => 108108,
                                'nilai_pph' => 2703,
                                'net_pay' => 105405,
                                'has_stamp' => true,
                                'has_signature' => true,
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                ],
                            ]),
                        ],
                    ]],
                ], 200),
                '*' => Http::response(['success' => true], 200),
            ]);

            $this->postJson('/api/program-submissions/submit-form', [
                'program_names' => ['Key Model Sell Through Program'],
                'region' => 'JAMBI',
                'id_real' => '004.888',
                'dealer_name' => 'TOKO FORM SUBMIT',
                'sales_name' => 'SALES JAMBI',
                'email' => 'jambi@contoh.test',
                'is_pkp' => '0',
                'settlement_method' => 'potong',
                'credit_note_file' => $this->createMinimalPdf('CN_MSI_TGL'),
            ], ['X-Company' => 'msi', 'X-Brand' => 'itel'])
                ->assertOk()
                ->assertJsonPath('matched_count', 1);

            $this->assertSame('12/15/2026', $dpForm->fresh()->msi_ket_tgl_status);
        });
    }

    public function test_msi_refund_invoice_does_not_require_faktur_pajak_even_for_pkp_dealers_while_normal_pkp_and_cv_top_still_require_it(): void
    {
        Company::query()->firstOrCreate(['id' => 1], ['name' => 'CV TOP SELULAR', 'slug' => 'top']);
        Company::query()->firstOrCreate(['id' => 2], ['name' => 'PT MEDIA SELULAR INDONESIA', 'slug' => 'msi']);

        // 1. Setup MSI PKP Dealer (CV. JSH SUKSES ABADI) + Data Program REFUND (PPN 0, PPh 0, Net Pay 1.500.000)
        $refundDp = app(CompanyContext::class)->run(2, function (): DataProgram {
            Dealer::create([
                'area' => 'jabar',
                'brand' => 'tecno',
                'kode_bt' => '320.413',
                'dealer_name' => 'CV. JSH SUKSES ABADI',
                'region' => 'SUMATERA SELATAN',
                'npwp_type' => 'PKP',
                'npwp' => '1000000009466999',
                'email' => 'jsh@contoh.test',
                'is_active' => true,
            ]);

            return DataProgram::create([
                'row_hash' => 'msi_refund_jsh_1',
                'area' => 'jabar',
                'brand' => 'tecno',
                'kode_bt' => '320.413',
                'dealer_name' => 'CV. JSH SUKSES ABADI',
                'region' => 'SUMATERA SELATAN',
                'program_name' => 'July 2026 POVA 8 5G Pre-Order Price Protection',
                'wajib_pajak' => 'REFUND',
                'msi_remark_ii' => 'REFUND',
                'incentive' => 1500000,
                'dpp' => 0,
                'dpp_lain' => 0,
                'ppn' => 0,
                'nilai_pph' => 0,
                'net_pay' => 1500000,
                'no_po_sj' => '2608023852',
                'status_potong_purchase' => 'BELUM BISA POTONG',
            ]);
        });

        config([
            'services.openai_compatible.api_key' => 'test-key',
            'services.openai_compatible.base_url' => 'https://ai.test/v1',
            'services.wag.token' => 'fake-wag-token',
        ]);

        // Simulasi respons AI per skenario: (1) MSI REFUND PPN=0, (2) MSI PKP normal PPN>0, (3) CV TOP PKP
        Http::fake([
            'https://ai.test/*' => function (Request $request) {
                $body = json_encode($request->data());

                if (str_contains((string) $body, 'Program Reguler PKP')) {
                    return Http::response([
                        'choices' => [[
                            'message' => [
                                'content' => json_encode([
                                    'dealer_name' => 'CV. JSH SUKSES ABADI',
                                    'cn_program_name' => 'Program Reguler PKP',
                                    'incentive' => 1110000,
                                    'dpp' => 1000000,
                                    'dpp_lain' => 916667,
                                    'ppn' => 110000,
                                    'nilai_pph' => 20000,
                                    'net_pay' => 1090000,
                                    'has_stamp' => true,
                                    'has_signature' => true,
                                    'note_pph' => 'ok',
                                    'doc_validation' => [
                                        'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                    ],
                                ]),
                            ],
                        ]],
                    ], 200);
                }

                if (str_contains((string) $body, 'CV TOP PKP DEALER')) {
                    return Http::response([
                        'choices' => [[
                            'message' => [
                                'content' => json_encode([
                                    'dealer_name' => 'CV TOP PKP DEALER',
                                    'cn_program_name' => 'PROGRAM CV TOP',
                                    'dpp' => 1000000,
                                    'dpp_lain' => 0,
                                    'ppn' => 0,
                                    'nilai_pph' => 0,
                                    'net_pay' => 1000000,
                                    'has_stamp' => true,
                                    'has_signature' => true,
                                    'note_pph' => 'ok',
                                    'doc_validation' => [
                                        'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                    ],
                                ]),
                            ],
                        ]],
                    ], 200);
                }

                return Http::response([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'dealer_name' => 'CV. JSH SUKSES ABADI',
                                'cn_program_name' => 'July 2026 POVA 8 5G Pre-Order Price Protection',
                                'incentive' => 1500000,
                                'dpp' => 1351351,
                                'dpp_lain' => 0,
                                'ppn' => 0,
                                'nilai_pph' => 0,
                                'net_pay' => 1500000,
                                'has_stamp' => true,
                                'has_signature' => true,
                                'note_pph' => 'ok',
                                'doc_validation' => [
                                    'cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK'],
                                ],
                            ]),
                        ],
                    ]],
                ], 200);
            },
            '*' => Http::response(['success' => true], 200),
        ]);

        // Pre-validate tanpa Faktur Pajak -> lolos (is_refund_no_faktur = true, requires_faktur = false, BISA DI POTONG)
        $this->postJson('/api/program-submissions/pre-validate', [
            'program_names' => ['July 2026 POVA 8 5G Pre-Order Price Protection'],
            'region' => 'SUMATERA SELATAN',
            'id_real' => '320.413',
            'kode_bt' => '320.413',
            'dealer_name' => 'CV. JSH SUKSES ABADI',
            'sales_name' => 'TRI YUDHA',
            'is_pkp' => '1',
            'credit_note_file' => $this->createMinimalPdf('INVOICE_REFUND_JSH'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonPath('data.is_clean', true)
            ->assertJsonPath('data.is_refund_no_faktur', true)
            ->assertJsonPath('data.requires_faktur', false)
            ->assertJsonPath('data.cek_dokumen', 'LENGKAP')
            ->assertJsonPath('data.status_potong_purchase', 'BISA DI POTONG');

        // Submit tanpa Faktur Pajak -> sukses & otomatis reconcile ke Data Program sebagai LENGKAP / BISA DI POTONG
        $this->postJson('/api/program-submissions/submit-form', [
            'program_names' => ['July 2026 POVA 8 5G Pre-Order Price Protection'],
            'region' => 'SUMATERA SELATAN',
            'id_real' => '320.413',
            'kode_bt' => '320.413',
            'dealer_name' => 'CV. JSH SUKSES ABADI',
            'sales_name' => 'TRI YUDHA',
            'email' => 'jsh@contoh.test',
            'is_pkp' => '1',
            'settlement_method' => 'potong',
            'credit_note_file' => $this->createMinimalPdf('INVOICE_REFUND_JSH'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonPath('matched_count', 1);

        $refundDp->refresh();
        $this->assertSame('LENGKAP', $refundDp->cek_dokumen);
        $this->assertSame('BISA DI POTONG', $refundDp->status_potong_purchase);

        // 2. Invoice MSI PKP normal (ber-PPN > 0) untuk dealer yang sama tetap WAJIB Faktur Pajak
        $this->postJson('/api/program-submissions/pre-validate', [
            'program_names' => ['Program Reguler PKP'],
            'region' => 'SUMATERA SELATAN',
            'id_real' => '320.413',
            'kode_bt' => '320.413',
            'dealer_name' => 'CV. JSH SUKSES ABADI',
            'sales_name' => 'TRI YUDHA',
            'is_pkp' => '1',
            'credit_note_file' => $this->createMinimalPdf('INVOICE_PKP_REGULER'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonPath('data.is_refund_no_faktur', false)
            ->assertJsonPath('data.requires_faktur', true)
            ->assertJsonPath('data.cek_dokumen', 'FAKTUR BELUM ADA')
            ->assertJsonPath('data.status_potong_purchase', 'BELUM BISA POTONG');

        // 3. CV TOP dealer PKP tidak tersentuh (tetap wajib Faktur Pajak walau AI mengembalikan PPN 0)
        Dealer::create([
            'area' => 'jabar',
            'brand' => '',
            'kode_bt' => 'BT77001',
            'dealer_name' => 'CV TOP PKP DEALER',
            'region' => 'BIG BANDUNG',
            'npwp_type' => 'BADAN',
            'email' => 'toppkp@contoh.test',
            'is_active' => true,
        ]);

        $this->postJson('/api/program-submissions/pre-validate', [
            'program_name' => 'PROGRAM CV TOP',
            'region' => 'BIG BANDUNG',
            'id_real' => 'BT77001',
            'kode_bt' => 'BT77001',
            'dealer_name' => 'CV TOP PKP DEALER',
            'sales_name' => 'SALES TOP',
            'is_pkp' => '1',
            'credit_note_file' => $this->createMinimalPdf('CN_TOP_PKP'),
        ], ['X-Area' => 'jabar'])
            ->assertOk()
            ->assertJsonPath('data.is_refund_no_faktur', false)
            ->assertJsonPath('data.requires_faktur', true)
            ->assertJsonPath('data.cek_dokumen', 'FAKTUR BELUM ADA')
            ->assertJsonPath('data.status_potong_purchase', 'BELUM BISA POTONG');
    }

    public function test_msi_form_program_uses_kode_cust_instead_of_dcr_id_for_new_and_existing_submissions(): void
    {
        Storage::fake('public');
        Cache::flush();
        config([
            'services.openai_compatible.api_key' => 'test-key',
            'services.openai_compatible.base_url' => 'https://ai.test/v1',
            'services.wag.token' => 'fake-wag-token',
        ]);

        app(CompanyContext::class)->run(2, function (): void {
            Dealer::create([
                'brand' => 'tecno',
                'region' => 'SUMATERA BARAT',
                'kode_bt' => '028.145',
                'id_realme' => 'ID407798',
                'dealer_name' => 'ACHA SMARTPHONE',
                'email' => 'acha@contoh.test',
                'npwp_type' => 'NON PKP',
                'is_active' => true,
            ]);
            Dealer::create([
                'brand' => 'tecno',
                'region' => 'RIAU',
                'kode_bt' => '321.068',
                'id_realme' => 'ID408623',
                'dealer_name' => 'ZARA MOBILE RIAU',
                'email' => 'zara@contoh.test',
                'npwp_type' => 'NON PKP',
                'is_active' => true,
            ]);

            // Existing legacy MSI submission previously saved with IDE DCR (ID408623)
            ProgramSubmission::create([
                'brand' => 'tecno',
                'area' => 'jabar',
                'row_hash' => 'existing-msi-dcr-submission',
                'region' => 'RIAU',
                'id_real' => 'ID408623',
                'dealer_name' => 'ZARA MOBILE RIAU',
                'program_name' => 'PROGRAM LAMA',
                'sales_name' => 'SALES RIAU',
                'raw_data' => ['source' => 'web_form'],
            ]);
        });

        Http::fake([
            'https://ai.test/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'is_clean' => true,
                            'has_swapped' => false,
                            'has_merged' => false,
                            'has_invalid' => false,
                            'dealer_name' => 'ACHA SMARTPHONE',
                            'cn_program_name' => 'PROGRAM BARU CSA',
                            'financial' => ['incentive' => 100000, 'dpp' => 90090, 'ppn' => 0, 'nilai_pph' => 2252, 'net_pay' => 87838],
                            'cn_items' => [[
                                'program_name' => 'PROGRAM BARU CSA',
                                'incentive' => 100000,
                                'dpp' => 90090,
                                'ppn' => 0,
                                'nilai_pph' => 2252,
                                'net_pay' => 87838,
                            ]],
                            'doc_validation' => ['cn' => ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'OK']],
                        ]),
                    ],
                ]],
            ], 200),
            '*' => Http::response(['success' => true], 200),
        ]);

        // Even if payload sends IDE DCR (ID407798), MSI stores Kode Cust (028.145)
        $this->postJson('/api/program-submissions/submit-form', [
            'program_names' => ['PROGRAM BARU CSA'],
            'region' => 'SUMATERA BARAT',
            'id_real' => 'ID407798',
            'kode_bt' => '028.145',
            'dealer_name' => 'ACHA SMARTPHONE',
            'sales_name' => 'SALES SUMBAR',
            'is_pkp' => '0',
            'credit_note_file' => $this->createMinimalPdf('CN_ACHA'),
        ], ['X-Company' => 'msi', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonPath('submission.id_real', '028.145');

        $admin = User::factory()->create(['role' => 'admin', 'company_slugs' => ['top', 'msi']]);

        // Listing MSI submissions returns Kode Cust for both new (028.145) and existing DCR-saved (ID408623 -> 321.068) rows
        $list = $this->actingAs($admin)
            ->getJson('/api/program-submissions?source=web_form', ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'])
            ->assertOk();

        $byDealer = collect($list->json('submissions.data'))->keyBy('dealer_name');
        $this->assertSame('028.145', $byDealer['ACHA SMARTPHONE']['id_real']);
        $this->assertSame('321.068', $byDealer['ZARA MOBILE RIAU']['id_real']);

        // Searching by Kode Cust (321.068) also finds existing rows stored with old IDE DCR
        $this->actingAs($admin)
            ->getJson('/api/program-submissions?source=web_form&search=321.068', ['X-Company' => 'msi', 'X-Area' => 'jabar', 'X-Brand' => 'tecno'])
            ->assertOk()
            ->assertJsonCount(1, 'submissions.data')
            ->assertJsonPath('submissions.data.0.id_real', '321.068');
    }
}
