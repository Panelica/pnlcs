<?php

use App\Events\InvoiceCreated;
use App\Events\InvoicePaid;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\WhmcsImport\InvoiceImporter;
use App\Services\WhmcsImport\MappingEngine;
use App\Services\WhmcsImport\SchemaReader;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/*
 * The invoice history of a WHMCS installation (discussion #657). The import
 * brought clients, services and domains; a shop that moved could not show a
 * customer the invoices they had paid.
 */

function whmcsInvoiceMapping(): array
{
    $engine = new MappingEngine;
    $columns = [];
    foreach (['id', 'userid', 'invoicenum', 'date', 'duedate', 'datepaid', 'subtotal', 'credit', 'tax', 'tax2', 'total', 'taxrate', 'taxrate2', 'status', 'paymentmethod', 'notes'] as $column) {
        $columns[$column] = $engine->suggest($column);
    }

    return ['columns' => array_filter($columns), 'constants' => []];
}

function whmcsInvoiceRow(array $overrides = []): array
{
    return array_merge([
        'id' => 58231, 'userid' => 7, 'invoicenum' => '', 'date' => '2025-03-01', 'duedate' => '2025-03-15',
        'datepaid' => '2025-03-10 14:22:05', 'subtotal' => '100.00', 'credit' => '0.00', 'tax' => '23.00', 'tax2' => '0.00',
        'total' => '123.00', 'taxrate' => '23.00', 'taxrate2' => '0.00', 'status' => 'Paid', 'paymentmethod' => 'stripe', 'notes' => '',
        'client_email' => 'buyer@example.com', 'client_currency' => 'EUR',
        'items' => [
            ['id' => 1, 'invoiceid' => 58231, 'type' => 'Hosting', 'relid' => 412, 'description' => 'Hosting Pro (01/03/2025 - 31/03/2025)', 'amount' => '90.00', 'taxed' => 1],
            ['id' => 2, 'invoiceid' => 58231, 'type' => 'Domain', 'relid' => 77, 'description' => 'example.com renewal', 'amount' => '10.00', 'taxed' => 1],
        ],
        'payments' => [
            ['id' => 9, 'invoiceid' => 58231, 'gateway' => 'stripe', 'date' => '2025-03-10 14:22:05', 'description' => 'Invoice Payment', 'amountin' => '123.00', 'fees' => '3.10', 'amountout' => '0.00', 'rate' => '1.00000', 'transid' => 'ch_123'],
        ],
    ], $overrides);
}

function importWhmcsInvoices(array ...$rows): array
{
    return app(InvoiceImporter::class)->run(function ($callback) use ($rows) {
        foreach ($rows as $row) {
            $callback($row);
        }
    }, whmcsInvoiceMapping());
}

test('the mapper knows the invoice columns and offers the invoice fields', function () {
    expect(whmcsInvoiceMapping()['columns'])->toMatchArray([
        'invoicenum' => 'invoice_num', 'duedate' => 'due_date', 'datepaid' => 'date_paid', 'taxrate' => 'tax_rate', 'total' => 'total', 'status' => 'status',
    ])->and(app(SchemaReader::class)->invoiceTargetFields())->toContain('invoice_num', 'date', 'total', 'status')
        ->not->toContain('client_id', 'type', 'import_ref');
});

test('a paid invoice arrives as history, with its lines and its payment', function () {
    $client = Client::factory()->create(['email' => 'buyer@example.com', 'credit' => 40]);

    $summary = importWhmcsInvoices(whmcsInvoiceRow());

    $invoice = Invoice::where('import_ref', 'whmcs:58231')->first();
    expect($summary)->toMatchArray(['total' => 1, 'added' => 1, 'skipped' => 0, 'errors' => 0])
        ->and($invoice->client_id)->toBe($client->id)
        ->and($invoice->type)->toBe(InvoiceImporter::TYPE)
        // WHMCS numbers an invoice by its id when no custom number was set.
        ->and($invoice->invoice_num)->toBe('58231')
        ->and($invoice->status)->toBe('paid')
        ->and($invoice->date->toDateString())->toBe('2025-03-01')
        ->and($invoice->due_date->toDateString())->toBe('2025-03-15')
        ->and($invoice->date_paid->toDateTimeString())->toBe('2025-03-10 14:22:05')
        ->and((float) $invoice->total)->toBe(123.0)
        ->and((float) $invoice->tax)->toBe(23.0)
        ->and((float) $invoice->tax_rate)->toBe(23.0)
        ->and($invoice->source_currency)->toBe('EUR')
        ->and($invoice->billing_currency)->toBe('EUR')
        ->and((float) $invoice->exchange_rate)->toBe(1.0)
        ->and($invoice->buyer_email)->toBe('buyer@example.com')
        ->and($invoice->items()->orderBy('id')->pluck('description')->all())->toBe(['Hosting Pro (01/03/2025 - 31/03/2025)', 'example.com renewal'])
        // The lines point at nothing: 412 is a WHMCS service, not one here.
        ->and($invoice->items()->pluck('type')->unique()->all())->toBe(['Item'])
        ->and($invoice->items()->pluck('rel_id')->unique()->all())->toBe([0])
        ->and($invoice->amountDue())->toBe(0.0)
        // The customer's balance here is not spent on an invoice from elsewhere.
        ->and((float) $client->fresh()->credit)->toBe(40.0);

    $payment = Transaction::where('invoice_id', $invoice->id)->sole();
    expect($payment->gateway)->toBe('stripe')
        ->and((float) $payment->amount_in)->toBe(123.0)
        ->and((float) $payment->fees)->toBe(3.1)
        ->and($payment->transaction_id)->toBe('ch_123')
        ->and($payment->date->toDateString())->toBe('2025-03-10');
});

