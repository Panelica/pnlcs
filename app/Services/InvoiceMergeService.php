<?php

namespace App\Services;

use App\Enums\ChargeAttemptState;
use App\Enums\InvoiceStatus;
use App\Models\ActivityLog;
use App\Models\BillableItem;
use App\Models\Invoice;
use App\Models\InvoiceChargeAttempt;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Models\PaymentNotification;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Several open invoices of one customer made into one (discussion #657).
 *
 * The lines of the selected invoices move to the oldest of them, which stays;
 * the others are cancelled and their trail says where their lines went. The
 * customer then pays once, and each line does what it would have done on its
 * own invoice: the renewal is advanced, the order accepted, the addon
 * fulfilled. Those listeners read the lines and the orders of the invoice
 * that was paid, which is why both are moved.
 *
 * Nothing is merged unless every selected invoice can be: an invoice that
 * carries money, a document of another kind or a charge of unknown fate is
 * named in the refusal and nothing changes.
 */
class InvoiceMergeService
{
    public function __construct(private readonly InvoiceService $invoices) {}

    /**
     * @param  list<int>  $invoiceIds
     * @return array{invoice: ?Invoice, merged: int, message: ?string}
     */
    public function merge(array $invoiceIds, ?string $staff = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $invoiceIds)));

        return DB::transaction(function () use ($ids, $staff): array {
            $selected = Invoice::whereIn('id', $ids)->orderBy('date')->orderBy('id')->lockForUpdate()->get();

            if ($refusal = $this->refusal($selected)) {
                return ['invoice' => null, 'merged' => 0, 'message' => $refusal];
            }

            /** @var Invoice $target */
            $target = $selected->first();
            $others = $selected->slice(1)->values();
            $otherIds = $others->pluck('id')->all();

            InvoiceItem::whereIn('invoice_id', $otherIds)->update(['invoice_id' => $target->id]);
            // The orders and billable items these invoices were raised for:
            // paying the kept invoice has to find them.
            Order::whereIn('invoice_id', $otherIds)->update(['invoice_id' => $target->id]);
            BillableItem::whereIn('invoice_id', $otherIds)->update(['invoice_id' => $target->id]);

            $due = $selected->pluck('due_date')->filter()->min();
            if ($due !== null) {
                $target->update(['due_date' => $due]);
            }
            $target->unsetRelation('items');
            $this->invoices->recalculateTotals($target);

            foreach ($others as $other) {
                $other->unsetRelation('items');
                $this->invoices->recalculateTotals($other);
                $this->invoices->cancelInvoice($other->fresh());
                ActivityLog::log('Merged into invoice '.$this->label($target), $staff, $other->client_id, $other->id);
            }

            ActivityLog::log(
                'Invoices merged into this one: '.$others->map(fn (Invoice $invoice): string => $this->label($invoice))->implode(', '),
                $staff,
                $target->client_id,
                $target->id,
            );

            return ['invoice' => $target->fresh(), 'merged' => $selected->count(), 'message' => null];
        });
    }

    /**
     * Why these invoices cannot be merged, or null when they can.
     *
     * @param  Collection<int, Invoice>  $selected
     */
    private function refusal(Collection $selected): ?string
    {
        if ($selected->count() < 2) {
            return __('admin.invoices.merge_need_two');
        }
        if ($selected->pluck('client_id')->unique()->count() > 1 || $selected->first()->client_id === null) {
            return __('admin.invoices.merge_one_client');
        }

        $open = [InvoiceStatus::Unpaid->value, InvoiceStatus::Overdue->value];
        foreach ($selected as $invoice) {
            if (! in_array(strtolower((string) $invoice->status), $open, true)) {
                return __('admin.invoices.merge_not_open', ['num' => $this->label($invoice)]);
            }
            // Money on an invoice belongs to that invoice: a payment, credit
            // spent on it, a refund. It is settled or cancelled on its own.
            if ((float) $invoice->credit > 0 || Transaction::where('invoice_id', $invoice->id)->exists()) {
                return __('admin.invoices.merge_has_payment', ['num' => $this->label($invoice)]);
            }
            if ($invoice->isCreditNote() || ($invoice->type ?? 'vat') === MassPaymentService::TYPE) {
                return __('admin.invoices.merge_wrong_kind', ['num' => $this->label($invoice)]);
            }
            if (PaymentNotification::where('invoice_id', $invoice->id)->pending()->exists()) {
                return __('admin.invoices.merge_payment_reported', ['num' => $this->label($invoice)]);
            }
            // A charge that is on its way, waits for the customer's bank or
            // was never answered was sent for this invoice and this amount.
            $charging = InvoiceChargeAttempt::where('invoice_id', $invoice->id)
                ->whereIn('state', [ChargeAttemptState::InFlight, ChargeAttemptState::ActionRequired, ChargeAttemptState::NeedsReview])
                ->exists();
            if ($charging) {
                return __('admin.invoices.merge_charge_open', ['num' => $this->label($invoice)]);
            }
            if (method_exists($invoice, 'ksefInvoice') && $invoice->ksefInvoice()->exists()) {
                return __('admin.invoices.merge_sent_ksef', ['num' => $this->label($invoice)]);
            }
        }

        // A customer who started paying several invoices at once has a
        // payment invoice that names them; it would pay a cancelled one.
        $inMassPayment = InvoiceItem::where('type', MassPaymentService::ITEM_TYPE)
            ->whereIn('rel_id', $selected->pluck('id'))
            ->whereHas('invoice', fn ($query) => $query->where('type', MassPaymentService::TYPE)->whereIn('status', $open))
            ->exists();
        if ($inMassPayment) {
            return __('admin.invoices.merge_in_mass_payment');
        }

        // One document, one set of terms: the kind, the currency and rate it
        // was issued at, and how it was taxed.
        $same = fn (callable $of): bool => $selected->map($of)->unique()->count() === 1;
        if (! $same(fn (Invoice $invoice): string => (string) ($invoice->type ?? 'vat'))) {
            return __('admin.invoices.merge_mixed_kind');
        }
        if (! $same(fn (Invoice $invoice): string => implode('|', [
            (string) $invoice->source_currency, (string) $invoice->billing_currency, (string) (float) $invoice->exchange_rate,
        ]))) {
            return __('admin.invoices.merge_mixed_currency');
        }
        if (! $same(fn (Invoice $invoice): string => implode('|', [
            (string) $invoice->tax_mode, (string) (float) $invoice->tax_rate, (string) (float) $invoice->tax_rate2, (int) (bool) $invoice->buyer_tax_exempt,
        ]))) {
            return __('admin.invoices.merge_mixed_tax');
        }

        // The invoice of a new order is accepted when it is paid, a renewal
        // invoice advances its lines, and an invoice is treated as one or
        // the other. Mixed, the renewals would be paid and never advanced.
        $withOrder = $selected->filter(fn (Invoice $invoice): bool => Order::where('invoice_id', $invoice->id)->exists())->count();
        if ($withOrder > 0 && $withOrder < $selected->count()) {
            return __('admin.invoices.merge_order_and_renewal');
        }

        return null;
    }

    private function label(Invoice $invoice): string
    {
        return '#'.($invoice->invoice_num ?: $invoice->id);
    }
}
