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

    /** The setting: the most, in megabytes, a staff reply's files may weigh to be sent along. 0 sends none. */
    public const ATTACHMENT_LIMIT = 'TicketReplyAttachmentMaxMb';

    public function __construct(
        public Ticket $ticket,
        public string $replyMessage,
        public bool $isStaffReply = false,
        public ?int $replyId = null,
        // A member of staff's own copy: see ApplyEmailTemplate.
        public bool $toStaff = false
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
                'fileTooLarge' => ! $this->filesFit(),
                'companyName' => company_name(),
            ],
        );
    }

    /**
     * The files the member of staff added to this reply, so that a customer
     * who reads by mail need not log in for them. Off until the operator sets
     * a size (ATTACHMENT_LIMIT). The customer's own files are not sent back.
     *
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return $this->filesFit()
            ? array_map(fn (string $path) => Attachment::fromStorageDisk('local', $path), $this->staffFiles())
            : [];
    }

    /** Whether the files stay within the size the operator set, all of them together. */
    private function filesFit(): bool
    {
        $files = $this->staffFiles();

        return $files === []
            || array_sum(array_map(fn (string $path) => Storage::disk('local')->size($path), $files)) <= self::attachmentLimit() * 1024 * 1024;
    }

    /**
     * The files of the reply this mail is about; none while sending them is
     * switched off. The reply is named by id, not taken as "the latest staff
     * reply": the mail is queued, and by the time it is built there may be a
     * newer one. A file that is gone is left out rather than failing the mail.
     *
     * @return list<string>
     */
    private function staffFiles(): array
    {
        // A mail queued before this property existed has none: "??" also
        // covers a typed property that was never set.
        $replyId = $this->replyId ?? null;

        if (! $this->isStaffReply || $replyId === null || self::attachmentLimit() === 0) {
            return [];
        }

        return array_values(array_filter(
            $this->ticket->replies()->find($replyId)?->attachmentPaths() ?? [],
            fn (string $path) => Storage::disk('local')->exists($path),
        ));
    }

    private static function attachmentLimit(): int
    {
        return max(0, (int) Setting::get(self::ATTACHMENT_LIMIT, 0));
    }
}
