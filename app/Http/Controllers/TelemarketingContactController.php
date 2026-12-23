<?php

namespace App\Http\Controllers;

use App\Models\Dealer;
use App\Models\Region;
use App\Models\TelemarketingContact;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\SpreadsheetExport;
use App\Services\TelemarketingContactSyncService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Master Telemarketing: one telemarketing WA contact per region, automatically synced to Dealers and Users.
 */
class TelemarketingContactController extends Controller
{
    public function __construct(protected TelemarketingContactSyncService $syncService) {}

    /**
     * List telemarketing contacts with per-region dealer counts and available region options.
     */
    public function index(Request $request): JsonResponse
    {
        $brand = TelemarketingContact::resolveBrand();

        $dealerCounts = Dealer::withoutGlobalScopes(['area', 'brand'])
            ->when($brand !== '', fn ($q) => $q->where('brand', $brand))
            ->whereNotNull('region')
            ->where('region', '!=', '')
            ->selectRaw('UPPER(TRIM(region)) as region_key, COUNT(*) as total')
            ->groupBy('region_key')
            ->pluck('total', 'region_key');

        $contacts = $this->filteredQuery($request)
            ->orderBy('region')
            ->get()
            ->map(function (TelemarketingContact $contact) use ($dealerCounts): TelemarketingContact {
                $contact->setAttribute('dealer_count', (int) ($dealerCounts[$contact->region] ?? 0));

                return $contact;
            });

        $regions = Region::withoutGlobalScope('area')
            ->when($brand !== '', fn ($q) => $q->where('brand', $brand))
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name')
            ->merge(
                Dealer::withoutGlobalScopes(['area', 'brand'])
                    ->when($brand !== '', fn ($q) => $q->where('brand', $brand))
                    ->whereNotNull('region')
                    ->where('region', '!=', '')
                    ->where('region', '!=', '-')
                    ->distinct()
                    ->pluck('region')
            )
            ->map(fn (string $name): string => strtoupper(trim($name)))
            ->filter()
            ->unique()
            ->sort()
            ->values();

        return response()->json([
            'success' => true,
            'data' => $contacts,
            'regions' => $regions,
        ]);
    }

    /**
     * Export Master Telemarketing contacts to Excel.
     */
    public function export(Request $request, SpreadsheetExport $export): StreamedResponse
    {
        return $export->download(
            'master_telemarketing_'.now()->format('Ymd_His').'.xlsx',
            'Master Telemarketing',
            ['REGION', 'NAMA TELEMARKETING', 'NO WHATSAPP', 'STATUS'],
            $this->filteredQuery($request)->orderBy('region')->get()->map(fn (TelemarketingContact $contact): array => [
                $contact->region,
                $contact->name,
                $contact->whatsapp,
                $contact->is_active ? 'Aktif' : 'Nonaktif',
            ])
        );
    }

