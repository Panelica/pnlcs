<?php

use App\Enums\InvoiceStatus;
use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Models\Service;
use App\Models\Transaction;
use App\Services\InvoiceMergeService;
use App\Services\PaymentService;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Mail;

/*
 * Several open invoices of one customer, made into one by staff (discussion
 * #657). The lines move to the oldest invoice, the others are cancelled, and
 * paying the one that is left does for every line what its own invoice would
 * have done.
 */

function mergeInvoice(Client $client, float $amount, array $attrs = [], ?Service $service = null): Invoice
{
    $invoice = Invoice::factory()->create(array_merge([
        'client_id' => $client->id, 'status' => 'unpaid', 'type' => 'vat', 'tax_rate' => 0, 'tax_rate2' => 0, 'date' => now(),
        'subtotal' => $amount, 'total' => $amount, 'credit' => 0, 'tax' => 0, 'due_date' => now()->addDays(10),
    ], $attrs));
    InvoiceItem::create([
        'invoice_id' => $invoice->id, 'client_id' => $client->id, 'type' => $service ? 'Hosting' : 'Item',
        'rel_id' => $service?->id ?? 0, 'description' => 'Line of '.$amount, 'amount' => $amount, 'taxed' => false,
    ]);

    return $invoice;
}

function mergeAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
}

it('moves the lines to the oldest invoice and cancels the others', function () {
    $client = Client::factory()->create(['tax_exempt' => true]);
    $first = mergeInvoice($client, 30, ['date' => now()->subDays(5), 'due_date' => now()->addDays(9)]);
    $second = mergeInvoice($client, 20, ['date' => now()->subDays(2), 'due_date' => now()->addDays(4)]);
    $third = mergeInvoice($client, 10, ['date' => now(), 'status' => 'overdue']);
    $untouched = mergeInvoice($client, 99);

    $result = app(InvoiceMergeService::class)->merge([$third->id, $first->id, $second->id], 'staff');

    expect($result['message'])->toBeNull()
        ->and($result['invoice']->id)->toBe($first->id)
        ->and($result['merged'])->toBe(3)
        ->and($first->fresh()->items()->count())->toBe(3)
        ->and((float) $first->fresh()->total)->toBe(60.0)
        // The earliest of the due dates: nobody gains time by being merged.
        ->and($first->fresh()->due_date->toDateString())->toBe(now()->addDays(4)->toDateString())
        ->and($second->fresh()->status)->toBe(InvoiceStatus::Cancelled->value)
        ->and($third->fresh()->status)->toBe(InvoiceStatus::Cancelled->value)
        ->and($second->fresh()->invoice_num)->toBe($second->invoice_num)
        ->and($second->fresh()->items()->count())->toBe(0)
        ->and((float) $untouched->fresh()->total)->toBe(99.0)
        ->and(ActivityLog::where('invoice_id', $second->id)->where('description', 'like', 'Merged into invoice%')->exists())->toBeTrue()
        ->and(ActivityLog::where('invoice_id', $first->id)->where('description', 'like', 'Invoices merged into this one%')->exists())->toBeTrue();
});

it('renews every service once the merged invoice is paid', function () {
    Mail::fake();
    $client = Client::factory()->create(['tax_exempt' => true]);
    $due = now()->addDays(5)->toDateString();
    $a = Service::factory()->create(['client_id' => $client->id, 'status' => 'active', 'billing_cycle' => 'Monthly', 'next_due_date' => $due, 'server_id' => null]);
    $b = Service::factory()->create(['client_id' => $client->id, 'status' => 'active', 'billing_cycle' => 'Monthly', 'next_due_date' => $due, 'server_id' => null]);
    $first = mergeInvoice($client, 30, ['date' => now()->subDay()], $a);
    $second = mergeInvoice($client, 20, [], $b);

    $merged = app(InvoiceMergeService::class)->merge([$first->id, $second->id])['invoice'];
    app(PaymentService::class)->applyPayment($merged, 'manual', null, null);

    $next = now()->addDays(5)->addMonthNoOverflow()->toDateString();
    expect($merged->fresh()->status)->toBe(InvoiceStatus::Paid->value)
        ->and($a->fresh()->next_due_date->toDateString())->toBe($next)
        ->and($b->fresh()->next_due_date->toDateString())->toBe($next);
});

