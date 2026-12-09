<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FIELDS = ['msi_remark_ii', 'msi_tanggal_program', 'msi_no_referensi_cn', 'msi_keterangan_potong_cn', 'msi_ket_tgl_status', 'msi_po_wo', 'msi_no_bill_wo', 'msi_cek_puput', 'msi_cek_1', 'msi_cek_2'];

    public function up(): void
    {
        Schema::table('data_programs', function (Blueprint $table): void {
            foreach (self::FIELDS as $field) {
                $table->text($field)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('data_programs', function (Blueprint $table): void {
            $table->dropColumn(self::FIELDS);
        });
    }
};
