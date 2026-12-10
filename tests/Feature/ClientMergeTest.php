<?php

use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Currency;
use App\Models\CustomField;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ClientMergeService;
use Illuminate\Support\Facades\DB;

/*
 * The same customer ends up with two accounts and nothing brought them
 * together. The merge is off until the operator turns it on, shows what moves
 * before anything does, wants the emptied account's id typed, runs in one
 * transaction and leaves stored cards where they are.
 */

function cmAdmin(array $permissions = ['view_clients', 'delete_clients']): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => $permissions])->id]);
}

function cmOn(): void
{
    Setting::set(ClientMergeService::SETTING, '1', 'general');
}

/** @return array{0: Client, 1: Client} the account to empty and the one to keep */
function cmPair(): array
{
    $currency = Currency::factory()->create();

    return [
        Client::factory()->create(['currency_id' => $currency->id, 'credit' => 15]),
        Client::factory()->create(['currency_id' => $currency->id, 'credit' => 10]),
    ];
}

test('the merge is not there until the operator turns it on', function () {
    [$from, $into] = cmPair();

    $this->actingAs(cmAdmin(), 'admin')->get(route('admin.clients.merge', $from))->assertNotFound();
    $this->actingAs(cmAdmin(), 'admin')->post(route('admin.clients.merge.store', $from), ['into' => $into->id, 'confirm_id' => (string) $from->id])->assertNotFound();
    $this->actingAs(cmAdmin(), 'admin')->get(route('admin.clients.show', $from))->assertOk()->assertDontSee(route('admin.clients.merge', $from), false);
});

test('the page shows what moves, with a count per type, before anything moves', function () {
    cmOn();
    [$from, $into] = cmPair();
    Service::factory()->count(2)->create(['client_id' => $from->id]);
    Invoice::factory()->create(['client_id' => $from->id]);

    $this->actingAs(cmAdmin(), 'admin')->get(route('admin.clients.merge', $from).'?into='.$into->id)->assertOk()
        ->assertSee('data-merge-count="services">2<', false)
        ->assertSee('data-merge-count="invoices">1<', false);

    expect(Service::where('client_id', $from->id)->count())->toBe(2);
});

test('a merge moves the account\'s records, logins, credit and custom fields, and leaves the cards', function () {
    cmOn();
    [$from, $into] = cmPair();
    $service = Service::factory()->create(['client_id' => $from->id]);
    $domain = Domain::factory()->create(['client_id' => $from->id]);
    $invoice = Invoice::factory()->create(['client_id' => $from->id]);
    $ticket = Ticket::factory()->create(['client_id' => $from->id]);
    $card = PaymentMethod::create(['client_id' => $from->id, 'gateway_name' => 'stripe', 'payment_type' => 'cc', 'last_four' => '4242', 'remote_token' => 'pm_1']);
    DB::table('services')->where('id', $service->id)->update(['pay_method_id' => $card->id]);
    DB::table('invoices')->where('id', $invoice->id)->update(['pay_method_id' => $card->id]);

    $owner = User::factory()->create();
    $from->users()->attach($owner->id, ['owner' => true]);
    $keeper = User::factory()->create();
    $into->users()->attach($keeper->id, ['owner' => true]);

    $vat = CustomField::create(['type' => 'client', 'field_name' => 'VAT', 'field_type' => 'text']);
    $ref = CustomField::create(['type' => 'client', 'field_name' => 'Ref', 'field_type' => 'text']);
    DB::table('custom_field_values')->insert([
        ['field_id' => $vat->id, 'rel_id' => $from->id, 'value' => 'PL123'],
        ['field_id' => $ref->id, 'rel_id' => $from->id, 'value' => 'old-ref'],
        ['field_id' => $ref->id, 'rel_id' => $into->id, 'value' => 'kept-ref'],
    ]);

    $this->actingAs(cmAdmin(), 'admin')->post(route('admin.clients.merge.store', $from), ['into' => $into->id, 'confirm_id' => (string) $from->id])
        ->assertRedirect(route('admin.clients.show', $into));

    expect($service->fresh()->client_id)->toBe($into->id)
        ->and($service->fresh()->pay_method_id)->toBeNull()
        ->and($domain->fresh()->client_id)->toBe($into->id)
        ->and($invoice->fresh()->client_id)->toBe($into->id)
        ->and($invoice->fresh()->pay_method_id)->toBeNull()
        ->and($ticket->fresh()->client_id)->toBe($into->id)
        ->and($card->fresh()->client_id)->toBe($from->id)
        ->and((float) $into->fresh()->credit)->toBe(25.0)
        ->and((float) $from->fresh()->credit)->toBe(0.0)
        ->and($from->fresh()->status->value)->toBe('closed')
        ->and($from->users()->count())->toBe(0);

    $joined = $into->users()->where('users.id', $owner->id)->first();
    expect($joined)->not->toBeNull()
        ->and((bool) $joined->pivot->owner)->toBeFalse()
        ->and($joined->pivot->permissions)->toBeNull()
        ->and((bool) $into->users()->where('users.id', $keeper->id)->first()->pivot->owner)->toBeTrue();

    expect(DB::table('custom_field_values')->where('field_id', $vat->id)->value('rel_id'))->toBe($into->id)
        ->and(DB::table('custom_field_values')->where('field_id', $ref->id)->where('rel_id', $into->id)->value('value'))->toBe('kept-ref');

    expect(ActivityLog::where('client_id', $into->id)->where('description', 'like', "Client #{$from->id} merged into #{$into->id}%")->exists())->toBeTrue()
        ->and(ActivityLog::where('client_id', $from->id)->where('description', 'like', "Client #{$from->id} merged into #{$into->id}%")->exists())->toBeTrue();
});

