<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keep only the new text of an emailed ticket reply (#627).
 *
 * A reply sent from a mail program carries the whole earlier conversation
 * under the new text. The import now cuts it, per department and on by
 * default; `original_message` keeps the reply as it arrived whenever something
 * was cut, so staff can read it when the cut was wrong.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ticket_departments', 'import_trim_quotes')) {
            Schema::table('ticket_departments', function (Blueprint $table) {
                $table->boolean('import_trim_quotes')->default(true);
            });
        }

        if (! Schema::hasColumn('ticket_replies', 'original_message')) {
            Schema::table('ticket_replies', function (Blueprint $table) {
                $table->longText('original_message')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ticket_departments', 'import_trim_quotes')) {
            Schema::table('ticket_departments', function (Blueprint $table) {
                $table->dropColumn('import_trim_quotes');
            });
        }

        if (Schema::hasColumn('ticket_replies', 'original_message')) {
            Schema::table('ticket_replies', function (Blueprint $table) {
                $table->dropColumn('original_message');
            });
        }
    }
};
