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
        Schema::table('dealers', function (Blueprint $table) {
            $table->string('city', 100)->nullable()->after('region');
            $table->string('daerah', 100)->nullable()->after('city');
            $table->string('rebate_phone', 50)->nullable()->after('telemarketing_phone');
            $table->string('dealer_status', 50)->nullable()->after('is_active');
            $table->string('dealer_category', 100)->nullable()->after('dealer_status');
            $table->string('promotor', 100)->nullable()->after('dealer_category');
            $table->string('non_promotor', 50)->nullable()->after('promotor');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dealers', function (Blueprint $table) {
            $table->dropColumn([
                'city',
                'daerah',
                'rebate_phone',
                'dealer_status',
                'dealer_category',
                'promotor',
                'non_promotor',
            ]);
        });
    }
};
