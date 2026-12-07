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

/**
 * Hands the customer the credit note issued for a refund, as a PDF: the
 * document that justifies the money going back to them.
 */
class CreditNoteMail extends Mailable implements ShouldQueue
{
    use LocalizesToRecipient;
    use Queueable, SerializesModels;

    public function __construct(
        public Invoice $creditNote
    ) {
        $this->localizeTo($this->creditNote);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('email.credit_note.subject', ['number' => $this->creditNote->invoice_num ?? $this->creditNote->id]));
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.credit-note',
            with: [
                'creditNote' => $this->creditNote,
                'invoice' => $this->creditNote->creditedInvoice,
                'companyName' => company_name(),
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $pdf = app(InvoicePdfService::class)->generate($this->creditNote);
        $num = str_replace(['/', '\\'], '-', (string) ($this->creditNote->invoice_num ?? $this->creditNote->id));

        return [
            Attachment::fromData(fn () => $pdf->output(), "credit-note-{$num}.pdf")->withMime('application/pdf'),
        ];
    }
}
