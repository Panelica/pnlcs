<?php

namespace App\Mail;

use App\Mail\Concerns\LocalizesToRecipient;
use App\Models\Service;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the customer that a service is about to end without renewing
 * (ServiceExpiryNoticeService): the date, why it ends, and what to do to
 * keep it.
 */
class ServiceExpiryNoticeMail extends Mailable implements ShouldQueue
{
    use LocalizesToRecipient;
    use Queueable, SerializesModels;

    public string $date;

    /** @param  string  $reason  no_renewal, cancellation or fixed_term */
    public function __construct(
        public Service $service,
        CarbonInterface $endsOn,
        public int $daysLeft,
        public string $reason,
    ) {
        // Kept as text: the email says what was true when it was queued.
        $this->date = $endsOn->format(date_fmt());

        $this->localizeTo($this->service);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('email.service_expiry_notice.subject', [
            'product' => $this->service->product?->name ?? '#'.$this->service->id,
            'date' => $this->date,
        ]));
    }

    public function content(): Content
    {
        $why = __('email.service_expiry_notice.reason_'.$this->reason);
        $keep = __('email.service_expiry_notice.keep_'.$this->reason);

        return new Content(
            view: 'emails.service-expiry-notice',
            with: [
                'service' => $this->service,
                'date' => $this->date,
                'why' => $why,
                'keep' => $keep,
                'serviceEndDate' => $this->date,
                'daysRemaining' => $this->daysLeft,
                'expiryReason' => $why.' '.$keep,
                'companyName' => company_name(),
            ],
        );
    }
}
