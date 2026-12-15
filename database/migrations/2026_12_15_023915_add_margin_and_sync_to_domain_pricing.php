<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A margin of the extension's own for the registrar price sync. Null: the
 * registrar's margin applies, as before. And whether the sync may write the
 * extension's prices at all: off keeps the operator's own numbers while the
 * registrar stays the one that registers the domain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_pricing', function (Blueprint $table) {
            if (! Schema::hasColumn('domain_pricing', 'margin_percent')) {
                $table->decimal('margin_percent', 8, 2)->nullable()->after('privacy_price');
            }
            if (! Schema::hasColumn('domain_pricing', 'sync_prices')) {
                $table->boolean('sync_prices')->default(true)->after('auto_registrar');
            }
        });
    }

    public function down(): void
    {
        Schema::table('domain_pricing', function (Blueprint $table) {
            foreach (['margin_percent', 'sync_prices'] as $column) {
                if (Schema::hasColumn('domain_pricing', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
