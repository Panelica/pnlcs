<?php

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Services\InvoiceService;
use App\Services\MassPaymentService;
use App\Services\PaymentFeeService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Reports\IncomeByProductReport;
use Modules\Reports\SalesTaxLiabilityReport;

/*
 * A credit note takes a sale back once.
 *
 * A full refund takes the invoice off 'paid', and its credit note is a paid
 * invoice with negative amounts. The reports that read 'paid' dropped the
 * invoice and still counted the note, so the refund was taken off twice.
 */

beforeEach(function () {
    Setting::set('CreditNoteOnRefund', '1');
    Setting::set('InvoiceNumberFormat', 'CNR-{num:1}');
    Carbon::setTestNow('2032-01-15 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A service of a product with that name. */
function cnrService(string $product): Service
{
    return Service::factory()->create([
        'client_id' => Client::factory()->create(['tax_exempt' => false, 'credit' => 0])->id,
        'product_id' => Product::factory()->create(['name' => $product])->id,
    ]);
}

/** An issued VAT invoice with those lines, nothing paid on it yet. */
function cnrInvoice(array $lines, ?string $taxMode = null): Invoice
{
    return app(InvoiceService::class)->createInvoice(
        Client::factory()->create(['tax_exempt' => false, 'credit' => 0]),
        $lines,
        ['type' => 'vat', 'tax_mode' => $taxMode],
    );
}

function cnrPay(Invoice $invoice, ?float $amount = null): Invoice
{
    app(PaymentService::class)->applyPayment($invoice, 'banktransfer', 'cnr-'.$invoice->id, $amount ?? (float) $invoice->total);

    return $invoice->fresh();
}

/** A paid sale of that product, with 20% tax on top. */
function cnrSale(string $product, float $net): Invoice
{
    return cnrPay(cnrInvoice([
        ['type' => 'Hosting', 'rel_id' => cnrService($product)->id, 'description' => $product.' - a.example', 'amount' => $net, 'tax_rate' => 20],
    ]));
}

function cnrRefund(Invoice $invoice, ?float $amount = null): Invoice
{
    $result = app(PaymentService::class)->refundInvoice($invoice->fresh(), $amount, ['gateway_refund' => false]);
    expect($result['success'])->toBeTrue();

    return $invoice->fresh();
}

/** Subtotal, tax and total per month of the Sales Tax Liability report. */
function cnrTax(string $from = '2032-01-01', string $to = '2032-12-31'): array
{
    $report = (new SalesTaxLiabilityReport)->generate(new Request(['from' => $from, 'to' => $to]));

    return collect($report['rows'])
        ->mapWithKeys(fn ($row) => [$row->month => [(float) $row->subtotal, (float) $row->tax, (float) $row->total]])
        ->sortKeys()->all();
}

/** Invoices and revenue per row of the Income by Product report. */
function cnrIncome(string $from = '2032-01-01', string $to = '2032-12-31'): array
{
    $report = (new IncomeByProductReport)->generate(new Request(['from' => $from, 'to' => $to]));

    return collect($report['rows'])
        ->mapWithKeys(fn ($row) => [$row->product => [(int) $row->invoices, (float) $row->revenue]])
        ->sortKeys()->all();
}

test('a sale refunded in full leaves the other sale as it was', function () {
    cnrSale('Starter', 300);
    $refunded = cnrRefund(cnrSale('Pro', 100));

    expect($refunded->status)->toBe('refunded')
        ->and((float) $refunded->creditNotes()->sole()->total)->toBe(-120.0)
        ->and(cnrTax())->toBe(['2032-01' => [300.0, 60.0, 360.0]])
        ->and(cnrIncome())->toBe(['Pro' => [1, 0.0], 'Starter' => [1, 300.0]]);
});

test('the sale stays in its month and the refund falls in its own', function () {
    $invoice = cnrSale('Pro', 100);
    Carbon::setTestNow('2032-03-10 12:00:00');
    cnrRefund($invoice);

    expect(cnrTax())->toBe(['2032-01' => [100.0, 20.0, 120.0], '2032-03' => [-100.0, -20.0, -120.0]])
        ->and(cnrTax('2032-01-01', '2032-01-31'))->toBe(['2032-01' => [100.0, 20.0, 120.0]])
        ->and(cnrTax('2032-02-01', '2032-02-29'))->toBe([])
        ->and(cnrTax('2032-03-01', '2032-03-31'))->toBe(['2032-03' => [-100.0, -20.0, -120.0]])
        ->and(cnrIncome('2032-01-01', '2032-01-31'))->toBe(['Pro' => [1, 100.0]])
        ->and(cnrIncome('2032-02-01', '2032-02-29'))->toBe([])
        ->and(cnrIncome('2032-03-01', '2032-03-31'))->toBe(['Pro' => [0, -100.0]]);
});

test('one partial refund takes its share off the tax report', function () {
    cnrSale('Starter', 300);
    $invoice = cnrRefund(cnrSale('Pro', 100), 60);

    expect($invoice->status)->toBe('paid')
        ->and(cnrTax())->toBe(['2032-01' => [350.0, 70.0, 420.0]]);
});

test('a partial refund comes off the product that was refunded', function () {
    cnrSale('Starter', 300);
    cnrRefund(cnrSale('Pro', 100), 60);

    expect(cnrIncome())->toBe(['Pro' => [1, 50.0], 'Starter' => [1, 300.0]]);
});

test('two partial refunds of the whole give the same as one full refund', function () {
    cnrSale('Starter', 300);
    $invoice = cnrRefund(cnrRefund(cnrSale('Pro', 100), 60), 60);

    expect($invoice->status)->toBe('refunded')
        ->and($invoice->creditNotes()->count())->toBe(2)
        ->and(cnrTax())->toBe(['2032-01' => [300.0, 60.0, 360.0]])
        ->and(cnrIncome())->toBe(['Pro' => [1, 0.0], 'Starter' => [1, 300.0]]);
});

test('the credit note of an invoice that was never paid in full counts for nothing', function () {
    $lines = [['type' => 'Item', 'description' => 'Setup work', 'amount' => 100, 'tax_rate' => 20]];
    $refunded = cnrRefund(cnrPay(cnrInvoice($lines), 50));
    $open = cnrRefund(cnrPay(cnrInvoice($lines), 80), 30);

    expect([$refunded->status, $refunded->date_paid, $refunded->creditNotes()->count()])->toBe(['refunded', null, 1])
        ->and([$open->status, $open->date_paid, $open->creditNotes()->count()])->toBe(['partially_paid', null, 1])
        ->and(cnrTax())->toBe([])
        ->and(cnrIncome())->toBe([]);
});

test('the credit note of a top-up or a payment for several invoices counts for nothing', function () {
    $topUp = cnrRefund(cnrPay(cnrInvoice([['type' => 'AddFunds', 'description' => 'Add Funds', 'amount' => 50, 'tax_rate' => 0]])));
    $several = cnrRefund(cnrPay(cnrInvoice([['type' => MassPaymentService::ITEM_TYPE, 'rel_id' => 0, 'description' => 'Invoice payment', 'amount' => 70, 'tax_rate' => 0]])));

    expect($topUp->creditNotes()->count())->toBe(1)
        ->and($several->creditNotes()->count())->toBe(1)
        ->and(cnrTax())->toBe([])
        ->and(cnrIncome())->toBe([]);
});

test('a refunded invoice cancelled afterwards takes its credit note with it', function () {
    cnrSale('Starter', 300);
    $invoice = app(InvoiceService::class)->cancelInvoice(cnrRefund(cnrSale('Pro', 100)));

    expect($invoice->status)->toBe('cancelled')
        ->and(cnrTax())->toBe(['2032-01' => [300.0, 60.0, 360.0]])
        ->and(cnrIncome())->toBe(['Starter' => [1, 300.0]]);
});

test('a payment fee the shop keeps stays in the reports', function () {
    // 100 + 5 fee + 20% = 126. The fee is not refunded: 120 goes back, 6 stays.
    $invoice = cnrRefund(cnrPay(cnrInvoice([
        ['type' => 'Item', 'description' => 'Setup work', 'amount' => 100, 'tax_rate' => 20],
        ['type' => PaymentFeeService::ITEM_TYPE, 'rel_id' => 999999999, 'description' => 'Payment fee', 'amount' => 5, 'tax_rate' => 20],
    ])));

    expect($invoice->status)->toBe('refunded')
        ->and((float) $invoice->creditNotes()->sole()->total)->toBe(-120.0)
        ->and(cnrTax())->toBe(['2032-01' => [5.0, 1.0, 6.0]]);
});

test('prices that include tax and lines without tax net out too', function () {
    // 2 x 60 with 20% inside (100 + 20), and 50 without tax.
    $invoice = cnrPay(cnrInvoice([
        ['type' => 'Hosting', 'rel_id' => cnrService('Pro')->id, 'description' => 'Pro - a.example', 'amount' => 60, 'qty' => 2, 'tax_rate' => 20],
        ['type' => 'Item', 'description' => 'Postage', 'amount' => 50, 'tax_rate' => 0],
    ], Invoice::TAX_INCLUSIVE));
    Carbon::setTestNow('2032-03-10 12:00:00');
    cnrRefund($invoice);

    expect(cnrTax())->toBe(['2032-01' => [150.0, 20.0, 170.0], '2032-03' => [-150.0, -20.0, -170.0]])
        ->and(cnrIncome('2032-01-01', '2032-01-31'))->toBe(['Postage' => [1, 50.0], 'Pro' => [1, 120.0]])
        ->and(cnrIncome('2032-03-01', '2032-03-31'))->toBe(['Postage' => [0, -50.0], 'Pro' => [0, -120.0]]);
});

test('invoices billed in different currencies each net out in the shop currency', function () {
    cnrSale('Starter', 300);
    foreach (['EUR' => 0.9, 'TRY' => 40] as $currency => $rate) {
        $invoice = cnrSale('Pro', 100);
        $invoice->update(['billing_currency' => $currency, 'exchange_rate' => $rate]);
        $note = cnrRefund($invoice)->creditNotes()->sole();
        expect([$note->billing_currency, (float) $note->exchange_rate])->toBe([$currency, (float) $rate]);
    }

    expect(cnrTax())->toBe(['2032-01' => [300.0, 60.0, 360.0]])
        ->and(cnrIncome())->toBe(['Pro' => [2, 0.0], 'Starter' => [1, 300.0]]);
});

test('a refunded line comes off the row the sale was on', function () {
    // Only the hosting line names a service. The addon line has the same text
    // and the domain line the same id, and neither is that service.
    $starter = cnrService('Starter');
    $invoice = cnrPay(cnrInvoice([
        ['type' => 'Hosting', 'rel_id' => $starter->id, 'description' => 'Monthly plan', 'amount' => 100, 'tax_rate' => 20],
        ['type' => 'Addon', 'rel_id' => cnrService('Pro')->id, 'description' => 'Monthly plan', 'amount' => 40, 'tax_rate' => 20],
        ['type' => 'Domain', 'rel_id' => $starter->id, 'description' => 'a.example', 'amount' => 20, 'tax_rate' => 20],
    ]));
    Carbon::setTestNow('2032-03-10 12:00:00');
    cnrRefund($invoice);

    expect(cnrIncome('2032-01-01', '2032-01-31'))->toBe(['Monthly plan' => [1, 40.0], 'Starter' => [1, 100.0], 'a.example' => [1, 20.0]])
        ->and(cnrIncome('2032-03-01', '2032-03-31'))->toBe(['Monthly plan' => [0, -40.0], 'Starter' => [0, -100.0], 'a.example' => [0, -20.0]]);
});

test('without a credit note a refunded invoice still leaves both reports', function () {
    cnrSale('Starter', 300);
    Setting::set('CreditNoteOnRefund', '0');
    $invoice = cnrRefund(cnrSale('Pro', 100));

    expect($invoice->status)->toBe('refunded')
        ->and($invoice->creditNotes()->exists())->toBeFalse()
        ->and(cnrTax())->toBe(['2032-01' => [300.0, 60.0, 360.0]])
        ->and(cnrIncome())->toBe(['Starter' => [1, 300.0]]);
});

test('one invoice\'s credit note does not bring back another refunded without one', function () {
    cnrRefund(cnrSale('Starter', 300));
    Setting::set('CreditNoteOnRefund', '0');
    cnrRefund(cnrSale('Pro', 100));

    expect(cnrTax())->toBe(['2032-01' => [0.0, 0.0, 0.0]])
        ->and(cnrIncome())->toBe(['Starter' => [1, 0.0]]);
});

test('a refund on a proforma is taken off the VAT invoice issued from it once', function () {
    $proforma = Invoice::factory()->create([
        'client_id' => Client::factory()->create()->id, 'type' => 'proforma', 'status' => 'paid', 'invoice_num' => 'PRO-1',
        'subtotal' => 100, 'tax' => 20, 'total' => 120, 'date_paid' => now(),
    ]);
    $vat = cnrSale('Pro', 100);
    $vat->update(['source_invoice_id' => $proforma->id]);
    app(InvoiceService::class)->createCreditNote($proforma, 120.0);
    $proforma->update(['status' => 'refunded']);

    expect($vat->fresh()->status)->toBe('paid')
        ->and($vat->creditNotes()->count())->toBe(1)
        ->and(cnrTax())->toBe(['2032-01' => [0.0, 0.0, 0.0]]);
});
