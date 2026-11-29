<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_addons', function (Blueprint $table) {
            $table->string('fulfillment_module')->nullable()->after('packages');
            $table->string('operation', 30)->nullable()->after('fulfillment_module');
            $table->string('parameter')->nullable()->after('operation');
            $table->string('value')->nullable()->after('parameter');
            $table->string('unit')->nullable()->after('value');
            $table->json('options')->nullable()->after('unit');
            $table->boolean('auto_fulfill')->default(false)->after('options');
        });
    }

    public function down(): void
    {
        Schema::table('product_addons', function (Blueprint $table) {
            $table->dropColumn([
                'fulfillment_module',
                'operation',
                'parameter',
                'value',
                'unit',
                'options',
                'auto_fulfill',
            ]);
        });
    }
};
