<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\Setting;
use App\Services\InvoiceGenerationService;
use App\Services\PaymentService;
use Illuminate\Support\Facades\Mail;

/*
 * #564. Admin > Invoices > Create could only take typed lines, created as
 * type Other: paying such an invoice renewed nothing and the due date had to
 * be moved by hand. Staff can now tick the client's services, addons and
 * domains; their lines are the renewal run's own, so a hand-made invoice and
 * a renewal invoice price and renew an item the same way.
 */

beforeEach(fn () => Mail::fake());

function asiAdmin(?array $permissions = null): Admin
{
    $role = $permissions === null
        ? AdminRole::factory()->fullAdmin()->create()
        : AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => $permissions]);

    return Admin::factory()->create(['role_id' => $role->id]);
}

/** A client with one of each, all due inside the renewal window. */
function asiSetup(): array
{
    $client = Client::factory()->create(['tax_exempt' => true]);
    $product = Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id, 'name' => 'Web Hosting', 'tax' => false]);
    $service = Service::factory()->create([
        'client_id' => $client->id, 'product_id' => $product->id, 'status' => 'active', 'auto_renew' => true,
        'billing_cycle' => 'Monthly', 'amount' => 10, 'next_due_date' => now()->addDays(3)->toDateString(), 'domain' => 'example.test',
    ]);
    $addon = ServiceAddon::create([
        'service_id' => $service->id, 'client_id' => $client->id, 'status' => 'active',
        'amount' => 2.5, 'billing_cycle' => 'Monthly', 'next_due_date' => now()->addDays(4),
    ]);
    $domain = Domain::factory()->create([
        'client_id' => $client->id, 'status' => 'active', 'registration_period' => 1,
        'next_due_date' => now()->addDays(5), 'expiry_date' => now()->addDays(5),
        'recurring_amount' => 12, 'payment_method' => 'banktransfer',
    ]);

    return [$client, $service, $addon, $domain];
}

function asiPost($test, Client $client, array $extra = [])
{
    return $test->post(route('admin.invoices.store'), array_merge([
        'client_id' => $client->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'payment_method' => 'banktransfer',
    ], $extra));
}

/** The lines of an invoice, as the fields that decide what paying it does. */
function asiLines(Invoice $invoice): array
{
    return InvoiceItem::where('invoice_id', $invoice->id)->orderBy('type')->orderBy('rel_id')->get()
        ->map(fn ($i) => [$i->type, (int) $i->rel_id, $i->description, (float) $i->amount, (bool) $i->taxed, $i->due_date?->toDateString()])
        ->all();
}

test('chosen items get exactly the lines the renewal run gives them', function () {
    [$client, $service, $addon, $domain] = asiSetup();

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client, [
        'services' => [$service->id], 'addons' => [$addon->id], 'domains' => [$domain->id],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $manual = Invoice::where('client_id', $client->id)->latest('id')->firstOrFail();
    $manualLines = asiLines($manual);

    // The same items, billed by the nightly run instead.
    $manual->items()->delete();
    $manual->delete();
    app(InvoiceGenerationService::class)->generateDueInvoices();
    $renewal = Invoice::where('client_id', $client->id)->latest('id')->firstOrFail();

    expect($manualLines)->toHaveCount(3)
        ->and($manualLines)->toBe(asiLines($renewal))
        ->and(collect($manualLines)->pluck(0)->sort()->values()->all())->toBe(['Addon', 'Domain', 'Hosting'])
        ->and((float) $manual->total)->toBe((float) $renewal->total);
});

test('the invoice takes the dates, gateway and notes from the form', function () {
    [$client, $service] = asiSetup();

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client, ['services' => [$service->id], 'notes' => 'Billed early on request'])
        ->assertSessionHasNoErrors();

    $invoice = Invoice::where('client_id', $client->id)->latest('id')->firstOrFail();

    expect($invoice->due_date->toDateString())->toBe(now()->addDays(7)->toDateString())
        ->and($invoice->payment_method)->toBe('banktransfer')
        ->and($invoice->notes)->toBe('Billed early on request');
});

