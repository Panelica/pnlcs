<?php

namespace App\Services;

use App\Console\Commands\SuspensionCommand;
use App\Enums\InvoiceStatus;
use App\Enums\ServiceStatus;
use App\Events\ServiceUnsuspended;
use App\Mail\ServiceUnsuspensionMail;
use App\Models\Invoice;
use App\Models\Service;
use App\Services\Module\ModuleRegistry;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Lifts an overdue suspension after a payment has cleared the debt.
 *
 * The payment event and the scheduled sweep both come through here, so they
 * cannot disagree about what counts as paid or what may be switched back on.
 */
class UnsuspendOnPaymentService
{
    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly ModuleRegistry $registry,
    ) {}

    /**
     * @return 'unsuspended'|'behind'|'skipped'|'not_billing'|'not_eligible'|'failed'
     */
    public function handle(Service $service): string
    {
        if (! $this->suspendedForNonPayment($service)) {
            return 'not_billing';
        }

        // At least one invoice for this service has been paid. Not "paid
        // recently": the window used to be twenty-four hours, so a run missed
        // - the scheduler stopped, an admin marked an old invoice paid - left
        // the service off for good, with nothing owed and the payment on the
        // books.
        $hasPaidInvoice = Invoice::where('client_id', $service->client_id)
            ->where('status', InvoiceStatus::Paid->value)
            ->whereHas('items', function ($q) use ($service) {
                $q->where('rel_id', $service->id)
                    ->whereIn('type', ['Hosting', 'Service', 'hosting', 'service']);
            })
            ->exists();

        // Nothing still outstanding against it. Every invoice that is not
        // settled, not only unpaid and overdue: a bank-transfer notice moves
        // the invoice to payment_pending before any money has arrived, and a
        // part payment to partially_paid. Both used to read as "nothing owed",
        // so the notice alone, with any earlier paid invoice, switched the
        // service back on.
        $hasOverdue = Invoice::where('client_id', $service->client_id)
            ->whereNotIn('status', [...InvoiceStatus::settled(), InvoiceStatus::Draft->value])
            ->whereHas('items', function ($q) use ($service) {
                $q->where('rel_id', $service->id);
            })
            ->exists();

        // And the client is not carrying a debt that auto-suspend would act on
        // tomorrow morning. Auto-suspend asks about the client, this asked only
        // about the service, so a client behind on a domain renewal had their
        // hosting switched off at 07:00 and back on by 07:30, day after day,
        // with an email each way. With AutoSuspendInvoicedOnly the debt that
        // counts is this service's own, as it is for suspending. By the
        // service's own product's grace, as auto-suspend counts it.
        if (SuspensionCommand::behindFor($service)) {
            return 'behind';
        }

        // The queue has already worked out that some of these cannot come
        // right - a service the panel has no account for will not grow one
        // because this runs again. Asking every half hour wrote the same
        // refusal to the log about a hundred times a day.
        if ($this->provisioning->hasGivenUp($service, 'unsuspend')) {
            return 'skipped';
        }

        if (! $hasPaidInvoice || $hasOverdue) {
            return 'not_eligible';
        }

        $service->loadMissing('client', 'server');

        $serverModule = $service->server_id
            ? $this->registry->getServerModule($service->server->type ?? 'custom')
            : null;

        if ($serverModule) {
            // Through the provisioning service, which queues a retry and
            // raises the alert. Calling the module here meant a refusal went
            // to the log and no further: no retry, nobody told, a customer who
            // had paid left switched off until somebody happened to read it.
            $result = $this->provisioning->unsuspendAccount($service);

            if (! ($result['success'] ?? false)) {
                Log::warning("Unsuspend failed for service #{$service->id}: "
                    .($result['message'] ?? 'unknown error').' — queued for retry');

                return 'failed';
            }

            // unsuspendAccount has already cleared the suspension.
            $service->refresh();
        } else {
            $service->update([
                'status' => ServiceStatus::Active->value,
                'suspension_date' => null,
                'suspension_reason' => null,
            ]);
            // As unsuspendAccount does for a service on a server.
            event(new ServiceUnsuspended($service));
        }

        if ($service->client?->email) {
            try {
                Mail::to($service->client->email)->queue(new ServiceUnsuspensionMail($service));
            } catch (\Throwable $e) {
                Log::warning("Unsuspension mail failed for service #{$service->id}: {$e->getMessage()}");
            }
        }

        return 'unsuspended';
    }

    /**
     * Whether this is a suspension the billing side put in place.
     *
     * SuspensionCommand writes "Overdue Invoice - Automatic Suspension". A
     * blank reason is treated as ours too: services suspended before that text
     * existed carry nothing, and leaving them off forever helps nobody.
     */
    private function suspendedForNonPayment(Service $service): bool
    {
        $reason = trim((string) $service->suspension_reason);

        if ($reason === '') {
            return true;
        }

        return str_contains(strtolower($reason), 'overdue')
            || str_contains(strtolower($reason), 'unpaid');
    }
}
