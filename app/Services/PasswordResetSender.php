<?php

namespace App\Services;

use App\Http\Controllers\Client\EmailVerificationController;
use App\Mail\PasswordResetMail;
use App\Models\User;
use App\Support\MailLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Send a customer login a link to choose a new password.
 *
 * The forgot-password form and the API's resetpassword both do this, so it is
 * done here once: the token is stored only as a hash, and a delivery failure is
 * logged without the token in it.
 */
class PasswordResetSender
{
    /** Returns false when no login has that address; nothing is sent then. */
    public function send(string $email): bool
    {
        $user = User::where('email', $email)->first();
        if (! $user) {
            return false;
        }

        // A sign-up whose address nobody has proven: at most one mail a day
        // reaches it, so a bot that typed a stranger's address cannot turn
        // this form on them. The reset link proves the mailbox as the
        // verification does, so a customer who signed up and forgot the
        // password still gets in, the next day at the latest.
        if ($user->signup_verification_pending && ! $user->hasVerifiedEmail()
            && ! EmailVerificationController::claimDailyMail($user)) {
            return true;
        }

        $token = Str::random(64);
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            ['token' => Hash::make($token), 'created_at' => now()]
        );
        // Not route(): that takes its host from the request, and a mail link
        // must come from the address this installation is configured with.
        $resetUrl = MailLink::route('client.password.reset', ['token' => $token]).'?email='.urlencode($email);

        try {
            Mail::to($email)->send(new PasswordResetMail($resetUrl, $email));
        } catch (\Throwable $e) {
            // Never log the token; only the delivery failure.
            Log::error('Password reset email failed for '.$email.': '.$e->getMessage());
        }

        return true;
    }
}
