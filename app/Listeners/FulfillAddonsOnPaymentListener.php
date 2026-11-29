<?php

namespace App\Listeners;

use App\Events\InvoicePaid;
use App\Models\InvoiceItem;
use App\Models\ServiceAddon;
use App\Services\Addons\AddonExecutionService;
use App\Support\Addons\AddonPayloadSanitizer;
use Illuminate\Support\Facades\Log;
use Throwable;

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
            try {
                $this->executor->enqueueAutomatic($addon, 'payment', $event->invoice);
            } catch (Throwable $e) {
                Log::warning('FulfillAddonsOnPayment: could not queue addon fulfilment', [
                    'service_addon_id' => $addon->id,
                    'exception' => $e::class,
                    'error' => app(AddonPayloadSanitizer::class)->sanitizeText($e->getMessage()),
                ]);
            }
        }
    }
}
