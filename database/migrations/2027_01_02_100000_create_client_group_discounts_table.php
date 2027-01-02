<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The discount a client group gets on one product group, when it is not the
 * group's general discount (ClientGroup::discountFor): one row per client
 * group and product group. No row: the general discount applies.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('client_group_discounts')) {
            return;
        }

        Schema::create('client_group_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_group_id')->constrained('client_groups')->cascadeOnDelete();
            $table->foreignId('product_group_id')->constrained('product_groups')->cascadeOnDelete();
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->timestamps();
            $table->unique(['client_group_id', 'product_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_group_discounts');
    }
};
