<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Events\InvoicePaid;
use App\Models\ActivityLog;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\Transaction;
use App\Services\Module\ModuleRegistry;
use App\Support\BusinessClock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Single entry point for recording payments against invoices.
 *
 * Every payment source (gateway webhooks, JS-SDK captures, admin manual
 * mark-paid, bank transfer approvals, credit applications) MUST go through
 * applyPayment() so that partial payments, overpayment-to-credit, AddFunds
 * crediting, affiliate commission and the InvoicePaid event behave
 * identically regardless of how the money arrived.
 */
class PaymentService
{
    public function __construct(private readonly BusinessClock $clock) {}

    /**
     * Invoice statuses that can still receive a regular payment.
     */
    private const PAYABLE_STATUSES = [
        'draft',
        'unpaid',
        'overdue',
        'payment_pending',
        'partially_paid',
        'collections',
    ];

    /**
     * Record a payment against an invoice.
     *
     * @param  string  $gateway  Gateway key (e.g. 'stripe', 'banktransfer', 'manual', 'credit')
     * @param  string|null  $transactionId  Gateway transaction reference (used for idempotency)
     * @param  float|null  $amount  Paid amount; null = remaining balance of the invoice
     * @param  array  $options  ['fees' => float, 'description' => string,
     *                          'require_payable' => bool, 'expected_balance' => float]
     * @return array{success: bool, status: string, balance: float, duplicate?: bool}
     */
    public function applyPayment(Invoice $invoice, string $gateway, ?string $transactionId, ?float $amount = null, array $options = []): array
    {
        $result = DB::transaction(function () use ($invoice, $gateway, $transactionId, $amount, $options) {
            /** @var Invoice $invoice */
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            // Idempotency — the same gateway transaction must never be double-recorded.
            if ($transactionId !== null && $transactionId !== '') {
                $exists = Transaction::where('gateway', $gateway)
                    ->where('transaction_id', $transactionId)
                    ->exists();
                if ($exists) {
                    Log::info('PaymentService: duplicate transaction ignored', [
                        'invoice_id' => $invoice->id, 'gateway' => $gateway, 'transaction_id' => $transactionId,
                    ]);

                    return ['success' => true, 'status' => $invoice->status, 'balance' => $this->balance($invoice), 'duplicate' => true, 'paid_event' => false];
                }
            }

            $status = strtolower((string) $invoice->status);
            $payable = in_array($status, self::PAYABLE_STATUSES, true);
            $requirePayable = (bool) ($options['require_payable'] ?? false);

            // A source that has already checked the invoice wants a hard stop,
            // not the generic "money on a closed invoice becomes credit" path.
            // This is the shared guard used by the bank addon and by manual
            // payment-notification approval: both can race each other.
            if ($requirePayable && ! $payable) {
                return [
                    'success' => false,
                    'status' => $invoice->status,
                    'balance' => $this->balance($invoice),
                    'not_payable' => true,
                    'paid_event' => false,
                ];
            }

            // An automated caller may pass the balance it matched. Check it
            // under the same row lock, so a concurrent payment or credit change
            // cannot make an "exact" match into an overpayment.
            if (array_key_exists('expected_balance', $options) && $options['expected_balance'] !== null) {
                $currentBalance = $this->balance($invoice);

                if (abs($currentBalance - (float) $options['expected_balance']) > 0.009) {
                    return [
                        'success' => false,
                        'status' => $invoice->status,
                        'balance' => $currentBalance,
                        'balance_changed' => true,
                        'paid_event' => false,
                    ];
                }
            }

            // Money arriving on a non-payable invoice (already paid, cancelled,
            // refunded) is never discarded — it becomes client credit. Callers
            // that cannot accept that use require_payable above.
            if (! $payable) {
                $amount = (float) ($amount ?? 0);
                if ($amount > 0) {
                    $this->recordTransaction($invoice, $gateway, $transactionId, $amount, $options);
                    $this->addClientCredit($invoice, $amount, "Payment received on {$status} invoice #{$invoice->invoice_num} — added as credit");
                }

                return ['success' => true, 'status' => $invoice->status, 'balance' => 0.0, 'paid_event' => false];
            }

            // A payment fee priced for another method is not owed by this
            // one (PaymentFeeService): taken off before the balance is read.
            $fees = app(PaymentFeeService::class);
            $fees->beforePayment($invoice, $gateway);
            $invoice = $invoice->fresh();

            $amount = (float) ($amount ?? $this->balance($invoice));

            if ($amount > 0) {
                $fees->afterPayment($invoice, $this->recordTransaction($invoice, $gateway, $transactionId, $amount, $options));
            }

            $balance = $this->balance($invoice);

            if ($amount <= 0 && $balance > 0.009) {
                // Nothing was paid and the invoice is not covered — no state change.
                return ['success' => false, 'status' => $invoice->status, 'balance' => $balance, 'paid_event' => false];
            }

            if ($balance > 0.009) {
                // Partial payment — keep collecting.
                $invoice->update(['status' => InvoiceStatus::PartiallyPaid->value]);
                Log::info("PaymentService: partial payment on invoice #{$invoice->id}", [
                    'gateway' => $gateway, 'amount' => $amount, 'remaining' => $balance,
                ]);

                return ['success' => true, 'status' => InvoiceStatus::PartiallyPaid->value, 'balance' => $balance, 'paid_event' => false, 'partial_amount' => $amount];
            }

            // Fully covered. Overpayment goes to client credit.
            $overpay = -$balance;
            if ($overpay > 0.009) {
                $this->addClientCredit($invoice, $overpay, "Overpayment on invoice #{$invoice->invoice_num} — added as credit");
            }

            // The invoice names the method that settled it: it was created with
            // the method chosen at checkout, and a customer who then paid by
            // card read "paid via bank transfer". A payment marked by hand
            // ('manual') says nothing about the method, so it keeps the one
            // the invoice has.
            $invoice->update([
                'status' => InvoiceStatus::Paid->value,
                'date_paid' => now(),
            ] + ($gateway !== 'manual' ? ['payment_method' => $gateway] : []));

            // AddFunds invoices: the paid amount becomes client credit.
            $this->creditAddFundsItems($invoice, $gateway);

            // Affiliate commission (never blocks the payment).
            try {
                app(AffiliateService::class)->processCommission($invoice);
            } catch (\Throwable $e) {
                Log::warning('PaymentService: affiliate commission failed for invoice #'.$invoice->id.': '.$e->getMessage());
            }

            return ['success' => true, 'status' => InvoiceStatus::Paid->value, 'balance' => 0.0, 'paid_event' => true];
        });

        // Fire outside the DB transaction so listeners see committed state.
        if ($result['paid_event'] ?? false) {
            event(new InvoicePaid($invoice->fresh(), $transactionId));
        }
        if (($result['status'] ?? null) === InvoiceStatus::PartiallyPaid->value && ($result['success'] ?? false)) {
            run_hook('InvoicePartiallyPaid', [
                'invoice' => $invoice->fresh(),
                'amount' => $result['partial_amount'] ?? null,
                'balance' => $result['balance'] ?? null,
            ]);
        }
        unset($result['paid_event'], $result['partial_amount']);

        return $result;
    }

