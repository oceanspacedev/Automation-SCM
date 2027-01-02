<?php

namespace App\Services;

use App\Models\ArContact;
use App\Models\Brand;
use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\Invoice;
use App\Models\ProgramSubmission;
use App\Models\TeamContact;
use App\Models\TelemarketingContact;
use App\Models\WhatsAppLog;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class WhatsAppService
{
    /**
     * How many days the confirmation link sent to telemarketing, AR and the tax team stays valid.
     */
    public const CONFIRM_LINK_DAYS = 30;

    /**
     * Safe maximum length for WhatsApp document captions (under WhatsApp's 1,024-char limit).
     */
    public const MAX_DOCUMENT_CAPTION_LENGTH = 950;

    /**
     * Send invoice notification message via WAGHub WhatsApp Gateway.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendInvoiceMessage(Invoice $invoice, ?string $overridePhone = null): array
    {
        $phone = $overridePhone ?: ($invoice->whatsapp ?: $invoice->draft?->whatsapp);
        $cleanPhone = $this->formatPhone($phone);

        if (empty($cleanPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp tidak valid atau belum tersedia.',
                'provider_id' => null,
            ];
        }

        $apiUrl = rtrim(config('services.wag.url', 'https://waghub.mekayastudio.com'), '/').'/api/v1/messages';
        $token = config('services.wag.token');

        if (empty($token)) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'provider_id' => null,
            ];
        }

        $uuid = Str::uuid()->toString();
        $pdfUrl = $this->resolvePublicPdfUrl($invoice);
        $filename = "Invoice_{$invoice->invoice_number}.pdf";
        $messageText = mb_substr($this->buildInvoiceMessage($invoice, $pdfUrl), 0, self::MAX_DOCUMENT_CAPTION_LENGTH);

        $payload = [
            'idempotency_key' => $uuid,
            'recipient' => [
                'type' => 'phone',
                'value' => $cleanPhone,
            ],
            'message' => [
                'type' => 'document',
                'text' => $messageText,
                'attachment' => [
                    'url' => $pdfUrl,
                    'filename' => $filename,
                    'mime_type' => 'application/pdf',
                ],
            ],
            'purpose' => 'transactional',
            'mode' => 'async',
            'route_key' => 'default',
            'client_reference' => $invoice->invoice_number,
        ];

        try {
            $client = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'Idempotency-Key' => $uuid,
                ])
                ->timeout(25)
                ->retry(2, 500, throw: false);

            if (! config('services.wag.verify_ssl', false)) {
                $client = $client->withoutVerifying();
            }

            $response = $client->post($apiUrl, $payload);

            $data = $response->json();
            $providerMessageId = $data['data']['provider_message_id'] ?? ($data['data']['id'] ?? null);
            $gateway = $this->extractGatewayMeta($data);

            if ($response->successful() && ($response->status() === 200 || $response->status() === 201)) {
                WhatsAppLog::create([
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'recipient_phone' => $cleanPhone,
                    'status' => 'sent',
                    'provider_message_id' => $providerMessageId,
                    'provider_status' => $gateway['provider_status'],
                    'provider_message_id' => $gateway['provider_id'],
                    'message_id' => $gateway['message_id'],
                    'error_message' => null,
                ]);

                return [
                    'success' => true,
                    'message' => "Pesan WhatsApp invoice {$invoice->invoice_number} berhasil dikirim ke {$cleanPhone}.",
                    'provider_id' => $providerMessageId,
                    'provider_id' => $gateway['provider_id'],
                    'message_id' => $gateway['message_id'],
                    'provider_status' => $gateway['provider_status'],
                ];
            }

            $errorMessage = $data['message'] ?? ('HTTP Error '.$response->status());
            if (! empty($data['errors'])) {
                $errorMessage .= ' ('.json_encode($data['errors']).')';
            }

            WhatsAppLog::create([
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'recipient_phone' => $cleanPhone,
                'status' => 'failed',
                'provider_status' => 'failed',
                'provider_message_id' => null,
                'message_id' => null,
                'error_message' => $errorMessage,
            ]);

            return [
                'success' => false,
                'message' => 'Gagal mengirim pesan WhatsApp: '.$errorMessage,
                'provider_id' => null,
                'message_id' => null,
                'provider_status' => 'failed',
            ];
        } catch (Exception $e) {
            WhatsAppLog::create([
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'recipient_phone' => $cleanPhone,
                'status' => 'failed',
                'provider_status' => 'failed',
                'provider_message_id' => null,
                'message_id' => null,
                'error_message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Exception pengiriman WhatsApp: '.$e->getMessage(),
                'provider_id' => null,
                'message_id' => null,
                'provider_status' => 'failed',
            ];
        }
    }

    /**
     * Standardize Indonesian phone number to international 628... format.
     */
    public function formatPhone(?string $phone): ?string
    {
        if (empty($phone)) {
            return null;
        }

        // Remove spaces, dots, dashes, parentheses
        $cleaned = preg_replace('/[^\d+]/', '', trim($phone));

        // If starts with +, remove +
        if (str_starts_with($cleaned, '+')) {
            $cleaned = substr($cleaned, 1);
        }

        // If starts with 08, replace with 628
        if (str_starts_with($cleaned, '08')) {
            $cleaned = '628'.substr($cleaned, 2);
        } elseif (str_starts_with($cleaned, '8')) {
            $cleaned = '628'.substr($cleaned, 1);
        }

        // Basic sanity check: valid phone number must have at least 9 digits
        if (strlen($cleaned) < 9) {
            return null;
        }

        return $cleaned;
    }

    /**
     * Build formatted Indonesian WhatsApp message for an invoice.
     */
    public function buildInvoiceMessage(Invoice $invoice, ?string $pdfUrl = null): string
    {
        $recipientName = $invoice->dealer_name ?: $invoice->customer_name;
        $dppFormatted = number_format((float) $invoice->dpp, 0, '.', ',');
        $netpayFormatted = number_format((float) $invoice->netpay, 0, '.', ',');

        if (empty($pdfUrl)) {
            $pdfUrl = $this->resolvePublicPdfUrl($invoice);
        }

        $lines = [
            '*INVOICE PEMBAYARAN - SCM*',
            'Kepada Yth.',
            "*{$recipientName}*",
            '',
            'Bersama ini kami sampaikan rincian invoice Anda:',
            "• *No. Invoice:* {$invoice->invoice_number}",
            '• *Tanggal:* '.($invoice->invoice_date ?: '-'),
            "• *Dealer:* {$invoice->dealer_name} ({$invoice->dealer_code})",
            '• *Customer:* '.($invoice->customer_name ?: '-'),
            '• *Program:* '.($invoice->program_name ?: '-'),
            '• *Periode:* '.($invoice->program_period ?: '-'),
            "• *DPP:* Rp {$dppFormatted}",
        ];

        if ((float) $invoice->dpp_lain > 0) {
            $lines[] = '• *DPP Lain:* Rp '.number_format((float) $invoice->dpp_lain, 0, '.', ',');
        }

        if ((float) $invoice->ppn > 0) {
            $lines[] = '• *PPN (12%):* Rp '.number_format((float) $invoice->ppn, 0, '.', ',');
        }

        if ((float) $invoice->pph > 0) {
            $lines[] = '• *PPh:* (Rp '.number_format((float) $invoice->pph, 0, '.', ',').')';
        }

        $lines[] = '--------------------------------------';
        $lines[] = "*Total Net Pay: Rp {$netpayFormatted}*";
        $lines[] = '--------------------------------------';
        $lines[] = 'Dokumen PDF terlampir atau dapat diakses via:';
        $lines[] = $pdfUrl;
        $lines[] = '';
        $lines[] = 'Catatan:';
        $lines[] = '1. Saldo program dapat digunakan maksimal 30 hari sejak tanggal terbit.';
        $lines[] = '2. Untuk Dealer PKP, terbitkan Faktur Pajak sesuai tanggal berjalan jika lewat tgl 5.';
        $lines[] = '3. Dokumen '.$invoice->brandName().' upload ke: '.$invoice->documentUploadUrl();
        $lines[] = '';
        $lines[] = 'Terima kasih atas kerja sama Anda.';
        $lines[] = '';
        $lines[] = '_Ocean Space - Pesan otomatis sistem SCM Invoice_';

        $message = implode("\n", $lines);
        if (mb_strlen($message) <= self::MAX_DOCUMENT_CAPTION_LENGTH) {
            return $message;
        }

        // Prioritaskan link form upload tetap utuh jika nama program/URL sangat panjang
        $compactLines = array_values(array_filter(
            $lines,
            static fn (string $line): bool => $line !== 'Terima kasih atas kerja sama Anda.'
        ));
        $compact = implode("\n", $compactLines);
        if (mb_strlen($compact) <= self::MAX_DOCUMENT_CAPTION_LENGTH) {
            return $compact;
        }

        $overflow = mb_strlen($compact) - self::MAX_DOCUMENT_CAPTION_LENGTH;
        $programText = (string) ($invoice->program_name ?: '-');
        if (mb_strlen($programText) > 25) {
            $maxProgram = max(20, mb_strlen($programText) - $overflow - 3);
            $compactLines = array_map(
                static fn (string $line): string => str_starts_with($line, '• *Program:* ')
                    ? '• *Program:* '.Str::limit($programText, $maxProgram, '…')
                    : $line,
                $compactLines
            );
        }

        return implode("\n", $compactLines);
    }

    /**
     * Resolve the base URL dynamically prioritizing customBase, public APP_URL, or incoming request host.
     */
    public function resolveBaseUrl(): string
    {
        $customBase = config('services.wag.public_url');
        if (! empty($customBase) && ! str_contains($customBase, 'localhost') && ! str_contains($customBase, '127.0.0.1')) {
            return rtrim($customBase, '/');
        }

        $appUrl = config('app.url');
        if (! empty($appUrl) && ! str_contains($appUrl, 'localhost') && ! str_contains($appUrl, '127.0.0.1')) {
            return rtrim($appUrl, '/');
        }

        try {
            if (function_exists('request') && request() && request()->hasHeader('Host')) {
                $reqHost = request()->getHttpHost();
                if (! empty($reqHost) && ! str_contains($reqHost, 'localhost') && ! str_contains($reqHost, '127.0.0.1')) {
                    return request()->getScheme().'://'.$reqHost;
                }
            }
        } catch (\Throwable $e) {
            // ignore
        }

        return rtrim($customBase ?: ($appUrl ?: url('/')), '/');
    }

    /**
     * Whether the WhatsApp gateway can fetch a URL from the internet: not localhost, a private network IP (e.g.
     * 192.168.x.x when the app is opened over Wi-Fi), or a local domain such as invoice.test.
     */
    public function isPublicUrl(string $url): bool
    {
        $host = trim(strtolower((string) parse_url($url, PHP_URL_HOST)), '[]');

        if ($host === '' || $host === 'localhost' || preg_match('/\.(localhost|test|local|internal)$/', $host)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        return true;
    }

    /**
     * Resolve publicly accessible URL for the invoice PDF document.
     */
    public function resolvePublicPdfUrl(Invoice $invoice): string
    {
        // 1. If base URL is public (e.g. staging IP, domain, tunnel), use it
        $baseUrl = $this->resolveBaseUrl();
        if ($this->isPublicUrl($baseUrl)) {
            return "{$baseUrl}/invoices/{$invoice->id}/pdf?company=".Company::findOrFail($invoice->company_id)->slug;
        }

        // 2. For local development, mirror the PDF to a temporary public host so WAGHub can fetch the direct binary
        $mirrorUrl = $this->uploadToTemporaryPublicMirror($invoice);
        if (! empty($mirrorUrl)) {
            return $mirrorUrl;
        }

        return url("/invoices/{$invoice->id}/pdf").'?company='.Company::findOrFail($invoice->company_id)->slug;
    }

    /**
     * Upload invoice PDF content to temporary public mirror for local development.
     */
    protected function uploadToTemporaryPublicMirror(Invoice $invoice): ?string
    {
        try {
            $pdfContent = app(InvoiceGenerator::class)->storedOrRenderedPdf($invoice);

            if (empty($pdfContent)) {
                return null;
            }

            return $this->mirrorPublicly($pdfContent, "Invoice_{$invoice->invoice_number}.pdf");
        } catch (Exception $e) {
            Log::warning("Gagal mirror PDF invoice ke host publik: {$e->getMessage()}");
        }

        return null;
    }

    /**
     * Upload a file (an invoice PDF or a ZIP of them) to a temporary public host (local development), so the
     * WhatsApp gateway can fetch it.
     */
    public function mirrorPublicly(string $content, string $filename): ?string
    {
        try {
            // 1. Primary: Litterbox (Catbox.moe) - 72h retention, direct raw binary stream
            try {
                $response = Http::withoutVerifying()
                    ->timeout(15)
                    ->attach('fileToUpload', $content, $filename)
                    ->post('https://litterbox.catbox.moe/resources/internals/api.php', [
                        'reqtype' => 'fileupload',
                        'time' => '72h',
                    ]);

                $url = trim($response->body());
                if ($response->successful() && str_starts_with($url, 'http')) {
                    return $url;
                }
            } catch (Exception $e) {
                Log::warning("Litterbox mirror gagal: {$e->getMessage()}");
            }

            // 2. Fallback: tmpfiles.org with regex-extracted direct download link
            try {
                $response = Http::withoutVerifying()
                    ->timeout(15)
                    ->attach('file', $content, $filename)
                    ->post('https://tmpfiles.org/api/v1/upload');

                if ($response->successful() && $rawUrl = $response->json('data.url')) {
                    $pageResponse = Http::withoutVerifying()->timeout(10)->get($rawUrl);
                    if ($pageResponse->successful() && preg_match('/<a[^>]+href="([^"]*dl\/[^"]+)"/i', $pageResponse->body(), $matches)) {
                        return $matches[1];
                    }
                }
            } catch (Exception $e) {
                Log::warning("tmpfiles fallback mirror gagal: {$e->getMessage()}");
            }
        } catch (Exception $e) {
            Log::warning("Gagal mirror file invoice ke host publik: {$e->getMessage()}");
        }

        return null;
    }

    /**
     * Send a document with a caption to a WhatsApp number, e.g. the ZIP of a region's invoices to its telemarketing.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDocument(string $phone, string $text, string $fileUrl, string $filename, string $mimeType, string $clientReference): array
    {
        $cleanPhone = $this->formatPhone($phone);

        if (empty($cleanPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp tidak valid atau belum tersedia.',
                'provider_id' => null,
            ];
        }

        $token = config('services.wag.token');

        if (empty($token)) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'provider_id' => null,
            ];
        }

        $uuid = Str::uuid()->toString();

        $payload = [
            'idempotency_key' => $uuid,
            'recipient' => [
                'type' => 'phone',
                'value' => $cleanPhone,
            ],
            'message' => [
                'type' => 'document',
                'text' => mb_substr($text, 0, self::MAX_DOCUMENT_CAPTION_LENGTH),
                'attachment' => [
                    'url' => $fileUrl,
                    'filename' => $filename,
                    'mime_type' => $mimeType,
                ],
            ],
            'purpose' => 'transactional',
            'mode' => 'async',
            'route_key' => 'default',
            'client_reference' => $clientReference,
        ];

        try {
            $client = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'Idempotency-Key' => $uuid,
                ])
                ->timeout(25)
                ->retry(2, 500, throw: false);

            if (! config('services.wag.verify_ssl', false)) {
                $client = $client->withoutVerifying();
            }

            $response = $client->post(rtrim(config('services.wag.url', 'https://waghub.mekayastudio.com'), '/').'/api/v1/messages', $payload);
            $data = $response->json();
            $gateway = $this->extractGatewayMeta($data);

            if ($response->successful() && ($response->status() === 200 || $response->status() === 201)) {
                return [
                    'success' => true,
                    'message' => "{$filename} berhasil dikirim ke WhatsApp {$cleanPhone}.",
                    'provider_id' => $data['data']['provider_message_id'] ?? ($data['data']['id'] ?? null),
                    'provider_id' => $gateway['provider_id'],
                    'message_id' => $gateway['message_id'],
                    'provider_status' => $gateway['provider_status'],
                ];
            }

            $errorMessage = $data['message'] ?? ('HTTP Error '.$response->status());
            if (! empty($data['errors'])) {
                $errorMessage .= ' ('.json_encode($data['errors']).')';
            }

            return [
                'success' => false,
                'message' => 'Gagal mengirim pesan WhatsApp: '.$errorMessage,
                'provider_id' => null,
                'message_id' => null,
                'provider_status' => 'failed',
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Exception pengiriman WhatsApp: '.$e->getMessage(),
                'provider_id' => null,
                'message_id' => null,
                'provider_status' => 'failed',
            ];
        }
    }

    /**
     * Build the WhatsApp to a region's telemarketing that comes with one ZIP of its invoice PDFs.
     * Lists unique program names once in the header and caps shown items so the caption fits
     * within MAX_DOCUMENT_CAPTION_LENGTH and never truncates the ZIP URL or form upload link.
     *
     * @param  Collection<int, Invoice>  $invoices
     */
    public function buildRegionInvoiceMessage(string $region, ?string $telemarketingName, Collection $invoices, string $fileUrl): string
    {
        $rupiah = fn ($amount) => 'Rp '.number_format((float) $amount, 0, '.', ',');
        $uniquePrograms = $this->uniqueInvoicePrograms($invoices);

        $baseHeaderLines = [
            '*INVOICE PEMBAYARAN - SCM*',
            "*Region {$region}* · {$invoices->count()} invoice",
            'Kepada Yth. '.($telemarketingName ?: 'Tim Telemarketing'),
        ];

        $first = $invoices->first();
        $footerLines = [
            '*Total Net Pay: '.$rupiah($invoices->sum(fn (Invoice $invoice) => (float) $invoice->netpay)).'*',
            'Semua invoice ada di file ZIP terlampir (satu PDF per invoice), atau via:',
            $fileUrl,
            '',
            'Catatan:',
            '1. Saldo program dapat digunakan maksimal 30 hari sejak tanggal terbit.',
            '2. Untuk Dealer PKP, terbitkan Faktur Pajak sesuai tanggal berjalan jika lewat tgl 5.',
            '3. Dokumen '.$first->brandName().' upload ke: '.$first->documentUploadUrl(),
            '',
            '_Ocean Space - Pesan otomatis sistem SCM Invoice_',
        ];

        $compose = static function (array $programLines, int $remainingPrograms, array $itemLines, int $remainingItems) use ($baseHeaderLines, $footerLines): string {
            $header = [...$baseHeaderLines, ...$programLines];
            if ($remainingPrograms > 0) {
                $header[] = "  … dan {$remainingPrograms} program lainnya";
            }

            $body = $itemLines;
            if ($remainingItems > 0) {
                $body[] = "… dan {$remainingItems} invoice lainnya (lihat ZIP).";
            }

            return implode("\n", [
                ...$header,
                '',
                ...$body,
                '',
                ...$footerLines,
            ]);
        };

        $totalCount = $invoices->count();
        $firstInvoiceLine = $first !== null
            ? "1. {$first->invoice_number} · {$first->dealer_name} · {$rupiah($first->netpay)}"
            : '';

        // Fit unique program names in the header while reserving space for at least 1 invoice line + full footer
        $programLines = [];
        $totalPrograms = $uniquePrograms->count();
        foreach ($uniquePrograms as $program) {
            $candidatePrograms = [...$programLines, "  {$program}"];
            $remainingPrograms = $totalPrograms - count($candidatePrograms);
            $minItems = $firstInvoiceLine !== '' ? [$firstInvoiceLine] : [];
            $minRemainingItems = max(0, $totalCount - count($minItems));

            if (mb_strlen($compose($candidatePrograms, $remainingPrograms, $minItems, $minRemainingItems)) > self::MAX_DOCUMENT_CAPTION_LENGTH) {
                break;
            }

            $programLines = $candidatePrograms;
        }
        $remainingPrograms = $totalPrograms - count($programLines);

        // Fit as many invoice lines (up to 15) as fit within the 950-char document caption limit
        $shownLines = [];
        foreach ($invoices->take(15)->values() as $index => $invoice) {
            $line = ($index + 1).". {$invoice->invoice_number} · {$invoice->dealer_name} · {$rupiah($invoice->netpay)}";
            $candidateLines = [...$shownLines, $line];
            $remainingItems = $totalCount - count($candidateLines);

            if (mb_strlen($compose($programLines, $remainingPrograms, $candidateLines, $remainingItems)) > self::MAX_DOCUMENT_CAPTION_LENGTH) {
                break;
            }

            $shownLines = $candidateLines;
        }

        $result = $compose($programLines, $remainingPrograms, $shownLines, $totalCount - count($shownLines));

        // Fallback ekstrem: jika tetap > 950 karakter, pangkas link ZIP teks (file ZIP sudah terlampir) agar link form upload tetap utuh
        if (mb_strlen($result) > self::MAX_DOCUMENT_CAPTION_LENGTH) {
            $minimalFooter = [
                '*Total Net Pay: '.$rupiah($invoices->sum(fn (Invoice $invoice) => (float) $invoice->netpay)).'*',
                'Semua invoice ada di file ZIP terlampir (satu PDF per invoice).',
                '',
                'Catatan:',
                '1. Saldo program dapat digunakan maksimal 30 hari sejak tanggal terbit.',
                '2. Untuk Dealer PKP, terbitkan Faktur Pajak sesuai tanggal berjalan jika lewat tgl 5.',
                '3. Dokumen '.$first->brandName().' upload ke: '.$first->documentUploadUrl(),
                '',
                '_Ocean Space - Pesan otomatis sistem SCM Invoice_',
            ];

            $result = implode("\n", [
                ...$baseHeaderLines,
                '',
                "… {$totalCount} invoice (lihat ZIP).",
                '',
                ...$minimalFooter,
            ]);
        }

        return $result;
    }

    /**
     * Unique non-empty program names across a collection of invoices (case-insensitive dedup, preserving order).
     *
     * @param  Collection<int, Invoice>  $invoices
     * @return Collection<int, string>
     */
    private function uniqueInvoicePrograms(Collection $invoices): Collection
    {
        $seen = [];
        $programs = [];

        foreach ($invoices as $invoice) {
            $program = trim((string) ($invoice->program_name ?: ($invoice->draft?->program_name ?? '')));
            if ($program === '' || $program === '-') {
                continue;
            }

            $key = mb_strtoupper(preg_replace('/\s+/', ' ', $program) ?? $program);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $programs[] = $program;
            }
        }

        return collect($programs);
    }

    /**
     * Build formatted message reminding telemarketing to upload the invoice document to Google Form / Form Program.
     */
    public function buildInvoiceUploadReminderMessage(Invoice $invoice, string $uploadUrl): string
    {
        $dealerName = $invoice->dealer_name ?: '-';
        $kodeBt = $invoice->dealer_code ?: ($invoice->draft?->kode_bt ?: '-');
        $programName = $invoice->program_name ?: '-';
        $netPayFormatted = 'Rp '.number_format((float) ($invoice->netpay ?? 0), 0, ',', '.');
        $invoiceNumber = $invoice->invoice_number ?: '-';

        $lines = [
            '*⚠️ PENGINGAT: DOKUMEN BELUM DI-UPLOAD KE FORM PROGRAM*',
            '',
            'Halo Tim Telemarketing / Sales,',
            "Dokumen klaim/invoice berikut *BELUM DI-UPLOAD* ke Form Program {$invoice->brandName()}:",
            '',
            "*No. Invoice:* {$invoiceNumber}",
            "*Dealer:* {$dealerName} ({$kodeBt})",
            "*Program:* {$programName}",
            "*Total Net Pay:* {$netPayFormatted}",
            '',
            'Mohon segera pastikan dokumen fisik telah ditandatangani & dicap basah oleh pihak dealer, kemudian unggah dokumennya melalui tautan formulir berikut:',
            '',
            '👉 *[ LINK FORM UPLOAD DOKUMEN ]*',
            $uploadUrl,
            '',
            'Terima kasih atas kerja samanya.',
            '_Ocean Space - Pesan otomatis sistem SCM Invoice_',
        ];

        return implode("\n", $lines);
    }

    /**
     * Build region batch message reminding telemarketing of invoices whose documents are not yet uploaded.
     *
     * @param  Collection<int, Invoice>  $invoices
     */
    public function buildRegionUploadReminderMessage(string $region, ?string $telemarketingName, Collection $invoices, string $uploadUrl): string
    {
        $first = $invoices->first();
        $brandName = $first?->brandName() ?? 'Program';
        $greeting = $telemarketingName ? "Halo {$telemarketingName} (Tim Telemarketing / Sales)," : 'Halo Tim Telemarketing / Sales,';
        $uniquePrograms = $this->uniqueInvoicePrograms($invoices);

        $headerLines = [
            '*⚠️ PENGINGAT: DOKUMEN BELUM DI-UPLOAD KE FORM PROGRAM*',
            '',
            $greeting,
            "Berikut daftar invoice Region *{$region}* yang dokumennya *BELUM DI-UPLOAD* ke Form Program {$brandName}:",
        ];
        foreach ($uniquePrograms as $program) {
            $headerLines[] = "  {$program}";
        }

        $footerLines = [
            'Mohon segera pastikan dokumen telah ditandatangani & dicap dealer, lalu unggah dokumen melalui tautan formulir berikut:',
            '',
            '👉 *[ LINK FORM UPLOAD DOKUMEN ]*',
            $uploadUrl,
            '',
            'Terima kasih atas kerja samanya.',
            '_Ocean Space - Pesan otomatis sistem SCM Invoice_',
        ];

        $compose = static function (array $itemLines, int $remaining) use ($headerLines, $footerLines): string {
            $body = $itemLines;
            if ($remaining > 0) {
                $body[] = "… dan {$remaining} invoice lainnya.";
            }

            return implode("\n", [
                ...$headerLines,
                '',
                ...$body,
                '',
                ...$footerLines,
            ]);
        };

        $totalCount = $invoices->count();
        $shownLines = [];

        foreach ($invoices->take(15)->values() as $index => $invoice) {
            $rupiah = 'Rp '.number_format((float) ($invoice->netpay ?? 0), 0, ',', '.');
            $line = ($index + 1).". {$invoice->invoice_number} · {$invoice->dealer_name} · {$rupiah}";
            $candidateLines = [...$shownLines, $line];
            $remaining = $totalCount - count($candidateLines);

            if (mb_strlen($compose($candidateLines, $remaining)) > 3800) {
                break;
            }

            $shownLines = $candidateLines;
        }

        return $compose($shownLines, $totalCount - count($shownLines));
    }

    /**
     * Send upload reminder for a single invoice to telemarketing via WhatsApp.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendInvoiceUploadReminderToTelemarketing(Invoice $invoice, ?string $overridePhone = null): array
    {
        $lookupDealer = fn (): ?Dealer => Dealer::findByIdReal($invoice->draft?->kode_bt, $invoice->dealer_name)
            ?? Dealer::findByIdReal($invoice->dealer_code ?: $invoice->draft?->dealer_code, $invoice->dealer_name);

        $dealer = ! app(CompanyContext::class)->isLegacy() && filled($invoice->brand)
            ? app(BrandContext::class)->run($invoice->brand, $lookupDealer)
            : $lookupDealer();
        $region = $invoice->draft?->region ?: $dealer?->region;
        $telemarketingPhone = $dealer?->telemarketing_phone
            ?: TelemarketingContact::forRegion($region, $invoice->brand, $invoice->company_id ? (int) $invoice->company_id : null)?->whatsapp;

        $phone = $overridePhone ?: ($telemarketingPhone ?: config('services.wag.telemarketing_phone'));
        $text = $this->buildInvoiceUploadReminderMessage($invoice, $invoice->documentUploadUrl());
        $clientRef = "REMIND-UP-INV-{$invoice->id}-".now()->format('His');

        $result = $this->sendTextMessage($phone, $text, $clientRef);

        WhatsAppLog::create([
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'recipient_phone' => $this->formatPhone($phone) ?: $phone,
            'status' => $result['success'] ? 'sent' : 'failed',
            'provider_status' => $result['provider_status'] ?? ($result['success'] ? 'queued' : 'failed'),
            'provider_message_id' => $result['provider_id'] ?? null,
            'message_id' => $result['message_id'] ?? null,
            'error_message' => $result['success'] ? null : $result['message'],
        ]);

        return $result;
    }

    /**
     * Send general text message through the WhatsApp gateway.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     * @return array{success: bool, message: string, provider_id: ?string, message_id: ?string, provider_status: string}
     */
    public function sendTextMessage(string $phone, string $text, string $clientReference): array
    {
        $cleanPhone = $this->formatPhone($phone);
        if (empty($cleanPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp tidak valid atau belum disetel.',
                'provider_id' => null,
                'message_id' => null,
                'provider_status' => 'failed',
            ];
        }

        $res = $this->sendTeamText($cleanPhone, $text, $clientReference);

        return [
            'success' => $res['success'],
            'message' => $res['success']
                ? "Pesan WhatsApp berhasil dikirim ke {$cleanPhone}."
                : ($res['error'] ?? 'Pengiriman WhatsApp gagal.'),
            'provider_id' => $res['provider_id'] ?? null,
            'message_id' => $res['message_id'] ?? null,
            'provider_status' => $res['provider_status'] ?? ($res['success'] ? 'queued' : 'failed'),
        ];
    }

    /**
     * Send program claim notification message to Telemarketing with 1-click action links.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendProgramClaimNotificationToTelemarketing(ProgramSubmission $submission, ?string $overridePhone = null): array
    {
        $phone = $overridePhone ?: (config('services.wag.telemarketing_phone') ?: config('services.wag.ar_phone', '081224290502'));
        $cleanPhone = $this->formatPhone($phone);

        if (empty($cleanPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp Telemarketing tidak valid atau belum disetel.',
                'provider_id' => null,
            ];
        }

        $apiUrl = rtrim(config('services.wag.url', 'https://waghub.mekayastudio.com'), '/').'/api/v1/messages';
        $token = config('services.wag.token');

        if (empty($token)) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'provider_id' => null,
            ];
        }

        $baseUrl = $this->resolveBaseUrl();
        if (! empty($baseUrl)) {
            URL::forceRootUrl($baseUrl);
        }

        // Generate signed confirmation URL valid for CONFIRM_LINK_DAYS days
        $confirmUrl = URL::temporarySignedRoute(
            'program-submissions.confirm',
            now()->addDays(self::CONFIRM_LINK_DAYS),
            ['company' => Company::findOrFail(app(CompanyContext::class)->id())->slug, 'id' => $submission->id, 'role' => 'telemarketing']
        );

        $messageText = $this->buildProgramClaimTelemarketingMessage($submission, $confirmUrl);
        $uuid = Str::uuid()->toString();

        $payload = [
            'idempotency_key' => $uuid,
            'recipient' => [
                'type' => 'phone',
                'value' => $cleanPhone,
            ],
            'message' => [
                'type' => 'text',
                'text' => $messageText,
            ],
            'purpose' => 'transactional',
            'mode' => 'async',
            'route_key' => 'default',
            'client_reference' => "PROGRAM-CLAIM-TM-{$submission->id}",
        ];

        try {
            $client = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'Idempotency-Key' => $uuid,
                ])
                ->timeout(25)
                ->retry(2, 500, throw: false);

            if (! config('services.wag.verify_ssl', false)) {
                $client = $client->withoutVerifying();
            }

            $response = $client->post($apiUrl, $payload);
            $data = $response->json();
            $providerMessageId = $data['data']['provider_message_id'] ?? ($data['data']['id'] ?? null);

            if ($response->successful() && ($response->status() === 200 || $response->status() === 201)) {
                return [
                    'success' => true,
                    'message' => "Notifikasi klaim program {$submission->dealer_name} berhasil dikirim ke WhatsApp Telemarketing ({$cleanPhone}).",
                    'provider_id' => $providerMessageId,
                ];
            }

            $errorMessage = $data['message'] ?? ('HTTP Error '.$response->status());
            if (! empty($data['errors'])) {
                $errorMessage .= ' ('.json_encode($data['errors']).')';
            }

            return [
                'success' => false,
                'message' => 'Gagal mengirim pesan WhatsApp ke Telemarketing: '.$errorMessage,
                'provider_id' => null,
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Exception pengiriman WhatsApp ke Telemarketing: '.$e->getMessage(),
                'provider_id' => null,
            ];
        }
    }

    /**
     * Send program claim notification message to AR with 1-click action links.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendProgramClaimNotificationToAr(ProgramSubmission $submission, ?string $overridePhone = null): array
    {
        // AR tujuan: AR region/area pengajuan di Master AR; bila tidak ada AR aktif yang menangani, pakai nomor AR default
        $arContact = $overridePhone ? null : ArContact::forRecord($submission->areaEnum(), $submission->brand, $submission->region);
        $phone = $overridePhone ?: ($arContact?->whatsapp ?: config('services.wag.ar_phone', '081224290502'));
        $cleanPhone = $this->formatPhone($phone);

        if (empty($cleanPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp AR tidak valid atau belum disetel.',
                'provider_id' => null,
            ];
        }

        $apiUrl = rtrim(config('services.wag.url', 'https://waghub.mekayastudio.com'), '/').'/api/v1/messages';
        $token = config('services.wag.token');

        if (empty($token)) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'provider_id' => null,
            ];
        }

        $baseUrl = $this->resolveBaseUrl();
        if (! empty($baseUrl)) {
            URL::forceRootUrl($baseUrl);
        }

        // Generate signed confirmation URL valid for CONFIRM_LINK_DAYS days
        $confirmUrl = URL::temporarySignedRoute(
            'program-submissions.confirm',
            now()->addDays(self::CONFIRM_LINK_DAYS),
            ['company' => Company::findOrFail(app(CompanyContext::class)->id())->slug, 'id' => $submission->id, 'role' => 'ar']
        );

        $messageText = $this->buildProgramClaimMessage($submission, $confirmUrl, $arContact?->name);
        $uuid = Str::uuid()->toString();

        $payload = [
            'idempotency_key' => $uuid,
            'recipient' => [
                'type' => 'phone',
                'value' => $cleanPhone,
            ],
            'message' => [
                'type' => 'text',
                'text' => $messageText,
            ],
            'purpose' => 'transactional',
            'mode' => 'async',
            'route_key' => 'default',
            'client_reference' => "PROGRAM-CLAIM-{$submission->id}",
        ];

        try {
            $client = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'Idempotency-Key' => $uuid,
                ])
                ->timeout(25)
                ->retry(2, 500, throw: false);

            if (! config('services.wag.verify_ssl', false)) {
                $client = $client->withoutVerifying();
            }

            $response = $client->post($apiUrl, $payload);
            $data = $response->json();
            $providerMessageId = $data['data']['provider_message_id'] ?? ($data['data']['id'] ?? null);

            if ($response->successful() && ($response->status() === 200 || $response->status() === 201)) {
                return [
                    'success' => true,
                    'message' => "Notifikasi klaim program {$submission->dealer_name} berhasil dikirim ke WhatsApp AR".($arContact ? " {$arContact->name}" : '')." ({$cleanPhone}).",
                    'provider_id' => $providerMessageId,
                ];
            }

            $errorMessage = $data['message'] ?? ('HTTP Error '.$response->status());
            if (! empty($data['errors'])) {
                $errorMessage .= ' ('.json_encode($data['errors']).')';
            }

            return [
                'success' => false,
                'message' => 'Gagal mengirim pesan WhatsApp ke AR: '.$errorMessage,
                'provider_id' => null,
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Exception pengiriman WhatsApp ke AR: '.$e->getMessage(),
                'provider_id' => null,
            ];
        }
    }

    /**
     * Build formatted Indonesian WhatsApp message for Telemarketing program claim offer.
     */
    public function buildProgramClaimTelemarketingMessage(ProgramSubmission $submission, string $confirmUrl): string
    {
        $dealerName = $submission->dealer_name ?: '-';
        $idReal = $submission->id_real ?: '-';
        $programName = $submission->program_name ?: '-';
        $region = $submission->region ?: '-';
        $salesName = $submission->sales_name ?: '-';
        $cekDokumen = $submission->cek_dokumen ?: 'LENGKAP';
        $netPayFormatted = 'Rp '.number_format($submission->net_pay ?? 0, 0, ',', '.');
        $noPoSj = app(ProgramReconciliationService::class)->dataProgramForSubmission($submission)?->no_po_sj ?: '-';

        $lines = [
            '*PEMBERITAHUAN KLAIM BISA DIPOTONG (INFO TELEMARKETING)*',
            '',
            'Halo Tim Telemarketing / Sales, dokumen klaim program berikut telah LENGKAP dan SIAP DITAWARKAN POTONG ke dealer saat order:',
            '',
            "*ID Real:* {$idReal}",
            "*Dealer:* {$dealerName}",
            "*Region:* {$region}",
            "*Program:* {$programName}",
            "*Sales:* {$salesName}",
            "*Nominal Potongan (Net Pay):* {$netPayFormatted}",
            "*No. PO/SJ:* {$noPoSj}",
            "*Status Dokumen:* {$cekDokumen}",
            '*Status Purchase:* BISA DI POTONG',
            '',
            'Silakan hubungi dealer dan tawarkan potongan saldo insentif ini pada invoice order mereka.',
            'Buka tautan di bawah ini untuk mengonfirmasi kesediaan dealer (Iya / Tidak):',
            '',
            '👉 *[ KLIK: KONFIRMASI KEPUTUSAN DEALER ]*',
            $confirmUrl,
            '',
            '_(Tautan ini aktif selama '.self::CONFIRM_LINK_DAYS.' hari)_',
            '_Pesan otomatis dari Sistem SCM_',
        ];

        return implode("\n", $lines);
    }

    /**
     * Build formatted Indonesian WhatsApp message for AR program claim confirmation.
     */
    public function buildProgramClaimMessage(ProgramSubmission $submission, string $confirmUrl, ?string $arName = null): string
    {
        $dealerName = $submission->dealer_name ?: '-';
        $idReal = $submission->id_real ?: '-';
        $programName = $submission->program_name ?: '-';
        $region = $submission->region ?: '-';
        $salesName = $submission->sales_name ?: '-';
        $cekDokumen = $submission->cek_dokumen ?: 'LENGKAP';
        $netPayFormatted = 'Rp '.number_format($submission->net_pay ?? 0, 0, ',', '.');
        $noPoSj = app(ProgramReconciliationService::class)->dataProgramForSubmission($submission)?->no_po_sj ?: '-';

        $lines = [
            '*PEMBERITAHUAN KLAIM TELAH DISETUJUI DEALER (UNTUK TIM AR)*',
            '',
            'Halo '.($arName ?: 'Tim AR').', Telemarketing telah mengonfirmasi bahwa dealer berikut SETUJU untuk dipotongkan pada order pembelian mereka:',
            '',
            "*ID Real:* {$idReal}",
            "*Dealer:* {$dealerName}",
            "*Region:* {$region}",
            "*Program:* {$programName}",
            "*Sales:* {$salesName}",
            "*Nominal Potongan (Net Pay):* {$netPayFormatted}",
            "*No. PO/SJ:* {$noPoSj}",
            "*Status Dokumen:* {$cekDokumen}",
            '*Status Klaim:* DEALER SETUJU DIPOTONG',
            '',
            'Silakan potongkan saldo piutang dealer pada invoice order mereka.',
            'Jika sudah selesai dipotong atau ingin konfirmasi, silakan klik tautan di bawah ini:',
            '',
            '👉 *[ KLIK: KONFIRMASI PEMOTONGAN AR ]*',
            $confirmUrl,
            '',
            '_(Tautan ini aktif selama '.self::CONFIRM_LINK_DAYS.' hari)_',
            '_Pesan otomatis dari Sistem SCM_',
        ];

        return implode("\n", $lines);
    }

    /**
     * Send DataProgram claim notification to Telemarketing with 1-click confirmation link.
     * With a reminder number, the message is that reminder for a row the dealer has not approved yet.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDataProgramClaimNotificationToTelemarketing(DataProgram $dp, ?string $overridePhone = null, ?int $reminderNumber = null): array
    {
        $phone = $overridePhone ?: (config('services.wag.telemarketing_phone') ?: config('services.wag.ar_phone', '081224290502'));
        $cleanPhone = $this->formatPhone($phone);

        if (empty($cleanPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp Telemarketing tidak valid atau belum disetel.',
                'provider_id' => null,
            ];
        }

        $apiUrl = rtrim(config('services.wag.url', 'https://waghub.mekayastudio.com'), '/').'/api/v1/messages';
        $token = config('services.wag.token');

        if (empty($token)) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'provider_id' => null,
            ];
        }

        $baseUrl = $this->resolveBaseUrl();
        if (! empty($baseUrl)) {
            URL::forceRootUrl($baseUrl);
        }

        $confirmUrl = URL::temporarySignedRoute(
            'data-programs.confirm',
            now()->addDays(self::CONFIRM_LINK_DAYS),
            ['company' => Company::findOrFail(app(CompanyContext::class)->id())->slug, 'id' => $dp->id, 'role' => 'telemarketing']
        );

        $messageText = $this->buildDataProgramClaimTelemarketingMessage($dp, $confirmUrl, $reminderNumber);
        $uuid = Str::uuid()->toString();

        $payload = [
            'idempotency_key' => $uuid,
            'recipient' => [
                'type' => 'phone',
                'value' => $cleanPhone,
            ],
            'message' => [
                'type' => 'text',
                'text' => $messageText,
            ],
            'purpose' => 'transactional',
            'mode' => 'async',
            'route_key' => 'default',
            'client_reference' => "DP-CLAIM-TM-{$dp->id}".($reminderNumber ? "-R{$reminderNumber}" : ''),
        ];

        try {
            $client = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'Idempotency-Key' => $uuid,
                ])
                ->timeout(25)
                ->retry(2, 500, throw: false);

            if (! config('services.wag.verify_ssl', false)) {
                $client = $client->withoutVerifying();
            }

            $response = $client->post($apiUrl, $payload);
            $data = $response->json();
            $providerMessageId = $data['data']['provider_message_id'] ?? ($data['data']['id'] ?? null);

            if ($response->successful() && ($response->status() === 200 || $response->status() === 201)) {
                return [
                    'success' => true,
                    'message' => "Notifikasi klaim program {$dp->dealer_name} berhasil dikirim ke WhatsApp Telemarketing ({$cleanPhone}).",
                    'provider_id' => $providerMessageId,
                ];
            }

            $errorMessage = $data['message'] ?? ('HTTP Error '.$response->status());
            if (! empty($data['errors'])) {
                $errorMessage .= ' ('.json_encode($data['errors']).')';
            }

            return [
                'success' => false,
                'message' => 'Gagal mengirim pesan WhatsApp ke Telemarketing: '.$errorMessage,
                'provider_id' => null,
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Exception pengiriman WhatsApp ke Telemarketing: '.$e->getMessage(),
                'provider_id' => null,
            ];
        }
    }

    /**
     * Send DataProgram claim notification to AR with 1-click confirmation link.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDataProgramClaimNotificationToAr(DataProgram $dp, ?string $overridePhone = null): array
    {
        // AR tujuan: AR region/area baris di Master AR; bila tidak ada AR aktif yang menangani, pakai nomor AR default
        $arContact = $overridePhone ? null : ArContact::forRecord($dp->areaEnum(), $dp->brand, $dp->region, $dp->big_region);
        $phone = $overridePhone ?: ($arContact?->whatsapp ?: config('services.wag.ar_phone', '081224290502'));
        $cleanPhone = $this->formatPhone($phone);

        if (empty($cleanPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp AR tidak valid atau belum disetel.',
                'provider_id' => null,
            ];
        }

        $apiUrl = rtrim(config('services.wag.url', 'https://waghub.mekayastudio.com'), '/').'/api/v1/messages';
        $token = config('services.wag.token');

        if (empty($token)) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'provider_id' => null,
            ];
        }

        $baseUrl = $this->resolveBaseUrl();
        if (! empty($baseUrl)) {
            URL::forceRootUrl($baseUrl);
        }

        $confirmUrl = URL::temporarySignedRoute(
            'data-programs.confirm',
            now()->addDays(self::CONFIRM_LINK_DAYS),
            ['company' => Company::findOrFail(app(CompanyContext::class)->id())->slug, 'id' => $dp->id, 'role' => 'ar']
        );

        $messageText = $this->buildDataProgramClaimArMessage($dp, $confirmUrl, $arContact?->name);
        $uuid = Str::uuid()->toString();

        $payload = [
            'idempotency_key' => $uuid,
            'recipient' => [
                'type' => 'phone',
                'value' => $cleanPhone,
            ],
            'message' => [
                'type' => 'text',
                'text' => $messageText,
            ],
            'purpose' => 'transactional',
            'mode' => 'async',
            'route_key' => 'default',
            'client_reference' => "DP-CLAIM-AR-{$dp->id}",
        ];

        try {
            $client = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'Idempotency-Key' => $uuid,
                ])
                ->timeout(25)
                ->retry(2, 500, throw: false);

            if (! config('services.wag.verify_ssl', false)) {
                $client = $client->withoutVerifying();
            }

            $response = $client->post($apiUrl, $payload);
            $data = $response->json();
            $providerMessageId = $data['data']['provider_message_id'] ?? ($data['data']['id'] ?? null);

            if ($response->successful() && ($response->status() === 200 || $response->status() === 201)) {
                return [
                    'success' => true,
                    'message' => "Notifikasi klaim program {$dp->dealer_name} berhasil dikirim ke WhatsApp AR".($arContact ? " {$arContact->name}" : '')." ({$cleanPhone}).",
                    'provider_id' => $providerMessageId,
                ];
            }

            $errorMessage = $data['message'] ?? ('HTTP Error '.$response->status());
            if (! empty($data['errors'])) {
                $errorMessage .= ' ('.json_encode($data['errors']).')';
            }

            return [
                'success' => false,
                'message' => 'Gagal mengirim pesan WhatsApp ke AR: '.$errorMessage,
                'provider_id' => null,
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Exception pengiriman WhatsApp ke AR: '.$e->getMessage(),
                'provider_id' => null,
            ];
        }
    }

    /**
     * Ask the tax team (Master Tim Pajak & SCM) to check the PPh of a claim AR has cut, with a link to fill in
     * Cek Pajak, Selisih and Note PPh.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDataProgramTaxCheckNotification(DataProgram $dp, ?string $overridePhone = null): array
    {
        $baseUrl = $this->resolveBaseUrl();
        if (! empty($baseUrl)) {
            URL::forceRootUrl($baseUrl);
        }

        $confirmUrl = URL::temporarySignedRoute(
            'data-programs.confirm',
            now()->addDays(self::CONFIRM_LINK_DAYS),
            ['company' => Company::findOrFail(app(CompanyContext::class)->id())->slug, 'id' => $dp->id, 'role' => 'pajak']
        );

        return $this->sendToTeam($dp, TeamContact::TAX, 'Tim Pajak', $overridePhone, "DP-TAX-CHECK-{$dp->id}",
            fn (?string $name) => $this->buildDataProgramTaxCheckMessage($dp, $confirmUrl, $name),
            "Permintaan cek pajak {$dp->dealer_name}");
    }

    /**
     * Ask the SCM team (Master Tim Pajak & SCM) to transfer a claim the dealer takes by bank transfer instead of a cut,
     * with the dealer's account and a link to confirm the transfer.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDataProgramTransferRequestToScm(DataProgram $dp, ?string $overridePhone = null): array
    {
        $baseUrl = $this->resolveBaseUrl();
        if (! empty($baseUrl)) {
            URL::forceRootUrl($baseUrl);
        }

        $confirmUrl = URL::temporarySignedRoute(
            'data-programs.confirm',
            now()->addDays(self::CONFIRM_LINK_DAYS),
            ['company' => Company::findOrFail(app(CompanyContext::class)->id())->slug, 'id' => $dp->id, 'role' => 'scm']
        );

        return $this->sendToTeam($dp, TeamContact::SCM, 'Tim SCM', $overridePhone, "DP-SCM-TRANSFER-{$dp->id}",
            fn (?string $name) => $this->buildDataProgramTransferRequestMessage($dp, $confirmUrl, $name),
            "Permintaan transfer {$dp->dealer_name}");
    }

    /**
     * Inform the SCM team (Master Tim Pajak, SCM & AP) that AR has cut a claim (informational branch after AR cut).
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDataProgramCutInfoToScm(DataProgram $dp, ?string $overridePhone = null): array
    {
        return $this->sendToTeam($dp, TeamContact::SCM, 'Tim SCM', $overridePhone, "DP-SCM-CUT-INFO-{$dp->id}",
            fn (?string $name) => $this->buildDataProgramCutInfoScmMessage($dp, $name),
            "Info klaim sudah dipotong {$dp->dealer_name}");
    }

    /**
     * Inform the SCM Manager (Master Tim Pajak, SCM & AP) that AR has cut an MSI claim.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDataProgramCutInfoToManagerScm(DataProgram $dp, ?string $overridePhone = null): array
    {
        $actionWord = $dp->isTransfer() ? 'ditransfer' : 'dipotong';

        return $this->sendToTeam($dp, TeamContact::SCM_MANAGER, 'Manager SCM', $overridePhone, "DP-SCM-MGR-CUT-{$dp->id}",
            fn (?string $name) => $this->buildDataProgramCutInfoScmMessage($dp, $name ?: 'Manager SCM'),
            "Info klaim sudah {$actionWord} {$dp->dealer_name}");
    }

    /**
     * Inform the Telemarketing contact (Data Program / Master Dealer / Master Telemarketing) that AR has cut an MSI claim.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDataProgramCutInfoToTelemarketing(DataProgram $dp, ?string $overridePhone = null): array
    {
        $resolved = $dp->resolvedTelemarketingContact();
        $cleanPhone = $this->formatPhone($overridePhone ?: $resolved['phone']);

        if (empty($cleanPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp Telemarketing untuk dealer/region ini belum diisi di Data Program, Master Dealer, atau Master Telemarketing.',
                'provider_id' => null,
            ];
        }

        if (empty(config('services.wag.token'))) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'provider_id' => null,
            ];
        }

        $result = $this->sendTeamText(
            $cleanPhone,
            $this->buildDataProgramCutInfoTelemarketingMessage($dp, $resolved['name']),
            "DP-TM-CUT-INFO-{$dp->id}"
        );

        $who = trim(($resolved['name'] ?? '')." ({$cleanPhone})");
        $actionWord = $dp->isTransfer() ? 'ditransfer' : 'dipotong';

        if ($result['success']) {
            return [
                'success' => true,
                'message' => "Info klaim sudah {$actionWord} {$dp->dealer_name} berhasil dikirim ke WhatsApp Telemarketing {$who}.",
                'provider_id' => $result['provider_id'],
            ];
        }

        return [
            'success' => false,
            'message' => "Gagal mengirim info potong ke WhatsApp Telemarketing {$who}: {$result['error']}",
            'provider_id' => null,
        ];
    }

    /**
     * Inform the Telemarketing contact that Tim Pajak rejected a PT MSI claim and requested resubmission.
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDataProgramTaxRejectedNotification(DataProgram $dp, string $reason, ?string $overridePhone = null): array
    {
        $resolved = $dp->resolvedTelemarketingContact();
        $cleanPhone = $this->formatPhone($overridePhone ?: $resolved['phone']);

        if (empty($cleanPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp Telemarketing untuk dealer/region ini belum diisi di Data Program, Master Dealer, atau Master Telemarketing.',
                'provider_id' => null,
            ];
        }

        if (empty(config('services.wag.token'))) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'provider_id' => null,
            ];
        }

        $result = $this->sendTeamText(
            $cleanPhone,
            $this->buildDataProgramTaxRejectedMessage($dp, $reason, $resolved['name']),
            "DP-TM-TAX-REJECT-{$dp->id}"
        );

        $who = trim(($resolved['name'] ?? '')." ({$cleanPhone})");

        if ($result['success']) {
            return [
                'success' => true,
                'message' => "Info penolakan Tim Pajak untuk {$dp->dealer_name} berhasil dikirim ke WhatsApp Telemarketing {$who}.",
                'provider_id' => $result['provider_id'],
            ];
        }

        return [
            'success' => false,
            'message' => "Gagal mengirim info penolakan Tim Pajak ke WhatsApp Telemarketing {$who}: {$result['error']}",
            'provider_id' => null,
        ];
    }

    /**
     * Build the WhatsApp message informing Telemarketing that Tim Pajak rejected a PT MSI claim and asked to resubmit.
     */
    public function buildDataProgramTaxRejectedMessage(DataProgram $dp, string $reason, ?string $telemarketingName = null): string
    {
        $rupiah = fn ($amount) => 'Rp '.number_format((float) ($amount ?? 0), 0, ',', '.');
        $pph = $this->formatDataProgramPph($dp);

        return implode("\n", [
            '*KLAIM DITOLAK TIM PAJAK — AJUKAN ULANG*',
            '',
            'Halo '.($telemarketingName ?: 'Tim Telemarketing').', klaim program berikut *DITOLAK oleh Tim Pajak* dan perlu *diajukan ulang*:',
            '',
            '*Kode BT / ID Real:* '.($dp->kode_bt ?: '-'),
            '*Dealer:* '.($dp->dealer_name ?: '-'),
            '*Region:* '.($dp->region ?: ($dp->big_region ?: '-')),
            '*Program:* '.($dp->program_name ?: ($dp->program ?: '-')),
            '*Net Pay:* '.$rupiah($dp->net_pay),
            '*'.$pph['label'].':* '.$pph['formatted'],
            '*No. PO/SJ:* '.($dp->no_po_sj ?: '-'),
            '',
            '*Alasan Penolakan:* '.(trim($reason) !== '' ? trim($reason) : '-'),
            '',
            'Mohon perbaiki dokumen / data terkait lalu *ajukan ulang* agar kembali masuk tahap *DICEK PAJAK*.',
            '_Pesan otomatis dari Sistem SCM_',
        ]);
    }

    /**
     * Send the result of the tax check of a cut/transferred claim (Cek Pajak, Selisih, Note PPh) to the AP team
     * (Master Tim Pajak, SCM & AP).
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDataProgramApNotification(DataProgram $dp, ?string $overridePhone = null): array
    {
        return $this->sendToTeam($dp, TeamContact::AP, 'Tim AP', $overridePhone, "DP-AP-RESULT-{$dp->id}",
            fn (?string $name) => $this->buildDataProgramApMessage($dp, $name),
            "Hasil cek pajak {$dp->dealer_name}");
    }

    /**
     * Send the result of the tax check of a cut claim (Cek Pajak, Selisih, Note PPh) to the SCM team
     * (legacy helper kept for backward compatibility).
     *
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    public function sendDataProgramScmNotification(DataProgram $dp, ?string $overridePhone = null): array
    {
        return $this->sendToTeam($dp, TeamContact::SCM, 'Tim SCM', $overridePhone, "DP-SCM-RESULT-{$dp->id}",
            fn (?string $name) => $this->buildDataProgramScmMessage($dp, $name),
            "Hasil cek pajak {$dp->dealer_name}");
    }

    /**
     * Send a Data Program message to every active member of the tax, SCM, or AP team in Master Tim Pajak, SCM & AP (or
     * only to the given number). It succeeds when at least one member got it.
     *
     * @param  \Closure(?string): string  $buildMessage  the message for a member's name
     * @return array{success: bool, message: string, provider_id: ?string}
     */
    protected function sendToTeam(DataProgram $dp, string $team, string $teamLabel, ?string $overridePhone, string $clientReference, \Closure $buildMessage, string $subject): array
    {
        $recipients = ($overridePhone ? collect([['name' => null, 'whatsapp' => $overridePhone]]) : TeamContact::activeOf($team, $dp->brand)->map->only(['name', 'whatsapp']))
            ->map(fn (array $recipient) => [...$recipient, 'phone' => $this->formatPhone($recipient['whatsapp'])])
            ->filter(fn (array $recipient) => ! empty($recipient['phone']))
            ->unique('phone')
            ->values();

        if ($recipients->isEmpty()) {
            return [
                'success' => false,
                'message' => "Nomor WhatsApp {$teamLabel} belum diisi di Master Tim Pajak, SCM & AP.",
                'provider_id' => null,
            ];
        }

        if (empty(config('services.wag.token'))) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'provider_id' => null,
            ];
        }

        $sent = [];
        $failed = [];
        $providerId = null;

        foreach ($recipients as $index => $recipient) {
            $reference = $recipients->count() > 1 ? "{$clientReference}-".($index + 1) : $clientReference;
            $result = $this->sendTeamText($recipient['phone'], $buildMessage($recipient['name']), $reference);
            $who = trim(($recipient['name'] ?? '')." ({$recipient['phone']})");

            if ($result['success']) {
                $sent[] = $who;
                $providerId ??= $result['provider_id'];
            } else {
                $failed[] = "{$who}: {$result['error']}";
            }
        }

        if ($sent === []) {
            return [
                'success' => false,
                'message' => "Gagal mengirim pesan WhatsApp ke {$teamLabel}: ".implode('; ', $failed),
                'provider_id' => null,
            ];
        }

        return [
            'success' => true,
            'message' => "{$subject} berhasil dikirim ke WhatsApp {$teamLabel} ".implode(', ', $sent).'.'.($failed ? ' Gagal ke '.implode('; ', $failed).'.' : ''),
            'provider_id' => $providerId,
        ];
    }

    /**
     * Send one text WhatsApp to a team member through the gateway.
     *
     * @return array{success: bool, error: ?string, provider_id: ?string}
     */
    private function sendTeamText(string $phone, string $text, string $clientReference): array
    {
        $uuid = Str::uuid()->toString();

        $payload = [
            'idempotency_key' => $uuid,
            'recipient' => [
                'type' => 'phone',
                'value' => $phone,
            ],
            'message' => [
                'type' => 'text',
                'text' => $text,
            ],
            'purpose' => 'transactional',
            'mode' => 'async',
            'route_key' => 'default',
            'client_reference' => $clientReference,
        ];

        try {
            $client = Http::withToken(config('services.wag.token'))
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'Idempotency-Key' => $uuid,
                ])
                ->timeout(25)
                ->retry(2, 500, throw: false);

            if (! config('services.wag.verify_ssl', false)) {
                $client = $client->withoutVerifying();
            }

            $response = $client->post(rtrim(config('services.wag.url', 'https://waghub.mekayastudio.com'), '/').'/api/v1/messages', $payload);
            $data = $response->json();

            if ($response->successful() && ($response->status() === 200 || $response->status() === 201)) {
                $gateway = $this->extractGatewayMeta($data);

                return [
                    'success' => true,
                    'error' => null,
                    'provider_id' => $gateway['provider_id'],
                    'message_id' => $gateway['message_id'],
                    'provider_status' => $gateway['provider_status'],
                ];
            }

            $errorMessage = $data['message'] ?? ('HTTP Error '.$response->status());
            if (! empty($data['errors'])) {
                $errorMessage .= ' ('.json_encode($data['errors']).')';
            }

            return ['success' => false, 'error' => $errorMessage, 'provider_id' => null, 'message_id' => null, 'provider_status' => 'failed'];
        } catch (Exception $e) {
            return ['success' => false, 'error' => 'Exception: '.$e->getMessage(), 'provider_id' => null, 'message_id' => null, 'provider_status' => 'failed'];
        }
    }

    /**
     * Format PPh label and Rupiah amount, showing the active MSI rate (PPH 23 2%, PPH 23 15%, PPH 21 2,5%) when known.
     *
     * @return array{label: string, formatted: string, rate: ?string}
     */
    private function formatDataProgramPph(DataProgram $dp): array
    {
        $rupiah = static fn (float $amount): string => 'Rp '.number_format($amount, 0, ',', '.');

        if ($dp->usesMsiFlow()) {
            $display = $dp->msiPphDisplay();

            return [
                'label' => $display['label'],
                'formatted' => $rupiah($display['amount']),
                'rate' => $display['rate'],
            ];
        }

        return [
            'label' => 'PPh',
            'formatted' => $rupiah((float) ($dp->nilai_pph ?? 0)),
            'rate' => null,
        ];
    }

    /**
     * Build the WhatsApp asking the tax team to check PPN & PPh (before AR/SCM in MSI, or before telemarketing / post-cut in CV TOP).
     */
    public function buildDataProgramTaxCheckMessage(DataProgram $dp, string $confirmUrl, ?string $taxTeamName = null): string
    {
        $rupiah = fn ($amount) => 'Rp '.number_format((float) ($amount ?? 0), 0, ',', '.');
        $npwp = trim(($dp->npwp ?: '').' '.($dp->nama_npwp ? "({$dp->nama_npwp})" : ''));
        $pph = $this->formatDataProgramPph($dp);
        $transfer = $dp->isTransfer();
        $isMsi = $dp->usesMsiFlow();
        $settled = in_array(strtoupper(trim((string) $dp->status_potong_purchase)), ['SUDAH POTONG', DataProgram::DONE_TRANSFER], true)
            || in_array(strtoupper(trim((string) $dp->status_potong_ar)), ['DONE', 'SUDAH POTONG', DataProgram::DONE_TRANSFER], true);
        $cutRef = $isMsi ? ($dp->msi_no_referensi_cn ?: $dp->no_pembayaran) : $dp->no_pembayaran;

        $header = match (true) {
            ! $settled && $isMsi => '*CEK PAJAK KLAIM PROGRAM (PPN & PPh)*',
            ! $settled => '*CEK PAJAK KLAIM BISA DIPOTONG (DATA PROGRAM)*',
            $transfer => '*CEK PAJAK KLAIM SUDAH DITRANSFER (DATA PROGRAM)*',
            default => '*CEK PAJAK KLAIM SUDAH DIPOTONG (DATA PROGRAM)*',
        };

        $intro = match (true) {
            ! $settled && $isMsi => 'Halo '.($taxTeamName ?: 'Tim Pajak').', klaim program berikut sudah *BISA DI POTONG* (Metode: '.($transfer ? 'Transfer Tim SCM' : 'Potong Tagihan AR').'). Mohon cek *PPN dan PPh*-nya terlebih dahulu lewat tautan di bawah sebelum diteruskan ke Tim '.($transfer ? 'SCM' : 'AR').':',
            ! $settled => 'Halo '.($taxTeamName ?: 'Tim Pajak').', klaim program berikut sudah *BISA DI POTONG*. Mohon cek PPh-nya terlebih dahulu lewat tautan di bawah sebelum dikirim ke Telemarketing / dealer:',
            default => 'Halo '.($taxTeamName ?: 'Tim Pajak').', klaim program berikut sudah '.($transfer ? 'DITRANSFER oleh Tim SCM' : 'DIPOTONG oleh AR').'. Mohon cek PPh-nya, lalu isi Cek Pajak, Selisih, dan Note PPh lewat tautan di bawah:',
        };

        $lines = [
            $header,
            '',
            $intro,
            '',
            '*Kode BT / ID Real:* '.($dp->kode_bt ?: '-'),
            '*Dealer:* '.($dp->dealer_name ?: '-'),
            '*Region:* '.($dp->region ?: ($dp->big_region ?: '-')),
            '*Program:* '.($dp->program_name ?: ($dp->program ?: '-')),
            '*Wajib Pajak / Tarif PPh:* '.($dp->wajib_pajak ?: '-').' / '.($pph['rate'] ?: ($dp->trf_pph ?: '-')),
            '*NPWP:* '.($npwp ?: '-'),
            ...(! $isMsi || filled($dp->no_faktur_pajak) ? ['*No. Faktur Pajak:* '.($dp->no_faktur_pajak ?: '-')] : []),
            '*DPP:* '.$rupiah($dp->dpp),
            ...((float) $dp->dpp_lain > 0 ? ['*DPP Lainnya:* '.$rupiah($dp->dpp_lain)] : []),
            '*PPN:* '.$rupiah($dp->ppn),
            '*'.$pph['label'].':* '.$pph['formatted'],
            '*Net Pay:* '.$rupiah($dp->net_pay),
            '*No. PO/SJ:* '.($dp->no_po_sj ?: '-'),
        ];

        if ($settled) {
            $lines[] = ($transfer ? '*Tgl Transfer / No. Referensi:* ' : ($isMsi ? '*Tgl Potong / No. Referensi CN:* ' : '*Tgl Potong / No. Pembayaran:* '))
                .($dp->tgl_potong_tf ?: '-').' / '.(($transfer ? $dp->no_pembayaran : $cutRef) ?: '-');
        }

        $lines = array_merge($lines, [
            '',
            '👉 *[ KLIK: ISI CEK PAJAK ]*',
            $confirmUrl,
            '',
            '_(Tautan ini aktif selama '.self::CONFIRM_LINK_DAYS.' hari)_',
            '_Pesan otomatis dari Sistem SCM_',
        ]);

        return implode("\n", $lines);
    }

    /**
     * Build the informational WhatsApp telling the SCM team that AR has cut a claim.
     */
    public function buildDataProgramCutInfoScmMessage(DataProgram $dp, ?string $scmTeamName = null): string
    {
        $rupiah = fn ($amount) => 'Rp '.number_format((float) ($amount ?? 0), 0, ',', '.');
        $pph = $this->formatDataProgramPph($dp);
        $transfer = $dp->isTransfer();
        $isMsi = $dp->usesMsiFlow();
        $refNumber = ($isMsi && ! $transfer) ? ($dp->msi_no_referensi_cn ?: $dp->no_pembayaran) : $dp->no_pembayaran;
        $alreadyTaxChecked = $dp->tax_checked_at !== null || ! in_array(trim((string) $dp->cek_pajak_tarif), ['', '-'], true);
        $refLabel = $transfer
            ? '*Tgl Transfer / No. Referensi:* '
            : ($isMsi ? '*Tgl Potong / No. Referensi CN:* ' : '*Tgl Potong / No. Pembayaran:* ');

        $lines = [
            $transfer ? '*INFO KLAIM SUDAH DITRANSFER SCM (DATA PROGRAM)*' : '*INFO KLAIM SUDAH DIPOTONG AR (DATA PROGRAM)*',
            '',
            $transfer
                ? 'Halo '.($scmTeamName ?: 'Tim SCM').', sebagai informasi, klaim program berikut sudah *DITRANSFER oleh Tim SCM*:'
                : (($isMsi || $alreadyTaxChecked)
                    ? 'Halo '.($scmTeamName ?: 'Tim SCM').', sebagai informasi, klaim program berikut sudah *DIPOTONG oleh AR*:'
                    : 'Halo '.($scmTeamName ?: 'Tim SCM').', sebagai informasi, klaim program berikut sudah *DIPOTONG oleh AR* dan saat ini diteruskan ke Tim Pajak untuk cek PPh:'),
            '',
            '*Kode BT / ID Real:* '.($dp->kode_bt ?: '-'),
            '*Dealer:* '.($dp->dealer_name ?: '-'),
            '*Region:* '.($dp->region ?: ($dp->big_region ?: '-')),
            '*Program:* '.($dp->program_name ?: ($dp->program ?: '-')),
            '*DPP:* '.$rupiah($dp->dpp),
            '*PPN:* '.$rupiah($dp->ppn),
            '*'.$pph['label'].':* '.$pph['formatted'],
            '*Net Pay:* '.$rupiah($dp->net_pay),
            '*No. PO/SJ:* '.($dp->no_po_sj ?: '-'),
            $refLabel.($dp->tgl_potong_tf ?: '-').' / '.($refNumber ?: '-'),
            '',
            '_Pesan otomatis dari Sistem SCM_',
        ];

        return implode("\n", $lines);
    }

    /**
     * Build the informational WhatsApp telling Telemarketing that AR has cut (or SCM has transferred) an MSI claim.
     */
    public function buildDataProgramCutInfoTelemarketingMessage(DataProgram $dp, ?string $telemarketingName = null): string
    {
        $rupiah = fn ($amount) => 'Rp '.number_format((float) ($amount ?? 0), 0, ',', '.');
        $pph = $this->formatDataProgramPph($dp);
        $transfer = $dp->isTransfer();
        $isMsiCut = $dp->usesMsiFlow() && ! $transfer;
        $refNumber = $isMsiCut ? ($dp->msi_no_referensi_cn ?: $dp->no_pembayaran) : $dp->no_pembayaran;
        $refLabel = $transfer
            ? '*Tgl Transfer / No. Referensi:* '
            : ($isMsiCut ? '*Tgl Potong / No. Referensi CN:* ' : '*Tgl Potong / No. Pembayaran:* ');

        $lines = [
            $transfer ? '*INFO KLAIM SUDAH DITRANSFER SCM (DATA PROGRAM)*' : '*INFO KLAIM SUDAH DIPOTONG AR (DATA PROGRAM)*',
            '',
            'Halo '.($telemarketingName ?: 'Telemarketing').', sebagai informasi, klaim program berikut sudah '.($transfer ? '*DITRANSFER oleh Tim SCM*' : '*DIPOTONG oleh Tim AR*').':',
            '',
            '*Kode BT / ID Real:* '.($dp->kode_bt ?: '-'),
            '*Dealer:* '.($dp->dealer_name ?: '-'),
            '*Region:* '.($dp->region ?: ($dp->big_region ?: '-')),
            '*Program:* '.($dp->program_name ?: ($dp->program ?: '-')),
            '*DPP:* '.$rupiah($dp->dpp),
            '*PPN:* '.$rupiah($dp->ppn),
            '*'.$pph['label'].':* '.$pph['formatted'],
            '*Net Pay:* '.$rupiah($dp->net_pay),
            '*No. PO/SJ:* '.($dp->no_po_sj ?: '-'),
            $refLabel.($dp->tgl_potong_tf ?: '-').' / '.($refNumber ?: '-'),
            '',
            '_Pesan otomatis dari Sistem SCM_',
        ];

        return implode("\n", $lines);
    }

    /**
     * Build the WhatsApp telling the AP team the result of the tax check of a cut or transferred claim.
     */
    public function buildDataProgramApMessage(DataProgram $dp, ?string $apTeamName = null): string
    {
        $rupiah = fn ($amount) => 'Rp '.number_format((float) ($amount ?? 0), 0, ',', '.');
        $pph = $this->formatDataProgramPph($dp);
        $transfer = $dp->isTransfer();
        $isMsiFlow = $dp->usesMsiFlow();
        $isMsiCut = $isMsiFlow && ! $transfer;
        $refNumber = $isMsiCut ? ($dp->msi_no_referensi_cn ?: $dp->no_pembayaran) : $dp->no_pembayaran;

        $lines = [
            '*HASIL CEK PAJAK KLAIM (DATA PROGRAM)*',
            '',
            'Halo '.($apTeamName ?: 'Tim AP').', Tim Pajak sudah mengecek PPh klaim yang sudah '.($transfer ? 'ditransfer' : 'dipotong AR').' berikut:',
            '',
            '*Kode BT / ID Real:* '.($dp->kode_bt ?: '-'),
            '*Dealer:* '.($dp->dealer_name ?: '-'),
            '*Region:* '.($dp->region ?: ($dp->big_region ?: '-')),
            '*Program:* '.($dp->program_name ?: ($dp->program ?: '-')),
            '*Net Pay:* '.$rupiah($dp->net_pay),
            '*No. PO/SJ:* '.($dp->no_po_sj ?: '-'),
            ($transfer ? '*Tgl Transfer / No. Referensi:* ' : ($isMsiCut ? '*Tgl Potong / No. Referensi CN:* ' : '*Tgl Potong / No. Pembayaran:* ')).($dp->tgl_potong_tf ?: '-').' / '.($refNumber ?: '-'),
            '*'.$pph['label'].':* '.$pph['formatted'],
            '',
            ...($isMsiFlow && filled($dp->ket_faktur_pajak) ? ['*Cek PPN:* '.$dp->ket_faktur_pajak] : []),
            '*Cek Pajak:* '.($dp->cek_pajak_tarif ?: '-'),
            '*Selisih:* '.$rupiah($dp->selisih),
            '*Note PPh:* '.($dp->note_pph ?: '-'),
            ...(! $isMsiFlow && filled($dp->cek_ppn) ? ['*Cek PPN:* '.$dp->cek_ppn] : []),
            ...(! $isMsiFlow && $dp->selisih_ppn !== null ? ['*Selisih PPN:* '.$rupiah($dp->selisih_ppn)] : []),
            ...(! $isMsiFlow && filled($dp->note_ppn) ? ['*Note PPN:* '.$dp->note_ppn] : []),
            '*Dicek:* '.($dp->tax_checked_at?->format('d/m/Y H:i') ?? now()->format('d/m/Y H:i')).' WIB',
            '',
            '_Pesan otomatis dari Sistem SCM_',
        ];

        return implode("\n", $lines);
    }

    /**
     * Build the WhatsApp telling the SCM team the result of the tax check of a cut claim.
     */
    public function buildDataProgramScmMessage(DataProgram $dp, ?string $scmTeamName = null): string
    {
        $rupiah = fn ($amount) => 'Rp '.number_format((float) ($amount ?? 0), 0, ',', '.');
        $pph = $this->formatDataProgramPph($dp);
        $transfer = $dp->isTransfer();
        $isMsiFlow = $dp->usesMsiFlow();
        $isMsiCut = $isMsiFlow && ! $transfer;
        $isPreCutMsi = $isMsiCut
            && ! in_array(strtoupper(trim((string) $dp->status_potong_purchase)), ['SUDAH POTONG', DataProgram::DONE_TRANSFER], true);
        $refNumber = $isMsiCut ? ($dp->msi_no_referensi_cn ?: $dp->no_pembayaran) : $dp->no_pembayaran;

        $lines = [
            '*HASIL CEK PAJAK KLAIM (DATA PROGRAM)*',
            '',
            $isPreCutMsi
                ? 'Halo '.($scmTeamName ?: 'Tim SCM').', Tim Pajak sudah mengecek PPN & PPh klaim berikut dan saat ini diteruskan ke Tim AR untuk proses pemotongan:'
                : 'Halo '.($scmTeamName ?: 'Tim SCM').', Tim Pajak sudah mengecek PPh klaim yang sudah '.($transfer ? 'ditransfer' : 'dipotong AR').' berikut:',
            '',
            '*Kode BT / ID Real:* '.($dp->kode_bt ?: '-'),
            '*Dealer:* '.($dp->dealer_name ?: '-'),
            '*Region:* '.($dp->region ?: ($dp->big_region ?: '-')),
            '*Program:* '.($dp->program_name ?: ($dp->program ?: '-')),
            '*Net Pay:* '.$rupiah($dp->net_pay),
            '*No. PO/SJ:* '.($dp->no_po_sj ?: '-'),
            ...($isPreCutMsi
                ? ($dp->no_faktur_pajak ? ['*No. Faktur Pajak:* '.$dp->no_faktur_pajak] : [])
                : [($transfer ? '*Tgl Transfer / No. Referensi:* ' : ($isMsiCut ? '*Tgl Potong / No. Referensi CN:* ' : '*Tgl Potong / No. Pembayaran:* ')).($dp->tgl_potong_tf ?: '-').' / '.($refNumber ?: '-')]),
            '*'.$pph['label'].':* '.$pph['formatted'],
            '',
            ...($isMsiFlow && filled($dp->ket_faktur_pajak) ? ['*Cek PPN:* '.$dp->ket_faktur_pajak] : []),
            '*Cek Pajak:* '.($dp->cek_pajak_tarif ?: '-'),
            '*Selisih:* '.$rupiah($dp->selisih),
            '*Note PPh:* '.($dp->note_pph ?: '-'),
            ...(! $isMsiFlow && filled($dp->cek_ppn) ? ['*Cek PPN:* '.$dp->cek_ppn] : []),
            ...(! $isMsiFlow && $dp->selisih_ppn !== null ? ['*Selisih PPN:* '.$rupiah($dp->selisih_ppn)] : []),
            ...(! $isMsiFlow && filled($dp->note_ppn) ? ['*Note PPN:* '.$dp->note_ppn] : []),
            '*Dicek:* '.($dp->tax_checked_at?->format('d/m/Y H:i') ?? now()->format('d/m/Y H:i')).' WIB',
            '',
            '_Pesan otomatis dari Sistem SCM_',
        ];

        return implode("\n", $lines);
    }

    /**
     * Build the WhatsApp asking the SCM team to transfer a claim to the dealer's bank account, then confirm it.
     */
    public function buildDataProgramTransferRequestMessage(DataProgram $dp, string $confirmUrl, ?string $scmTeamName = null): string
    {
        $rupiah = fn ($amount) => 'Rp '.number_format((float) ($amount ?? 0), 0, ',', '.');

        $lines = [
            '*PERMINTAAN TRANSFER KLAIM (DATA PROGRAM)*',
            '',
            'Halo '.($scmTeamName ?: 'Tim SCM').', dealer setuju saldo insentif klaim berikut DITRANSFER (tidak dipotong dari order). Mohon transfer ke rekening dealer, lalu konfirmasi lewat tautan di bawah:',
            '',
            '*Kode BT / ID Real:* '.($dp->kode_bt ?: '-'),
            '*Dealer:* '.($dp->dealer_name ?: '-'),
            '*Region:* '.($dp->region ?: ($dp->big_region ?: '-')),
            '*Program:* '.($dp->program_name ?: ($dp->program ?: '-')),
            '*Sales:* '.($dp->sales_person ?: '-'),
            '*Nominal Transfer (Net Pay):* '.$rupiah($dp->net_pay),
            '*No. PO/SJ:* '.($dp->no_po_sj ?: '-'),
            '*Bank:* '.($dp->bank ?: '-'),
            '*No. Rekening:* '.($dp->norek ?: '-'),
            '*Atas Nama:* '.($dp->namrek ?: '-'),
            '',
            '👉 *[ KLIK: KONFIRMASI SUDAH DITRANSFER ]*',
            $confirmUrl,
            '',
            '_(Tautan ini aktif selama '.self::CONFIRM_LINK_DAYS.' hari)_',
            '_Pesan otomatis dari Sistem SCM_',
        ];

        return implode("\n", $lines);
    }

    /**
     * Build formatted Indonesian WhatsApp message for Telemarketing DataProgram claim offer
     * (or, with a reminder number, the reminder while the dealer has not approved it).
     */
    public function buildDataProgramClaimTelemarketingMessage(DataProgram $dp, string $confirmUrl, ?int $reminderNumber = null): string
    {
        $dealerName = $dp->dealer_name ?: '-';
        $kodeBt = $dp->kode_bt ?: '-';
        $programName = $dp->program_name ?: ($dp->program ?: '-');
        $region = $dp->region ?: ($dp->big_region ?: '-');
        $salesName = $dp->sales_person ?: '-';
        $cekDokumen = $dp->cek_dokumen ?: 'LENGKAP';
        $netPayFormatted = 'Rp '.number_format((float) ($dp->net_pay ?? 0), 0, ',', '.');

        $cekDokumenUpper = strtoupper(trim((string) $dp->cek_dokumen));
        $isNotUploaded = $dp->status_potong_purchase !== 'BISA DI POTONG'
            || in_array($cekDokumenUpper, ['BELUM MATCH TEST', 'TIDAK LENGKAP'], true);

        if ($isNotUploaded) {
            $uploadUrl = Brand::documentUploadUrl($dp->brand, $dp->areaEnum(), $dp->company_id);
            $title = $reminderNumber === null
                ? '*PENGINGAT: DOKUMEN BELUM DI-UPLOAD KE FORM PROGRAM*'
                : "*PENGINGAT KE-{$reminderNumber}: DOKUMEN BELUM DI-UPLOAD KE FORM PROGRAM*";
            $intro = 'Halo Tim Telemarketing / Sales, dokumen klaim program berikut *BELUM DI-UPLOAD* ke Google Form / Form Program:';

            return implode("\n", [
                $title,
                '',
                $intro,
                '',
                "*Kode BT / ID Real:* {$kodeBt}",
                "*Dealer:* {$dealerName}",
                "*Region:* {$region}",
                "*Program:* {$programName}",
                "*Sales:* {$salesName}",
                "*Nominal Klaim (Net Pay):* {$netPayFormatted}",
                '*No. PO/SJ:* '.($dp->no_po_sj ?: '-'),
                '*Status Dokumen:* '.($dp->cek_dokumen ?: 'BELUM DI-UPLOAD'),
                '',
                'Mohon segera pastikan dokumen fisik telah ditandatangani & dicap basah oleh dealer, lalu unggah dokumen melalui tautan formulir berikut:',
                '',
                '👉 *[ LINK FORM UPLOAD DOKUMEN ]*',
                $uploadUrl,
                '',
                '_Ocean Space - Pesan otomatis sistem SCM_',
            ]);
        }

        $intro = match (true) {
            $reminderNumber === null => 'Halo Tim Telemarketing / Sales, dokumen klaim program berikut telah LENGKAP dan SIAP DITAWARKAN POTONG ke dealer saat order:',
            $dp->status_potong_ar === 'PENDING DEALER' => 'Halo Tim Telemarketing / Sales, klaim program berikut sebelumnya DITUNDA dealer dan sampai sekarang belum disetujui. Mohon tawarkan kembali potongannya:',
            default => 'Halo Tim Telemarketing / Sales, klaim program berikut sudah BISA DIPOTONG tetapi belum ada konfirmasi dari dealer:',
        };

        $lines = [
            $reminderNumber === null
                ? '*PEMBERITAHUAN KLAIM BISA DIPOTONG (DATA PROGRAM)*'
                : "*PENGINGAT KE-{$reminderNumber}: KLAIM BELUM DISETUJUI DEALER (DATA PROGRAM)*",
            '',
            $intro,
            '',
            "*Kode BT / ID Real:* {$kodeBt}",
            "*Dealer:* {$dealerName}",
            "*Region:* {$region}",
            "*Program:* {$programName}",
            "*Sales:* {$salesName}",
            "*Nominal Potongan (Net Pay):* {$netPayFormatted}",
            '*No. PO/SJ:* '.($dp->no_po_sj ?: '-'),
            "*Status Dokumen:* {$cekDokumen}",
            '*Status Purchase:* BISA DI POTONG',
            '',
            'Silakan hubungi dealer dan tawarkan potongan saldo insentif ini pada invoice order mereka, atau transfer ke rekening dealer.',
            'Buka tautan di bawah ini untuk mengonfirmasi keputusan dealer (Potong / Transfer / Tunda):',
            '',
            '👉 *[ KLIK: KONFIRMASI KEPUTUSAN DEALER ]*',
            $confirmUrl,
            '',
            '_(Tautan ini aktif selama '.self::CONFIRM_LINK_DAYS.' hari)_',
            '_Pesan otomatis dari Sistem SCM_',
        ];

        return implode("\n", $lines);
    }

    /**
     * Build formatted Indonesian WhatsApp message for AR DataProgram claim confirmation.
     */
    public function buildDataProgramClaimArMessage(DataProgram $dp, string $confirmUrl, ?string $arName = null): string
    {
        $dealerName = $dp->dealer_name ?: '-';
        $kodeBt = $dp->kode_bt ?: '-';
        $programName = $dp->program_name ?: ($dp->program ?: '-');
        $region = $dp->region ?: ($dp->big_region ?: '-');
        $salesName = $dp->sales_person ?: '-';
        $netPayFormatted = 'Rp '.number_format((float) ($dp->net_pay ?? 0), 0, ',', '.');
        $pph = $this->formatDataProgramPph($dp);

        $lines = [
            '*PEMBERITAHUAN POTONG KLAIM (TIM AR)*',
            '',
            'Halo '.($arName ?: 'Tim AR').', dealer telah MENYETUJUI pemotongan saldo insentif program berikut pada invoice order mereka:',
            '',
            "*Kode BT / ID Real:* {$kodeBt}",
            "*Dealer:* {$dealerName}",
            "*Region:* {$region}",
            "*Program:* {$programName}",
            "*Sales:* {$salesName}",
            ...($dp->usesMsiFlow() ? ["*{$pph['label']}:* {$pph['formatted']}"] : []),
            "*Nominal Potongan (Net Pay):* {$netPayFormatted}",
            '*No. PO/SJ:* '.($dp->no_po_sj ?: '-'),
            '*Status Telemarketing:* DEALER SETUJU (PROSES AR)',
            '',
            'Mohon diproses pemotongan pada tagihan dealer. Jika sudah selesai dipotong, silakan klik tautan di bawah ini:',
            '',
            '👉 *[ KLIK: KONFIRMASI PEMOTONGAN AR ]*',
            $confirmUrl,
            '',
            '_(Tautan ini aktif selama '.self::CONFIRM_LINK_DAYS.' hari)_',
            '_Pesan otomatis dari Sistem SCM_',
        ];

        return implode("\n", $lines);
    }

    /**
     * Send notification to sales via WhatsApp regarding invalid or swapped documents.
     *
     * @return array{success: bool, message: string, provider_id: ?string, wa_url: ?string, recipient_phone: ?string}
     */
    public function sendProgramDocumentErrorNotification(ProgramSubmission $submission, ?string $overridePhone = null): array
    {
        $phone = $overridePhone ?: ($submission->whatsapp ?: config('services.wag.ar_phone', '081224290502'));
        $cleanPhone = $this->formatPhone($phone);

        if (empty($cleanPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp penerima tidak valid atau belum disetel.',
                'provider_id' => null,
                'wa_url' => null,
                'recipient_phone' => null,
            ];
        }

        $messageText = $this->buildProgramDocumentErrorMessage($submission);
        $encodedText = rawurlencode($messageText);
        $waUrl = "https://api.whatsapp.com/send?phone={$cleanPhone}&text={$encodedText}";

        $apiUrl = rtrim(config('services.wag.url', 'https://waghub.mekayastudio.com'), '/').'/api/v1/messages';
        $token = config('services.wag.token');

        if (empty($token)) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'provider_id' => null,
                'wa_url' => $waUrl,
                'recipient_phone' => $cleanPhone,
            ];
        }

        $uuid = Str::uuid()->toString();
        $payload = [
            'idempotency_key' => $uuid,
            'recipient' => [
                'type' => 'phone',
                'value' => $cleanPhone,
            ],
            'message' => [
                'type' => 'text',
                'text' => $messageText,
            ],
            'purpose' => 'transactional',
            'mode' => 'async',
            'route_key' => 'default',
            'client_reference' => "DOC-ERROR-SUB-{$submission->id}",
        ];

        try {
            $client = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'Idempotency-Key' => $uuid,
                ])
                ->timeout(25)
                ->retry(2, 500, throw: false);

            if (! config('services.wag.verify_ssl', false)) {
                $client = $client->withoutVerifying();
            }

            $response = $client->post($apiUrl, $payload);
            $data = $response->json();
            $providerMessageId = $data['data']['provider_message_id'] ?? ($data['data']['id'] ?? null);

            if ($response->successful() && ($response->status() === 200 || $response->status() === 201)) {
                Log::info("WA Notifikasi Dokumen Salah berhasil dikirim untuk Submission ID {$submission->id} ke {$cleanPhone}. Provider ID: {$providerMessageId}");

                return [
                    'success' => true,
                    'message' => "Notifikasi dokumen salah untuk {$submission->dealer_name} berhasil dikirim ke WhatsApp ({$cleanPhone}).",
                    'provider_id' => $providerMessageId,
                    'wa_url' => $waUrl,
                    'recipient_phone' => $cleanPhone,
                ];
            }

            $errorMessage = $data['message'] ?? ('HTTP Error '.$response->status());
            if (! empty($data['errors'])) {
                $errorMessage .= ' ('.json_encode($data['errors']).')';
            }

            Log::warning("Gagal mengirim WA dokumen salah untuk Submission ID {$submission->id} ke {$cleanPhone}: {$errorMessage}");

            return [
                'success' => false,
                'message' => 'Gagal mengirim pesan WhatsApp: '.$errorMessage,
                'provider_id' => null,
                'wa_url' => $waUrl,
                'recipient_phone' => $cleanPhone,
            ];
        } catch (Exception $e) {
            Log::error("Exception pengiriman WA dokumen salah Submission ID {$submission->id}: {$e->getMessage()}");

            return [
                'success' => false,
                'message' => 'Exception pengiriman WhatsApp: '.$e->getMessage(),
                'provider_id' => null,
                'wa_url' => $waUrl,
                'recipient_phone' => $cleanPhone,
            ];
        }
    }

    /**
     * Build formatted Indonesian WhatsApp message for incorrect/invalid program documents.
     */
    public function buildProgramDocumentErrorMessage(ProgramSubmission $submission): string
    {
        $salesGreeting = ! empty($submission->sales_name)
            ? "Halo Kak {$submission->sales_name},"
            : 'Halo Rekan Sales / Dealer,';

        $dealerName = $submission->dealer_name ?: '-';
        $idReal = $submission->id_real ?: '-';
        $programName = $submission->program_name ?: '-';
        $region = $submission->region ?: '-';

        $docValidation = $submission->doc_validation ?? [];
        $issues = [];

        // Check CN
        if (isset($docValidation['cn'])) {
            $cn = $docValidation['cn'];
            if (($cn['status'] ?? '') === 'invalid') {
                $msg = $cn['message'] ?? 'Dokumen tidak sesuai.';
                $issues[] = "- Credit Note (CN): {$msg} Mohon sesuaikan nama program dengan isi CN.";
            } elseif (($cn['status'] ?? '') === 'swapped') {
                $actual = strtoupper($cn['actual_type'] ?? 'dokumen lain');
                $issues[] = "- Credit Note (CN): File di kolom CN tertukar (terdeteksi berisi {$actual}). Mohon sesuaikan nama program dengan isi CN dan unggah file CN yang benar.";
            }
        }

        // Check Agr
        if (isset($docValidation['agr'])) {
            $agr = $docValidation['agr'];
            if (($agr['status'] ?? '') === 'invalid') {
                $msg = $agr['message'] ?? 'Dokumen tidak sesuai.';
                $issues[] = "- Agreement (Agr): {$msg} Begitu juga dengan Agreement, mohon sesuaikan dengan program yang diajukan.";
            } elseif (($agr['status'] ?? '') === 'swapped') {
                $actual = strtoupper($agr['actual_type'] ?? 'dokumen lain');
                $issues[] = "- Agreement (Agr): File di kolom Agr tertukar (terdeteksi berisi {$actual}). Begitu juga dengan Agreement, mohon unggah file Agreement yang sesuai.";
            }
        }

        // Check Faktur
        if (isset($docValidation['faktur'])) {
            $faktur = $docValidation['faktur'];
            if (($faktur['status'] ?? '') === 'invalid') {
                $msg = $faktur['message'] ?? 'Dokumen tidak sesuai.';
                $issues[] = "- Faktur Pajak (FP): {$msg} Begitu juga dengan Faktur Pajak, mohon sesuaikan dengan program yang diajukan.";
            } elseif (($faktur['status'] ?? '') === 'swapped') {
                $actual = strtoupper($faktur['actual_type'] ?? 'dokumen lain');
                $issues[] = "- Faktur Pajak (FP): File di kolom Faktur Pajak tertukar (terdeteksi berisi {$actual}). Begitu juga dengan Faktur Pajak, mohon unggah file Faktur Pajak yang sesuai.";
            }
        }

        if (empty($issues)) {
            $issues[] = '- Dokumen pengajuan program tidak sesuai. Mohon sesuaikan nama program dengan isi CN, begitu juga dengan Agreement & Faktur Pajak.';
        }

        $lines = [
            $salesGreeting,
            '',
            'Mohon bantuannya untuk perbaikan dokumen pada pengajuan klaim program berikut:',
            '',
            'Data Pengajuan:',
            "- Dealer: {$dealerName} ({$idReal})",
            "- Program: {$programName}",
            "- Region: {$region}",
            '',
            'Catatan Dokumen:',
            implode("\n", $issues),
            '',
            'Ketentuan Upload Dokumen:',
            '- File dokumen wajib dipisah satu per satu sesuai kolomnya (jangan digabung menjadi satu file atau ditumpuk dalam satu kolom).',
            '- Kolom CN diisi khusus untuk file Credit Note.',
            '- Kolom Agr diisi khusus untuk file Agreement.',
            '- Kolom Faktur Pajak diisi khusus untuk file Faktur Pajak.',
            '- Mohon sesuaikan nama program dengan isi CN, begitu juga dengan Agreement & Faktur Pajak.',
            '',
            'Mohon upload dokumen ulang yang sesuai agar proses verifikasi klaim dapat segera diproses.',
            '',
            'Terima kasih atas kerja samanya.',
        ];

        return implode("\n", $lines);
    }

    /**
     * Query WAGHub for the live delivery status of a logged message and persist it.
     *
     * @return array{success: bool, message: string, log: WhatsAppLog}
     */
    public function syncLogStatus(WhatsAppLog $log): array
    {
        $lookupId = trim((string) ($log->message_id ?: $log->provider_message_id));
        if ($lookupId === '') {
            return [
                'success' => false,
                'message' => 'Message ID gateway belum tersedia untuk log ini.',
                'log' => $log,
            ];
        }

        $token = config('services.wag.token');
        if (empty($token)) {
            return [
                'success' => false,
                'message' => 'WAG_TOKEN belum dikonfigurasi pada sistem.',
                'log' => $log,
            ];
        }

        $apiUrl = rtrim(config('services.wag.url', 'https://waghub.mekayastudio.com'), '/').'/api/v1/messages/'.urlencode($lookupId);

        try {
            $client = Http::withToken($token)->acceptJson()->timeout(15);
            if (! config('services.wag.verify_ssl', false)) {
                $client = $client->withoutVerifying();
            }

            $response = $client->get($apiUrl);
            if (! $response->successful()) {
                $msg = $response->json('message') ?? ('HTTP Error '.$response->status());
                $log->update(['checked_at' => now()]);

                return [
                    'success' => false,
                    'message' => "Status gateway belum dapat diambil ({$msg}).",
                    'log' => $log->fresh(),
                ];
            }

            $payload = $response->json() ?? [];
            $this->applyGatewayStatusToLog($log, is_array($payload) ? $payload : []);

            $fresh = $log->fresh();
            $statusLabel = strtoupper((string) ($fresh->provider_status ?: $fresh->status));

            return [
                'success' => true,
                'message' => "Status gateway diperbarui: {$statusLabel}.",
                'log' => $fresh,
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Gagal mengecek status ke gateway: '.$e->getMessage(),
                'log' => $log,
            ];
        }
    }

    /**
     * Update matching WhatsAppLog entries when WAGHub sends a status callback webhook.
     *
     * @param  array<string, mixed>  $payload
     */
    public function applyStatusWebhook(array $payload): int
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $identifiers = array_values(array_filter([
            $data['id'] ?? null,
            $data['message_id'] ?? null,
            $data['provider_message_id'] ?? null,
        ], fn ($id) => is_string($id) || is_int($id)));

        if ($identifiers === []) {
            return 0;
        }

        $logs = WhatsAppLog::withoutGlobalScopes()
            ->where(function ($q) use ($identifiers): void {
                $q->whereIn('message_id', $identifiers)
                    ->orWhereIn('provider_message_id', $identifiers);
            })
            ->get();

        foreach ($logs as $log) {
            $this->applyGatewayStatusToLog($log, $data);
        }

        return $logs->count();
    }

    /**
     * Extract gateway message ID, provider message ID, and initial status from a send response.
     *
     * @return array{provider_id: ?string, message_id: ?string, provider_status: string}
     */
    private function extractGatewayMeta(mixed $responseData): array
    {
        $data = is_array($responseData) && is_array($responseData['data'] ?? null) ? $responseData['data'] : [];
        $messageId = isset($data['id']) ? (string) $data['id'] : null;
        $providerId = isset($data['provider_message_id']) ? (string) $data['provider_message_id'] : $messageId;
        $rawStatus = strtolower(trim((string) ($data['status'] ?? $data['provider_status'] ?? '')));

        return [
            'provider_id' => $providerId !== '' ? $providerId : null,
            'message_id' => $messageId !== '' ? $messageId : null,
            'provider_status' => $rawStatus !== '' ? $rawStatus : 'queued',
        ];
    }

    /**
     * Normalize and persist delivery status & error fields returned by WAGHub status/webhook payloads.
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyGatewayStatusToLog(WhatsAppLog $log, array $payload): void
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $rawStatus = strtolower(trim((string) ($data['provider_status'] ?? $data['status'] ?? $payload['event'] ?? '')));

        $normalizedStatus = match (true) {
            str_contains($rawStatus, 'read'), $rawStatus === 'seen' => 'read',
            str_contains($rawStatus, 'deliv') => 'delivered',
            $rawStatus === 'sent' || $rawStatus === 'dispatched' => 'sent',
            str_contains($rawStatus, 'fail'), str_contains($rawStatus, 'error'), str_contains($rawStatus, 'reject'), $rawStatus === 'undelivered' => 'failed',
            $rawStatus !== '' => $rawStatus,
            default => $log->provider_status ?: 'queued',
        };

        $providerError = $data['error_message'] ?? $data['failure_reason'] ?? $data['reason'] ?? $data['error'] ?? null;
        if (is_array($providerError)) {
            $providerError = json_encode($providerError);
        }

        $updates = [
            'provider_status' => $normalizedStatus,
            'checked_at' => now(),
        ];

        if (! empty($data['provider_message_id'])) {
            $updates['provider_message_id'] = (string) $data['provider_message_id'];
        }
        if (! empty($data['id']) && empty($log->message_id)) {
            $updates['message_id'] = (string) $data['id'];
        }
        if (! empty($providerError)) {
            $updates['provider_error'] = (string) $providerError;
        }
        if (in_array($normalizedStatus, ['delivered', 'read'], true)) {
            $updates['delivered_at'] = $log->delivered_at ?: now();
            $updates['status'] = 'sent';
        } elseif ($normalizedStatus === 'failed') {
            $updates['status'] = 'failed';
            if (! empty($providerError)) {
                $updates['error_message'] = (string) $providerError;
            }
        }

        $log->update($updates);
    }
}
