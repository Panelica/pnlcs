<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Two cheap spam screens for the public contact form that need no third
 * party: a honeypot field, and a minimum time between the form being rendered
 * and being posted.
 *
 * reCAPTCHA can cover the same form, but it sends every visitor's IP and
 * behaviour to Google and asks real people to prove themselves. Most
 * contact-form spam is a script that fills every input it finds and posts
 * instantly, which both of these catch without involving anyone else.
 *
 * The honeypot is always on: it costs a visitor nothing. The timing screen is
 * the operator's choice (Settings -> General -> Security), because how fast
 * is "too fast" depends on the form and on who fills it in.
 */
class FormSpamGuard
{
    /** The honeypot input's name. Plausible enough that a filler fills it. */
    public const FIELD = 'website_url';

    /** Where the render time rides, encrypted so it cannot be back-dated. */
    public const STAMP = 'form_opened';

    /** Seconds a form must have been open; 0 switches the timing screen off. */
    public const SETTING_MIN_SECONDS = 'FormGuardMinSeconds';

    public const MAX_MIN_SECONDS = 60;

    public function minSeconds(): int
    {
        return min(self::MAX_MIN_SECONDS, max(0, (int) Setting::get(self::SETTING_MIN_SECONDS, 0)));
    }

    /**
     * The encrypted render time to put in the form. Encrypted rather than
     * signed-plaintext so a bot cannot read the clock it has to beat.
     */
    public function stamp(): string
    {
        return Crypt::encryptString((string) time());
    }

    /**
     * Whether this request may go on: the honeypot is empty and, when a
     * minimum is set, the form was open at least that long.
     */
    public function passes(Request $request): bool
    {
        return $this->honeypotEmpty($request) && $this->oldEnough($request);
    }

    /**
     * Only a string can be an empty trap. `website_url[]=x` arrives as an
     * array, which is something filling the form rather than a visitor
     * leaving it alone, so it counts as filled rather than being cast.
     */
    private function honeypotEmpty(Request $request): bool
    {
        $value = $request->input(self::FIELD);

        return $value === null || (is_string($value) && trim($value) === '');
    }

    /**
     * A missing or unreadable stamp fails while the timing screen is on:
     * posting without one means the form was not rendered by us, which is the
     * case worth refusing.
     */
    private function oldEnough(Request $request): bool
    {
        $minimum = $this->minSeconds();

        if ($minimum === 0) {
            return true;
        }

        $opened = $this->openedAt($request);

        // A clock that reads the future is a tampered stamp, not a fast human.
        return $opened !== null
            && $opened <= time()
            && (time() - $opened) >= $minimum;
    }

    private function openedAt(Request $request): ?int
    {
        $stamp = $request->input(self::STAMP);

        // Anything but a non-empty string - missing, or an array - is not a
        // stamp we issued.
        if (! is_string($stamp) || $stamp === '') {
            return null;
        }

        try {
            $value = Crypt::decryptString($stamp);
        } catch (DecryptException) {
            return null;
        }

        return ctype_digit($value) ? (int) $value : null;
    }
}