    /**
     * The status an open invoice should carry, worked out from the money and
     * the calendar rather than remembered: overdue past its due date, part
     * paid when something has been received, unpaid otherwise. Used when an
     * invoice comes back from a parked state such as payment_pending.
     */
    public function openStatusFor(Invoice $invoice): string
    {
        if ($invoice->due_date && $invoice->due_date->toDateString() < $this->clock->today()) {
            return InvoiceStatus::Overdue->value;
        }

        if ($this->amountPaid($invoice) > 0.009 && $this->balance($invoice) > 0.009) {
            return InvoiceStatus::PartiallyPaid->value;
        }

        return InvoiceStatus::Unpaid->value;
    }

    /**
     * Remaining balance of an invoice: total minus net recorded payments.
     * (invoice.total is already net of applied account credit.)
     */
    public function balance(Invoice $invoice): float
    {
        $paid = (float) $this->invoicePayments($invoice)->sum(DB::raw('amount_in - amount_out'));

        // Account credit spent on the invoice is a payment: the total is the
        // gross value and credit is recorded separately (invoices.credit).
        return round((float) $invoice->total - $paid - (float) $invoice->credit, 2);
    }

    /**
     * Net amount actually paid on an invoice (payments minus refunds).
     */
    public function amountPaid(Invoice $invoice): float
    {
        return round((float) $this->invoicePayments($invoice)->sum(DB::raw('amount_in - amount_out')), 2);
    }

