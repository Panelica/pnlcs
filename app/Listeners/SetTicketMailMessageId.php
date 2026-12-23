<?php

namespace App\Listeners;

use App\Mail\TicketOpenedMail;
use App\Mail\TicketReplyMail;
use App\Models\Ticket;
use App\Support\TicketMailReferences;
use Illuminate\Mail\Events\MessageSending;

/**
 * Ticket mail carries a Message-ID that names its ticket, so the importer can
 * thread a reply whose subject has lost the ticket number (see
 * TicketMailReferences). Done here, on MessageSending, so that nothing
 * closure-shaped rides inside a queued mailable.
 */
class SetTicketMailMessageId
{
    public function handle(MessageSending $event): void
    {
        // The framework puts the class name, not the instance, into the data.
        $mailable = $event->data['__laravel_mailable'] ?? null;
        $ticket = $event->data['ticket'] ?? null;
        $message = $event->message;

        if (! in_array($mailable, [TicketOpenedMail::class, TicketReplyMail::class], true)
            || ! $ticket instanceof Ticket
            // The importer reads six digits back. Any other number would go
            // into the header unread, and a character an id cannot hold would
            // stop the mail.
            || ! preg_match('/^\d{6}$/', (string) $ticket->tid)
            || $message->getFrom() === []
            || $message->getHeaders()->has('Message-ID')) {
            return;
        }

        // The domain Symfony would have used: the one the mail is sent from.
        $domain = (string) strstr($message->generateMessageId(), '@');

        $message->getHeaders()->addIdHeader('Message-ID', TicketMailReferences::messageIdFor($ticket, $domain));
    }
}
