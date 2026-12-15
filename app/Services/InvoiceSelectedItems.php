<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use App\Models\ServiceAddon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The services, addons and domains of one client that staff can put on an
 * invoice by hand (Admin > Invoices > Create, #564).
 *
 * A line typed by hand is of type Other, so paying it renewed nothing and
 * the due date had to be moved by hand. A chosen item is billed with the
 * renewal run's own lines (InvoiceGenerationService::renewalLines): the same
 * price, line type, rel_id and period, so paying the invoice renews the item
 * exactly as a renewal invoice does.
 */
class InvoiceSelectedItems
{
    /** The form field for each kind of item, and the line type it is billed as. */
    public const KINDS = ['services' => 'Hosting', 'addons' => 'Addon', 'domains' => 'Domain'];

    public function __construct(
        protected InvoiceGenerationService $generation
    ) {}

    /**
     * Everything of this client that can be billed, by kind.
     *
     * The same items the renewal run would bill, without its "is it due yet"
     * and auto-renew conditions: staff choosing an item is the decision to
     * bill it, early or after the customer turned renewal off. A service or
     * addon that is pending, terminated or cancelled has no period to renew,
     * and one priced at nothing has nothing to bill.
     *
     * @return array{services: Collection<int, Service>, addons: Collection<int, ServiceAddon>, domains: Collection<int, Domain>}
     */
    public function billable(Client $client): array
    {
        return [
            'services' => Service::with('product')
                ->where('client_id', $client->id)
                // A suspended service is usually unpaid; billing it is how it
                // gets paid. The renewal run bills its addons for the same reason.
                ->whereIn('status', ['active', 'suspended'])
                ->whereNotNull('next_due_date')
                ->where('amount', '>', 0)
                ->orderBy('next_due_date')
                ->get(),
            'addons' => ServiceAddon::with('addon', 'service')
                ->where('client_id', $client->id)
                ->billable()
                ->whereNotNull('next_due_date')
                ->where('amount', '>', 0)
                ->whereHas('service', fn ($q) => $q->whereNotIn('status', ['pending', 'terminated', 'cancelled', 'fraud']))
                ->orderBy('next_due_date')
                ->get(),
            'domains' => Domain::where('client_id', $client->id)
                ->whereIn('status', ['active', 'grace'])
                ->whereNotNull('next_due_date')
                ->where('recurring_amount', '>', 0)
                ->orderBy('next_due_date')
                ->get(),
        ];
    }

    /**
     * The open invoice each of these items is already on, by id.
     *
     * The renewal run never bills an item that is on an unsettled invoice,
     * and paying both would move its due date on twice for one period.
     *
     * A draft has no number yet and is named by its id, as the invoice screens
     * name it: an empty name read as "not on an invoice" to the form.
     *
     * @param  array<int, int>  $ids
     * @return array<int, string> rel_id => invoice number
     */
    public function openInvoices(Client $client, string $type, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return InvoiceItem::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.client_id', $client->id)
            ->whereNotIn('invoices.status', InvoiceStatus::settled())
            ->where('invoice_items.type', $type)
            ->whereIn('invoice_items.rel_id', $ids)
            ->get(['invoice_items.rel_id', 'invoices.id', 'invoices.invoice_num'])
            ->mapWithKeys(fn ($row) => [(int) $row->rel_id => (string) ($row->invoice_num ?: $row->id)])
            ->all();
    }

    /**
     * What the create-invoice screen offers for a client: each billable item
     * with the line, amount and taxed flag the invoice will carry, and the
     * open invoice that keeps it from being chosen. The line comes from the
     * renewal run's own code, so what staff see is what is billed.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function forPicker(Client $client): array
    {
        $picker = [];

        foreach ($this->billable($client) as $kind => $items) {
            $open = $this->openInvoices($client, self::KINDS[$kind], $items->pluck('id')->all());

            $picker[$kind] = $items->map(function ($item) use ($client, $kind, $open) {
                $lines = $this->lines($client, $kind, [$item]);

                return [
                    'id' => $item->id,
                    'description' => (string) ($lines[0]['description'] ?? ''),
                    'amount' => round(array_sum(array_map(fn ($l) => (float) $l['amount'], $lines)), 2),
                    'taxed' => (bool) ($lines[0]['taxed'] ?? true),
                    'open_invoice' => $open[$item->id] ?? null,
                ];
            })->values()->all();
        }

        return $picker;
    }

    /**
     * The chosen items as models, refusing any that is not this client's, is
     * not billable or is already on an open invoice.
     *
     * @param  array<string, array<int, int|string>>  $chosen  kind => ids
     * @return array{services: array<int, Service>, addons: array<int, ServiceAddon>, domains: array<int, Domain>}
     *
     * @throws ValidationException
     */
    public function resolve(Client $client, array $chosen): array
    {
        $billable = $this->billable($client);
        $resolved = [];
        $errors = [];

        foreach (self::KINDS as $kind => $type) {
            $ids = array_values(array_unique(array_map('intval', $chosen[$kind] ?? [])));
            $found = $billable[$kind]->whereIn('id', $ids)->keyBy('id');

            if (count($ids) !== $found->count()) {
                $errors[$kind][] = __('admin.invoices.selected_not_billable');
            }

            foreach ($this->openInvoices($client, $type, $found->keys()->all()) as $id => $num) {
                $errors[$kind][] = __('admin.invoices.selected_already_invoiced', [
                    'item' => $this->lines($client, $kind, [$found[$id]])[0]['description'] ?? '#'.$id,
                    'num' => $num,
                ]);
            }

            $resolved[$kind] = $found->values()->all();
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $resolved;
    }

    /**
     * One invoice for the chosen items, plus any lines staff typed, built by
     * the renewal run's own code.
     *
     * @param  array{services: array<int, Service>, addons: array<int, ServiceAddon>, domains: array<int, Domain>}  $chosen
     * @param  array<int, array<string, mixed>>  $extraItems
     * @param  array<string, mixed>  $options
     */
    public function invoice(Client $client, array $chosen, array $extraItems = [], array $options = []): ?Invoice
    {
        return $this->generation->generateForSelected(
            $client,
            $chosen['services'] ?? [],
            $chosen['addons'] ?? [],
            $chosen['domains'] ?? [],
            $extraItems,
            $options
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function lines(Client $client, string $kind, array $items): array
    {
        return match ($kind) {
            'services' => $this->generation->renewalLines($client, $items),
            'addons' => $this->generation->renewalLines($client, [], $items),
            'domains' => $this->generation->renewalLines($client, [], [], $items),
        };
    }
}
