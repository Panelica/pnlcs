<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A removed reply keeps none of its text; this brings earlier removals in line. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('ticket_replies')
            ->whereNotNull('removed_at')
            ->whereNotNull('original_message')
            ->update(['original_message' => null]);
    }

    public function down(): void
    {
        // Removed text is not brought back.
    }
};
