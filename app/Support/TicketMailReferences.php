<?php

namespace App\Support;

use App\Models\Ticket;

/**
 * The ticket number carried in the Message-ID of a ticket mail.
 *
 * A mail client names the message it answers in In-Reply-To and References,
 * so a reply whose subject has lost "[Ticket #551234]" can still be matched.
 *
 * The id is ticket-<number>.<random>.<signature>@<domain>. Random, because one
 * event mails several people and two messages must never share an id: a
 * mailbox may keep only one of them. Signed, because the sender writes the
 * headers it comes back in: an id that only looks like ours (another PNLCS
 * installation has the same form, and may well have the same six digits) does
 * not count.
 */
class TicketMailReferences
{
    /** A new id for one mail about the ticket. The domain comes with its "@". */
    public static function messageIdFor(Ticket $ticket, string $domain): string
    {
        $named = 'ticket-'.$ticket->tid.'.'.bin2hex(random_bytes(8));

        return $named.'.'.self::sign($named).$domain;
    }

    /**
     * The ticket number of the message that was answered, or null when none of
     * the ids is ours. In-Reply-To names that message; References lists the
     * whole thread, oldest first, so it is read from the end.
     */
    public static function ticketIdFrom(?string $inReplyTo, ?string $references): ?string
    {
        foreach ([$inReplyTo, $references] as $header) {
            preg_match_all('/(ticket-(\d{6})\.[0-9a-f]{16})\.([0-9a-f]{16})@/', (string) $header, $ids, PREG_SET_ORDER);

            foreach (array_reverse($ids) as [, $named, $tid, $signature]) {
                if (hash_equals(self::sign($named), $signature)) {
                    return $tid;
                }
            }
        }

        return null;
    }

    private static function sign(string $named): string
    {
        return substr(hash_hmac('sha256', $named, (string) config('app.key')), 0, 16);
    }
}
