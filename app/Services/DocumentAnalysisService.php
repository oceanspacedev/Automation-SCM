<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\DataProgram;
use App\Models\Draft;
use App\Models\MasterProgram;
use App\Models\ProgramSubmission;
use App\Services\CompanyCache as Cache;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DocumentAnalysisService
{
    public const CACHE_KEY_CONFIG = 'ai_router_config';

    public const CACHE_KEY_MODELS = 'ai_router_available_models';

    /**
     * How long an AI document inspection result is reused for the same documents & form input.
     */
    public const INSPECTION_CACHE_MINUTES = 30;

    /**
     * Maximum raw document size loaded into memory for AI analysis (20 MB).
     */
    private const MAX_DOCUMENT_BYTES = 20 * 1024 * 1024;

    /**
     * Get active AI Router config (from cache or config/services.php fallback).
     *
     * @return array{base_url: string, api_key: string, model: string}
     */
    public function getConfig(): array
    {
        $cached = Cache::get(self::CACHE_KEY_CONFIG);
        $model = (string) ($cached['model'] ?? config('services.openai_compatible.model', 'ag/gemini-3.7-flash-low'));

        if (is_array($cached) && ! empty($cached['api_key'])) {
            return [
                'base_url' => rtrim($cached['base_url'] ?? config('services.openai_compatible.base_url', 'https://router.rizqis.com/v1'), '/'),
                'api_key' => (string) ($cached['api_key'] ?? config('services.openai_compatible.api_key', '')),
                'model' => $model,
            ];
        }

        return [
            'base_url' => rtrim(config('services.openai_compatible.base_url', 'https://router.rizqis.com/v1'), '/'),
            'api_key' => (string) config('services.openai_compatible.api_key', ''),
            'model' => $model,
        ];
    }

    /**
     * Save AI Router configuration.
     */
    public function saveConfig(string $baseUrl, string $apiKey, string $model): void
    {
        $data = [
            'base_url' => rtrim(trim($baseUrl), '/'),
            'api_key' => trim($apiKey),
            'model' => trim($model),
        ];

        Cache::forever(self::CACHE_KEY_CONFIG, $data);
        Cache::forget(self::CACHE_KEY_MODELS);
    }

    /**
     * Test connection to the AI Router.
     */
    public function testConnection(?string $baseUrl = null, ?string $apiKey = null, ?string $model = null): array
    {
        $config = $this->getConfig();
        $targetUrl = rtrim($baseUrl ?: $config['base_url'], '/');
        $targetKey = $apiKey ?: $config['api_key'];
        $targetModel = $model ?: $config['model'];

        if (empty($targetKey)) {
            throw new Exception('API Key AI belum diatur.');
        }

        $response = Http::withoutVerifying()
            ->withToken($targetKey)
            ->timeout(15)
            ->get("{$targetUrl}/models");

        if (! $response->successful()) {
            throw new Exception("Koneksi gagal (HTTP {$response->status()}): ".($response->json('error.message') ?? $response->body()));
        }

        $modelsData = $response->json('data') ?? [];
        $modelIds = array_column($modelsData, 'id');

        return [
            'success' => true,
            'message' => 'Koneksi ke AI Router berhasil.',
            'total_models' => count($modelIds),
            'current_model' => $targetModel,
            'model_found' => in_array($targetModel, $modelIds),
        ];
    }

    /**
     * Fetch list of available models from AI Router.
     *
     * @return array<string>
     */
    public function getAvailableModels(bool $forceRefresh = false): array
    {
        if (! $forceRefresh && Cache::has(self::CACHE_KEY_MODELS)) {
            return (array) Cache::get(self::CACHE_KEY_MODELS);
        }

        $config = $this->getConfig();
        if (empty($config['api_key'])) {
            return [];
        }

        try {
            $response = Http::withoutVerifying()
                ->withToken($config['api_key'])
                ->timeout(15)
                ->get("{$config['base_url']}/models");

            if ($response->successful()) {
                $modelsData = $response->json('data') ?? [];
                $modelIds = array_column($modelsData, 'id');
                sort($modelIds);
                Cache::put(self::CACHE_KEY_MODELS, $modelIds, 3600);

                return $modelIds;
            }
        } catch (Exception $e) {
            Log::warning('Gagal mengambil daftar model AI: '.$e->getMessage());
        }

        return [];
    }

    /**
     * Evaluate document completeness using business rules.
     *
     * @return array{is_complete: bool, cek_dokumen: string, status_potong_purchase: string, keterangan: string}
     */
    public function evaluateCompleteness(ProgramSubmission $submission): array
    {
        $hasCn = ! empty($submission->credit_note_url) && str_starts_with(trim((string) $submission->credit_note_url), 'http');
        $hasAgr = ! empty($submission->agreement_url) && str_starts_with(trim((string) $submission->agreement_url), 'http');
        $hasFaktur = ! empty($submission->tax_invoice_url) && str_starts_with(trim((string) $submission->tax_invoice_url), 'http');

        $isPkp = app(ProgramReconciliationService::class)->isPkpFromSubmission($submission);
        $requireAgr = Brand::requiresAgreement(
            $submission->brand,
            (int) ($submission->company_id ?: app(CompanyContext::class)->id())
        );

        $missing = [];
        if (! $hasCn) {
            $missing[] = 'CN';
        }
        if ($requireAgr && ! $hasAgr) {
            $missing[] = 'AGR';
        }
        if ($isPkp && ! $hasFaktur) {
            $missing[] = 'FAKTUR';
        }

        if (empty($missing)) {
            return [
                'is_complete' => true,
                'cek_dokumen' => 'LENGKAP',
                'status_potong_purchase' => 'BISA DI POTONG',
                'keterangan' => $isPkp
                    ? ($requireAgr ? 'Semua dokumen (Credit Note, Agreement, dan Faktur Pajak) lengkap dan siap diproses potong.' : 'Dokumen (Credit Note dan Faktur Pajak) lengkap dan siap diproses potong.')
                    : ($requireAgr ? 'Dokumen (Credit Note dan Agreement) lengkap untuk dealer Non PKP dan siap diproses potong.' : 'Dokumen Credit Note lengkap untuk dealer Non PKP dan siap diproses potong.'),
            ];
        }

        $totalExpected = 1 + ($requireAgr ? 1 : 0) + ($isPkp ? 1 : 0);
        if (count($missing) === $totalExpected) {
            $cek = 'SEMUA DOKUMEN BELUM ADA';
        } elseif (count($missing) >= 2) {
            $cek = implode(' & ', $missing).' BELUM ADA';
        } else {
            $cek = $missing[0].' BELUM ADA';
        }

        return [
            'is_complete' => false,
            'cek_dokumen' => $cek,
            'status_potong_purchase' => 'BELUM BISA POTONG',
            'keterangan' => 'Dokumen belum lengkap ('.$cek.'). Harap lengkapi dokumen sebelum diproses potong.',
        ];
    }

    /**
     * Download a document from Google Drive or direct URL and convert to base64 data URI.
     */
    public function fetchDocumentAsDataUri(?string $url): ?string
    {
        $downloaded = $this->downloadDocumentBytes($url);
        if ($downloaded === null) {
            return null;
        }

        $dataUri = "data:{$downloaded['mime']};base64,".base64_encode($downloaded['bytes']);
        unset($downloaded);

        return $dataUri;
    }

    /**
     * Download remote document bytes and infer its MIME type once to avoid double base64 encode/decode in memory.
     *
     * @return array{bytes: string, mime: string}|null
     */
    protected function downloadDocumentBytes(?string $url): ?array
    {
        if (empty($url) || ! str_starts_with(trim($url), 'http')) {
            return null;
        }

        $url = trim($url);
        $downloadUrl = $url;

        // Check if it's a Google Drive link
        if (preg_match('/(?:id=|\/d\/)([a-zA-Z0-9_-]{20,})/', $url, $matches)) {
            $fileId = $matches[1];
            $downloadUrl = "https://drive.google.com/uc?export=download&id={$fileId}";
        }

        try {
            $response = Http::withoutVerifying()
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                ])
                ->timeout(15)
                ->get($downloadUrl);

            if (! $response->successful()) {
                return null;
            }

            $bytes = $response->body();
            if (empty($bytes) || strlen($bytes) > self::MAX_DOCUMENT_BYTES) {
                return null;
            }

            // Check if returned HTML error page instead of binary
            if (str_starts_with(trim($bytes), '<!DOCTYPE') || str_starts_with(trim($bytes), '<html')) {
                return null;
            }

            if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
                $mime = 'image/jpeg';
            } elseif (str_starts_with($bytes, "\x89PNG")) {
                $mime = 'image/png';
            } elseif (str_starts_with($bytes, '%PDF')) {
                $mime = 'application/pdf';
            } elseif (str_starts_with($bytes, 'RIFF') && str_contains(substr($bytes, 0, 16), 'WEBP')) {
                $mime = 'image/webp';
            } else {
                $contentType = $response->header('Content-Type');
                $mime = ! empty($contentType) && ! str_contains($contentType, 'octet-stream')
                    ? explode(';', $contentType)[0]
                    : 'image/jpeg';
            }

            return ['bytes' => $bytes, 'mime' => $mime];
        } catch (\Throwable $e) {
            Log::warning("Gagal mengunduh dokumen dari {$url}: ".$e->getMessage());

            return null;
        }
    }

    /**
     * Read an agreement document with the AI router: is it an agreement, is it merged with another document (e.g. a
     * Credit Note in the same file), is the dealer's name filled in, is it signed?
     * A Word file (.docx) is sent as its text and embedded images (scanned pages, signatures, stamps).
     * Answers are remembered per file, so a file is read once. A file that can't be downloaded (e.g. not shared) counts
     * as no agreement; null when the AI can't read it (try again later).
     *
     * @return array{is_agreement: bool, has_other_document: bool, name_filled: bool, has_signature: bool, has_stamp: bool, dealer_name: ?string, stamp_name: ?string, note: string}|null
     */
    public function inspectAgreement(string $url): ?array
    {
        if (($cached = $this->cachedAgreementInspection($url)) !== null) {
            return $cached;
        }
        $cacheKey = $this->agreementCacheKey($url);

        $config = $this->getConfig();
        if (empty($config['api_key'])) {
            return null;
        }

        $dataUri = $this->fetchDocumentAsDataUri($url);
        if ($dataUri === null) {
            // Tidak disimpan: file bisa saja dibagikan belakangan
            return ['is_agreement' => false, 'has_other_document' => false, 'name_filled' => false, 'has_signature' => false, 'has_stamp' => false, 'dealer_name' => null, 'stamp_name' => null, 'note' => 'File tidak bisa diunduh (mungkin tidak dibagikan).'];
        }

        $payload = [
            'messages' => [
                ['role' => 'system', 'content' => $this->agreementPrompt()],
                ['role' => 'user', 'content' => $this->agreementDocumentParts($dataUri)],
            ],
            'stream' => false,
            'temperature' => 0.1,
        ];

        foreach ($this->inspectionModels($config['model'] ?: 'ag/gemini-3.7-flash-low') as $model) {
            try {
                $response = Http::withoutVerifying()
                    ->withToken($config['api_key'])
                    ->timeout(120)
                    ->post("{$config['base_url']}/chat/completions", [...$payload, 'model' => $model]);
                $parsed = $response->successful() ? $this->parseJsonResponse((string) $response->json('choices.0.message.content')) : null;
            } catch (\Throwable $e) {
                Log::warning("Agreement check with {$model} failed: ".$e->getMessage());

                continue;
            }

            if ($parsed === null) {
                Log::warning("Agreement check with {$model} returned HTTP {$response->status()}.");

                continue;
            }

            $inspection = [
                'is_agreement' => (bool) ($parsed['is_agreement'] ?? false),
                'has_other_document' => (bool) ($parsed['has_other_document'] ?? false),
                'name_filled' => (bool) ($parsed['name_filled'] ?? false),
                'has_signature' => (bool) ($parsed['has_signature'] ?? false),
                'has_stamp' => (bool) ($parsed['has_stamp'] ?? false),
                'dealer_name' => filled($parsed['dealer_name'] ?? null) ? (string) $parsed['dealer_name'] : null,
                'stamp_name' => filled($parsed['stamp_name'] ?? null) ? (string) $parsed['stamp_name'] : null,
                'note' => (string) ($parsed['note'] ?? ''),
            ];
            Cache::forever($cacheKey, $inspection);

            return $inspection;
        }

        return null;
    }

    /**
     * What the AI already said about an agreement file, or null when it still has to be read (never read, or read before
     * the stamp name or merged files were checked).
     *
     * @return array{is_agreement: bool, has_other_document?: bool, name_filled: bool, has_signature: bool, has_stamp: bool, dealer_name: ?string, stamp_name: ?string, note: string}|null
     */
    public function cachedAgreementInspection(string $url): ?array
    {
        $cached = Cache::get($this->agreementCacheKey($url));

        // Hasil lama dibaca ulang bila belum ada nama di cap, atau bila agreement belum dicek digabung dengan dokumen lain
        return is_array($cached) && array_key_exists('stamp_name', $cached)
            && (array_key_exists('has_other_document', $cached) || ! $cached['is_agreement']) ? $cached : null;
    }

    private function agreementCacheKey(string $url): string
    {
        $fileId = preg_match('/(?:id=|\/d\/)([a-zA-Z0-9_-]{20,})/', $url, $matches) ? $matches[1] : sha1(trim($url));

        return "agreement_inspection:{$fileId}";
    }

    /**
     * An agreement is accepted for Master Dealer when the file holds only the agreement (not merged with e.g. a Credit
     * Note) and the dealer's name is filled in. One with a blank name is accepted only when it is signed and stamped
     * with the store's own name; a signature alone doesn't show which store signed.
     *
     * @param  array{is_agreement: bool, has_other_document?: bool, name_filled: bool, has_signature: bool, has_stamp: bool, stamp_name?: ?string}  $inspection
     */
    public function isAcceptableAgreement(array $inspection, ?string $storeName): bool
    {
        if (! $inspection['is_agreement'] || ($inspection['has_other_document'] ?? false)) {
            return false;
        }

        if ($inspection['name_filled']) {
            return true;
        }

        // Nama di cap harus lebih dari kata umum (mis. "CELL" saja), karena pencocokan nama juga menerima potongan nama
        $stampName = (string) ($inspection['stamp_name'] ?? '');
        $distinctiveStampName = preg_replace('/[^a-z0-9]/', '', preg_replace('/\b(?:pt|cv|ud|toko|cell|cellular|selular|store|phone|ponsel)\b/', '', strtolower($stampName)));

        return $inspection['has_signature'] && $inspection['has_stamp'] && filled($storeName) && strlen($distinctiveStampName) >= 3
            && $this->isDealerNameMatching($storeName, $stampName);
    }

    /**
     * The document as message parts for the AI: one image/PDF, or the text and images of a Word file.
     *
     * @return list<array<string, mixed>>
     */
    protected function agreementDocumentParts(string $dataUri): array
    {
        $bytes = base64_decode(substr($dataUri, strpos($dataUri, ',') + 1));
        if (! str_starts_with($bytes, "PK\x03\x04")) {
            return [['type' => 'image_url', 'image_url' => ['url' => $dataUri]]];
        }

        $path = tempnam(sys_get_temp_dir(), 'agr');
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true || $zip->locateName('word/document.xml') === false) {
            $zip->close();
            @unlink($path);

            return [['type' => 'image_url', 'image_url' => ['url' => $dataUri]]];
        }

        $text = trim(preg_replace('/[ \t]+/', ' ', strip_tags(str_replace('</w:p>', "\n", (string) $zip->getFromName('word/document.xml')))));
        $images = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            // Gambar sangat kecil (garis, titik) dilewati
            if (preg_match('#^word/media/.+\.(jpe?g|png)$#i', $name, $match) && $zip->statIndex($i)['size'] > 1024) {
                $images[$name] = 'data:image/'.(strtolower($match[1]) === 'png' ? 'png' : 'jpeg').';base64,'.base64_encode($zip->getFromIndex($i));
            }
        }
        $zip->close();
        @unlink($path);
        uksort($images, 'strnatcmp');

        return [
            ['type' => 'text', 'text' => "Dokumen berupa file Word. TEKS DOKUMEN:\n".($text !== '' ? mb_substr($text, 0, 6000) : '(tidak ada teks, isi dokumen berupa gambar)')],
            ...array_map(fn (string $image) => ['type' => 'image_url', 'image_url' => ['url' => $image]], array_values($images)),
        ];
    }

    protected function agreementPrompt(): string
    {
        return <<<'PROMPT'
Kamu memeriksa dokumen AGREEMENT dealer Realme (surat perjanjian/kesepakatan program antara CV TOP SELULAR dan toko/dealer).
Nilai dokumen yang dilampirkan dan jawab HANYA dengan JSON berikut, tanpa teks lain:
{
  "is_agreement": boolean,   // dokumen ini memang agreement/perjanjian/kesepakatan program dealer (bukan Credit Note, faktur, invoice, nota, foto toko, atau dokumen lain)
  "has_other_document": boolean, // selain agreement, file ini JUGA memuat dokumen lain (mis. Credit Note/nota kredit, faktur pajak, invoice, nota, rekap), misalnya digabung di halaman lain; false bila isinya hanya agreement
  "dealer_name": string|null, // nama toko/dealer/pemilik yang tertulis sebagai pihak dealer di dokumen
  "name_filled": boolean,    // nama pihak dealer tertulis jelas (bukan kosong, titik-titik, atau template)
  "has_signature": boolean,  // ada tanda tangan pihak dealer (basah, scan, atau tanda tangan digital)
  "has_stamp": boolean,      // ada cap/stempel toko
  "stamp_name": string|null, // nama toko yang terbaca di cap/stempel (null bila tidak ada cap atau namanya tidak terbaca)
  "note": string             // catatan singkat (maks. 15 kata), mis. apa yang kurang
}
PROMPT;
    }

    /**
     * Convert an UploadedFile, local storage path, data URI, or URL to a base64 data URI string.
     */
    public function fileOrUrlToDataUri(mixed $fileOrUrl): ?string
    {
        if (empty($fileOrUrl)) {
            return null;
        }

        if ($fileOrUrl instanceof UploadedFile) {
            if (! $fileOrUrl->isValid()) {
                return null;
            }
            $bytes = file_get_contents($fileOrUrl->getRealPath());
            if (empty($bytes)) {
                return null;
            }
            $mime = $fileOrUrl->getMimeType() ?: 'application/octet-stream';

            return "data:{$mime};base64,".base64_encode($bytes);
        }

        if (is_string($fileOrUrl)) {
            $trimmed = trim($fileOrUrl);
            if (str_starts_with($trimmed, 'data:')) {
                return $trimmed;
            }

            if (str_starts_with($trimmed, '/storage/') || str_starts_with($trimmed, 'storage/')) {
                $localPath = public_path(ltrim($trimmed, '/'));
                if (file_exists($localPath)) {
                    $bytes = file_get_contents($localPath);
                    if ($bytes) {
                        $mime = mime_content_type($localPath) ?: 'application/pdf';

                        return "data:{$mime};base64,".base64_encode($bytes);
                    }
                }
            }

            return $this->fetchDocumentAsDataUri($trimmed);
        }

        return null;
    }

    /**
     * Decode raw binary bytes from a base64 data URI.
     */
    protected function decodeDataUriBytes(?string $dataUri): ?string
    {
        if (! is_string($dataUri) || ! str_starts_with($dataUri, 'data:')) {
            return null;
        }

        $commaPos = strpos($dataUri, ',');
        if ($commaPos === false) {
            return null;
        }

        $header = substr($dataUri, 0, $commaPos);
        $payload = substr($dataUri, $commaPos + 1);
        if (str_contains($header, ';base64')) {
            $decoded = base64_decode($payload, true);

            return $decoded !== false && $decoded !== '' ? $decoded : null;
        }

        return $payload !== '' ? rawurldecode($payload) : null;
    }

    /**
     * Detect an untouched raw DomPDF invoice generated by our own system (single EOF, zero embedded images,
     * zero digital signatures or ink/stamp annotations), which cannot physically contain a dealer signature or stamp.
     */
    public function isUnsignedSystemGeneratedPdf(string $bytes): bool
    {
        if (! str_starts_with(ltrim($bytes), '%PDF-')) {
            return false;
        }

        $isDompdf = preg_match('/\/Producer\s*\((?:[^)]*dompdf|[^)]*d\x00o\x00m\x00p\x00d\x00f)/i', $bytes) === 1;
        if (! $isDompdf) {
            return false;
        }

        if (substr_count($bytes, '%%EOF') > 1) {
            return false;
        }

        if (preg_match('/\/Subtype\s*\/Image\b/', $bytes) === 1) {
            return false;
        }

        if (preg_match('/\/Type\s*\/Sig\b|\/FT\s*\/Sig\b|\/Subtype\s*\/(?:Stamp|Ink|FreeText|Line|Polygon|PolyLine)\b|\/Annots\b/', $bytes) === 1) {
            return false;
        }

        return true;
    }

    /**
     * Check whether any uploaded dealer invoice / nota file contains a real dealer signature or official stamp.
     *
     * @param  array<int, mixed>  $dealerFiles
     * @return array{has_auth_mark: bool, has_signature: bool, has_stamp: bool, ai_unavailable: bool}
     */
    protected function inspectDealerCreditNotesAuthMark(array $dealerFiles): array
    {
        $config = $this->getConfig();
        if (empty($config['api_key'])) {
            return ['has_auth_mark' => false, 'has_signature' => false, 'has_stamp' => false, 'ai_unavailable' => false];
        }

        $systemPrompt = <<<'PROMPT'
Kamu adalah sistem AI pemeriksa pengesahan dokumen Invoice / Nota Dealer.
Tugasmu HANYA memeriksa apakah dokumen yang dilampirkan memiliki tanda tangan / paraf dealer (`has_signature`) atau cap / stempel resmi toko/perusahaan (`has_stamp`) di area pengesahan/tanda tangan.

Aturan KETAT:
- `has_signature`: true jika ada tanda tangan basah, paraf pulpen, goresan tanda tangan, atau tanda tangan scan/digital di area pengesahan (termasuk tanda tangan yang menimpa cap/stempel).
- `has_stamp`: true jika ada cap / stempel resmi toko atau perusahaan (berwarna biru, merah, ungu, atau hitam) di area pengesahan/tanda tangan.
- JANGAN PERNAH menganggap hal berikut sebagai tanda tangan atau cap:
  * Logo perusahaan / kop surat / ikon brand / barcode di bagian atas (header) dokumen -> BUKAN stempel (`has_stamp: false`) dan BUKAN tanda tangan (`has_signature: false`).
  * Garis bawah kosong (`______`), kurung kosong `(     )`, tanggal ketikan, teks ketikan nama perusahaan/toko, atau teks ketikan jabatan seperti `(Head of Finance)`, `Prepared By:`, `Received By:`, `Disetujui oleh,` yang area tanda tangannya polos kosong -> `has_signature: false`, `has_stamp: false`.

Kembalikan JSON murni TANPA markdown:
{
  "has_signature": boolean,
  "has_stamp": boolean
}
PROMPT;

        $anyAiFailed = false;
        foreach ($dealerFiles as $file) {
            $dataUri = $this->fileOrUrlToDataUri($file);
            if ($dataUri === null) {
                continue;
            }

            $bytes = $this->decodeDataUriBytes($dataUri);
            if ($bytes !== null && $this->isUnsignedSystemGeneratedPdf($bytes)) {
                continue;
            }

            $modelName = $config['model'] ?: 'ag/gemini-3.7-flash-low';
            $cacheKey = 'dealer_cn_auth:'.sha1($modelName.'|'.sha1($systemPrompt).'|'.sha1($dataUri));
            $parsed = Cache::get($cacheKey);

            if (! is_array($parsed)) {
                $payload = [
                    'model' => $modelName,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        [
                            'role' => 'user',
                            'content' => [
                                ['type' => 'text', 'text' => 'Periksa apakah dokumen Invoice / Nota Dealer ini memiliki tanda tangan atau cap/stempel pengesahan.'],
                                ['type' => 'image_url', 'image_url' => ['url' => $dataUri]],
                            ],
                        ],
                    ],
                    'stream' => false,
                    'temperature' => 0.1,
                ];

                foreach ($this->inspectionModels($modelName) as $model) {
                    $maxAttempts = 2;
                    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                        try {
                            $response = Http::withoutVerifying()
                                ->withToken($config['api_key'])
                                ->timeout(45)
                                ->post("{$config['base_url']}/chat/completions", [...$payload, 'model' => $model]);
                        } catch (\Throwable $httpEx) {
                            Log::warning("AI dealer invoice auth check with {$model} failed on attempt {$attempt}: {$httpEx->getMessage()}");
                            if ($attempt < $maxAttempts) {
                                usleep(300_000);

                                continue;
                            }

                            break;
                        }

                        if (! $response->successful()) {
                            $status = $response->status();
                            Log::warning("AI dealer invoice auth check with {$model} returned HTTP {$status}.");
                            if (($status === 429 || $status >= 500) && $attempt < $maxAttempts) {
                                usleep(300_000);

                                continue;
                            }

                            break;
                        }

                        try {
                            $parsed = $this->parseJsonResponse((string) $response->json('choices.0.message.content'));
                        } catch (Exception) {
                            break;
                        }

                        Cache::put($cacheKey, $parsed, now()->addMinutes(self::INSPECTION_CACHE_MINUTES));

                        break 2;
                    }
                }
            }

            if (! is_array($parsed)) {
                $anyAiFailed = true;

                continue;
            }

            $sig = (bool) ($parsed['has_signature'] ?? false);
            $stamp = (bool) ($parsed['has_stamp'] ?? false);
            if ($sig || $stamp) {
                return [
                    'has_auth_mark' => true,
                    'has_signature' => $sig,
                    'has_stamp' => $stamp,
                    'ai_unavailable' => false,
                ];
            }
        }

        return [
            'has_auth_mark' => false,
            'has_signature' => false,
            'has_stamp' => false,
            'ai_unavailable' => $anyAiFailed,
        ];
    }

    /**
     * Extract readable plain text from PDF binary data (handles literal strings, TJ kerning arrays,
     * hex/UTF-16BE strings, and FlateDecode compressed streams such as Coretax Faktur Pajak PDFs).
     */
    public function extractPdfText(string $binary): string
    {
        $text = $this->extractPdfTextOperators($binary);

        if (preg_match_all('/stream\r?\n(.*?)\r?\n?endstream/s', $binary, $streams)) {
            foreach ($streams[1] as $stream) {
                $decomp = @gzuncompress($stream);
                if ($decomp === false) {
                    $trimmed = trim($stream, "\r\n");
                    $decomp = @gzuncompress($trimmed);
                    if ($decomp === false && strlen($trimmed) > 2) {
                        $decomp = @gzinflate(substr($trimmed, 2));
                    }
                }
                if (is_string($decomp) && $decomp !== '') {
                    $text .= $this->extractPdfTextOperators($decomp);
                }
            }
        }

        $text = str_replace(['\\(', '\\)', '\\\\', "\r", "\n"], ['(', ')', '\\', ' ', ' '], $text);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * Extract text from PDF Tj / TJ operators within a single content stream.
     */
    protected function extractPdfTextOperators(string $stream): string
    {
        $out = '';

        if (preg_match_all('/(\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]+>)\s*Tj|\[(.*?)\]\s*TJ/s', $stream, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (isset($match[2]) && $match[2] !== '') {
                    $chunkText = '';
                    if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]+>|-?\d+(?:\.\d+)?/s', $match[2], $tokens)) {
                        foreach ($tokens[0] as $token) {
                            if ($token[0] === '(') {
                                $chunkText .= substr($token, 1, -1);
                            } elseif ($token[0] === '<') {
                                $chunkText .= $this->decodePdfHexString(substr($token, 1, -1));
                            } elseif (is_numeric($token) && (float) $token <= -150.0) {
                                $chunkText .= ' ';
                            }
                        }
                    }
                    if ($chunkText !== '') {
                        $out .= $chunkText.' ';
                    }
                } elseif (isset($match[1]) && $match[1] !== '') {
                    $token = $match[1];
                    $decoded = $token[0] === '<'
                        ? $this->decodePdfHexString(substr($token, 1, -1))
                        : substr($token, 1, -1);
                    if ($decoded !== '') {
                        $out .= $decoded.' ';
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Decode a PDF hex string (UTF-16BE or ASCII) to plain text.
     */
    protected function decodePdfHexString(string $hex): string
    {
        $clean = preg_replace('/\s+/', '', $hex) ?? '';
        if ($clean === '') {
            return '';
        }
        if (strlen($clean) % 2 === 1) {
            $clean .= '0';
        }
        $bytes = @hex2bin($clean);
        if ($bytes === false || $bytes === '') {
            return '';
        }

        if (str_starts_with($bytes, "\xFE\xFF")) {
            $converted = @mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');

            return is_string($converted) ? $converted : '';
        }

        // Heuristic for BOM-less UTF-16BE ASCII (alternating 0x00 bytes, e.g. 0030 0034 0030 0030)
        $len = strlen($bytes);
        if ($len >= 4 && $len % 2 === 0) {
            $zeroHigh = 0;
            $pairs = intdiv($len, 2);
            for ($i = 0; $i < $len; $i += 2) {
                if ($bytes[$i] === "\x00") {
                    $zeroHigh++;
                }
            }
            if ($zeroHigh >= $pairs * 0.7) {
                $converted = @mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');

                return is_string($converted) ? $converted : '';
            }
        }

        return preg_match('/^[\x20-\x7E\r\n\t]+$/', $bytes) ? $bytes : '';
    }

    /**
     * Extract name, mime, text, and binary details from a file or URL.
     *
     * @return array{name: string, mime: string, text: string, data_uri: ?string, has_file: bool}
     */
    public function extractFileContentInfo(mixed $fileOrUrl): array
    {
        $result = [
            'name' => '',
            'mime' => '',
            'text' => '',
            'data_uri' => null,
            'has_file' => false,
            'size' => 0,
            'hash' => '',
        ];

        if (empty($fileOrUrl)) {
            return $result;
        }

        if ($fileOrUrl instanceof UploadedFile) {
            if ($fileOrUrl->isValid()) {
                $result['has_file'] = true;
                $result['name'] = $fileOrUrl->getClientOriginalName();
                $result['mime'] = $fileOrUrl->getMimeType() ?: 'application/octet-stream';
                $result['size'] = (int) ($fileOrUrl->getSize() ?: 0);
                try {
                    $bytes = $fileOrUrl->getContent();
                } catch (\Throwable) {
                    $path = $fileOrUrl->getRealPath() ?: $fileOrUrl->getPathname();
                    $bytes = $path && file_exists($path) ? @file_get_contents($path) : '';
                }
                if (! empty($bytes)) {
                    $result['hash'] = md5($bytes);
                    if ($result['size'] === 0) {
                        $result['size'] = strlen($bytes);
                    }
                    $result['data_uri'] = "data:{$result['mime']};base64,".base64_encode($bytes);
                    if (str_contains($result['mime'], 'pdf') || str_ends_with(strtolower($result['name']), '.pdf')) {
                        $result['text'] = $this->extractPdfText($bytes);
                    }
                }
            }

            return $result;
        }

        if (is_string($fileOrUrl)) {
            $trimmed = trim($fileOrUrl);
            $result['name'] = $this->originalUploadName(basename(rawurldecode(parse_url($trimmed, PHP_URL_PATH) ?: '')));

            $isHttp = str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://');
            if ($isHttp) {
                $result['has_file'] = true;
            }

            if (str_starts_with($trimmed, '/storage/') || str_starts_with($trimmed, 'storage/')) {
                $localPath = public_path(ltrim($trimmed, '/'));
                if (file_exists($localPath)) {
                    $fileSize = @filesize($localPath);
                    if ($fileSize !== false && $fileSize > self::MAX_DOCUMENT_BYTES) {
                        Log::warning("Melewati dokumen lokal terlalu besar ({$fileSize} bytes): {$trimmed}");

                        return $result;
                    }

                    $bytes = file_get_contents($localPath);
                    if ($bytes) {
                        $result['mime'] = mime_content_type($localPath) ?: 'application/pdf';
                        $result['has_file'] = true;
                        $result['size'] = strlen($bytes);
                        if (str_contains($result['mime'], 'pdf') || str_ends_with(strtolower($result['name']), '.pdf')) {
                            $result['text'] = $this->extractPdfText($bytes);
                        }
                        $result['data_uri'] = "data:{$result['mime']};base64,".base64_encode($bytes);
                        unset($bytes);

                        return $result;
                    }
                }
            }

            $downloaded = $this->downloadDocumentBytes($trimmed);
            if ($downloaded !== null) {
                $result['has_file'] = true;
                $result['mime'] = $downloaded['mime'];
                $result['size'] = strlen($downloaded['bytes']);
                if (str_contains($result['mime'], 'pdf')) {
                    $result['text'] = $this->extractPdfText($downloaded['bytes']);
                }
                $result['data_uri'] = "data:{$downloaded['mime']};base64,".base64_encode($downloaded['bytes']);
                unset($downloaded);
            }

            return $result;
        }

        return $result;
    }

    /**
     * Recover the uploaded filename from a stored copy named "CN_<timestamp>_<name>", where the name's spaces and
     * brackets became underscores, e.g. "CN_1791951794_INVOICE-PROGRAM_DSA_JULI_2026-NEWCO_CELL__DLKS2217_.pdf"
     * becomes "INVOICE-PROGRAM DSA JULI 2026-NEWCO CELL (DLKS2217).pdf".
     */
    protected function originalUploadName(string $storedName): string
    {
        if (! preg_match('/^(?:CN|AGR|FAKTUR)_\d{9,}_(.+)$/i', $storedName, $m)) {
            return $storedName;
        }

        $name = preg_replace('/(?<=_)_([A-Za-z0-9]+)_(?=[_.]|$)/', '($1)', $m[1]);

        return trim(preg_replace('/\s*_+\s*/', ' ', $name));
    }

    /**
     * Split a document filename into its dash-separated parts, dropping "(...)" codes and
     * "Telemarketing ..." parts, e.g. "INVOICE-PROGRAM DSA JULI 2026-NEWCO CELL (DLKS2217) - Telemarketing Big Karawang (1).pdf"
     * becomes ["INVOICE", "PROGRAM DSA JULI 2026", "NEWCO CELL"].
     *
     * @return array<int, string>
     */
    protected function filenameSegments(string $filename): array
    {
        $parts = preg_split('/\s*[\-–—]\s*/u', pathinfo($filename, PATHINFO_FILENAME)) ?: [];

        $parts = array_map(fn (string $part) => trim(preg_replace('/\s+/', ' ', preg_replace('/\([^)]*\)/', ' ', $part))), $parts);

        return array_values(array_filter($parts, fn (string $part) => $part !== '' && ! preg_match('/^telemarketing\b/i', $part)));
    }

    /**
     * Read program & dealer from standard filenames such as:
     * - "INVOICE-PROGRAM <program>-<DEALER> (<ID>)"
     * - "Key Model Sell Out Program - October 2026.pdf"
     * - "INVOICE - Key Model Sell Out Program - October 2026 - MAXIMUS PONSEL INHUL.pdf"
     *
     * @return array{program: ?string, dealer: ?string}
     */
    protected function parseProgramFilename(string $filename): array
    {
        $segments = $this->filenameSegments($filename);
        $monthOrYearPattern = '/^(?:JANUARI|JANUARY|FEBRUARI|FEBRUARY|MARET|MARCH|APRIL|MEI|MAY|JUNI|JUNE|JULI|JULY|AGUSTUS|AUGUST|SEPTEMBER|OKTOBER|OCTOBER|NOVEMBER|DESEMBER|DECEMBER|\d{4})\b/i';

        foreach ($segments as $index => $segment) {
            if (! preg_match('/(?:^|[^A-Za-z0-9])PROGRAM(?:$|[^A-Za-z0-9])/i', $segment)) {
                continue;
            }

            // Strip leading document-type prefix if glued without a dash (e.g. "CN Key Model Sell Out Program" or "CN_Key_Model...")
            $normalizedSegment = trim((string) preg_replace('/^(?:CN|CREDIT[\s_]+NOTE|NOTA[\s_]+KREDIT|AGR|AGREEMENT|PERJANJIAN|INV|INVOICE)[\s_]+/i', '', $segment));
            $normalizedSegment = trim((string) preg_replace('/\s+/', ' ', str_replace('_', ' ', $normalizedSegment)));
            if ($normalizedSegment === '') {
                continue;
            }

            // If "PROGRAM" is followed by program type keywords (e.g. "OCCEAN SPACE PROGRAM DSA FERUARI"),
            // the words before "PROGRAM" are the dealer name, so take from "PROGRAM ..." onwards.
            // Otherwise (e.g. "Key Model Sell Out Program" or "Key Model Sell Out Program October 2026"), keep the full title.
            if (preg_match('/\b(PROGRAM\s+(?!(?:JANUARI|JANUARY|FEBRUARI|FEBRUARY|MARET|MARCH|APRIL|MEI|MAY|JUNI|JUNE|JULI|JULY|AGUSTUS|AUGUST|SEPTEMBER|OKTOBER|OCTOBER|NOVEMBER|DESEMBER|DECEMBER|\d{4})\b)[A-Za-z0-9].*)$/i', $normalizedSegment, $programMatch)) {
                $program = trim($programMatch[1]);
            } else {
                $program = $normalizedSegment;
            }

            // Program names may contain a dash before month/year, e.g. "PROGRAM ST Q2 REALME MEI-JUNI 2026" or "Key Model Sell Out Program - October 2026"
            $next = $index + 1;
            while (isset($segments[$next]) && preg_match($monthOrYearPattern, $segments[$next])) {
                $program .= '-'.$segments[$next];
                $next++;
            }

            $dealer = $segments[$next] ?? null;

            return [
                'program' => strtoupper($program),
                'dealer' => $dealer !== null && strlen($dealer) >= 3 && preg_match('/[a-zA-Z]{2,}/', $dealer) ? strtoupper($dealer) : null,
            ];
        }

        return ['program' => null, 'dealer' => null];
    }

    /**
     * A dealer name read from a Credit Note, or null when there is none: empty, "-", or one of the Bill To companies
     * (e.g. "CV. TOP SELULAR" after "Attention"), which the Credit Note is addressed to and is never the dealer.
     */
    public function dealerNameOrNull(?string $name): ?string
    {
        $name = trim((string) $name);
        $normalized = $this->normalizeCompanyName($name);

        if ($normalized === '' || self::isScannerOrGenericFilenameName($name)) {
            return null;
        }

        foreach ([...CustomerLookupService::billToNames(), 'PT MEDIA SELULER INDONESIA'] as $billTo) {
            $billToNormalized = $this->normalizeCompanyName($billTo);
            if ($normalized === $billToNormalized || str_contains($billToNormalized, $normalized) || str_contains($normalized, $billToNormalized)) {
                return null;
            }
        }

        return $name;
    }

    /**
     * Check whether an extracted string is a scanner/PDF app export name or generic file placeholder rather than a dealer name.
     */
    public static function isScannerOrGenericFilenameName(string $name): bool
    {
        $collapsed = strtolower(trim((string) preg_replace('/[\s_\-\.]+/', ' ', $name)));
        if ($collapsed === '') {
            return true;
        }

        if (in_array($collapsed, [
            'open', 'view', 'edit', 'preview', 'uc', 'download', 'downloads', 'unduhan',
            'file', 'document', 'dokumen', 'index', 'show', 'scan', 'scanner', 'scanned',
            'image', 'img', 'foto', 'photo', 'picture', 'gambar', 'pdf', 'untitled',
            'google', 'drive', 'sample', 'test', 'contoh', 'data', 'gallery', 'galeri',
            'camera', 'kamera', 'merged', 'combined', 'compressed', 'signed', 'ttd',
            'lampiran', 'attachment', 'berkas', 'template', 'draft', 'draf',
            'cn', 'inv', 'invoice', 'nota', 'credit note', 'nota kredit',
            'agreement', 'perjanjian', 'faktur', 'faktur pajak',
        ], true)) {
            return true;
        }

        if (preg_match('/^(?:new\s+)?(?:document|dokumen|file|scan|scanned|image|img|foto|photo|pdf|untitled|berkas)(?:\s+(?:baru|new|scan|pdf|file|doc|dokumen|image|img|foto|photo|copy|salinan))*$/i', $collapsed)) {
            return true;
        }

        return (bool) preg_match('/(?:pdf\s*gallery|cam\s*scan(?:ner)?|tap\s*scan(?:ner)?|fast\s*scan(?:ner)?|clear\s*scan(?:ner)?|genius\s*scan|adobe\s*scan|adobe\s*acrobat|doc\s*scan(?:ner)?|simple\s*scan(?:ner)?|tiny\s*scan(?:ner)?|swift\s*scan|turbo\s*scan|notebloc|vflat|office\s*lens|microsoft\s*lens|i\s*love\s*pdf|small\s*pdf|sejda|pdf24|pdf\s*element|foxit|wps\s*office|img2pdf|jpg2pdf|image2pdf|pdf\s*creator|pdf\s*converter|pdf\s*maker|pdf\s*scanner|pdf\s*editor|pdf\s*reader|whatsapp|wa\s+(?:image|img|doc|document|foto)|screen\s*shot|tangkapan\s*layar|rekaman\s*layar)/i', $collapsed);
    }

    /**
     * A company name without legal forms (PT, CV, UD), punctuation and extra spaces, e.g. "CV. TOP SELULAR" → "TOP SELULAR".
     */
    private function normalizeCompanyName(string $name): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]+/', ' ', $name));
        $clean = preg_replace('/\b(PT|CV|UD|PD|TB)\b/', ' ', $clean);

        return trim(preg_replace('/\s+/', ' ', $clean));
    }

    /**
     * Extract dealer name from Credit Note text or filename.
     */
    public function extractDealerNameFromCn(array $cnInfo): ?string
    {
        return $this->dealerNameOrNull($this->readDealerNameFromCn($cnInfo));
    }

    /**
     * Extract dealer name from Credit Note text or filename, skipping Bill To companies and generic/scanner names.
     */
    private function readDealerNameFromCn(array $cnInfo): ?string
    {
        if (empty($cnInfo['has_file'])) {
            return null;
        }

        $text = $cnInfo['text'] ?? '';
        $filename = $cnInfo['name'] ?? '';

        // 1. Try regex on text
        if (! empty($text)) {
            if (preg_match_all('/(?:kepada\s*(?:yth)?|nama\s*(?:dealer|toko|pelanggan)|customer(?:\s*name)?|bill\s*to|ditujukan\s*kepada)\s*[:=\-]?\s*([A-Za-z0-9\s\.\,\&\-\'\"]{3,50})/i', $text, $matches)) {
                foreach ($matches[1] as $rawCandidate) {
                    $candidate = trim(preg_replace('/\s+/', ' ', $rawCandidate));
                    if (! preg_match('/^(?:tanggal|no|nomor|alamat|telepon|telp|perihal|up|attention)/i', $candidate)
                        && $this->dealerNameOrNull($candidate) !== null) {
                        return $candidate;
                    }
                }
            }
        }

        // 2. Try regex on filename (e.g. "CN_NEWCO_CELL.pdf" or "Credit_Note_NEWCO_CELL.pdf")
        if (! empty($filename)) {
            // Ignore generic URL routes or endpoints
            if (in_array(strtolower($filename), ['open', 'view', 'edit', 'preview', 'uc', 'download', 'file', 'document', 'index', 'show'], true)) {
                return null;
            }

            if ($dealer = $this->parseProgramFilename($filename)['dealer']) {
                return $dealer;
            }

            $nameWithoutExt = pathinfo($filename, PATHINFO_FILENAME);
            $clean = preg_replace('/^(?:CN|CREDIT[\s_\-]*NOTE|NOTA[\s_\-]*KREDIT|INVOICE|INV)[\s_\-]+/i', '', $nameWithoutExt);
            $clean = preg_replace('/[\s_\-]+(?:CN|CREDIT[\s_\-]*NOTE|NOTA[\s_\-]*KREDIT|INVOICE|INV)$/i', '', $clean);
            $clean = trim(str_replace(['_', '-'], ' ', $clean));

            // Kata yang memuat angka (nomor CN/invoice seperti "1794383404" atau "INVOICE209GRACE") bukan bagian nama toko
            $clean = implode(' ', array_filter(explode(' ', $clean), fn (string $word) => $word !== '' && ! preg_match('/\d/', $word)));

            // If filename contains program segment (e.g. "OCCEAN SPACE PROGRAM DSA..."), extract dealer part
            if (preg_match('/^(.*?)(?:\s+)(PROGRAM\b.*)$/i', $clean, $pm)) {
                $dealerPart = trim($pm[1]);
                if (strlen($dealerPart) >= 3) {
                    $clean = $dealerPart;
                }
            }

            // Must have at least 4 characters, contain letters, and not be generic placeholders/URLs/scanner apps
            if (strlen($clean) >= 4
                && preg_match('/[a-zA-Z]{3,}/', $clean)
                && ! self::isScannerOrGenericFilenameName($clean)
                && ! preg_match('/^(?:cn|inv|invoice|nota|doc|file|scan|img|image|foto|berkas|preview|export|open|view)[\d\s_\-]*$/i', $clean)
            ) {
                return ucwords(strtolower($clean));
            }
        }

        return null;
    }

    /**
     * Compare user inputted dealer name with CN/Agreement dealer name with robust typo tolerance.
     */
    public function isDealerNameMatching(?string $inputName, ?string $cnName): bool
    {
        $input = trim((string) $inputName);
        $cn = trim((string) $cnName);

        if ($input === '' || $input === '-' || $cn === '' || $cn === '-') {
            return true;
        }

        $cleanInput = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $input));
        $cleanCn = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $cn));

        if ($cleanInput === $cleanCn) {
            return true;
        }

        if (str_contains($cleanCn, $cleanInput) || str_contains($cleanInput, $cleanCn)) {
            return true;
        }

        // Collapse repeating consecutive characters (e.g. "newcoo" -> "newco", "newcoooo" -> "newco")
        $collapseRepeat = function (string $str): string {
            return preg_replace('/(.)\1+/', '$1', $str);
        };

        $collapsedInput = $collapseRepeat($cleanInput);
        $collapsedCn = $collapseRepeat($cleanCn);

        if ($collapsedInput === $collapsedCn || str_contains($collapsedCn, $collapsedInput) || str_contains($collapsedInput, $collapsedCn)) {
            return true;
        }

        $stripWords = function (string $str): string {
            return preg_replace('/\b(?:pt|cv|ud|toko|cell|cellular|selular|store|phone|telemarketing|cirebon)\b/i', '', strtolower($str));
        };

        $coreInput = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $stripWords($input)));
        $coreCn = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $stripWords($cn)));

        if ($coreInput !== '' && $coreCn !== '') {
            if ($coreInput === $coreCn || str_contains($coreCn, $coreInput) || str_contains($coreInput, $coreCn)) {
                return true;
            }

            $collapsedCoreInput = $collapseRepeat($coreInput);
            $collapsedCoreCn = $collapseRepeat($coreCn);
            if ($collapsedCoreInput === $collapsedCoreCn || str_contains($collapsedCoreCn, $collapsedCoreInput) || str_contains($collapsedCoreInput, $collapsedCoreCn)) {
                return true;
            }

            // Levenshtein distance on core words (allow 1-2 minor typos if sufficiently long)
            if (min(strlen($coreInput), strlen($coreCn)) >= 3) {
                if (levenshtein($coreInput, $coreCn) <= 2) {
                    return true;
                }
            }
        }

        // Levenshtein on full clean string (allow 1-2 minor typos if sufficiently long)
        if (min(strlen($cleanInput), strlen($cleanCn)) >= 4) {
            if (levenshtein($cleanInput, $cleanCn) <= 2) {
                return true;
            }
        }

        similar_text($cleanInput, $cleanCn, $percent);
        if ($percent >= 60) {
            return true;
        }

        return false;
    }

    /**
     * Compare an expected NPWP holder name against the PKP name on a Faktur Pajak.
     * Stricter than store-name matching so unrelated personal names sharing common suffixes (e.g. "JULIANTO" vs "BUDI SANTOSO") don't falsely match.
     */
    public function isNpwpNameMatching(?string $expectedName, ?string $fakturPkpName): bool
    {
        $expected = trim((string) $expectedName);
        $actual = trim((string) $fakturPkpName);

        if ($expected === '' || $expected === '-' || $actual === '' || $actual === '-') {
            return true;
        }

        $stripPrefix = static function (string $value): string {
            $clean = strtolower((string) preg_replace('/[^a-zA-Z0-9\s]/', ' ', $value));
            $clean = (string) preg_replace('/\b(?:pt|cv|ud|pd|tb|bpk|ibu|sdr|tn|ny|h|hj|dr|drs|ir|se|sh|st)\b/i', ' ', $clean);

            return trim((string) preg_replace('/\s+/', ' ', $clean));
        };

        $normExpected = $stripPrefix($expected);
        $normActual = $stripPrefix($actual);

        if ($normExpected === '' || $normActual === '') {
            return false;
        }

        $compactExpected = str_replace(' ', '', $normExpected);
        $compactActual = str_replace(' ', '', $normActual);

        if ($compactExpected === $compactActual) {
            return true;
        }

        $expectedTokens = array_values(array_filter(explode(' ', $normExpected), fn (string $t) => strlen($t) >= 3));
        $actualTokens = array_values(array_filter(explode(' ', $normActual), fn (string $t) => strlen($t) >= 3));
        if (! empty($expectedTokens) && ! empty($actualTokens)) {
            $shorter = count($expectedTokens) <= count($actualTokens) ? $expectedTokens : $actualTokens;
            $longer = count($expectedTokens) <= count($actualTokens) ? $actualTokens : $expectedTokens;
            $allShorterMatch = true;
            foreach ($shorter as $token) {
                $matched = false;
                foreach ($longer as $candidate) {
                    if ($token === $candidate || (min(strlen($token), strlen($candidate)) >= 5 && levenshtein($token, $candidate) <= 1)) {
                        $matched = true;
                        break;
                    }
                }
                if (! $matched) {
                    $allShorterMatch = false;
                    break;
                }
            }
            if ($allShorterMatch) {
                return true;
            }
        }

        if (min(strlen($compactExpected), strlen($compactActual)) >= 5 && levenshtein($compactExpected, $compactActual) <= 2) {
            return true;
        }

        similar_text($compactExpected, $compactActual, $percent);

        return $percent >= 85;
    }

    /**
     * Compare two NPWP numbers ignoring punctuation, 15-vs-16 digit leading zero, and 22-digit Coretax NITKU suffix.
     */
    public function isNpwpMatching(?string $npwpA, ?string $npwpB): bool
    {
        $digitsA = preg_replace('/\D+/', '', (string) $npwpA);
        $digitsB = preg_replace('/\D+/', '', (string) $npwpB);

        if (strlen($digitsA) < 15 || strlen($digitsB) < 15) {
            return false;
        }

        $normalize = static function (string $digits): string {
            if (strlen($digits) === 22 && str_ends_with($digits, '000000')) {
                $digits = substr($digits, 0, 16);
            }

            return ltrim($digits, '0');
        };

        $normA = $normalize($digitsA);
        $normB = $normalize($digitsB);

        return $normA !== '' && strlen($normA) >= 14 && $normA === $normB;
    }

    /**
     * Check whether an NPWP belongs to one of the Bill To distributors (e.g. CV TOP SELULAR).
     */
    protected function isBillToNpwp(string $npwp): bool
    {
        foreach (CustomerLookupService::billToNpwps() as $billToNpwp) {
            if ($this->isNpwpMatching($npwp, $billToNpwp)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract Pengusaha Kena Pajak (PKP) name and NPWP from Faktur Pajak text.
     *
     * @param  array<string, mixed>  $fakturInfo
     * @return array{pkp_name: ?string, npwp: ?string}
     */
    protected function extractFakturPkpInfo(array $fakturInfo): array
    {
        $text = (string) ($fakturInfo['text'] ?? '');
        if (trim($text) === '') {
            return ['pkp_name' => null, 'npwp' => null];
        }

        $pkpSection = $text;
        if (preg_match('/Pengusaha\s+Kena\s+Pajak\s*:?(.*?)(?:Pembeli\s+Barang\s+Kena\s+Pajak|Penerima\s+Jasa\s+Kena\s+Pajak|$)/is', $text, $sectionMatch)) {
            $pkpSection = $sectionMatch[1];
        }

        $pkpName = null;
        if (preg_match('/Nama\s*:\s*([^\r\n]+)/i', $pkpSection, $nameMatch)) {
            $candidate = trim((string) preg_replace('/\s+/', ' ', $nameMatch[1]));
            $pkpName = $this->dealerNameOrNull($candidate);
        }

        $npwp = null;
        if (preg_match('/NPWP\s*:\s*([0-9.\-\s]{15,25})/i', $pkpSection, $npwpMatch)) {
            $digits = preg_replace('/\D+/', '', $npwpMatch[1]);
            if (strlen($digits) >= 15 && ! $this->isBillToNpwp($digits)) {
                $npwp = $digits;
            }
        }

        return ['pkp_name' => $pkpName, 'npwp' => $npwp];
    }

    /**
     * Normalize a Faktur Pajak number (Coretax 16-17 digits or classic e-Faktur 010.xxx-xx.xxxxxxxx).
     */
    public function normalizeNoFaktur(?string $raw): ?string
    {
        $trimmed = trim((string) $raw);
        if ($trimmed === '' || in_array(strtolower($trimmed), ['-', 'null', 'none', 'n/a', 'tidak ada'], true)) {
            return null;
        }

        $compact = preg_replace('/\s+/', '', $trimmed) ?? '';
        if (preg_match('/^(0[1-9]\d\.\d{3}[-\.]\d{2}[-\.]\d{8})$/', $compact, $m)) {
            return $m[1];
        }

        $digits = preg_replace('/\D+/', '', $compact) ?? '';
        if (preg_match('/^0[1-9]\d{14,15}$/', $digits)) {
            return $digits;
        }

        return $trimmed;
    }

    /**
     * Normalize a Faktur Pajak date string into DD/MM/YYYY format.
     */
    public function normalizeFakturDate(?string $raw): ?string
    {
        $trimmed = trim((string) preg_replace('/\s+/', ' ', (string) $raw));
        if ($trimmed === '' || in_array(strtolower($trimmed), ['-', 'null', 'none', 'n/a', 'tidak ada'], true)) {
            return null;
        }

        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](20\d{2})$/', $trimmed, $m)) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            $year = (int) $m[3];
            if (checkdate($month, $day, $year)) {
                return sprintf('%02d/%02d/%04d', $day, $month, $year);
            }
        }

        if (preg_match('/^(20\d{2})[\/\-](\d{1,2})[\/\-](\d{1,2})$/', $trimmed, $m)) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            $day = (int) $m[3];
            if (checkdate($month, $day, $year)) {
                return sprintf('%02d/%02d/%04d', $day, $month, $year);
            }
        }

        $monthMap = [
            'januari' => 1, 'january' => 1, 'jan' => 1,
            'februari' => 2, 'february' => 2, 'feb' => 2,
            'maret' => 3, 'march' => 3, 'mar' => 3,
            'april' => 4, 'apr' => 4,
            'mei' => 5, 'may' => 5,
            'juni' => 6, 'june' => 6, 'jun' => 6,
            'juli' => 7, 'july' => 7, 'jul' => 7,
            'agustus' => 8, 'august' => 8, 'agu' => 8, 'agt' => 8, 'aug' => 8,
            'september' => 9, 'sep' => 9, 'sept' => 9,
            'oktober' => 10, 'october' => 10, 'okt' => 10, 'oct' => 10,
            'november' => 11, 'nopember' => 11, 'nov' => 11, 'nop' => 11,
            'desember' => 12, 'december' => 12, 'des' => 12, 'dec' => 12,
        ];

        if (preg_match('/(\d{1,2})\s+([A-Za-z]+)\.?\s+(20\d{2})/', $trimmed, $m)) {
            $day = (int) $m[1];
            $month = $monthMap[strtolower($m[2])] ?? null;
            $year = (int) $m[3];
            if ($month !== null && checkdate($month, $day, $year)) {
                return sprintf('%02d/%02d/%04d', $day, $month, $year);
            }
        }

        return null;
    }

    /**
     * Extract Nomor Faktur Pajak (Coretax 16-17 digit or e-Faktur 010.xxx-xx.xxxxxxxx) and Tanggal Faktur Pajak (DD/MM/YYYY)
     * deterministically from a Faktur Pajak file's extracted PDF text.
     *
     * @param  array<string, mixed>  $fakturInfo
     * @return array{no_faktur: ?string, tgl_faktur: ?string}
     */
    public function extractFakturMetaFromInfo(array $fakturInfo): array
    {
        $text = trim((string) ($fakturInfo['text'] ?? ''));
        if ($text === '') {
            return ['no_faktur' => null, 'tgl_faktur' => null];
        }

        $noFaktur = null;

        // 1. Labeled Nomor Seri Faktur Pajak (handles both Coretax 16-17 digits and classic e-Faktur dotted format)
        if (preg_match('/(?:Kode\s+dan\s+Nomor\s+Seri\s+Faktur\s+Pajak|No\.?\s*Seri\s+Faktur\s+Pajak|Nomor\s+Faktur\s+Pajak)\s*[:=]?\s*([0-9][0-9.\-\s]{14,24}[0-9])/i', $text, $m)) {
            $candidate = $this->normalizeNoFaktur($m[1]);
            if ($candidate !== null) {
                $noFaktur = $candidate;
            }
        }

        // 2. Classic e-Faktur format (e.g. 010.008-24.12345678)
        if ($noFaktur === null && preg_match('/\b(0[1-9]\d\.\d{3}[-\.]\d{2}[-\.]\d{8})\b/', $text, $m)) {
            $noFaktur = $m[1];
        }

        // 3. Unlabeled Coretax 17-digit format (e.g. 04002600547302330 — distinct from 15/16-digit NPWP)
        if ($noFaktur === null && preg_match('/\b(0[1-9][01]0(?:2[4-9]|3[0-9])\d{11})\b/', $text, $m)) {
            $noFaktur = $m[1];
        }

        $tglFaktur = null;
        $monthsPattern = 'Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Nopember|Desember|January|February|March|May|June|July|August|October|December';

        // 1. Date right before "Ditandatangani secara elektronik" (Coretax / e-Faktur signature block)
        if (preg_match('/(.{0,260})Ditandatangani\s+secara\s+elektronik/is', $text, $sigMatch)) {
            $sigBlock = $sigMatch[1];
            if (preg_match_all('/(\d{1,2}\s+(?:'.$monthsPattern.')\s+20\d{2}|\d{1,2}[\/\-]\d{1,2}[\/\-]20\d{2})/i', $sigBlock, $dateMatches)) {
                $tglFaktur = $this->normalizeFakturDate((string) end($dateMatches[1]));
            }
        }

        // 2. City + comma + date (e.g. "KOTA BENGKALIS, 21 Desember 2026" or "JAKARTA SELATAN, 18 Desember 2026")
        if ($tglFaktur === null && preg_match_all('/[A-Z][A-Z.\s]{1,40},\s*(\d{1,2}\s+(?:'.$monthsPattern.')\s+20\d{2})/i', $text, $cityMatches)) {
            $tglFaktur = $this->normalizeFakturDate((string) end($cityMatches[1]));
        }

        // 3. Labeled "Tanggal Faktur" / "Tanggal :"
        if ($tglFaktur === null && preg_match('/Tanggal(?:\s+Faktur(?:\s+Pajak)?)?\s*[:=]?\s*(\d{1,2}\s+(?:'.$monthsPattern.')\s+20\d{2}|\d{1,2}[\/\-]\d{1,2}[\/\-]20\d{2}|20\d{2}[\/\-]\d{1,2}[\/\-]\d{1,2})/i', $text, $labelMatch)) {
            $tglFaktur = $this->normalizeFakturDate($labelMatch[1]);
        }

        // 4. Last Indonesian/English full date in the Faktur Pajak text
        if ($tglFaktur === null && preg_match_all('/\b(\d{1,2}\s+(?:'.$monthsPattern.')\s+20\d{2})\b/i', $text, $anyMatches)) {
            $tglFaktur = $this->normalizeFakturDate((string) end($anyMatches[1]));
        }

        return [
            'no_faktur' => $noFaktur,
            'tgl_faktur' => $tglFaktur,
        ];
    }

    /**
     * Download/read a Faktur Pajak URL or local path and extract its Nomor & Tanggal Faktur Pajak from PDF text.
     *
     * @return array{no_faktur: ?string, tgl_faktur: ?string}
     */
    public function extractFakturMetaFromUrl(?string $url): array
    {
        if (blank($url)) {
            return ['no_faktur' => null, 'tgl_faktur' => null];
        }

        return $this->extractFakturMetaFromInfo($this->extractFileContentInfo($url));
    }

    /**
     * Extract Harga Jual / DPP, Dasar Pengenaan Pajak (DPP Nilai Lain), and Jumlah PPN from a Faktur Pajak's PDF text.
     *
     * @param  array<string, mixed>  $fakturInfo
     * @return array{dpp: ?float, dpp_lain: ?float, ppn: ?float}
     */
    public function extractFakturAmountsFromInfo(array $fakturInfo): array
    {
        $text = trim((string) ($fakturInfo['text'] ?? ''));
        if ($text === '') {
            return ['dpp' => null, 'dpp_lain' => null, 'ppn' => null];
        }

        $dpp = null;
        if (preg_match_all('/Harga\s+Jual\s*(?:\/\s*Penggantian(?:\s*\/\s*Uang\s+Muka(?:\s*\/\s*Termin)?)?)?\s*(?!\(\s*Rp\s*\))[:=]?\s*(?:Rp\.?\s*)?(\d[\d.,]*)/i', $text, $matches)) {
            $raw = end($matches[1]);
            if (is_string($raw)) {
                $dpp = $this->parseIndonesianNumber($raw);
            }
        } elseif (preg_match('/Rp\.?\s*(\d[\d.,]*)\s*x\s*[\d.,]+/i', $text, $itemMatch)) {
            $dpp = $this->parseIndonesianNumber($itemMatch[1]);
        }

        $dppLain = null;
        if (preg_match_all('/(?:DPP\s*(?:Nilai\s*)?Lain(?:-Lain)?|Dasar\s+Pengenaan\s+Pajak(?:\s*\(\s*DPP\s*\))?)\s*[:=]?\s*(?:Rp\.?\s*)?(\d[\d.,]*)/i', $text, $matches)) {
            $raw = end($matches[1]);
            if (is_string($raw)) {
                $dppLain = $this->parseIndonesianNumber($raw);
            }
        }

        $ppn = null;
        if (preg_match_all('/Jumlah\s+PPN(?:\s*\(\s*Pajak\s+Pertambahan\s+Nilai\s*\))?\s*[:=]?\s*(?:Rp\.?\s*)?(\d[\d.,]*)/i', $text, $matches)) {
            $raw = end($matches[1]);
            if (is_string($raw)) {
                $ppn = $this->parseIndonesianNumber($raw);
            }
        } elseif (preg_match_all('/(?<![A-Z])PPN\s*(?:\(\s*1[12]\s*%\s*\)|1[12]\s*%)?\s*[:=]?\s*(?:Rp\.?\s*)?(\d[\d.,]*)/i', $text, $matches)) {
            $raw = end($matches[1]);
            if (is_string($raw)) {
                $ppn = $this->parseIndonesianNumber($raw);
            }
        }

        return ['dpp' => $dpp, 'dpp_lain' => $dppLain, 'ppn' => $ppn];
    }

    /**
     * Extract dealer's NPWP from Credit Note text, excluding Bill To distributor NPWPs.
     *
     * @param  array<string, mixed>  $cnInfo
     */
    protected function extractDealerNpwpFromCn(array $cnInfo): ?string
    {
        $text = (string) ($cnInfo['text'] ?? '');
        if (trim($text) === '') {
            return null;
        }

        if (preg_match_all('/NPWP\s*[:=]?\s*([0-9.\-\s]{15,25})/i', $text, $matches)) {
            foreach ($matches[1] as $raw) {
                $digits = preg_replace('/\D+/', '', $raw);
                if (strlen($digits) >= 15 && ! $this->isBillToNpwp($digits)) {
                    return $digits;
                }
            }
        }

        return null;
    }

    /**
     * Extract dealer name from Agreement text or filename.
     */
    public function extractDealerNameFromAgr(array $agrInfo): ?string
    {
        if (empty($agrInfo['has_file'])) {
            return null;
        }

        $text = $agrInfo['text'] ?? '';
        $filename = $agrInfo['name'] ?? '';

        // 1. Try regex on text
        if (! empty($text)) {
            if (preg_match('/(?:pihak\s*(?:kedua|ii|2)|nama\s*(?:dealer|toko|mitra|outlet)|dealer|toko|outlet|bertindak\s*(?:untuk\s*dan\s*)?atas\s*nama|bill\s*to|kepada\s*(?:yth)?)\s*[:=\-]?\s*([A-Za-z0-9\s\.\,\&\-\'\"]{3,50})/i', $text, $m)) {
                $candidate = trim(preg_replace('/\s+/', ' ', $m[1]));
                if (! preg_match('/^(?:pt\s*realme|tanggal|no|nomor|alamat|telepon|telp|pasal|pada\s*hari)/i', $candidate)) {
                    return $candidate;
                }
            }
        }

        // 2. Try regex on filename (e.g. "AGR_NEWCO_CELL.pdf" or "Agreement_NEWCO_CELL.pdf")
        if (! empty($filename)) {
            if (in_array(strtolower($filename), ['open', 'view', 'edit', 'preview', 'uc', 'download', 'file', 'document', 'index', 'show'], true)) {
                return null;
            }

            if ($dealer = $this->parseProgramFilename($filename)['dealer']) {
                return $dealer;
            }

            // Drop "(...)" codes & "Telemarketing ..." parts, e.g. "Agreement Realme CV Top - Telemarketing Big Karawang"
            $nameWithoutExt = implode(' ', $this->filenameSegments($filename));
            $clean = preg_replace('/^(?:AGR|AGREEMENT|PERJANJIAN|SURAT[\s_\-]*PERJANJIAN)[\s_\-]+/i', '', $nameWithoutExt);
            $clean = preg_replace('/^REALME\s+/i', '', trim(str_replace(['_', '-'], ' ', $clean)));

            // If filename contains program segment (e.g. "OCCEAN SPACE PROGRAM DSA..."), extract dealer part
            if (preg_match('/^(.*?)(?:\s+)(PROGRAM\b.*)$/i', $clean, $pm)) {
                $dealerPart = trim($pm[1]);
                if (strlen($dealerPart) >= 3) {
                    $clean = $dealerPart;
                }
            }

            if (strlen($clean) >= 4
                && preg_match('/[a-zA-Z]{3,}/', $clean)
                && ! self::isScannerOrGenericFilenameName($clean)
                && ! preg_match('/^(?:agr|agreement|perjanjian|doc|file|scan|img|image|foto|berkas|preview|export|open|view)[\d\s_\-]*$/i', $clean)
                && ! preg_match('/^program[\s_\-]/i', $clean)
            ) {
                return ucwords(strtolower($clean));
            }
        }

        return null;
    }

    /**
     * Words of a Credit Note line that only describes the kind of payment, not a program.
     *
     * @var list<string>
     */
    private const GENERIC_CN_DESCRIPTION_WORDS = ['MARKETING', 'SERVICE', 'SERVICES', 'FEE', 'JASA', 'BIAYA', 'PROMOSI', 'PROMOTION', 'INSENTIF', 'INCENTIVE', 'SUPPORT', 'KOMISI', 'COMMISSION'];

    /**
     * A program name read from a Credit Note, or null when it has none: empty, "-", or only a generic description such as
     * "MARKETING SERVICE FEE" (an invoice template without the program name).
     */
    public function programNameOrNull(?string $name): ?string
    {
        $name = trim((string) $name);
        $words = array_filter(explode(' ', strtoupper(preg_replace('/[^A-Za-z0-9]+/', ' ', $name))));

        if ($words === [] || array_diff($words, self::GENERIC_CN_DESCRIPTION_WORDS) === []) {
            return null;
        }

        return $name;
    }

    /**
     * Extract program name from Agreement or CN document text/filename.
     */
    public function extractProgramNameFromDoc(array $docInfo): ?string
    {
        if (empty($docInfo['has_file'])) {
            return null;
        }

        $text = $docInfo['text'] ?? '';
        $filename = $docInfo['name'] ?? '';

        // 1. Try regex on text
        if (! empty($text)) {
            if (preg_match('/(?:(?:nama\s*program|judul\s*program|perjanjian\s*program|pelaksanaan\s*program|kerjasama\s*program|perihal|klaim\s*(?:program)?)\s*[:=\-]?\s*|(?:keterangan|deskripsi|description)\s*[:=\-]\s*|(?:^|[\r\n])\s*program\s*[:=]\s*)([A-Za-z0-9\s\.\,\&\-\–\—\'\(\)\/]{3,90})/iu', $text, $m)) {
                $candidate = trim(preg_replace('/\s+/', ' ', $m[1]));
                if (! preg_match('/^(?:tanggal|no\b|nomor|pihak|pasal|pada\s*hari|realme|alamat|telepon|jumlah\b|harga\b|satuan\b|total\b|qty\b)/i', $candidate)) {
                    return $candidate;
                }
            }

            // MSI-style program name in text where "Program" appears in the middle/end (e.g. "Key Model Sell Out Program - October 2026")
            if (preg_match('/\b((?:(?:JANUARI|JANUARY|FEBRUARI|FEBRUARY|MARET|MARCH|APRIL|MEI|MAY|JUNI|JUNE|JULI|JULY|AGUSTUS|AUGUST|SEPTEMBER|OKTOBER|OCTOBER|NOVEMBER|DESEMBER|DECEMBER)\s+20\d{2}\s+)?(?:KEY\s+MODEL\s+)?(?:SELL\s*(?:OUT|THROUGH)|PRICE\s+PROTECTION|PRE[\-\s]*ORDER)[A-Za-z0-9\s\.\-\–\—\(\)\/]{0,50}?\bPROGRAM(?:\s*[\-–—]\s*(?:JANUARI|JANUARY|FEBRUARI|FEBRUARY|MARET|MARCH|APRIL|MEI|MAY|JUNI|JUNE|JULI|JULY|AGUSTUS|AUGUST|SEPTEMBER|OKTOBER|OCTOBER|NOVEMBER|DESEMBER|DECEMBER)\s+20\d{2})?)/iu', $text, $m)) {
                return trim(preg_replace('/\s+/', ' ', $m[1]));
            }

            if (preg_match('/\b(PROGRAM\s+(?:DSA|NPS|FL|REGULAR|HERO|SELL\s*OUT|SELL\s*THROUGH|KEY\s*MODEL)[A-Za-z0-9\s\.\-\(\)\/]{2,60})/i', $text, $m)) {
                return trim(preg_replace('/\s+/', ' ', $m[1]));
            }
        }

        // 2. Try regex on filename (e.g. "CN_PROGRAM_DSA_FERUARI.pdf", "Key Model Sell Out Program - October 2026.pdf", etc.)
        if (! empty($filename)) {
            if ($program = $this->parseProgramFilename($filename)['program']) {
                return $program;
            }

            $nameWithoutExt = pathinfo($filename, PATHINFO_FILENAME);
            if (preg_match('/(?:^|[^A-Za-z0-9])PROGRAM(?:$|[^A-Za-z0-9])/i', $nameWithoutExt)) {
                $clean = preg_replace('/^(?:CN|CREDIT[\s_\-]*NOTE|NOTA[\s_\-]*KREDIT|AGR|AGREEMENT|PERJANJIAN|INV|INVOICE)(?:[\s_\-]+\d{8,})?[\s_\-]+/i', '', $nameWithoutExt);
                $clean = trim((string) preg_replace('/\s+/', ' ', str_replace(['_', '-', '–', '—'], ' ', (string) $clean)));
                if (strlen($clean) >= 4 && ! preg_match('/^(?:document|file|pdf|scan)$/i', $clean)) {
                    return ucwords(strtolower($clean));
                }
            }
        }

        return null;
    }

    /**
     * Compare user inputted program name with document program name.
     */
    public function isProgramNameMatching(?string $formProg, ?string $docProg): bool
    {
        $form = trim((string) $formProg);
        $doc = trim((string) $docProg);

        if ($form === '' || $doc === '') {
            return true;
        }

        $cleanForm = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $form));
        $cleanDoc = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $doc));

        if ($cleanForm === $cleanDoc) {
            return true;
        }

        // 1. Check Year: If either has a 4-digit year (e.g. 2024, 2025, 2026)
        preg_match_all('/\b(202\d)\b/', $form, $formYears);
        preg_match_all('/\b(202\d)\b/', $doc, $docYears);
        $formYear = $formYears[1][0] ?? null;
        $docYear = $docYears[1][0] ?? null;

        if ($formYear && $docYear && $formYear !== $docYear) {
            return false;
        }
        if ($formYear && ! $docYear) {
            return false;
        }

        // 2. Check Month (Januari - Desember)
        $monthPattern = '/\b(januari|january|februari|february|maret|march|april|mei|may|juni|june|juli|july|agustus|august|september|oktober|october|november|desember|december)\b/i';
        preg_match($monthPattern, $form, $formMonthMatch);
        preg_match($monthPattern, $doc, $docMonthMatch);

        $normalizeMonth = function (?string $m): ?int {
            if (! $m) {
                return null;
            }
            $m = strtolower($m);

            return match (true) {
                str_starts_with($m, 'jan') => 1,
                str_starts_with($m, 'feb') => 2,
                str_starts_with($m, 'mar') => 3,
                str_starts_with($m, 'apr') => 4,
                str_starts_with($m, 'mei') || str_starts_with($m, 'may') => 5,
                str_starts_with($m, 'jun') => 6,
                str_starts_with($m, 'jul') => 7,
                str_starts_with($m, 'ag') || str_starts_with($m, 'au') => 8,
                str_starts_with($m, 'sep') => 9,
                str_starts_with($m, 'okt') || str_starts_with($m, 'oct') => 10,
                str_starts_with($m, 'nov') => 11,
                str_starts_with($m, 'des') || str_starts_with($m, 'dec') => 12,
                default => null,
            };
        };

        $formMonth = $normalizeMonth($formMonthMatch[1] ?? null);
        $docMonth = $normalizeMonth($docMonthMatch[1] ?? null);

        if ($formMonth !== null && $docMonth !== null && $formMonth !== $docMonth) {
            return false;
        }
        if ($formMonth !== null && $docMonth === null) {
            return false;
        }

        // 3. Check Core Program Types (e.g. DSA, NPS, REGULAR, HERO)
        $types = ['dsa', 'nps', 'fl', 'regular', 'hero', 'bundle', 'cashback'];
        foreach ($types as $t) {
            $inForm = (bool) preg_match('/\b'.$t.'\b/i', $form);
            $inDoc = (bool) preg_match('/\b'.$t.'\b/i', $doc);
            if ($inForm !== $inDoc) {
                return false;
            }
        }

        // 4. Token comparison
        $stripPunct = function (string $str): array {
            $words = preg_split('/[^a-zA-Z0-9]+/', strtolower($str), -1, PREG_SPLIT_NO_EMPTY);

            return array_values(array_filter($words, fn ($w) => ! in_array($w, ['program', 'kerjasama', 'perjanjian', 'realme'], true)));
        };

        $formTokens = $stripPunct($form);
        $docTokens = $stripPunct($doc);

        if (! empty($formTokens) && ! empty($docTokens)) {
            // If the document label only contains a month/year (e.g. "Program October 2026" from a short filename)
            // and already matched the form's year, month, and core program types above, do not reject it as a mismatch.
            $nonDateDocTokens = array_values(array_filter(
                $docTokens,
                fn (string $token): bool => ! preg_match('/^(?:202\d|januari|january|februari|february|maret|march|april|mei|may|juni|june|juli|july|agustus|august|september|oktober|october|november|desember|december)$/', $token)
            ));

            if ($nonDateDocTokens !== []) {
                $diff = array_diff($formTokens, $docTokens);
                if (! empty($diff)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Smart local heuristic document inspection when AI router is offline or for instant validation.
     */
    public function heuristicDocumentInspection(array $formData, array $filesOrUrls): array
    {
        $infos = [
            'cn' => $this->extractFileContentInfo($filesOrUrls['cn'] ?? null),
            'agr' => $this->extractFileContentInfo($filesOrUrls['agr'] ?? null),
            'faktur' => $this->extractFileContentInfo($filesOrUrls['faktur'] ?? null),
        ];

        $classifySlot = function (array $info): string {
            if (! $info['has_file']) {
                return 'none';
            }
            $haystack = strtoupper($info['name'].' '.$info['text']);

            // Deteksi jika file jelas merupakan dokumen gabungan dari namanya
            if (preg_match('/(?:cn.*(?:agr|faktur)|(?:agr|faktur).*cn|gabung|merged|all[\s_\-]*in[\s_\-]*one)/i', $info['name'])) {
                return 'merged';
            }

            $hasCnKw = (bool) preg_match('/credit[\s_\-]*note|nota[\s_\-]*kredit|potongan|incentive|\bcn[_\-\s0-9]|^cn\./i', $haystack);
            $hasAgrKw = (bool) preg_match('/agreement|perjanjian|kesepakatan|pihak[\s_\-]*pertama|\bagr[_\-\s0-9]|^agr\./i', $haystack);
            $hasFakturKw = (bool) preg_match('/faktur[\s_\-]*pajak|pengusaha[\s_\-]*kena[\s_\-]*pajak|010\.\d{3}|040\d{12,}/i', $haystack);

            if (($hasCnKw && $hasFakturKw) || ($hasCnKw && $hasAgrKw) || ($hasAgrKw && $hasFakturKw)) {
                return 'merged';
            }
            if ($hasFakturKw && ! $hasCnKw) {
                return 'faktur';
            }
            if ($hasAgrKw && ! $hasCnKw) {
                return 'agr';
            }
            if ($hasCnKw && ! $hasAgrKw) {
                return 'cn';
            }
            if ($hasCnKw) {
                return 'cn';
            }
            if ($hasAgrKw) {
                return 'agr';
            }

            return 'unknown';
        };

        $detectedTypes = [
            'cn' => $classifySlot($infos['cn']),
            'agr' => $classifySlot($infos['agr']),
            'faktur' => $classifySlot($infos['faktur']),
        ];

        $docValidation = [];
        $hasSwapped = false;
        $hasInvalid = false;
        $hasMerged = false;
        $swapDetails = [];
        $mergedDetails = [];

        // Deteksi file yang sama diunggah ke slot berbeda (dokumen digabung atau diunggah ganda)
        $isCnAgrSame = ($infos['cn']['has_file'] && $infos['agr']['has_file']) && (
            (! empty($infos['cn']['name']) && $infos['cn']['name'] === $infos['agr']['name']) ||
            (! empty($infos['cn']['hash']) && $infos['cn']['hash'] === $infos['agr']['hash'])
        );
        $isCnTaxSame = ($infos['cn']['has_file'] && $infos['faktur']['has_file']) && (
            (! empty($infos['cn']['name']) && $infos['cn']['name'] === $infos['faktur']['name']) ||
            (! empty($infos['cn']['hash']) && $infos['cn']['hash'] === $infos['faktur']['hash'])
        );
        $isAgrTaxSame = ($infos['agr']['has_file'] && $infos['faktur']['has_file']) && (
            (! empty($infos['agr']['name']) && $infos['agr']['name'] === $infos['faktur']['name']) ||
            (! empty($infos['agr']['hash']) && $infos['agr']['hash'] === $infos['faktur']['hash'])
        );

        // Validate CN slot
        if (! $infos['cn']['has_file']) {
            $docValidation['cn'] = ['status' => 'empty', 'actual_type' => 'none', 'message' => 'Dokumen Credit Note belum diunggah.'];
        } elseif ($isCnAgrSame) {
            $docValidation['cn'] = ['status' => 'invalid', 'actual_type' => 'merged', 'message' => 'File Credit Note dan Agreement sama persis. Dokumen tidak boleh digabung dalam satu file! Harap pisahkan file CN dan Agreement.'];
            $hasInvalid = true;
            $hasMerged = true;
            $mergedDetails[] = 'CN & AGR';
        } elseif ($isCnTaxSame) {
            $docValidation['cn'] = ['status' => 'invalid', 'actual_type' => 'merged', 'message' => 'File Credit Note dan Faktur Pajak sama persis. Dokumen tidak boleh digabung dalam satu file!'];
            $hasInvalid = true;
            $hasMerged = true;
            $mergedDetails[] = 'CN & FAKTUR';
        } elseif ($detectedTypes['cn'] === 'merged') {
            $docValidation['cn'] = ['status' => 'invalid', 'actual_type' => 'merged', 'message' => 'Dokumen terdeteksi digabung dalam satu file. Dokumen tidak boleh digabung! Slot Credit Note khusus untuk dokumen Credit Note saja.'];
            $hasInvalid = true;
            $hasMerged = true;
            $mergedDetails[] = 'CN';
        } elseif ($detectedTypes['cn'] === 'agr') {
            $docValidation['cn'] = ['status' => 'swapped', 'actual_type' => 'agr', 'message' => 'File di slot Credit Note terdeteksi sebagai Dokumen Agreement (Tertukar)!'];
            $hasSwapped = true;
            $swapDetails[] = 'CN (AGR)';
        } elseif ($detectedTypes['cn'] === 'faktur') {
            $docValidation['cn'] = ['status' => 'swapped', 'actual_type' => 'faktur', 'message' => 'File di slot Credit Note terdeteksi sebagai Faktur Pajak (Tertukar)!'];
            $hasSwapped = true;
            $swapDetails[] = 'CN (FAKTUR)';
        } else {
            $docValidation['cn'] = ['status' => 'valid', 'actual_type' => 'cn', 'message' => 'Dokumen Credit Note terverifikasi.'];
        }

        // Validate AGR slot
        if (! $infos['agr']['has_file']) {
            $docValidation['agr'] = ['status' => 'empty', 'actual_type' => 'none', 'message' => 'Dokumen Agreement belum diunggah.'];
        } elseif ($isCnAgrSame) {
            $docValidation['agr'] = ['status' => 'invalid', 'actual_type' => 'merged', 'message' => 'File Agreement dan Credit Note sama persis. Dokumen tidak boleh digabung dalam satu file! Harap pisahkan file Agreement dan CN.'];
            $hasInvalid = true;
            $hasMerged = true;
        } elseif ($isAgrTaxSame) {
            $docValidation['agr'] = ['status' => 'invalid', 'actual_type' => 'merged', 'message' => 'File Agreement dan Faktur Pajak sama persis. Dokumen tidak boleh digabung dalam satu file!'];
            $hasInvalid = true;
            $hasMerged = true;
            $mergedDetails[] = 'AGR & FAKTUR';
        } elseif ($detectedTypes['agr'] === 'merged') {
            $docValidation['agr'] = ['status' => 'invalid', 'actual_type' => 'merged', 'message' => 'Dokumen terdeteksi digabung dalam satu file. Dokumen tidak boleh digabung! Slot Agreement khusus untuk dokumen Agreement saja.'];
            $hasInvalid = true;
            $hasMerged = true;
            $mergedDetails[] = 'AGR';
        } elseif ($detectedTypes['agr'] === 'cn') {
            $docValidation['agr'] = ['status' => 'swapped', 'actual_type' => 'cn', 'message' => 'File di slot Agreement terdeteksi sebagai Dokumen Credit Note (Tertukar)!'];
            $hasSwapped = true;
            $swapDetails[] = 'AGR (CN)';
        } elseif ($detectedTypes['agr'] === 'faktur') {
            $docValidation['agr'] = ['status' => 'swapped', 'actual_type' => 'faktur', 'message' => 'File di slot Agreement terdeteksi sebagai Faktur Pajak (Tertukar)!'];
            $hasSwapped = true;
            $swapDetails[] = 'AGR (FAKTUR)';
        } else {
            $docValidation['agr'] = ['status' => 'valid', 'actual_type' => 'agr', 'message' => 'Dokumen Agreement terverifikasi.'];
        }

        // Validate Faktur slot
        if (! $infos['faktur']['has_file']) {
            $docValidation['faktur'] = ['status' => 'empty', 'actual_type' => 'none', 'message' => 'Faktur Pajak tidak diunggah.'];
        } elseif ($isCnTaxSame || $isAgrTaxSame) {
            $docValidation['faktur'] = ['status' => 'invalid', 'actual_type' => 'merged', 'message' => 'File Faktur Pajak sama dengan file dokumen lain. Dokumen tidak boleh digabung!'];
            $hasInvalid = true;
            $hasMerged = true;
        } elseif ($detectedTypes['faktur'] === 'merged') {
            $docValidation['faktur'] = ['status' => 'invalid', 'actual_type' => 'merged', 'message' => 'Dokumen terdeteksi digabung dalam satu file. Dokumen tidak boleh digabung! Slot Faktur khusus Faktur Pajak saja.'];
            $hasInvalid = true;
            $hasMerged = true;
            $mergedDetails[] = 'FAKTUR';
        } elseif ($detectedTypes['faktur'] === 'cn') {
            $docValidation['faktur'] = ['status' => 'swapped', 'actual_type' => 'cn', 'message' => 'File di slot Faktur terdeteksi sebagai Credit Note (Tertukar)!'];
            $hasSwapped = true;
            $swapDetails[] = 'FAKTUR (CN)';
        } elseif ($detectedTypes['faktur'] === 'agr') {
            $docValidation['faktur'] = ['status' => 'swapped', 'actual_type' => 'agr', 'message' => 'File di slot Faktur terdeteksi sebagai Agreement (Tertukar)!'];
            $hasSwapped = true;
            $swapDetails[] = 'FAKTUR (AGR)';
        } else {
            $docValidation['faktur'] = ['status' => 'valid', 'actual_type' => 'faktur', 'message' => 'Dokumen Faktur Pajak terverifikasi.'];
        }

        // Extract financial numbers if available in CN text
        $dpp = null;
        $ppn = 0.0;
        $nilaiPph = null;
        $netPay = null;
        $noFaktur = null;
        $tglFaktur = null;

        $cnText = $infos['cn']['text'];
        $dpp = $this->amountAfterLabel($cnText, 'DPP|DASARPENGENAANPAJAK|SUBTOTAL|HARGAJUAL');
        $ppn = $this->amountAfterLabel($cnText, 'PPN|PAJAKPERTAMBAHANNILAI') ?? 0.0;
        $nilaiPph = $this->amountAfterLabel($cnText, 'PPH|PAJAKPENGHASILAN');
        if ($nilaiPph === null && preg_match('/(?:PPN|PPH)\s*2\s*%\s*[:=]?\s*(?:RP\.?)?(\d[\d.,]*)/i', $cnText, $m)) {
            $nilaiPph = (float) str_replace(['.', ','], ['', '.'], $m[1]);
        }
        $netPay = $this->amountAfterLabel($cnText, 'NETPAY|TOTALBAYAR|DITERIMA|TOTAL');

        $fakturMeta = $infos['faktur']['has_file']
            ? $this->extractFakturMetaFromInfo($infos['faktur'])
            : ['no_faktur' => null, 'tgl_faktur' => null];
        $noFaktur = $fakturMeta['no_faktur'];
        $tglFaktur = $fakturMeta['tgl_faktur'];

        if ($noFaktur === null && $cnText !== '') {
            $cnMeta = $this->extractFakturMetaFromInfo(['text' => $cnText]);
            $noFaktur = $cnMeta['no_faktur'];
        }

        $fakturAmounts = (! $hasSwapped && ! $hasMerged && $infos['faktur']['has_file'])
            ? $this->extractFakturAmountsFromInfo($infos['faktur'])
            : ['dpp' => null, 'dpp_lain' => null, 'ppn' => null];

        $isPkp = (! empty($formData['is_pkp'])) || ($ppn > 0) || (! empty($noFaktur));
        $missing = [];
        if (! $infos['cn']['has_file']) {
            $missing[] = 'CN';
        }
        if (! $infos['agr']['has_file']) {
            $missing[] = 'AGR';
        }
        if ($isPkp && ! $infos['faktur']['has_file']) {
            $missing[] = 'FAKTUR';
        }

        $hasSignature = isset($formData['has_signature']) ? (bool) $formData['has_signature'] : true;
        if (! empty($formData['note_pph']) && str_contains(strtoupper((string) $formData['note_pph']), 'TTD')) {
            $hasSignature = false;
        }

        if ($hasMerged) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = 'DOKUMEN DIGABUNG ('.implode(', ', array_unique($mergedDetails)).')';
            $keterangan = 'Dokumen tidak boleh digabung dalam satu file. Dokumen Credit Note, Agreement, dan Faktur Pajak wajib diunggah terpisah ke kolom masing-masing.';
        } elseif ($hasSwapped) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = 'DOKUMEN TERTUKAR ('.implode(', ', $swapDetails).')';
            $keterangan = 'Dokumen tertukar posisi upload. Harap perbaiki posisi slot Credit Note dan Agreement.';
        } elseif (! $hasSignature) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = empty($missing) ? 'TTD BELUM ADA' : 'TTD & '.implode(' & ', $missing).' BELUM ADA';
            $keterangan = 'Dokumen Credit Note / Invoice belum ditandatangani oleh pihak dealer.';
        } elseif (! empty($missing)) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = implode(' & ', $missing).' BELUM ADA';
            $keterangan = 'Dokumen belum lengkap ('.$cekDokumen.').';
        } else {
            $statusPurchase = 'BISA DI POTONG';
            $cekDokumen = 'LENGKAP';
            $keterangan = $isPkp
                ? 'Dokumen Credit Note dan Faktur Pajak lengkap dan terverifikasi.'
                : 'Dokumen Credit Note lengkap untuk dealer Non PKP dan siap diproses potong.';
        }

        $extractedDealerName = $this->extractDealerNameFromCn($infos['cn']);
        $dealerMismatch = false;
        $extractedCnProgram = $this->programNameOrNull($this->extractProgramNameFromDoc($infos['cn']));
        $cnProgramMismatch = false;

        $inputDealer = trim((string) ($formData['dealer_name'] ?? ''));
        $inputProgram = trim((string) ($formData['program_name'] ?? ''));

        // Check Credit Note Dealer & Program Mismatch
        if (! $hasSwapped && ! $hasMerged && $infos['cn']['has_file']) {
            if ($extractedDealerName && $inputDealer !== '' && $inputDealer !== '-') {
                if (! $this->isDealerNameMatching($inputDealer, $extractedDealerName)) {
                    $dealerMismatch = true;
                    $hasInvalid = true;
                }
            }

            if ($extractedCnProgram && $inputProgram !== '') {
                if (! $this->isProgramNameMatching($inputProgram, $extractedCnProgram)) {
                    $cnProgramMismatch = true;
                    $hasInvalid = true;
                }
            }

            if ($dealerMismatch && $cnProgramMismatch) {
                $docValidation['cn'] = [
                    'status' => 'invalid',
                    'actual_type' => 'cn',
                    'message' => "Nama dealer ('{$extractedDealerName}') dan program ('{$extractedCnProgram}') di dokumen berbeda dengan isian formulir (Dealer: '{$inputDealer}', Program: '{$inputProgram}').",
                ];
                $statusPurchase = 'BELUM BISA POTONG';
                $cekDokumen = 'DEALER & PROGRAM TIDAK SESUAI (CN)';
                $keterangan = "Nama dealer dan program pada dokumen Credit Note tidak sesuai dengan isian formulir (Dealer: '{$extractedDealerName}' vs '{$inputDealer}', Program: '{$extractedCnProgram}' vs '{$inputProgram}'). Harap sesuaikan dokumen Credit Note atau pilihan formulir.";
            } elseif ($dealerMismatch) {
                $docValidation['cn'] = [
                    'status' => 'invalid',
                    'actual_type' => 'cn',
                    'message' => "Nama dealer di dokumen ('{$extractedDealerName}') berbeda dengan isian formulir ('{$inputDealer}').",
                ];
                $statusPurchase = 'BELUM BISA POTONG';
                $cekDokumen = 'NAMA DEALER TIDAK SESUAI (CN)';
                $keterangan = "Nama dealer di formulir ('{$inputDealer}') berbeda dengan nama dealer pada dokumen Credit Note ('{$extractedDealerName}'). Harap sesuaikan atau isi '-' agar otomatis diambil dari dokumen.";
            } elseif ($cnProgramMismatch) {
                $docValidation['cn'] = [
                    'status' => 'invalid',
                    'actual_type' => 'cn',
                    'message' => "Nama program di dokumen Credit Note ('{$extractedCnProgram}') berbeda dengan program yang dipilih ('{$inputProgram}').",
                ];
                $statusPurchase = 'BELUM BISA POTONG';
                $cekDokumen = 'NAMA PROGRAM TIDAK SESUAI (CN)';
                $keterangan = "Nama program di formulir ('{$inputProgram}') berbeda dengan nama program pada dokumen Credit Note ('{$extractedCnProgram}'). Harap sesuaikan dokumen Credit Note atau program yang dipilih.";
            }
        }

        // Agreement Dealer & Program analysis
        $extractedAgrDealer = $this->extractDealerNameFromAgr($infos['agr']);
        $agrDealerMismatch = false;

        $extractedAgrProgram = $this->extractProgramNameFromDoc($infos['agr']);
        $agrProgramMismatch = false;

        // Check Agreement Dealer & Program Mismatch
        if (! $hasSwapped && ! $hasMerged && $infos['agr']['has_file']) {
            $effectiveDealer = ($inputDealer !== '' && $inputDealer !== '-') ? $inputDealer : $extractedDealerName;
            if ($extractedAgrDealer && $effectiveDealer && ! $this->isDealerNameMatching($effectiveDealer, $extractedAgrDealer)) {
                $agrDealerMismatch = true;
                $hasInvalid = true;
            }

            if ($extractedAgrProgram && $inputProgram !== '') {
                if (! $this->isProgramNameMatching($inputProgram, $extractedAgrProgram)) {
                    $agrProgramMismatch = true;
                    $hasInvalid = true;
                }
            }

            if ($agrDealerMismatch && $agrProgramMismatch) {
                $docValidation['agr'] = [
                    'status' => 'invalid',
                    'actual_type' => 'agr',
                    'message' => "Nama dealer ('{$extractedAgrDealer}') dan program ('{$extractedAgrProgram}') pada dokumen Agreement berbeda dengan data pengajuan.",
                ];
                $statusPurchase = 'BELUM BISA POTONG';
                $cekDokumen = 'DEALER & PROGRAM TIDAK SESUAI (AGR)';
                $keterangan = 'Nama dealer dan program pada dokumen Agreement tidak sesuai dengan formulir.';
            } elseif ($agrDealerMismatch) {
                $docValidation['agr'] = [
                    'status' => 'invalid',
                    'actual_type' => 'agr',
                    'message' => "Nama dealer pada Agreement ('{$extractedAgrDealer}') berbeda dengan nama dealer yang diajukan ('{$effectiveDealer}').",
                ];
                $statusPurchase = 'BELUM BISA POTONG';
                $cekDokumen = 'NAMA DEALER TIDAK SESUAI (AGR)';
                $keterangan = "Nama dealer di formulir ('{$effectiveDealer}') berbeda dengan nama dealer pada dokumen Agreement ('{$extractedAgrDealer}'). Harap sesuaikan dokumen Agreement Anda.";
            } elseif ($agrProgramMismatch) {
                $docValidation['agr'] = [
                    'status' => 'invalid',
                    'actual_type' => 'agr',
                    'message' => "Nama program pada Agreement ('{$extractedAgrProgram}') berbeda dengan program yang dipilih ('{$inputProgram}').",
                ];
                $statusPurchase = 'BELUM BISA POTONG';
                $cekDokumen = 'NAMA PROGRAM TIDAK SESUAI (AGR)';
                $keterangan = "Nama program di formulir ('{$inputProgram}') berbeda dengan nama program pada dokumen Agreement ('{$extractedAgrProgram}'). Harap sesuaikan dokumen Agreement Anda.";
            }
        }

        return [
            'has_invalid' => $hasInvalid,
            'has_swapped' => $hasSwapped,
            'has_merged' => $hasMerged,
            'is_clean' => (! $hasSwapped && ! $hasInvalid && ! $hasMerged && ! $dealerMismatch && ! $cnProgramMismatch && ! $agrDealerMismatch && ! $agrProgramMismatch && $hasSignature),
            'cek_dokumen' => $cekDokumen,
            'status_potong_purchase' => $statusPurchase,
            'keterangan' => $keterangan,
            'dealer_name' => $extractedDealerName ?: $extractedAgrDealer,
            'dealer_mismatch' => $dealerMismatch,
            'cn_program_name' => $extractedCnProgram,
            'cn_program_mismatch' => $cnProgramMismatch,
            'agr_dealer_name' => $extractedAgrDealer,
            'agr_dealer_mismatch' => $agrDealerMismatch,
            'agr_program_name' => $extractedAgrProgram,
            'agr_program_mismatch' => $agrProgramMismatch,
            'is_complete' => ($statusPurchase === 'BISA DI POTONG'),
            'dpp' => $dpp,
            'dpp_lain' => 0.0,
            'ppn' => $ppn,
            'nilai_pph' => $nilaiPph,
            'net_pay' => $netPay,
            'incentive' => $dpp !== null ? ($isPkp ? round($dpp + $ppn) : round($dpp * 1.11, -3)) : null,
            'no_faktur' => $noFaktur,
            'tgl_faktur' => $tglFaktur,
            'faktur_dpp' => $fakturAmounts['dpp'],
            'faktur_dpp_lain' => $fakturAmounts['dpp_lain'],
            'faktur_ppn' => $fakturAmounts['ppn'],
            'has_stamp' => true,
            'has_signature' => $hasSignature,
            'has_npwp' => true,
            'note_pph' => $hasSignature ? 'ok' : 'TTD?',
            'doc_validation' => $docValidation,
        ];
    }

    /**
     * Comprehensive inspection of document files or URLs with AI vision & smart fallback.
     *
     * @param  array  $formData  Form values (dealer_name, program_name, id_real, region, sales_name, whatsapp, is_pkp, is_pkp_master: PKP status from Master Dealer or null)
     * @param  array  $filesOrUrls  Slot mapping ('cn' => ..., 'agr' => ..., 'faktur' => ...)
     * @return array{
     *     success: bool,
     *     is_clean: bool,
     *     has_swapped: bool,
     *     has_invalid: bool,
     *     swap_details: array,
     *     cek_dokumen: string,
     *     status_potong_purchase: string,
     *     keterangan: string,
     *     doc_validation: array,
     *     financial: array,
     *     audit: array,
     *     raw_analysis: array
     * }
     */
    public function inspectDocumentFiles(array $formData, array $filesOrUrls): array
    {
        // Agreement diambil dari data master, jadi tidak ikut dianalisis (tidak dikirim ke AI & tidak dicek kelengkapan/kesesuaiannya)
        unset($filesOrUrls['agr']);

        $config = $this->getConfig();
        $cnDataUri = $this->fileOrUrlToDataUri($filesOrUrls['cn'] ?? null);
        $taxDataUri = $this->fileOrUrlToDataUri($filesOrUrls['faktur'] ?? null);

        $hasDoc = function ($val): bool {
            if (empty($val)) {
                return false;
            }
            if ($val instanceof UploadedFile) {
                return $val->isValid();
            }
            if (is_string($val)) {
                $trimmed = trim($val);

                return $trimmed !== '' && $trimmed !== '-' && (
                    str_starts_with($trimmed, 'http://') ||
                    str_starts_with($trimmed, 'https://') ||
                    str_starts_with($trimmed, '/storage/') ||
                    str_starts_with($trimmed, 'storage/') ||
                    str_starts_with($trimmed, 'data:')
                );
            }

            return false;
        };

        $slotHasUrl = [
            'cn' => $hasDoc($filesOrUrls['cn'] ?? null),
            'faktur' => $hasDoc($filesOrUrls['faktur'] ?? null),
        ];

        $cnSample = $cnDataUri !== null && str_contains($cnDataUri, ',')
            ? (string) base64_decode(substr($cnDataUri, strpos($cnDataUri, ',') + 1, 1024), true)
            : '';
        $hasIdenticalCnAndFaktur = $cnDataUri !== null
            && $taxDataUri !== null
            && trim($cnSample, "\0") !== ''
            && sha1($cnDataUri) === sha1($taxDataUri);

        $parsed = null;

        $isMsi = $this->isMsi();
        $selectedPrograms = $isMsi
            ? array_values(array_unique(array_filter(array_map(
                static fn (mixed $v): string => trim((string) $v),
                (array) ($formData['program_names'] ?? [])
            ), static fn (string $v): bool => $v !== '')))
            : [];
        $autoDetectPrograms = $isMsi && ! empty($formData['auto_detect_programs']);
        if ($isMsi && $selectedPrograms === [] && ! $autoDetectPrograms && trim((string) ($formData['program_name'] ?? '')) !== '') {
            $selectedPrograms = [trim((string) $formData['program_name'])];
        }

        // Raw unmodified DomPDF invoice generated by our own system (zero images, zero PDF signatures/annotations, single EOF)
        // cannot physically carry a wet signature or stamp.
        $cnBytes = $slotHasUrl['cn'] ? $this->decodeDataUriBytes($cnDataUri) : null;
        $isRawUnsignedSystemPdf = $cnBytes !== null && $this->isUnsignedSystemGeneratedPdf($cnBytes);

        // Try AI Vision Router if API key is configured
        $aiAttempted = false;
        if (! empty($config['api_key'])) {
            $aiAttempted = true;
            try {
                $userPayload = [
                    'id_real' => $formData['id_real'] ?? '-',
                    'dealer_name' => $formData['dealer_name'] ?? '-',
                    'program_name' => $formData['program_name'] ?? '-',
                    'sales_name' => $formData['sales_name'] ?? '-',
                    'status_pajak' => ($formData['is_pkp_master'] ?? ! empty($formData['is_pkp'])) ? 'PKP' : 'NON PKP',
                    'has_cn_file' => $slotHasUrl['cn'],
                    'has_faktur_file' => $slotHasUrl['faktur'],
                ];
                if ($isMsi) {
                    if ($autoDetectPrograms) {
                        $userPayload['auto_detect_programs'] = true;
                    }
                    if ($selectedPrograms !== []) {
                        $userPayload['program_names'] = $selectedPrograms;
                    }
                }
                if (! empty($formData['npwp_type'])) {
                    $userPayload['jenis_npwp'] = trim((string) $formData['npwp_type']);
                }
                if (! empty($formData['npwp_name'])) {
                    $userPayload['nama_npwp'] = trim((string) $formData['npwp_name']);
                }
                if (! empty($formData['npwp'])) {
                    $userPayload['npwp'] = trim((string) $formData['npwp']);
                }

                $userParts = [
                    [
                        'type' => 'text',
                        'text' => json_encode($userPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ],
                ];

                if ($cnDataUri) {
                    $userParts[] = ['type' => 'text', 'text' => '--- LAMPIRAN DOKUMEN CREDIT NOTE (CN) ---'];
                    $userParts[] = ['type' => 'image_url', 'image_url' => ['url' => $cnDataUri]];
                }
                if ($taxDataUri) {
                    $userParts[] = ['type' => 'text', 'text' => '--- LAMPIRAN DOKUMEN FAKTUR PAJAK ---'];
                    $userParts[] = ['type' => 'image_url', 'image_url' => ['url' => $taxDataUri]];
                }

                $systemPrompt = $this->getSystemPrompt($isMsi);
                $payload = [
                    'model' => $config['model'] ?: 'ag/gemini-3.7-flash-low',
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userParts],
                    ],
                    'stream' => false,
                    'temperature' => 0.1,
                ];

                // Hasil AI untuk dokumen & isian yang sama dipakai ulang (cek saat Kirim lalu simpan = 1x panggilan AI)
                $cacheKey = 'doc_inspection:'.sha1(json_encode([$payload['model'], sha1($systemPrompt), array_map(
                    fn (array $part) => $part['type'] === 'image_url' ? sha1($part['image_url']['url']) : $part['text'],
                    $userParts
                )]));
                $parsed = Cache::get($cacheKey);

                // Bila model utama error di AI router (mis. HTTP 404/503 dari penyedianya), coba ulang singkat pada error sementara lalu lanjut model cadangan
                foreach (is_array($parsed) ? [] : $this->inspectionModels($payload['model']) as $model) {
                    $maxAttempts = 2;
                    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                        try {
                            $response = Http::withoutVerifying()
                                ->withToken($config['api_key'])
                                ->timeout(45)
                                ->post("{$config['base_url']}/chat/completions", [...$payload, 'model' => $model]);
                        } catch (\Throwable $httpEx) {
                            Log::warning("AI vision call with {$model} failed on attempt {$attempt}: {$httpEx->getMessage()}");
                            if ($attempt < $maxAttempts) {
                                usleep(300_000);

                                continue;
                            }

                            break;
                        }

                        if (! $response->successful()) {
                            $status = $response->status();
                            Log::warning("AI vision call with {$model} returned HTTP {$status}.");
                            $isTransient = $status === 429 || $status >= 500;
                            if ($isTransient && $attempt < $maxAttempts) {
                                usleep(300_000);

                                continue;
                            }

                            break;
                        }

                        try {
                            $parsed = $this->parseJsonResponse((string) $response->json('choices.0.message.content'));
                        } catch (Exception $e) {
                            Log::warning("AI vision call with {$model} returned an unreadable answer.");

                            break;
                        }

                        Cache::put($cacheKey, $parsed, now()->addMinutes(self::INSPECTION_CACHE_MINUTES));

                        break 2;
                    }
                }

                if (! is_array($parsed)) {
                    Log::warning('AI vision unavailable, using heuristic fallback.');
                }
            } catch (\Throwable $e) {
                Log::info('AI vision call failed, using heuristic fallback: '.$e->getMessage());
            }
        }

        // Fallback to intelligent local heuristics if AI call didn't yield valid parsed result
        $usedHeuristic = false;
        if (! is_array($parsed)) {
            $parsed = $this->heuristicDocumentInspection($formData, $filesOrUrls);
            $usedHeuristic = true;
        }

        // Process financial numbers
        $dpp = isset($parsed['dpp']) && is_numeric($parsed['dpp']) ? (float) $parsed['dpp'] : ($formData['dpp'] ?? null);
        $dppLain = isset($parsed['dpp_lain']) && is_numeric($parsed['dpp_lain']) ? (float) $parsed['dpp_lain'] : ($formData['dpp_lain'] ?? 0.0);
        $ppn = isset($parsed['ppn']) && is_numeric($parsed['ppn']) ? (float) $parsed['ppn'] : ($formData['ppn'] ?? 0.0);
        $nilaiPph = isset($parsed['nilai_pph']) && is_numeric($parsed['nilai_pph']) ? (float) $parsed['nilai_pph'] : ($formData['nilai_pph'] ?? null);
        $netPay = isset($parsed['net_pay']) && is_numeric($parsed['net_pay']) ? (float) $parsed['net_pay'] : ($formData['net_pay'] ?? null);

        // Koreksi bila AI salah mengambil DPP Nilai Lain (misal 891.892) sebagai DPP utama
        if ($dpp !== null && ! empty($formData['dpp'])) {
            $formDpp = (float) $formData['dpp'];
            if ($formDpp > $dpp && abs($dpp - round($formDpp * (11 / 12))) <= 10) {
                if ($dppLain === 0.0) {
                    $dppLain = $dpp;
                }
                $dpp = $formDpp;
            }
        }

        // Koreksi bila AI menghitung Net Pay dengan rumus salah (DPP Nilai Lain + PPN = 891.892 + 107.027 = 998.919)
        // Padahal Net Pay sesungguhnya adalah DPP + PPN - PPh = 972.973 + 107.027 - 19.459 = 1.060.541
        if ($netPay !== null && ! empty($formData['net_pay'])) {
            $expectedFormNet = (float) $formData['net_pay'];
            $calculatedWithDppLain = ($dppLain > 0 ? $dppLain : $dpp) + $ppn;
            if (abs($netPay - $calculatedWithDppLain) <= 5.0 && abs($expectedFormNet - $netPay) > 10.0) {
                $expectedProperNet = round(($dpp ?? 0) + $ppn - ($nilaiPph ?? 0), 2);
                if (abs($expectedFormNet - $expectedProperNet) <= 10.0) {
                    $netPay = $expectedFormNet;
                }
            }
        }

        $cnContentInfo = $slotHasUrl['cn'] ? $this->extractFileContentInfo($filesOrUrls['cn'] ?? null) : ['name' => '', 'text' => ''];
        $hasPpn = ! empty($ppn) && (float) $ppn > 0;
        $hasFaktur = (! empty($parsed['no_faktur']) && trim((string) $parsed['no_faktur']) !== '-') || $slotHasUrl['faktur'];
        // Jenis NPWP di Master Dealer menentukan wajib/tidaknya Faktur Pajak; tanpa data master, status PKP ditebak dari dokumen
        $isPkp = $formData['is_pkp_master'] ?? ($hasPpn || $hasFaktur || (! empty($formData['is_pkp'])));
        // Khusus PT MSI: invoice REFUND / PPN Rp 0 tidak wajib Faktur Pajak walaupun dealer berstatus PKP di Master Dealer
        $isMsiNoFaktur = $isMsi && $this->isMsiNoFakturInvoice(
            $cnContentInfo,
            $formData,
            $dpp,
            $dppLain,
            $ppn,
            $nilaiPph,
            $netPay,
            (bool) $slotHasUrl['cn'],
            (bool) $slotHasUrl['faktur'],
        );
        $requiresFaktur = $isPkp && ! $isMsiNoFaktur;

        $incentive = isset($parsed['incentive']) && is_numeric($parsed['incentive']) ? (float) $parsed['incentive'] : ($formData['incentive'] ?? null);
        if ($isMsiNoFaktur && $netPay !== null && $netPay > 0) {
            $incentive ??= $netPay;
        } elseif ($dpp !== null && ($incentive === null || abs($incentive - $dpp) < 0.01)) {
            if ($hasPpn) {
                $incentive = (float) round($dpp + $ppn);
            } else {
                $gross = round($dpp * 1.11);
                $incentive = (abs($gross - round($gross, -3)) <= 15) ? (float) round($gross, -3) : (float) $gross;
            }
        } elseif ($incentive === null && $dpp !== null) {
            $incentive = $dpp;
        }

        if ($netPay === null && $dpp !== null) {
            $netPay = round($dpp + ($ppn ?? 0) - ($nilaiPph ?? 0), 2);
        }

        $noFaktur = $this->normalizeNoFaktur(isset($parsed['no_faktur']) ? (string) $parsed['no_faktur'] : null)
            ?? $this->normalizeNoFaktur(isset($formData['no_faktur']) ? (string) $formData['no_faktur'] : null);
        $tglFaktur = $this->normalizeFakturDate(isset($parsed['tgl_faktur']) ? (string) $parsed['tgl_faktur'] : null)
            ?? $this->normalizeFakturDate(isset($formData['tgl_faktur']) ? (string) $formData['tgl_faktur'] : null);

        $fakturDpp = isset($parsed['faktur_dpp']) && is_numeric($parsed['faktur_dpp']) ? (float) $parsed['faktur_dpp'] : null;
        $fakturDppLain = isset($parsed['faktur_dpp_lain']) && is_numeric($parsed['faktur_dpp_lain']) ? (float) $parsed['faktur_dpp_lain'] : null;
        $fakturPpn = isset($parsed['faktur_ppn']) && is_numeric($parsed['faktur_ppn']) ? (float) $parsed['faktur_ppn'] : null;
        $fakturContentInfo = null;

        // Process doc_validation slot mapping
        $docValidation = [];
        $rawDocVal = $parsed['doc_validation'] ?? [];
        foreach (['cn', 'faktur'] as $slot) {
            if (! $slotHasUrl[$slot]) {
                $docValidation[$slot] = [
                    'status' => 'empty',
                    'actual_type' => ($slot === 'faktur' && $isMsiNoFaktur) ? 'not_required' : 'none',
                    'message' => ($slot === 'faktur' && ! $requiresFaktur)
                        ? ($isMsiNoFaktur ? 'Faktur Pajak tidak wajib untuk invoice REFUND / PPN Rp 0' : 'Faktur Pajak tidak wajib untuk Non-PKP')
                        : 'Dokumen belum diunggah',
                ];

                continue;
            }

            if (isset($rawDocVal[$slot]) && is_array($rawDocVal[$slot])) {
                $status = in_array($rawDocVal[$slot]['status'] ?? '', ['valid', 'swapped', 'invalid', 'empty'], true)
                    ? $rawDocVal[$slot]['status']
                    : 'valid';
                $docValidation[$slot] = [
                    'status' => $status,
                    'actual_type' => (string) ($rawDocVal[$slot]['actual_type'] ?? $slot),
                    'message' => (string) ($rawDocVal[$slot]['message'] ?? 'Dokumen diunggah'),
                ];
            } else {
                $docValidation[$slot] = [
                    'status' => 'valid',
                    'actual_type' => $slot,
                    'message' => 'Dokumen diunggah',
                ];
            }
        }

        if ($hasIdenticalCnAndFaktur) {
            $parsed['has_merged'] = true;
            $docValidation['cn'] = [
                'status' => 'invalid',
                'actual_type' => 'merged',
                'message' => 'File Credit Note dan Faktur Pajak sama persis (digabung). Harap pisahkan dan unggah masing-masing dokumen di kolomnya.',
            ];
            $docValidation['faktur'] = [
                'status' => 'invalid',
                'actual_type' => 'merged',
                'message' => 'File Credit Note dan Faktur Pajak sama persis (digabung). Harap pisahkan dan unggah masing-masing dokumen di kolomnya.',
            ];
        }

        $hasSwapped = false;
        $hasInvalid = false;
        $swapDetails = [];
        $invalidDetails = [];

        foreach ($docValidation as $slot => $info) {
            if (! empty($slotHasUrl[$slot])) {
                if (($info['status'] ?? '') === 'swapped') {
                    $hasSwapped = true;
                    $swapDetails[$slot] = strtoupper($info['actual_type'] ?? '');
                } elseif (($info['status'] ?? '') === 'invalid') {
                    $hasInvalid = true;
                    $invalidDetails[] = strtoupper($slot);
                }
            }
        }

        $missingDocs = [];
        if (! $slotHasUrl['cn']) {
            $missingDocs[] = 'CN';
        }
        if ($requiresFaktur && ! $slotHasUrl['faktur']) {
            $missingDocs[] = 'FAKTUR';
        }

        if ($hasSwapped) {
            $statusPurchase = 'BELUM BISA POTONG';
            $swapLabels = [];
            foreach ($swapDetails as $k => $v) {
                $swapLabels[] = strtoupper($k).' ('.$v.')';
            }
            $cekDokumen = 'DOKUMEN TERTUKAR ('.implode(', ', $swapLabels).')';
            $keterangan = 'Dokumen tertukar antar kolom. Harap perbaiki posisi upload dokumen.';
        } elseif ($hasInvalid) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = 'DOKUMEN TIDAK SESUAI ('.implode(', ', $invalidDetails).')';
            $keterangan = 'File dokumen yang diunggah tidak sesuai atau tidak terbaca.';
        } elseif (! empty($missingDocs)) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = implode(' & ', $missingDocs).' BELUM ADA';
            $keterangan = 'Dokumen belum lengkap ('.$cekDokumen.').';
        } else {
            $statusPurchase = 'BISA DI POTONG';
            $cekDokumen = 'LENGKAP';
            $keterangan = $isMsiNoFaktur
                ? 'Dokumen Credit Note lengkap untuk invoice REFUND / PPN Rp 0 (Faktur Pajak tidak wajib) dan siap diproses.'
                : ($requiresFaktur
                    ? 'Dokumen Credit Note dan Faktur Pajak lengkap dan terverifikasi.'
                    : 'Dokumen Credit Note lengkap untuk dealer Non PKP dan siap diproses potong.');
        }

        // Nama dari AI dulu; bila kosong atau ternyata nama perusahaan penerima tagihan (mis. CV TOP SELULAR), baca dari teks/nama file
        $extractedDealerName = $this->dealerNameOrNull($parsed['dealer_name'] ?? null)
            ?? $this->extractDealerNameFromCn($cnContentInfo);

        $extractedCnProgram = $this->programNameOrNull($parsed['cn_program_name'] ?? null)
            ?? $this->programNameOrNull($this->extractProgramNameFromDoc($cnContentInfo));

        $dealerMismatch = false;
        $cnProgramMismatch = false;
        $inputDealer = trim((string) ($formData['dealer_name'] ?? ''));
        $inputProgram = trim((string) ($formData['program_name'] ?? ''));
        $cnItems = [];

        // Check Credit Note Dealer Mismatch
        if (! $hasSwapped && $slotHasUrl['cn'] && $extractedDealerName && $inputDealer !== '' && $inputDealer !== '-') {
            if ($this->isDealerNameMatching($inputDealer, $extractedDealerName)) {
                $dealerMismatch = false;
            } else {
                $dealerMismatch = true;
            }
        } elseif (! empty($parsed['dealer_mismatch']) && $extractedDealerName && $inputDealer !== '' && $inputDealer !== '-') {
            // Re-verify parsed dealer mismatch with typo tolerance
            if ($this->isDealerNameMatching($inputDealer, $extractedDealerName)) {
                $dealerMismatch = false;
            } else {
                $dealerMismatch = true;
            }
        }

        // Check Credit Note Program Mismatch
        if ($isMsi) {
            [$cnItems, $cnProgramMismatch, $extractedCnProgram] = $this->resolveMsiMultiProgramAnalysis(
                $parsed,
                $cnContentInfo,
                $formData,
                $selectedPrograms,
                $autoDetectPrograms,
                $extractedDealerName,
                $extractedCnProgram,
                $hasSwapped,
                (bool) $slotHasUrl['cn'],
                $dpp,
                $dppLain,
                $ppn,
                $nilaiPph,
                $netPay,
                $incentive,
                $requiresFaktur,
            );
            $inputProgram = implode(', ', $selectedPrograms) ?: $inputProgram;
        } else {
            if (! $hasSwapped && $slotHasUrl['cn'] && $extractedCnProgram && $inputProgram !== '') {
                if ($this->isProgramNameMatching($inputProgram, $extractedCnProgram)) {
                    $cnProgramMismatch = false;
                } else {
                    $cnProgramMismatch = true;
                }
            } elseif (! empty($parsed['cn_program_mismatch']) && $extractedCnProgram && $inputProgram !== '') {
                if ($this->isProgramNameMatching($inputProgram, $extractedCnProgram)) {
                    $cnProgramMismatch = false;
                } else {
                    $cnProgramMismatch = true;
                }
            }
        }

        if (($docValidation['cn']['actual_type'] ?? '') !== 'merged') {
            if ($dealerMismatch && $cnProgramMismatch) {
                $docValidation['cn'] = [
                    'status' => 'invalid',
                    'actual_type' => 'cn',
                    'message' => "Nama dealer ('{$extractedDealerName}') dan program ('{$extractedCnProgram}') di dokumen berbeda dengan isian formulir (Dealer: '{$inputDealer}', Program: '{$inputProgram}').",
                ];
            } elseif ($dealerMismatch) {
                $docValidation['cn'] = [
                    'status' => 'invalid',
                    'actual_type' => 'cn',
                    'message' => "Nama dealer di dokumen ('{$extractedDealerName}') berbeda dengan isian formulir ('{$inputDealer}').",
                ];
            } elseif ($cnProgramMismatch) {
                $docValidation['cn'] = [
                    'status' => 'invalid',
                    'actual_type' => 'cn',
                    'message' => "Nama program di dokumen Credit Note ('{$extractedCnProgram}') berbeda dengan program yang dipilih ('{$inputProgram}').",
                ];
            } else {
                if (isset($docValidation['cn']) && $docValidation['cn']['status'] === 'invalid') {
                    $cnMsg = strtolower($docValidation['cn']['message'] ?? '');
                    $isSignatureOrStampError = str_contains($cnMsg, 'tanda tangan')
                        || str_contains($cnMsg, 'ttd')
                        || str_contains($cnMsg, 'cap')
                        || str_contains($cnMsg, 'stempel');
                    if (! $isSignatureOrStampError && (str_contains($cnMsg, 'dealer') || str_contains($cnMsg, 'program') || str_contains($cnMsg, 'berbeda'))) {
                        $docValidation['cn']['status'] = 'valid';
                        $docValidation['cn']['message'] = 'Dokumen Credit Note terverifikasi.';
                    }
                }
            }
        }

        // Validasi Nama PKP / NPWP pada Faktur Pajak (khususnya PRIBADI PKP yang nama PKP-nya adalah Nama NPWP, bukan nama toko)
        $fakturPkpMismatch = false;
        $expectedNpwpName = trim((string) ($formData['npwp_name'] ?? ''));
        $expectedNpwp = trim((string) ($formData['npwp'] ?? ''));
        $npwpType = strtoupper(trim((string) ($formData['npwp_type'] ?? '')));
        $isPribadiPkp = str_contains($npwpType, 'PRIBADI') && str_contains($npwpType, 'PKP');

        if (! $hasSwapped && $slotHasUrl['faktur'] && isset($docValidation['faktur']) && ($docValidation['faktur']['actual_type'] ?? '') !== 'merged') {
            $fakturMsg = (string) ($docValidation['faktur']['message'] ?? '');
            $fakturPkpName = trim((string) ($parsed['faktur_pkp_name'] ?? ''));
            $fakturNpwp = trim((string) ($parsed['faktur_npwp'] ?? ''));
            $cnNpwp = trim((string) ($parsed['cn_npwp'] ?? ''));

            if ($fakturPkpName === '' && preg_match('/(?:nama\s+pkp|faktur\s+pajak)[^()\r\n]*\(\s*[\'"]?([^)\'"]+)[\'"]?\s*\)/i', $fakturMsg, $m)) {
                $fakturPkpName = trim($m[1]);
            }

            if ($fakturPkpName === '' || $fakturNpwp === '') {
                $fakturContentInfo ??= $this->extractFileContentInfo($filesOrUrls['faktur'] ?? null);
                $fakturExtracted = $this->extractFakturPkpInfo($fakturContentInfo);
                if ($fakturPkpName === '' && $fakturExtracted['pkp_name'] !== null) {
                    $fakturPkpName = $fakturExtracted['pkp_name'];
                }
                if ($fakturNpwp === '' && $fakturExtracted['npwp'] !== null) {
                    $fakturNpwp = $fakturExtracted['npwp'];
                }
            }

            if ($cnNpwp === '' && $slotHasUrl['cn']) {
                $cnNpwp = $this->extractDealerNpwpFromCn($this->extractFileContentInfo($filesOrUrls['cn'] ?? null)) ?? '';
            }

            $npwpMatches = ($fakturNpwp !== '' && $expectedNpwp !== '' && $this->isNpwpMatching($fakturNpwp, $expectedNpwp))
                || ($fakturNpwp !== '' && $cnNpwp !== '' && $this->isNpwpMatching($fakturNpwp, $cnNpwp));
            $pkpMatchesNpwpName = $fakturPkpName !== '' && $expectedNpwpName !== '' && $this->isNpwpNameMatching($expectedNpwpName, $fakturPkpName);
            $pkpMatchesDealerName = $fakturPkpName !== '' && $inputDealer !== '' && $inputDealer !== '-' && $this->isDealerNameMatching($inputDealer, $fakturPkpName);

            $lowerFakturMsg = strtolower($fakturMsg);
            $isFakturNameError = ($docValidation['faktur']['status'] ?? '') === 'invalid'
                && (
                    str_contains($lowerFakturMsg, 'pkp')
                    || str_contains($lowerFakturMsg, 'dealer')
                    || str_contains($lowerFakturMsg, 'npwp')
                    || str_contains($lowerFakturMsg, 'nama')
                    || str_contains($lowerFakturMsg, 'tidak sesuai')
                    || str_contains($lowerFakturMsg, 'berbeda')
                );

            if ($isPribadiPkp && $expectedNpwpName !== '') {
                if ($pkpMatchesNpwpName || $npwpMatches) {
                    if ($isFakturNameError) {
                        $docValidation['faktur']['status'] = 'valid';
                        $docValidation['faktur']['actual_type'] = 'faktur';
                        $docValidation['faktur']['message'] = 'Dokumen Faktur Pajak terverifikasi sesuai Nama NPWP.';
                    }
                } elseif ($fakturPkpName !== '') {
                    $fakturPkpMismatch = true;
                    $docValidation['faktur'] = [
                        'status' => 'invalid',
                        'actual_type' => 'faktur',
                        'message' => "Nama PKP pada Faktur Pajak ({$fakturPkpName}) tidak sesuai dengan Nama NPWP dealer ({$expectedNpwpName}).",
                    ];
                }
            } elseif ($expectedNpwpName !== '' || $npwpMatches) {
                if ($pkpMatchesNpwpName || $pkpMatchesDealerName || $npwpMatches) {
                    if ($isFakturNameError) {
                        $docValidation['faktur']['status'] = 'valid';
                        $docValidation['faktur']['actual_type'] = 'faktur';
                        $docValidation['faktur']['message'] = 'Dokumen Faktur Pajak terverifikasi sesuai data NPWP dealer.';
                    }
                }
            }
        }

        // Fallback pembacaan angka, nomor, dan tanggal Faktur Pajak dari teks PDF apabila AI belum mengembalikan salah satunya
        if (! $hasSwapped && $slotHasUrl['faktur'] && ($docValidation['faktur']['actual_type'] ?? '') !== 'merged') {
            $needsAmounts = ! $usedHeuristic && ($fakturDpp === null || $fakturDppLain === null || $fakturPpn === null);
            $needsMeta = $noFaktur === null || $tglFaktur === null;

            if ($needsAmounts || $needsMeta) {
                $fakturContentInfo ??= $this->extractFileContentInfo($filesOrUrls['faktur'] ?? null);
            }
            if ($needsAmounts) {
                $fakturTextAmounts = $this->extractFakturAmountsFromInfo($fakturContentInfo);
                $fakturDpp ??= $fakturTextAmounts['dpp'];
                $fakturDppLain ??= $fakturTextAmounts['dpp_lain'];
                $fakturPpn ??= $fakturTextAmounts['ppn'];
            }
            if ($needsMeta) {
                $fakturTextMeta = $this->extractFakturMetaFromInfo($fakturContentInfo);
                $noFaktur ??= $fakturTextMeta['no_faktur'];
                $tglFaktur ??= $fakturTextMeta['tgl_faktur'];
            }
        }

        // Recompute invalid details from docValidation
        $hasInvalid = false;
        $invalidDetails = [];
        $hasMerged = ! empty($parsed['has_merged']);
        $mergedSlots = [];

        foreach ($docValidation as $slot => $info) {
            if (! empty($slotHasUrl[$slot]) && ($info['status'] ?? '') === 'invalid') {
                $hasInvalid = true;
                if (($info['actual_type'] ?? '') === 'merged' || str_contains(strtolower($info['message'] ?? ''), 'gabung')) {
                    $hasMerged = true;
                    $mergedSlots[] = strtoupper($slot);
                } else {
                    $invalidDetails[] = strtoupper($slot);
                }
            }
        }

        $hasSignatureKey = array_key_exists('has_signature', $parsed);
        $hasStampKey = array_key_exists('has_stamp', $parsed);
        $hasSignature = $hasSignatureKey ? (bool) $parsed['has_signature'] : true;
        $hasStamp = $hasStampKey ? (bool) $parsed['has_stamp'] : true;
        $auditNotePph = (string) ($parsed['note_pph'] ?? '');

        if ($isRawUnsignedSystemPdf) {
            $hasSignature = false;
            $hasStamp = false;
            $hasSignatureKey = true;
            $hasStampKey = true;
        } elseif (str_contains(strtoupper($auditNotePph), 'TTD?') && ! ($hasStampKey && $hasStamp)) {
            $hasSignature = false;
            $hasSignatureKey = true;
        }

        // Aturan pengesahan CN: ada tanda tangan ATAU ada cap/stempel resmi toko = aman;
        // hanya ditolak jika kosong sama sekali (tidak ada TTD dan tidak ada cap/stempel).
        $hasAuthMark = $hasSignature || ($hasStampKey && $hasStamp);

        // Khusus PT MSI: bila Invoice MSI (halaman 1) belum ada TTD/cap tetapi dealer melampirkan Invoice/Nota Toko,
        // periksa apakah Invoice/Nota Toko tersebut memiliki TTD atau cap/stempel resmi dealer.
        $dealerCnFiles = array_values(array_filter(
            is_array($filesOrUrls['dealer_cns'] ?? null) ? $filesOrUrls['dealer_cns'] : [],
            static fn (mixed $file): bool => ! empty($file),
        ));
        $checkedDealerCns = false;
        $dealerAuthPassed = false;
        $dealerCnAiUnavailable = false;
        if ((! $hasAuthMark || ($aiAttempted && $usedHeuristic)) && $dealerCnFiles !== [] && ! $hasMerged && ! $hasSwapped) {
            $checkedDealerCns = true;
            $dealerAuth = $this->inspectDealerCreditNotesAuthMark($dealerCnFiles);
            if ($dealerAuth['has_auth_mark']) {
                $dealerAuthPassed = true;
                $hasSignature = $dealerAuth['has_signature'];
                $hasStamp = $dealerAuth['has_stamp'];
                $hasAuthMark = true;
                $parsed['note_pph'] = 'ok';

                if (isset($docValidation['cn']) && ($docValidation['cn']['status'] ?? '') === 'invalid' && ! $dealerMismatch && ! $cnProgramMismatch) {
                    $cnMsgLower = strtolower((string) ($docValidation['cn']['message'] ?? ''));
                    if (str_contains($cnMsgLower, 'tanda tangan') || str_contains($cnMsgLower, 'ttd') || str_contains($cnMsgLower, 'cap') || str_contains($cnMsgLower, 'stempel')) {
                        $docValidation['cn'] = [
                            'status' => 'valid',
                            'actual_type' => 'cn',
                            'message' => 'Dokumen Credit Note & Invoice Dealer terverifikasi (memiliki tanda tangan/cap).',
                        ];
                        $invalidDetails = array_values(array_filter($invalidDetails, static fn (string $slot): bool => $slot !== 'CN'));
                        $hasInvalid = $invalidDetails !== [] || $hasMerged;
                    }
                }
            } elseif ($dealerAuth['ai_unavailable']) {
                $dealerCnAiUnavailable = true;
            }
        }

        // Bila AI Vision dikonfigurasi tetapi seluruh panggilan AI gagal (mis. HTTP 503/timeout) sehingga jatuh ke heuristik,
        // jangan meloloskan CN tanpa pemeriksaan visual tanda tangan/cap.
        $aiVisionUnavailableForCn = ($aiAttempted && $usedHeuristic && $slotHasUrl['cn'] && ! $isRawUnsignedSystemPdf && ! $dealerAuthPassed)
            || (! $hasAuthMark && $dealerCnAiUnavailable);

        $missingAuthMessage = $checkedDealerCns
            ? 'Dokumen Credit Note / Invoice maupun Invoice Dealer belum ada tanda tangan atau cap/stempel dari pihak dealer.'
            : 'Dokumen Credit Note / Invoice belum ada tanda tangan maupun cap/stempel dari pihak dealer.';

        if (! $hasAuthMark && ! $dealerCnAiUnavailable && isset($docValidation['cn']) && ! $hasMerged && ! $hasSwapped) {
            $docValidation['cn']['status'] = 'invalid';
            $docValidation['cn']['message'] = $missingAuthMessage;
        } elseif ($aiVisionUnavailableForCn && isset($docValidation['cn']) && ! $hasMerged && ! $hasSwapped && ! $hasInvalid) {
            $docValidation['cn']['status'] = 'invalid';
            $docValidation['cn']['message'] = 'Pemeriksaan tanda tangan/cap AI sedang gangguan sementara. Silakan coba kirim ulang beberapa saat lagi.';
        }

        // Finalize statusPurchase, cekDokumen, and keterangan
        if ($hasMerged) {
            $statusPurchase = 'BELUM BISA POTONG';
            $slotLabel = ! empty($mergedSlots) ? ' ('.implode(', ', $mergedSlots).')' : '';
            $cekDokumen = 'DOKUMEN DIGABUNG'.$slotLabel;
            $keterangan = 'Dokumen tidak boleh digabung dalam satu file. Dokumen Credit Note, Agreement, dan Faktur Pajak wajib diunggah terpisah ke kolom masing-masing.';
        } elseif ($hasSwapped) {
            $statusPurchase = 'BELUM BISA POTONG';
            $swapLabels = [];
            foreach ($swapDetails as $k => $v) {
                $swapLabels[] = strtoupper($k).' ('.$v.')';
            }
            $cekDokumen = 'DOKUMEN TERTUKAR ('.implode(', ', $swapLabels).')';
            $keterangan = 'Dokumen tertukar antar kolom. Harap perbaiki posisi upload dokumen.';
        } elseif ($dealerMismatch && $cnProgramMismatch) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = 'DEALER & PROGRAM TIDAK SESUAI (CN)';
            $keterangan = "Nama dealer dan program pada dokumen Credit Note tidak sesuai dengan isian formulir (Dealer: '{$extractedDealerName}' vs '{$inputDealer}', Program: '{$extractedCnProgram}' vs '{$inputProgram}'). Harap sesuaikan dokumen Credit Note atau pilihan formulir.";
        } elseif ($dealerMismatch) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = 'NAMA DEALER TIDAK SESUAI (CN)';
            $keterangan = "Nama dealer di formulir ('{$inputDealer}') berbeda dengan nama dealer pada dokumen Credit Note ('{$extractedDealerName}'). Harap sesuaikan atau isi '-' agar otomatis diambil dari dokumen.";
        } elseif ($cnProgramMismatch) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = 'NAMA PROGRAM TIDAK SESUAI (CN)';
            $keterangan = "Nama program di formulir ('{$inputProgram}') berbeda dengan nama program pada dokumen Credit Note ('{$extractedCnProgram}'). Harap sesuaikan dokumen Credit Note atau program yang dipilih.";
        } elseif (! $hasAuthMark && ! $dealerCnAiUnavailable) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = empty($missingDocs) ? 'TTD BELUM ADA' : 'TTD & '.implode(' & ', $missingDocs).' BELUM ADA';
            $keterangan = $missingAuthMessage;
        } elseif ($hasInvalid) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = 'DOKUMEN TIDAK SESUAI ('.implode(', ', $invalidDetails).')';
            $keterangan = $fakturPkpMismatch && ! empty($docValidation['faktur']['message'])
                ? (string) $docValidation['faktur']['message']
                : 'File dokumen yang diunggah tidak sesuai atau tidak terbaca.';
        } elseif ($aiVisionUnavailableForCn) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = 'VERIFIKASI TTD GAGAL';
            $keterangan = 'Pemeriksaan tanda tangan/cap AI sedang gangguan sementara. Silakan coba kirim ulang beberapa saat lagi.';
        } elseif (! empty($missingDocs)) {
            $statusPurchase = 'BELUM BISA POTONG';
            $cekDokumen = implode(' & ', $missingDocs).' BELUM ADA';
            $keterangan = 'Dokumen belum lengkap ('.$cekDokumen.').';
        } else {
            $statusPurchase = 'BISA DI POTONG';
            $cekDokumen = 'LENGKAP';
            $keterangan = $isMsiNoFaktur
                ? 'Dokumen Credit Note lengkap untuk invoice REFUND / PPN Rp 0 (Faktur Pajak tidak wajib) dan siap diproses.'
                : ($requiresFaktur
                    ? 'Dokumen Credit Note dan Faktur Pajak lengkap dan terverifikasi.'
                    : 'Dokumen Credit Note lengkap untuk dealer Non PKP dan siap diproses potong.');
        }

        $isClean = (! $hasSwapped && ! $hasInvalid && empty($missingDocs) && ! $dealerMismatch && ! $cnProgramMismatch && $hasAuthMark && ! $aiVisionUnavailableForCn);

        $notePphResult = $parsed['note_pph'] ?? 'ok';
        if (! $hasAuthMark && ! str_contains(strtoupper($notePphResult), 'TTD?')) {
            $notePphResult = ($notePphResult === 'ok' || empty($notePphResult)) ? 'TTD? CAP?' : trim($notePphResult.' TTD?');
        }

        return [
            'success' => true,
            'is_clean' => $isClean,
            'has_swapped' => $hasSwapped,
            'has_merged' => $hasMerged,
            'has_invalid' => $hasInvalid || ! $hasAuthMark || $aiVisionUnavailableForCn,
            'dealer_name' => $extractedDealerName,
            'dealer_mismatch' => $dealerMismatch,
            'cn_program_name' => $extractedCnProgram,
            'cn_program_mismatch' => $cnProgramMismatch,
            'cn_items' => $cnItems,
            'auto_detect_programs' => $autoDetectPrograms,
            'is_refund_no_faktur' => $isMsiNoFaktur,
            'requires_faktur' => $requiresFaktur,
            // Agreement tidak dianalisis (diambil dari data master)
            'agr_dealer_name' => null,
            'agr_dealer_mismatch' => false,
            'agr_program_name' => null,
            'agr_program_mismatch' => false,
            'swap_details' => $swapDetails,
            'cek_dokumen' => $cekDokumen,
            'status_potong_purchase' => $statusPurchase,
            'keterangan' => $keterangan,
            'doc_validation' => $docValidation,
            'financial' => [
                'incentive' => $incentive,
                'dpp' => $dpp,
                'dpp_lain' => $dppLain,
                'ppn' => $ppn,
                'nilai_pph' => $nilaiPph,
                'net_pay' => $netPay,
                'no_faktur' => $noFaktur,
                'tgl_faktur' => $tglFaktur,
                'faktur_dpp' => $fakturDpp,
                'faktur_dpp_lain' => $fakturDppLain,
                'faktur_ppn' => $fakturPpn,
            ],
            'audit' => [
                'has_stamp' => $hasStamp,
                'has_signature' => $hasSignature,
                'has_npwp' => $parsed['has_npwp'] ?? true,
                'note_pph' => $notePphResult,
            ],
            'raw_analysis' => array_merge($parsed, [
                'has_stamp' => $hasStamp,
                'has_signature' => $hasSignature,
                'note_pph' => $notePphResult,
            ]),
        ];
    }

    /**
     * Analyze a single ProgramSubmission row with AI and update tracking columns.
     *
     * @return array{
     *     submission: ProgramSubmission,
     *     cek_dokumen: string,
     *     status_potong_purchase: string,
     *     keterangan: string,
     *     raw_analysis: array
     * }
     */
    public function analyzeSubmission(ProgramSubmission $submission): array
    {
        $reconciliation = app(ProgramReconciliationService::class);
        $masterDealer = $reconciliation->masterDealer($submission);

        $res = $this->inspectDocumentFiles([
            'id_real' => $submission->id_real,
            'dealer_name' => $submission->dealer_name,
            'program_name' => $submission->program_name,
            'sales_name' => $submission->sales_name,
            'is_pkp' => $reconciliation->isPkpFromSubmission($submission),
            'is_pkp_master' => $masterDealer?->isPkp(),
            'npwp_type' => $masterDealer?->npwp_type,
            'npwp_name' => $masterDealer?->npwp_name,
            'npwp' => $masterDealer?->npwp,
            'dpp' => $submission->dpp,
            'ppn' => $submission->ppn,
            'dpp_lain' => $submission->dpp_lain,
            'nilai_pph' => $submission->nilai_pph,
            'net_pay' => $submission->net_pay,
            'incentive' => $submission->incentive,
            'no_faktur' => $submission->no_faktur,
            'tgl_faktur' => $submission->tgl_faktur,
        ], [
            'cn' => $submission->credit_note_url,
            'agr' => $submission->agreement_url,
            'faktur' => $submission->tax_invoice_url,
        ]);

        $res = $reconciliation->applyFakturDataProgramValidation(
            $submission->areaEnum(),
            $submission->brand,
            [$submission->id_real, $masterDealer?->kode_bt],
            $submission->dealer_name,
            $submission->program_name,
            $res,
        );

        $financialData = $res['financial'];
        $fakturAmounts = $reconciliation->fakturAmountsFromFinancial($financialData);
        $financialColumns = Arr::except($financialData, ['faktur_dpp', 'faktur_dpp_lain', 'faktur_ppn']);
        $financialColumns['cek_pajak_tarif_pph'] = ($submission->is_manual_edit && $submission->cek_pajak_tarif_pph !== null)
            ? (float) $submission->cek_pajak_tarif_pph
            : 0.0;
        $financialColumns['selisih'] = ($submission->is_manual_edit && $submission->selisih !== null)
            ? (float) $submission->selisih
            : 0.0;
        $financialColumns['note_pph'] = $res['audit']['note_pph'] ?? 'ok';
        $financialColumns['doc_validation'] = $res['doc_validation'];

        if (($submission->dealer_name === '-' || empty($submission->dealer_name)) && ! empty($res['dealer_name'])) {
            $financialColumns['dealer_name'] = $res['dealer_name'];
        }

        $rawData = is_array($submission->raw_data) ? $submission->raw_data : [];
        if ($fakturAmounts['dpp'] !== null || $fakturAmounts['dpp_lain'] !== null || $fakturAmounts['ppn'] !== null) {
            $rawData['faktur_amounts'] = $fakturAmounts;
        }
        $hasSignature = (bool) ($res['audit']['has_signature'] ?? true);
        $hasStamp = (bool) ($res['audit']['has_stamp'] ?? true);
        if (array_key_exists('has_signature', $rawData)) {
            $rawData['has_signature'] = $hasSignature;
        }
        if (array_key_exists('has_stamp', $rawData)) {
            $rawData['has_stamp'] = $hasStamp;
        }
        if (isset($rawData['audit']) && is_array($rawData['audit'])) {
            $rawData['audit']['has_signature'] = $hasSignature;
            $rawData['audit']['has_stamp'] = $hasStamp;
            $rawData['audit']['note_pph'] = $financialColumns['note_pph'];
        }
        if (isset($rawData['inspection']) && is_array($rawData['inspection'])) {
            $rawData['inspection']['audit'] = array_merge(
                is_array($rawData['inspection']['audit'] ?? null) ? $rawData['inspection']['audit'] : [],
                $res['audit'] ?? ['has_signature' => $hasSignature],
            );
            $rawData['inspection']['status_potong_purchase'] = $res['status_potong_purchase'];
            $rawData['inspection']['cek_dokumen'] = $res['cek_dokumen'];
            $rawData['inspection']['financial'] = $financialData;
        }

        $updatePayload = array_merge([
            'cek_dokumen' => $res['cek_dokumen'],
            'status_potong_purchase' => $res['status_potong_purchase'],
            'raw_data' => $rawData,
        ], $financialColumns);

        $submission->update($updatePayload);

        try {
            $reconciliation->reconcileFromSubmission($submission->fresh());
        } catch (\Throwable $e) {
            Log::warning('Auto-reconciliation after AI analysis failed: '.$e->getMessage());
        }

        return [
            'submission' => $submission->fresh(),
            'cek_dokumen' => $res['cek_dokumen'],
            'status_potong_purchase' => $res['status_potong_purchase'],
            'keterangan' => $submission->keterangan,
            'ai_keterangan' => $res['keterangan'],
            'financial' => $financialData,
            'raw_analysis' => $res['raw_analysis'],
        ];
    }

    /**
     * Analyze multiple submissions in batch.
     *
     * @param  array<int|string>  $submissionIds
     * @return array{
     *     total: int,
     *     success_count: int,
     *     error_count: int,
     *     results: array
     * }
     */
    public function analyzeBatch(array $submissionIds): array
    {
        $total = count($submissionIds);
        $results = [];
        $successCount = 0;
        $errorCount = 0;

        ProgramSubmission::whereIn('id', $submissionIds)
            ->chunkById(100, function ($submissions) use (&$results, &$successCount, &$errorCount, $total) {
                foreach ($submissions as $sub) {
                    try {
                        $res = $this->analyzeSubmission($sub);
                        if ($total <= 100) {
                            $results[] = [
                                'id' => $sub->id,
                                'dealer_name' => $sub->dealer_name,
                                'success' => true,
                                'cek_dokumen' => $res['cek_dokumen'],
                                'status_potong_purchase' => $res['status_potong_purchase'],
                                'keterangan' => $res['keterangan'],
                            ];
                        }
                        $successCount++;
                    } catch (Exception $e) {
                        if ($total <= 100) {
                            $results[] = [
                                'id' => $sub->id,
                                'dealer_name' => $sub->dealer_name,
                                'success' => false,
                                'error' => $e->getMessage(),
                            ];
                        }
                        $errorCount++;
                    }
                }
            });

        return [
            'total' => $total,
            'success_count' => $successCount,
            'error_count' => $errorCount,
            'results' => $results,
        ];
    }

    /**
     * Read the amount written after the first matching label in a Credit Note's text, e.g. "DPP : 450.450" or "PPN 12 % : -".
     * PDFs exported from Excel often space out every character ("D P P : 4 5 0 . 4 5 0"), so whitespace is ignored.
     * A tax rate after the label ("PPN 12 %") is skipped and "-" counts as zero; null when the label has no amount.
     */
    protected function amountAfterLabel(string $text, string $labels): ?float
    {
        $compact = strtoupper(preg_replace('/\s+/', '', $text));

        if (! preg_match('/(?<![A-Z])(?:'.$labels.')(?:\d+(?:[.,]\d+)?%)?(?:[:=]|(?=RP))(?:RP\.?)?(-(?!\d)|\d[\d.,]*+)(?!%)/', $compact, $m)) {
            return null;
        }

        if ($m[1] === '-') {
            return 0.0;
        }

        // Pemisah terakhir yang diikuti 1-2 digit adalah desimal ("450.450,00"), sisanya pemisah ribuan ("450.450" / "45,045")
        return $this->parseIndonesianNumber($m[1]);
    }

    /**
     * Parse an Indonesian/standard currency number string ("454.990,09" / "417.074,00" / "505.039") into float.
     */
    protected function parseIndonesianNumber(string $raw): ?float
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $trimmed = rtrim($trimmed, '.,');
        if ($trimmed === '' || ! preg_match('/\d/', $trimmed)) {
            return null;
        }

        $amount = preg_replace('/[.,](\d{1,2})$/', '#$1', $trimmed);

        return (float) str_replace(['.', ',', '#'], ['', '', '.'], $amount);
    }

    /**
     * Models to try for document inspection, in order: the configured model, then the fallback model.
     *
     * @return array<int, string>
     */
    protected function inspectionModels(string $model): array
    {
        return array_values(array_unique(array_filter([$model, (string) config('services.openai_compatible.fallback_model')])));
    }

    /**
     * Whether the active company + brand context uses the MSI multi-program invoice flow.
     */
    protected function isMsi(): bool
    {
        return Brand::usesMsiStyle();
    }

    /**
     * Detect whether an MSI Credit Note / Invoice is a REFUND / non-PPN document that does not require a Faktur Pajak
     * regardless of whether the dealer is registered as PKP or Non-PKP in Master Dealer.
     *
     * @param  array{name?: string, text?: string}  $cnContentInfo
     * @param  array<string, mixed>  $formData
     */
    protected function isMsiNoFakturInvoice(
        array $cnContentInfo,
        array $formData,
        ?float $dpp,
        float $dppLain,
        float $ppn,
        ?float $nilaiPph,
        ?float $netPay,
        bool $hasCnFile,
        bool $hasFakturFile,
    ): bool {
        if ($hasFakturFile) {
            return false;
        }

        if (($formData['msi_dp_requires_faktur'] ?? null) === false) {
            return true;
        }

        $cnName = (string) ($cnContentInfo['name'] ?? '');
        $cnText = (string) ($cnContentInfo['text'] ?? '');
        $haystack = trim($cnName."\n".$cnText);

        // 1. Cek langsung dari teks PDF/dokumen CN: PPN 0 dengan PPH 0% / DPP LAIN 0 / kata REFUND
        if ($haystack !== '') {
            $hasExplicitZeroPpn = (bool) preg_match('/\bPPN\b(?:\s*\d+(?:[.,]\d+)?\s*%)?\s*:?\s*(?:Rp\.?\s*)?0(?:[.,]00)?(?:\s|$)/i', $haystack);
            $hasExplicitZeroPph = (bool) preg_match('/\bPPH\b\s*0\s*%|\bPPH\b(?:\s*\d+(?:[.,]\d+)?\s*%)?\s*:?\s*(?:Rp\.?\s*)?0(?:[.,]00)?(?:\s|$)/i', $haystack);
            $hasExplicitZeroDppLain = (bool) preg_match('/\bDPP\s*LAIN\b\s*:?\s*(?:Rp\.?\s*)?0(?:[.,]00)?(?:\s|$)/i', $haystack);
            $hasRefundWord = (bool) preg_match('/\bREFUND\b/i', $haystack);

            if ($hasRefundWord || ($hasExplicitZeroPpn && ($hasExplicitZeroPph || $hasExplicitZeroDppLain))) {
                return true;
            }

            // 2. Cek No. CN yang tercetak di invoice MSI terhadap Draft / Data Program (REFUND / BONUS / PPN 0)
            if (preg_match('/\bNo\.?\s*CN\s*:?\s*([A-Z0-9\/._-]{4,40})\b/i', $cnText, $cnMatch)) {
                $cnNumber = trim($cnMatch[1]);
                if ($cnNumber !== '' && $cnNumber !== '-') {
                    $matchedDraft = Draft::query()->where('cn_number', $cnNumber)->first();
                    if ($matchedDraft !== null) {
                        $draftSpec = DataProgram::resolveMsiTaxSpec($matchedDraft->npwp_type, $matchedDraft->pph_type);
                        if (($draftSpec !== null && ! $draftSpec['has_ppn'])
                            || ((float) ($matchedDraft->ppn ?? 0) <= 0 && (float) ($matchedDraft->netpay ?? 0) > 0)
                        ) {
                            return true;
                        }
                    }

                    $matchedDp = DataProgram::query()->where('no_po_sj', $cnNumber)->first();
                    if ($matchedDp !== null) {
                        $dpSpec = DataProgram::resolveMsiTaxSpec($matchedDp->wajib_pajak, $matchedDp->msi_remark_ii);
                        if (($dpSpec !== null && ! $dpSpec['has_ppn'])
                            || ((float) ($matchedDp->ppn ?? 0) <= 0 && (float) ($matchedDp->net_pay ?? 0) > 0)
                        ) {
                            return true;
                        }
                    }
                }
            }
        }

        // 3. Cek dari angka finansial hasil pembacaan AI / PDF (PPN = 0, DPP Lain = 0, PPh = 0 dengan nominal > 0 -> REFUND)
        if ($hasCnFile
            && ($dpp !== null || $netPay !== null)
            && (float) ($netPay ?? $dpp ?? 0) > 0
            && $ppn <= 0.0
            && $dppLain <= 0.0
            && (float) ($nilaiPph ?? 0) <= 0.0
        ) {
            return true;
        }

        return false;
    }

    /**
     * Resolve itemized multi-program details from a single MSI Credit Note / Invoice.
     *
     * @param  array<string, mixed>  $parsed
     * @param  array{name: string, text: string}  $cnContentInfo
     * @param  array<string, mixed>  $formData
     * @param  list<string>  $selectedPrograms
     * @return array{0: list<array<string, mixed>>, 1: bool, 2: ?string}
     */
    protected function resolveMsiMultiProgramAnalysis(
        array $parsed,
        array $cnContentInfo,
        array $formData,
        array $selectedPrograms,
        bool $autoDetectPrograms,
        ?string $extractedDealerName,
        ?string $extractedCnProgram,
        bool $hasSwapped,
        bool $hasCnFile,
        ?float $totalDpp,
        float $totalDppLain,
        float $totalPpn,
        ?float $totalPph,
        ?float $totalNetPay,
        ?float $totalIncentive,
        ?bool $requiresFaktur = null,
    ): array {
        $rawItems = [];
        if (! empty($parsed['cn_items']) && is_array($parsed['cn_items'])) {
            foreach ($parsed['cn_items'] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $name = $this->cleanMsiItemProgramName((string) ($item['program_name'] ?? ''), $extractedDealerName);
                $itemDpp = isset($item['dpp']) && is_numeric($item['dpp']) ? (float) $item['dpp'] : null;
                if ($name === '' && $itemDpp === null) {
                    continue;
                }
                $rawItems[] = [
                    'raw_name' => trim((string) ($item['program_name'] ?? $name)),
                    'clean_name' => $name,
                    'dpp' => $itemDpp,
                    'ppn' => isset($item['ppn']) && is_numeric($item['ppn']) ? (float) $item['ppn'] : null,
                    'nilai_pph' => isset($item['nilai_pph']) && is_numeric($item['nilai_pph']) ? (float) $item['nilai_pph'] : null,
                    'net_pay' => isset($item['net_pay']) && is_numeric($item['net_pay']) ? (float) $item['net_pay'] : null,
                ];
            }
        }

        if ($rawItems === [] && trim($cnContentInfo['text']) !== '') {
            $rawItems = $this->extractMsiItemsFromText($cnContentInfo['text'], $extractedDealerName);
        }

        $knownPrograms = $this->loadKnownProgramsForMsi($selectedPrograms, $formData);
        $matchPool = $selectedPrograms !== [] ? $selectedPrograms : $knownPrograms;
        $reconciler = app(ProgramReconciliationService::class);

        $resolvedItems = [];
        $unmatchedDocItems = 0;

        foreach ($rawItems as $item) {
            $resolvedName = $this->matchMsiItemToCandidateProgram(
                $item['clean_name'] ?: $item['raw_name'],
                $matchPool,
                $reconciler,
            );
            if ($resolvedName === null && $selectedPrograms !== [] && ! $autoDetectPrograms) {
                $unmatchedDocItems++;
                $resolvedName = $item['clean_name'] ?: $item['raw_name'];
            } elseif ($resolvedName === null && $knownPrograms !== []) {
                $resolvedName = $this->matchMsiItemToCandidateProgram(
                    $item['clean_name'] ?: $item['raw_name'],
                    $knownPrograms,
                    $reconciler,
                ) ?? ($item['clean_name'] ?: $item['raw_name']);
            } elseif ($resolvedName === null) {
                $resolvedName = $item['clean_name'] ?: $item['raw_name'];
            }

            if ($resolvedName === '') {
                continue;
            }

            $resolvedItems[] = [
                'program_name' => $resolvedName,
                'raw_program_name' => $item['raw_name'],
                'dpp' => $item['dpp'],
                'ppn' => $item['ppn'],
                'nilai_pph' => $item['nilai_pph'],
                'net_pay' => $item['net_pay'],
            ];
        }

        // Single-program fallback so single invoices still expose a clean 1-element list
        if ($resolvedItems === []) {
            $fallbackName = null;
            if (! $autoDetectPrograms && count($selectedPrograms) === 1) {
                $fallbackName = $extractedCnProgram ?? $selectedPrograms[0];
            } elseif ($extractedCnProgram !== null) {
                $fallbackName = $this->matchMsiItemToCandidateProgram($extractedCnProgram, $matchPool, $reconciler) ?? $extractedCnProgram;
            }

            if ($fallbackName !== null && $fallbackName !== '') {
                $resolvedItems[] = [
                    'program_name' => $fallbackName,
                    'raw_program_name' => $extractedCnProgram ?? $fallbackName,
                    'dpp' => $totalDpp,
                    'ppn' => $totalPpn,
                    'nilai_pph' => $totalPph,
                    'net_pay' => $totalNetPay,
                ];
            }
        }

        $resolvedItems = $this->allocateMsiItemFinancials(
            $resolvedItems,
            $totalDpp,
            $totalDppLain,
            $totalPpn,
            $totalPph,
            $totalNetPay,
            $totalIncentive,
            $requiresFaktur ?? ! empty($formData['is_pkp_master'] ?? $formData['is_pkp']),
        );

        $cnProgramMismatch = false;
        if (! $hasSwapped && $hasCnFile && ! $autoDetectPrograms && $selectedPrograms !== []) {
            if (count($selectedPrograms) > 1 || count($resolvedItems) > 1) {
                if ($unmatchedDocItems > 0 && count($resolvedItems) > 0) {
                    $cnProgramMismatch = true;
                } else {
                    foreach ($selectedPrograms as $selected) {
                        $foundSelected = false;
                        foreach ($resolvedItems as $item) {
                            if ($this->programsEquivalentForMsi($selected, $item['program_name'], $reconciler)) {
                                $foundSelected = true;

                                break;
                            }
                        }
                        if (! $foundSelected) {
                            $cnProgramMismatch = true;

                            break;
                        }
                    }
                }
            } else {
                $docProg = $resolvedItems[0]['program_name'] ?? $extractedCnProgram;
                if ($docProg !== null && ! $this->programsEquivalentForMsi($selectedPrograms[0], $docProg, $reconciler)) {
                    $cnProgramMismatch = true;
                }
            }
        }

        if ($resolvedItems !== []) {
            $summaryName = count($resolvedItems) > 1
                ? implode(', ', array_values(array_unique(array_column($resolvedItems, 'program_name'))))
                : $resolvedItems[0]['program_name'];
            $extractedCnProgram = $summaryName;
        }

        return [$resolvedItems, $cnProgramMismatch, $extractedCnProgram];
    }

    /**
     * Parse itemized program lines from PDF/document plain text.
     *
     * @return list<array{raw_name: string, clean_name: string, dpp: ?float, ppn: ?float, nilai_pph: ?float, net_pay: ?float}>
     */
    protected function extractMsiItemsFromText(string $text, ?string $dealerName): array
    {
        $items = [];
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $pendingDesc = '';
        $summaryStopPattern = '/\b(JUMLAH|SUBTOTAL|TOTAL|PPN|PPH|DPP|TANGGAL|JTH TEMPO|SURAT JALAN|NO\.?\s*INV|BCA|BRI|MANDIRI|REKENING|TERBILANG|DESKRIPSI|HARGA SATUAN)\b/i';
        $programHintPattern = '/\b(PROGRAM|MARKETING|SELL\s*OUT|SELL\s*THROUGH|DSA|CASHBACK|PROMOTION|KEY\s*MODEL|INCENTIVE|20[2-3]\d)\b/i';

        foreach ($lines as $line) {
            $trimmed = trim((string) preg_replace('/\s+/', ' ', $line));
            if ($trimmed === '') {
                continue;
            }

            if (preg_match($summaryStopPattern, strtoupper($trimmed))) {
                $pendingDesc = '';

                continue;
            }

            $desc = '';
            $amountRaw = null;

            if ($pendingDesc !== '' && preg_match('/^(?:\d+\s+)?(?:Rp\.?\s*[0-9.,]+\s+)*(?:Rp\.?\s*)?([0-9][0-9.,]{3,})$/iu', $trimmed, $m)) {
                $desc = $pendingDesc;
                $amountRaw = $m[1];
                $pendingDesc = '';
            } elseif (preg_match('/^(?:\d+\s+)?(.+?)\s+(?:Rp\.?\s*)?([0-9][0-9.,]{3,})$/iu', $trimmed, $m)) {
                $desc = trim(($pendingDesc !== '' ? $pendingDesc.' ' : '').$m[1]);
                $amountRaw = $m[2];
                $pendingDesc = '';
            } else {
                $candidate = trim((string) preg_replace('/^\d+\s+/', '', $trimmed));
                if ($pendingDesc !== '') {
                    $pendingDesc .= ' '.$candidate;
                } elseif (preg_match($programHintPattern, strtoupper($candidate))) {
                    $pendingDesc = $candidate;
                }

                continue;
            }

            $upper = strtoupper($desc);
            if (preg_match($summaryStopPattern, $upper) || ! preg_match($programHintPattern, $upper)) {
                continue;
            }

            $amount = $this->parseIndonesianNumber($amountRaw);
            if ($amount === null || $amount <= 0) {
                continue;
            }

            $items[] = [
                'raw_name' => $desc,
                'clean_name' => $this->cleanMsiItemProgramName($desc, $dealerName),
                'dpp' => $amount,
                'ppn' => null,
                'nilai_pph' => null,
                'net_pay' => null,
            ];
        }

        return $items;
    }

    protected function cleanMsiItemProgramName(string $raw, ?string $dealerName = null): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $raw));
        if ($clean === '') {
            return '';
        }

        if ($dealerName !== null && trim($dealerName) !== '') {
            $clean = str_ireplace(trim($dealerName), ' ', $clean);
        }

        $clean = (string) preg_replace('/^\s*(?:\d+[.)]?\s*)?(?:MARKETING\s+SERVICE\s+FEE|INCENTIVE|INSENTIF|FEE|BIAYA\s+PROMOSI)\b[\s:\-]*/i', ' ', $clean);

        return trim((string) preg_replace('/\s+/', ' ', $clean));
    }

    /**
     * @param  list<string>  $selectedPrograms
     * @param  array<string, mixed>  $formData
     * @return list<string>
     */
    protected function loadKnownProgramsForMsi(array $selectedPrograms, array $formData): array
    {
        $pool = $selectedPrograms;

        try {
            $area = app(AreaContext::class)->resolve();
            $brandSlug = app(BrandContext::class)->resolve();
            $masterPrograms = MasterProgram::query()
                ->where('brand', $brandSlug)
                ->where('is_active', true)
                ->pluck('name')
                ->all();
            $dpPrograms = DataProgram::query()
                ->where('area', $area->value)
                ->where('brand', $brandSlug)
                ->whereNotNull('program_name')
                ->distinct()
                ->pluck('program_name')
                ->all();
            $pool = array_merge($pool, $masterPrograms, $dpPrograms);
        } catch (\Throwable) {
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $v): string => trim((string) $v),
            $pool
        ), static fn (string $v): bool => $v !== '' && $v !== '-')));
    }

    /**
     * @param  list<string>  $candidates
     */
    protected function matchMsiItemToCandidateProgram(
        string $itemName,
        array $candidates,
        ProgramReconciliationService $reconciler,
    ): ?string {
        foreach ($candidates as $candidate) {
            if ($this->programsEquivalentForMsi($candidate, $itemName, $reconciler)) {
                return $candidate;
            }
        }

        return null;
    }

    protected function programsEquivalentForMsi(
        string $formProgram,
        string $docProgram,
        ProgramReconciliationService $reconciler,
    ): bool {
        return $this->isProgramNameMatching($formProgram, $docProgram)
            || $reconciler->isProgramMatch($docProgram, $formProgram)
            || $reconciler->isProgramMatch($formProgram, $docProgram);
    }

    /**
     * Pro-rate PPN, PPh, DPP Lain, Net Pay, and Incentive across multi-program invoice items.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function allocateMsiItemFinancials(
        array $items,
        ?float $totalDpp,
        float $totalDppLain,
        float $totalPpn,
        ?float $totalPph,
        ?float $totalNetPay,
        ?float $totalIncentive,
        bool $isPkp,
    ): array {
        $count = count($items);
        if ($count === 0) {
            return [];
        }

        $sumItemDpp = array_sum(array_map(static fn (array $i): float => (float) ($i['dpp'] ?? 0), $items));
        $baseTotalDpp = $totalDpp !== null && $totalDpp > 0 ? $totalDpp : $sumItemDpp;

        if ($count === 1) {
            $itemDpp = $items[0]['dpp'] ?? $baseTotalDpp;
            $itemPpn = $items[0]['ppn'] ?? $totalPpn;
            $itemPph = $items[0]['nilai_pph'] ?? $totalPph;
            $itemDppLain = $totalDppLain > 0 ? $totalDppLain : round((float) $itemDpp * (11 / 12), 2);
            $itemNet = $items[0]['net_pay'] ?? ($totalNetPay ?? round((float) $itemDpp + (float) $itemPpn - (float) ($itemPph ?? 0), 2));
            $itemInc = $totalIncentive ?? ($isPkp ? round((float) $itemDpp + (float) $itemPpn) : round((float) $itemDpp * 1.11));

            return [[
                ...$items[0],
                'dpp' => $itemDpp,
                'dpp_lain' => $itemDppLain,
                'ppn' => $itemPpn,
                'nilai_pph' => $itemPph,
                'net_pay' => $itemNet,
                'incentive' => $itemInc,
            ]];
        }

        $remainingPpn = $totalPpn;
        $remainingDppLain = $totalDppLain > 0 ? $totalDppLain : round($baseTotalDpp * (11 / 12), 2);
        $remainingPph = $totalPph ?? round($baseTotalDpp * 0.02);
        $remainingInc = $totalIncentive ?? ($isPkp ? round($baseTotalDpp + $totalPpn) : round($baseTotalDpp * 1.11));

        foreach ($items as $idx => $item) {
            $isLast = $idx === $count - 1;
            $itemDpp = (float) ($item['dpp'] ?? 0);
            $ratio = ($baseTotalDpp > 0 && $itemDpp > 0) ? ($itemDpp / $baseTotalDpp) : (1 / $count);

            if ($itemDpp <= 0 && $baseTotalDpp > 0) {
                $itemDpp = round($baseTotalDpp / $count, 2);
            }

            $itemPpn = $item['ppn'] !== null
                ? (float) $item['ppn']
                : ($isLast ? round($remainingPpn, 2) : round($totalPpn * $ratio));
            $remainingPpn -= $itemPpn;

            $itemPph = $item['nilai_pph'] !== null
                ? (float) $item['nilai_pph']
                : ($isLast ? round($remainingPph, 2) : round(($totalPph ?? round($baseTotalDpp * 0.02)) * $ratio));
            $remainingPph -= $itemPph;

            $totalLainTarget = $totalDppLain > 0 ? $totalDppLain : round($baseTotalDpp * (11 / 12), 2);
            $itemDppLain = $isLast ? round($remainingDppLain, 2) : round($totalLainTarget * $ratio);
            $remainingDppLain -= $itemDppLain;

            $totalIncTarget = $totalIncentive ?? ($isPkp ? round($baseTotalDpp + $totalPpn) : round($baseTotalDpp * 1.11));
            $itemInc = $isLast ? round($remainingInc, 2) : round($totalIncTarget * $ratio);
            $remainingInc -= $itemInc;

            $itemNet = $item['net_pay'] !== null
                ? (float) $item['net_pay']
                : round($itemDpp + $itemPpn - $itemPph, 2);

            $items[$idx] = [
                ...$item,
                'dpp' => round($itemDpp, 2),
                'dpp_lain' => $itemDppLain,
                'ppn' => $itemPpn,
                'nilai_pph' => $itemPph,
                'net_pay' => $itemNet,
                'incentive' => $itemInc,
            ];
        }

        return $items;
    }

    /**
     * Build the system prompt with strict business rules.
     */
    protected function getSystemPrompt(bool $allowMultiProgram = false): string
    {
        $multiProgramGuidance = $allowMultiProgram
            ? <<<'MSI'

KHUSUS MULTI-PROGRAM DALAM 1 INVOICE (MSI):
- Satu dokumen Invoice / Credit Note MSI BOLEH memuat LEBIH DARI 1 baris item program untuk dealer yang sama (contoh: Baris 1 "JULY 2026 KEY MODEL SELL OUT" DPP 558559, Baris 2 "AUGUST 2026 KEY MODEL SELL OUT" DPP 144144, Baris 3 "AUGUST 2026 KEY MODEL SELL THROUGH" DPP 54054).
- SELALU ekstrak seluruh baris item program tersebut ke array "cn_items":
  [{"program_name": string, "dpp": number | null}]
  Hapus teks pembungkus umum seperti "MARKETING SERVICE FEE" atau nama dealer dari "program_name" tiap item jika memungkinkan, pertahankan nama program + bulan/tahunnya.
- Jika input memiliki "auto_detect_programs": true -> JANGAN tandai "cn_program_mismatch": true atau "doc_validation.cn.status": "invalid" karena perbedaan nama program; set "cn_program_mismatch": false.
- Jika input memiliki "program_names" (lebih dari 1 program) -> cocokkan item-item di dokumen terhadap daftar "program_names". "cn_program_mismatch": true HANYA jika item dokumen jelas berbeda dari daftar "program_names".
- Sertakan key opsional "cn_items": array pada JSON keluaran.

KHUSUS INVOICE REFUND / PPN Rp 0 (MSI):
- Jika pada dokumen Credit Note / Invoice MSI tertera PPN 0 / PPN 12% : Rp 0 / PPH 0% : Rp 0 / DPP LAIN : Rp 0 (atau program bertipe REFUND tanpa PPN), maka FAKTUR PAJAK TIDAK WAJIB walaupun status_pajak dealer di master adalah PKP.
- JANGAN menandai "FAKTUR BELUM ADA" atau "BELUM BISA POTONG" hanya karena slot Faktur Pajak kosong pada invoice REFUND / PPN Rp 0 tersebut. Jika CN valid dan bertanda tangan, set "is_complete": true, "cek_dokumen": "LENGKAP", dan "status_potong_purchase": "BISA DI POTONG".
MSI
            : '';

        $basePrompt = <<<'PROMPT'
Kamu adalah sistem AI Analisis Dokumen Finansial & Operasional SCM khusus Program REALME.
Tugasmu adalah menganalisis dokumen pendukung klaim program dealer:
1. Credit Note (CN)
2. Faktur Pajak (Faktur)

Dokumen Agreement TIDAK termasuk analisis (datanya diambil dari data master SCM). Jangan pernah menilai, mensyaratkan, atau menyebut Agreement sebagai dokumen yang kurang.

Aturan Evaluasi:
- Dokumen dianggap ADA jika URL dokumen tidak kosong dan diawali "http://" atau "https://".
- Dokumen dianggap KOSONG jika URL bernilai kosong, "-", "null", atau tidak valid.

Analisis Finansial & Pajak:
- Ekstrak atau hitung nilai angka sesuai aturan SCM:
  * incentive: Nilai kotor insentif program yang dijanjikan.
    - Untuk dealer PKP (ada Faktur Pajak / PPN): Incentive = DPP + PPN (contoh: DPP 2.934.189 + PPN 322.761 = Incentive 3.256.950).
    - Untuk dealer Non-PKP (PPN 0% / tidak ada Faktur Pajak): Incentive = DPP x 1.11 dibulatkan ke ribuan terdekat (contoh: DPP 450.450 -> Incentive 500.000).
  * dpp: Dasar Pengenaan Pajak utama (DPP / Subtotal / Harga Jual pada Credit Note atau Invoice, contoh: Rp 972.973).
    - PENTING (DPP NILAI LAIN): Jika Faktur Pajak memakai DPP Nilai Lain, pada Faktur Pajak terdapat "Harga Jual / Penggantian" (Rp 972.973) dan "Dasar Pengenaan Pajak" (Rp 891.892). DPP utama adalah Harga Jual / Subtotal pada Invoice/CN (Rp 972.973), BUKAN nilai 891.892 (yang merupakan dpp_lain)! JANGAN PERNAH mengisi dpp dengan nilai DPP Nilai Lain!
  * dpp_lain: DPP Nilai Lain jika Faktur Pajak / CN menggunakan fasilitas nilai lain (contoh: Rp 891.891,92 atau Rp 891.892 di Faktur Pajak). Jika tidak ada fasilitas nilai lain, isi 0.
  * ppn: Pajak Pertambahan Nilai (PPN, jika "-" atau kosong isi 0, contoh: Rp 107.027).
  * nilai_pph: Potongan PPh (biasanya tertulis PPH 2% atau potongan pajak di CN/Invoice, contoh: Rp 19.459).
    - Toleransi salah ketik: Jika di Invoice dealer tertulis "PPN 2%" di bawah PPN 11%/12% dengan nilai 2% dari DPP (misal Rp 19.459), ini adalah potongan PPh Pasal 23, masukkan ke nilai_pph!
  * net_pay: Nilai bersih yang DITRANSFER / DIBAYARKAN ke dealer.
    - SANGAT PENTING: SELALU UTAMAKAN membaca langsung angka "TOTAL", "Net Pay", "Total Bayar", "Jumlah Diterima", atau "Di Transfer ke" yang tercetak di lembar Credit Note / Invoice (contoh: pada invoice tertulis "TOTAL: Rp 1,060,541", maka net_pay = 1060541). JANGAN membuat perhitungan sendiri yang menghasilkan angka berbeda (seperti 998.919) jika angka TOTAL sudah tercetak jelas di Invoice / CN!
    - Rumus validasi: DPP + PPN - PPh (contoh: 972.973 + 107.027 - 19.459 = 1.060.541).
  * cek_pajak_tarif_pph: Selalu isi 0 (pengecekan/penentuan tarif pajak dilakukan oleh Tim Pajak internal, bukan oleh AI)
  * no_faktur: Nomor Faktur Pajak jika ditemukan (format: 010.xxx-xx.xxxxxxxx atau 040026...)
  * tgl_faktur: Tanggal pada baris tempat dan tanggal di bagian tanda tangan elektronik Faktur Pajak (format: DD/MM/YYYY). Jika tidak terbaca, isi null.
  * faktur_dpp: Nilai "Harga Jual / Penggantian / Uang Muka / Termin" yang tertera pada lembar Faktur Pajak (misal 454990.09 atau 454990). WAJIB baca persis dari lembar Faktur Pajak sendiri — JANGAN menyalin angka Credit Note/Invoice ke field ini! Jika Faktur Pajak tidak ada, isi null.
  * faktur_dpp_lain: Nilai "Dasar Pengenaan Pajak" yang tertera pada bagian ringkasan Faktur Pajak (di e-Faktur CoreTax nilai ini adalah DPP Nilai Lain, misal 417074). WAJIB baca persis dari lembar Faktur Pajak sendiri — JANGAN menyalin dari Credit Note/Invoice! Jika Faktur Pajak tidak ada, isi null.
  * faktur_ppn: Nilai "Jumlah PPN (Pajak Pertambahan Nilai)" yang tertera pada lembar Faktur Pajak (misal 50049). WAJIB baca persis dari lembar Faktur Pajak sendiri — JANGAN menyalin dari Credit Note/Invoice! Jika Faktur Pajak tidak ada, isi null.
- Audit Fisik / Kelengkapan Dokumen:
  * has_stamp: boolean (apakah ada stempel/cap toko/badan usaha, baik berwarna merah, ungu, biru, maupun hitam, fisik maupun digital)
  * has_signature: boolean (apakah dokumen ditandatangani/diparaf oleh pihak dealer, baik tanda tangan basah, digital, scan, maupun goresan pulpen/paraf di atas atau di samping cap stempel toko)
  * has_npwp: boolean (apakah NPWP tertera atau valid)
  * note_pph: Catatan ringkas status fisik: "ok" jika lengkap dan ada cap/TTD/NPWP, atau sebutkan yang kurang seperti "CAP?", "TTD?", "NPWP?", dsb.

- Validasi Isi Dokumen (Deteksi Dokumen Tertukar, Digabung, atau Tidak Sesuai):
  Status per slot ("valid", "swapped", "invalid", "empty"):
  - "empty": Slot dokumen TIDAK diunggah (URL kosong, "-", atau tidak valid). JANGAN PERNAH menandai dokumen kosong sebagai "invalid" atau "swapped"!
  - "valid": Dokumen ada diunggah, murni sesuai jenis slotnya, tidak digabung, dan data dealer/program cocok.
  - "swapped": Dokumen ada diunggah, tetapi isinya tertukar antar slot (contoh: slot Faktur diisi file CN atau Agr).
  - "invalid": Dokumen ada diunggah, tetapi isinya tidak sesuai:
    * DOKUMEN DIGABUNG / MERGED: File memuat lebih dari satu jenis dokumen (contoh: PDF multi-halaman di mana Halaman 1 adalah Credit Note / Invoice dan Halaman 2 adalah Faktur Pajak, atau sebaliknya, atau di slot CN memuat lembar Agreement / Faktur Pajak). PERIKSA SELURUH HALAMAN pada setiap file PDF yang diunggah. DOKUMEN TIDAK BOLEH DIGABUNG! Slot CN harus murni CN/Invoice saja (1 jenis dokumen) dan slot Faktur harus murni Faktur Pajak saja (1 jenis dokumen).
      Jika terdeteksi dokumen digabung:
      - Tandai slot tersebut sebagai "invalid" (actual_type: "merged").
      - message: "Dokumen terdeteksi digabung dalam satu file. Dokumen tidak boleh digabung! Harap pisahkan dokumen dan unggah khusus [CN / Faktur] saja."
      - cek_dokumen: "DOKUMEN DIGABUNG ([SLOT])"
      - status_potong_purchase: "BELUM BISA POTONG"
      - keterangan: "Dokumen tidak boleh digabung. Dokumen Credit Note dan Faktur Pajak wajib diunggah terpisah ke kolom masing-masing."
    * Dokumen salah upload (foto selfie, nota sembarangan, dokumen dealer lain, dsb).

Ketentuan Penentuan Output:
1. Ketentuan Khusus Pajak (PKP vs NON PKP):
   - JIKA STATUS PAJAK ADALAH "PKP" (Badan atau Pribadi PKP, atau ada PPN):
     * Wajib melampirkan CN dan Faktur Pajak.
     * Jika Faktur Pajak tidak ada: "is_complete": false, "status_potong_purchase": "BELUM BISA POTONG", "cek_dokumen": "FAKTUR BELUM ADA".
     * Jika CN dan Faktur Pajak lengkap & valid: "is_complete": true, "status_potong_purchase": "BISA DI POTONG", "cek_dokumen": "LENGKAP".

   - JIKA STATUS PAJAK ADALAH "NON PKP" (Orang Pribadi, Non PKP, PPN = 0):
     * TIDAK WAJIB FAKTUR PAJAK. Dokumen yang wajib hanya CN.
     * Jika CN diunggah dan valid, status TETAP "BISA DI POTONG", "is_complete": true, "cek_dokumen": "LENGKAP". Faktur Pajak TIDAK DIPERLUKAN untuk dealer Non-PKP dan JANGAN PERNAH dicatat sebagai kekurangan / "FAKTUR BELUM ADA".
     * Hanya jika CN belum ada / salah: "is_complete": false, "status_potong_purchase": "BELUM BISA POTONG", "cek_dokumen" mencatat dokumen yang kurang (misal "CN BELUM ADA", tidak perlu menyebut Faktur).

2. PENTING - JIKA ADA DOKUMEN YANG BELUM DIUNGGAH / KOSONG (URL kosong atau bernilai "-"):
   - Slot tersebut diberi status "empty" (BUKAN "invalid"!).
   - Untuk dealer NON-PKP: Jika slot Faktur Pajak kosong, hal ini NORMAL dan DIBOLEHKAN. Jangan anggap dokumen kurang! Jika CN ada dan valid -> "status_potong_purchase": "BISA DI POTONG", "cek_dokumen": "LENGKAP".
   - Untuk dealer PKP (atau jika CN kosong pada Non-PKP):
     * "is_complete": false
     * "status_potong_purchase": "BELUM BISA POTONG"
     * "cek_dokumen": Wajib menyebutkan dokumen wajib yang belum ada (contoh: "FAKTUR BELUM ADA", "CN BELUM ADA", dsb).
     * "keterangan": Penjelasan ringkas dokumen wajib mana yang belum diunggah.

3. DOKUMEN TERTUKAR (swapped):
   (HANYA berlaku jika ADA file yang diunggah tetapi tertukar posisi antar slot):
   - "is_complete": false
   - "cek_dokumen": Sebutkan dokumen yang tertukar, contoh: "DOKUMEN TERTUKAR (CN ↔ FAKTUR)"
   - "status_potong_purchase": "BELUM BISA POTONG"
   - "keterangan": "File dokumen tertukar antar kolom. Harap perbaiki posisi upload dokumen."

4. DOKUMEN TIDAK SESUAI (invalid):
   (HANYA berlaku jika ADA file yang diunggah pada slot tersebut tetapi isinya salah upload / bukan dokumen resmi yang diminta, ATAU isi dokumen tidak sesuai data form):
   * PENTING: JANGAN PERNAH mengubah data asli Form Program (nama dealer atau nama program TIDAK BOLEH diubah otomatis). Tugas AI murni mendeteksi dan memberikan CATATAN INFORMASI agar customer tahu letak perbedaannya dan dapat mengunggah ulang dokumen yang sesuai.
   - Jika NAMA PROGRAM di lembar CN BERBEDA dengan nama program di Form Program (misal customer salah input program):
     * Data form tetap dipertahankan (jangan diubah).
     * Tandai slot CN sebagai "invalid" agar status tertahan dan customer tahu perlu upload ulang dokumen yang cocok.
     * "message" pada slot CN: "Catatan: Nama program di form ('[Nama Program di Form]') berbeda dengan lembar CN ('[Nama Program di Lembar CN]'). Harap upload ulang dokumen yang sesuai."
     * "cek_dokumen": "DOKUMEN TIDAK SESUAI (CN)"
     * "status_potong_purchase": "BELUM BISA POTONG"
     * "keterangan": "Catatan: Nama program di form ('[Nama Program di Form]') berbeda dengan lembar CN ('[Nama Program di Lembar CN]'). Harap upload ulang dokumen yang sesuai."
   - Jika lembar CN / Invoice TIDAK mencantumkan nama program (hanya deskripsi umum seperti "MARKETING SERVICE FEE"):
     * "cn_program_name": null dan "cn_program_mismatch": false. JANGAN tandai slot CN invalid karena nama program; sistem mencocokkan programnya lewat nominal di Data Program.
   - Validasi Nama Dealer:
     * Selalu ekstrak nama dealer yang tertera pada lembar Credit Note ke field "dealer_name". Contoh: "NEWCO CELL", "CV GRACE MANDIRI UTAMA", dsb.
     * Dealer adalah pihak yang MENERBITKAN Credit Note / Invoice: nama di kop/judul paling atas, nama pemilik rekening ("A/n ..."), atau nama di tanda tangan / stempel.
     * CV TOP SELULAR, PT MEDIA SELULAR INDONESIA, dan PT RETAIL INDONESIA SELALU MAJU adalah distributor yang DITAGIH (biasanya tertulis setelah "Attention", "Kepada", "Bill To", atau "Ditujukan kepada"). Nama-nama itu BUKAN dealer: JANGAN PERNAH mengisi "dealer_name" dengan nama tersebut.
     * Pengecualian: Jika nama dealer di form diisi "-", ini berarti customer meminta sistem membaca nama dealer otomatis dari dokumen CN. Dalam kondisi ini, JANGAN tandai sebagai invalid, dan isi field "dealer_name" dengan nama dealer yang tertera di dokumen CN.
     * TOLERANSI TYPO / BEDA DIKIT (SANGAT PENTING):
       - Jika nama dealer di formulir dan dokumen intinya SAMA meski ada sedikit perbedaan ketik / typo kecil (contoh: "NEWCOO CELL" vs "NEWCO CELL" yang cuma kurang/lebih huruf O, "NEWCO CELLULAR" vs "NEWCO CELL", selisih 1-2 huruf, spasi, atau singkatan PT/CV/CELL), MAKA WAJIB DIANGGAP SAMA & VALID! JANGAN anggap mismatch dan JANGAN tandai slot CN sebagai invalid!
       - Set "dealer_mismatch": false, status slot CN tetap "valid".
     * HANYA jika Form Program diisi nama dealer yang BENAR-BENAR BERBEDA dan toko lain sama sekali (misal formulir diisi "ocean" / "BINTANG" tetapi pada dokumen CN tertera "NEWCO CELL"):
       - Set "dealer_mismatch": true
       - Tandai slot CN sebagai "invalid"
       - "status_potong_purchase": "BELUM BISA POTONG"
       - "cek_dokumen": "NAMA DEALER TIDAK SESUAI (CN)"
       - "keterangan": "Nama dealer di formulir ('[Nama Dealer Form]') berbeda dengan dokumen Credit Note ('[Nama Dealer Dokumen]'). Harap perbaiki atau isi '-' agar nama otomatis diambil dari dokumen."
       - Pada doc_validation.cn.message: "Nama dealer di dokumen ('[Nama Dealer Dokumen]') berbeda dengan Form ('[Nama Dealer Form]')."
   - Validasi Nama PKP & NPWP pada Faktur Pajak (SANGAT PENTING):
     * Selalu ekstrak Nama Pengusaha Kena Pajak pada Faktur Pajak ke field "faktur_pkp_name", nomor NPWP Pengusaha Kena Pajak pada Faktur Pajak ke "faktur_npwp", dan nomor NPWP dealer pada Credit Note ke "cn_npwp".
     * Nama penerbit pada Faktur Pajak tercantum pada bagian "Pengusaha Kena Pajak" -> "Nama" & "NPWP" (BUKAN pada bagian "Pembeli Barang Kena Pajak" seperti CV TOP SELULAR).
     * KHUSUS PRIBADI PKP (jenis_npwp mengandung "PRIBADI PKP") ATAU JIKA "nama_npwp" TERSEDIA PADA DATA INPUT:
       - Pada Faktur Pajak, nama Pengusaha Kena Pajak adalah NAMA NPWP / NAMA PEMILIK ("nama_npwp"), BUKAN nama toko ("dealer_name")!
       - Contoh: dealer di formulir & CN adalah "MITRA PONSEL" dengan jenis_npwp "PRIBADI PKP" dan nama_npwp "JULIANTO", maka pada Faktur Pajak tertera Pengusaha Kena Pajak Nama: "JULIANTO". INI COCOK & VALID! JANGAN PERNAH membandingkan Nama PKP pada Faktur Pajak dengan nama toko ("MITRA PONSEL") dan JANGAN PERNAH menandai slot faktur sebagai "invalid" apabila Nama PKP cocok dengan "nama_npwp" ("JULIANTO")!
       - Untuk PRIBADI PKP: cocokkan Nama PKP pada Faktur Pajak terhadap "nama_npwp" (dengan toleransi typo kecil/spasi). Jika tidak cocok dengan "nama_npwp" dan nomor NPWP juga tidak cocok, barulah tandai slot faktur "invalid" dengan pesan "Nama PKP pada Faktur Pajak ([Nama PKP]) tidak sesuai dengan Nama NPWP dealer ([nama_npwp])."
       - Untuk BADAN: Nama PKP pada Faktur Pajak valid apabila cocok dengan "nama_npwp" ATAU "dealer_name".
     * VALIDASI NOMOR NPWP: Jika nomor NPWP pada Faktur Pajak cocok dengan "npwp" data input ATAU cocok dengan nomor NPWP yang tertera pada Credit Note / Invoice (abaikan tanda titik/strip, angka 0 di depan untuk format 15 vs 16 digit, atau 6 nol di belakang NITKU), maka Faktur Pajak adalah SAH milik dealer yang sama -> status slot faktur WAJIB "valid"!
   - Dokumen bukan dokumen resmi program atau file acak (foto selfie, nota sembarangan, dll):
     * "is_complete": false
     * "cek_dokumen": Sebutkan dokumen yang salah upload, contoh: "DOKUMEN TIDAK SESUAI (FAKTUR)"
     * "status_potong_purchase": "BELUM BISA POTONG"
     * "keterangan": "File yang diunggah pada slot tersebut bukan dokumen resmi yang diminta."

5. KELENGKAPAN TANDA TANGAN & CAP STEMPEL (has_signature & has_stamp) - SANGAT PENTING:
   - SUMBER PENILAIAN: Nilai `has_signature` dan `has_stamp` HANYA dari dokumen **Credit Note / Invoice (CN)**! JANGAN PERNAH menilai dari Faktur Pajak — tulisan "Ditandatangani secara elektronik", QR code, atau nama penandatangan pada Faktur Pajak BUKAN tanda tangan dan BUKAN cap pada Credit Note / Invoice!
   - Ketentuan Tanda Tangan & Cap pada CN / Invoice:
     * ATURAN UTAMA: Dokumen CN / Invoice **SAH / AMAN** jika memiliki **tanda tangan / paraf dealer** (`has_signature: true`) **ATAU** memiliki **cap / stempel resmi toko / badan usaha** di area pengesahan (`has_stamp: true`).
     * POLA TANDA TANGAN MENIMPA CAP / STEMPEL: Sangat lazim bagi dealer/toko menandatangani atau memberi paraf pulpen langsung di atas / di dalam / melintang menimpa cap stempel toko (contoh: stempel merah/ungu/biru bertuliskan nama toko seperti "BERKAT", lalu di atasnya diguratkan tanda tangan atau paraf pulpen hitam/biru di bawah tulisan "PIHAK KEDUA" atau di atas nama toko). POLA SEPERTI INI SAH, VALID, DAN WAJIB DIANGGAP SEBAGAI DOKUMEN YANG SUDAH DITANDATANGANI DAN DICAP (`has_signature: true`, `has_stamp: true`)!
     * POLA CAP / STEMPEL SAJA TANPA CORETAN TTD: Jika di area pengesahan/tanda tangan CN sudah ada **cap / stempel resmi toko atau perusahaan** (`has_stamp: true`) walaupun tanpa coretan tanda tangan, dokumen TETAP **SAH / AMAN** (`is_complete: true`, `status_potong_purchase: "BISA DI POTONG"` jika syarat lain terpenuhi, `doc_validation.cn.status: "valid"`).
     * Area pengesahan / tanda tangan TIDAK HARUS bertuliskan "Hormat Kami": bisa bertuliskan "PIHAK KEDUA", "Dikeluarkan oleh", "Penerima", "Hormat Kami", "Toko", "Disetujui oleh", "Prepared By", atau langsung nama dealer (misal: "BERKAT CELL PURWAKARTA", "PT. AGRES INFO TEKNOLOGI") di bagian bawah dokumen.
     * Tanda tangan bisa berupa tanda tangan penuh, goresan pulpen, paraf, atau inisial yang dibubuhkan di area pengesahan, baik di atas stempel, di dalam stempel, maupun di dekat nama dealer.
     * YANG BUKAN TANDA TANGAN & BUKAN CAP (JANGAN PERNAH TERKECOH!):
       - Logo perusahaan / kop surat / ikon brand / barcode di bagian atas (header) dokumen (contoh: logo bulat merah di pojok kiri atas, logo biru DGI di pojok kiri atas, barcode di pojok kanan atas) adalah **LOGO KOP SURAT**, BUKAN cap/stempel pengesahan (`has_stamp: false`) dan BUKAN tanda tangan (`has_signature: false`)!
       - Garis bawah tanda tangan kosong (`____________`), kurung kosong `(            )`, tanggal ketikan komputer (mis. `Sabtu, 14/11/2026`), nama perusahaan/toko ketikan komputer (mis. `PT. AGRES INFO TEKNOLOGI`, `PT. DISTRIBUTOR GADGET INDONESIA`), atau jabatan ketikan komputer (mis. `(Head of Finance)`, `Prepared By:`, `Received By:`, `Disetujui oleh,`) yang area di atas/di dalamnya **POLOS PUTIH KOSONG** adalah **BELUM DITANDATANGANI & BELUM DICAP** (`has_signature: false`, `has_stamp: false`)!
     * DOKUMEN MULTI-HALAMAN (MIS. HALAMAN 1 INVOICE MSI + HALAMAN 2 INVOICE / NOTA DEALER):
       - Jika dokumen CN terdiri dari lebih dari 1 halaman (misal halaman 1 adalah Invoice MSI polos dan halaman 2 adalah Invoice dari dealer yang sudah bertanda tangan dan/atau berstempel resmi toko), MAKA DOKUMEN TERSEBUT **SAH / AMAN** (`has_signature: true` dan/atau `has_stamp: true`, `status_potong_purchase: "BISA DI POTONG"` jika syarat lain terpenuhi)!
       - HANYA tolak jika **SELURUH** halaman CN/Invoice (baik halaman 1 maupun halaman 2 dst.) benar-benar kosong tanpa tanda tangan dan tanpa cap/stempel sama sekali!
     * JIKA LEMBAR CN / INVOICE (termasuk semua halamannya bila multi-halaman) BENAR-BENAR POLOS/KOSONG TOTAL TANPA TANDA TANGAN & TANPA CAP SAMA SEKALI (`has_signature: false` DAN `has_stamp: false`):
       - "has_signature": false
       - "has_stamp": false
       - "is_complete": false
       - "status_potong_purchase": "BELUM BISA POTONG"
       - "cek_dokumen": Jika hanya TTD/cap yang kosong, isi "TTD BELUM ADA". Jika ada dokumen lain yang kurang, sebutkan bersamaan (misal "TTD & FAKTUR BELUM ADA").
       - "keterangan": "Dokumen Credit Note / Invoice belum ada tanda tangan maupun cap/stempel dari pihak dealer."
       - doc_validation.cn.status: "invalid"
       - doc_validation.cn.message: "Dokumen Credit Note / Invoice belum ada tanda tangan maupun cap/stempel dari pihak dealer."
       - "note_pph": Wajib mencantumkan "TTD?" (misal "TTD? CAP?").

Format Keluaran:
Wajib mengembalikan JSON murni TANPA pembungkus markdown ```json ``` dengan key berikut:
{
  "dealer_name": string | null,
  "dealer_mismatch": boolean,
  "cn_program_name": string | null,
  "cn_program_mismatch": boolean,
  "is_complete": boolean,
  "cek_dokumen": string,
  "status_potong_purchase": "BISA DI POTONG" | "BELUM BISA POTONG",
  "keterangan": string,
  "incentive": number | null,
  "dpp": number | null,
  "dpp_lain": number,
  "ppn": number,
  "nilai_pph": number | null,
  "net_pay": number | null,
  "cek_pajak_tarif_pph": number | null,
  "has_stamp": boolean,
  "has_signature": boolean,
  "has_npwp": boolean,
  "note_pph": string,
  "no_faktur": string | null,
  "tgl_faktur": string | null,
  "faktur_dpp": number | null,
  "faktur_dpp_lain": number | null,
  "faktur_ppn": number | null,
  "faktur_pkp_name": string | null,
  "faktur_npwp": string | null,
  "cn_npwp": string | null,
  "doc_validation": {
    "cn": { "status": "valid" | "swapped" | "invalid" | "empty", "actual_type": "cn" | "agr" | "faktur" | "other" | "none", "message": string },
    "faktur": { "status": "valid" | "swapped" | "invalid" | "empty", "actual_type": "cn" | "agr" | "faktur" | "other" | "none", "message": string }
  }
}
PROMPT;

        if ($multiProgramGuidance !== '') {
            return str_replace("\nFormat Keluaran:", $multiProgramGuidance."\n\nFormat Keluaran:", $basePrompt);
        }

        return $basePrompt;
    }

    /**
     * Build user prompt with submission data.
     */
    protected function buildUserPrompt(ProgramSubmission $submission): string
    {
        $isPkp = app(ProgramReconciliationService::class)->isPkpFromSubmission($submission);

        return json_encode([
            'id_real' => $submission->id_real ?: '-',
            'dealer_name' => $submission->dealer_name ?: '-',
            'program_name' => $submission->program_name ?: '-',
            'sales_name' => $submission->sales_name ?: '-',
            'status_pajak' => $isPkp ? 'PKP (Badan/Pribadi PKP - Wajib Faktur Pajak)' : 'NON PKP (Orang Pribadi - Tidak Wajib Faktur Pajak, Hanya Wajib CN & AGR)',
            'credit_note_url' => $submission->credit_note_url ?: '',
            'agreement_url' => $submission->agreement_url ?: '',
            'tax_invoice_url' => $submission->tax_invoice_url ?: '',
            'incentive' => $submission->incentive,
            'dpp' => $submission->dpp,
            'net_pay' => $submission->net_pay,
            'status_saat_ini' => $submission->status_potong_purchase ?: 'Belum ditentukan',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Parse raw string from AI into an associative array safely.
     */
    protected function parseJsonResponse(string $raw): array
    {
        $cleaned = trim($raw);

        // Remove markdown backticks if returned
        if (str_starts_with($cleaned, '```json')) {
            $cleaned = substr($cleaned, 7);
        } elseif (str_starts_with($cleaned, '```')) {
            $cleaned = substr($cleaned, 3);
        }

        if (str_ends_with($cleaned, '```')) {
            $cleaned = substr($cleaned, 0, -3);
        }

        $cleaned = trim($cleaned);

        $decoded = json_decode($cleaned, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        // Fallback: search for first { and last }
        $start = strpos($cleaned, '{');
        $end = strrpos($cleaned, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $sub = substr($cleaned, $start, $end - $start + 1);
            $decoded = json_decode($sub, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        throw new Exception("Gagal mem-parsing format respons JSON dari AI: {$raw}");
    }
}
