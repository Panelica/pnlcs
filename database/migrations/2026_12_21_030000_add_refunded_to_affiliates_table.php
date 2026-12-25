<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Traccia le commissioni affiliate rimborsate (reversed) separatamente
 * dal saldo lordo, cosi il saldo netto visualizzato e' balance - refunded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('affiliates', 'refunded')) {
            Schema::table('affiliates', function (Blueprint $table) {
                $table->decimal('refunded', 15, 2)->default(0)->after('withdrawn');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('affiliates', 'refunded')) {
            Schema::table('affiliates', function (Blueprint $table) {
                $table->dropColumn('refunded');
            });
        }
    }
};
