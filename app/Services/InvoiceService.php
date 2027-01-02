<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Events\InvoiceCancelled;
use App\Events\InvoiceCreated;
use App\Events\InvoicePaid;
use App\Mail\CreditNoteMail;
use App\Models\BillableItem;
use App\Models\Client;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\Setting;
use App\Models\TaxRule;
use App\Models\Transaction;
use App\Models\Upgrade;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Gateways\BankTransfer\BankTransferModule;

class InvoiceService
{
    /**
     * The named database lock that serialises invoice numbering. The next
     * number is "the highest issued, plus one", read and written in two
     * steps; two invoices raised at the same moment could read the same
     * highest number and both issue it. The lock is held from the read to
     * the insert, across every process on the same database.
     */
    public const NUMBER_LOCK = 'pnlcs:invoice-number';

    /**
     * The numbering lock of this database.
     *
     * A named lock belongs to the MySQL server, not to a database, so two
     * installations on one server - or the per-process copies a parallel test
     * run makes - waited on each other's invoices. The database name keeps each
     * to its own numbering; a name past MySQL's 64 characters is hashed.
     */
    public static function numberLock(): string
    {
        $database = (string) DB::connection()->getDatabaseName();
        $name = self::NUMBER_LOCK.':'.$database;

        return strlen($name) <= 64 ? $name : self::NUMBER_LOCK.':'.sha1($database);
    }

    /**
     * The day an invoice issued on $issued falls due: InvoiceDueDays after it,
     * moved to the last day of that month when InvoiceDueEndOfMonth is on.
     *
     * "30 days end of month" is a common term between businesses: an invoice
     * of 1 February is due on 31 March (1 February + 30 days is 3 March, and
     * the month it lands in ends on the 31st). Without it a customer who pays
     * on those terms is overdue, reminded and suspended in between.
     *
     * A customer with terms of their own (payment_terms_days,
     * payment_terms_end_of_month on the client) has them used instead; each
     * left empty falls back to the general setting.
     */
    public static function defaultDueDate(?CarbonInterface $issued = null, ?Client $client = null): string
    {
        $days = $client->payment_terms_days ?? (int) Setting::get('InvoiceDueDays', 14);
        $endOfMonth = $client->payment_terms_end_of_month ?? (bool) (int) Setting::get('InvoiceDueEndOfMonth', 0);
        $due = Carbon::parse($issued ?? now())->startOfDay()->addDays(max(0, (int) $days));

        if ($endOfMonth) {
            $due = $due->endOfMonth()->startOfDay();
        }

        return $due->toDateString();
    }

    /** How long to wait for the numbering lock; tests shorten it. */
    public static int $numberLockSeconds = 15;

