<?php

namespace App\Listeners;

use App\Events\InvoicePaid;
use App\Models\InvoiceItem;
use App\Models\ServiceAddon;
use App\Services\Addons\AddonExecutionService;

class FulfillAddonsOnPaymentListener
{
    public function __construct(private readonly AddonExecutionService $executor) {}

    public function handleInvoicePaid(InvoicePaid $event): void
    {
        if (! $this->executor->enabled()) {
            return;
        }

        $ids = InvoiceItem::query()
            ->where('invoice_id', $event->invoice->id)
            ->where('type', 'Addon')
            ->pluck('rel_id')
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        foreach (ServiceAddon::with('service', 'addon')->findMany($ids) as $addon) {
            $this->executor->enqueueAutomatic($addon, 'payment', $event->invoice);
        }
    }
}
