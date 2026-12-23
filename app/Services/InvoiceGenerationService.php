<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\BillableItem;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\Service;
use App\Models\ServiceAddon;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InvoiceGenerationService
{
    public function __construct(
        protected InvoiceService $invoiceService
    ) {}

    /** Held while a due-invoice run is going, by whoever started it. */
    public const RUN_LOCK = 'pnlcs:generate-due-invoices';

    /**
     * generateDueInvoices(), unless another run is going: null then.
     *
     * The run checks for an open invoice before it makes one, but two runs at
     * once can both pass that check and bill the same renewal twice. With a
     * button in the admin next to the daily schedule and the API, two at once
     * is no longer far-fetched, so every entry point takes the same lock.
     *
     * @return array{generated: int, skipped: int, errors: int, invoice_ids: int[]}|null
     */
    public function generateDueInvoicesOnce(?int $clientId = null): ?array
    {
        $lock = Cache::lock(self::RUN_LOCK, 900);
        if (! $lock->get()) {
            return null;
        }

        try {
            return $this->generateDueInvoices($clientId);
        } finally {
            $lock->release();
        }
    }

    /**
     * Scan services where next_due_date is within the generation window,
     * group by client, and create one invoice per client for all due items.
     *
     * With a client id only that client's due items are looked at; everything
     * else about the run (the window, the guards, how invoices are split) is
     * the same, so staff running it for one customer get exactly what the
     * scheduler would have made for them.
     *
     * @return array{generated: int, skipped: int, errors: int, invoice_ids: int[]}
     */
    public function generateDueInvoices(?int $clientId = null): array
    {
        // How far ahead this run invoices: InvoiceDaysBeforeDue, or the
        // month to come on a consolidated billing day (see billingWindow).
        // $daysAhead is how far before its due date a renewal can have been
        // invoiced, which the paid-domain guard below looks back over.
        [$cutoff, $daysAhead] = $this->billingWindow();

        ['services' => $services, 'addons' => $addons, 'domains' => $domains, 'charges' => $charges] = $this->dueItems($cutoff, $daysAhead, $clientId);

        $grouped = $services->groupBy('client_id');
        $groupedAddons = $addons->groupBy('client_id');
        $groupedDomains = $domains->groupBy('client_id');
        $groupedCharges = $charges->groupBy('client_id');
        $summary = ['generated' => 0, 'skipped' => 0, 'errors' => 0, 'invoice_ids' => []];

        $clientIds = $grouped->keys()
            ->merge($groupedAddons->keys())
            ->merge($groupedDomains->keys())
            ->merge($groupedCharges->keys())
            ->unique();

        foreach ($clientIds as $clientId) {
            $clientServices = $grouped->get($clientId, collect());
            $clientAddons = $groupedAddons->get($clientId, collect());
            $clientDomains = $groupedDomains->get($clientId, collect());
            $clientCharges = $groupedCharges->get($clientId, collect());
            $client = $clientServices->first()?->client
                ?? $clientAddons->first()?->client
                ?? $clientDomains->first()?->client
                ?? $clientCharges->first()?->client;

            if (! $client) {
                $summary['skipped']++;

                continue;
            }

            $batches = $this->separateRenewals()
                ? $this->oneInvoicePerRenewal($clientServices, $clientAddons, $clientDomains, $clientCharges)
                : [[$clientServices->all(), $clientAddons->all(), $clientDomains->all(), $clientCharges->all()]];

            foreach ($this->splitByCard($batches) as [$batchServices, $batchAddons, $batchDomains, $batchCharges, $payMethodId]) {
                try {
                    $invoice = $this->generateForServices($client, $batchServices, $batchAddons, $batchDomains, $batchCharges, $payMethodId);

                    if ($invoice) {
                        $summary['generated']++;
                        $summary['invoice_ids'][] = $invoice->id;
                    } else {
                        $summary['skipped']++;
                    }
                } catch (\Throwable $e) {
                    Log::error('Invoice generation failed for client '.$clientId.': '.$e->getMessage());
                    $summary['errors']++;
                }
            }
        }

        return $summary;
    }

    /**
     * What a run would bill, up to $cutoff: services, addons, domains and
     * one-off charges, each not invoiced yet. The renewal notice asks the same
     * question for the next billing day, so the list a customer is sent is the
     * list they are invoiced for.
     *
     * With a client id only that client's items are looked at, for a run staff
     * started for one customer; everything else about the question is the same.
     *
     * @return array{services: Collection<int, Service>, addons: Collection<int, ServiceAddon>, domains: Collection<int, Domain>, charges: Collection<int, BillableItem>}
     */
    public function dueItems(Carbon $cutoff, int $daysAhead, ?int $clientId = null): array
    {
        // Only active services that are due for renewal and not already
        // invoiced. The dedup guard used to be missing entirely despite what
        // this comment claimed, so calling this twice billed the customer
        // twice.
        $services = Service::with('client', 'product')
            ->where('status', 'active')
            // The customer turned renewal off; billing them anyway is what got
            // the account suspended for an invoice they never wanted.
            ->where('auto_renew', true)
            // A cancellation says the same thing more plainly. One asked for
            // the end of the billing period leaves the service running until
            // its due date, and renewals are raised a fortnight before that -
            // so the invoice for the period they cancelled arrived anyway, and
            // not paying it walked the account through overdue marking, late
            // fees and the suspension chain before the cancellation job ended
            // the service. A request that has been dealt with is closed, and
            // billing resumes on its own if the service is put back to work.
            ->whereDoesntHave('cancellationRequest', fn ($c) => $c->whereNull('processed_at'))
            ->whereNotNull('next_due_date')
            ->where('next_due_date', '<=', $cutoff)
            ->where('amount', '>', 0)
            ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))
            ->whereHas('client')
            ->whereDoesntHave('client.invoices', fn ($q) => $q
                ->whereNotIn('status', InvoiceStatus::settled())
                ->whereHas('items', fn ($i) => $i->where('type', 'Hosting')->whereColumn('rel_id', 'services.id')))
            // A cancellation staff made with "do not raise these renewals
            // again". An ordinary cancellation is still settled() and still
            // billed again, because voiding a wrong invoice to get a corrected
            // one is what that does; this is the other meaning of the button,
            // asked for explicitly at cancel time and recorded on the invoice.
            //
            // It holds back the period that invoice covered and no more. Every
            // renewal line already records the due date it was raised for, so
            // the match is that date against the one the service stands at now
            // - not a window in days, which would be wider than a short
            // billing cycle and would swallow the period after it too. The
            // service keeps its due date, so when that date moves on - a
            // payment renews it, staff renew it early or set it by hand - the
            // line no longer matches and the next invoice is raised as usual.
            ->whereDoesntHave('client.invoices', fn ($q) => $q
                ->where('status', InvoiceStatus::Cancelled->value)
                ->where('rebill_renewals', false)
                ->whereHas('items', fn ($i) => $i->where('type', 'Hosting')
                    ->whereColumn('rel_id', 'services.id')
                    ->whereColumn('due_date', 'services.next_due_date')))
            ->get();

        // Addons renew on their own dates, so they are collected separately and
        // then billed on the same invoice as the client's due services.
        $addons = app(AddonService::class)->dueQuery($cutoff)
            ->when($clientId !== null, fn ($q) => $q->where('service_addons.client_id', $clientId))
            ->get();

        $domains = Domain::with('client')
            // Grace counts as billable: the registry still renews at the
            // ordinary price and the customer can still keep the domain.
            ->whereIn('status', ['active', 'grace'])
            // A domain has no auto-renew column: the customer's switch flips
            // payment_method to none, which is the signal to leave it alone.
            // A null is not a no: SQL would drop those rows from the comparison
            // and quietly stop billing them.
            ->where(fn ($q) => $q->whereNull('payment_method')->orWhere('payment_method', '!=', 'none'))
            ->whereNotNull('next_due_date')
            ->where('next_due_date', '<=', $cutoff)
            ->where('recurring_amount', '>', 0)
            ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))
            ->whereHas('client')
            ->whereDoesntHave('client.invoices', fn ($q) => $q
                ->whereNotIn('status', InvoiceStatus::settled())
                ->whereHas('items', fn ($i) => $i->where('type', 'Domain')->whereColumn('rel_id', 'domains.id')))
            // Cancelled with "do not raise these renewals again"; see the
            // service query above.
            ->whereDoesntHave('client.invoices', fn ($q) => $q
                ->where('status', InvoiceStatus::Cancelled->value)
                ->where('rebill_renewals', false)
                ->whereHas('items', fn ($i) => $i->where('type', 'Domain')
                    ->whereColumn('rel_id', 'domains.id')
                    ->whereColumn('due_date', 'domains.next_due_date')))
            // r122-rebill: this period is already paid for. A renewal the
            // registrar refused leaves the dates where they were - which is
            // honest, the domain really has not been renewed - so the domain
            // stays due and would be billed again tomorrow for the year the
            // customer has already paid for. Somebody has to renew it by hand;
            // charging twice is not the answer.
            ->whereDoesntHave('client.invoices', fn ($q) => $q
                ->where('status', InvoiceStatus::Paid->value)
                ->whereRaw('invoices.date >= DATE_SUB(domains.next_due_date, INTERVAL ? DAY)', [$daysAhead])
                ->whereHas('items', fn ($i) => $i->where('type', 'Domain')->whereColumn('rel_id', 'domains.id')))
            ->get();

        // One-off charges an operator has added to an account. They have their
        // own due date and, until now, no way of reaching an invoice at all.
        $charges = BillableItem::with('client')
            ->whereNull('invoice_id')
            ->where(fn ($q) => $q->whereNull('due_date')->orWhere('due_date', '<=', $cutoff))
            ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))
            ->whereHas('client')
            ->get();

        // Recurring ones are a feature nobody has built: billing them once and
        // marking them done would be wrong, so they are left alone and said
        // out loud rather than dropped in silence.
        [$recurring, $charges] = $charges->partition(fn ($c) => (bool) $c->recur);

        if ($recurring->isNotEmpty()) {
            Log::warning('InvoiceGenerationService: recurring billable items are not billed', [
                'count' => $recurring->count(),
                'ids' => $recurring->pluck('id')->all(),
            ]);
        }

        return ['services' => $services, 'addons' => $addons, 'domains' => $domains, 'charges' => $charges];
    }

    /**
     * Whether each renewal gets its own invoice (InvoiceRenewalsSeparately).
     *
     * Off, as before, everything a client has falling due in the same run goes
     * on one invoice. That suits most shops, but the customer can then only pay
     * all of it or none: someone with two servers who wants to keep one and let
     * the other lapse has no invoice for just the one (#302).
     */
    private function separateRenewals(): bool
    {
        return (bool) (int) \App\Models\Setting::get('InvoiceRenewalsSeparately', 0);
    }

    /**
     * One invoice per service (with its own addons and usage), one per domain,
     * one per addon whose service is not renewing in this run, and the one-off
     * charges together.
     *
     * @return array<int, array{0: array, 1: array, 2: array, 3: array}>
     */
    private function oneInvoicePerRenewal($services, $addons, $domains, $charges): array
    {
        $batches = [];
        $placed = [];

        foreach ($services as $service) {
            $own = $addons->filter(fn ($addon) => (int) $addon->service_id === (int) $service->id);
            $placed = [...$placed, ...$own->pluck('id')->all()];
            $batches[] = [[$service], $own->values()->all(), [], []];
        }

        foreach ($addons->reject(fn ($addon) => in_array($addon->id, $placed, true)) as $addon) {
            $batches[] = [[], [$addon], [], []];
        }

        foreach ($domains as $domain) {
            $batches[] = [[], [], [$domain], []];
        }

        if ($charges->isNotEmpty()) {
            $batches[] = [[], [], [], $charges->all()];
        }

        return $batches;
    }

    /**
     * One invoice per card. A service the client has pinned to a stored card
     * (services.pay_method_id) is not put on the same invoice as one paid by
     * another card, since an invoice is charged to one card; its addons go
     * with it. Domains and one-off charges go with the services on the
     * default card. A batch with no pinned service passes through unchanged.
     *
     * @param  array<int, array{0: array, 1: array, 2: array, 3: array}>  $batches
     * @return array<int, array{0: array, 1: array, 2: array, 3: array, 4: int|null}>
     */
    private function splitByCard(array $batches): array
    {
        $split = [];

        foreach ($batches as [$services, $addons, $domains, $charges]) {
            $groups = [0 => [[], [], $domains, $charges]];

            foreach ($services as $service) {
                $groups[(int) $service->pay_method_id] ??= [[], [], [], []];
                $groups[(int) $service->pay_method_id][0][] = $service;
            }

            foreach ($addons as $addon) {
                $card = (int) ($addon->service?->pay_method_id ?? 0);
                $groups[$card] ??= [[], [], [], []];
                $groups[$card][1][] = $addon;
            }

            foreach ($groups as $card => [$s, $a, $d, $c]) {
                if ($s !== [] || $a !== [] || $d !== [] || $c !== []) {
                    $split[] = [$s, $a, $d, $c, $card === 0 ? null : $card];
                }
            }
        }

        return $split;
    }

    /**
     * The last due date this run invoices, and how many days ahead that is.
     *
     * By default a renewal is invoiced InvoiceDaysBeforeDue days before it is
     * due (this read config('billing.invoice_days_before_due'), a key that
     * does not exist, so it was always 14). A customer with many services and
     * domains renewing on different days got as many small invoices.
     *
     * With ConsolidatedBillingDay set (1-28), the run on that day of the month
     * takes everything falling due before the next billing day, plus the
     * usual lead, so each customer gets one invoice for the month. Between
     * billing days only what would otherwise be invoiced late is raised: a
     * renewal due before the next billing day that was not there on the last
     * one (a service ordered since), at the usual lead and no earlier.
     *
     * With ConsolidatedBillingMonths as well (1-3), the run on the billing
     * day reaches whole calendar months instead: on 1 February with one
     * month, everything due up to 31 March.
     *
     * The second value is how far ahead of its due date a renewal can be
     * invoiced at all: the lead, or with a billing day up to a month more
     * (a month more for each month the billing day reaches).
     *
     * @return array{0: Carbon, 1: int}
     */
    public function billingWindow(?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $lead = max(0, (int) \App\Models\Setting::get('InvoiceDaysBeforeDue', 14));
        $day = (int) \App\Models\Setting::get('ConsolidatedBillingDay', 0);

        if ($day < 1 || $day > 28) {
            return [$today->copy()->addDays($lead)->endOfDay(), $lead];
        }

        $next = $today->copy()->day($day);
        if ($next->lte($today)) {
            $next->addMonthNoOverflow();
        }

        $months = self::billingMonthsAhead();

        if ($today->day === $day && $months > 0) {
            // Whole calendar months: on 1 February with one month ahead,
            // everything due up to 31 March. A lead in days cannot say that,
            // the months being of different lengths.
            return [$today->copy()->addMonthsNoOverflow($months)->endOfMonth(), $lead + 31 * ($months + 1)];
        }

        $cutoff = $today->day === $day
            ? $next->copy()->subDay()->addDays($lead)->endOfDay()
            : $today->copy()->addDays($lead)->min($next->copy()->subDay())->endOfDay();

        return [$cutoff, $lead + 31 * ($months + 1)];
    }

    /**
     * ConsolidatedBillingMonths: how many calendar months past the current
     * one the billing day reaches. 0 keeps the day count (the next billing
     * day plus InvoiceDaysBeforeDue). Up to 3, which is what the settings
     * form offers and the guide describes; the check on saving and this
     * limit used to allow 12, a value the form could neither show nor keep.
     */
    public static function billingMonthsAhead(): int
    {
        return max(0, min(3, (int) \App\Models\Setting::get('ConsolidatedBillingMonths', 0)));
    }

    /**
     * The next consolidated billing day after $today, or null when there is
     * no billing day.
     */
    public function nextBillingDay(?Carbon $today = null): ?Carbon
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $day = (int) \App\Models\Setting::get('ConsolidatedBillingDay', 0);

        if ($day < 1 || $day > 28) {
            return null;
        }

        $next = $today->copy()->day($day);

        return $next->lte($today) ? $next->addMonthNoOverflow() : $next;
    }

    /**
     * What the run on $billingDay will invoice, as things stand today: the
     * list the renewal notice sends. One-off charges are left out; they are
     * not renewals and an operator may still add some.
     *
     * @return array{services: Collection<int, Service>, addons: Collection<int, ServiceAddon>, domains: Collection<int, Domain>}
     */
    public function upcomingRenewals(Carbon $billingDay): array
    {
        [$cutoff, $daysAhead] = $this->billingWindow($billingDay);
        $items = $this->dueItems($cutoff, $daysAhead);

        return ['services' => $items['services'], 'addons' => $items['addons'], 'domains' => $items['domains']];
    }

    /**
     * Generate an invoice for a specific service.
     */
    public function generateForService(Service $service): ?Invoice
    {
        $service->loadMissing('client', 'product');

        if (! $service->client) {
            return null;
        }

        $addons = ServiceAddon::with('addon', 'service')
            ->where('service_id', $service->id)
            ->billable()
            ->whereNotNull('next_due_date')
            ->get()
            ->all();

        return $this->generateForServices($service->client, [$service], $addons, payMethodId: $service->pay_method_id);
    }

    /**
     * Generate a renewal invoice for one domain, the way the nightly run
     * does for a domain that is due.
     */
    public function generateForDomain(Domain $domain): ?Invoice
    {
        $domain->loadMissing('client');

        if (! $domain->client) {
            return null;
        }

        return $this->generateForServices($domain->client, [], [], [$domain]);
    }

    /**
     * One renewal invoice for several of a customer's domains, for a customer
     * renewing them together rather than one invoice each.
     *
     * @param  array<int, Domain>  $domains
     */
    public function generateForDomains(Client $client, array $domains): ?Invoice
    {
        return $this->generateForServices($client, [], [], $domains);
    }

    /**
     * One invoice for services, addons and domains that staff chose, with any
     * lines they typed beside them (#564). The chosen items are billed by the
     * same code as the nightly run, so paying the invoice renews them as a
     * renewal invoice would. Which items may be chosen is InvoiceSelectedItems'
     * business; this only builds the invoice.
     *
     * An addon is billed only when chosen: generateForService() takes all of a
     * service's addons with it, but here staff say exactly what goes on.
     *
     * @param  array<int, Service>  $services
     * @param  array<int, ServiceAddon>  $addons
     * @param  array<int, Domain>  $domains
     * @param  array<int, array<string, mixed>>  $extraItems
     * @param  array<string, mixed>  $options
     */
    public function generateForSelected(Client $client, array $services, array $addons, array $domains, array $extraItems = [], array $options = []): ?Invoice
    {
        // An invoice is charged to one card. When everything on it that is
        // pinned to a stored card is pinned to the same one, charge that one,
        // as generateForService() does for a single service; otherwise leave
        // it to the client's default.
        $cards = collect($services)->map(fn (Service $s) => $s->pay_method_id)
            ->merge(collect($addons)->map(fn (ServiceAddon $a) => $a->service?->pay_method_id))
            ->unique()
            ->values();
        $payMethodId = $cards->count() === 1 && $cards->first() !== null ? (int) $cards->first() : null;

        return $this->generateForServices($client, $services, $addons, $domains, [], $payMethodId, $extraItems, $options);
    }

    /**
     * Apply a promotion code to an invoice.
     * Validates the code, applies the discount, and increments usage counter.
     *
     * @return bool True if promotion was applied successfully.
     */
    /**
     * The products an invoice is for, so a promotion limited to some of them
     * can tell whether this is one.
     *
     * @return array<int, int>
     */
    /**
     * The part of the invoice a promotion may discount: every line for an
     * unrestricted code, only the lines whose product the code covers for a
     * restricted one.
     */
    private function coveredAmount(Invoice $invoice, Promotion $promo): float
    {
        if (! $this->isRestricted($promo)) {
            return $this->linesAmount($invoice);
        }

        return (float) $this->coveredItems($invoice, $promo)->sum('amount');
    }

    /**
     * What the invoice's lines add up to, before tax is added or taken out.
     * The invoice subtotal is the same figure only while tax is added on top:
     * with prices that include tax it is what is left once the tax is taken
     * out, and a percentage of it came to less than the cart quoted.
     */
    private function linesAmount(Invoice $invoice): float
    {
        return (float) $invoice->items->sum(fn ($item) => (float) $item->amount * (int) $item->qty);
    }

    private function isRestricted(Promotion $promo): bool
    {
        return $promo->coveredProductIds() !== [] || $promo->billingCycles() !== [] || $promo->productLimit() > 0;
    }

    /**
     * The lines a promotion may discount: every line for an unrestricted
     * code, only the lines whose product and billing period it covers for a
     * restricted one.
     *
     * @return Collection<array-key, mixed>
     */
    private function coveredItems(Invoice $invoice, Promotion $promo): Collection
    {
        if (! $this->isRestricted($promo)) {
            return $invoice->items;
        }

        $covered = $promo->coveredProductIds();

        $serviceItems = $invoice->items->whereIn('type', ['Hosting', 'Service', 'hosting', 'service']);

        $services = Service::whereIn('id', $serviceItems->pluck('rel_id')->filter())
            ->get(['id', 'product_id', 'billing_cycle'])->keyBy('id');

        // A code limited to some billing periods discounts only the lines on
        // one of them: a monthly service ordered with a yearly code pays in full.
        $eligible = $serviceItems
            ->filter(fn ($item) => ($service = $services[$item->rel_id] ?? null)
                && ($covered === [] || in_array((int) $service->product_id, $covered, true))
                && $promo->coversCycle($service->billing_cycle));

        // A code limited to so many products per order: the same choice the
        // cart made (Promotion::pickLimited), so the invoice bills what the
        // cart quoted.
        return collect($promo->pickLimited(
            $eligible->values()->all(),
            fn ($item) => (float) $item->amount * (int) $item->qty,
        ))->values();
    }

    /**
     * The setup fee lines a free-setup code waives: every one for an
     * unrestricted code, those of the services it covers for a restricted one
     * - the same services coveredItems() picks, so a code limited to one
     * product per order waives one setup fee.
     *
     * @return Collection<array-key, mixed>
     */
    private function setupLines(Invoice $invoice, Promotion $promo): Collection
    {
        $setup = $invoice->items->where('type', 'Setup');

        if (! $this->isRestricted($promo)) {
            return $setup->values();
        }

        return $setup->whereIn('rel_id', $this->coveredItems($invoice, $promo)->pluck('rel_id')->all())->values();
    }

    /**
     * The groups a promo code is split into, each with the taxed flag its
     * line gets: one group per VAT the covered lines carry. The group without
     * a VAT is split into taxed and untaxed lines, as the group discount
     * splits them: a line without a rate takes the invoice rate when taxed,
     * so one taxed line for the whole code took tax off untaxed work too.
     *
     * @param  Collection<array-key, mixed>  $covered
     * @return Collection<int, array{lines: Collection<array-key, mixed>, taxed: bool}>
     */
    private function promoGroups(Collection $covered, bool $hasTaxable): Collection
    {
        $none = '||';
        $groups = collect();

        foreach ($this->invoiceService->groupByVat($covered) as $key => $lines) {
            if ($key !== $none) {
                $groups->push(['lines' => $lines, 'taxed' => $hasTaxable]);

                continue;
            }

            foreach ([true, false] as $taxed) {
                $part = $lines->where('taxed', $taxed);

                if ($part->isNotEmpty()) {
                    $groups->push(['lines' => $part, 'taxed' => $taxed]);
                }
            }
        }

        return $groups;
    }

    /**
     * A fixed amount shared by weight to the cent: each share rounded down,
     * the cents still missing going one each to the largest remainders, the
     * earlier share first on a tie. No share is negative and they add up to
     * exactly the amount.
     *
     * @param  array<int, float>  $weights
     * @return array<int, float>
     */
    public function shareCents(float $amount, array $weights): array
    {
        $cents = (int) round($amount * 100);
        $total = array_sum($weights);
        $shares = [];
        $remainders = [];

        foreach ($weights as $i => $weight) {
            $exact = $cents * $weight / $total;
            $shares[$i] = (int) floor($exact + 1e-9);
            $remainders[$i] = round($exact - $shares[$i], 9);
        }

        // Stable sort: equal remainders keep the order of the groups.
        $order = array_keys($remainders);
        usort($order, fn ($a, $b) => [$remainders[$b], $a] <=> [$remainders[$a], $b]);

        foreach (array_slice($order, 0, $cents - array_sum($shares)) as $i) {
            $shares[$i]++;
        }

        return array_map(fn ($share) => $share / 100, $shares);
    }

    private function invoiceProductIds(Invoice $invoice): array
    {
        $serviceIds = $invoice->items
            ->whereIn('type', ['Hosting', 'Service', 'hosting', 'service'])
            ->pluck('rel_id')
            ->filter()
            ->all();

        if ($serviceIds === []) {
            return [];
        }

        return Service::whereIn('id', $serviceIds)
            ->pluck('product_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * The recurring promotion a renewal should carry, if any.
     *
     * The code lives on the order the service was sold under. It is only
     * carried forward while the promotion says it recurs and while it still
     * has cycles left - counted from the renewals that already carried it,
     * which applyPromotion records in the invoice notes.
     *
     * @param  array<int, Service>  $services
     */
    private function recurringPromoFor(array $services): ?string
    {
        foreach ($services as $service) {
            $service->loadMissing('order');

            $code = trim((string) ($service->order->promo_code ?? ''));

            if ($code === '') {
                continue;
            }

            $promo = Promotion::whereRaw('LOWER(code) = ?', [strtolower($code)])->first();

            if (! $promo || ! $promo->recurring) {
                continue;
            }

            $cycles = (int) ($promo->cycles ?? 0);

            if ($cycles > 0 && $this->timesPromoApplied($service, $code) >= $cycles) {
                continue;
            }

            return $promo->code;
        }

        return null;
    }

    /**
     * How many invoices for this service already carried the promotion.
     */
    private function timesPromoApplied(Service $service, string $code): int
    {
        return Invoice::whereHas('items', fn ($q) => $q
            ->where('type', 'Hosting')
            ->where('rel_id', $service->id))
            ->where('notes', 'like', '%Promo applied: '.$code.'%')
            ->count();
    }

    /**
     * @param  bool  $continuation  A renewal carrying a recurring code the
     *                              customer already claimed, rather than a
     *                              fresh claim of it.
     * @param  Order|null  $placingOrder  The order this invoice is being made
     *                                    for, so its own row does not count
     *                                    against the code's rules.
     */
    public function applyPromotion(Invoice $invoice, string $promoCode, bool $continuation = false, ?Order $placingOrder = null): bool
    {
        $promo = Promotion::where('code', $promoCode)->first();

        if (! $promo) {
            return false;
        }

        $invoice->loadMissing('items', 'client');

        $productIds = $this->invoiceProductIds($invoice);

        if ($continuation) {
            // The rules above are about claiming a code: the quota, the dates
            // it can be claimed between, one per customer, new customers only.
            // A renewal is not a claim - it is the promise already made being
            // kept - and how long that promise lasts is what `cycles` says,
            // counted per service by the caller. Asking the claiming questions
            // again meant a customer sold "20% off, recurring for three
            // cycles" lost it at the first renewal as soon as the code had a
            // quota, which is the very thing recurring promotions exist to
            // stop. What still applies is the products the code covers.
            $covered = $promo->coveredProductIds();

            if ($covered !== [] && array_intersect($covered, array_map('intval', $productIds)) === []) {
                return false;
            }
        } elseif (! $promo->isValidFor($invoice->client, $productIds, $placingOrder?->id)) {
            // The rules that go with the code - one per customer, new customers
            // only, existing customers only, particular products - were checked
            // in the cart and nowhere else. The order endpoint hands a code
            // straight to this method, so a once-per-customer code could be
            // spent again and again by the same customer.
            return false;
        }

        return DB::transaction(function () use ($invoice, $promo, $continuation) {
            // The lines, not the subtotal: with prices that include tax the
            // subtotal has the tax taken out, so 10% of a 120 basket came
            // off 100 and the invoice charged 110 for a basket quoted 108.
            $subtotal = $this->linesAmount($invoice);

            if ($subtotal <= 0) {
                return false;
            }

            // The base the discount is computed on. applies_to used to be a
            // door only: once any covered product was on the invoice, the
            // percentage was taken off the WHOLE subtotal - a "50% off
            // product A" code on a mixed invoice discounted everything else
            // in the cart too.
            // A free-setup code waives the setup fee lines of what it covers
            // and nothing else.
            $lines = $promo->givesFreeSetup() ? $this->setupLines($invoice, $promo) : null;

            $base = $lines !== null
                ? (float) $lines->sum(fn ($item) => (float) $item->amount * (int) $item->qty)
                : min($this->coveredAmount($invoice, $promo), $subtotal);

            if ($base <= 0) {
                return false;
            }

            // Calculate discount amount. The promotions form saves a fixed
            // discount as 'fixed_amount'; only 'fixed' was matched here, so
            // those codes were quoted in the cart and never reached the invoice.
            $discount = match ($promo->type) {
                'percentage' => round($base * ($promo->value / 100), 2),
                'fixed', 'fixed_amount' => min((float) $promo->value, $base),
                'free_setup' => round($base, 2),
                default => 0.0,
            };

            if ($discount <= 0) {
                return false;
            }

            // r121-discount: a line of its own, the way the group discount is
            // done. It used to go into the invoice's credit column, which is
            // where account balance the customer actually paid in lives - two
            // different things in one field. Cancelling an invoice hands the
            // balance back and could not tell them apart, so a cancelled order
            // handed the customer the discount as real money. It also read as
            // "Credit applied" on the invoice rather than as the code they used.
            //
            // Taxed where the work is taxed, so the taxable amount falls by the
            // discount: taxing the full price and taking the discount off the
            // total charges tax on money the customer never pays.
            $hasTaxable = (float) $invoice->items->where('taxed', true)->sum('amount') > 0;

            // One line per VAT rate of the lines the code covers, the way the
            // group discount is split: a single line without a rate took no
            // tax off an invoice whose lines carry two rates, and printed a
            // VAT row of its own next to a single one. Lines without a rate
            // are split into taxed and untaxed as the group discount splits
            // them: one taxed line for the whole code took the discount on
            // untaxed work off the taxable amount, down to below zero. A
            // percentage is worked out on each group; a fixed amount is shared
            // by each group's net.
            $groups = $this->promoGroups($lines ?? $this->coveredItems($invoice, $promo), $hasTaxable)
                ->map(fn ($group) => $group + ['net' => (float) $group['lines']->sum(fn ($item) => (float) $item->amount * (int) $item->qty)])
                ->filter(fn ($group) => $group['net'] > 0)
                ->values();
            $weight = (float) $groups->sum('net');

            if ($groups->count() === 1) {
                $amounts = [$discount];
            } elseif ($promo->type === 'percentage') {
                $amounts = $groups->map(fn ($group) => round($base * $group['net'] / $weight * ($promo->value / 100), 2))->all();
            } else {
                $amounts = $this->shareCents($discount, $groups->pluck('net')->all());
            }

            $given = round(array_sum($amounts), 2);

            if ($given <= 0) {
                return false;
            }

            // The sign-up counter, measured against max_uses, is claimed
            // before anything is written and in the same statement that checks
            // the cap: two checkouts that both passed the check above cannot
            // both spend the last use. A renewal spends no sign-up: it is the
            // same claim being honoured again, and counting it burned the
            // quota an operator set aside for new customers.
            if (! $continuation) {
                $claimed = Promotion::query()->whereKey($promo->id)
                    ->where(fn ($q) => $q->whereNull('max_uses')->orWhere('max_uses', '<=', 0)->orWhereColumn('uses', '<', 'max_uses'))
                    ->increment('uses');

                if ($claimed === 0) {
                    return false;
                }
            }

            foreach ($groups as $i => $group) {
                if ($amounts[$i] <= 0) {
                    continue;
                }

                $this->invoiceService->addLineItem($invoice, [
                    'type' => 'Discount',
                    'rel_id' => 0,
                    'description' => "Promo code {$promo->code}",
                    'amount' => -$amounts[$i],
                    'taxed' => $group['taxed'],
                ] + $this->invoiceService->vatOf($group['lines']));
            }

            $invoice->update([
                'notes' => trim(($invoice->notes ?? '')."\nPromo applied: {$promo->code} (-".money_fmt($given).')'),
            ]);

            return true;
        });
    }

    /**
     * Mark overdue invoices (unpaid and past due date).
     *
     * @return int Number of invoices marked as Overdue.
     */
    public function markOverdueInvoices(): int
    {
        // A token payment used to take an invoice out of the collections chain
        // for good: partially_paid past its due date was never marked, so the
        // reminders, the late fee and the suspension job never saw it.
        return Invoice::whereIn('status', [InvoiceStatus::Unpaid->value, InvoiceStatus::PartiallyPaid->value])
            ->whereNotNull('due_date')
            ->where('due_date', '<', now()->startOfDay())
            ->update(['status' => 'overdue']);
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * Build line items from a list of services and create a single invoice.
     *
     * $extraItems are lines typed by staff that go on the same invoice, and
     * $options override the renewal defaults (dates, gateway, notes) for an
     * invoice raised by hand; the nightly run passes neither.
     *
     * @param  Service[]  $services
     * @param  array<int, BillableItem>  $charges
     * @param  array<int, array<string, mixed>>  $extraItems
     * @param  array<string, mixed>  $options
     */
    private function generateForServices(Client $client, array $services, array $addons = [], array $domains = [], array $charges = [], ?int $payMethodId = null, array $extraItems = [], array $options = []): ?Invoice
    {
        if (empty($services) && empty($addons) && empty($domains) && empty($charges)) {
            return null;
        }

        $items = [...$this->renewalLines($client, $services, $addons, $domains, $charges), ...$extraItems];

        $raisedByHand = $options !== [];

        $options = [
            'due_date' => InvoiceService::defaultDueDate(null, $client),
            'notes' => __('client.invoices.renewal_note', [], $client->language),
            'pay_method_id' => $payMethodId,
            ...$options,
        ];

        // InvoiceGenerateAsDraft: the run prepares drafts to be checked and
        // issued by staff - numbered and mailed when issued. An invoice staff
        // raise by hand is already checked, so it is issued like any other
        // invoice made on the create screen.
        if (! $raisedByHand && \App\Models\Setting::get('InvoiceGenerateAsDraft', '0') === '1') {
            $options['status'] = InvoiceStatus::Draft->value;
        }

        $invoice = $this->invoiceService->createInvoice($client, $items, $options);

        // A promotion the operator marked as recurring keeps its promise. The
        // switch and the number of cycles have always been saved and never
        // read, so a customer sold "20% off, recurring for three cycles" got it
        // once and paid full price at every renewal after that.
        $recurringPromo = $this->recurringPromoFor($services);

        if ($recurringPromo !== null) {
            $this->applyPromotion($invoice->fresh(), $recurringPromo, continuation: true);
            $invoice = $invoice->fresh();
        }

        // Which invoice each one-off charge went on. Without this the same
        // charge would be added to every invoice the client is ever sent.
        if ($charges !== []) {
            BillableItem::whereIn('id', array_map(fn ($c) => $c->id, $charges))
                ->update(['invoice_id' => $invoice->id]);
        }

        return $invoice;
    }

    /**
     * The renewal lines for these items: a service with its overage, each
     * addon, each one-off charge and each domain, priced and described as the
     * nightly run bills them. Anything else that raises a renewal for an item
     * (staff choosing items on the create-invoice screen) builds its lines
     * here, so the same item is never priced two ways.
     *
     * @param  Service[]  $services
     * @param  ServiceAddon[]  $addons
     * @param  Domain[]  $domains
     * @param  array<int, BillableItem>  $charges
     * @return array<int, array<string, mixed>>
     */
    public function renewalLines(Client $client, array $services, array $addons = [], array $domains = [], array $charges = []): array
    {
        $items = [];

        foreach ($services as $service) {
            $service->loadMissing('product');
            $productName = $service->product->name ?? 'Hosting Service';
            $billingCycle = $service->billing_cycle ?? 'Monthly';
            $dueDate = $service->next_due_date instanceof Carbon
                ? $service->next_due_date
                : Carbon::parse($service->next_due_date);

            // The period the invoice pays for, so the customer can see exactly
            // what they are buying (2026/08/15 - 2026/09/15). A renewal is paid
            // in advance: it falls due on the day the paid-up period ends, and
            // paying it moves the due date on by one cycle
            // (RenewOnPaymentListener). So the period starts on the due date,
            // it does not end there - the months before it are the ones the
            // previous invoice paid for.
            $periodEnd = BillingCycleHelper::advance($dueDate, $billingCycle);

            $items[] = [
                'type' => 'Hosting',
                'rel_id' => $service->id,
                'description' => app(InvoiceLineDescription::class)->service(
                    $productName,
                    $service->domain,
                    $billingCycle,
                    $dueDate,
                    $periodEnd,
                    $client->language
                ),
                'amount' => (float) $service->amount,
                'taxed' => $service->product->tax ?? true,
                'due_date' => $dueDate->toDateString(),
            ];

            // Overage billing: disk
            $overageItems = $this->calculateOverageItems($service);
            foreach ($overageItems as $overageItem) {
                $items[] = $overageItem;
            }
        }

        $addonService = app(AddonService::class);

        foreach ($addons as $addon) {
            $items[] = $addonService->lineItem($addon);
        }

        foreach ($charges as $charge) {
            $items[] = [
                'type' => 'BillableItem',
                'rel_id' => $charge->id,
                'description' => $charge->description,
                'amount' => (float) $charge->amount,
                'taxed' => true,
            ];
        }

        foreach ($domains as $domain) {
            $items[] = [
                'type' => 'Domain',
                'rel_id' => $domain->id,
                'description' => app(InvoiceLineDescription::class)->domainRenewal($domain),
                'amount' => (float) $domain->recurring_amount,
                'taxed' => true,
                'due_date' => $domain->next_due_date?->toDateString(),
            ];
        }

        return $items;
    }

    /**
     * Calculate overage line items for a service based on disk/bandwidth usage.
     * Only applies if the product has overage_enabled = true.
     *
     * @return array Line items for overage charges
     */
    /**
     * The allowance to bill against, in megabytes.
     *
     * What the panel reported, and failing that what the product was sold
     * with. Only the cPanel module records both figures; Panelica records the
     * disk quota alone and Plesk neither, so without this an overage line
     * could never be raised on those panels however much was used.
     */
    private function limitFor(Service $service, string $kind): int
    {
        $recorded = (int) ($kind === 'disk' ? $service->disk_limit : $service->bw_limit);

        if ($recorded > 0) {
            return $recorded;
        }

        $config = is_string($service->product?->config_options)
            ? json_decode($service->product->config_options, true)
            : ($service->product?->config_options ?? []);

        if (! is_array($config)) {
            return 0;
        }

        return (int) ($config[$kind === 'disk' ? 'res_disk_mb' : 'res_bandwidth_mb'] ?? 0);
    }

    public function calculateOverageItems(Service $service): array
    {
        $product = $service->product;
        if (! $product || ! $product->overage_enabled) {
            return [];
        }

        $items = [];

        // Disk overage
        $diskUsage = (int) ($service->disk_usage ?? 0);
        $diskLimit = $this->limitFor($service, 'disk');
        $diskRate = (float) ($product->overage_disk_rate ?? 0);

        if ($diskLimit > 0 && $diskUsage > $diskLimit && $diskRate > 0) {
            $overageMb = $diskUsage - $diskLimit;
            $amount = round($overageMb * $diskRate, 2);

            if ($amount > 0) {
                $items[] = [
                    'type' => 'Overage',
                    'rel_id' => $service->id,
                    'description' => "Disk Overage: {$overageMb} MB over {$diskLimit} MB limit @ ".currency_symbol()."{$diskRate}/MB — {$service->domain}",
                    'amount' => $amount,
                    'taxed' => $product->tax ?? true,
                ];
            }
        }

        // Bandwidth overage
        $bwUsage = (int) ($service->bw_usage ?? 0);
        $bwLimit = $this->limitFor($service, 'bw');
        $bwRate = (float) ($product->overage_bw_rate ?? 0);

        if ($bwLimit > 0 && $bwUsage > $bwLimit && $bwRate > 0) {
            $overageMb = $bwUsage - $bwLimit;
            $amount = round($overageMb * $bwRate, 2);

            if ($amount > 0) {
                $items[] = [
                    'type' => 'Overage',
                    'rel_id' => $service->id,
                    'description' => "Bandwidth Overage: {$overageMb} MB over {$bwLimit} MB limit @ ".currency_symbol()."{$bwRate}/MB — {$service->domain}",
                    'amount' => $amount,
                    'taxed' => $product->tax ?? true,
                ];
            }
        }

        return $items;
    }
}
