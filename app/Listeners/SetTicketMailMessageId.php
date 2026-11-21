<?php

namespace App\Listeners;

use App\Mail\TicketOpenedMail;
use App\Mail\TicketReplyMail;
use App\Support\TicketMailReferences;
use Illuminate\Mail\Events\MessageSending;

/**
 * Ticket mail carries a deterministic Message-ID (<ticket-551234-r2@host>),
 * built from the ticket number and the reply's position in the thread. A
 * reply whose mail client dropped the "[Ticket #…]" subject then still names
 * our id in In-Reply-To/References, and the importer can thread it
 * (TicketMailReferences::ticketIdFrom()). Set here, on MessageSending, so
 * nothing closure-shaped rides inside a queued mailable.
 *
 * The mailable's class is read from the key the framework writes it under,
 * "__laravel_mailable". One event mails several people (customer, company
 * address, each member of staff), so the id also carries a tag of the
 * recipient: two different messages must never share a Message-ID, and a
 * mailbox that receives two of them would keep only one.
 */
class SetTicketMailMessageId
{
    public function handle(MessageSending $event): void
    {
        $mailable = $event->data['__laravel_mailable'] ?? null;
        $ticket = $event->data['ticket'] ?? null;

        if (! in_array($mailable, [TicketOpenedMail::class, TicketReplyMail::class], true) || ! $ticket) {
            return;
        }

        $sequence = $mailable === TicketOpenedMail::class
            ? 0
            : max(1, $ticket->replies()->count());

        $event->message->getHeaders()->remove('Message-ID');
        // IdHeader adds the angle brackets itself.
        $event->message->getHeaders()->addIdHeader('Message-ID', trim(TicketMailReferences::messageIdFor($ticket, $sequence, $this->recipient($event)), '<>'));

        // Second loop signal, for relays that rewrite Message-ID: this mail is
        // ours, so the importer must never ticket it (audit finding 3).
        $event->message->getHeaders()->remove(TicketMailReferences::OWN_MAIL_HEADER);
        $event->message->getHeaders()->addTextHeader(TicketMailReferences::OWN_MAIL_HEADER, '1');
    }

    /** The first To address of the message, or '' when it has none. */
    private function recipient(MessageSending $event): string
    {
        $to = $event->message->getTo();

        return $to === [] ? '' : $to[0]->getAddress();
    }
}