    /**
     * Import Master Telemarketing contacts from Excel (.xlsx, .xls, .csv) and sync Dealers & Users.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:10240'],
        ], [
            'file.required' => 'Pilih file Excel terlebih dahulu.',
            'file.extensions' => 'File harus berformat .xlsx, .xls, atau .csv.',
            'file.max' => 'Ukuran file maksimal 10 MB.',
        ]);

        try {
            $reader = IOFactory::createReaderForFile($request->file('file')->getRealPath());
            $reader->setReadDataOnly(true);
            $rows = $reader->load($request->file('file')->getRealPath())->getActiveSheet()->toArray(null, true, false, false);
        } catch (SpreadsheetException) {
            return response()->json(['success' => false, 'message' => 'File Excel tidak bisa dibaca.'], 422);
        }

        [$headerIndex, $columns] = $this->detectImportHeaders($rows);
        if ($headerIndex === null || ! isset($columns['region'], $columns['name'], $columns['whatsapp'])) {
            return response()->json([
                'success' => false,
                'message' => 'Header tidak ditemukan. Pastikan ada kolom REGION, NAMA TELEMARKETING, dan NO WHATSAPP.',
            ], 422);
        }

        $summary = [
            'created' => 0,
            'updated' => 0,
            'dealers_updated' => 0,
            'data_programs_updated' => 0,
            'users_created' => 0,
            'users_updated' => 0,
            'skipped' => [],
        ];

        $brand = TelemarketingContact::resolveBrand();

        DB::transaction(function () use ($rows, $headerIndex, $columns, $brand, &$summary): void {
            foreach (array_slice($rows, $headerIndex + 1, preserve_keys: true) as $index => $row) {
                $region = strtoupper(trim((string) ($row[$columns['region']] ?? '')));
                $name = Str::squish((string) ($row[$columns['name']] ?? ''));
                $whatsapp = trim((string) ($row[$columns['whatsapp']] ?? ''));

                if ($region === '' && $name === '' && $whatsapp === '') {
                    continue;
                }

                if ($region === '' || $name === '' || $whatsapp === '') {
                    $summary['skipped'][] = ['row' => $index + 1, 'region' => $region, 'reason' => 'Region, Nama, atau No. WhatsApp kosong.'];

                    continue;
                }

                if (preg_match('/^\+?[\d\s\-]{8,}$/', $whatsapp) !== 1 || User::normalizeWhatsapp($whatsapp) === null) {
                    $summary['skipped'][] = ['row' => $index + 1, 'region' => $region, 'reason' => 'Format No. WhatsApp tidak valid.'];

                    continue;
                }

                $isActive = true;
                if (isset($columns['status'])) {
                    $statusRaw = strtolower(trim((string) ($row[$columns['status']] ?? '')));
                    if (in_array($statusRaw, ['nonaktif', 'inactive', 'tidak aktif', '0', 'false', 'no'], true)) {
                        $isActive = false;
                    }
                }

                $existing = TelemarketingContact::query()
                    ->when($brand !== '', fn ($q) => $q->where('brand', $brand))
                    ->where('region', $region)
                    ->first();
                $previousWhatsapp = $existing?->whatsapp;
                $previousName = $existing?->name;

                if ($existing !== null) {
                    $existing->update([
                        'name' => $name,
                        'whatsapp' => $whatsapp,
                        'is_active' => $isActive,
                    ]);
                    $contact = $existing;
                    $summary['updated']++;
                } else {
                    $contact = TelemarketingContact::create([
                        'brand' => $brand,
                        'region' => $region,
                        'name' => $name,
                        'whatsapp' => $whatsapp,
                        'is_active' => $isActive,
                    ]);
                    $summary['created']++;
                }

                $sync = $this->syncService->sync($contact, $previousWhatsapp, $previousName);
                $summary['dealers_updated'] += $sync['dealers_updated'];
                $summary['data_programs_updated'] += $sync['data_programs_updated'];
                if ($sync['user_action'] === 'created') {
                    $summary['users_created']++;
                } elseif ($sync['user_action'] === 'updated') {
                    $summary['users_updated']++;
                }
            }
        });

        $totalImported = $summary['created'] + $summary['updated'];

        return response()->json([
            'success' => true,
            'message' => "{$totalImported} kontak Telemarketing berhasil diimport ({$summary['dealers_updated']} dealer diperbarui).",
            'data' => $summary,
        ]);
    }

    /**
     * Store a new Master Telemarketing contact and sync it to dealers & user accounts.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateContact($request);

        [$contact, $sync] = DB::transaction(function () use ($validated): array {
            $contact = TelemarketingContact::create($validated);

            return [$contact, $this->syncService->sync($contact)];
        });

        return response()->json([
            'success' => true,
            'message' => $this->formatSyncMessage('Telemarketing berhasil ditambahkan', $sync),
            'data' => $contact,
            'sync' => $sync,
        ], 201);
    }

    /**
     * Update a Master Telemarketing contact and sync changes to dealers & user accounts.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $contact = TelemarketingContact::findOrFail($id);
        $previousWhatsapp = $contact->whatsapp;
        $previousName = $contact->name;
        $validated = $this->validateContact($request, $contact->id, $contact->brand);

        $sync = DB::transaction(function () use ($contact, $validated, $previousWhatsapp, $previousName): array {
            $contact->update($validated);

            return $this->syncService->sync($contact, $previousWhatsapp, $previousName);
        });

        return response()->json([
            'success' => true,
            'message' => $this->formatSyncMessage('Telemarketing berhasil diperbarui', $sync),
            'data' => $contact,
            'sync' => $sync,
        ]);
    }

    /**
     * Delete a Master Telemarketing contact.
     */
    public function destroy(int $id): JsonResponse
    {
        TelemarketingContact::findOrFail($id)->delete();

        return response()->json([
            'success' => true,
            'message' => 'Telemarketing berhasil dihapus.',
        ]);
    }

