<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A login opened through the sign-up form whose address is not proven yet.
 *
 * Bots fill sign-up forms with a stranger's address, then ask for a password
 * reset and open a ticket, so every form they reach mails that stranger.
 * While this is set the address gets the verification mail and nothing else:
 * the welcome waits for the verification, and the reset form sends at most one
 * mail a day. Logins staff open, or that existed before, stay false and keep
 * the reset link they set their password from.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'signup_verification_pending')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('signup_verification_pending')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'signup_verification_pending')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('signup_verification_pending');
            });
        }
    }
};