it('takes the orders along, so paying the merged invoice still finds them', function () {
    $client = Client::factory()->create(['tax_exempt' => true]);
    $first = mergeInvoice($client, 30, ['date' => now()->subDay()]);
    $second = mergeInvoice($client, 20);
    Order::factory()->create(['client_id' => $client->id, 'invoice_id' => $first->id, 'status' => 'pending']);
    $moved = Order::factory()->create(['client_id' => $client->id, 'invoice_id' => $second->id, 'status' => 'pending']);

    expect(app(InvoiceMergeService::class)->merge([$first->id, $second->id])['message'])->toBeNull()
        ->and($moved->fresh()->invoice_id)->toBe($first->id);
});

it('refuses, and changes nothing, when one of the invoices cannot be merged', function (Closure $spoil, string $reason) {
    $client = Client::factory()->create(['tax_exempt' => true]);
    $first = mergeInvoice($client, 30, ['date' => now()->subDay()]);
    $second = mergeInvoice($client, 20);
    $spoil($first, $second);

    $result = app(InvoiceMergeService::class)->merge([$first->id, $second->id]);

    expect($result['invoice'])->toBeNull()
        ->and($result['message'])->toBe(__('admin.invoices.'.$reason, ['num' => '#'.$second->invoice_num]))
        ->and($first->fresh()->items()->count())->toBe(1)
        ->and($second->fresh()->items()->count())->toBe(1)
        ->and($second->fresh()->status)->not->toBe(InvoiceStatus::Cancelled->value);
})->with([
    'another customer' => [fn ($a, $b) => $b->update(['client_id' => Client::factory()->create()->id]), 'merge_one_client'],
    'already paid' => [fn ($a, $b) => $b->update(['status' => 'paid']), 'merge_not_open'],
    'a draft' => [fn ($a, $b) => $b->update(['status' => 'draft']), 'merge_not_open'],
    'a payment on it' => [fn ($a, $b) => Transaction::create(['client_id' => $b->client_id, 'invoice_id' => $b->id, 'gateway' => 'manual', 'date' => now(), 'description' => 'Part', 'amount_in' => 5, 'amount_out' => 0]), 'merge_has_payment'],
    'credit spent on it' => [fn ($a, $b) => $b->update(['credit' => 5]), 'merge_has_payment'],
    'a credit note' => [fn ($a, $b) => $b->update(['credited_invoice_id' => $a->id]), 'merge_wrong_kind'],
    'a proforma with an invoice' => [fn ($a, $b) => $b->update(['type' => 'proforma']), 'merge_mixed_kind'],
    'another currency' => [fn ($a, $b) => $b->update(['billing_currency' => 'XTS', 'exchange_rate' => 2]), 'merge_mixed_currency'],
    'another tax rate' => [fn ($a, $b) => $b->update(['tax_rate' => 20]), 'merge_mixed_tax'],
    'an order invoice with a renewal' => [fn ($a, $b) => Order::factory()->create(['client_id' => $b->client_id, 'invoice_id' => $b->id, 'status' => 'pending']), 'merge_order_and_renewal'],
]);

it('needs two invoices', function () {
    $invoice = mergeInvoice(Client::factory()->create(), 30);

    expect(app(InvoiceMergeService::class)->merge([$invoice->id, $invoice->id])['message'])->toBe(__('admin.invoices.merge_need_two'));
});

it('is a bulk action on the admin invoice list', function () {
    $this->withoutMiddleware(VerifyCsrfToken::class);
    $client = Client::factory()->create(['tax_exempt' => true]);
    $first = mergeInvoice($client, 30, ['date' => now()->subDay()]);
    $second = mergeInvoice($client, 20);
    $admin = mergeAdmin();

    $this->actingAs($admin, 'admin')->get(route('admin.invoices.index'))->assertOk()->assertSee('data-action="merge"', false);

    $this->actingAs($admin, 'admin')
        ->post(route('admin.bulk.invoice-action'), ['action' => 'merge', 'invoice_ids' => [$first->id, $second->id]])
        ->assertRedirect(route('admin.invoices.show', $first))
        ->assertSessionHas('success');
    expect((float) $first->fresh()->total)->toBe(50.0);

    // A refusal comes back to the list with the reason.
    $paid = mergeInvoice($client, 5, ['status' => 'paid']);
    $this->actingAs($admin, 'admin')->from(route('admin.invoices.index'))
        ->post(route('admin.bulk.invoice-action'), ['action' => 'merge', 'invoice_ids' => [$first->id, $paid->id]])
        ->assertRedirect(route('admin.invoices.index'))
        ->assertSessionHas('error');

    $limited = Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => ['view_dashboard']])->id]);
    $this->actingAs($limited, 'admin')
        ->post(route('admin.bulk.invoice-action'), ['action' => 'merge', 'invoice_ids' => [$first->id, $second->id]])
        ->assertForbidden();
});
