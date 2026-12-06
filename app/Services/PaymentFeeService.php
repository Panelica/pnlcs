<?php

namespace App\Services;

use App\Models\GatewaySettings;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * The fee a gateway charges the customer for paying with it (#522).
 *
 * Each gateway may set a fixed fee, a percentage fee, or both, on its own
 * settings card; an empty fee is no fee, so an installation that sets none
 * reads exactly as before. The fee is a line of its own on the invoice
 * ("Payment fee: Card"), worked out on the amount being paid:
 *
 * - The line is added when the customer picks the gateway and replaced when
 *   they pick another before paying. Until paid it is the open fee line
 *   (rel_id 0); the payment that settles it stamps its transaction on it.
 * - Account credit carries no fee: spending credit takes the open line off,
 *   and the next gateway picked is priced on what is left.
 * - Money recorded with a different method than the one priced (a bank
 *   transfer booked by staff while the card fee was open) takes the open line
 *   off first, so nobody is asked for a fee they were never shown.
 * - On a refund the fee stays with the shop unless the gateway is set to
 *   refund it.
 *
 * The line takes the tax of the invoice it is on: the rate its own lines
 * carry, or the invoice's rate for a document without per-line rates.
 */
class PaymentFeeService
{
    public const ITEM_TYPE = 'PaymentFee';

    public const FIXED = 'payment_fee_fixed';

    public const PERCENT = 'payment_fee_percent';

    public const REFUND = 'payment_fee_refund';

    /** Statuses an invoice can still be priced in. */
    private const OPEN = ['unpaid', 'overdue', 'partially_paid', 'payment_pending'];

    public function __construct(private InvoiceService $invoices) {}

    /**
     * A gateway's fee terms, read once per request.
     *
     * @return array{fixed: float, percent: float, refund: bool}
     */
    public function terms(string $gateway): array
    {
        $all = $this->allTerms();

        return $all[strtolower($gateway)] ?? ['fixed' => 0.0, 'percent' => 0.0, 'refund' => false];
    }

    /** Whether any gateway charges a fee at all. */
    public function anyConfigured(): bool
    {
        foreach ($this->allTerms() as $terms) {
            if ($terms['fixed'] > 0 || $terms['percent'] > 0) {
                return true;
            }
        }

        return false;
    }

    /** The fee for paying an amount with a gateway. */
    public function feeFor(string $gateway, float $amount): float
    {
        if ($amount <= 0.009 || in_array($gateway, ['credit', 'manual'], true)) {
            return 0.0;
        }

        $terms = $this->terms($gateway);

        return max(0.0, round($terms['fixed'] + $amount * $terms['percent'] / 100, 2));
    }

    /**
     * The gross a fee line adds to the total (net plus its tax when prices are
     * shown without tax), for the amount the customer will see.
     */
    public function grossOf(Invoice $invoice, InvoiceItem $line): float
    {
        $tax = $invoice->lineTax($line);

        return round($tax['net'] + $tax['vat'], 2);
    }

    /** Whether this invoice can carry a payment fee. */
    public function applies(Invoice $invoice): bool
    {
        if (! in_array(strtolower((string) $invoice->status), self::OPEN, true)) {
            return false;
        }

        // A payment for several invoices settles invoices that carry their
        // own lines; a fee here would be charged on top of theirs.
        if ($invoice->type === MassPaymentService::TYPE) {
            return false;
        }

        return ! $invoice->items()->where('type', MassPaymentService::ITEM_TYPE)->exists();
    }

    public function openLine(Invoice $invoice): ?InvoiceItem
    {
        return $invoice->items()->where('type', self::ITEM_TYPE)->where('rel_id', 0)->first();
    }

    /**
     * What the invoice would come to with this gateway: the balance without
     * the open fee line, the fee on it, and the two together.
     *
     * @return array{base: float, fee: float, total: float}
     */
    public function quote(Invoice $invoice, string $gateway): array
    {
        $open = $this->openLine($invoice);
        $base = $this->balance($invoice) - ($open ? $this->grossOf($invoice, $open) : 0.0);
        $base = max(0.0, round($base, 2));

        $fee = $this->applies($invoice) ? $this->feeFor($gateway, $base) : 0.0;
        if ($fee <= 0) {
            return ['base' => $base, 'fee' => 0.0, 'total' => $base];
        }

        // The fee line is taxed as the invoice is; show what it will add.
        $probe = new InvoiceItem(['amount' => $fee, 'qty' => 1, 'taxed' => true] + $this->vatFor($invoice));
        $gross = $this->grossOf($invoice, $probe);

        return ['base' => $base, 'fee' => $gross, 'total' => round($base + $gross, 2)];
    }

    /**
     * Price the invoice for a gateway: take the open fee line off and, when the
     * gateway charges one, add its fee on what is left to pay. Also names the
     * gateway on the invoice, which is what the invoice page opens with.
     */
    public function price(Invoice $invoice, string $gateway): Invoice
    {
        $gateway = strtolower(trim($gateway));

        DB::transaction(function () use ($invoice, $gateway) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (! $this->applies($locked)) {
                return;
            }

            $this->removeOpenLine($locked);
            $locked = $locked->fresh();

            if ($gateway !== '' && $locked->payment_method !== $gateway) {
                $locked->update(['payment_method' => $gateway]);
            }

            $fee = $this->feeFor($gateway, max(0.0, $this->balance($locked)));
            if ($fee <= 0) {
                return;
            }

            $locale = $locked->client?->recordLocale();
            $this->invoices->addLineItem($locked, [
                'type' => self::ITEM_TYPE,
                'rel_id' => 0,
                'description' => __('client.invoices.payment_fee_line', ['gateway' => payment_method_label($gateway)], $locale),
                'amount' => $fee,
                'qty' => 1,
                'taxed' => true,
            ] + $this->vatFor($locked));
        });

        return $invoice->fresh();
    }

    /** Take the open fee line off, when there is one. */
    public function drop(Invoice $invoice): Invoice
    {
        DB::transaction(function () use ($invoice) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
            if ($locked) {
                $this->removeOpenLine($locked);
            }
        });

        return $invoice->fresh();
    }

    /**
     * Before a payment is recorded: a method other than the one priced takes
     * the open line off. 'manual' says nothing about the method (staff
     * marking the invoice paid), so it leaves the line as it is.
     *
     * Called by PaymentService::applyPayment() on the locked invoice.
     */
    public function beforePayment(Invoice $invoice, string $gateway): void
    {
        if ($gateway === 'manual') {
            return;
        }

        $open = $this->openLine($invoice);
        if ($open && strtolower((string) $invoice->payment_method) !== strtolower($gateway)) {
            $this->removeOpenLine($invoice);
        }
    }

    /** After a payment is recorded: the open line is now paid with it. */
    public function afterPayment(Invoice $invoice, Transaction $payment): void
    {
        $this->openLine($invoice)?->update(['rel_id' => $payment->id]);
    }

    /**
     * The part of what was paid that a refund keeps: fees paid with a gateway
     * that is not set to refund them.
     */
    public function keptOnRefund(Invoice $invoice): float
    {
        $kept = 0.0;

        $lines = $invoice->items()->where('type', self::ITEM_TYPE)->where('rel_id', '>', 0)->get();
        foreach ($lines as $line) {
            $gateway = (string) Transaction::whereKey($line->rel_id)->value('gateway');
            if ($gateway === '' || ! $this->terms($gateway)['refund']) {
                $kept += $this->grossOf($invoice, $line);
            }
        }

        return round($kept, 2);
    }

    // -------------------------------------------------------------------

    private function removeOpenLine(Invoice $invoice): void
    {
        $open = $this->openLine($invoice);
        if (! $open) {
            return;
        }

        $open->delete();
        $this->invoices->recalculateTotals($invoice->fresh());
    }

    private function balance(Invoice $invoice): float
    {
        return app(PaymentService::class)->balance($invoice->fresh());
    }

    /**
     * The tax the fee line takes: the rate the invoice's own lines carry (the
     * largest line when they differ), or nothing for an invoice whose lines
     * carry no rate, where the invoice's own rate applies to a taxed line.
     *
     * @return array<string, mixed>
     */
    private function vatFor(Invoice $invoice): array
    {
        $line = $invoice->items()
            ->where('type', '!=', self::ITEM_TYPE)
            ->whereNotNull('tax_rate')
            ->orderByRaw('amount * qty desc')
            ->first();

        if (! $line) {
            return [];
        }

        return array_filter([
            'tax_rule_id' => $line->tax_rule_id,
            'tax_rate' => $line->tax_rate,
            'tax_label' => $line->tax_label,
            'taxed' => (bool) $line->taxed,
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, array{fixed: float, percent: float, refund: bool}> */
    private function allTerms(): array
    {
        if (app()->bound('pnlcs.payment_fee_terms')) {
            return app('pnlcs.payment_fee_terms');
        }

        $terms = [];

        try {
            $rows = GatewaySettings::query()
                ->whereIn('setting', [self::FIXED, self::PERCENT, self::REFUND])
                ->get(['gateway', 'setting', 'value']);

            foreach ($rows as $row) {
                $gateway = strtolower((string) $row->gateway);
                $terms[$gateway] ??= ['fixed' => 0.0, 'percent' => 0.0, 'refund' => false];
                $value = trim((string) $row->value);

                match ($row->setting) {
                    self::FIXED => $terms[$gateway]['fixed'] = is_numeric($value) ? max(0.0, (float) $value) : 0.0,
                    self::PERCENT => $terms[$gateway]['percent'] = is_numeric($value) ? min(100.0, max(0.0, (float) $value)) : 0.0,
                    self::REFUND => $terms[$gateway]['refund'] = $value === '1',
                };
            }
        } catch (\Throwable) {
            $terms = [];
        }

        app()->instance('pnlcs.payment_fee_terms', $terms);

        return $terms;
    }
}
