<?php

use App\Enums\ClientStatus;
use App\Events\ServiceActivated;
use App\Models\Client;
use App\Models\Service;

/**
 * A client with a running service must not read Inactive: that status feeds
 * the admin lists, the client filters and the "active clients" counts.
 */
it('promotes an inactive client when a service of theirs goes active', function () {
    $client = Client::factory()->create(['status' => ClientStatus::Inactive]);
    $service = Service::factory()->create(['client_id' => $client->id]);

    event(new ServiceActivated($service));

    expect($client->fresh()->status)->toBe(ClientStatus::Active);
});

it('leaves an already active client alone', function () {
    $client = Client::factory()->create(['status' => ClientStatus::Active]);

    expect($client->activateForLiveService())->toBeFalse()
        ->and($client->fresh()->status)->toBe(ClientStatus::Active);
});

it('does not reopen a closed account', function () {
    // Closing is an operator's decision; a new service must not undo it.
    $client = Client::factory()->create(['status' => ClientStatus::Closed]);

    expect($client->activateForLiveService())->toBeFalse()
        ->and($client->fresh()->status)->toBe(ClientStatus::Closed);
});

it('records why the status changed', function () {
    $client = Client::factory()->create(['status' => ClientStatus::Inactive]);

    expect($client->activateForLiveService('operator'))->toBeTrue();

    $this->assertDatabaseHas('activity_logs', [
        'client_id' => $client->id,
        'user' => 'operator',
    ]);
});
