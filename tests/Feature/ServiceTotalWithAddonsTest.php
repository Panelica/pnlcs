<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\User;

/*
 * The admin service page showed no combined recurring total - the amount row
 * covered the primary item only, and the addon lived further down the page.
 * The admin billing block and the client's services tab now show "Total with
 * addons" whenever active same-cycle addons add to it; the raw service amount
 * stays visible because it drives renewals. The customer's own service page
 * shows the same total by the same rule.
 */

function serviceWithClient(): Service
{
    $client = Client::factory()->create();

    return Service::factory()->create([
        'client_id' => $client->id,
        'amount' => 150.00,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
    ]);
}

test('the service billing block shows the combined total when addons exist', function () {
    $admin = Admin::factory()->create();
    $service = serviceWithClient();

    ServiceAddon::create([
        'service_id' => $service->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 25.00,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
    ]);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.services.show', $service))
        ->assertOk()
        ->assertSee(__('admin.services.total_with_addons'))
        ->assertSee(money_fmt(175.00));
});

test('no total line appears when there is nothing to combine', function () {
    $admin = Admin::factory()->create();
    $service = serviceWithClient();

    // An addon on another cycle is skipped, not converted.
    ServiceAddon::create([
        'service_id' => $service->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 25.00,
        'billing_cycle' => 'Annually',
        'status' => 'active',
    ]);

    expect($service->recurringTotalWithAddons())->toBe(150.00);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.services.show', $service))
        ->assertOk()
        ->assertDontSee(__('admin.services.total_with_addons'));
});

test('the client services tab shows the combined amount', function () {
    $admin = Admin::factory()->create();
    $service = serviceWithClient();

    // qty is not a multiplier here: the billing engine invoices the addon
    // amount once, so the total counts it once too.
    ServiceAddon::create([
        'service_id' => $service->id,
        'client_id' => $service->client_id,
        'qty' => 2,
        'amount' => 10.00,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
    ]);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.clients.show', ['client' => $service->client_id, 'tab' => 'services']))
        ->assertOk()
        ->assertSee(__('admin.services.total_with_addons'))
        ->assertSee(money_fmt(160.00));
});

test('the customer sees the total of the active add-ons and nothing for the others', function () {
    $service = serviceWithClient();
    $user = User::factory()->create();
    $user->clients()->attach($service->client_id);
    $addon = ServiceAddon::create([
        'service_id' => $service->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 25.00,
        'billing_cycle' => 'Monthly',
        'status' => 'cancelled',
    ]);

    $this->actingAs($user)->get(route('client.services.show', $service))
        ->assertOk()
        ->assertDontSee(__('client.services.total_with_addons'));

    $addon->update(['status' => 'active']);

    $this->actingAs($user)->get(route('client.services.show', $service))
        ->assertOk()
        ->assertSee(__('client.services.total_with_addons'))
        ->assertSee(display_money_fmt(175.00));
});
