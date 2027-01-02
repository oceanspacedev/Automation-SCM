<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('team_contacts') && ! Schema::hasColumn('team_contacts', 'brands')) {
            Schema::table('team_contacts', function (Blueprint $table): void {
                $table->json('brands')->nullable()->after('team');
            });
        }

        $this->backfillMsiScmBrands();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('team_contacts') && Schema::hasColumn('team_contacts', 'brands')) {
            Schema::table('team_contacts', function (Blueprint $table): void {
                $table->dropColumn('brands');
            });
        }
    }

    /**
     * Assign default per-brand routing for existing PT MSI (company_id != 1) Tim SCM contacts:
     * - Ade Sumarna: Tecno, Itel, Villaon
     * - Muhamad Taopik: Motopad, Motorola
     */
    private function backfillMsiScmBrands(): void
    {
        if (! Schema::hasTable('team_contacts') || ! Schema::hasColumn('team_contacts', 'brands')) {
            return;
        }

        $contacts = DB::table('team_contacts')
            ->where('company_id', '!=', 1)
            ->where('team', 'scm')
            ->whereNull('brands')
            ->get(['id', 'name', 'whatsapp']);

        $now = now();
        foreach ($contacts as $contact) {
            $name = strtolower(trim((string) $contact->name));
            $digits = preg_replace('/\D+/', '', (string) $contact->whatsapp) ?? '';

            $brands = null;
            if (str_contains($name, 'ade sumarna') || str_ends_with($digits, '81936172924')) {
                $brands = ['tecno', 'itel', 'villaon'];
            } elseif (str_contains($name, 'taopik') || str_ends_with($digits, '83873293784')) {
                $brands = ['motopad', 'motorola'];
            }

            if ($brands !== null) {
                DB::table('team_contacts')
                    ->where('id', $contact->id)
                    ->update([
                        'brands' => json_encode($brands),
                        'updated_at' => $now,
                    ]);
            }
        }
    }
};