test('paying the invoice moves each item on as a renewal does', function () {
    [$client, $service, $addon, $domain] = asiSetup();
    $serviceDue = $service->next_due_date->copy();
    $addonDue = $addon->next_due_date->copy();
    $domainExpiry = $domain->expiry_date->copy();

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client, [
        'services' => [$service->id], 'addons' => [$addon->id], 'domains' => [$domain->id],
    ])->assertSessionHasNoErrors();
    $invoice = Invoice::where('client_id', $client->id)->latest('id')->firstOrFail();

    app(PaymentService::class)->applyPayment($invoice, 'banktransfer', 'TXN-564', (float) $invoice->total);

    expect($service->fresh()->next_due_date->toDateString())->toBe($serviceDue->addMonthNoOverflow()->toDateString())
        ->and($addon->fresh()->next_due_date->toDateString())->toBe($addonDue->addMonthNoOverflow()->toDateString())
        ->and($domain->fresh()->next_due_date->toDateString())->toBe($domainExpiry->addYear()->toDateString());
});

test('typed lines and chosen items go on one invoice', function () {
    [$client, $service, , $domain] = asiSetup();

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client, [
        'services' => [$service->id],
        'domains' => [$domain->id],
        'items' => [['description' => 'Migration work', 'qty' => 2, 'amount' => 15]],
    ])->assertSessionHasNoErrors();

    $invoices = Invoice::where('client_id', $client->id)->get();
    $types = InvoiceItem::where('invoice_id', $invoices->first()->id)->pluck('type')->sort()->values()->all();

    expect($invoices)->toHaveCount(1)
        ->and($types)->toBe(['Domain', 'Hosting', 'Other'])
        ->and((float) $invoices->first()->total)->toBe(10.0 + 12.0 + 30.0);
});

test('typed lines alone still make an invoice as before', function () {
    [$client] = asiSetup();

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client, [
        'items' => [['description' => 'Consulting', 'amount' => 40]],
    ])->assertSessionHasNoErrors();

    $invoice = Invoice::where('client_id', $client->id)->latest('id')->firstOrFail();

    expect(asiLines($invoice))->toHaveCount(1)
        ->and(asiLines($invoice)[0][0])->toBe('Other');
});

test('an invoice with neither typed lines nor chosen items is refused', function () {
    [$client] = asiSetup();

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client)->assertSessionHasErrors('items');

    expect(Invoice::where('client_id', $client->id)->count())->toBe(0);
});

test('an item already on an open invoice is refused, not billed twice', function () {
    [$client, $service] = asiSetup();
    app(InvoiceGenerationService::class)->generateForService($service);
    $open = Invoice::where('client_id', $client->id)->firstOrFail();

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client, ['services' => [$service->id]])
        ->assertSessionHasErrors('services');

    expect(Invoice::where('client_id', $client->id)->count())->toBe(1)
        ->and(session('errors')->first('services'))->toContain((string) $open->invoice_num);

    // Once that invoice is cancelled the service can be billed again: the
    // case of a renewal invoice cancelled by mistake.
    $open->update(['status' => 'cancelled']);

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client, ['services' => [$service->id]])
        ->assertSessionHasNoErrors();

    expect(Invoice::where('client_id', $client->id)->count())->toBe(2);
});

test('another client\'s items are refused', function () {
    [$client] = asiSetup();
    [, $otherService, $otherAddon, $otherDomain] = asiSetup();

    foreach (['services' => $otherService, 'addons' => $otherAddon, 'domains' => $otherDomain] as $kind => $item) {
        asiPost($this->actingAs(asiAdmin(), 'admin'), $client, [$kind => [$item->id]])
            ->assertSessionHasErrors($kind);
    }

    expect(Invoice::count())->toBe(0);
});

test('an item with nothing to renew is refused', function () {
    [$client, $service, , $domain] = asiSetup();
    $service->update(['status' => 'terminated']);
    $domain->update(['recurring_amount' => 0]);

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client, ['services' => [$service->id], 'domains' => [$domain->id]])
        ->assertSessionHasErrors(['services', 'domains']);

    expect(Invoice::count())->toBe(0);
});

test('the picker lists the client\'s items with the line and amount the invoice will carry', function () {
    [$client, $service, $addon, $domain] = asiSetup();
    asiSetup(); // someone else's, which must not show

    $json = $this->actingAs(asiAdmin(), 'admin')
        ->getJson(route('admin.invoices.client-items', $client))
        ->assertOk()
        ->json();

    $lines = app(InvoiceGenerationService::class)->renewalLines($client->fresh(), [$service->fresh()]);

    expect(collect($json['services'])->pluck('id')->all())->toBe([$service->id])
        ->and(collect($json['addons'])->pluck('id')->all())->toBe([$addon->id])
        ->and(collect($json['domains'])->pluck('id')->all())->toBe([$domain->id])
        ->and($json['services'][0]['description'])->toBe($lines[0]['description'])
        ->and($json['services'][0]['amount'])->toEqual(10)
        ->and($json['services'][0]['open_invoice'])->toBeNull();
});

