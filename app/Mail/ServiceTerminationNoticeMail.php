<?php

namespace App\Mail;

use App\Mail\Concerns\LocalizesToRecipient;
use App\Models\Service;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Tells the customer of a service suspended over an unpaid invoice the date
 * it ends on unless the invoice is paid (pnlcs:auto-terminate, for a product
 * with notice days).
 */
class ServiceTerminationNoticeMail extends Mailable implements ShouldQueue
{
    use LocalizesToRecipient;
    use Queueable, SerializesModels;

    public function __construct(
        public Service $service,
        public Carbon $endsOn
    ) {
        $this->localizeTo($this->service);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('email.service_termination_notice.subject', [
            'product' => $this->service->product?->name ?? '#'.$this->service->id,
            'date' => $this->endsOn->format(date_fmt()),
        ]));
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.service-termination-notice',
            with: [
                'service' => $this->service,
                'date' => $this->endsOn->format(date_fmt()),
                'terminationDate' => $this->endsOn->format(date_fmt()),
                'companyName' => company_name(),
            ],
        );
    }
}
