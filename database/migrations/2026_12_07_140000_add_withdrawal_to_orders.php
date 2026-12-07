<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A consumer's online withdrawal from an order (WithdrawalController):
 * when it was received, from where, and the ticket that asks staff to act on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'withdrawal_requested_at')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('withdrawal_requested_at')->nullable();
            $table->string('withdrawal_ip', 45)->nullable();
            $table->unsignedBigInteger('withdrawal_ticket_id')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('orders', 'withdrawal_requested_at')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['withdrawal_requested_at', 'withdrawal_ip', 'withdrawal_ticket_id']);
        });
    }
};
