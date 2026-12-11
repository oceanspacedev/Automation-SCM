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
        Schema::table('whatsapp_logs', function (Blueprint $table): void {
            $table->string('message_id')->nullable()->after('provider_message_id');
            $table->string('provider_status', 40)->nullable()->index()->after('status');
            $table->text('provider_error')->nullable()->after('error_message');
            $table->timestamp('delivered_at')->nullable()->after('provider_error');
            $table->timestamp('checked_at')->nullable()->after('delivered_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whatsapp_logs', function (Blueprint $table): void {
            $table->dropIndex(['provider_status']);
            $table->dropColumn(['message_id', 'provider_status', 'provider_error', 'delivered_at', 'checked_at']);
        });
    }
};
