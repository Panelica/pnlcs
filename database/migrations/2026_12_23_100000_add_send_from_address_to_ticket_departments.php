<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a department's ticket mail is sent from the department's own address
 * (#696). Off, also for a department that has an address: until now that
 * address was only read from, and its domain may not let this server send.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ticket_departments', 'send_from_address')) {
            Schema::table('ticket_departments', function (Blueprint $table) {
                $table->boolean('send_from_address')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ticket_departments', 'send_from_address')) {
            Schema::table('ticket_departments', function (Blueprint $table) {
                $table->dropColumn('send_from_address');
            });
        }
    }
};
