<?php

use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/*
 * The customer manages their contacts and the logins on their account from
 * the client area; the admin client page showed neither. Staff on the phone
 * with a customer could not see who receives the invoices, let alone fix it.
 *
 * Contacts: staff with edit_clients add, edit and remove them, with the same
 * rules as the client area. Logins: shown, never changed - what a login may
 * do on the account is the owner's grant.
 */

function accStaff(array $permissions = ['list_clients', 'view_clients', 'edit_clients']): Admin
{
    $role = AdminRole::factory()->create(['is_full_admin' => false, 'permissions' => $permissions]);

    return Admin::factory()->create(['role_id' => $role->id]);
}

function accContactPayload(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Ada',
        'last_name' => 'Byron',
        'email' => 'accounts@example.test',
        'company_name' => 'Analytical Ltd',
        'phone_number' => '555-0100',
    ], $overrides);
}

test('the contacts tab lists the client\'s contacts and not another client\'s', function () {
    $client = Client::factory()->create();
    Contact::factory()->create(['client_id' => $client->id, 'email' => 'billing@example.test', 'invoice_emails' => true]);
    Contact::factory()->create(['email' => 'someone-else@example.test']);

    $this->actingAs(accStaff(), 'admin')
        ->get(route('admin.clients.show', ['client' => $client, 'tab' => 'contacts']))
        ->assertOk()
        ->assertSee('billing@example.test')
        ->assertDontSee('someone-else@example.test')
        ->assertSee(route('admin.clients.contacts.store', $client), false);
});

test('staff who can only view clients see the contacts without the buttons', function () {
    $client = Client::factory()->create();
    $contact = Contact::factory()->create(['client_id' => $client->id, 'email' => 'billing@example.test']);

    $this->actingAs(accStaff(['list_clients', 'view_clients']), 'admin')
        ->get(route('admin.clients.show', ['client' => $client, 'tab' => 'contacts']))
        ->assertOk()
        ->assertSee('billing@example.test')
        ->assertDontSee(route('admin.clients.contacts.store', $client), false)
        ->assertDontSee(route('admin.clients.contacts.destroy', [$client, $contact]), false);
});

test('the users tab shows the owner and each login\'s permissions, read-only', function () {
    $client = Client::factory()->create();
    $owner = User::factory()->create(['email' => 'owner@example.test']);
    $client->users()->attach($owner->id, ['owner' => true]);
    $member = User::factory()->create(['email' => 'accountant@example.test']);
    $client->users()->attach($member->id, ['owner' => false, 'permissions' => json_encode(['invoices', 'quotes'])]);

    $this->actingAs(accStaff(), 'admin')
        ->get(route('admin.clients.show', ['client' => $client, 'tab' => 'users']))
        ->assertOk()
        ->assertSee('owner@example.test')
        ->assertSee('accountant@example.test')
        ->assertSee(__('client.account_users.owner'))
        ->assertSee(__('client.account_users.perm_invoices'))
        ->assertSee(__('client.account_users.perm_quotes'))
        ->assertDontSee(__('client.account_users.perm_managedomains'))
        ->assertDontSee('name="permissions[]"', false);
});

test('staff add a contact with the client area\'s rules and the default email kinds', function () {
    $client = Client::factory()->create();

    $this->actingAs(accStaff(), 'admin')
        ->post(route('admin.clients.contacts.store', $client), accContactPayload())
        ->assertRedirect(route('admin.clients.show', ['client' => $client, 'tab' => 'contacts']))
        ->assertSessionHas('success');

    $contact = Contact::where('client_id', $client->id)->firstOrFail();

    expect($contact->email)->toBe('accounts@example.test')
        ->and($contact->company_name)->toBe('Analytical Ltd')
        ->and($contact->general_emails)->toBeTrue()
        ->and($contact->invoice_emails)->toBeTrue()
        ->and($contact->support_emails)->toBeTrue()
        ->and(ActivityLog::where('client_id', $client->id)->where('description', 'like', '%added contact accounts@example.test%')->exists())->toBeTrue();
});

