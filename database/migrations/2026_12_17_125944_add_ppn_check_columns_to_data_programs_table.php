<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('data_programs', function (Blueprint $table) {
            $table->string('cek_ppn', 100)->nullable()->after('note_pph');
            $table->decimal('selisih_ppn', 16, 2)->nullable()->after('cek_ppn');
            $table->string('note_ppn', 255)->nullable()->after('selisih_ppn');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('data_programs', function (Blueprint $table) {
            $table->dropColumn(['cek_ppn', 'selisih_ppn', 'note_ppn']);
        });
    }
};
