<?php

use App\Models\Client;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Services\ServerAccountSync;

/*
 * Adopting the panel after the billing records means services already exist
 * for accounts the server has always hosted. The sync page's only mode was
 * create-a-new-service, which would duplicate them. An unlinked account can
 * now be linked to an existing service: the service keeps its billing and
 * gains the account; a second service on the same account is refused, and so
 * is a service that has neither the account's domain nor its email.
 */

function linkSyncModule(): object
{
    return new class
    {
        public function listAccounts(object $server): array
        {
            return [[
                'id' => 'acct-1',
                'domain' => 'existing.example',
                'username' => 'existing',
                'email' => 'owner@existing.example',
                'status' => 'active',
            ]];
        }
    };
}

function linkSyncServer(): array
{
    $server = Server::factory()->create();
    $product = Product::factory()->create(['type' => 'custom', 'server_type' => $server->type]);
    $service = Service::factory()->create([
        'client_id' => Client::factory()->create(['email' => 'owner@existing.example'])->id,
        'product_id' => $product->id,
        'server_id' => $server->id,
        'domain' => null,
        'status' => 'active',
    ]);

    return [$server, $service];
}

test('an account can be linked to an existing service instead of duplicated', function () {
    [$server, $service] = linkSyncServer();
    $module = linkSyncModule();
    $sync = app(ServerAccountSync::class);
    $account = $sync->accounts($server, $module)[0];

    $result = $sync->linkExisting($server, $module, $account, $service, 'Tester');

    expect($result['success'])->toBeTrue()
        ->and($service->fresh()->domain)->toBe('existing.example')
        // The claim is recorded under the module key the fallback uses.
        ->and($service->fresh()->module_data['panelica_user_id'])->toBe('acct-1');

    $this->assertDatabaseHas('activity_logs', ['client_id' => $service->client_id]);
});

test('module state the service already carries survives the link', function () {
    [$server, $service] = linkSyncServer();
    $service->forceFill(['module_data' => ['panelica_app_template' => 'wordpress']])->save();
    $module = linkSyncModule();
    $sync = app(ServerAccountSync::class);

    expect($sync->linkExisting($server, $module, $sync->accounts($server, $module)[0], $service, 'Tester')['success'])->toBeTrue()
        // Equal, not identical: the database orders the keys itself.
        ->and($service->fresh()->module_data)->toEqual([
            'panelica_app_template' => 'wordpress',
            'panelica_user_id' => 'acct-1',
        ]);
});

test('a second service on the same account is refused', function () {
    [$server, $service] = linkSyncServer();
    $module = linkSyncModule();
    $sync = app(ServerAccountSync::class);
    $account = $sync->accounts($server, $module)[0];
    $other = Service::factory()->create([
        'client_id' => $service->client_id,
        'product_id' => $service->product_id,
        'server_id' => $server->id,
        'status' => 'active',
    ]);

    expect($sync->linkExisting($server, $module, $account, $service, 'Tester')['success'])->toBeTrue()
        ->and($sync->linkExisting($server, $module, $account, $other, 'Tester')['success'])->toBeFalse()
        // Nothing of the account reached the service that was turned away.
        ->and($other->fresh()->module_data)->toBeEmpty();
});

test('a service already linked to another account is refused', function () {
    [$server, $service] = linkSyncServer();
    $module = new class
    {
        public function listAccounts(object $server): array
        {
            return [
                ['id' => 'a1', 'domain' => 'one.example', 'username' => 'one', 'email' => 'owner@existing.example', 'status' => 'active'],
                ['id' => 'a2', 'domain' => 'two.example', 'username' => 'two', 'email' => 'owner@existing.example', 'status' => 'active'],
            ];
        }
    };
    $sync = app(ServerAccountSync::class);
    $accounts = $sync->accounts($server, $module);

    expect($sync->linkExisting($server, $module, $accounts[0], $service, 'Tester')['success'])->toBeTrue()
        ->and($sync->linkExisting($server, $module, $accounts[1], $service, 'Tester')['success'])->toBeFalse();
});

test('a service with no server is pinned to the one its account is on', function () {
    // Left empty, the module layer later picks a server by group and saves
    // that guess, which need not be this one.
    [$server, $service] = linkSyncServer();
    $service->forceFill(['server_id' => null])->save();
    $module = linkSyncModule();
    $sync = app(ServerAccountSync::class);

    expect($sync->linkExisting($server, $module, $sync->accounts($server, $module)[0], $service, 'Tester')['success'])->toBeTrue()
        ->and($service->fresh()->server_id)->toBe($server->id);
});

test('a service assigned to another server is refused, not moved', function () {
    [$server, $service] = linkSyncServer();
    $elsewhere = Server::factory()->create();
    $service->forceFill(['server_id' => $elsewhere->id])->save();
    $module = linkSyncModule();
    $sync = app(ServerAccountSync::class);

    expect($sync->linkExisting($server, $module, $sync->accounts($server, $module)[0], $service, 'Tester')['success'])->toBeFalse()
        ->and($service->fresh()->server_id)->toBe($elsewhere->id)
        ->and($service->fresh()->module_data)->toBeEmpty();
});

test('a user name is not written as the domain of the service', function () {
    // The Panelica module lists its accounts by user name and email.
    [$server, $service] = linkSyncServer();
    $service->forceFill(['username' => null])->save();
    $module = new class
    {
        public function listAccounts(object $server): array
        {
            return [['id' => 'u-7', 'username' => 'rossi', 'email' => 'Owner@Existing.example', 'status' => 'ACTIVE', 'kind' => 'account']];
        }
    };
    $sync = app(ServerAccountSync::class);

    expect($sync->linkExisting($server, $module, $sync->accounts($server, $module)[0], $service, 'Tester')['success'])->toBeTrue()
        ->and($service->fresh())
        ->domain->toBeNull()
        ->username->toBe('rossi')
        ->module_data->toBe(['panelica_user_id' => 'u-7']);
});
