<?php

namespace App\Mail;

use App\Mail\Concerns\LocalizesToRecipient;
use App\Models\Service;
use App\Models\ServiceMailbox;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Mailboxes of a service are close to their size limit
 * (MailboxUsageWarningService): which ones, how full, and what to do.
 */
class MailboxUsageWarningMail extends Mailable implements ShouldQueue
{
    use LocalizesToRecipient;
    use Queueable, SerializesModels;

    /** @var list<array{address: string, used: string, limit: string, percent: int}> */
    public array $mailboxes;

    /** @param  Collection<int, ServiceMailbox>  $mailboxes */
    public function __construct(public Service $service, Collection $mailboxes)
    {
        // Kept as plain figures: the email says what was true when it was
        // queued, whatever the next reading finds.
        $this->mailboxes = $mailboxes->map(fn (ServiceMailbox $mailbox): array => [
            'address' => $mailbox->address,
            'used' => self::size($mailbox->used),
            'limit' => self::size($mailbox->limit),
            'percent' => $mailbox->percent(),
        ])->values()->all();

        $this->localizeTo($this->service->client);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('email.mailbox_usage_warning.subject', [
            'domain' => $this->service->domain ?: ($this->service->product->name ?? ''),
            'company' => company_name(),
        ]));
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.mailbox-usage-warning',
            with: [
                'client' => $this->service->client,
                'service' => $this->service,
                'mailboxes' => $this->mailboxes,
                'mailboxList' => implode("\n", array_map(
                    fn (array $mailbox): string => "{$mailbox['address']}: {$mailbox['used']} / {$mailbox['limit']} ({$mailbox['percent']}%)",
                    $this->mailboxes,
                )),
                'companyName' => company_name(),
            ],
        );
    }

    /** Bytes as people read them: "750 MB", "4.4 GB". */
    private static function size(int $bytes): string
    {
        $megabytes = $bytes / 1048576;

        return $megabytes >= 1024
            ? rtrim(rtrim(number_format($megabytes / 1024, 1, '.', ''), '0'), '.').' GB'
            : ((int) round($megabytes)).' MB';
    }
}
