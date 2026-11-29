<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_item_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('invoice_item_groups')->nullOnDelete();
            $table->string('name');
            $table->timestamps();

            $table->index(['parent_id', 'name']);
        });

        Schema::table('invoice_products', function (Blueprint $table) {
            $table->foreignId('invoice_item_group_id')
                ->nullable()
                ->after('tax_rule_id')
                ->constrained('invoice_item_groups')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invoice_item_group_id');
        });

        Schema::dropIfExists('invoice_item_groups');
    }
};