    /**
     * The money movements that settle this invoice.
     *
     * Scoped to the invoice's own customer: affiliate commission is recorded
     * against the invoice that earned it but belongs to somebody else, and
     * counting it made a settled invoice look overpaid.
     */
    private function invoicePayments(Invoice $invoice): Builder
    {
        return Transaction::query()
            ->where('invoice_id', $invoice->id)
            ->where('client_id', $invoice->client_id);
    }

    /**
     * Refund an invoice (fully or partially).
     *
     * Calls the original gateway's refund API when possible, records a refund
     * transaction (amount_out), and marks the invoice refunded when nothing is
     * left paid on it; otherwise a paid invoice stays paid and a part-paid one
     * stays partially paid. 'credit' and 'manual'/'banktransfer' gateways skip
     * the API call (offline refund) but still record the transaction so books
     * stay balanced.
     *
     * @param  float|null  $amount  null = refund the full paid amount
     * @param  array  $options  ['gateway_refund' => bool (default true), 'reason' => string, 'note' => string]
     * @return array{success: bool, message: string, amount?: float, status?: string}
     */
    public function refundInvoice(Invoice $invoice, ?float $amount = null, array $options = []): array
    {
        // One refund on an invoice at a time. The gateway's own "refunded"
        // webhook can arrive while this request is still writing its row, and
        // recordExternalRefund() takes the same lock so that it then finds the
        // refund id this call recorded instead of recording the money twice.
        try {
            return Cache::lock('refund-invoice-'.$invoice->id, 60)->block(15, fn () => $this->performRefund($invoice, $amount, $options));
        } catch (LockTimeoutException) {
            return ['success' => false, 'message' => __('admin.invoices.refund_gateway_failed')];
        }
    }

    /**
     * Record a refund or lost dispute that happened at the gateway.
     *
     * The money has already gone back, so nothing is sent to the gateway; the
     * books are brought in line through the same path an admin refund takes
     * (refund transaction, invoice status, affiliate reversal, credit note,
     * RefundIssued hook). Safe to call again for the same refund: it is
     * recognised by the gateway's refund id, which is also the id an admin
     * refund stores.
     *
     * @param  string  $gateway  Gateway key
     * @param  string  $paymentTransactionId  Transaction id the original payment was recorded under
     * @param  string  $refundId  The gateway's id for this refund or dispute
     * @param  float  $fraction  Share of the original payment that went back, 0..1. A
     *                           share rather than an amount so that a payment charged
     *                           in a billing currency is converted by what was recorded
     *                           for it, not by today's rate.
     * @param  array  $options  ['reason' => string]
     * @return array{success: bool, status: string, amount?: float}
     */
    public function recordExternalRefund(string $gateway, string $paymentTransactionId, string $refundId, float $fraction, array $options = []): array
    {
        if ($refundId === '' || $paymentTransactionId === '') {
            return ['success' => false, 'status' => 'missing_reference'];
        }

        $payment = Transaction::query()
            ->where('gateway', $gateway)
            ->where('transaction_id', $paymentTransactionId)
            ->where('amount_in', '>', 0)
            ->whereNotNull('invoice_id')
            ->latest('id')
            ->first();
        $invoice = $payment ? Invoice::find($payment->invoice_id) : null;

        if (! $payment || ! $invoice) {
            Log::warning('PaymentService: a gateway refund names a payment this shop has no record of', [
                'gateway' => $gateway, 'payment' => $paymentTransactionId, 'refund' => $refundId,
            ]);

            return ['success' => false, 'status' => 'unknown_payment'];
        }

        return Cache::lock('refund-invoice-'.$invoice->id, 60)->block(15, function () use ($gateway, $payment, $invoice, $refundId, $fraction, $options) {
            $known = Transaction::query()
                ->where('gateway', $gateway)
                ->where('transaction_id', $refundId)
                ->where('amount_out', '>', 0)
                ->exists();
            if ($known) {
                return ['success' => true, 'status' => 'duplicate'];
            }

            $share = round((float) $payment->amount_in * max(0.0, min(1.0, $fraction)), 2);

            // Staff may have booked this refund by hand after making it at the
            // gateway. That row has no gateway id; take the id onto it, so the
            // money is booked once and a later delivery is recognised by it.
            $byHand = Transaction::query()
                ->where('refund_id', $payment->id)
                ->where('gateway', $gateway)
                ->where(fn ($q) => $q->whereNull('transaction_id')->orWhere('transaction_id', ''))
                ->whereBetween('amount_out', [$share - 0.005, $share + 0.005])
                ->where('amount_out', '>', 0)
                ->oldest('id')
                ->first();
            if ($byHand) {
                $byHand->update(['transaction_id' => $refundId]);

                return ['success' => true, 'status' => 'duplicate'];
            }

            $returned = (float) Transaction::query()->where('refund_id', $payment->id)->sum('amount_out');
            $remaining = round((float) $payment->amount_in - $returned, 2);
            $amount = min($share, $remaining);

            if ($amount <= 0.009) {
                return ['success' => true, 'status' => 'nothing_to_record'];
            }

            $result = $this->performRefund($invoice, $amount, [
                'gateway_refund' => false,
                'cash_only' => true,
                'already_returned' => true,
                'payment_transaction' => $payment,
                'refund_ref' => $refundId,
                'reason' => $options['reason'] ?? 'Refunded at the gateway',
            ]);

            if (! ($result['success'] ?? false)) {
                Log::warning('PaymentService: a gateway refund could not be recorded', [
                    'invoice_id' => $invoice->id, 'refund' => $refundId, 'reason' => $result['message'] ?? null,
                ]);

                return ['success' => false, 'status' => 'not_recorded'];
            }

            ActivityLog::log(
                "Refund {$refundId} made at {$gateway} was recorded on invoice #{$invoice->id} ({$amount})",
                'system',
                $invoice->client_id,
            );

            return ['success' => true, 'status' => 'recorded', 'amount' => $amount];
        });
    }

