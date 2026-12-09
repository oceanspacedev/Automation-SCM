<?php

namespace Tests\Feature;

use App\Area;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\ProgramSubmission;
use App\Services\CompanyContext;
use App\Services\ProgramReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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
}
