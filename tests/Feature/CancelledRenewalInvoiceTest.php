<?php

use App\Models\Admin;
use App\Models\ApiCredential;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Services\AddonService;
use App\Services\InvoiceGenerationService;
use App\Services\InvoiceService;
use Database\Factories\ApiCredentialFactory;
use Illuminate\Support\Facades\Mail;

/**
 * Cancelling a renewal invoice, and what that says about the renewal.
 *
 * The button meant two things at once. Staff voiding an invoice that was wrong
 * - wrong amount, tax or currency - rely on the nightly run raising a corrected
 * one, and it does. Staff voiding an invoice the customer should never have
 * been sent got the same thing: it came back the next night, and the night
 * after, with overdue marking, late fees, reminders and the suspension chain
 * following every reissue, because InvoiceStatus::settled() counts cancelled as
 * nothing more owed - true of the invoice, and not of the question the
 * generator's dedup guard is asking.
 *
 * So the cancellation now records which was meant. The default is unchanged and
 * RebillGuardTest still pins it. "Do not raise these renewals again" holds back
 * the period that invoice covered - and only that period: the item keeps its
 * due date, and once the date moves on the next invoice is raised as usual.
 */
function renewalDueIn(int $days = 3): Service
{
    $client = Client::factory()->create();
    $group = ProductGroup::factory()->create();
    $product = Product::factory()->create(['group_id' => $group->id]);

    return Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => $product->id,
        'status' => 'active',
        'amount' => 100.0,
        'billing_cycle' => 'Monthly',
        'next_due_date' => now()->addDays($days)->toDateString(),
        'auto_renew' => true,
        'domain' => 'cancelled-renewal-'.uniqid().'.test',
    ]);
}

function runGeneratorFor(int $clientId)
{
    app(InvoiceGenerationService::class)->generateDueInvoices();

    return Invoice::where('client_id', $clientId)->orderBy('id')->get();
}

function cancelLatest(int $clientId, bool $stopRebill): Invoice
{
    $invoice = Invoice::where('client_id', $clientId)->orderByDesc('id')->firstOrFail();

    return app(InvoiceService::class)->cancelInvoice($invoice, $stopRebill);
}

function addonOn(Service $service): ServiceAddon
{
    $addon = ProductAddon::create([
        'name' => 'Dedicated IP',
        'packages' => (string) $service->product_id,
        'hidden' => false,
        'retired' => false,
        'sort_order' => 1,
        'tax' => false,
    ]);

    return ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addon->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 5,
        'billing_cycle' => 'Monthly',
        'next_due_date' => now()->addDays(3),
        'status' => 'active',
    ]);
}

beforeEach(function () {
    Mail::fake();
});

// --------------------------------------------------------------------------
// The choice itself
// --------------------------------------------------------------------------

it('holds back a renewal cancelled with do-not-rebill', function () {
    $service = renewalDueIn();

    expect(runGeneratorFor($service->client_id))->toHaveCount(1);

    cancelLatest($service->client_id, stopRebill: true);

    expect(runGeneratorFor($service->client_id))->toHaveCount(1);
});

it('still raises it again after an ordinary cancellation', function () {
    $service = renewalDueIn();

    expect(runGeneratorFor($service->client_id))->toHaveCount(1);

    cancelLatest($service->client_id, stopRebill: false);

    // Unchanged behaviour: voiding a wrong invoice gets a corrected one.
    expect(runGeneratorFor($service->client_id))->toHaveCount(2);
});

it('records the choice on the invoice and nowhere else', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);

    $held = cancelLatest($service->client_id, stopRebill: true);

    expect($held->rebill_renewals)->toBeFalse()
        // The item itself is untouched: this is not an end to billing.
        ->and($service->fresh()->auto_renew)->toBeTrue()
        ->and($service->fresh()->status)->toBe('active')
        ->and($service->fresh()->next_due_date->toDateString())
        ->toBe(now()->addDays(3)->toDateString());
});

