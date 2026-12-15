<?php

use App\Models\Client;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\Module\ModuleRegistry;
use Tests\Fixtures\LegacyUsage\LegacyUsageModule;

/**
 * The service page's usage strip (disk, bandwidth, CPU, RAM) was drawn for
 * Panelica only, although HestiaCP and aaPanel answer the same usage endpoint
 * through their liveUsage(). Modules that declare their metrics (HestiaCP,
 * cPanel, Plesk, DirectAdmin) get the declared tiles instead of the fixed ones.
 */
function liveUsageService(string $type): array
{
    $server = Server::factory()->create(['type' => $type, 'hostname' => 'panel.test', 'ip_address' => '', 'port' => 8083, 'username' => 'admin', 'password' => 'x', 'access_hash' => 'y']);
    $client = Client::factory()->create();
    $product = Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id, 'server_type' => $type]);
    $service = Service::factory()->create([
        'client_id' => $client->id, 'product_id' => $product->id, 'server_id' => $server->id,
        'order_id' => Order::factory()->create(['client_id' => $client->id])->id, 'domain' => 'shop.test', 'status' => 'active',
    ]);
    $user = User::factory()->create();
    $user->clients()->attach($client->id);

    return [$user, $service];
}

// A module that declares its metrics answers the usage endpoint with them,
// and the page script writes those into #m-capacity and #m-counters. The page
// has to draw those two, or the answer has nowhere to go.
it('draws the declared tiles for a module that declares its metrics', function (string $type) {
    [$user, $service] = liveUsageService($type);

    $this->actingAs($user)->get(route('client.services.show', $service))
        ->assertOk()
        ->assertSee('id="m-capacity"', false)
        ->assertSee('id="m-counters"', false)
        ->assertDontSee('id="m-disk"', false)
        ->assertSee(route('client.services.usage', $service), false);
})->with(['hestiacp', 'cpanel', 'plesk', 'directadmin']);

it('keeps the fixed tiles for a module that only answers liveUsage', function () {
    // Every shipped panel module declares its metrics now, so the module on
    // the old path is a fixture: what a module written against 1.x still does.
    app(ModuleRegistry::class)
        ->registerServer('legacyusage', LegacyUsageModule::class);

    [$user, $service] = liveUsageService('legacyusage');

    $this->actingAs($user)->get(route('client.services.show', $service))
        ->assertOk()
        ->assertSee('id="m-disk"', false)
        ->assertDontSee('id="m-capacity"', false)
        ->assertSee(route('client.services.usage', $service), false);
});

it('leaves the strip off for a module that does not report usage', function () {
    // Every shipped panel module declares its metrics now, so the module
    // with nothing to report is the Custom one.
    [$user, $service] = liveUsageService('custom');

    $this->actingAs($user)->get(route('client.services.show', $service))
        ->assertOk()
        ->assertDontSee('id="m-disk"', false)
        ->assertDontSee('id="m-capacity"', false);
});
