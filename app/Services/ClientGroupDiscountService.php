<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\Client;
use App\Models\ClientGroup;
use App\Models\ClientGroupDiscount;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\Upgrade;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Which discount of their client group a customer gets on a line.
 *
 * A group has a general discount and can have one of its own on single
 * product groups (ClientGroup::discountFor). That one can grow by volume:
 * with the client's active products of the product group, or with the amount
 * invoiced to them in it over the last full month or the last twelve. The
 * invoice and the basket both ask here, so they give the same figure.
 */
class ClientGroupDiscountService
{
    /** The line types that stand for a service: its price, its setup fee, its usage. */
    private const SERVICE_LINES = ['Hosting', 'Service', 'hosting', 'service', 'Setup', 'Overage'];

    /**
     * The discount on a line of the given product group, in percent.
     *
     * @param  array<int, int>  $alsoServices  ids of services to count as the client's own even if not active yet: those on the invoice being written
     * @param  int  $alsoProducts  products to add to the count: those in the basket being quoted
     */
    public function percentFor(ClientGroup $group, Client $client, ?int $productGroupId, array $alsoServices = [], int $alsoProducts = 0, ?CarbonInterface $at = null): float
    {
        $own = $productGroupId === null
            ? null
            : $group->productGroupDiscounts->firstWhere('product_group_id', $productGroupId);

        if (! $own instanceof ClientGroupDiscount || ! $own->byVolume()) {
            return $group->discountFor($productGroupId);
        }

        $volume = $own->basis === ClientGroupDiscount::BASIS_COUNT
            ? $this->activeProducts($client, $productGroupId, $alsoServices) + $alsoProducts
            : $this->invoiced($client, $productGroupId, $own->basis, $at);

        return $own->percentAt((float) $volume);
    }

    /**
     * How many products of the product group the client holds: active
     * services with a price. A free service (a trial) does not count. The
     * services given are counted whatever their status: a service on the
     * invoice that sells it is not active yet, and it is the one that reaches
     * the threshold.
     *
     * @param  array<int, int>  $alsoServices
     */
    public function activeProducts(Client $client, int $productGroupId, array $alsoServices = []): int
    {
        return Service::where('client_id', $client->id)
            ->where('amount', '>', 0)
            ->whereIn('product_id', Product::where('group_id', $productGroupId)->select('id'))
            ->where(fn ($query) => $query->where('status', 'active')->orWhereIn('id', $alsoServices ?: [0]))
            ->count();
    }

    /**
     * The amount invoiced to the client in the product group over the last
     * full calendar month, or the last twelve: periods already closed, so the
     * figure - and the discount with it - holds for the whole current month.
     *
     * The lines of the product group as the invoices wrote them, before any
     * discount. Drafts, cancelled and refunded invoices, proformas and credit
     * notes are left out: a proforma counts once its invoice is issued.
     */
    public function invoiced(Client $client, int $productGroupId, string $basis, ?CarbonInterface $at = null): float
    {
        $end = ($at ?? now())->copy()->startOfMonth();
        $start = $end->copy()->subMonthsNoOverflow($basis === ClientGroupDiscount::BASIS_INVOICED_YEAR ? 12 : 1);

        $invoices = Invoice::where('client_id', $client->id)
            ->where('date', '>=', $start->toDateString())
            ->where('date', '<', $end->toDateString())
            ->where(fn ($query) => $query->whereNull('type')->orWhere('type', '!=', 'proforma'))
            ->whereNull('credited_invoice_id')
            ->whereNotIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Cancelled->value, InvoiceStatus::Refunded->value])
            ->pluck('id');

        if ($invoices->isEmpty()) {
            return 0.0;
        }

        $items = InvoiceItem::whereIn('invoice_id', $invoices)->get();
        $groups = $this->lineProductGroups($items)['groups'];

        return round((float) $items
            ->filter(fn (InvoiceItem $item) => ($groups[$item->id] ?? null) === $productGroupId)
            ->sum(fn (InvoiceItem $item) => (float) $item->amount * (int) $item->qty), 2);
    }

    /**
     * The product group each line was sold from and the service it stands
     * for, by line id: the product of its service for a service, setup fee or
     * usage line, of the addon's service for an addon, and the product an
     * upgrade moves to. A line that belongs to no product (a domain, a manual
     * line) is left out of both.
     *
     * @param  Collection<array-key, mixed>  $items
     * @return array{groups: array<int, int>, services: array<int, int>}
     */
    public function lineProductGroups(Collection $items): array
    {
        $serviceOf = [];
        $productOf = [];
        $sold = [];

        $ofType = fn (array $types) => $items->whereIn('type', $types)->filter(fn ($item) => (int) $item->rel_id > 0);

        foreach ($ofType(self::SERVICE_LINES) as $item) {
            $serviceOf[$item->id] = (int) $item->rel_id;
            $sold[$item->id] = (int) $item->rel_id;
        }

        $addonLines = $ofType(['Addon']);
        $addonServices = $addonLines->isEmpty() ? [] : ServiceAddon::whereIn('id', $addonLines->pluck('rel_id'))->pluck('service_id', 'id');
        foreach ($addonLines as $item) {
            if (isset($addonServices[$item->rel_id])) {
                $serviceOf[$item->id] = (int) $addonServices[$item->rel_id];
            }
        }

        $upgradeLines = $ofType(['Upgrade']);
        $upgrades = $upgradeLines->isEmpty() ? [] : Upgrade::whereIn('id', $upgradeLines->pluck('rel_id'))->get()->keyBy('id');
        foreach ($upgradeLines as $item) {
            $upgrade = $upgrades[$item->rel_id] ?? null;

            if ($upgrade?->type === 'product') {
                $productOf[$item->id] = (int) $upgrade->new_value;
            } elseif ($upgrade !== null) {
                $serviceOf[$item->id] = (int) $upgrade->rel_id;
            }
        }

        if ($serviceOf !== []) {
            $products = Service::whereIn('id', array_unique($serviceOf))->pluck('product_id', 'id');
            foreach ($serviceOf as $itemId => $serviceId) {
                if (! empty($products[$serviceId])) {
                    $productOf[$itemId] = (int) $products[$serviceId];
                }
            }
        }

        if ($productOf === []) {
            return ['groups' => [], 'services' => []];
        }

        $groupOf = Product::whereIn('id', array_unique($productOf))->pluck('group_id', 'id');
        $groups = array_filter(array_map(fn (int $productId) => (int) ($groupOf[$productId] ?? 0), $productOf));

        return ['groups' => $groups, 'services' => array_intersect_key($sold, $groups)];
    }
}
