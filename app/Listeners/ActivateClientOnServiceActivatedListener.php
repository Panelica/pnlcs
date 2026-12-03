<?php

namespace App\Listeners;

use App\Events\ServiceActivated;

/**
 * Covers the order and provisioning paths, which raise ServiceActivated.
 *
 * The admin service screen changes a status without raising any event, so it
 * calls Client::activateForLiveService() directly. Raising ServiceActivated
 * there instead would also mail the customer and fulfil addons, which is not
 * what an operator correcting a status asked for.
 */
class ActivateClientOnServiceActivatedListener
{
    public function handle(ServiceActivated $event): void
    {
        $event->service->client?->activateForLiveService();
    }
}
