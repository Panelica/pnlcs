<?php

namespace App\Listeners;

use App\Models\Setting;
use App\Services\EmailTemplateService;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;

/**
 * Makes the email templates screen mean something.
 *
 * Every mailable passes through MessageSending, direct or queued, so the
 * template's disable switch, subject, from address and copy-to address are
 * applied here rather than in 23 separate mailables.
 *
 * The body still comes from the built-in design; only what the operator can
 * set on the envelope is honoured so far.
 */
class ApplyEmailTemplate
{
    /** Mailables that must never be copied to a second address. */
    private const NEVER_COPIED = [
        'PasswordResetMail',
        // Its link and code verify an address.
        'EmailVerificationMail',
        // Carries an app's generated passwords in the clear, on the account
        // owner's own request - for their eyes only.
        'ContainerAccessDetailsMail',
        // Its link sets the password of the account's first login.
        'AccountInvitationMail',
    ];

    /**
     * r137-never-off: mailables a template switch must not be able to stop.
     *
     * The reset link is the only way back into an account. The two password
     * templates are also named the wrong way round - the one called "Password
     * Reset Confirmation" carries the link, while "Password Reset Validation"
     * holds the after-the-fact note that nothing sends - so an operator
     * switching off what sounds like a courtesy email switched off the way
     * customers recover their accounts, and nothing said why.
     *
     * The rest of the template still applies: subject, from address, body.
     */
    private const NEVER_SUPPRESSED = [
        'PasswordResetMail',
        // While verification is required, switching this template off would
        // leave every new customer holding a "check your inbox" page for a
        // mail that is never sent, and unable to order.
        'EmailVerificationMail',
        // The code in front of a domain's transfer code and lock: switched
        // off, it would lock every customer out of both for good.
        'ConfirmationCodeMail',
        // A consumer who withdraws from an order must be told at once that
        // the withdrawal was received; a switch must not undo that.
        'OrderWithdrawalReceivedMail',
    ];

    /** The setting holding the addresses every email is copied to. */
    public const COPY_SETTING = 'MailCopyTo';

    public function __construct(private EmailTemplateService $templates) {}

    /** Returns null to allow, false to cancel — the dispatch halts on anything else. */
    public function handle(MessageSending $event): ?bool
    {
        $mailable = $event->data['__laravel_mailable'] ?? null;

        if (! is_string($mailable) && ! is_object($mailable)) {
            return null;
        }

        $client = $this->templates->clientFrom($event->data);
        // The language the site shows the customer (Client::siteLocale); with
        // no client in the data (the email verification), the locale the
        // mailable is being rendered in, so the subject matches the body.
        $locale = $client?->siteLocale() ?? app()->getLocale();

        // The email is written in the recipient's language, so render its
        // subject/body (and any __() inside) in that locale, not the locale of
        // whichever request happened to trigger the send.
        if ($locale && $locale !== app()->getLocale()) {
            app()->setLocale($locale);
        }

        $template = $this->templates->forMailable($mailable, $locale);

        if (! $template) {
            // An email no template stands behind is still one the operator
            // asked to see a copy of.
            if (! in_array(class_basename($mailable), self::NEVER_COPIED, true)) {
                foreach ($this->copies($event, null) as $address) {
                    $event->message->addBcc($address);
                }
            }

            return null;
        }

        if ($template->disabled) {
            if (in_array(class_basename($mailable), self::NEVER_SUPPRESSED, true)) {
                Log::warning('A switched-off template cannot stop this email; it is the only way back into an account.', [
                    'template' => $template->name,
                    'mailable' => class_basename($mailable),
                ]);
            } else {
                Log::info('Outgoing mail suppressed: the template is switched off.', [
                    'template' => $template->name,
                    'subject' => $event->message->getSubject(),
                ]);

                return false;
            }
        }

        $vars = $this->templates->varsFor($event->data);

        if (filled($template->subject)) {
            $subject = $this->templates->merge($template->subject, $vars);

            // A merge field this email carries nothing for would go out with
            // the braces showing. The mailable's own subject is a complete
            // sentence, so keep that instead and say why in the log.
            if (preg_match('/\{[A-Za-z_][A-Za-z0-9_]*\}/', $subject, $unresolved)) {
                Log::warning('Template subject left as the mailable wrote it: this email carries nothing for that merge field.', [
                    'template' => $template->name,
                    'field' => $unresolved[0],
                ]);
            } else {
                $event->message->subject($subject);
            }
        }

        if (filled($template->from_email)) {
            $event->message->from(new Address(
                $template->from_email,
                (string) ($template->from_name ?: '')
            ));
        }

        // Anything carrying a credential or a sign-in link goes to the person
        // who asked for it and nobody else. Every contact on an account is
        // flagged for general email, and a password reset is a general
        // template, so copying these would hand the reset link to colleagues.
        if (! in_array(class_basename($mailable), self::NEVER_COPIED, true)) {
            foreach ($this->copies($event, $template->copy_to) as $address) {
                $event->message->addBcc($address);
            }

            // Not on the copy of a member of staff: the customer's contacts
            // got one mail for each of them, with the staff's own addresses
            // on it.
            if (! ($event->data['toStaff'] ?? false)) {
                foreach ($this->contactRecipients($event, $template) as $address) {
                    $event->message->addCc($address);
                }
            }
        }

        // Only once the operator has made it theirs: replacing the body of an
        // untouched template would swap every email's design for the seeded
        // plain text.
        if ($template->custom && filled($template->message)) {
            $body = $this->templates->merge((string) $template->message, $vars);

            // The same question the subject is asked twenty lines up. A body
            // still holding a merge field would go out with the braces showing,
            // so keep the one the mailable built and say which field was empty.
            if (preg_match('/\{[A-Za-z_][A-Za-z0-9_]*\}/', $body, $unfed)) {
                Log::warning('Template body left as the mailable wrote it: this email carries nothing for that merge field.', [
                    'template' => $template->name,
                    'field' => $unfed[0],
                ]);

                return null;
            }

            // A template marked plaintext goes out as text only. The column has
            // been on the table all along and nothing read it, so the setting
            // meant nothing and the mail went out as HTML regardless; the html
            // part the mailable built has to be cleared, not just skipped.
            if ($template->plaintext) {
                $event->message->html(null);
            } else {
                // Inside a shared frame (company name, the same type and width
                // as the built-in emails), not as bare text: the operator's
                // wording replaces the built-in copy, not the look. A theme can
                // restyle it by overriding emails/custom.
                $event->message->html(view('emails.custom', [
                    'body' => $body,
                    'companyName' => $vars['CompanyName'] ?? company_name(),
                ])->render());
            }

            $event->message->text($body);
        }

        return null;
    }

