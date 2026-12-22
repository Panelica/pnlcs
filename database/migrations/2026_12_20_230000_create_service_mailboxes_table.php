<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The mailboxes of a service as its server reports them, for the warning
 * about mailboxes that are nearly full (MailboxUsageWarningService). Sizes in
 * bytes; a limit of 0 is a mailbox without one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('service_mailboxes')) {
            return;
        }

        Schema::create('service_mailboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            $table->string('address', 191);
            $table->unsignedBigInteger('used')->default(0);
            $table->unsignedBigInteger('limit')->default(0);
            $table->timestamp('warning_sent_at')->nullable();
            $table->timestamps();
            $table->unique(['service_id', 'address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_mailboxes');
    }
};
