<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Setting;
use App\Models\User;
use App\Support\BillingAddressRequirement;

/*
 * Who has to give a billing address (#512).
 *
 * Registration and checkout required it, while the client's own profile and
 * the admin forms did not: staff could open an account without one, and a
 * client could clear it again from the profile page. One setting now decides,
 * because installations differ: everywhere, on the client's forms only (the
 * default), or nowhere.
 */

function addressSettingAdmin(): Admin
{
    return Admin::factory()->create();
}

function addressSettingCustomer(array $client = []): array
{
    $user = User::factory()->create(['email' => 'grace@example.test']);
    $client = Client::factory()->create(array_merge([
        'email' => 'grace@example.test', 'country' => 'GB',
        'address1' => '1 Main Street', 'city' => 'London', 'postcode' => 'N1 1AA',
    ], $client));
    $client->users()->attach($user->id, ['owner' => true]);

    return [$user, $client];
}

function profilePayload(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => 'grace@example.test',
        'country' => 'GB', 'address1' => '', 'city' => '', 'postcode' => '',
    ], $overrides);
}

function staffClientPayload(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'New', 'last_name' => 'Client', 'email' => 'new.client@example.test', 'status' => 'active',
    ], $overrides);
}

test('the default asks the client and lets staff open an account without one', function () {
    expect(BillingAddressRequirement::mode())->toBe('clients');

    [$user, $client] = addressSettingCustomer();
    $this->actingAs($user)->put(route('client.account.update'), profilePayload())
        ->assertSessionHasErrors(['address1', 'city', 'postcode']);
    expect($client->fresh()->address1)->toBe('1 Main Street');

    $this->actingAs(addressSettingAdmin(), 'admin')->post(route('admin.clients.store'), staffClientPayload())
        ->assertSessionHasNoErrors();
    expect(Client::where('email', 'new.client@example.test')->exists())->toBeTrue();
});

test('everywhere asks staff too, on create and on the next save of an old account', function () {
    Setting::set(BillingAddressRequirement::SETTING, 'everywhere');
    $admin = addressSettingAdmin();

    $this->actingAs($admin, 'admin')->post(route('admin.clients.store'), staffClientPayload())
        ->assertSessionHasErrors(['address1', 'city', 'postcode', 'country']);
    expect(Client::where('email', 'new.client@example.test')->exists())->toBeFalse();

    $old = Client::factory()->create(['address1' => '', 'city' => '', 'postcode' => '', 'country' => 'GB']);
    $this->actingAs($admin, 'admin')->put(route('admin.clients.update', $old), staffClientPayload([
        'email' => $old->email, 'country' => 'GB',
    ]))->assertSessionHasErrors(['address1', 'city', 'postcode']);
});

test('nowhere lets a client sign up and clear the address', function () {
    Setting::set(BillingAddressRequirement::SETTING, 'nowhere');

    $this->post(route('client.register.submit'), [
        'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test',
        'password' => 'secret-enough', 'password_confirmation' => 'secret-enough',
        'country' => 'GB', 'tos' => '1',
    ])->assertSessionDoesntHaveErrors(['address1', 'city', 'postcode']);
    expect(User::where('email', 'ada@example.test')->exists())->toBeTrue();

    [$user, $client] = addressSettingCustomer();
    $this->actingAs($user)->put(route('client.account.update'), profilePayload())
        ->assertSessionHasNoErrors();
    expect((string) $client->fresh()->address1)->toBe('');
});

test('nowhere does not count a missing address as an incomplete billing identity', function () {
    $client = Client::factory()->create(['address1' => '', 'city' => '', 'country' => 'GB']);

    expect($client->missingBillingIdentity())->toContain('address1', 'city');

    Setting::set(BillingAddressRequirement::SETTING, 'nowhere');

    expect($client->missingBillingIdentity())->not->toContain('address1')
        ->and($client->missingBillingIdentity())->not->toContain('city');
});

test('the sign-up form marks the address as required only when it is', function () {
    expect($this->get(route('client.register'))->getContent())->toMatch('/name="address1"[^>]*required/');

    Setting::set(BillingAddressRequirement::SETTING, 'nowhere');

    expect($this->get(route('client.register'))->getContent())->not->toMatch('/name="address1"[^>]*required/');
});

test('the setting is saved from the general settings and an unknown value is refused', function () {
    $admin = addressSettingAdmin();

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['RequireBillingAddress' => 'everywhere'])
        ->assertSessionHasNoErrors();
    expect(BillingAddressRequirement::mode())->toBe('everywhere');

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['RequireBillingAddress' => 'sometimes'])
        ->assertSessionHasErrors('RequireBillingAddress');
    expect(BillingAddressRequirement::mode())->toBe('everywhere');

    $this->actingAs($admin, 'admin')->get(route('admin.settings.general'))
        ->assertOk()->assertSee('name="RequireBillingAddress"', false);
});
