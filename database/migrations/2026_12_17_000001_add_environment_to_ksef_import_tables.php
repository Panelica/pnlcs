<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ksef_imported_invoices', function (Blueprint $table) {
            $table->string('environment', 20)->default('prod')->after('id');
            $table->dropUnique(['ksef_number']);
            $table->unique(['environment', 'ksef_number']);
            $table->index(['environment', 'direction', 'issue_date'], 'ksef_imported_env_direction_issue_idx');
        });

        Schema::table('ksef_import_runs', function (Blueprint $table) {
            $table->string('environment', 20)->default('prod')->after('id');
            $table->index(['environment', 'finished_at'], 'ksef_import_runs_env_finished_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ksef_import_runs', function (Blueprint $table) {
            $table->dropIndex('ksef_import_runs_env_finished_idx');
            $table->dropColumn('environment');
        });

        Schema::table('ksef_imported_invoices', function (Blueprint $table) {
            $table->dropIndex('ksef_imported_env_direction_issue_idx');
            $table->dropUnique(['environment', 'ksef_number']);
            $table->unique('ksef_number');
            $table->dropColumn('environment');
        });
    }
};
