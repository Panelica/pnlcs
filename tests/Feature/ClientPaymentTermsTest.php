<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\Setting;
use App\Services\AddonService;
use App\Services\InvoiceGenerationService;
use App\Services\InvoiceService;
use App\Services\OrderService;
use Carbon\Carbon;

/*
 * Payment terms, as in an ordinary accounting program: the general setting
 * may move the due date to the end of the month it lands in ("30 days end
 * of month"), and a customer may have terms of their own (60 or 90 days,
 * end of month or not).
 */

function cptAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
}

function cptGeneralTerms(): void
{
    Setting::set('InvoiceDueDays', '30');
    Setting::set('InvoiceDueEndOfMonth', '1');
}

test('the due date moves to the end of the month only when asked', function (string $endOfMonth, string $issued, string $due) {
    Setting::set('InvoiceDueDays', '30');
    Setting::set('InvoiceDueEndOfMonth', $endOfMonth);

    expect(InvoiceService::defaultDueDate(Carbon::parse($issued)))->toBe($due);
})->with([
    'end of month, 1 February' => ['1', '2027-02-01', '2027-03-31'],
    'end of month, 15 January' => ['1', '2027-01-15', '2027-02-28'],
    'plain days' => ['0', '2027-02-01', '2027-03-03'],
]);

test('a client\'s own terms set the due date, each empty one falling back to the general setting', function (?int $days, ?bool $endOfMonth, string $due) {
    cptGeneralTerms();
    $client = Client::factory()->create();
    $client->forceFill(['payment_terms_days' => $days, 'payment_terms_end_of_month' => $endOfMonth])->save();

    expect(InvoiceService::defaultDueDate(Carbon::parse('2027-02-01'), $client->refresh()))->toBe($due);
})->with([
    'general terms' => [null, null, '2027-03-31'],
    '60 days end of month' => [60, null, '2027-04-30'],
    '60 days, not end of month' => [60, false, '2027-04-02'],
    'immediate' => [0, false, '2027-02-01'],
]);

test('a renewal invoice is due on the client\'s terms', function () {
    cptGeneralTerms();
    $this->travelTo(Carbon::parse('2027-02-01 06:00:00'));
    $client = Client::factory()->create(['tax_exempt' => true]);
    $client->forceFill(['payment_terms_days' => 90])->save();
    Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id, 'tax' => false])->id,
        'status' => 'active', 'auto_renew' => true, 'billing_cycle' => 'Annually',
        'amount' => 100, 'next_due_date' => '2027-02-04',
    ]);

    app(InvoiceGenerationService::class)->generateDueInvoices();

    expect(Invoice::where('client_id', $client->id)->value('due_date')->toDateString())->toBe('2027-05-31');
});

test('an invoice raised by hand is due on the client\'s terms, counted from its own date', function () {
    cptGeneralTerms();
    $client = Client::factory()->create();
    $client->forceFill(['payment_terms_days' => 60, 'payment_terms_end_of_month' => false])->save();

    $invoice = app(InvoiceService::class)->createInvoice($client->refresh(), [
        ['description' => 'Consulting', 'amount' => 50, 'taxed' => false],
    ], ['date' => '2027-02-01']);

    expect($invoice->due_date->toDateString())->toBe('2027-04-02');
});

test('the client form sets the terms and clears them back to the general setting', function () {
    $client = Client::factory()->create();
    $form = fn (array $terms) => [
        'first_name' => $client->first_name, 'last_name' => $client->last_name, 'email' => $client->email,
        'country' => $client->country ?: 'IT', 'status' => 'active', 'default_payment_method' => 'banktransfer',
    ] + $terms;

    $this->actingAs(cptAdmin(), 'admin')
        ->put(route('admin.clients.update', $client), $form(['payment_terms_days' => '60', 'payment_terms_end_of_month' => '0']))
        ->assertSessionHasNoErrors();

    expect($client->refresh()->payment_terms_days)->toBe(60)
        ->and($client->payment_terms_end_of_month)->toBeFalse();

    $this->actingAs(cptAdmin(), 'admin')
        ->put(route('admin.clients.update', $client), $form(['payment_terms_days' => '', 'payment_terms_end_of_month' => '']))
        ->assertSessionHasNoErrors();

    expect($client->refresh()->payment_terms_days)->toBeNull()
        ->and($client->payment_terms_end_of_month)->toBeNull();
});

test('the invoice form opens with the due date of the chosen client\'s terms', function () {
    cptGeneralTerms();
    $this->travelTo(Carbon::parse('2027-02-01 10:00:00'));
    $client = Client::factory()->create();
    $client->forceFill(['payment_terms_days' => 60, 'payment_terms_end_of_month' => false])->save();

    $this->actingAs(cptAdmin(), 'admin')
        ->get(route('admin.invoices.create', ['client_id' => $client->id]))
        ->assertOk()
        ->assertSee('name="due_date" required value="2027-04-02"', false)
        ->assertSee('data-due-days="60" data-due-eom="0"', false);
});

/*
 * The two paths that still counted the days themselves. An invoice is raised
 * on the customer's terms wherever it is raised, or the setting means one
 * thing on a renewal and another on an addon.
 */

test("an addon's first invoice is due on the client's terms", function () {
    cptGeneralTerms();
    $client = Client::factory()->create();
    $client->forceFill(['payment_terms_days' => 60, 'payment_terms_end_of_month' => false])->save();
    $service = Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id, 'tax' => false])->id,
        'status' => 'active',
        'billing_cycle' => 'Annually',
        'next_due_date' => '2028-02-01',
    ]);
    $draft = ServiceAddon::create([
        'service_id' => $service->id,
        'client_id' => $client->id,
        'addon_id' => ProductAddon::create([
            'name' => 'Extra backup', 'packages' => null, 'hidden' => false,
            'retired' => false, 'sort_order' => 0, 'tax' => false,
        ])->id,
        'qty' => 1,
        'amount' => 50,
        'billing_cycle' => 'Annually',
        'first_invoice_date' => '2027-02-01',
        'next_due_date' => '2028-02-01',
        'status' => 'draft',
    ]);

    $invoice = app(AddonService::class)->accept($draft);

    expect($invoice->due_date->toDateString())->toBe('2027-04-02');
});

test("a reopened order's invoice is due on the client's terms, and a later date on it is kept", function (string $onInvoice, string $due) {
    cptGeneralTerms();
    $this->travelTo(Carbon::parse('2027-02-01 08:00:00'));
    $client = Client::factory()->create();
    $client->forceFill(['payment_terms_days' => 60, 'payment_terms_end_of_month' => false])->save();
    $invoice = Invoice::factory()->create([
        'client_id' => $client->id,
        'status' => 'cancelled',
        'date' => '2027-01-01',
        'due_date' => $onInvoice,
    ]);
    $order = Order::factory()->cancelled()->create(['client_id' => $client->id, 'invoice_id' => $invoice->id]);

    app(OrderService::class)->reopenOrder($order);

    expect($invoice->refresh()->due_date->toDateString())->toBe($due);
})->with([
    'the terms decide' => ['2027-01-15', '2027-04-02'],
    'a later date on the invoice is kept' => ['2027-12-31', '2027-12-31'],
]);
