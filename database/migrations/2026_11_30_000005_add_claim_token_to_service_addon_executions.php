<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_addon_executions', function (Blueprint $table) {
            $table->string('claim_token', 64)->nullable()->after('idempotency_key');
            $table->index('claim_token');
        });
    }

    public function down(): void
    {
        Schema::table('service_addon_executions', function (Blueprint $table) {
            $table->dropIndex(['claim_token']);
            $table->dropColumn('claim_token');
        });
    }
};
