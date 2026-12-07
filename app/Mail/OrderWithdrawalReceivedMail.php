<?php

namespace App\Mail;

use App\Mail\Concerns\LocalizesToRecipient;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent at once, not queued: the consumer must be told without delay that
 * their withdrawal was received, with its date and time (article 11a(3) of
 * the Consumer Rights Directive).
 */
class OrderWithdrawalReceivedMail extends Mailable
{
    use LocalizesToRecipient;
    use Queueable, SerializesModels;

    public function __construct(public Order $order)
    {
        $this->localizeTo($this->order->client);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('email.withdrawal.subject', ['order' => $this->order->order_num]));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.withdrawal-received', with: [
            'order' => $this->order,
            'companyName' => company_name(),
        ]);
    }
}
