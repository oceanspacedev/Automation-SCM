<?php

namespace App\Http\Controllers;

use App\Area;
use App\Models\ArContact;
use App\Models\Dealer;
use App\Models\Region;
use App\Services\CompanyContext;
use App\Services\SpreadsheetExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Master AR:
 * - CV TOP SELULAR (legacy): satu AR per area (Jawa Barat, Jawa Tengah, dan Nasional untuk Motopad).
 * - PT MEDIA SELULAR INDONESIA (MSI): bisa beberapa staff AR di area Nasional dengan pembagian region masing-masing.
 */
class ArContactController extends Controller
{
    /**
     * List AR contacts of every area (plus selectable region options for MSI).
     */
    public function index(Request $request): JsonResponse
    {
        $isMsi = ! app(CompanyContext::class)->isLegacy();
        $query = $this->filteredQuery($request)->orderBy('area');

        if ($isMsi) {
            $query->orderBy('name');
        }

        $payload = [
            'success' => true,
            'data' => $query->get(),
        ];

        if ($isMsi) {
            $payload['region_options'] = $this->regionOptionsByArea();
        }

        return response()->json($payload);
    }

    /**
     * Export the AR list (with the current search) to Excel.
     */
    public function export(Request $request, SpreadsheetExport $export): StreamedResponse
    {
        $isMsi = ! app(CompanyContext::class)->isLegacy();

        if (! $isMsi) {
            return $export->download(
                'master_ar_'.now()->format('Ymd_His').'.xlsx',
                'Master AR',
                ['AREA', 'NAMA AR', 'NO WHATSAPP', 'STATUS'],
                $this->filteredQuery($request)->orderBy('area')->get()->map(fn (ArContact $arContact) => [
                    Region::masterAreaLabel($arContact->area, true),
                    $arContact->name,
                    $arContact->whatsapp,
                    $arContact->is_active ? 'Aktif' : 'Nonaktif',
                ])
            );
        }

        return $export->download(
            'master_ar_'.now()->format('Ymd_His').'.xlsx',
            'Master AR',
            ['AREA', 'REGION', 'NAMA AR', 'NO WHATSAPP', 'STATUS'],
            $this->filteredQuery($request)->orderBy('area')->orderBy('name')->get()->map(fn (ArContact $arContact) => [
                Region::masterAreaLabel($arContact->area, false),
                $arContact->handlesAllRegions() ? 'Semua Region' : implode(', ', $arContact->normalizedRegions()),
                $arContact->name,
                $arContact->whatsapp,
                $arContact->is_active ? 'Aktif' : 'Nonaktif',
            ])
        );
    }

    /**
     * AR contacts across all areas matching the list's search.
     *
     * @return Builder<ArContact>
     */
    private function filteredQuery(Request $request): Builder
    {
        $isMsi = ! app(CompanyContext::class)->isLegacy();
        $query = ArContact::withoutGlobalScope('area');

        if ($isMsi) {
            $query->where('brand', ArContact::resolveBrand());
        }

        if ($search = trim((string) $request->input('search'))) {
            $areas = collect(Region::allowedMasterAreas(! $isMsi))
                ->filter(fn (string $area) => str_contains(strtolower(Region::masterAreaLabel($area, ! $isMsi)), strtolower($search)));

            $query->where(function ($q) use ($search, $areas, $isMsi): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('whatsapp', 'like', "%{$search}%")
                    ->orWhereIn('area', $areas->all());

                if ($isMsi) {
                    $q->orWhere('regions', 'like', "%{$search}%");
                }
            });
        }

