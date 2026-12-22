<?php

use App\Mail\Concerns\LocalizesToRecipient;
use App\Mail\EmailVerificationMail;
use App\Models\Client;
use Illuminate\Mail\Mailable;

/*
 * A mail goes out in the language of the customer it is for, not in the
 * language of whoever causes it to be sent: staff browsing the admin area in
 * German, or a visitor on the Polish site.
 */

function recipientLanguageMail(mixed $source): Mailable
{
    return new class($source) extends Mailable
    {
        use LocalizesToRecipient;

        public function __construct(mixed $source)
        {
            $this->localizeTo($source);
        }
    };
}

test('an English customer gets English while the request is in another language', function () {
    app()->setLocale('de');
    $client = Client::factory()->create(['language' => 'en']);

    expect(recipientLanguageMail($client)->locale)->toBe('en');
});

test('a customer gets their own language', function () {
    app()->setLocale('en');
    $client = Client::factory()->create(['language' => 'pl']);

    expect(recipientLanguageMail($client)->locale)->toBe('pl');
});

test('the verification email is in the language of the account the address belongs to', function () {
    app()->setLocale('en');
    $client = Client::factory()->create(['language' => 'de']);

    $mail = new EmailVerificationMail('https://example.test/verify', $client->email, 'Ada', '482913');

    expect($mail->locale)->toBe('de');
});
