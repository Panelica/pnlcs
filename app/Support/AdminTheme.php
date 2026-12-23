<?php

namespace App\Support;

use Illuminate\Support\Facades\Vite;

/**
 * The dark theme of the admin area. It is off, whatever the system prefers,
 * until a member of staff turns it on in the user menu; the switch writes the
 * cookie, so the choice is per browser and holds on the sign-in pages too.
 */
final class AdminTheme
{
    public const COOKIE = 'pnlcs_admin_theme';

    /**
     * The address of the dark stylesheet, or null when the assets were built
     * before it existed. The area is light then and offers no switch; naming
     * the file in @vite would answer every admin page with an error.
     */
    public static function darkSheet(): ?string
    {
        return rescue(fn () => Vite::asset('resources/css/admin-dark.css'), null, false) ?: null;
    }

    public static function isDark(): bool
    {
        return request()->cookie(self::COOKIE) === 'dark' && self::darkSheet() !== null;
    }
}
