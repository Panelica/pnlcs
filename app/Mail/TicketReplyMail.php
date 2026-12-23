<?php

namespace App\Mail;

use App\Models\Setting;
use App\Mail\Concerns\LocalizesToRecipient;
use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Queue\ShouldQueue;

class TicketReplyMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;
    use LocalizesToRecipient;

    public function __construct(
        public Ticket $ticket,
        public string $replyMessage,
        public bool $isStaffReply = false
    ) {
        $this->localizeTo($this->ticket);
    }

    /**
     * Departments carry their own support address; a reply that arrives from
     * the address the customer wrote to reads like part of the same thread.
     * Null when the department has none, so the global From applies.
     *
     * This sets the From header, and with no Sender or Return-Path header the
     * SMTP envelope sender with it, on every copy of the mail: the customer's
     * and the staff copies alike. A template from_email, applied later on
     * MessageSending, replaces it.
     */
    private function departmentFrom(): ?Address
    {
        $email = $this->ticket->department?->email;

        if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return new Address($email, config('mail.from.name'));
    }

    public function envelope(): Envelope
    {
        $tid = $this->ticket->tid ?? $this->ticket->id;

        $title = $this->ticket->title ?? $this->ticket->subject ?? '';

        // See TicketOpenedMail: the token the mail importer matches, the
        // customer's own words, and the "Re:" mail clients thread on.
        return new Envelope(subject: "Re: [Ticket #{$tid}] {$title}",
            from: $this->departmentFrom(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ticket-reply',
            with: [
                'ticket' => $this->ticket,
                'replyMessage' => $this->replyMessage,
                'isStaffReply' => $this->isStaffReply,
                // The customer can answer this mail when the department reads its mailbox.
                'replyAbove' => $this->isStaffReply && (bool) $this->ticket->department?->import_active,
                'companyName' => company_name(),
            ],
        );
    }
}
