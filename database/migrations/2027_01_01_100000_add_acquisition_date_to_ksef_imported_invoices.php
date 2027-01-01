<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ksef_imported_invoices', 'acquisition_date')) {
            Schema::table('ksef_imported_invoices', function (Blueprint $table) {
                $table->date('acquisition_date')->nullable()->after('invoicing_date');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ksef_imported_invoices', 'acquisition_date')) {
            Schema::table('ksef_imported_invoices', function (Blueprint $table) {
                $table->dropColumn('acquisition_date');
            });
        }
    }
};
