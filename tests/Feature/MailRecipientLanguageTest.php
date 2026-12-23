<?php

use App\Mail\Concerns\LocalizesToRecipient;
use App\Mail\EmailVerificationMail;
use App\Models\Client;
use App\Models\Language;
use App\Models\Setting;
use Illuminate\Mail\Mailable;

/*
 * A mail goes out in the language of the customer it is for, not in the
 * language of whoever causes it to be sent: staff browsing the admin area in
 * German, or a visitor on the Polish site.
 */

/** The shop's languages: these switched on, the rest off; $default is DefaultLanguage. */
function recipientLanguages(array $on, string $default): void
{
    Language::query()->update(['is_active' => false, 'is_default' => false]);
    foreach ($on as $code) {
        Language::updateOrCreate(['code' => $code], ['name' => $code, 'native_name' => $code, 'is_active' => true, 'is_default' => $code === $default]);
    }
    Setting::set('DefaultLanguage', $default);
}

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
    recipientLanguages(['en', 'de'], 'de');
    app()->setLocale('de');
    $client = Client::factory()->create(['language' => 'en']);

    expect(recipientLanguageMail($client)->locale)->toBe('en');
});

test('a customer gets their own language', function () {
    recipientLanguages(['en', 'pl'], 'en');
    app()->setLocale('en');
    $client = Client::factory()->create(['language' => 'pl']);

    expect(recipientLanguageMail($client)->locale)->toBe('pl');
});

test('the verification email is in the language of the account the address belongs to', function () {
    recipientLanguages(['en', 'de'], 'en');
    app()->setLocale('en');
    $client = Client::factory()->create(['language' => 'de']);

    $mail = new EmailVerificationMail('https://example.test/verify', $client->email, 'Ada', '482913');

    expect($mail->locale)->toBe('de');
});

test('a customer whose language is switched off gets the shop\'s default, as the site shows them', function () {
    // A Turkish shop with English off: clients.language is "en" by default,
    // also through the API, so this customer sees the site in Turkish and
    // must get the email in Turkish too.
    recipientLanguages(['tr'], 'tr');
    app()->setLocale('tr');
    $client = Client::factory()->create(['language' => 'en']);

    expect($client->siteLocale())->toBe('tr')
        ->and(recipientLanguageMail($client)->locale)->toBe('tr');
});
