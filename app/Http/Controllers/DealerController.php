<?php

namespace App\Http\Controllers;

use App\Jobs\ImportDealerFile;
use App\Models\Brand;
use App\Models\Dealer;
use App\Services\AreaContext;
use App\Services\BrandContext;
use App\Services\CompanyContext;
use App\Services\DealerEmailImportService;
use App\Services\DealerImportService;
use App\Services\SpreadsheetExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DealerController extends Controller
{
    /**
     * Start importing a file in the background (see ImportDealerFile): type "dealers" for the CV TOP master customer
     * file (every area; each store's area comes from its Big Area or Reffnote), "agreements" for a Data Program file
     * with the stores' agreements. Without a type the file decides.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:51200'],
            'replace_existing' => ['nullable', 'boolean'],
            'type' => ['nullable', Rule::in(['dealers', 'agreements'])],
            'brand' => ['nullable', 'string'],
        ], [
            'file.required' => 'Pilih file Excel terlebih dahulu.',
            'file.extensions' => 'File harus berformat .xlsx, .xls, atau .csv.',
            'file.max' => 'Ukuran file maksimal 50 MB.',
        ]);

        $brand = Dealer::resolveBrandForCurrentCompany($request->input('brand'));

        if (! ImportDealerFile::start($request->file('file'), $request->boolean('replace_existing'), (string) $request->user()?->email, $request->input('type'), $brand)) {
            return response()->json([
                'success' => false,
                'message' => 'Masih ada import yang berjalan. Tunggu sampai selesai, lalu coba lagi.',
                'status' => ImportDealerFile::status(),
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Import berjalan di background.',
            'status' => ImportDealerFile::status(),
        ], 202);
    }

    /**
     * Progress and result of the latest import.
     */
    public function importStatus(): JsonResponse
    {
        return response()->json(['success' => true, 'status' => ImportDealerFile::status(), 'can_resume' => ImportDealerFile::canResume()]);
    }

    /**
     * Continue an agreement import that failed or stopped, from its last saved batch of stores.
     */
    public function resumeImport(): JsonResponse
    {
        if (! ImportDealerFile::resume()) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada import agreement yang bisa dilanjutkan.',
                'status' => ImportDealerFile::status(),
                'can_resume' => false,
            ], 409);
        }

        return response()->json(['success' => true, 'status' => ImportDealerFile::status(), 'can_resume' => false], 202);
    }

    /**
     * Fill the stores' emails from an Excel file (Email + Kode BT / ID GS / Nama Dealer), in every area. With preview,
     * only report what would change. "choices" (JSON, file row => store id, 0 to skip) holds the stores picked in the
     * preview for rows whose name matches several stores or only resembles some.
     */
    public function importEmails(Request $request, DealerEmailImportService $importService): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:51200'],
            'choices' => ['nullable', 'json'],
            'brand' => ['nullable', 'string'],
        ], [
            'file.required' => 'Pilih file Excel terlebih dahulu.',
            'file.extensions' => 'File harus berformat .xlsx, .xls, atau .csv.',
            'file.max' => 'Ukuran file maksimal 50 MB.',
        ]);

        $choices = collect(json_decode((string) $request->input('choices', '{}'), true) ?: [])
            ->filter(fn ($dealerId, $row) => is_numeric($row) && is_numeric($dealerId))
            ->mapWithKeys(fn ($dealerId, $row) => [(int) $row => (int) $dealerId])
            ->all();

        $runImport = fn (): array => $importService->import(
            $request->file('file')->getRealPath(),
            previewOnly: $request->boolean('preview'),
            choices: $choices
        );

        try {
            $explicitBrand = $request->filled('brand') ? Brand::slugFromInput($request->input('brand')) : null;
            $result = Brand::usesMsiStyle($explicitBrand) && $request->filled('brand')
                ? app(BrandContext::class)->run(
                    $explicitBrand ?? app(BrandContext::class)->resolve(),
                    $runImport
                )
                : $runImport();
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (SpreadsheetException) {
            return response()->json(['success' => false, 'message' => 'File Excel tidak bisa dibaca.'], 422);
        }

        $changed = $result['filled'] + $result['updated'];

        return response()->json([
            'success' => true,
            'message' => $request->boolean('preview') ? "{$changed} email toko akan diisi atau diperbarui." : "{$changed} email toko diisi atau diperbarui.",
            'data' => $result,
        ]);
    }

    /**
     * Export the dealers of the selected area (with the list's search & filters) in the CV TOP master file layout,
     * so the file can be edited and imported again. The store's email and agreement are last "Email" and "Agreement"
     * columns (the agreement a short "Link AGR" that opens the document), which the import ignores.
     */
    public function export(Request $request, SpreadsheetExport $export, AreaContext $areaContext): StreamedResponse
    {
        $area = $areaContext->resolve();

        if (Brand::usesMsiStyle()) {
            $rowNumber = 0;
            $rows = $this->filteredQuery($request)->orderBy('dealer_name')->lazy()->map(function (Dealer $dealer) use (&$rowNumber): array {
                $rowNumber++;

                return [
                    $rowNumber,
                    $dealer->kode_bt,
                    $dealer->alias,
                    $dealer->sales_person,
                    $dealer->asm,
                    $dealer->region,
                    $dealer->dealer_status ?: ($dealer->is_active ? 'ACTIVE' : 'INACTIVE'),
                    $dealer->dealer_category,
                    $dealer->promotor,
                    $dealer->non_promotor,
                    $dealer->npwp,
                    $dealer->dealer_name,
                    $dealer->city,
                    $dealer->daerah,
                    $dealer->id_realme,
                    $dealer->gs_name,
                    $dealer->reffnote,
                    $dealer->telemarketing,
                    $dealer->address,
                    $dealer->npwp_type,
                    $dealer->telemarketing_phone,
                    $dealer->rebate_phone,
                    $dealer->email,
                    $dealer->agreement_url ? SpreadsheetExport::link($dealer->agreement_url, 'Link AGR') : null,
                ];
            });

            $brandSlug = app(BrandContext::class)->current();
            $fileSuffix = $brandSlug ? '_'.$brandSlug : '';
            $sheetTitle = $brandSlug ? 'Master Dealer '.strtoupper($brandSlug) : 'Master Dealer MSI';

            return $export->download(
                'master_dealer_msi'.$fileSuffix.'_'.now()->format('Ymd_His').'.xlsx',
                $sheetTitle,
                [
                    'NO',
                    'KODE CUST',
                    'ALIAS NAME',
                    'SALES',
                    'ASM',
                    'REGION',
                    'STATUS',
                    'KATEGORI DEALER',
                    'PROMOTOR',
                    'NON PROMOTOR',
                    'NPWP',
                    'DEALER NAME',
                    'KOTA',
                    'DAERAH',
                    'IDE DCR',
                    'DEALER NAME',
                    'R NOTE',
                    'TELEMARKETING',
                    'ALAMAT',
                    'DEALER TYPE',
                    'No. Tlp Telemarketing',
                    'No. Tlp Rebate',
                    'EMAIL',
                    'AGREEMENT',
                ],
                $rows
            );
        }

        $rows = $this->filteredQuery($request)->orderBy('dealer_name')->lazy()->map(fn (Dealer $dealer) => [
            $dealer->kode_bt,
            $dealer->dealer_name,
            $dealer->alias,
            $dealer->address,
            $dealer->id_realme,
            $dealer->gs_name,
            $dealer->is_active ? 'Enabled' : 'Disabled',
            $dealer->npwp,
            $dealer->npwp_name,
            $dealer->reffnote,
            $dealer->npwp_type,
            $dealer->telemarketing,
            $dealer->telemarketing_phone,
            $dealer->region,
            $dealer->sales_person,
            $dealer->email,
            $dealer->agreement_url ? SpreadsheetExport::link($dealer->agreement_url, 'Link AGR') : null,
        ]);

        return $export->download(
            'master_dealer_'.$area->value.'_'.now()->format('Ymd_His').'.xlsx',
            'Master Dealer '.$area->label(),
            ['ID Customer', 'Nama Customer', 'Alias', 'Alamat', 'ID GS', 'Nama GS', 'Status GS', 'NPWP/NIK', 'NAMA NPWP/NIK', 'Reffnote', 'Jenis NPWP', 'Telemarketing', 'No. WA Telemarketing', 'Big Area', 'SALES AREA', 'Email', 'Agreement'],
            $rows
        );
    }

    /**
     * Dealers of the selected area matching the list's search, region and status filters.
     *
     * @return Builder<Dealer>
     */
    private function filteredQuery(Request $request): Builder
    {
        $query = Dealer::query();

        if ($search = trim((string) $request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('id_realme', 'like', "%{$search}%")
                    ->orWhere('dealer_name', 'like', "%{$search}%")
                    ->orWhere('kode_bt', 'like', "%{$search}%")
                    ->orWhere('alias', 'like', "%{$search}%")
                    ->orWhere('gs_name', 'like', "%{$search}%")
                    ->orWhere('telemarketing', 'like', "%{$search}%")
                    ->orWhere('sales_person', 'like', "%{$search}%")
                    ->when(Brand::usesMsiStyle(), fn ($sub) => $sub
                        ->orWhere('asm', 'like', "%{$search}%")
                        ->orWhere('reffnote', 'like', "%{$search}%")
                        ->orWhere('city', 'like', "%{$search}%")
                        ->orWhere('daerah', 'like', "%{$search}%")
                        ->orWhere('dealer_category', 'like', "%{$search}%")
                        ->orWhere('dealer_status', 'like', "%{$search}%")
                        ->orWhere('npwp', 'like', "%{$search}%")
                        ->orWhere('telemarketing_phone', 'like', "%{$search}%")
                        ->orWhere('rebate_phone', 'like', "%{$search}%")
                        ->orWhere('address', 'like', "%{$search}%"))
                    ->orWhere('pic_name', 'like', "%{$search}%")
                    ->orWhere('whatsapp', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($region = trim((string) $request->input('region'))) {
            if ($region !== 'all') {
                $query->where('region', $region);
            }
        }

        if ($request->input('agreement') === 'yes') {
            $query->whereNotNull('agreement_url')->where('agreement_url', '!=', '');
        } elseif ($request->input('agreement') === 'no') {
            $query->where(fn (Builder $q) => $q->whereNull('agreement_url')->orWhere('agreement_url', ''));
        }

        if ($request->input('email') === 'yes') {
            $query->whereNotNull('email')->where('email', '!=', '');
        } elseif ($request->input('email') === 'no') {
            $query->where(fn (Builder $q) => $q->whereNull('email')->orWhere('email', ''));
        }

        if ($request->has('is_active') && $request->input('is_active') !== 'all' && $request->input('is_active') !== null) {
            $isActive = filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN);
            $query->where('is_active', $isActive);
        }

        return $query;
    }

    /**
     * Download the rows the last import skipped (with the reason), to complete and import again.
     */
    public function downloadSkippedImportRows(DealerImportService $importer): BinaryFileResponse
    {
        abort_unless(is_file($importer->skippedRowsPath()), 404, 'Belum ada daftar dealer yang dilewati.');

        return response()->download($importer->skippedRowsPath(), 'dealer-belum-diimport.xlsx');
    }

    /**
     * Display a listing of dealers with search, filter, and stats.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) $request->input('per_page', 25), 100);
        $dealers = $this->filteredQuery($request)->orderBy('dealer_name')->paginate($perPage);

        $stats = [
            'total' => Dealer::count(),
            'active' => Dealer::where('is_active', true)->count(),
        ];

        $regions = Dealer::whereNotNull('region')
            ->where('region', '!=', '')
            ->distinct()
            ->orderBy('region')
            ->pluck('region');

        return response()->json([
            'success' => true,
            'data' => $dealers,
            'stats' => $stats,
            'regions' => $regions,
        ]);
    }

    /**
     * Lookup dealer for fast autofill in Google Form Program or invoices.
     * Publicly accessible without authentication.
     */
    public function lookup(Request $request): JsonResponse
    {
        $idRealme = trim((string) $request->input('id_realme'));
        $dealerName = trim((string) $request->input('dealer_name'));

        if (empty($idRealme) && empty($dealerName)) {
            return response()->json([
                'success' => false,
                'found' => false,
                'message' => 'Parameter id_realme atau dealer_name diperlukan.',
            ], 400);
        }

        $dealer = null;

        // 1. Exact match on kode BT first (unique), then ID Realme (may be shared by several stores)
        if (! empty($idRealme)) {
            $dealer = Dealer::query()
                ->where('is_active', true)
                ->whereIn('kode_bt', array_unique([Dealer::normalizeKodeBt($idRealme), strtoupper($idRealme)]))
                ->first()
                ?? Dealer::query()
                    ->where('is_active', true)
                    ->where('id_realme', $idRealme)
                    ->first();
        }

        // 2. If not found, try matching by dealer_name
        if (! $dealer && ! empty($dealerName) && $dealerName !== '-') {
            $dealer = Dealer::query()
                ->where('is_active', true)
                ->where(function ($q) use ($dealerName) {
                    $q->where('dealer_name', $dealerName)
                        ->orWhere('dealer_name', 'like', "%{$dealerName}%");
                })
                ->first();
        }

        if (! $dealer) {
            return response()->json([
                'success' => true,
                'found' => false,
                'message' => 'Dealer tidak ditemukan di Master Dealer.',
            ]);
        }

        return response()->json([
            'success' => true,
            'found' => true,
            'data' => [
                'id' => $dealer->id,
                'id_realme' => $dealer->id_realme,
                'dealer_name' => $dealer->dealer_name,
                'kode_bt' => $dealer->kode_bt,
                'region' => $dealer->region,
                'whatsapp' => $dealer->whatsapp,
                'address' => $dealer->address,
                'npwp' => $dealer->npwp,
                'npwp_name' => $dealer->npwp_name,
                'npwp_type' => $dealer->npwp_type,
                'is_pkp' => $dealer->isPkp(),
                'telemarketing' => $dealer->telemarketing,
                'sales_person' => $dealer->sales_person,
                'has_agreement' => filled($dealer->agreement_url),
            ],
        ]);
    }

    /**
     * Fast autocomplete suggestions for search input.
     */
    public function searchSuggestions(Request $request): JsonResponse
    {
        $q = trim((string) $request->input('query'));
        $region = trim((string) $request->input('region'));
        $limit = min((int) $request->input('limit', 50), 100);
        $offset = max((int) $request->input('offset', 0), 0);

        $query = Dealer::where('is_active', true)
            ->whereNotNull('dealer_name')
            ->whereRaw('LENGTH(TRIM(dealer_name)) >= 2')
            ->whereNotIn('dealer_name', ['.', ',', '-', '/', '..', '...', 'n/a', 'N/A'])
            ->where('dealer_name', 'not like', '.%')
            ->where('dealer_name', 'not like', ',%')
            ->where('dealer_name', 'not like', '-%');

        if (! empty($region) && $region !== 'all') {
            $query->where('region', $region);
        }

        if (! empty($q)) {
            $kodeBt = Dealer::normalizeKodeBt($q);
            $query->where(function ($sub) use ($q, $kodeBt) {
                $sub->where('id_realme', 'like', "%{$q}%")
                    ->orWhere('dealer_name', 'like', "%{$q}%")
                    ->orWhere('alias', 'like', "%{$q}%")
                    ->orWhere('gs_name', 'like', "%{$q}%")
                    ->orWhere('kode_bt', 'like', "%{$q}%")
                    ->orWhere('kode_bt', 'like', "%{$kodeBt}%");
            });
        }

        // Jumlah semua toko yang cocok; daftar dikirim per halaman (offset) supaya form bisa memuat lanjutannya
        $total = (clone $query)->count();

        // Toko tanpa ID Realme (ID GS) memakai kode BT sebagai ID-nya; link agreement & email tidak dikirim ke form publik
        $suggestions = $query->orderBy('dealer_name')
            ->orderBy('id')
            ->offset($offset)
            ->limit($limit)
            ->get(['id', 'id_realme', 'dealer_name', 'region', 'kode_bt', 'whatsapp', 'npwp_type', 'sales_person', 'agreement_url', 'email'])
            ->map(fn (Dealer $dealer) => [
                ...Arr::except($dealer->toArray(), ['agreement_url', 'email']),
                'id_realme' => $dealer->id_realme ?: $dealer->kode_bt,
                'is_pkp' => $dealer->isPkp(),
                'has_agreement' => filled($dealer->agreement_url),
                'has_email' => filled($dealer->email),
                // Email lengkap tidak dikirim ke form publik; cukup versi tersamar sebagai tanda sudah terisi
                'email_masked' => $dealer->maskedEmail(),
            ]);

        return response()->json([
            'success' => true,
            'data' => $suggestions,
            'total' => $total,
        ]);
    }

    /**
     * Store a newly created dealer.
     */
    public function store(Request $request): JsonResponse
    {
        $payload = $this->validateDealer($request) + ['is_active' => true];
        if (Brand::usesMsiStyle($payload['brand'] ?? null)) {
            $payload = $this->applyMsiRegionTelemarketingFallback($payload);
        }

        $dealer = Dealer::create($payload);

        if (Brand::usesMsiStyle($dealer->brand ?: null) && ! empty($dealer->region) && ! empty($dealer->telemarketing)) {
            Dealer::fillMissingTelemarketingByRegion($dealer->region);
        }

        return response()->json([
            'success' => true,
            'message' => 'Master Dealer berhasil ditambahkan.',
            'data' => $dealer->fresh(),
        ], 201);
    }

    /**
     * Update the specified dealer.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $dealer = Dealer::findOrFail($id);
        $payload = $this->validateDealer($request, $dealer);
        if (Brand::usesMsiStyle($payload['brand'] ?? ($dealer->brand ?: null))) {
            $payload = $this->applyMsiRegionTelemarketingFallback($payload);
        }

        $dealer->update($payload);

        if (Brand::usesMsiStyle($dealer->brand ?: null) && ! empty($dealer->region) && ! empty($dealer->telemarketing)) {
            Dealer::fillMissingTelemarketingByRegion($dealer->region);
        }

        return response()->json([
            'success' => true,
            'message' => 'Master Dealer berhasil diperbarui.',
            'data' => $dealer->fresh(),
        ]);
    }

    /**
     * Fill blank MSI telemarketing fields from existing dealers in the same region.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function applyMsiRegionTelemarketingFallback(array $payload): array
    {
        $region = trim((string) ($payload['region'] ?? ''));
        $tele = trim((string) ($payload['telemarketing'] ?? ''));

        if ($region !== '' && ($tele === '' || $tele === '-')) {
            $resolved = Dealer::defaultTelemarketingForRegion($region, isset($payload['brand']) ? (string) $payload['brand'] : null);
            if ($resolved !== null) {
                $payload['telemarketing'] = $resolved['telemarketing'];
                $phone = trim((string) ($payload['telemarketing_phone'] ?? ''));
                if ($phone === '' || $phone === '-') {
                    $payload['telemarketing_phone'] = $resolved['telemarketing_phone'];
                }
            }
        }

        return $payload;
    }

    /**
     * Validate dealer input. Kode BT is the unique key; ID Realme is optional and may be shared by several stores.
     *
     * @return array<string, mixed>
     */
    protected function validateDealer(Request $request, ?Dealer $dealer = null): array
    {
        $request->merge(['kode_bt' => Dealer::normalizeKodeBt($request->input('kode_bt'))]);
        $explicitBrand = $request->filled('brand') ? Brand::slugFromInput($request->input('brand')) : null;
        $usesMsiStyle = Brand::usesMsiStyle($explicitBrand ?? ($dealer?->brand ?: null));
        $targetBrand = $usesMsiStyle
            ? ($explicitBrand ?? ($dealer?->brand ?: app(BrandContext::class)->resolve()))
            : '';

        $validated = $request->validate([
            'brand' => ['nullable', 'string', 'max:50'],
            'kode_bt' => [
                'required',
                'string',
                'max:100',
                Rule::unique('dealers', 'kode_bt')
                    ->where('company_id', app(CompanyContext::class)->id())
                    ->where('brand', $targetBrand)
                    ->ignore($dealer?->id),
            ],
            'dealer_name' => ['required', 'string', 'max:255'],
            'alias' => ['nullable', 'string', 'max:255'],
            'id_realme' => ['nullable', 'string', 'max:100'],
            'gs_name' => ['nullable', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'daerah' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string'],
            'npwp' => ['nullable', 'string', 'max:50'],
            'npwp_name' => ['nullable', 'string', 'max:255'],
            'npwp_type' => ['nullable', 'string', 'max:50'],
            'reffnote' => ['nullable', 'string', 'max:255'],
            'telemarketing' => ['nullable', 'string', 'max:255'],
            'telemarketing_phone' => ['nullable', 'string', 'max:50'],
            'rebate_phone' => ['nullable', 'string', 'max:50'],
            'sales_person' => ['nullable', 'string', 'max:255'],
            'asm' => ['nullable', 'string', 'max:255'],
            'dealer_status' => ['nullable', 'string', 'max:50'],
            'dealer_category' => ['nullable', 'string', 'max:100'],
            'promotor' => ['nullable', 'string', 'max:100'],
            'non_promotor' => ['nullable', 'string', 'max:50'],
            'whatsapp' => ['nullable', 'string', 'max:50'],
            'email' => [
                'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $parts = preg_split('/[,;\s]+/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);
                    foreach ($parts as $part) {
                        if (filter_var($part, FILTER_VALIDATE_EMAIL) === false) {
                            $fail("Format email '{$part}' tidak valid.");
                        }
                    }
                },
            ],
            'pic_name' => ['nullable', 'string', 'max:150'],
            'agreement_url' => ['nullable', 'url', 'max:1000'],
            'is_active' => ['boolean'],
        ], [
            'kode_bt.required' => 'Kode BT wajib diisi.',
            'kode_bt.unique' => 'Kode BT sudah terdaftar di Master Dealer.',
            'agreement_url.url' => 'Link agreement harus berupa URL, misalnya https://drive.google.com/...',
        ]);

        // Catat kapan agreement toko diganti
        if (array_key_exists('agreement_url', $validated)) {
            $validated['agreement_url'] = $validated['agreement_url'] ? trim($validated['agreement_url']) : null;
            if ($validated['agreement_url'] !== $dealer?->agreement_url) {
                $validated['agreement_updated_at'] = $validated['agreement_url'] ? now() : null;
            }
        }

        $validated['dealer_name'] = trim($validated['dealer_name']);
        foreach (['id_realme', 'region', 'npwp_type', 'dealer_status'] as $field) {
            if (array_key_exists($field, $validated)) {
                $validated[$field] = $validated[$field] ? strtoupper(trim($validated[$field])) : null;
            }
        }
        if (array_key_exists('email', $validated)) {
            $validated['email'] = $validated['email'] ? strtolower(trim((string) $validated['email'])) : null;
        }

        $validated['brand'] = $targetBrand;

        return $validated;
    }

    /**
     * Remove the specified dealer.
     */
    public function destroy(int $id): JsonResponse
    {
        $dealer = Dealer::findOrFail($id);
        $dealer->delete();

        return response()->json([
            'success' => true,
            'message' => 'Master Dealer berhasil dihapus.',
        ]);
    }

    /**
     * Toggle active status.
     */
    public function toggleStatus(int $id): JsonResponse
    {
        $dealer = Dealer::findOrFail($id);
        $dealer->is_active = ! $dealer->is_active;

        if (Brand::usesMsiStyle($dealer->brand ?: null)) {
            if (! $dealer->is_active) {
                $dealer->dealer_status = 'INACTIVE';
            } elseif (in_array(strtoupper((string) $dealer->dealer_status), ['', 'INACTIVE', 'NONAKTIF', 'NON AKTIF', 'DISABLED', 'TUTUP'], true)) {
                $dealer->dealer_status = 'ACTIVE';
            }
        }

        $dealer->save();

        return response()->json([
            'success' => true,
            'message' => 'Status Dealer berhasil diperbarui.',
            'data' => $dealer,
        ]);
    }
}