    private function performRefund(Invoice $invoice, ?float $amount = null, array $options = []): array
    {
        // Credit spent on an invoice writes no transaction - no money moved,
        // the balance went down and the invoice's credit column went up - so
        // counting transactions alone answered "nothing has been paid" for an
        // invoice the customer had settled out of their own balance. Cancelling
        // has always known better and hands that balance back; refunding could
        // not, and cancelling refuses a paid invoice, so the money was stuck
        // with each door pointing at the other.
        // Cancelling already handed everything on the invoice back as account
        // balance; the payment rows stay as history, so counting them here
        // would pay the same money out a second time.
        if (strtolower((string) $invoice->status) === InvoiceStatus::Cancelled->value) {
            return ['success' => false, 'message' => __('admin.invoices.refund_already_credited')];
        }

        $appliedCredit = round((float) $invoice->credit, 2);
        // A payment fee stays with the shop unless its gateway is set to
        // refund it: it is not part of what can be given back.
        $kept = app(PaymentFeeService::class)->keptOnRefund($invoice);
        $refundable = round($this->amountPaid($invoice) + $appliedCredit, 2);
        // Money the gateway has already returned is booked as it happened: a
        // full refund made in its dashboard includes the fee, whatever the
        // shop would have kept.
        $paid = ! empty($options['already_returned']) ? $refundable : round($refundable - $kept, 2);

        if ($paid <= 0.009) {
            return ['success' => false, 'message' => __('admin.invoices.refund_nothing_paid')];
        }

        $amount = $amount === null ? $paid : round((float) $amount, 2);
        if ($amount <= 0) {
            return ['success' => false, 'message' => __('admin.invoices.refund_not_positive')];
        }
        if ($amount - $paid > 0.009) {
            return ['success' => false, 'message' => __('admin.invoices.refund_exceeds_paid', ['paid' => number_format($paid, 2)])];
        }

        // Balance first: it is the part that never left the building, and it
        // goes back the way it came rather than through a gateway.
        // A refund the gateway has already made went back to the card, so none of it is balance.
        $fromCredit = ! empty($options['cash_only']) ? 0.0 : min($amount, $appliedCredit);
        $cash = round($amount - $fromCredit, 2);

        // Find the settling payment transaction to refund against.
        $payment = $options['payment_transaction'] ?? $this->invoicePayments($invoice)
            ->where('amount_in', '>', 0)
            ->whereNotNull('transaction_id')
            ->orderByDesc('id')
            ->first();

        $gateway = $payment->gateway ?? $invoice->payment_method ?? 'manual';
        $refundRef = $options['refund_ref'] ?? null;
        $offlineGateways = ['manual', 'banktransfer', 'credit', 'system'];
        $useGateway = $cash > 0.009 && ($options['gateway_refund'] ?? true) && ! in_array($gateway, $offlineGateways, true);

        if ($useGateway) {
            $module = app(ModuleRegistry::class)->getGatewayModule($gateway);
            if (! $module) {
                return ['success' => false, 'message' => __('admin.invoices.refund_gateway_unavailable', ['gateway' => $gateway])];
            }
            if (! $payment || ! $payment->transaction_id) {
                return ['success' => false, 'message' => __('admin.invoices.refund_no_reference')];
            }

            $result = $module->refund($payment->transaction_id, $cash);
            if (! ($result['success'] ?? false)) {
                Log::error('PaymentService: gateway refund failed', ['invoice_id' => $invoice->id, 'gateway' => $gateway, 'message' => $result['message'] ?? '']);

                return ['success' => false, 'message' => empty($result['message'])
                    ? __('admin.invoices.refund_gateway_failed')
                    : __('admin.invoices.refund_gateway_failed_reason', ['reason' => $result['message']])];
            }
            $refundRef = $result['refund_id'] ?? null;
        }

        DB::transaction(function () use ($invoice, $gateway, $amount, $refundRef, $options, $payment, $fromCredit, $cash, $kept) {
            $client = $invoice->client;

            if ($fromCredit > 0.009 && $client) {
                $client->increment('credit', $fromCredit);

                Credit::create([
                    'client_id' => $client->id,
                    'admin_id' => null,
                    'date' => $this->clock->today(),
                    'description' => __('client.invoices.refund_balance_line', ['num' => $invoice->invoice_num], $client->recordLocale()),
                    'amount' => $fromCredit,
                ]);

                // The credit never reduced the total — it is the gross value —
                // so returning it only clears the part spent on this invoice.
                $invoice->update([
                    'credit' => max(0, round((float) $invoice->credit - $fromCredit, 2)),
                ]);
            }

            if ($cash > 0.009) {
                Transaction::create([
                    'client_id' => $invoice->client_id,
                    'invoice_id' => $invoice->id,
                    'gateway' => $gateway,
                    'date' => $this->clock->today(),
                    'description' => __('client.invoices.refund_line', ['num' => $invoice->invoice_num ?: $invoice->id], $client?->recordLocale())
                        .(! empty($options['reason']) ? ' — '.$options['reason'] : ''),
                    'amount_in' => 0,
                    'fees' => 0,
                    'amount_out' => $cash,
                    'rate' => 1,
                    'transaction_id' => $refundRef,
                    'refund_id' => $payment?->id,
                ]);
            }

            // Money paid into an Add Funds invoice became client credit when it
            // was settled. Handing the cash back has to take that balance with
            // it, or the customer keeps the funds twice. Only the cash: balance
            // returned above was never turned into funds twice over.
            $addFunds = (float) $invoice->items()->where('type', 'AddFunds')->sum('amount');

            if ($cash > 0.009 && $addFunds > 0.009 && $client) {
                $reclaim = min($cash, $addFunds, (float) $client->credit);

                if ($reclaim > 0.009) {
                    $client->decrement('credit', $reclaim);
                    Credit::create([
                        'client_id' => $client->id,
                        'admin_id' => null,
                        'date' => $this->clock->today(),
                        'description' => __('client.invoices.refund_funds_line', ['num' => $invoice->invoice_num], $client->recordLocale()),
                        'amount' => -$reclaim,
                    ]);
                }

                if ($cash - $reclaim > 0.009) {
                    // They had already spent some of it; the rest cannot be
                    // clawed back from a balance that is no longer there.
                    Log::warning('PaymentService: refunded more than the remaining credit', [
                        'invoice_id' => $invoice->id,
                        'refunded' => $cash,
                        'reclaimed' => $reclaim,
                    ]);
                }
            }

            // Commission was paid on money that is going back; take the same
            // share of it back. Never blocks the refund.
            try {
                app(AffiliateService::class)->reverseCommission($invoice, $amount);
            } catch (\Throwable $e) {
                Log::warning('PaymentService: affiliate reversal failed for invoice #'.$invoice->id.': '.$e->getMessage());
            }

            // Giving part of the money back does not make a settled invoice
            // owed again. As partially_paid it was open: marked overdue, sent
            // reminders and a late fee, charged to the card on file for the
            // amount just refunded, and paying it on a renewal invoice renewed
            // the service a second time. A paid invoice stays paid until all
            // of it has gone back; one that was still part paid stays part
            // paid.
            $fresh = $invoice->fresh();
            $stillPaid = round($this->amountPaid($fresh) + (float) $fresh->credit, 2);
            $invoice->update([
                'status' => match (true) {
                    $stillPaid - $kept <= 0.009 => InvoiceStatus::Refunded->value,
                    strtolower((string) $fresh->status) === InvoiceStatus::Paid->value => InvoiceStatus::Paid->value,
                    default => InvoiceStatus::PartiallyPaid->value,
                },
            ]);
        });

        // The fiscal side of the refund, where the operator asks for it: a
        // credit note against the invoice. It never undoes a refund already
        // made; a failure is logged.
        $creditNote = null;
        if (Setting::get('CreditNoteOnRefund', '0') === '1') {
            try {
                $creditNote = app(InvoiceService::class)->createCreditNote($invoice->fresh(), $amount, $options['reason'] ?? null);
            } catch (\Throwable $e) {
                Log::error('PaymentService: the credit note for a refund could not be issued', ['invoice_id' => $invoice->id, 'amount' => $amount, 'error' => $e->getMessage()]);
            }
        }

        run_hook('RefundIssued', [
            'invoice' => $invoice->fresh(),
            'amount' => $amount,
            'gateway' => $gateway,
            'refund_id' => $refundRef,
        ]);

        Log::info('PaymentService: refund issued', ['invoice_id' => $invoice->id, 'gateway' => $gateway, 'amount' => $amount, 'via_gateway' => $useGateway]);

        return [
            'success' => true,
            'message' => __('admin.invoices.refund_done', ['amount' => number_format($amount, 2)])
                .($creditNote ? ' '.__('admin.invoices.credit_note').' '.$creditNote->invoice_num.'.' : ''),
            'credit_note' => $creditNote,
            'amount' => $amount,
            'status' => $invoice->fresh()->status,
        ];
    }

