<?php

use App\Models\Client;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Modules\Servers\Panelica\PanelicaModule;

/*
 * A reseller product opened an ordinary user account on Panelica: the module
 * never sent a role. It opens a reseller account now, on the product's plan,
 * which the panel needs to give the reseller its limits. Reseller accounts can
 * be linked to a service like customer accounts.
 */
// Named for this module: PleskResellerTest declares its own resellerService()
// and Pest's helper functions share one namespace.
function panelicaResellerService(string $type, array $config): Service
{
    $server = Server::factory()->create([
        'type' => 'panelica', 'hostname' => 'panel.test', 'ip_address' => '', 'port' => 8443,
        'username' => 'admin', 'password' => 'pk_live_key', 'access_hash' => 'sk_live_secret',
    ]);
    $client = Client::factory()->create();
    $product = Product::factory()->create([
        'group_id' => ProductGroup::factory()->create()->id, 'type' => $type, 'server_type' => 'panelica', 'config_options' => json_encode($config),
    ]);

    return Service::factory()->create([
        'client_id' => $client->id, 'product_id' => $product->id, 'server_id' => $server->id,
        'order_id' => Order::factory()->create(['client_id' => $client->id])->id,
        'domain' => 'reseller.test', 'status' => 'pending', 'username' => null,
    ]);
}

function resellerAccountRequest(): ?array
{
    $pair = collect(Http::recorded())->first(fn ($pair) => $pair[0]->method() === 'POST' && str_ends_with($pair[0]->url(), '/v1/accounts'));

    return $pair ? $pair[0]->data() : null;
}

function resellerPanel(): void
{
    Http::fake([
        '*/v1/accounts' => Http::response(['data' => ['id' => 'acct-1']], 201),
        '*/v1/domains' => Http::response(['data' => ['id' => 'dom-1']], 201),
        '*' => Http::response(['data' => []], 200),
    ]);
}

it('opens a reseller account on the plan of a reseller product', function () {
    resellerPanel();
    $result = (new PanelicaModule)->create(panelicaResellerService('reseller', ['package_name' => 'plan-reseller']));

    expect($result['success'])->toBeTrue()
        ->and(resellerAccountRequest())->toMatchArray(['role' => 'RESELLER', 'plan_id' => 'plan-reseller']);
});

it('sends no role for a hosting product', function () {
    resellerPanel();
    (new PanelicaModule)->create(panelicaResellerService('hosting', ['package_name' => 'plan-basic']));

    expect(resellerAccountRequest())->not->toHaveKey('role');
});

it('refuses a reseller product without a plan before creating anything', function () {
    resellerPanel();
    $result = (new PanelicaModule)->create(panelicaResellerService('reseller', ['package_name' => '']));

    expect($result['success'])->toBeFalse()
        ->and($result['message'])->toBe(__('panelica.reseller_needs_plan'))
        // A setting only staff can change: retrying would fail the same way five times.
        ->and($result['data']['retryable'] ?? null)->toBeFalse()
        ->and(resellerAccountRequest())->toBeNull();
});

it('lists reseller accounts for linking, and not the panel administrators', function () {
    Http::fake(['*/v1/accounts' => Http::response(['data' => [
        ['id' => 'u1', 'username' => 'alice', 'role' => 'USER'],
        ['id' => 'r1', 'username' => 'bob', 'role' => 'RESELLER'],
        ['id' => 'a1', 'username' => 'root', 'role' => 'ROOT'],
        ['id' => 'a2', 'username' => 'admin', 'role' => 'ADMIN'],
    ]])]);
    $server = Server::factory()->create(['type' => 'panelica', 'hostname' => 'panel.test', 'ip_address' => '', 'port' => 8443, 'password' => 'pk', 'access_hash' => 'sk']);

    $accounts = collect((new PanelicaModule)->listAccounts($server))->keyBy('id');

    expect($accounts->keys()->sort()->values()->all())->toBe(['r1', 'u1'])
        ->and($accounts['r1']['kind'])->toBe('reseller')
        ->and($accounts['u1']['kind'])->toBe('account');
});
