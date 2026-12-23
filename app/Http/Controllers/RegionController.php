<?php

namespace App\Http\Controllers;

use App\Models\Region;
use App\Services\AreaContext;
use App\Services\CompanyContext;
use App\Services\SpreadsheetExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RegionController extends Controller
{
    public function __construct(protected AreaContext $areaContext) {}

    /**
     * List regions of the selected area.
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->filteredQuery($request)->orderBy('name')->get(),
        ]);
    }

    /**
     * Export the regions of the selected area (with the list's search) to Excel.
     */
    public function export(Request $request, SpreadsheetExport $export): StreamedResponse
    {
        $area = $this->resolveArea($request);
        $isLegacy = app(CompanyContext::class)->isLegacy();
        $brand = Region::resolveBrand();
        $areaLabel = Region::masterAreaLabel($area, $isLegacy);

        return $export->download(
            ($isLegacy ? 'master_region_'.$area : 'master_region_msi_'.$brand).'_'.now()->format('Ymd_His').'.xlsx',
            $isLegacy ? 'Master Region '.$areaLabel : 'Master Region '.strtoupper($brand),
            ['REGION', 'STATUS'],
            $this->filteredQuery($request)->orderBy('name')->get()->map(fn (Region $region) => [
                $region->name,
                $region->is_active ? 'Aktif' : 'Nonaktif',
            ])
        );
    }

    /**
     * Regions of the selected area (and brand for PT MSI) matching the list's search and status filters.
     *
     * @return Builder<Region>
     */
    private function filteredQuery(Request $request): Builder
    {
        $brand = Region::resolveBrand();
        $query = Region::withoutGlobalScope('area')
            ->when($brand !== '', fn ($q) => $q->where('brand', $brand))
            ->where('area', $this->resolveArea($request));

        if ($search = trim((string) $request->input('search'))) {
            $query->where('name', 'like', "%{$search}%");
        }

        if ($request->filled('is_active') && $request->input('is_active') !== 'all') {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        return $query;
    }

    /**
     * Active region names of the selected area / brand (for dropdowns).
     */
    public function options(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => Region::activeNamesFor(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $area = $this->resolveArea($request);
        $brand = Region::resolveBrand();
        $request->merge(['name' => strtoupper(trim((string) $request->input('name')))]);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('regions', 'name')
                    ->where('company_id', app(CompanyContext::class)->id())
                    ->where('brand', $brand)
                    ->where('area', $area),
            ],
            'is_active' => ['boolean'],
        ]);

        $region = Region::create([
            'brand' => $brand,
            'area' => $area,
            'name' => $validated['name'],
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Region berhasil ditambahkan.',
            'data' => $region,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $region = Region::withoutGlobalScope('area')->findOrFail($id);
        $brand = Region::resolveBrand($region->brand);
        $request->merge(['name' => strtoupper(trim((string) $request->input('name')))]);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('regions', 'name')
                    ->where('company_id', app(CompanyContext::class)->id())
                    ->where('brand', $brand)
                    ->where('area', $region->area)
                    ->ignore($region->id),
            ],
            'is_active' => ['boolean'],
        ]);

        $region->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Region berhasil diperbarui.',
            'data' => $region,
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        Region::withoutGlobalScope('area')->findOrFail($id)->delete();

        return response()->json([
            'success' => true,
            'message' => 'Region berhasil dihapus.',
        ]);
    }

    public function toggleStatus(int $id): JsonResponse
    {
        $region = Region::withoutGlobalScope('area')->findOrFail($id);
        $region->update(['is_active' => ! $region->is_active]);

        return response()->json([
            'success' => true,
            'message' => 'Status region berhasil diubah menjadi: '.($region->is_active ? 'Aktif' : 'Nonaktif'),
            'data' => $region,
        ]);
    }

    /**
     * Resolve the Master Region area code, supporting 'nasional' for CV TOP Motopad.
     */
    private function resolveArea(Request $request): string
    {
        $raw = strtolower(trim((string) (
            $request->header('X-Area')
            ?? $request->query('area')
            ?? $request->input('area')
            ?? ''
        )));

        if ($raw === Region::NATIONAL_AREA && app(CompanyContext::class)->isLegacy()) {
            return Region::NATIONAL_AREA;
        }

        return $this->areaContext->resolve()->value;
    }
}
