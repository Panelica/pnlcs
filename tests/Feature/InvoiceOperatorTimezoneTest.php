<?php

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Setting;
use App\Models\Transaction;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\ProformaService;
use Illuminate\Support\Carbon;

/*
 * The app stores timestamps in UTC, but a document belongs to the operator's
 * calendar day. At 00:30 in Warsaw (23:30 UTC the day before) an invoice used
 * to take the previous day's date and - across New Year - the previous year's
 * number series. Date-only fields and number placeholders use the operator's
 * timezone instead.
 */

beforeEach(function () {
    Setting::set('Timezone', 'Europe/Warsaw');
    Setting::set('ProformaEnabled', '0');
    Setting::set('InvoiceNumberFormat', 'FV-{year}/{month}-{num}');
    Setting::set('ProformaNumberFormat', 'PRO-{year}/{month}-{num}');
    Setting::set('InvoiceNumberYearlyReset', '1');
    Setting::set('InvoiceNumberFirst', '');
    Setting::set('InvoiceDueDays', '14');
    Setting::set('InvoiceDueEndOfMonth', '0');
});

afterEach(function () {
    $this->travelBack();
});

test('a document issued after local midnight takes the new day and its series', function () {
    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC')); // 00:30, 1 January in Warsaw

    $client = Client::factory()->create();
    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['description' => 'Service', 'amount' => 100, 'taxed' => false],
    ]);

    expect($invoice->date->toDateString())->toBe('2027-01-01')
        ->and($invoice->invoice_num)->toBe('FV-2027/01-000001')
        ->and($invoice->due_date->toDateString())->toBe('2027-01-15');
});

test('the yearly reset follows the operator calendar year', function () {
    Setting::set('InvoiceNumberFormat', 'INV-{num}');

    $client = Client::factory()->create();
    Invoice::factory()->create([
        'client_id' => $client->id,
        'type' => 'vat',
        'date' => '2026-12-31',
        'invoice_num' => 'INV-000025',
    ]);

    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC'));

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe('INV-000001');
});

test('a draft issued after local midnight moves to the local day and series', function () {
    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC'));

    $client = Client::factory()->create();
    $draft = Invoice::factory()->create([
        'client_id' => $client->id,
        'type' => 'vat',
        'status' => 'draft',
        'invoice_num' => null,
        'date' => '2026-12-31',
        'due_date' => '2027-01-14',
    ]);
    InvoiceItem::create([
        'invoice_id' => $draft->id,
        'client_id' => $client->id,
        'type' => 'Item',
        'rel_id' => 0,
        'description' => 'Line',
        'amount' => 10,
        'taxed' => false,
    ]);

    $issued = app(InvoiceService::class)->publishDraft($draft);

    expect($issued->date->toDateString())->toBe('2027-01-01')
        ->and($issued->due_date->toDateString())->toBe('2027-01-15')
        ->and($issued->invoice_num)->toBe('FV-2027/01-000001');
});

test('the VAT invoice for a paid proforma takes the local day and series', function () {
    $proforma = Invoice::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'invoice_num' => 'PRO-2026/12-000041',
        'type' => 'proforma',
        'date' => '2026-12-31',
    ]);

    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC'));

    $vat = app(ProformaService::class)->issueVatInvoice($proforma);

    expect($vat)->not->toBeNull()
        ->and($vat->date->toDateString())->toBe('2027-01-01')
        ->and($vat->due_date->toDateString())->toBe('2027-01-01')
        ->and($vat->invoice_num)->toBe('FV-2027/01-000001');
});

test('a credit note issued after local midnight takes the local day and series', function () {
    $this->travelTo(Carbon::parse('2026-12-31 10:00:00', 'UTC'));

    $client = Client::factory()->create();
    $original = app(InvoiceService::class)->createInvoice($client, [
        ['description' => 'Service', 'amount' => 100, 'taxed' => false],
    ]);
    $original->update(['status' => 'paid']);

    expect($original->invoice_num)->toBe('FV-2026/12-000001');

    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC'));

    $note = app(InvoiceService::class)->createCreditNote($original->fresh(), 100.0);

    expect($note)->not->toBeNull()
        ->and($note->date->toDateString())->toBe('2027-01-01')
        ->and($note->due_date->toDateString())->toBe('2027-01-01')
        ->and($note->invoice_num)->toBe('FV-2027/01-000001');
});

test('a payment after local midnight books its transaction on the operator day', function () {
    $this->travelTo(Carbon::parse('2026-12-31 10:00:00', 'UTC'));

    $client = Client::factory()->create();
    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['description' => 'Service', 'amount' => 100, 'taxed' => false],
    ]);

    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC')); // 00:30, 1 January in Warsaw

    app(PaymentService::class)->applyPayment($invoice, 'banktransfer', 'tx-timezone', (float) $invoice->total);

    expect(Transaction::where('invoice_id', $invoice->id)->latest('id')->first()?->date->toDateString())->toBe('2027-01-01');
});

test('an unset timezone still dates documents by the app clock', function () {
    Setting::where('setting', 'Timezone')->delete();
    app(\App\Support\BusinessClock::class)->flush();

    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC'));

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe('FV-2026/12-000001');
});
