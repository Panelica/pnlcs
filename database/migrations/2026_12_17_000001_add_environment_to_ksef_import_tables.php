<?php

use App\Models\AddonSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $environment = $this->currentEnvironment();

        if (! Schema::hasColumn('ksef_imported_invoices', 'environment')) {
            Schema::table('ksef_imported_invoices', function (Blueprint $table) {
                $table->string('environment', 20)->default('prod')->after('id');
            });
            DB::table('ksef_imported_invoices')->update(['environment' => $environment]);
        }

        if (! Schema::hasColumn('ksef_import_runs', 'environment')) {
            Schema::table('ksef_import_runs', function (Blueprint $table) {
                $table->string('environment', 20)->default('prod')->after('id');
            });
            DB::table('ksef_import_runs')->update(['environment' => $environment]);
        }

        $this->ensureIndexes();
    }

    public function down(): void
    {
        if (Schema::hasIndex('ksef_imported_invoices', 'ksef_imported_env_direction_issue_idx')) {
            Schema::table('ksef_imported_invoices', function (Blueprint $table) {
                $table->dropIndex('ksef_imported_env_direction_issue_idx');
            });
        }

        if (Schema::hasColumn('ksef_imported_invoices', 'environment')) {
            if (Schema::hasIndex('ksef_imported_invoices', ['environment', 'ksef_number'], 'unique')) {
                Schema::table('ksef_imported_invoices', function (Blueprint $table) {
                    $table->dropUnique(['environment', 'ksef_number']);
                });
            }

            if (! Schema::hasIndex('ksef_imported_invoices', ['ksef_number'], 'unique')) {
                Schema::table('ksef_imported_invoices', function (Blueprint $table) {
                    $table->unique('ksef_number');
                });
            }

            Schema::table('ksef_imported_invoices', function (Blueprint $table) {
                $table->dropColumn('environment');
            });
        }

        if (Schema::hasIndex('ksef_import_runs', 'ksef_import_runs_env_finished_idx')) {
            Schema::table('ksef_import_runs', function (Blueprint $table) {
                $table->dropIndex('ksef_import_runs_env_finished_idx');
            });
        }

        if (Schema::hasColumn('ksef_import_runs', 'environment')) {
            Schema::table('ksef_import_runs', function (Blueprint $table) {
                $table->dropColumn('environment');
            });
        }
    }

    private function ensureIndexes(): void
    {
        if (! Schema::hasIndex('ksef_imported_invoices', ['environment', 'ksef_number'], 'unique')) {
            if (Schema::hasIndex('ksef_imported_invoices', ['ksef_number'], 'unique')) {
                Schema::table('ksef_imported_invoices', function (Blueprint $table) {
                    $table->dropUnique(['ksef_number']);
                });
            }

            Schema::table('ksef_imported_invoices', function (Blueprint $table) {
                $table->unique(['environment', 'ksef_number']);
            });
        }

        if (! Schema::hasIndex('ksef_imported_invoices', 'ksef_imported_env_direction_issue_idx')) {
            Schema::table('ksef_imported_invoices', function (Blueprint $table) {
                $table->index(['environment', 'direction', 'issue_date'], 'ksef_imported_env_direction_issue_idx');
            });
        }

        if (! Schema::hasIndex('ksef_import_runs', 'ksef_import_runs_env_finished_idx')) {
            Schema::table('ksef_import_runs', function (Blueprint $table) {
                $table->index(['environment', 'finished_at'], 'ksef_import_runs_env_finished_idx');
            });
        }
    }

    private function currentEnvironment(): string
    {
        try {
            $stored = AddonSetting::getForAddon('ksef');
            $environment = (string) ($stored['environment'] ?? config('ksef.environment', 'prod'));
        } catch (\Throwable) {
            $environment = (string) config('ksef.environment', 'prod');
        }

        return in_array($environment, ['integration', 'demo', 'prod'], true) ? $environment : 'prod';
    }
};