it('is not writable by mass assignment', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    $invoice = Invoice::where('client_id', $service->client_id)->firstOrFail();

    $invoice->update(['rebill_renewals' => false]);

    expect($invoice->fresh()->rebill_renewals)->toBeTrue();
});

// --------------------------------------------------------------------------
// The period, which is the whole point: holding back is not stopping
// --------------------------------------------------------------------------

it('bills the next period once the due date has moved on', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    cancelLatest($service->client_id, stopRebill: true);

    // A payment renews it, as RenewOnPaymentListener would: the due date moves
    // on a cycle. The hold covered the period the cancelled invoice was raised
    // for, not the service, so when that next period comes due a month later
    // it is invoiced like any other.
    $service->update(['next_due_date' => now()->addDays(3)->addMonth()->toDateString()]);

    // Nothing is due yet - the run only reaches a fortnight ahead.
    expect(runGeneratorFor($service->client_id))->toHaveCount(1);

    $this->travel(1)->month();

    expect(runGeneratorFor($service->client_id))->toHaveCount(2);
});

it('releases the hold as soon as the due date differs at all', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    cancelLatest($service->client_id, stopRebill: true);

    // The hold is matched on the due date the line was raised for, not on a
    // window in days - a window wider than the billing cycle would swallow the
    // period after it too. One day is enough to be a different period.
    $service->update(['next_due_date' => now()->addDays(4)->toDateString()]);

    expect(runGeneratorFor($service->client_id))->toHaveCount(2);
});

it('holds back a weekly renewal without swallowing the week after it', function () {
    $service = renewalDueIn();
    $service->update(['billing_cycle' => 'Weekly']);
    runGeneratorFor($service->client_id);
    cancelLatest($service->client_id, stopRebill: true);

    // Still held for its own week...
    expect(runGeneratorFor($service->client_id))->toHaveCount(1);

    // ...and billed for the next one, which a lead-length window would not do.
    $service->update(['next_due_date' => now()->addDays(10)->toDateString()]);

    expect(runGeneratorFor($service->client_id))->toHaveCount(2);
});

it('keeps holding the same period back while the due date stands', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    cancelLatest($service->client_id, stopRebill: true);

    // Three more nightly runs: an unpaid invoice moves no due date, so this is
    // the same period every time and it stays held back.
    runGeneratorFor($service->client_id);
    runGeneratorFor($service->client_id);

    expect(runGeneratorFor($service->client_id))->toHaveCount(1);
});

// --------------------------------------------------------------------------
// The other two billable kinds
// --------------------------------------------------------------------------

it('holds back an addon renewal cancelled with do-not-rebill', function () {
    $service = renewalDueIn();
    addonOn($service);

    expect(runGeneratorFor($service->client_id))->toHaveCount(1);

    cancelLatest($service->client_id, stopRebill: true);

    expect(runGeneratorFor($service->client_id))->toHaveCount(1);
});

it('holds back a domain renewal cancelled with do-not-rebill', function () {
    $client = Client::factory()->create();
    Domain::factory()->create([
        'client_id' => $client->id,
        'status' => 'active',
        'recurring_amount' => 20.0,
        'registration_period' => 1,
        'next_due_date' => now()->addDays(3)->toDateString(),
    ]);

    expect(runGeneratorFor($client->id))->toHaveCount(1);

    cancelLatest($client->id, stopRebill: true);

    expect(runGeneratorFor($client->id))->toHaveCount(1);
});

// --------------------------------------------------------------------------
// The ways staff reach it
// --------------------------------------------------------------------------

it('takes the choice from the admin cancel form', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    $invoice = Invoice::where('client_id', $service->client_id)->firstOrFail();

    $this->actingAs(Admin::factory()->create(), 'admin')
        ->post(route('admin.invoices.cancel', $invoice), ['stop_rebill' => '1'])
        ->assertRedirect();

    expect($invoice->fresh()->rebill_renewals)->toBeFalse();
    expect(runGeneratorFor($service->client_id))->toHaveCount(1);
});

