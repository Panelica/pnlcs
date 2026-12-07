<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A change of product keeps the configurable options the service will have on
 * the new product: those the customer chose on the change page, or the ones
 * carried over from the old product. Empty for the changes made before this.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('upgrades', 'options')) {
            return;
        }

        Schema::table('upgrades', function (Blueprint $table) {
            $table->text('options')->nullable()->after('new_value');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('upgrades', 'options')) {
            return;
        }

        Schema::table('upgrades', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
