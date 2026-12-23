<?php

use App\Models\Client;
use App\Models\Email;
use App\Models\User;
use Illuminate\Support\Facades\Lang;

function clientAreaFixesCustomer(): array
{
    $user = User::factory()->create();
    $client = Client::factory()->create();
    $user->clients()->attach($client->id);

    return [$user, $client];
}

test('the cart shows a flash message once, not twice', function () {
    [$user] = clientAreaFixesCustomer();

    $html = $this->actingAs($user)
        ->withSession(['success' => 'Zz cart flash message'])
        ->get(route('client.cart.index'))
        ->assertOk()
        ->getContent();

    expect(substr_count($html, 'Zz cart flash message'))->toBe(1);
});

test('links in a stored email open in a new tab, and its scripts still do not run', function () {
    [$user, $client] = clientAreaFixesCustomer();
    $email = Email::create([
        'client_id' => $client->id, 'subject' => 'Your invoice',
        'message' => '<p><a href="https://example.test/pay">Pay</a></p>', 'date' => now(), 'to' => $client->email,
    ]);

    $this->actingAs($user)->get(route('client.emails.show', $email))
        ->assertOk()
        ->assertSee('sandbox="allow-popups allow-popups-to-escape-sandbox"', false)
        ->assertSee('&lt;base target=&quot;_blank&quot;&gt;', false)
        ->assertDontSee('allow-scripts', false);
});

test('a card a gateway saves is labelled in every complete language', function (string $locale) {
    expect(Lang::has('client.payment_methods.type_cc', $locale, false))->toBeTrue();
})->with(['en', 'de', 'pl', 'tr', 'zh']);