it('leaves the renewal billable when it is cancelled with the ordinary button', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    $invoice = Invoice::where('client_id', $service->client_id)->firstOrFail();

    $this->actingAs(Admin::factory()->create(), 'admin')
        ->post(route('admin.invoices.cancel', $invoice), [])
        ->assertRedirect();

    expect($invoice->fresh()->rebill_renewals)->toBeTrue();
    expect(runGeneratorFor($service->client_id))->toHaveCount(2);
});

it('takes the choice from the bulk action', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    $invoice = Invoice::where('client_id', $service->client_id)->firstOrFail();

    $this->actingAs(Admin::factory()->create(), 'admin')
        ->post(route('admin.bulk.invoice-action'), [
            'invoice_ids' => [$invoice->id],
            'action' => 'cancel_no_rebill',
        ])
        ->assertRedirect();

    expect($invoice->fresh()->rebill_renewals)->toBeFalse();
});

it('records the choice on an invoice that was already plainly cancelled', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);

    // Staff cancelled it, then realised the customer should never have been
    // billed. Saying so afterwards has to take, or the panel is telling them
    // something it did not do.
    cancelLatest($service->client_id, stopRebill: false);
    $again = cancelLatest($service->client_id, stopRebill: true);

    expect($again->rebill_renewals)->toBeFalse();
    expect(runGeneratorFor($service->client_id))->toHaveCount(1);
});

it('hands back no money twice when a cancelled invoice is held back', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    $invoice = Invoice::where('client_id', $service->client_id)->firstOrFail();

    cancelLatest($service->client_id, stopRebill: false);
    $transactions = $invoice->fresh()->transactions()->count();

    cancelLatest($service->client_id, stopRebill: true);

    expect($invoice->fresh()->transactions()->count())->toBe($transactions);
});

it('takes the choice from the API', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    $invoice = Invoice::where('client_id', $service->client_id)->firstOrFail();
    $credential = ApiCredential::factory()->create();

    $this->withHeaders([
        'X-API-Key' => $credential->identifier,
        'X-API-Secret' => ApiCredentialFactory::PLAINTEXT_SECRET,
    ])->postJson('/api/v1/updateinvoice', [
        'invoiceid' => $invoice->id,
        'status' => 'cancelled',
        'stop_rebill' => true,
    ])->assertOk();

    expect($invoice->fresh()->rebill_renewals)->toBeFalse();
    expect(runGeneratorFor($service->client_id))->toHaveCount(1);
});

it('leaves the renewal billable when the API does not ask to hold it', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    $invoice = Invoice::where('client_id', $service->client_id)->firstOrFail();
    $credential = ApiCredential::factory()->create();

    $this->withHeaders([
        'X-API-Key' => $credential->identifier,
        'X-API-Secret' => ApiCredentialFactory::PLAINTEXT_SECRET,
    ])->postJson('/api/v1/updateinvoice', [
        'invoiceid' => $invoice->id,
        'status' => 'cancelled',
    ])->assertOk();

    expect($invoice->fresh()->rebill_renewals)->toBeTrue();
});

// --------------------------------------------------------------------------
// What the invoice page offers and says
// --------------------------------------------------------------------------

