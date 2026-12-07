<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a product's free domain also renews free, while the service stays
 * on a cycle that gives it (Product::renewsFreeDomain). Off: the first term
 * alone is free, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('products', 'free_domain_renewals')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->boolean('free_domain_renewals')->default(false)->after('free_domain_cycles');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('products', 'free_domain_renewals')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('free_domain_renewals');
        });
    }
};