test('staff edit a contact and its email kinds exactly as ticked', function () {
    $client = Client::factory()->create();
    $contact = Contact::factory()->create(['client_id' => $client->id]);

    $this->actingAs(accStaff(), 'admin')
        ->put(route('admin.clients.contacts.update', [$client, $contact]), accContactPayload([
            'email' => 'new@example.test',
            'invoice_emails' => '1',
        ]))
        ->assertRedirect(route('admin.clients.show', ['client' => $client, 'tab' => 'contacts']));

    $contact->refresh();

    expect($contact->email)->toBe('new@example.test')
        ->and($contact->invoice_emails)->toBeTrue()
        ->and($contact->general_emails)->toBeFalse()
        ->and($contact->support_emails)->toBeFalse()
        ->and(ActivityLog::where('client_id', $client->id)->where('description', 'like', '%updated contact new@example.test%')->exists())->toBeTrue();
});

test('staff remove a contact', function () {
    $client = Client::factory()->create();
    $contact = Contact::factory()->create(['client_id' => $client->id]);

    $this->actingAs(accStaff(), 'admin')
        ->delete(route('admin.clients.contacts.destroy', [$client, $contact]))
        ->assertSessionHas('success');

    expect(Contact::find($contact->id))->toBeNull();
});

test('input the client area would reject is rejected here too', function (array $bad, string $field) {
    $client = Client::factory()->create();
    $contact = Contact::factory()->create(['client_id' => $client->id, 'email' => 'kept@example.test']);
    $staff = accStaff();

    $this->actingAs($staff, 'admin')
        ->post(route('admin.clients.contacts.store', $client), accContactPayload($bad))
        ->assertSessionHasErrors($field);

    $this->actingAs($staff, 'admin')
        ->put(route('admin.clients.contacts.update', [$client, $contact]), accContactPayload($bad))
        ->assertSessionHasErrors($field);

    expect(Contact::where('client_id', $client->id)->count())->toBe(1)
        ->and($contact->fresh()->email)->toBe('kept@example.test');
})->with([
    'no first name' => [['first_name' => ''], 'first_name'],
    'no last name' => [['last_name' => ''], 'last_name'],
    'not an email' => [['email' => 'not-an-email'], 'email'],
    'first name too long' => [['first_name' => str_repeat('a', 101)], 'first_name'],
    'phone too long' => [['phone_number' => str_repeat('1', 51)], 'phone_number'],
]);

test('another client\'s contact cannot be reached through this client', function () {
    $client = Client::factory()->create();
    $other = Contact::factory()->create(['email' => 'other@example.test']);
    $staff = accStaff();

    $this->actingAs($staff, 'admin')
        ->put(route('admin.clients.contacts.update', [$client, $other]), accContactPayload())
        ->assertNotFound();

    $this->actingAs($staff, 'admin')
        ->delete(route('admin.clients.contacts.destroy', [$client, $other]))
        ->assertNotFound();

    expect($other->fresh()->email)->toBe('other@example.test');
});

test('staff without edit_clients cannot change contacts', function () {
    $client = Client::factory()->create();
    $contact = Contact::factory()->create(['client_id' => $client->id, 'email' => 'kept@example.test']);
    $staff = accStaff(['list_clients', 'view_clients']);

    $this->actingAs($staff, 'admin')
        ->post(route('admin.clients.contacts.store', $client), accContactPayload())
        ->assertForbidden();

    $this->actingAs($staff, 'admin')
        ->put(route('admin.clients.contacts.update', [$client, $contact]), accContactPayload())
        ->assertForbidden();

    $this->actingAs($staff, 'admin')
        ->delete(route('admin.clients.contacts.destroy', [$client, $contact]))
        ->assertForbidden();

    expect(Contact::where('client_id', $client->id)->count())->toBe(1)
        ->and($contact->fresh()->email)->toBe('kept@example.test');
});

test('no admin route changes the logins on a client\'s account', function () {
    $writers = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'admin.clients.'))
        ->filter(fn ($route) => str_contains($route->uri(), 'user'))
        ->filter(fn ($route) => array_diff($route->methods(), ['GET', 'HEAD']) !== [])
        ->map(fn ($route) => $route->getName())
        ->values()
        ->all();

    expect($writers)->toBe([]);
});