it('offers the choice on a renewal invoice only', function () {
    $this->actingAs(Admin::factory()->create(), 'admin');
    $service = renewalDueIn();
    $addon = addonOn($service);
    $addon->update(['status' => 'pending']);
    $renewal = runGeneratorFor($service->client_id)->first();

    // One-off work, the first invoice of an order, an addon bought just now.
    $others = collect([
        ['type' => 'Item', 'rel_id' => 0],
        ['type' => 'Hosting', 'rel_id' => $service->id],
        ['type' => 'Addon', 'rel_id' => $addon->id, 'due_date' => $addon->next_due_date->toDateString()],
    ])->map(fn (array $line) => app(InvoiceService::class)->createInvoice($service->client, [
        $line + ['description' => 'Line', 'amount' => 10, 'taxed' => false],
    ]));

    $this->get(route('admin.invoices.show', $renewal))->assertOk()
        ->assertSee('name="stop_rebill"', false)->assertSee(__('admin.invoices.cancel_no_rebill'));

    foreach ($others as $invoice) {
        $this->get(route('admin.invoices.show', $invoice))->assertOk()->assertDontSee('name="stop_rebill"', false);

        // Asked for all the same, by a bulk action over a mixed selection.
        $this->post(route('admin.invoices.cancel', $invoice), ['stop_rebill' => '1'])
            ->assertSessionHas('success', __('admin.messages.invoice_cancelled', ['num' => $invoice->invoice_num]));
        expect($invoice->fresh()->status)->toBe('cancelled')
            ->and($invoice->fresh()->rebill_renewals)->toBeTrue();
    }
});

it('bills an addon at its first renewal when only its purchase was cancelled', function () {
    $service = renewalDueIn();
    $service->update(['auto_renew' => true, 'next_due_date' => now()->addYear()->toDateString()]);
    $addon = addonOn($service);
    $addon->update(['status' => 'pending']);
    $purchase = app(InvoiceService::class)->createInvoice($service->client, [
        app(AddonService::class)->lineItem($addon->fresh(), 2.0, firstPeriod: true),
    ]);
    app(InvoiceService::class)->cancelInvoice($purchase, stopRebill: true);

    // Staff switch it on without the payment.
    $addon->update(['status' => 'active']);

    expect(runGeneratorFor($service->client_id))->toHaveCount(2);
});

it('says on the cancelled invoice that its renewals are held back', function () {
    $this->actingAs(Admin::factory()->create(), 'admin');
    $service = renewalDueIn();
    $invoice = runGeneratorFor($service->client_id)->first();

    $this->post(route('admin.invoices.cancel', $invoice), [])
        ->assertSessionHas('success', __('admin.messages.invoice_cancelled', ['num' => $invoice->invoice_num]));
    $this->get(route('admin.invoices.show', $invoice))->assertOk()->assertDontSee(__('admin.invoices.renewals_held_back'));

    $again = runGeneratorFor($service->client_id)->last();
    $this->post(route('admin.invoices.cancel', $again), ['stop_rebill' => '1'])
        ->assertSessionHas('success', __('admin.messages.invoice_cancelled_no_rebill', ['num' => $again->invoice_num]));
    $this->get(route('admin.invoices.show', $again))->assertOk()->assertSee(__('admin.invoices.renewals_held_back'));
});

it('can still be billed by staff and renewed by the customer', function () {
    $service = renewalDueIn();
    runGeneratorFor($service->client_id);
    cancelLatest($service->client_id, stopRebill: true);

    $byHand = app(InvoiceGenerationService::class)->generateForSelected($service->client, [$service->fresh()], [], []);
    expect($byHand->items->first()->type)->toBe('Hosting');

    // That one cancelled the ordinary way does not lift the hold of the first.
    app(InvoiceService::class)->cancelInvoice($byHand);
    expect(runGeneratorFor($service->client_id))->toHaveCount(2);

    // Paid, it renews the service, and the next period is billed again.
    $renewed = app(InvoiceGenerationService::class)->generateForService($service->fresh());
    app(InvoiceService::class)->markPaid($renewed, 'TXN-1', 'manual');
    expect($service->fresh()->next_due_date->toDateString())->toBe(now()->addDays(3)->addMonthNoOverflow()->toDateString());
    $this->travel(1)->month();
    expect(runGeneratorFor($service->client_id))->toHaveCount(4);
});
