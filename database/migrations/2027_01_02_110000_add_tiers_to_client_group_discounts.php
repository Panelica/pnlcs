<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Discount tiers by volume: a client group's discount on a product group can
 * grow with what the client holds or was invoiced there
 * (ClientGroupDiscountService). `basis` says what is measured - nothing
 * ('fixed', one percentage as before), the client's active products of the
 * product group, or the amount invoiced in it over the last month or year -
 * and each tier the percentage given from a threshold on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('client_group_discounts', 'basis')) {
            Schema::table('client_group_discounts', function (Blueprint $table) {
                $table->string('basis', 20)->default('fixed')->after('discount_percent');
            });
        }

        if (Schema::hasTable('client_group_discount_tiers')) {
            return;
        }

        Schema::create('client_group_discount_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_group_discount_id')->constrained('client_group_discounts')->cascadeOnDelete();
            $table->decimal('threshold', 12, 2);
            $table->decimal('discount_percent', 5, 2);
            $table->timestamps();
            $table->unique(['client_group_discount_id', 'threshold'], 'client_group_discount_tiers_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_group_discount_tiers');

        if (Schema::hasColumn('client_group_discounts', 'basis')) {
            Schema::table('client_group_discounts', function (Blueprint $table) {
                $table->dropColumn('basis');
            });
        }
    }
};