test('importing announces nothing: no mail, no event, no renewal', function () {
    Mail::fake();
    Event::fake([InvoiceCreated::class, InvoicePaid::class]);
    $client = Client::factory()->create(['email' => 'buyer@example.com']);
    // A service here that happens to carry the id a WHMCS line names.
    $service = Service::factory()->create(['client_id' => $client->id, 'status' => 'active', 'next_due_date' => '2026-12-20', 'server_id' => null]);
    $row = whmcsInvoiceRow();
    $row['items'][0]['relid'] = $service->id;

    importWhmcsInvoices($row);

    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Event::assertNotDispatched(InvoiceCreated::class);
    Event::assertNotDispatched(InvoicePaid::class);
    expect($service->fresh()->next_due_date->toDateString())->toBe('2026-12-20');
});

test('the number series of this installation continues where it was', function () {
    Client::factory()->create(['email' => 'buyer@example.com']);
    Setting::set('InvoiceNumberFormat', 'INV-{num}');
    $before = app(InvoiceService::class)->generateInvoiceNumber('vat');

    importWhmcsInvoices(whmcsInvoiceRow(), whmcsInvoiceRow(['id' => 58232, 'invoicenum' => 'FV/2025/900']));

    expect(Invoice::where('type', InvoiceImporter::TYPE)->pluck('invoice_num')->sort()->values()->all())->toBe(['58231', 'FV/2025/900'])
        ->and(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe($before);
});

test('a second run adds only what the first did not', function () {
    Client::factory()->create(['email' => 'buyer@example.com']);
    importWhmcsInvoices(whmcsInvoiceRow());

    $again = importWhmcsInvoices(whmcsInvoiceRow(), whmcsInvoiceRow(['id' => 58240, 'status' => 'Cancelled', 'datepaid' => '0000-00-00 00:00:00', 'items' => [], 'payments' => []]));

    expect($again)->toMatchArray(['total' => 2, 'added' => 1, 'skipped' => 1, 'errors' => 0])
        ->and(Invoice::where('import_ref', 'whmcs:58231')->count())->toBe(1)
        ->and(Transaction::where('transaction_id', 'ch_123')->count())->toBe(1)
        ->and(Invoice::where('import_ref', 'whmcs:58240')->value('status'))->toBe('cancelled')
        ->and(Invoice::where('import_ref', 'whmcs:58240')->value('date_paid'))->toBeNull();
});

test('an open invoice is left in WHMCS', function (string $status) {
    Client::factory()->create(['email' => 'buyer@example.com']);

    $summary = importWhmcsInvoices(whmcsInvoiceRow(['status' => $status]));

    expect($summary)->toMatchArray(['added' => 0, 'skipped' => 1, 'errors' => 0])
        ->and($summary['skipped_details'][0]['error'])->toContain(strtolower($status))
        ->and(Invoice::where('import_ref', 'whmcs:58231')->exists())->toBeFalse();
})->with(['Unpaid', 'Draft', 'Collections', 'Payment Pending']);

test('an invoice whose client was not imported is an error, and nothing of it is written', function () {
    $summary = importWhmcsInvoices(whmcsInvoiceRow(['client_email' => 'ghost@example.com']));

    expect($summary)->toMatchArray(['added' => 0, 'errors' => 1])
        ->and($summary['error_details'][0]['error'])->toContain('ghost@example.com')
        ->and(Invoice::where('import_ref', 'whmcs:58231')->exists())->toBeFalse()
        ->and(Transaction::where('transaction_id', 'ch_123')->exists())->toBeFalse();
});

test('a refunded invoice keeps both sides of its money', function () {
    Client::factory()->create(['email' => 'buyer@example.com']);
    $row = whmcsInvoiceRow(['status' => 'Refunded']);
    $row['payments'][] = ['id' => 10, 'invoiceid' => 58231, 'gateway' => 'stripe', 'date' => '2025-03-20', 'description' => 'Refund', 'amountin' => '0.00', 'fees' => '0.00', 'amountout' => '123.00', 'rate' => '1.00000', 'transid' => 're_9'];

    importWhmcsInvoices($row);

    $invoice = Invoice::where('import_ref', 'whmcs:58231')->first();
    expect($invoice->status)->toBe('refunded')
        ->and($invoice->date_paid)->toBeNull()
        ->and((float) Transaction::where('invoice_id', $invoice->id)->sum('amount_out'))->toBe(123.0);
});

test('staff and the customer can open an imported invoice like any other', function () {
    $client = Client::factory()->create(['email' => 'buyer@example.com']);
    $user = User::factory()->create();
    $user->clients()->attach($client->id, ['owner' => true]);
    importWhmcsInvoices(whmcsInvoiceRow());
    $invoice = Invoice::where('import_ref', 'whmcs:58231')->first();
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->get(route('admin.invoices.show', $invoice))->assertOk()->assertSee('Hosting Pro');
    $this->actingAs($admin, 'admin')->get(route('admin.invoices.index', ['status' => 'paid']))->assertOk()->assertSee('58231');
    $this->actingAs($user)->get(route('client.invoices.index'))->assertOk()->assertSee('58231');
    $this->actingAs($user)->get(route('client.invoices.show', $invoice))->assertOk()
        ->assertSee('Hosting Pro')
        // Paid long ago: nothing to pay, no gateway form.
        ->assertDontSee('name="payment_method"', false);
    $this->actingAs($user)->get(route('client.invoices.pdf', $invoice))->assertOk();
});