    private function recordTransaction(Invoice $invoice, string $gateway, ?string $transactionId, float $amount, array $options): Transaction
    {
        return Transaction::create([
            'client_id' => $invoice->client_id,
            'invoice_id' => $invoice->id,
            'gateway' => $gateway,
            'date' => $this->clock->today(),
            'description' => $options['description'] ?? __('client.invoices.payment_line', ['num' => $invoice->invoice_num ?: $invoice->id], $invoice->client?->recordLocale()),
            'amount_in' => $amount,
            'fees' => (float) ($options['fees'] ?? 0),
            'amount_out' => 0,
            'rate' => 1,
            'transaction_id' => $transactionId,
        ]);
    }

    /**
     * Hand what has been paid on an invoice back to the customer's balance.
     *
     * Used when an invoice is cancelled with money already on it. Nothing is
     * going back through the gateway, so it has to stay spendable rather than
     * disappear with the invoice.
     */
    public function returnPaymentsToCredit(Invoice $invoice, string $description): float
    {
        $paid = $this->amountPaid($invoice);

        if ($paid <= 0.009) {
            return 0.0;
        }

        $this->addClientCredit($invoice, $paid, $description);

        return $paid;
    }

    private function addClientCredit(Invoice $invoice, float $amount, string $description): void
    {
        $client = $invoice->client;
        if (! $client) {
            return;
        }

        $client->increment('credit', $amount);
        Credit::create([
            'client_id' => $client->id,
            'admin_id' => null,
            'date' => $this->clock->today(),
            'description' => $description,
            'amount' => $amount,
        ]);
    }

    private function creditAddFundsItems(Invoice $invoice, string $gateway): void
    {
        // Credit-funded AddFunds would move credit in a circle; skip.
        if ($gateway === 'credit') {
            return;
        }

        $addFundsTotal = (float) $invoice->items()->where('type', 'AddFunds')->sum('amount');
        if ($addFundsTotal > 0) {
            $this->addClientCredit($invoice, $addFundsTotal, __('client.invoices.funds_added_line', ['num' => $invoice->invoice_num], $invoice->client?->recordLocale()));
        }

        // A payment invoice for several invoices: the money is credited, and
        // SettleMassPaymentListener then pays each one from it.
        $massTotal = (float) $invoice->items()->where('type', MassPaymentService::ITEM_TYPE)->sum('amount');
        if ($massTotal > 0) {
            $this->addClientCredit($invoice, $massTotal, __('client.invoices.mass_pay_credit_line', ['num' => $invoice->invoice_num], $invoice->client?->recordLocale()));
        }
    }
}
