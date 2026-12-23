<?php

namespace App\Mail;

use App\Models\Setting;
use App\Mail\Concerns\LocalizesToRecipient;
use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Contracts\Queue\ShouldQueue;

class TicketReplyMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;
    use LocalizesToRecipient;

    public function __construct(
        public Ticket $ticket,
        public string $replyMessage,
        public bool $isStaffReply = false,
        public ?int $replyId = null
    ) {
        $this->localizeTo($this->ticket);
    }

    public function envelope(): Envelope
    {
        $tid = $this->ticket->tid ?? $this->ticket->id;

        $title = $this->ticket->title ?? $this->ticket->subject ?? '';

        // See TicketOpenedMail: the token the mail importer matches, the
        // customer's own words, and the "Re:" mail clients thread on.
        return new Envelope(
            from: $this->ticket->department?->sender(),
            subject: "Re: [Ticket #{$tid}] {$title}",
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

    /**
     * Files the staff member attached to this reply ride the email, so a
     * customer who reads by mail receives them without logging in. Inbound
     * attachments (on the customer's own messages) are not sent back: the
     * customer already has them.
     *
     * The reply is named by id rather than taken as "the latest staff reply":
     * this mail is queued, and by the time it is built a second reply may
     * exist, whose files would otherwise ride the first one's email.
     *
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        if (! $this->isStaffReply || $this->replyId === null) {
            return [];
        }

        $reply = $this->ticket->replies()->find($this->replyId);

        return collect($reply?->attachmentPaths() ?? [])
            ->filter(fn (string $path) => Storage::disk('local')->exists($path))
            ->map(fn (string $path) => Attachment::fromStorageDisk('local', $path))
            ->values()
            ->all();
    }
}
