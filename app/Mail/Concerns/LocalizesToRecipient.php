<?php

namespace App\Mail\Concerns;

use App\Models\Client;

/**
 * Makes a mailable render in the receiving client's language.
 *
 * Laravel renders a mailable's Blade view inside Mailable::send(), wrapped in
 * withLocale($mailable->locale, …). The locale must therefore be set before
 * the mail is dispatched — the constructor is the right place. Each mailable
 * hands this trait the model (or email) the message is about, and it sets
 * $mailable->locale from the language the site shows that client in.
 */
trait LocalizesToRecipient
{
    protected function localizeTo(mixed $source): void
    {
        $client = $this->resolveClient($source);

        // The language the site shows the customer (Client::siteLocale), English
        // too: a mail sent while someone browses in another language would
        // otherwise take that language instead of the customer's.
        if ($client) {
            $this->locale($client->siteLocale());
        }
    }

    private function resolveClient(mixed $source): ?Client
    {
        if ($source instanceof Client) {
            return $source;
        }

        if (is_object($source) && method_exists($source, 'client')) {
            try {
                $client = $source->client;
            } catch (\Throwable) {
                $client = null;
            }

            if ($client instanceof Client) {
                return $client;
            }
        }

        if (is_string($source) && $source !== '') {
            try {
                return Client::where('email', $source)->first();
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }
}
