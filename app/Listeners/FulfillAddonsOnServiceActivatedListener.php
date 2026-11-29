<?php

namespace App\Listeners;

use App\Events\ServiceActivated;
use App\Models\ServiceAddon;
use App\Services\Addons\AddonExecutionService;

class FulfillAddonsOnServiceActivatedListener
{
    public function __construct(private readonly AddonExecutionService $executor) {}

    public function handle(ServiceActivated $event): void
    {
        if (! $this->executor->enabled()) {
            return;
        }

        $addons = ServiceAddon::query()
            ->where('service_id', $event->service->id)
            ->where('status', 'active')
            ->with('service', 'addon', 'order.invoice')
            ->get();

        foreach ($addons as $addon) {
            $invoice = $addon->order?->invoice;
            $this->executor->enqueueAutomatic($addon, 'service_activated', $invoice);
        }
    }
}