test('nothing moves without the emptied account\'s id typed', function () {
    cmOn();
    [$from, $into] = cmPair();
    $service = Service::factory()->create(['client_id' => $from->id]);

    $this->actingAs(cmAdmin(), 'admin')->post(route('admin.clients.merge.store', $from), ['into' => $into->id, 'confirm_id' => (string) $into->id])
        ->assertSessionHasErrors('confirm_id');

    expect($service->fresh()->client_id)->toBe($from->id);
});

test('AfterClientMerge runs once the records moved, so a module can move its own rows', function () {
    cmOn();
    [$from, $into] = cmPair();
    Service::factory()->create(['client_id' => $from->id]);
    $runs = [];
    add_hook('AfterClientMerge', function ($vars) use (&$runs) {
        $runs[] = [$vars['fromUserID'], $vars['toUserID'], $vars['from']->id, $vars['into']->id, Service::where('client_id', $vars['fromUserID'])->count()];
    });

    $this->actingAs(cmAdmin(), 'admin')->post(route('admin.clients.merge.store', $from), ['into' => $into->id, 'confirm_id' => (string) $into->id])
        ->assertSessionHasErrors('confirm_id');
    expect($runs)->toBe([]);

    $this->actingAs(cmAdmin(), 'admin')->post(route('admin.clients.merge.store', $from), ['into' => $into->id, 'confirm_id' => (string) $from->id])
        ->assertRedirect(route('admin.clients.show', $into));

    expect($runs)->toBe([[$from->id, $into->id, $from->id, $into->id, 0]]);
});

test('accounts in different currencies, the same account, and staff who may not delete clients are refused', function () {
    cmOn();
    [$from] = cmPair();
    $other = Client::factory()->create(['currency_id' => Currency::factory()->create()->id]);

    $this->actingAs(cmAdmin(), 'admin')->post(route('admin.clients.merge.store', $from), ['into' => $other->id, 'confirm_id' => (string) $from->id])
        ->assertSessionHasErrors(['into' => __('admin.clients.merge_refused_currency')]);
    $this->actingAs(cmAdmin(), 'admin')->post(route('admin.clients.merge.store', $from), ['into' => $from->id, 'confirm_id' => (string) $from->id])
        ->assertSessionHasErrors(['into' => __('admin.clients.merge_refused_same')]);
    $this->actingAs(cmAdmin(['view_clients', 'edit_clients']), 'admin')->get(route('admin.clients.merge', $from))->assertForbidden();

    expect($from->fresh()->status->value)->toBe('active');
});

test('the setting is saved from the general settings', function () {
    $this->actingAs(cmAdmin(['manage_settings']), 'admin')->post(route('admin.settings.general.update'), [ClientMergeService::SETTING => '1']);

    expect(ClientMergeService::enabled())->toBeTrue();
});
