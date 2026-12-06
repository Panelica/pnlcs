<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A product may promise a notice before a service suspended over an unpaid
 * invoice is ended: the customer is told the date that many days ahead, and
 * the service ends on that date and not before. The service keeps when the
 * notice went out and the date it named.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'terminate_notice_days')) {
            Schema::table('products', function (Blueprint $table) {
                $table->unsignedSmallInteger('terminate_notice_days')->nullable()->after('terminate_after_days');
            });
        }

        if (! Schema::hasColumn('services', 'termination_notice_sent_at')) {
            Schema::table('services', function (Blueprint $table) {
                $table->timestamp('termination_notice_sent_at')->nullable()->after('termination_date');
                $table->date('termination_notice_date')->nullable()->after('termination_notice_sent_at');
            });
        }
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn(['termination_notice_sent_at', 'termination_notice_date']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('terminate_notice_days');
        });
    }
};
