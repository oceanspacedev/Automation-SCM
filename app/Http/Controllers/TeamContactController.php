<?php

namespace App\Http\Controllers;

use App\Models\TeamContact;
use App\Services\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Master Tim Pajak, SCM & AP: members of the tax, SCM, and AP teams, one list for every area.
 */
class TeamContactController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => TeamContact::query()
                ->orderByRaw("CASE team WHEN 'tax' THEN 1 WHEN 'scm' THEN 2 WHEN 'manager_scm' THEN 3 WHEN 'ap' THEN 4 ELSE 5 END")
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $teamContact = TeamContact::create($this->validateTeamContact($request));

        return response()->json([
            'success' => true,
            'message' => TeamContact::LABELS[$teamContact->team].' berhasil ditambahkan.',
            'data' => $teamContact,
        ], 201);
    }

    public function update(Request $request, int|string $id): JsonResponse
    {
        $teamContact = TeamContact::findOrFail($id);
        $teamContact->update($this->validateTeamContact($request));

        return response()->json([
            'success' => true,
            'message' => TeamContact::LABELS[$teamContact->team].' berhasil diperbarui.',
            'data' => $teamContact,
        ]);
    }

    public function destroy(int|string $id): JsonResponse
    {
        $teamContact = TeamContact::findOrFail($id);
        $teamContact->delete();

        return response()->json([
            'success' => true,
            'message' => TeamContact::LABELS[$teamContact->team].' berhasil dihapus.',
        ]);
    }

    public function toggleStatus(int|string $id): JsonResponse
    {
        $teamContact = TeamContact::findOrFail($id);
        $teamContact->update(['is_active' => ! $teamContact->is_active]);

        return response()->json([
            'success' => true,
            'message' => 'Status berhasil diubah menjadi: '.($teamContact->is_active ? 'Aktif' : 'Nonaktif'),
            'data' => $teamContact,
        ]);
    }

    /**
     * @return array{team: string, name: string, whatsapp: string, brands?: list<string>|null, is_active?: bool}
     */
    private function validateTeamContact(Request $request): array
    {
        $isMsi = ! app(CompanyContext::class)->isLegacy();

        $request->merge([
            'name' => trim((string) $request->input('name')),
            'whatsapp' => trim((string) $request->input('whatsapp')),
        ]);

        $rules = [
            'team' => ['required', Rule::in(array_keys(TeamContact::LABELS))],
            'name' => ['required', 'string', 'max:255'],
            'whatsapp' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s\-]{8,}$/'],
            'is_active' => ['boolean'],
        ];

        if ($isMsi) {
            $rules['brands'] = ['nullable', 'array'];
            $rules['brands.*'] = ['required', 'string', 'max:50', 'regex:/^[a-zA-Z0-9-]+$/'];
        }

        $validated = $request->validate($rules, [
            'whatsapp.regex' => 'No WhatsApp hanya boleh berisi angka (boleh diawali +62 atau 08).',
        ]);

        if ($isMsi) {
            if (array_key_exists('brands', $validated)) {
                $validated['brands'] = TeamContact::normalizeBrands($validated['brands']);
            }
        } else {
            $validated['brands'] = null;
        }

        return $validated;
    }
}
