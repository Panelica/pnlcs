<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A credit note is an invoice with negative amounts that takes back, in whole
 * or in part, an invoice already issued: it names that invoice here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('invoices', 'credited_invoice_id')) {
            return;
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('credited_invoice_id')->nullable()->after('source_invoice_id')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('invoices', 'credited_invoice_id')) {
            return;
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex(['credited_invoice_id']);
            $table->dropColumn('credited_invoice_id');
        });
    }
};
