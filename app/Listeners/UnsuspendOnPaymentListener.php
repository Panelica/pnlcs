<?php

namespace App\Listeners;

use App\Enums\ServiceStatus;
use App\Events\InvoicePaid;
use App\Models\Service;
use App\Services\UnsuspendOnPaymentService;
use Illuminate\Support\Facades\Log;

/**
 * Switch a suspended service back on as soon as its payment is booked.
 *
 * The scheduled sweep remains the fallback for a missed event, a manual
 * payment or a service that was still waiting on another debt.
 */
class UnsuspendOnPaymentListener
{
    public function __construct(private readonly UnsuspendOnPaymentService $unsuspender) {}

    public function handle(InvoicePaid $event): void
    {
        $clientId = $event->invoice->client_id;

        if (! $clientId) {
            return;
        }

        try {
            Service::where('client_id', $clientId)
                ->where('status', ServiceStatus::Suspended->value)
                ->get()
                ->each(fn (Service $service) => $this->unsuspender->handle($service));
        } catch (\Throwable $e) {
            Log::error('UnsuspendOnPaymentListener failed', [
                'invoice_id' => $event->invoice->id,
                'client_id' => $clientId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
