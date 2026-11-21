<?php

namespace App\Support;

use App\Models\Ticket;

/**
 * Threads without the subject token. Every ticket email carries a
 * deterministic Message-ID built from the ticket number
 * (<ticket-551234-r2@host>), so a reply whose mail client dropped the
 * "[Ticket #551234]" subject can still be matched through its In-Reply-To or
 * References header - the number is read back out of the id we wrote.
 */
class TicketMailReferences
{
    /**
     * The id the given ticket's email number $replySequence gets (0 = the
     * opening mail). With a recipient the id ends in a short tag of that
     * address (<ticket-551234-r2.1a2b3c4d@host>): the copies of one event are
     * different messages and each needs an id of its own.
     */
    public static function messageIdFor(Ticket $ticket, int $replySequence, string $recipient = ''): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';
        $tag = $recipient !== '' ? '.'.substr(sha1(strtolower(trim($recipient))), 0, 8) : '';

        return sprintf('<ticket-%s-r%d%s@%s>', (string) $ticket->tid, $replySequence, $tag, $host);
    }

    /** The header we stamp on outgoing ticket mail, as a second loop signal. */
    public const OWN_MAIL_HEADER = 'X-PNLCS-Ticket-Mail';

    /**
     * Is this Message-ID one we generated? Our ticket mail arriving back in the
     * support mailbox is our own notification looping (audit finding 3), and it
     * carries a "[Ticket #NNNNNN]" subject that would otherwise append a reply
     * to the very ticket that produced it.
     *
     * Deliberately matched on the id we minted, not on the sender's domain: the
     * contact form legitimately sends from our own domain, and treating that as
     * a loop would discard every form lead.
     */
    public static function isOwnMessageId(?string $messageId): bool
    {
        if ($messageId === null || trim($messageId) === '') {
            return false;
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';

        return (bool) preg_match(
            '/^ticket-(?<!\d)\d{6}(?!\d)-r\d+(?:\.[0-9a-f]{8})?@'.preg_quote($host, '/').'$/i',
            trim($messageId, " \t<>")
        );
    }

    /**
     * The ticket id referenced by any of the given header values
     * (In-Reply-To, References), or null when none references ticket mail.
     * Six digits as a whole number, like the subject match.
     */
    public static function ticketIdFrom(?string ...$headerValues): ?string
    {
        foreach ($headerValues as $value) {
            if ($value !== null && preg_match('/ticket-(?<!\d)(\d{6})(?!\d)-r\d+(?:\.[0-9a-f]{8})?@/', $value, $m)) {
                return $m[1];
            }
        }

        return null;
    }
}
