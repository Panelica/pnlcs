<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where an invoice that was not issued here came from: "whmcs:1234" for the
 * WHMCS invoice with that id. A second run of the import finds the invoice by
 * it instead of making another.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('invoices', 'import_ref')) {
            return;
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->string('import_ref', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('invoices', 'import_ref')) {
            return;
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['import_ref']);
            $table->dropColumn('import_ref');
        });
    }
};