    /**
     * The client's contacts who asked for this kind of email.
     *
     * @return array<int, string>
     */
    private function contactRecipients($event, $template): array
    {
        $client = $this->templates->clientFrom($event->data);

        if (! $client) {
            return [];
        }

        // r124-already: the addresses, not the positions. This read the keys of
        // the recipient list, which are 0, 1, 2 - so nobody was ever recognised
        // as being on the message already, and a customer who had added their
        // own address as a billing contact received every invoice twice: once
        // to them, once copied to them.
        $already = array_map(
            fn ($address) => strtolower($address->getAddress()),
            array_merge($event->message->getTo() ?: [], $event->message->getCc() ?: [])
        );
        $addresses = [];

        try {
            $contacts = $client->contacts()->get();
        } catch (\Throwable) {
            return [];
        }

        foreach ($contacts as $contact) {
            $address = strtolower(trim((string) $contact->email));

            if ($address === '' || in_array($address, $already, true)) {
                continue;
            }

            if ($contact->wantsEmailsFor($template->type)) {
                $addresses[] = $address;
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * Who gets a blind copy of this email: the addresses the operator copies
     * every email to (Setup > General Settings > Mail), then the template's
     * own. Each once, and not an address the email is already going to - a
     * staff notice to billing@ is not sent to billing@ twice.
     *
     * @return array<int, string>
     */
    private function copies(MessageSending $event, ?string $templateCopyTo): array
    {
        try {
            $everything = $this->copyTo((string) Setting::get(self::COPY_SETTING, ''));
        } catch (\Throwable) {
            $everything = [];
        }

        $to = array_map(fn (Address $address) => strtolower($address->getAddress()), $event->message->getTo());

        return array_values(array_filter(
            array_unique(array_merge($everything, $this->copyTo($templateCopyTo))),
            fn (string $address) => ! in_array(strtolower($address), $to, true)
        ));
    }

    /**
     * @return array<int, string>
     */
    private function copyTo(?string $raw): array
    {
        if (! filled($raw)) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', preg_split('/[,;]/', $raw) ?: []),
            fn ($address) => filter_var($address, FILTER_VALIDATE_EMAIL) !== false
        ));
    }
}
