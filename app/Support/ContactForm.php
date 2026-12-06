<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * What a contact form may send, for every door that saves one.
 *
 * The customer's own Contacts page and the admin client page edit the same
 * rows. Two copies of these rules would drift apart, and a contact staff saved
 * could then be one the customer can no longer save back.
 */
class ContactForm
{
    /** The email kinds a contact can opt in to, as the contacts table names them. */
    public const EMAIL_KINDS = ['general_emails', 'product_emails', 'domain_emails', 'invoice_emails', 'support_emails'];

    public static function rules(): array
    {
        return [
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|email|max:255',
            'company_name' => 'nullable|string|max:255',
            'phone_number' => 'nullable|string|max:50',
        ];
    }

    /**
     * The email preferences a submitted form answered.
     *
     * An edit form always shows the boxes, so an unticked box is a "no". An
     * add form may not show them at all, and a box that is not on the form is
     * a box nobody unticked: for a new contact, a form that asks nothing
     * returns nothing and the columns keep their own defaults, which is every
     * kind.
     *
     * @return array<string, bool>
     */
    public static function emailPreferences(Request $request, bool $creating = false): array
    {
        if ($creating && ! array_filter(self::EMAIL_KINDS, fn ($kind) => $request->has($kind))) {
            return [];
        }

        $preferences = [];
        foreach (self::EMAIL_KINDS as $kind) {
            $preferences[$kind] = $request->boolean($kind);
        }

        return $preferences;
    }
}
