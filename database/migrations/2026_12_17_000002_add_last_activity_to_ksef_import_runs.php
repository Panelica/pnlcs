<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ksef_import_runs', 'last_activity_at')) {
            Schema::table('ksef_import_runs', function (Blueprint $table) {
                $table->timestamp('last_activity_at')->nullable()->after('finished_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ksef_import_runs', 'last_activity_at')) {
            Schema::table('ksef_import_runs', function (Blueprint $table) {
                $table->dropColumn('last_activity_at');
            });
        }
    }
};
