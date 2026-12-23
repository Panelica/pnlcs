<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-staff interface preferences, starting with the ticket reply order.
 * A JSON column rather than one column per preference: the next one should
 * not need another migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('admins', 'preferences')) {
            return;
        }

        Schema::table('admins', function (Blueprint $table) {
            $table->json('preferences')->nullable()->after('language');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('admins', 'preferences')) {
            return;
        }

        Schema::table('admins', function (Blueprint $table) {
            $table->dropColumn('preferences');
        });
    }
};
