<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_addons', function (Blueprint $table) {
            $table->json('fulfillment_config')->nullable()->after('notes');
            $table->string('fulfillment_status', 30)->default('not_configured')->after('status');
            $table->timestamp('fulfilled_at')->nullable()->after('fulfillment_status');
            $table->text('fulfillment_error')->nullable()->after('fulfilled_at');

            $table->index('fulfillment_status');
        });
    }

    public function down(): void
    {
        Schema::table('service_addons', function (Blueprint $table) {
            $table->dropIndex(['fulfillment_status']);
            $table->dropColumn([
                'fulfillment_config',
                'fulfillment_status',
                'fulfilled_at',
                'fulfillment_error',
            ]);
        });
    }
};
