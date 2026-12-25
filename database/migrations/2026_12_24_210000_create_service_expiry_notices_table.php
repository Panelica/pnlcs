<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The expiry notices sent for a service that ends without renewing
 * (ServiceExpiryNoticeService): one row per notice, so each is sent once for
 * an end date and a later end date is told again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('service_expiry_notices')) {
            return;
        }

        Schema::create('service_expiry_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            $table->date('ends_on');
            $table->unsignedSmallInteger('days_before');
            $table->timestamps();
            $table->unique(['service_id', 'ends_on', 'days_before']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_expiry_notices');
    }
};
