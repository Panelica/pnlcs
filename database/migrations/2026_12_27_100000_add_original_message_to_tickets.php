<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An emailed reply that was trimmed keeps the email as it arrived in
 * ticket_replies.original_message (#627). A split can make such a reply the
 * opening message of a new ticket, which had no place for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tickets', 'original_message')) {
            Schema::table('tickets', function (Blueprint $table) {
                $table->longText('original_message')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tickets', 'original_message')) {
            Schema::table('tickets', function (Blueprint $table) {
                $table->dropColumn('original_message');
            });
        }
    }
};