    /**
     * Run $callback holding the numbering lock, so two documents created at
     * the same moment cannot read the same "highest number" and be given the
     * same one. The lock is re-entrant within a connection.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withNumberLock(callable $callback): mixed
    {
        $got = DB::selectOne('SELECT GET_LOCK(?, ?) AS got', [self::numberLock(), self::$numberLockSeconds]);

        if ((int) ($got->got ?? 0) !== 1) {
            throw new \RuntimeException('Could not obtain the invoice numbering lock.');
        }

        try {
            return $callback();
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::numberLock()]);
        }
    }

    /**
     * Create a new invoice for a client with line items.
     * Calculates totals with tax automatically.
     */
    public function createInvoice(Client $client, array $items, array $options = []): Invoice
    {
        $got = DB::selectOne('SELECT GET_LOCK(?, ?) AS got', [self::numberLock(), self::$numberLockSeconds]);

        if ((int) ($got->got ?? 0) !== 1) {
            throw new \RuntimeException('Could not obtain the invoice numbering lock.');
        }

        try {
            $invoice = $this->createInvoiceLocked($client, $items, $options);
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::numberLock()]);
        }

        return $invoice;
    }

    private function createInvoiceLocked(Client $client, array $items, array $options): Invoice
    {
        $status = (string) ($options['status'] ?? InvoiceStatus::Unpaid->value);
        // A draft has not been issued yet: the seller is stamped when it is
        // published, so the document carries the company details of that day.
        $seller = $status === InvoiceStatus::Draft->value ? [] : $this->sellerSnapshot();

        $invoice = DB::transaction(function () use ($client, $items, $options, $status, $seller) {
            $invoice = Invoice::create([
                'client_id' => $client->id,
                // Freeze the buyer alongside the money (issue #7)
                ...Invoice::buyerSnapshotFrom($client),
                ...$seller,
                // A draft takes its number when it is issued (publishDraft):
                // numbered here, one thrown away would leave a hole in the series.
                'invoice_num' => $options['invoice_num'] ?? ($status === InvoiceStatus::Draft->value
                    ? null
                    : $this->generateInvoiceNumber($options['type'] ?? $this->defaultType())),
                'date' => $options['date'] ?? now()->toDateString(),
                'due_date' => $options['due_date'] ?? self::defaultDueDate(isset($options['date']) ? Carbon::parse($options['date']) : null, $client),
                'status' => $status,
                'type' => $options['type'] ?? $this->defaultType(),
                'source_invoice_id' => $options['source_invoice_id'] ?? null,
                // A generated invoice (renewal, add-on, upgrade) has no payment
                // gateway chosen at the till; without this the issued proforma
                // printed an empty "Payment method" line.
                'payment_method' => $options['payment_method'] ?? $client->billingPaymentMethod(),
                // The stored card this invoice is charged to, when the service
                // it renews names one (ServicePayMethod). Null: the default.
                'pay_method_id' => $options['pay_method_id'] ?? null,
                'notes' => $options['notes'] ?? null,
                'subtotal' => 0,
                'credit' => 0,
                'tax' => 0,
                'tax2' => 0,
                'total' => 0,
                'tax_rate' => 0,
                'tax_rate2' => 0,
                'tax_mode' => $options['tax_mode'] ?? Invoice::currentTaxMode(),
            ]);

            foreach ($items as $itemData) {
                $this->addLineItem($invoice, $itemData);
            }

            $this->applyGroupDiscount($invoice->fresh());

            return $this->recalculateTotals($invoice->fresh());
        });

        // A draft has not been issued to anybody: it is not mailed, the
        // customer's balance is not spent on it, and the hooks that act on a
        // new invoice wait. All three happen when it is published.
        if ($invoice->status === InvoiceStatus::Draft->value) {
            return $invoice->fresh();
        }

        event(new InvoiceCreated($invoice));

        $this->applyAvailableCredit($invoice);

        return $invoice->fresh();
    }

    /**
     * Issue a draft: it becomes unpaid, and what createInvoice() holds back for
     * a draft happens now - the created event (mail, hooks) and the customer's
     * balance applied.
     *
     * It takes its number now, in the order drafts are issued, and a draft
     * dated before today is dated today: numbers and dates have to run
     * together, and a draft checked for a few days before going out would
     * otherwise carry an earlier date than invoices numbered before it. Its
     * due date moves with it - recomputed when it was the customer's usual
     * terms (defaultDueDate), shifted by the same days when it was set
     * otherwise. A draft dated today or later keeps its date.
     */
    public function publishDraft(Invoice $invoice): Invoice
    {
        if ($invoice->status !== InvoiceStatus::Draft->value) {
            return $invoice;
        }

        $got = DB::selectOne('SELECT GET_LOCK(?, ?) AS got', [self::numberLock(), self::$numberLockSeconds]);
        if ((int) ($got->got ?? 0) !== 1) {
            throw new \RuntimeException('Could not obtain the invoice numbering lock.');
        }

        try {
            $invoice->refresh();
            if ($invoice->status !== InvoiceStatus::Draft->value) {
                return $invoice;
            }

            $updates = ['status' => InvoiceStatus::Unpaid->value];
            if (blank($invoice->invoice_num)) {
                $updates['invoice_num'] = $this->generateInvoiceNumber($invoice->type ?: $this->defaultType());
            }

            $today = now()->startOfDay();
            if ($invoice->date && $invoice->date->copy()->startOfDay()->lt($today)) {
                $updates['date'] = $today->toDateString();
                if ($invoice->due_date) {
                    $usual = self::defaultDueDate($invoice->date, $invoice->client);
                    $updates['due_date'] = $invoice->due_date->toDateString() === $usual
                        ? self::defaultDueDate($today, $invoice->client)
                        : $invoice->due_date->copy()->addDays((int) $invoice->date->copy()->startOfDay()->diffInDays($today))->toDateString();
                }
            }

            // The seller is frozen when the document is issued, not when the draft
            // was started: company details may have changed in between.
            if ($invoice->seller_snapshot_at === null) {
                $updates += $this->sellerSnapshot();
            }

            $invoice->update($updates);
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::numberLock()]);
        }

        event(new InvoiceCreated($invoice->fresh()));
        $this->applyAvailableCredit($invoice->fresh());

        return $invoice->fresh();
    }

    /**
     * Throws a draft away. Nothing was issued, numbered, mailed or paid, so
     * nothing has to be undone but the one-off charges it carried, which go
     * back to wait for the next invoice. What it billed falls due again: a
     * renewal comes back on the next run unless the service is changed too.
     */
    public function deleteDraft(Invoice $invoice): bool
    {
        if ($invoice->status !== InvoiceStatus::Draft->value || ! blank($invoice->invoice_num)) {
            return false;
        }

        DB::transaction(function () use ($invoice) {
            BillableItem::where('invoice_id', $invoice->id)->update(['invoice_id' => null]);
            $invoice->items()->delete();
            $invoice->delete();
        });

        return true;
    }

    /**
     * The seller block and bank accounts as they stand right now.
     *
     * @return array<string, mixed>
     */
    private function sellerSnapshot(): array
    {
        $company = app(InvoicePdfService::class)->companyDetails();
        $module = new BankTransferModule;

        return Invoice::sellerSnapshotFrom(
            $company,
            $module->isActive() ? $module->accounts() : []
        );
    }

    /**
     * Add a line item to an invoice and recalculate totals.
     */
    /**
     * Take the customer's group discount off the invoice.
     *
     * A line of its own rather than a quiet adjustment to the total: the
     * customer can see what they were given, and the taxable amount drops with
     * it so tax lands on what they actually pay.
     *
     * Topping up an account balance is never discounted — buying 100 of credit
     * for 85 would be a way to print money.
     */
    private function applyGroupDiscount(Invoice $invoice): void
    {
        $group = $invoice->client?->group;

        if ($group === null || ! $group->givesDiscount()) {
            return;
        }

        if ($invoice->items->contains(fn ($item) => $item->type === 'AddFunds')) {
            return;
        }

        if ($invoice->items->contains(fn ($item) => $item->type === 'Discount')) {
            return;
        }

        // A group can be given a discount of its own on some product groups:
        // each line takes the discount of the product group it was sold from.
        $productGroups = $this->productGroupsOf($invoice->items);
        $byPercent = $invoice->items->groupBy(
            fn ($item) => number_format($group->discountFor($productGroups[$item->id] ?? null), 2, '.', '')
        );

        foreach ($byPercent as $percent => $items) {
            $percent = (float) $percent;

            if ($percent <= 0) {
                continue;
            }

            // Taxable and untaxed lines are discounted separately so the taxable
            // amount falls by exactly the discount given on taxable work, and each
            // VAT rate gets its own line so its tax falls by the discount on it.
            foreach ([true, false] as $taxed) {
                foreach ($this->groupByVat($items->where('taxed', $taxed)) as $lines) {
                    $base = (float) $lines->sum(fn ($item) => (float) $item->amount * (int) $item->qty);

                    if ($base <= 0) {
                        continue;
                    }

                    $this->addLineItem($invoice, [
                        'type' => 'Discount',
                        'rel_id' => 0,
                        'description' => "{$group->name} discount ({$percent}%)",
                        'amount' => -round($base * ($percent / 100), 2),
                        'taxed' => $taxed,
                    ] + $this->vatOf($lines));
                }
            }
        }
    }

    /**
     * The product group each line was sold from, by line id: the product of
     * its service for a service, setup fee or overage line, of the addon's
     * service for an addon, and the product an upgrade moves to. A line that
     * belongs to no product (a domain, a manual line) is left out.
     *
     * @param  Collection<array-key, mixed>  $items
     * @return array<int, int>
     */
    private function productGroupsOf(Collection $items): array
    {
        $serviceOf = [];
        $productOf = [];

        $ofType = fn (array $types) => $items->whereIn('type', $types)->filter(fn ($item) => (int) $item->rel_id > 0);

        foreach ($ofType(['Hosting', 'Service', 'hosting', 'service', 'Setup', 'Overage']) as $item) {
            $serviceOf[$item->id] = (int) $item->rel_id;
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
            return [];
        }

        $groups = Product::whereIn('id', array_unique($productOf))->pluck('group_id', 'id');

        return array_filter(array_map(fn (int $productId) => (int) ($groups[$productId] ?? 0), $productOf));
    }

    /**
     * Lines grouped by the VAT they carry - rule, rate and label - so a
     * discount on them can be one line per group, in that group's VAT. Lines
     * with none of the three form one group.
     *
     * @param  Collection<array-key, mixed>  $items
     * @return Collection<array-key, Collection<int, mixed>>
     */
    public function groupByVat(Collection $items): Collection
    {
        return $items->groupBy(fn ($item) => $item->tax_rule_id.'|'.$item->tax_rate.'|'.$item->tax_label);
    }

    /**
     * The VAT a discount line on one of those groups carries.
     *
     * @param  Collection<array-key, mixed>  $lines
     * @return array{tax_rate: mixed, tax_label: ?string, tax_rule_id: ?int}
     */
    public function vatOf(Collection $lines): array
    {
        $first = $lines->first();

        return [
            'tax_rate' => $first->tax_rate,
            'tax_label' => $first->tax_label,
            'tax_rule_id' => $first->tax_rule_id,
        ];
    }

    public function addLineItem(Invoice $invoice, array $itemData): InvoiceItem
    {
        $rule = $this->taxRule($itemData['tax_rule_id'] ?? null);

        $taxRate = $rule !== null
            ? (float) $rule->tax_rate
            : (array_key_exists('tax_rate', $itemData) && $itemData['tax_rate'] !== null ? (float) $itemData['tax_rate'] : null);

        // The builder offers a rate whether or not the buyer is exempt. Settled
        // here, as the line is written: a document already issued keeps the tax
        // it printed. A zero rate is left as it is, with its rule and label
        // ("np.", "zw."), which the documents print.
        if ($invoice->buyer_tax_exempt && $taxRate > 0) {
            $taxRate = 0.0;
            $rule = null;
            unset($itemData['tax_label'], $itemData['taxed']);
        }

        $item = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'client_id' => $invoice->client_id,
            'type' => $itemData['type'] ?? 'Other',
            'rel_id' => $itemData['rel_id'] ?? 0,
            'description' => $itemData['description'] ?? '',
            'qty' => $itemData['qty'] ?? 1,
            'amount' => $itemData['amount'] ?? 0,
            'taxed' => $itemData['taxed'] ?? ($taxRate === null ? true : $taxRate > 0),
            'tax_rate' => $taxRate,
            'tax_label' => $rule?->name ?? ($itemData['tax_label'] ?? null),
            'tax_rule_id' => $rule?->id,
            'unit' => $itemData['unit'] ?? null,
            'due_date' => $itemData['due_date'] ?? null,
        ]);

        $this->recalculateTotals($invoice->fresh());

        return $item;
    }

    /**
     * Recalculate subtotal, tax, and total from all line items.
     */
    public function recalculateTotals(Invoice $invoice): Invoice
    {
        $invoice->loadMissing('items', 'client');

        // Each line carries a unit price (amount) and a quantity; the line's
        // money value is the product of the two. Callers that predate the qty
        // column pass amount only and get qty 1, so nothing changes for them.
        $subtotal = $invoice->items->sum(fn ($item) => (float) $item->amount * (int) $item->qty);

        // Per-item VAT: when a line carries its own rate (the admin invoice
        // builder), tax is the sum of each line's amount × its own percentage.
        // Legacy lines without a rate fall back to the invoice-level rate.
        $perItem = $invoice->items->contains(fn ($item) => $item->tax_rate !== null);

        if ($perItem) {
            // Each line's share unrounded, the sum rounded once (Invoice::lineTax).
            $taxAmount = round($invoice->items->sum(fn ($item) => $invoice->lineTax($item)['vat']), 2);

            $rates = $invoice->items->pluck('tax_rate')->filter(fn ($r) => $r !== null && (float) $r > 0)->unique()->values();
            $taxRate = $rates->count() === 1 ? (float) $rates->first() : 0.0;
        } else {
            $taxableAmount = $invoice->items
                ->where('taxed', true)
                ->sum(fn ($item) => (float) $item->amount * (int) $item->qty);

            $taxRate = (float) $invoice->tax_rate;

            // client?-> : a hard-deleted customer leaves the document behind
            // with a NULL client_id (2026_11_22_000001), and the totals are still
            // recalculated whenever one of its lines is touched.
            if ($taxRate === 0.0 && ! $invoice->client?->tax_exempt) {
                $taxRate = $this->calculateTax($taxableAmount, $invoice->client_id)['tax_rate'];
            }

            if ($invoice->tax_mode === Invoice::TAX_NONE || $invoice->buyer_tax_exempt) {
                $taxRate = 0.0;
            }

            $taxAmount = TaxRule::taxOn($taxableAmount, $taxRate, $invoice->tax_mode === Invoice::TAX_INCLUSIVE);
        }

        // With prices that include tax, the lines already carry it: the tax is
        // the part of them it accounts for, so the subtotal is what is left and
        // subtotal + tax is still the total every invoice view prints. Read
        // from the invoice, fixed when it was issued, not today's setting.
        if ($invoice->tax_mode === Invoice::TAX_INCLUSIVE) {
            $subtotal -= $taxAmount;
        }

        // The total is the invoice's gross value. Credit spent on it is a
        // payment, not a discount: it is recorded in invoices.credit and taken
        // off in PaymentService::balance(), so the document keeps its amount.
        $total = max(0, $subtotal + $taxAmount);

        $invoice->update([
            'subtotal' => $subtotal,
            'tax' => $taxAmount,
            'tax2' => 0,
            'tax_rate' => $taxRate,
            'tax_rate2' => 0,
            'total' => $total,
        ]);

        return $invoice->fresh();
    }

    /**
     * Mark invoice as paid.
     * Creates a transaction record and updates client paid date.
     */
    public function markPaid(Invoice $invoice, ?string $transactionId = null, string $gateway = 'manual'): Invoice
    {
        if (strtolower((string) $invoice->status) === InvoiceStatus::Paid->value) {
            return $invoice;
        }

        // Settle the remaining balance through the single payment entry point
        // (partial payments, overpay-to-credit, AddFunds, affiliate, InvoicePaid).
        app(PaymentService::class)->applyPayment($invoice, $gateway, $transactionId, null);

        return $invoice->fresh();
    }

    /**
     * Spend whatever the customer has already paid in.
     *
     * Credit arrives from the Add Funds page, from overpayments and from money
     * landing on an already-settled invoice. Nothing called applyCredit(), so
     * the balance sat there while the customer was invoiced in full.
     */
    private function applyAvailableCredit(Invoice $invoice): void
    {
        $client = $invoice->client;

        if (! $client || (float) $client->credit <= 0) {
            return;
        }

        // An Add Funds invoice must not be settled out of the balance it is
        // meant to top up, or the money goes round in a circle.
        if ($invoice->items()->where('type', 'AddFunds')->exists()) {
            return;
        }

        $this->applyCredit($invoice, (float) $client->credit);
    }

    /**
     * Apply client credit to an invoice.
     * Reduces the balance by the given amount (capped at invoice total).
     */
    public function applyCredit(Invoice $invoice, float $amount): Invoice
    {
        // Read the balance and the amount due inside the transaction, on
        // locked rows. Read before it, two requests at the same moment (a
        // double click, or the client area and the API together) both saw the
        // same balance and both applied it: the account went negative and the
        // invoice was credited twice. Now the second waits for the first and
        // sees what it left.
        $applied = DB::transaction(function () use ($invoice, $amount) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }

            $status = strtolower((string) $locked->status);
            if (in_array($status, [InvoiceStatus::Paid->value, InvoiceStatus::Cancelled->value, InvoiceStatus::Refunded->value], true)) {
                return null;
            }

            $client = Client::whereKey($locked->client_id)->lockForUpdate()->first();
            if (! $client) {
                return null;
            }

            // Credit carries no payment fee: the open fee line comes off
            // before the balance it is capped at is read, and what is left is
            // priced again below.
            if ($amount > 0 && (float) $client->credit > 0) {
                app(PaymentFeeService::class)->beforePayment($locked, 'credit');
                $locked = $locked->fresh();
            }

            // Cap at available credit and the invoice's remaining balance
            // (balance accounts for partial payments already recorded).
            $balance = app(PaymentService::class)->balance($locked);
            $amount = min($amount, (float) $client->credit, $balance);

            if ($amount <= 0) {
                return null;
            }

            // Credit is a payment, not a discount: it is recorded here and
            // subtracted in PaymentService::balance(), leaving the invoice's
            // gross total untouched.
            $locked->update([
                'credit' => (float) $locked->credit + $amount,
            ]);

            // Deduct from client credit balance
            $client->decrement('credit', $amount);

            return $locked->fresh();
        });

        if (! $applied) {
            return $invoice->fresh() ?? $invoice;
        }

        $invoice = $applied;

        // Fully covered? Settle through the payment chain (fires InvoicePaid).
        if (app(PaymentService::class)->balance($invoice) <= 0.009) {
            $this->markPaid($invoice, null, 'credit');
            $invoice = $invoice->fresh();
        } elseif ((string) $invoice->payment_method !== '') {
            // The rest is paid with the method the invoice names: its fee, if
            // any, on that part only.
            $invoice = app(PaymentFeeService::class)->price($invoice, (string) $invoice->payment_method);
        }

        return $invoice;
    }

    /** How many digits {num} is padded to when the format names no width. */
    public const NUM_DIGITS = 6;

    /** {num}, or {num:4} with the number of digits to pad it to (1 to 9). */
    public const NUM_PLACEHOLDER = '/\{num(?::([1-9]))?\}/';

    /**
     * Generate a unique sequential invoice number from the configurable
     * format setting. The format accepts {year}, {yy}, {month}, {day} and
     * {num} placeholders; {num} is the next number in the series derived
     * from the last invoice stored in the database. {num} is padded to six
     * digits; {num:4} pads it to four (any width from 1 to 9).
     */
    public function generateInvoiceNumber(?string $type = null): string
    {
        $type = $type ?: $this->defaultType();
        $format = $this->numberFormatFor($type);

        return $this->renderInvoiceNumber($format, $this->nextInvoiceSequence($format, $type));
    }

    /**
     * The default invoice type for new invoices: proforma when the proforma
     * scheme is enabled (and not limited to new purchases), otherwise VAT.
     */
    public function defaultType(): string
    {
        return Setting::get('ProformaEnabled', '0') === '1' && ! $this->proformaForOrdersOnly() ? 'proforma' : 'vat';
    }

    /**
     * The type of the document a new purchase raises - an order, a top-up:
     * a proforma whenever the scheme is on. A sale that is called off before
     * it is paid then leaves no VAT invoice behind to take back.
     */
    public function orderType(): string
    {
        return Setting::get('ProformaEnabled', '0') === '1' ? 'proforma' : 'vat';
    }

    /**
     * Whether the proforma scheme covers new purchases only
     * (ProformaOrdersOnly): renewals, plan changes and the invoices staff
     * write stay VAT invoices issued at once, the way customers used to
     * receiving an invoice before paying expect them.
     */
    public function proformaForOrdersOnly(): bool
    {
        return Setting::get('ProformaOrdersOnly', '0') === '1';
    }

    /**
     * The numbering format for a given invoice type.
     */
    public function numberFormatFor(?string $type = null): string
    {
        if ($type === 'proforma') {
            $format = (string) Setting::get('ProformaNumberFormat', 'PRO-{year}/{month}-{num}');

            return trim($format) !== '' ? $format : 'PRO-{year}/{month}-{num}';
        }

        $format = (string) Setting::get('InvoiceNumberFormat', 'INV-{num}');

        return trim($format) !== '' ? $format : 'INV-{num}';
    }

    /**
     * The next sequence number for previews (the highest number already
     * issued plus one).
     */
    public function nextInvoiceSequence(?string $format = null, ?string $type = null): int
    {
        $type = $type ?: $this->defaultType();
        $format ??= $this->numberFormatFor($type);

        $next = $this->sequenceAfterIssued($format, $type);
        $first = $this->firstNumberFor($type);

        // A series carried over from another system goes on from where that
        // system stopped: the first number the shop sets is where it starts
        // here. Only until the series has issued a number at or above it:
        // after that the issued numbers lead, so a new year under the yearly
        // reset starts at 1 again instead of at the first number.
        if ($first > $next && ! $this->seriesHasReached($format, $type, $first)) {
            return $first;
        }

        return $next;
    }

    /**
     * The setting that holds a series' first {num}, so a series moved from
     * another system continues instead of starting again at 1: the invoice
     * and the proforma series have one. Other series (the mass payment
     * documents) are no continuation of anything and have none.
     */
    public static function firstNumberSetting(string $type): ?string
    {
        return match ($type) {
            'vat' => 'InvoiceNumberFirst',
            'proforma' => 'ProformaNumberFirst',
            default => null,
        };
    }

    /** A series' first {num}; 0 when it has none, or it is empty. */
    public function firstNumberFor(string $type): int
    {
        $setting = self::firstNumberSetting($type);

        return $setting === null ? 0 : max(0, (int) Setting::get($setting, '0'));
    }

    /**
     * Whether the series has ever issued a {num} at or above $first, in any
     * year: from then on the first number has done its job. A format
     * without {num} numbers by the row id and has nothing to carry on.
     */
    private function seriesHasReached(string $format, string $type, int $first): bool
    {
        $pattern = $this->numberPattern($format);
        if ($pattern === null) {
            return true;
        }

        // Newest first: once the series is under way the latest one answers.
        foreach (Invoice::where('type', $type)->select(['id', 'invoice_num'])->lazyByIdDesc(500) as $invoice) {
            if (preg_match($pattern, (string) $invoice->invoice_num, $m) && (int) $m[1] >= $first) {
                return true;
            }
        }

        return false;
    }

    /**
     * A number format as a pattern matching what it issued in any year, with
     * {num} captured: the date placeholders stand for their digits. Null for
     * a format without {num}.
     */
    private function numberPattern(string $format): ?string
    {
        $parts = preg_split('/(\{(?:year|yy|month|day)\}|\{num(?::[1-9])?\})/', $format, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $regex = '';
        $captured = false;

        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $regex .= preg_quote($part, '/');

                continue;
            }

            if (str_starts_with($part, '{num')) {
                $regex .= $captured ? '[0-9]+' : '([0-9]+)';
                $captured = true;

                continue;
            }

            $regex .= $part === '{year}' ? '[0-9]{4}' : '[0-9]{2}';
        }

        return $captured ? '/^'.$regex.'$/' : null;
    }

    /** The highest {num} already issued in the series, plus one. */
    private function sequenceAfterIssued(string $format, string $type): int
    {
        // A width on the placeholder only changes how the number is written,
        // not where it sits or which series it continues.
        $format = preg_replace(self::NUM_PLACEHOLDER, '{num}', (string) $format);

        // Without {num} the number has nowhere to grow: fall back to the
        // row id, which still keeps them unique.
        $pos = strpos((string) $format, '{num}');
        if ($pos === false) {
            return 1 + (int) Invoice::where('type', $type)->max('id');
        }

        // The text in front of {num}, as it is written on an issued number:
        // a date placeholder there stands for digits, not for its own name.
        $prefix = $this->renderDatePlaceholders(substr((string) $format, 0, $pos));

        // {num} last, and nothing numeric in front of it: the series continues
        // across format changes, reading the highest trailing number already
        // issued wherever it hangs. Non-numeric rows (the add-funds numbers
        // place random characters there) simply contribute nothing because
        // they do not end in a run of digits. The series only grows, so
        // nothing is ever issued twice.
        //
        // With digits immediately in front of {num} - "SD-20261{num:3}", or
        // "{year}{num}" - the trailing run of digits is the literal part and
        // the sequence together, so reading it counted the format itself as
        // part of the series: 10 became 202610010 and the next number came
        // out as SD-20261202610011 (#680). Those count by the prefix, the way
        // a {num} in the middle always has.
        if (substr((string) $format, -5) === '{num}' && ! preg_match('/\d$/', $prefix)) {
            $query = Invoice::where('type', $type)
                ->where('invoice_num', 'regexp', '[0-9]$')
                ->selectRaw('MAX(CAST(REGEXP_REPLACE(invoice_num, "^.*[^0-9]", "") AS UNSIGNED)) as seq');

            // Reset each year: only the numbers issued this year count,
            // so January starts a fresh sequence again.
            if (Setting::get('InvoiceNumberYearlyReset', '0') === '1') {
                $query->whereYear('date', now()->year);
            }

            return 1 + (int) $query->value('seq');
        }

        // Counting by the prefix: the numbers that start with the same text,
        // read from where the sequence begins.
        if ($prefix === '') {
            return $this->nextLeadingSequence(substr((string) $format, $pos + strlen('{num}')), $type);
        }

        $like = addcslashes($prefix, '%_').'%';

        $query = Invoice::where('type', $type)
            ->where('invoice_num', 'like', $like)
            ->selectRaw('MAX(CAST(SUBSTRING(invoice_num, ?) AS UNSIGNED)) as seq', [strlen($prefix) + 1]);

        if (Setting::get('InvoiceNumberYearlyReset', '0') === '1') {
            $query->whereYear('date', now()->year);
        }

        return 1 + (int) $query->value('seq');
    }

    /**
     * The next number of a series written number first ("{num:1}/{year}":
     * 1/2026, 2/2026). There is no prefix to count by, so the numbers that
     * end in the text behind {num} are read for the digits in front of it;
     * a number with anything else there belongs to another series.
     */
    private function nextLeadingSequence(string $after, string $type): int
    {
        $suffix = $this->renderDatePlaceholders($after);
        $length = mb_strlen($suffix);

        $query = Invoice::where('type', $type)
            ->where('invoice_num', 'like', '%'.addcslashes($suffix, '%_\\'))
            ->whereRaw('LEFT(invoice_num, CHAR_LENGTH(invoice_num) - ?) REGEXP ?', [$length, '^[0-9]+$'])
            ->selectRaw('MAX(CAST(LEFT(invoice_num, CHAR_LENGTH(invoice_num) - ?) AS UNSIGNED)) as seq', [$length]);

        if (Setting::get('InvoiceNumberYearlyReset', '0') === '1') {
            $query->whereYear('date', now()->year);
        }

        return 1 + (int) $query->value('seq');
    }

    /** A number format's date placeholders, written out as they are on an issued number. */
    private function renderDatePlaceholders(string $format): string
    {
        $now = now();

        return str_replace(
            ['{year}', '{yy}', '{month}', '{day}'],
            [$now->format('Y'), $now->format('y'), $now->format('m'), $now->format('d')],
            $format,
        );
    }

    /**
     * Render a format with the given sequence number.
     */
    public function renderInvoiceNumber(string $format, int $sequence): string
    {
        $format = $this->renderDatePlaceholders($format);

        // The width only pads: a series that has outgrown it is written in
        // full, so a number is never cut short into one already issued.
        return preg_replace_callback(
            self::NUM_PLACEHOLDER,
            fn (array $m) => str_pad((string) $sequence, (int) ($m[1] ?? self::NUM_DIGITS), '0', STR_PAD_LEFT),
            $format
        );
    }

    /**
     * Cancel an invoice (only if not already paid).
     */
    /**
     * Hand back the account balance that was applied to this invoice.
     *
     * The invoice is restored to what it was billed for and carries no credit
     * afterwards, so the same balance cannot be returned twice.
     */
    private function returnAppliedCredit(Invoice $invoice): void
    {
        $applied = round((float) $invoice->credit, 2);
        $client = $invoice->client;

        if ($applied <= 0.009 || ! $client) {
            return;
        }

        DB::transaction(function () use ($invoice, $client, $applied) {
            $client->increment('credit', $applied);

            Credit::create([
                'client_id' => $client->id,
                'admin_id' => null,
                'date' => now()->toDateString(),
                'description' => "Invoice #{$invoice->invoice_num} cancelled — credit returned",
                'amount' => $applied,
            ]);

            // The credit never reduced the total, so there is nothing to add
            // back: clearing it is enough for the balance to reflect the cancel.
            $invoice->update(['credit' => 0]);
        });
    }

    /**
     * Issue the credit note for money given back on an invoice: the fiscal
     * document that justifies the refund. It is an invoice of the same series
     * with the original's lines in the negative - all of them for a full
     * refund, each in proportion for a partial one - settled as it is born,
     * and it names the invoice it takes back.
     *
     * A refund recorded on a proforma credits the VAT invoice issued from it.
     * Nothing is issued for a document that is not a numbered VAT invoice, or
     * beyond what the invoice was for.
     */
    public function createCreditNote(Invoice $refunded, float $amount, ?string $reason = null): ?Invoice
    {
        $original = $refunded->isProforma()
            ? Invoice::where('source_invoice_id', $refunded->id)->where('type', 'vat')->whereNull('credited_invoice_id')->first()
            : $refunded;

        if (! $original || $original->isProforma() || $original->isCreditNote() || ! filled($original->invoice_num)
            || strtolower((string) $original->status) === InvoiceStatus::Draft->value || (float) $original->total <= 0) {
            return null;
        }

        $already = abs((float) $original->creditNotes()->sum('total'));
        $amount = min(round($amount, 2), round((float) $original->total - $already, 2));
        if ($amount <= 0.009) {
            return null;
        }

        $full = $already < 0.005 && abs($amount - (float) $original->total) < 0.005;
        $factor = $full ? 1.0 : $amount / (float) $original->total;

        $got = DB::selectOne('SELECT GET_LOCK(?, ?) AS got', [self::numberLock(), self::$numberLockSeconds]);
        if ((int) ($got->got ?? 0) !== 1) {
            throw new \RuntimeException('Could not obtain the invoice numbering lock.');
        }

        try {
            $note = DB::transaction(function () use ($original, $full, $factor, $reason) {
                $original->loadMissing('items', 'client');
                $buyer = $original->only(array_keys(Invoice::buyerSnapshotFrom($original->client ?? new Client)));
                $locale = $original->language ?: app()->getLocale();
                $notes = __($full ? 'pdf.credit_note_for' : 'pdf.credit_note_partial_for', [
                    'num' => $original->invoice_num,
                    'date' => $original->date?->format(date_fmt()) ?? '',
                ], $locale).(filled($reason) ? ' — '.$reason : '');

                $note = Invoice::create([
                    'client_id' => $original->client_id,
                    ...$buyer,
                    'invoice_num' => $this->generateInvoiceNumber('vat'),
                    'date' => now()->toDateString(),
                    'due_date' => now()->toDateString(),
                    'date_paid' => now(),
                    'status' => InvoiceStatus::Paid->value,
                    'type' => 'vat',
                    'credited_invoice_id' => $original->id,
                    'subtotal' => -1 * (float) $original->subtotal,
                    'credit' => 0,
                    'tax' => -1 * (float) $original->tax,
                    'tax2' => 0,
                    'total' => -1 * (float) $original->total,
                    'tax_rate' => $original->tax_rate,
                    'tax_rate2' => 0,
                    'payment_method' => $original->payment_method,
                    'notes' => $notes,
                    'source_currency' => $original->source_currency,
                    'billing_currency' => $original->billing_currency ?? $original->source_currency,
                    'exchange_rate' => $original->exchange_rate,
                    'exchange_rate_source' => $original->exchange_rate_source,
                    'exchange_rate_kind' => $original->exchange_rate_kind,
                    'exchange_rate_date' => $original->exchange_rate_date,
                    'exchange_rate_ref' => $original->exchange_rate_ref,
                    'tax_mode' => $original->tax_mode,
                    'language' => $original->language,
                ]);

                foreach ($original->items as $item) {
                    InvoiceItem::create([
                        'invoice_id' => $note->id,
                        'client_id' => $original->client_id,
                        'type' => 'CreditNote',
                        'rel_id' => $item->rel_id,
                        'description' => $item->description,
                        'qty' => $item->qty,
                        'amount' => -1 * round((float) $item->amount * $factor, 2),
                        'taxed' => $item->taxed,
                        'tax_rate' => $item->tax_rate,
                        'tax_label' => $item->tax_label,
                        'tax_rule_id' => $item->tax_rule_id,
                        'unit' => $item->unit,
                    ]);
                }

                // A part of the invoice: the totals are those of the scaled lines.
                if (! $full) {
                    $note->load('items');
                    $subtotal = (float) $note->items->sum(fn ($item) => (float) $item->amount * max(1, (int) $item->qty));
                    $tax = round((float) $note->items->sum(fn ($item) => $note->lineTax($item)['vat']), 2);
                    if ($note->tax_mode === Invoice::TAX_INCLUSIVE) {
                        $subtotal -= $tax;
                    }
                    $note->update(['subtotal' => round($subtotal, 2), 'tax' => $tax, 'total' => round($subtotal + $tax, 2)]);
                }

                Log::info('Credit note #'.$note->id.' ('.$note->invoice_num.') issued for invoice #'.$original->id.' ('.$original->invoice_num.')');

                return $note->fresh();
            });

            // The customer gets it as a PDF. A failed email never undoes the
            // document: it stays on their invoices page.
            try {
                $email = $note->client?->billingEmail();
                if ($email) {
                    Mail::to($email)->queue(new CreditNoteMail($note));
                }
            } catch (\Throwable $e) {
                Log::error('The credit note could not be emailed', ['invoice_id' => $note->id, 'error' => $e->getMessage()]);
            }

            return $note;
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::numberLock()]);
        }
    }

    /**
     * Cancel an invoice, and record whether its renewals may be raised again.
     *
     * $stopRebill false, the default, is the behaviour as it has always been:
     * the generator treats the cancelled invoice as settled and raises the
     * renewal again, which is what staff voiding a wrong invoice are relying
     * on. True says the customer should never have been sent it - the renewal
     * is held back for the period this invoice covered, and no further. On an
     * invoice without a renewal there is nothing to hold back, and nothing is
     * recorded.
     */
    public function cancelInvoice(Invoice $invoice, bool $stopRebill = false): Invoice
    {
        $status = strtolower((string) $invoice->status);

        // A paid invoice is refunded, not cancelled.
        if ($status === InvoiceStatus::Paid->value) {
            return $invoice;
        }

        // An already cancelled one must not hand its money over a second time -
        // but staff who come back and say the renewal is not to be raised again
        // are answering a question the first cancellation never asked them, and
        // dropping that on the floor told them it had been recorded when it had
        // not. Record it, hand nothing back, and raise no second event.
        if ($status === InvoiceStatus::Cancelled->value) {
            if ($stopRebill && $invoice->rebill_renewals !== false && $invoice->billsRenewals()) {
                $invoice->rebill_renewals = false;
                $invoice->save();
            }

            return $invoice->fresh();
        }

        app(PaymentService::class)->returnPaymentsToCredit(
            $invoice,
            "Invoice #{$invoice->invoice_num} cancelled — payment returned as credit"
        );

        // r120-credit: balance spent on this invoice comes back too. Applying
        // credit writes no transaction - no money moved - so returning the
        // payments left it behind: the customer's balance was taken, the
        // invoice it was taken for was voided, and nothing gave it back.
        $this->returnAppliedCredit($invoice);

        // Set rather than mass-assigned: rebill_renewals is deliberately absent
        // from the model's $fillable, because it means nothing except on a
        // cancelled invoice. This method is the only thing that writes it.
        $invoice->rebill_renewals = ! ($stopRebill && $invoice->billsRenewals());
        $invoice->status = InvoiceStatus::Cancelled->value;
        $invoice->save();
        // Admin, bulk action and API all cancel through here.
        event(new InvoiceCancelled($invoice->fresh()));

        return $invoice->fresh();
    }

    /**
     * Calculate applicable tax for an amount based on client location and tax rules.
     * Returns ['tax' => float, 'tax_rate' => float].
     */
    public function calculateTax(float $amount, ?int $clientId = null): array
    {
        if ($clientId === null) {
            return ['tax' => 0.0, 'tax_rate' => 0.0];
        }

        $client = Client::find($clientId);

        if (! $client || $client->tax_exempt || ! TaxRule::enabled()) {
            return ['tax' => 0.0, 'tax_rate' => 0.0];
        }

        $rate = $this->rateFor($client);

        return [
            'tax' => TaxRule::taxOn($amount, $rate),
            'tax_rate' => $rate,
        ];
    }

    /**
     * The rate that applies to a customer, falling back to the default rule.
     */
    private function rateFor(Client $client): float
    {
        $rule = $this->taxRuleFor($client);

        return $rule ? (float) $rule->tax_rate : 0.0;
    }

    /**
     * The tax rule a submitted id points at, or null when absent or unknown.
     *
     * Separate from taxRuleFor(): that one picks the rule for a customer's
     * country; this one resolves an explicit rule id the operator chose.
     */
    public function taxRule(?int $ruleId): ?TaxRule
    {
        return $ruleId !== null ? TaxRule::find($ruleId) : null;
    }

    /**
     * The tax rule that applies to a customer, or null.
     *
     * Rates are grouped by country and state: an exact country+state match
     * wins, then the country's default (empty state), then the global default
     * (empty country). Kept separate from rateFor so callers can also read the
     * rule's label (name) while building an invoice.
     */
    public function taxRuleFor(Client $client): ?TaxRule
    {
        $country = (string) $client->country;
        $state = (string) $client->state;

        $rule = TaxRule::where('country', $country)
            ->where('state', $state)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if ($rule) {
            return $rule;
        }

        $rule = TaxRule::where('country', $country)
            ->where('state', '')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if ($rule) {
            return $rule;
        }

        return TaxRule::where('country', '')
            ->where('state', '')
            ->where('is_default', true)
            ->first();
    }

    /**
     * Every rate configured for a customer's country/state group.
     *
     * Mirrors taxRuleFor() but returns the whole group so the invoice builder
     * can offer the operator a choice of the rates the customer is eligible
     * for, with the default first.
     *
     * @return Collection<int, TaxRule>
     */
    public function taxRatesFor(Client $client): Collection
    {
        $country = (string) $client->country;
        $state = (string) $client->state;

        $rates = TaxRule::where('country', $country)
            ->where('state', $state)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        if ($rates->isNotEmpty()) {
            return $rates;
        }

        $rates = TaxRule::where('country', $country)
            ->where('state', '')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        if ($rates->isNotEmpty()) {
            return $rates;
        }

        return TaxRule::where('country', '')
            ->where('state', '')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();
    }
}