    /**
     * Toggle active status of a Master Telemarketing contact and sync accordingly.
     */
    public function toggleStatus(int $id): JsonResponse
    {
        $contact = TelemarketingContact::findOrFail($id);

        $sync = DB::transaction(function () use ($contact): array {
            $contact->update(['is_active' => ! $contact->is_active]);

            return $this->syncService->sync($contact);
        });

        return response()->json([
            'success' => true,
            'message' => 'Status telemarketing berhasil diubah menjadi: '.($contact->is_active ? 'Aktif' : 'Nonaktif'),
            'data' => $contact,
            'sync' => $sync,
        ]);
    }

    /**
     * Filter contacts matching the list search query.
     *
     * @return Builder<TelemarketingContact>
     */
    private function filteredQuery(Request $request): Builder
    {
        $brand = TelemarketingContact::resolveBrand();
        $query = TelemarketingContact::query()
            ->when($brand !== '', fn ($q) => $q->where('brand', $brand));

        if ($search = trim((string) $request->input('search'))) {
            $query->where(fn ($q) => $q->where('region', 'like', "%{$search}%")
                ->orWhere('name', 'like', "%{$search}%")
                ->orWhere('whatsapp', 'like', "%{$search}%"));
        }

        return $query;
    }

    /**
     * Validate and normalize request payload for Master Telemarketing.
     *
     * @return array{brand: string, region: string, name: string, whatsapp: string, is_active?: bool}
     */
    private function validateContact(Request $request, ?int $ignoreId = null, ?string $existingBrand = null): array
    {
        $brand = TelemarketingContact::resolveBrand($existingBrand);

        $request->merge([
            'region' => strtoupper(trim((string) $request->input('region'))),
            'name' => Str::squish((string) $request->input('name')),
            'whatsapp' => trim((string) $request->input('whatsapp')),
        ]);

        $validated = $request->validate([
            'region' => [
                'required',
                'string',
                'max:100',
                Rule::unique('telemarketing_contacts', 'region')
                    ->where('company_id', app(CompanyContext::class)->id())
                    ->where('brand', $brand)
                    ->ignore($ignoreId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'whatsapp' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s\-]{8,}$/'],
            'is_active' => ['boolean'],
        ], [
            'region.unique' => 'Region ini sudah punya kontak Telemarketing. Edit kontak region tersebut bila ingin mengganti.',
            'whatsapp.regex' => 'No WhatsApp hanya boleh berisi angka (boleh diawali +62 atau 08).',
        ]);

        $validated['brand'] = $brand;

        return $validated;
    }

    /**
     * Build a human-readable confirmation message describing the dealer and user sync outcome.
     *
     * @param  array{dealers_updated: int, data_programs_updated: int, user_action: string}  $sync
     */
    private function formatSyncMessage(string $prefix, array $sync): string
    {
        $parts = [];
        if ($sync['dealers_updated'] > 0) {
            $parts[] = "{$sync['dealers_updated']} dealer diperbarui";
        }
        if ($sync['data_programs_updated'] > 0) {
            $parts[] = "{$sync['data_programs_updated']} Data Program diperbarui";
        }
        if ($sync['user_action'] === 'created') {
            $parts[] = 'akun User Telemarketing dibuat';
        } elseif ($sync['user_action'] === 'updated') {
            $parts[] = 'akun User Telemarketing diperbarui';
        }

        return $parts === [] ? "{$prefix}." : "{$prefix} (".implode(', ', $parts).').';
    }

    /**
     * Locate header row and column indexes for Master Telemarketing Excel import.
     *
     * @param  array<int, array<int, mixed>>  $rows
     * @return array{0: ?int, 1: array<string, int>}
     */
    private function detectImportHeaders(array $rows): array
    {
        $aliases = [
            'region' => ['region'],
            'name' => ['nama telemarketing', 'telemarketing', 'nama', 'name'],
            'whatsapp' => ['no whatsapp', 'no wa', 'whatsapp', 'no tlp telemarketing', 'no telp', 'no hp'],
            'status' => ['status', 'aktif', 'is active'],
        ];

        foreach (array_slice($rows, 0, 10, true) as $rowIndex => $row) {
            $columns = [];
            foreach ($row as $colIndex => $cell) {
                $normalized = strtolower(trim((string) preg_replace('/[\s._-]+/', ' ', (string) $cell)));
                foreach ($aliases as $field => $names) {
                    if (! isset($columns[$field]) && in_array($normalized, $names, true)) {
                        $columns[$field] = (int) $colIndex;
                    }
                }
            }
            if (isset($columns['region'], $columns['name'], $columns['whatsapp'])) {
                return [$rowIndex, $columns];
            }
        }

        return [null, []];
    }
}