        return $query;
    }

    /**
     * Collect normalized region options grouped by area from Master Region, Master Dealer, and existing AR assignments.
     *
     * @return array<string, list<string>>
     */
    private function regionOptionsByArea(): array
    {
        $grouped = [];
        foreach (Area::forCompany() as $area) {
            $grouped[$area->value] = [];
        }

        $append = static function (string $area, ?string $rawRegion) use (&$grouped): void {
            if (! array_key_exists($area, $grouped)) {
                return;
            }
            $normalized = ArContact::normalizeRegion($rawRegion);
            if ($normalized !== null) {
                $grouped[$area][$normalized] = true;
            }
        };

        $brand = ArContact::resolveBrand();

        Region::withoutGlobalScope('area')
            ->when($brand !== '', fn ($q) => $q->where('brand', $brand))
            ->where('is_active', true)
            ->get(['area', 'name'])
            ->each(fn (Region $region) => $append((string) $region->area, $region->name));

        Dealer::withoutGlobalScopes(['area', 'brand'])
            ->when($brand !== '', fn ($q) => $q->where('brand', $brand))
            ->whereNotNull('region')
            ->distinct()
            ->get(['area', 'region'])
            ->each(fn (Dealer $dealer) => $append((string) $dealer->area, $dealer->region));

        ArContact::withoutGlobalScope('area')
            ->when($brand !== '', fn ($q) => $q->where('brand', $brand))
            ->get(['area', 'regions'])
            ->each(function (ArContact $contact) use ($append): void {
                foreach ($contact->normalizedRegions() as $region) {
                    $append((string) $contact->area, $region);
                }
            });

        foreach ($grouped as $area => $set) {
            $list = array_keys($set);
            sort($list, SORT_NATURAL | SORT_FLAG_CASE);
            $grouped[$area] = $list;
        }

        return $grouped;
    }

    public function store(Request $request): JsonResponse
    {
        $arContact = ArContact::create($this->validateArContact($request));

        return response()->json([
            'success' => true,
            'message' => 'AR berhasil ditambahkan.',
            'data' => $arContact,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $arContact = ArContact::withoutGlobalScope('area')->findOrFail($id);
        $arContact->update($this->validateArContact($request, $arContact->id, $arContact->brand));

        return response()->json([
            'success' => true,
            'message' => 'AR berhasil diperbarui.',
            'data' => $arContact,
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        ArContact::withoutGlobalScope('area')->findOrFail($id)->delete();

        return response()->json([
            'success' => true,
            'message' => 'AR berhasil dihapus.',
        ]);
    }

    public function toggleStatus(int $id): JsonResponse
    {
        $arContact = ArContact::withoutGlobalScope('area')->findOrFail($id);
        $arContact->update(['is_active' => ! $arContact->is_active]);

        return response()->json([
            'success' => true,
            'message' => 'Status AR berhasil diubah menjadi: '.($arContact->is_active ? 'Aktif' : 'Nonaktif'),
            'data' => $arContact,
        ]);
    }

    /**
     * @return array{area: string, brand?: string, regions?: list<string>|null, name: string, whatsapp: string, is_active?: bool}
     */
    private function validateArContact(Request $request, ?int $ignoreId = null, ?string $existingBrand = null): array
    {
        $companyContext = app(CompanyContext::class);
        $isLegacy = $companyContext->isLegacy();

        $request->merge([
            'area' => strtolower(trim((string) $request->input('area'))),
            'name' => trim((string) $request->input('name')),
            'whatsapp' => trim((string) $request->input('whatsapp')),
        ]);

        // CV TOP SELULAR tetap 1 AR per area (Jawa Barat, Jawa Tengah, dan Nasional untuk Motopad)
        if ($isLegacy) {
            $validated = $request->validate([
                'area' => ['required', Rule::in(Region::allowedMasterAreas(true)), Rule::unique('ar_contacts', 'area')->where('company_id', $companyContext->id())->ignore($ignoreId)],
                'name' => ['required', 'string', 'max:255'],
                'whatsapp' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s\-]{8,}$/'],
                'is_active' => ['boolean'],
            ], [
                'area.unique' => 'Area ini sudah punya AR. Edit AR area tersebut bila ingin mengganti.',
                'whatsapp.regex' => 'No WhatsApp hanya boleh berisi angka (boleh diawali +62 atau 08).',
            ]);
            $validated['regions'] = null;

            return $validated;
        }

        // PT MSI: boleh beberapa staff AR di area Nasional dengan pembagian region tanpa bentrok
        $validated = $request->validate([
            'area' => ['required', Rule::in(array_column(Area::forCompany(), 'value'))],
            'regions' => ['nullable', 'array'],
            'regions.*' => ['string', 'max:100'],
            'name' => ['required', 'string', 'max:255'],
            'whatsapp' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s\-]{8,}$/'],
            'is_active' => ['boolean'],
        ], [
            'whatsapp.regex' => 'No WhatsApp hanya boleh berisi angka (boleh diawali +62 atau 08).',
        ]);

        $regions = ArContact::normalizeRegions($validated['regions'] ?? null);
        $brand = ArContact::resolveBrand($existingBrand);

        $siblings = ArContact::withoutGlobalScope('area')
            ->where('brand', $brand)
            ->where('area', $validated['area'])
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get();

        if ($regions === null) {
            $catchAll = $siblings->first(fn (ArContact $contact): bool => $contact->handlesAllRegions());
            if ($catchAll !== null) {
                throw ValidationException::withMessages([
                    'regions' => "Area ini sudah memiliki AR untuk Semua Region ({$catchAll->name}). Pilih region tertentu untuk AR ini atau edit AR tersebut.",
                ]);
            }
        } else {
            foreach ($siblings as $sibling) {
                $overlap = array_values(array_intersect($regions, $sibling->normalizedRegions()));
                if ($overlap !== []) {
                    throw ValidationException::withMessages([
                        'regions' => 'Region '.implode(', ', $overlap)." sudah ditangani oleh AR {$sibling->name}.",
                    ]);
                }
            }
        }

        $validated['brand'] = $brand;
        $validated['regions'] = $regions;

        return $validated;
    }
}
