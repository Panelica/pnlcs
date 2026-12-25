<?php

namespace App\Mail;

use App\Http\Controllers\Client\EmailVerificationController;
use App\Mail\Concerns\LocalizesToRecipient;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/**
 * The link that proves an address belongs to the person who typed it.
 *
 * Not queued. The customer is looking at "check your email" the second they
 * leave the sign-up form; making that depend on a queue worker being alive
 * turns a working panel into a broken one the first time the worker stops.
 *
 * Like the password reset, the link and the code are kept out of the mail
 * history: a stored copy would let anyone who can read that screen verify
 * somebody else's address.
 */
class EmailVerificationMail extends Mailable
{
    use LocalizesToRecipient;
    use SerializesModels;

    /** Same header the password reset uses; the logger checks for it. */
    public const SENSITIVE_HEADER = 'X-PNLCS-Sensitive';

    public function __construct(
        public string $verifyUrl,
        public string $email,
        public string $firstName = '',
        public string $verificationCode = '',
    ) {
        // In the language of the account the address belongs to.
        $this->localizeTo($this->email);
    }

    public function headers(): Headers
    {
        return new Headers(text: [self::SENSITIVE_HEADER => '1']);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('client.email_verify.mail_subject', ['company' => company_name()])
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.email-verification',
            with: [
                'verifyUrl' => $this->verifyUrl,
                'email' => $this->email,
                'firstName' => $this->firstName,
                'verificationCode' => $this->verificationCode,
                'minutes' => EmailVerificationController::CODE_MINUTES,
                'companyName' => company_name(),
            ],
        );
    }
}
