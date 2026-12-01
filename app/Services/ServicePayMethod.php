<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Models\Service;
use App\Models\ServiceAddon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which stored card pays a service's renewals.
 *
 * A client with several cards can have one service charged to one card and
 * another to a second card. services.pay_method_id records the choice; the
 * renewal run keeps services with different cards on different invoices and
 * writes the card onto the invoice as invoices.pay_method_id, which the
 * charger already reads as an instruction (AutoChargeService::cardFor). Null
 * on either means the client's default card, as before.
 */
class ServicePayMethod
{
    /**
     * The client's cards a service can be pinned to: stored with a gateway
     * and still accepted by it.
     *
     * @return Collection<int, PaymentMethod>
     */
    public function choices(int $clientId): Collection
    {
        return PaymentMethod::query()
            ->where('client_id', $clientId)
            ->where('status', PaymentMethod::STATUS_ACTIVE)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get()
            ->filter(fn (PaymentMethod $card) => $card->isVaulted())
            ->values();
    }

    /**
     * Pin a service to one of its client's cards, or back to the default
     * (null). False when the card is not one of choices().
     *
     * Open renewal invoices that carry nothing but this service follow the
     * choice, so a customer who picks a card the day after the invoice was
     * raised is charged on it. An invoice that also carries something else
     * keeps what it had: the choice was made for this service, not for the
     * rest of that invoice.
     */
    public function assign(Service $service, ?int $cardId): bool
    {
        // The form sent back what is already there: a card the gateway has
        // since stopped accepting stays named until somebody picks another.
        if ($cardId === $service->pay_method_id) {
            return true;
        }

        if ($cardId !== null && ! $this->choices((int) $service->client_id)->contains('id', $cardId)) {
            return false;
        }

        DB::transaction(function () use ($service, $cardId) {
            $service->forceFill(['pay_method_id' => $cardId])->save();

            $addonIds = ServiceAddon::where('service_id', $service->id)->pluck('id')->all();

            Invoice::query()
                ->where('client_id', $service->client_id)
                ->whereIn('status', [InvoiceStatus::Unpaid->value, InvoiceStatus::Overdue->value])
                ->whereHas('items', fn ($q) => $q->where('type', 'Hosting')->where('rel_id', $service->id))
                ->whereDoesntHave('items', fn ($q) => $q
                    ->where(fn ($other) => $other
                        ->where(fn ($line) => $line->whereIn('type', ['Hosting', 'Overage'])->where('rel_id', '!=', $service->id))
                        ->orWhere(fn ($line) => $line->where('type', 'Addon')->whereNotIn('rel_id', $addonIds ?: [0]))
                        ->orWhereNotIn('type', ['Hosting', 'Overage', 'Addon', 'Discount'])))
                ->update(['pay_method_id' => $cardId]);
        });

        return true;
    }

    /**
     * A card has been removed: the services that named it go back to the
     * default card for their next renewals. Invoices already raised on it are
     * left as they are, by AutoChargeService::cardFor's own rule that a named
     * card is never swapped for another one behind the customer's back; the
     * customer pays those by hand or picks a card for the service again.
     */
    public function forget(PaymentMethod $card): void
    {
        Service::where('pay_method_id', $card->id)->update(['pay_method_id' => null]);
    }
}
