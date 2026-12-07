<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The service a domain renews free with (Product::renewsFreeDomain), so its
 * renewals stay free while that service does and are charged once it stops.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('domains', 'included_with_service_id')) {
            return;
        }

        Schema::table('domains', function (Blueprint $table) {
            $table->unsignedBigInteger('included_with_service_id')->nullable()->after('order_id')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('domains', 'included_with_service_id')) {
            return;
        }

        Schema::table('domains', function (Blueprint $table) {
            $table->dropIndex(['included_with_service_id']);
            $table->dropColumn('included_with_service_id');
        });
    }
};
