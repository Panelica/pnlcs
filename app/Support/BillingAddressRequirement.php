<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Who has to give a billing address: street, city and postcode.
 *
 * Installations differ on this, so it is a setting rather than one rule:
 *
 * - everywhere: registration, checkout, the client's own profile and the
 *   admin forms all require it;
 * - clients (the default): required wherever the client enters it, the
 *   profile included, so a client cannot clear it; staff may open an account
 *   without one, and the client page warns while it is missing;
 * - nowhere: optional on every form.
 *
 * Nothing is repaired in bulk. A client without an address is asked for one
 * the next time a form that requires it is saved.
 */
class BillingAddressRequirement
{
    public const SETTING = 'RequireBillingAddress';

    public const EVERYWHERE = 'everywhere';

    public const CLIENTS = 'clients';

    public const NOWHERE = 'nowhere';

    public const MODES = [self::EVERYWHERE, self::CLIENTS, self::NOWHERE];

    /** The address fields this setting governs. Country has rules of its own. */
    public const FIELDS = ['address1', 'city', 'postcode'];

    public static function mode(): string
    {
        try {
            $mode = (string) Setting::get(self::SETTING, self::CLIENTS);
        } catch (\Throwable) {
            return self::CLIENTS;
        }

        return in_array($mode, self::MODES, true) ? $mode : self::CLIENTS;
    }

    /** Whether a form the client fills in must carry the address. */
    public static function ofClients(): bool
    {
        return self::mode() !== self::NOWHERE;
    }

    /** Whether a form staff fill in must carry the address. */
    public static function ofStaff(): bool
    {
        return self::mode() === self::EVERYWHERE;
    }

    /** The validation keyword for one side: 'required' or 'nullable'. */
    public static function rule(bool $required): string
    {
        return $required ? 'required' : 'nullable';
    }
}
