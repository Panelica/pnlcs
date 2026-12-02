<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The stored card a service's renewals are charged to, when it is not the
 * client's default. Null means the default, as before.
 *
 * No foreign key, like invoices.pay_method_id: payment_methods are soft
 * deleted, so a cascade would never fire. PaymentMethod::remove() clears it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('services', 'pay_method_id')) {
            return;
        }

        Schema::table('services', function (Blueprint $table) {
            $table->unsignedBigInteger('pay_method_id')->nullable()->after('payment_method');
            $table->index('pay_method_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('services', 'pay_method_id')) {
            return;
        }

        Schema::table('services', function (Blueprint $table) {
            $table->dropIndex(['pay_method_id']);
            $table->dropColumn('pay_method_id');
        });
    }
};
