<?php

namespace App\Mail;

use App\Mail\Concerns\LocalizesToRecipient;
use App\Models\Invoice;
use App\Services\InvoicePdfService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class InvoicePaidMail extends Mailable implements ShouldQueue
{
    use LocalizesToRecipient;
    use Queueable, SerializesModels;

    public function __construct(
        public Invoice $invoice,
        public ?string $transactionId = null,
        public ?Invoice $vatInvoice = null
    ) {
        $this->localizeTo($this->invoice);
    }

    public function envelope(): Envelope
    {
        $num = $this->invoice->invoice_num ?? $this->invoice->id;

        if ($this->vatInvoice) {
            return new Envelope(subject: __('email.invoice.proforma_paid_subject', [
                'proforma' => $num,
                'invoice' => $this->vatInvoice->invoice_num ?? $this->vatInvoice->id,
            ]));
        }

        return new Envelope(subject: __('email.invoice.paid_subject', ['number' => $num]));
    }

    public function content(): Content
    {
        if ($this->vatInvoice) {
            return new Content(
                view: 'emails.proforma-paid',
                with: [
                    'invoice' => $this->invoice,
                    'vatInvoice' => $this->vatInvoice,
                    'transactionId' => $this->transactionId,
                    'companyName' => company_name(),
                ],
            );
        }

        return new Content(
            view: 'emails.invoice-paid',
            with: [
                'invoice' => $this->invoice,
                'transactionId' => $this->transactionId,
                'companyName' => company_name(),
            ],
        );
    }

    public function attachments(): array
    {
        if (! $this->vatInvoice) {
            return [];
        }

        $pdf = app(InvoicePdfService::class)->generate($this->vatInvoice);
        $num = str_replace(['/', '\\'], '-', (string) ($this->vatInvoice->invoice_num ?? $this->vatInvoice->id));

        return [
            Attachment::fromData(fn () => $pdf->output(), "vat-invoice-{$num}.pdf")
                ->withMime('application/pdf'),
        ];
    }
}
