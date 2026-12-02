<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('module_queue', function (Blueprint $table) {
            $table->timestamp('locked_until')->nullable()->after('next_attempt_at');
            $table->string('locked_by', 64)->nullable()->after('locked_until');
            $table->string('error_code', 64)->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('module_queue', function (Blueprint $table) {
            $table->dropColumn(['locked_until', 'locked_by', 'error_code']);
        });
    }
};
