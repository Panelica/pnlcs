<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;

/*
 * Two things the admin domain screen could not do: correct the billing
 * amounts, and remove a domain record that was added by mistake.
 */

function bdAdmin(): Admin
{
    return Admin::factory()->create([
        'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
    ]);
}

function bdDomain(array $attrs = []): Domain
{
    return Domain::create(array_merge([
        'client_id' => Client::factory()->create()->id,
        'type' => 'register',
        'domain' => 'billing.example',
        'registrar' => 'Manual',
        'status' => 'active',
        'first_payment_amount' => 10,
        'recurring_amount' => 20,
    ], $attrs));
}

it('deletes a domain record from the panel', function () {
    $this->withoutMiddleware(VerifyCsrfToken::class);
    $domain = bdDomain();

    $this->actingAs(bdAdmin(), 'admin')
        ->delete(route('admin.domains.destroy', $domain))
        ->assertRedirect(route('admin.domains.index'));

    expect(Domain::find($domain->id))->toBeNull();
});

it('updates the two billing amounts', function () {
    $this->withoutMiddleware(VerifyCsrfToken::class);
    $domain = bdDomain();

    $this->actingAs(bdAdmin(), 'admin')
        ->post(route('admin.domains.billing', $domain), [
            'first_payment_amount' => '12.50',
            'recurring_amount' => '25.00',
        ])->assertRedirect();

    $fresh = $domain->fresh();
    expect((float) $fresh->first_payment_amount)->toBe(12.5)
        ->and((float) $fresh->recurring_amount)->toBe(25.0);
});

it('updates the next payment date from the billing panel', function () {
    $this->withoutMiddleware(VerifyCsrfToken::class);
    $domain = bdDomain();

    $due = now()->addMonths(3)->toDateString();

    $this->actingAs(bdAdmin(), 'admin')
        ->post(route('admin.domains.billing', $domain), [
            'next_due_date' => $due,
        ])->assertRedirect();

    expect($domain->fresh()->next_due_date->toDateString())->toBe($due);
});

it('rejects a negative billing amount', function () {
    $this->withoutMiddleware(VerifyCsrfToken::class);
    $domain = bdDomain();

    $this->actingAs(bdAdmin(), 'admin')
        ->post(route('admin.domains.billing', $domain), [
            'recurring_amount' => '-1',
        ])->assertSessionHasErrors('recurring_amount');

    expect((float) $domain->fresh()->recurring_amount)->toBe(20.0);
});

// A domain's note could only be read, and only when the WHMCS import had put
// one there (discussion #657).
it('lets staff write, change and clear the note on a domain', function () {
    $this->withoutMiddleware(VerifyCsrfToken::class);
    $domain = bdDomain();
    $admin = bdAdmin();

    $this->actingAs($admin, 'admin')->get(route('admin.domains.show', $domain))->assertOk()
        ->assertSee('action="'.route('admin.domains.notes', $domain).'"', false);

    $this->actingAs($admin, 'admin')
        ->post(route('admin.domains.notes', $domain), ['notes' => "Renewal agreed by phone.\nSecond line"])
        ->assertRedirect()->assertSessionHas('success');
    expect($domain->fresh()->notes)->toBe("Renewal agreed by phone.\nSecond line");

    $this->actingAs($admin, 'admin')->get(route('admin.domains.show', $domain))->assertSee('Renewal agreed by phone.');

    $this->actingAs($admin, 'admin')->post(route('admin.domains.notes', $domain), ['notes' => ''])->assertRedirect();
    expect($domain->fresh()->notes)->toBeNull();
});

it('keeps the note away from the customer and from staff who may not manage domains', function () {
    $this->withoutMiddleware(VerifyCsrfToken::class);
    $domain = bdDomain(['notes' => 'Staff only: disputed ownership']);
    $user = User::factory()->create();
    $user->clients()->attach($domain->client_id, ['owner' => true]);

    $this->actingAs($user)->get(route('client.domains.show', $domain))->assertOk()
        ->assertDontSee('disputed ownership');
    $this->actingAs($user)->get(route('client.domains.index'))->assertOk()
        ->assertDontSee('disputed ownership');

    $limited = Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => ['view_dashboard']])->id]);
    $this->actingAs($limited, 'admin')->post(route('admin.domains.notes', $domain), ['notes' => 'changed'])->assertForbidden();
    expect($domain->fresh()->notes)->toBe('Staff only: disputed ownership');
});
