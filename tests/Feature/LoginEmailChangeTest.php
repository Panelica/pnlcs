<?php

use App\Mail\LoginEmailChangedMail;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * Changing the address you sign in with.
 *
 * Changing the password asks for the current one. Changing the email address
 * asked for nothing at all - and the email address is where "forgot password"
 * sends the link, so anyone who reached an open session could point the
 * account at an address of their own and take it over at leisure. The old
 * address was told nothing about it either.
 */
function profileOwner(): array
{
    $user = User::factory()->create([
        'email' => 'owner@example.test',
        'password' => Hash::make('the-real-password'),
    ]);

    $client = Client::factory()->create(['email' => 'owner@example.test']);
    $user->clients()->attach($client->id);

    return [$user, $client];
}

function profileFields(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Account',
        'last_name' => 'Owner',
        'email' => 'owner@example.test',
        'country' => 'TR',
        'address1' => 'Main Street 1', 'city' => 'Ankara', 'postcode' => '06000',
    ], $overrides);
}

test('the login address cannot be changed without the password', function () {
    [$user] = profileOwner();

    $this->actingAs($user)
        ->put(route('client.account.update'), profileFields(['email' => 'attacker@example.test']))
        ->assertSessionHasErrors('current_password');

    expect($user->fresh()->email)->toBe('owner@example.test');
});

test('a wrong password does not change the login address', function () {
    [$user] = profileOwner();

    $this->actingAs($user)
        ->put(route('client.account.update'), profileFields([
            'email' => 'attacker@example.test',
            'current_password' => 'not-the-password',
        ]))->assertSessionHasErrors('current_password');

    expect($user->fresh()->email)->toBe('owner@example.test');
});

test('the owner can change it with their password', function () {
    Mail::fake();
    [$user, $client] = profileOwner();

    $this->actingAs($user)
        ->put(route('client.account.update'), profileFields([
            'email' => 'new@example.test',
            'current_password' => 'the-real-password',
        ]))->assertRedirect();

    expect($user->fresh()->email)->toBe('new@example.test')
        ->and($client->fresh()->email)->toBe('new@example.test');
});

test('the address that is losing the account is told', function () {
    Mail::fake();
    [$user] = profileOwner();

    $this->actingAs($user)
        ->put(route('client.account.update'), profileFields([
            'email' => 'new@example.test',
            'current_password' => 'the-real-password',
        ]));

    Mail::assertQueued(LoginEmailChangedMail::class, function ($mail) {
        return $mail->hasTo('owner@example.test');
    });
});

test('the rest of the profile still saves without a password', function () {
    [$user, $client] = profileOwner();

    $this->actingAs($user)
        ->put(route('client.account.update'), profileFields([
            'first_name' => 'Renamed',
            'city' => 'Ankara',
        ]))->assertRedirect();

    expect($user->fresh()->first_name)->toBe('Renamed')
        ->and($client->fresh()->city)->toBe('Ankara');
});

test('clearing the country is refused rather than crashing', function () {
    [$user] = profileOwner();

    // The select offers a blank option; the column does not accept one.
    $this->actingAs($user)
        ->put(route('client.account.update'), profileFields(['country' => '']))
        ->assertSessionHasErrors('country');
});

test('a new login address has to be verified again before it is trusted', function () {
    // The verification stamp belonged to the old address; it used to carry
    // over, so an unverified address inherited a verified one's standing.
    \App\Models\Setting::set('EmailVerificationRequired', '1');
    Mail::fake();
    [$user] = profileOwner();
    $user->forceFill(['email_verified_at' => now()])->save();

    $this->actingAs($user)
        ->put(route('client.account.update'), profileFields(['email' => 'moved@example.test', 'current_password' => 'the-real-password']))
        ->assertSessionHasNoErrors();

    expect($user->fresh()->email_verified_at)->toBeNull();
    Mail::assertSent(\App\Mail\EmailVerificationMail::class, fn ($m) => $m->hasTo('moved@example.test'));
});

test('a refused new password leaves the login address as it was, not changed without its checks', function () {
    // The address was saved before the new password was looked at: a
    // password refused as recently used still moved the account to the new
    // address, with the old verification kept and the old address told
    // nothing. Found while looking into #210.
    Mail::fake();
    $user = User::factory()->create([
        'email' => 'owner@example.test',
        'password' => Hash::make('Current-Passw0rd'),
        'email_verified_at' => now(),
    ]);
    $client = Client::factory()->create(['email' => 'owner@example.test']);
    $user->clients()->attach($client->id);

    $this->actingAs($user)
        ->put(route('client.account.update'), profileFields([
            'email' => 'new@example.test',
            'current_password' => 'Current-Passw0rd',
            'new_password' => 'Current-Passw0rd',
            'new_password_confirmation' => 'Current-Passw0rd',
        ]))->assertSessionHasErrors('new_password');

    expect($user->fresh()->email)->toBe('owner@example.test')
        ->and($user->fresh()->email_verified_at)->not->toBeNull()
        ->and($client->fresh()->email)->toBe('owner@example.test');
    Mail::assertNothingSent();
});