test('the picker shows the open invoice an item is already on', function () {
    [$client, $service] = asiSetup();
    app(InvoiceGenerationService::class)->generateForService($service);
    $open = Invoice::where('client_id', $client->id)->firstOrFail();

    $json = $this->actingAs(asiAdmin(), 'admin')
        ->getJson(route('admin.invoices.client-items', $client))
        ->json();

    expect($json['services'][0]['open_invoice'])->toBe((string) $open->invoice_num);
});

// A draft has no number yet. Its empty name read as "not on an invoice": the
// form left the item tickable and the refusal named invoice "#".
test('an item on a draft invoice is shown as taken and refused by that invoice\'s id', function () {
    Setting::set('InvoiceGenerateAsDraft', '1');
    [$client, $service] = asiSetup();
    app(InvoiceGenerationService::class)->generateForService($service);
    $draft = Invoice::where('client_id', $client->id)->firstOrFail();
    expect($draft->status->value ?? $draft->status)->toBe('draft')
        ->and($draft->invoice_num)->toBeEmpty();

    $json = $this->actingAs(asiAdmin(), 'admin')
        ->getJson(route('admin.invoices.client-items', $client))
        ->json();
    expect($json['services'][0]['open_invoice'])->toBe((string) $draft->id);

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client, ['services' => [$service->id]])
        ->assertSessionHasErrors('services');
    expect(session('errors')->first('services'))->toContain('#'.$draft->id.'.')
        ->and(Invoice::where('client_id', $client->id)->count())->toBe(1);
});

test('the picker and the store need the right to create invoices', function () {
    [$client, $service] = asiSetup();
    $viewer = asiAdmin(['list_invoices', 'view_invoices', 'list_clients', 'view_clients']);

    $this->actingAs($viewer, 'admin')
        ->get(route('admin.invoices.client-items', $client))
        ->assertForbidden();

    asiPost($this->actingAs($viewer, 'admin'), $client, ['services' => [$service->id]])->assertForbidden();

    expect(Invoice::count())->toBe(0);

    $creator = asiAdmin(['create_invoices']);
    $this->actingAs($creator, 'admin')
        ->getJson(route('admin.invoices.client-items', $client))
        ->assertOk();
});

test('the create screen offers the picker and ticks items passed to it', function () {
    [$client, $service] = asiSetup();

    $this->actingAs(asiAdmin(), 'admin')
        ->get(route('admin.invoices.create', ['client_id' => $client->id, 'services' => [$service->id]]))
        ->assertOk()
        ->assertSee(__('admin.invoices.client_items'))
        ->assertSee('name="services[]"', false)
        ->assertSee('"services":['.$service->id.']', false);
});

test('the client page offers to invoice ticked services and domains, to those who may', function () {
    [$client, $service, , $domain] = asiSetup();

    $this->actingAs(asiAdmin(), 'admin')
        ->get(route('admin.clients.show', ['client' => $client, 'tab' => 'services']))
        ->assertOk()
        ->assertSee('name="services[]" value="'.$service->id.'"', false)
        ->assertSee(__('admin.invoices.invoice_selected_items'));

    $this->actingAs(asiAdmin(), 'admin')
        ->get(route('admin.clients.show', ['client' => $client, 'tab' => 'domains']))
        ->assertOk()
        ->assertSee('name="domains[]" value="'.$domain->id.'"', false);

    $this->actingAs(asiAdmin(['list_clients', 'view_clients']), 'admin')
        ->get(route('admin.clients.show', ['client' => $client, 'tab' => 'services']))
        ->assertOk()
        ->assertDontSee('name="services[]"', false);
});

test('an invoice raised by hand is issued even when the run makes drafts', function () {
    Setting::set('InvoiceGenerateAsDraft', '1');
    [$client, $service] = asiSetup();

    asiPost($this->actingAs(asiAdmin(), 'admin'), $client, ['services' => [$service->id]])
        ->assertSessionHasNoErrors();

    $invoice = Invoice::where('client_id', $client->id)->latest('id')->firstOrFail();
    expect($invoice->status)->not->toBe('draft')
        ->and($invoice->invoice_num)->not->toBeEmpty();
});
