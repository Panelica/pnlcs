<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff edit or remove a single ticket message (#559).
 *
 * `editor` on tickets and ticket_replies was there for it and never written:
 * it now holds who last changed the message. `edited_at` says when, since
 * updated_at moves for other reasons too. A removed reply keeps its row with
 * `removed_at`, so the thread shows where a message was. An edit keeps the
 * text it replaced in ticket_message_revisions.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tickets', 'edited_at')) {
            Schema::table('tickets', function (Blueprint $table) {
                $table->timestamp('edited_at')->nullable();
            });
        }

        if (! Schema::hasColumn('ticket_replies', 'edited_at')) {
            Schema::table('ticket_replies', function (Blueprint $table) {
                $table->timestamp('edited_at')->nullable();
                $table->timestamp('removed_at')->nullable();
            });
        }

        if (! Schema::hasTable('ticket_message_revisions')) {
            Schema::create('ticket_message_revisions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
                // Null: the ticket's opening message.
                $table->foreignId('ticket_reply_id')->nullable()->constrained('ticket_replies')->cascadeOnDelete();
                $table->longText('message');
                // Who made the edit that replaced this text.
                $table->string('editor')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_message_revisions');

        if (Schema::hasColumn('ticket_replies', 'edited_at')) {
            Schema::table('ticket_replies', function (Blueprint $table) {
                $table->dropColumn(['edited_at', 'removed_at']);
            });
        }

        if (Schema::hasColumn('tickets', 'edited_at')) {
            Schema::table('tickets', function (Blueprint $table) {
                $table->dropColumn('edited_at');
            });
        }
    }
};
