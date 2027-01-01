<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Transaction;
use App\Support\BusinessClock;

class TransactionService
{
    public function __construct(private readonly ?BusinessClock $clock = null) {}

    private function clock(): BusinessClock
    {
        return $this->clock ?? app(BusinessClock::class);
    }

    public function recordPayment(Invoice $invoice, array $data): Transaction
    {
        return Transaction::create([
            'client_id' => $invoice->client_id,
            'currency_id' => $data['currency_id'] ?? null,
            'gateway' => $data['gateway'] ?? 'manual',
            'date' => $this->clock()->today(),
            'description' => $data['description'] ?? __('client.invoices.payment_line', ['num' => $invoice->invoice_num], $invoice->client?->recordLocale()),
            'amount_in' => $data['amount'] ?? $invoice->amountDue(),
            'fees' => $data['fees'] ?? 0,
            'amount_out' => 0,
            'rate' => 1,
            'transaction_id' => $data['transaction_id'] ?? null,
            'invoice_id' => $invoice->id,
        ]);
    }

    public function recordRefund(Invoice $invoice, float $amount, string $reason = ''): Transaction
    {
        return Transaction::create([
            'client_id' => $invoice->client_id,
            'gateway' => 'manual',
            'date' => $this->clock()->today(),
            'description' => __('client.invoices.refund_line', ['num' => $invoice->invoice_num], $invoice->client?->recordLocale()).($reason ? " - {$reason}" : ''),
            'amount_in' => 0,
            'amount_out' => $amount,
            'rate' => 1,
            'invoice_id' => $invoice->id,
        ]);
    }
}
