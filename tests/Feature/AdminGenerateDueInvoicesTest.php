<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\BillableItem;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Services\InvoiceGenerationService;
use Illuminate\Support\Facades\Cache;

/*
 * "Generate due invoices now" in the admin (#562): the run the scheduler
 * starts every morning, started by staff for every client or for one. It
 * runs the same InvoiceGenerationService::generateDueInvoices(), so these
 * tests are about the button, the client filter, the summary and the lock,
 * not about billing rules.
 */

function gdDueService(?Client $client = null): Service
{
    $client ??= Client::factory()->create();
    $product = Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id]);

    return Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => $product->id,
        'status' => 'active',
        'amount' => 25.0,
        'billing_cycle' => 'Monthly',
        'next_due_date' => now()->addDays(3)->toDateString(),
        'auto_renew' => true,
        'domain' => 'due-'.uniqid().'.test',
    ]);
}

function gdHostingInvoices(Service $service): int
{
    return InvoiceItem::where('type', 'Hosting')->where('rel_id', $service->id)->count();
}

function gdAdmin(array $permissions = ['create_invoices', 'list_invoices']): Admin
{
    $role = AdminRole::factory()->create(['is_full_admin' => false, 'permissions' => $permissions]);

    return Admin::factory()->create(['role_id' => $role->id]);
}

it('bills every client that has something due and says what it created', function () {
    $a = gdDueService();
    $b = gdDueService();

    $response = $this->actingAs(gdAdmin(), 'admin')
        ->from(route('admin.invoices.index'))
        ->post(route('admin.invoices.generate-due'));

    $response->assertRedirect(route('admin.invoices.index'))->assertSessionHas('success');

    expect(gdHostingInvoices($a))->toBe(1)
        ->and(gdHostingInvoices($b))->toBe(1);

    $invoice = Invoice::whereHas('items', fn ($q) => $q->where('type', 'Hosting')->where('rel_id', $a->id))->first();
    expect(session('success'))->toContain('2')
        ->and(session('success'))->toContain('#'.($invoice->invoice_num ?? $invoice->id));
});

it('bills only the chosen client when one is given', function () {
    $mine = gdDueService();
    $other = gdDueService();
    $domain = Domain::factory()->create([
        'client_id' => $other->client_id,
        'status' => 'active',
        'next_due_date' => now()->addDays(3)->toDateString(),
        'recurring_amount' => 12.0,
    ]);
    BillableItem::create(['client_id' => $other->client_id, 'description' => 'Setup', 'amount' => 10, 'due_date' => now()->toDateString()]);

    $this->actingAs(gdAdmin(), 'admin')
        ->post(route('admin.invoices.generate-due'), ['client_id' => $mine->client_id])
        ->assertSessionHas('success');

    expect(gdHostingInvoices($mine))->toBe(1)
        ->and(gdHostingInvoices($other))->toBe(0)
        ->and(InvoiceItem::where('type', 'Domain')->where('rel_id', $domain->id)->exists())->toBeFalse()
        ->and(Invoice::where('client_id', $other->client_id)->exists())->toBeFalse();
});

it('makes for one client what the full run would have made for it', function () {
    $service = gdDueService();

    $one = app(InvoiceGenerationService::class)->generateDueInvoices($service->client_id);
    $lines = InvoiceItem::whereIn('invoice_id', $one['invoice_ids'])->get(['type', 'rel_id', 'amount', 'description'])->toArray();

    Invoice::whereIn('id', $one['invoice_ids'])->each(function (Invoice $invoice) {
        $invoice->items()->delete();
        $invoice->delete();
    });

    $all = app(InvoiceGenerationService::class)->generateDueInvoices();
    $again = InvoiceItem::whereIn('invoice_id', $all['invoice_ids'])
        ->whereHas('invoice', fn ($q) => $q->where('client_id', $service->client_id))
        ->get(['type', 'rel_id', 'amount', 'description'])->toArray();

    expect($again)->toBe($lines);
});

it('does not bill a renewal twice when pressed again', function () {
    $service = gdDueService();
    $admin = gdAdmin();

    $this->actingAs($admin, 'admin')->post(route('admin.invoices.generate-due'))->assertSessionHas('success');
    $this->actingAs($admin, 'admin')->post(route('admin.invoices.generate-due'))
        ->assertSessionHas('success', __('admin.invoices.generate_due_nothing'));

    expect(gdHostingInvoices($service))->toBe(1);
});

it('does nothing while another run holds the lock', function () {
    $service = gdDueService();
    $lock = Cache::lock(InvoiceGenerationService::RUN_LOCK, 60);
    $lock->get();

    try {
        $this->actingAs(gdAdmin(), 'admin')
            ->post(route('admin.invoices.generate-due'))
            ->assertSessionHas('warning', __('admin.invoices.generate_due_busy'));

        $this->artisan('pnlcs:generate-invoices')->assertSuccessful();
    } finally {
        $lock->release();
    }

    expect(gdHostingInvoices($service))->toBe(0);
});

it('needs the permission to create invoices', function () {
    $service = gdDueService();

    $this->actingAs(gdAdmin(['list_invoices']), 'admin')
        ->post(route('admin.invoices.generate-due'))
        ->assertForbidden();

    expect(gdHostingInvoices($service))->toBe(0);
});

it('refuses a client that does not exist', function () {
    $this->actingAs(gdAdmin(), 'admin')
        ->post(route('admin.invoices.generate-due'), ['client_id' => 999999])
        ->assertSessionHasErrors('client_id');
});

it('shows the button on the invoice list and the client invoices tab', function () {
    $service = gdDueService();
    $admin = gdAdmin(['create_invoices', 'list_invoices', 'view_clients', 'list_clients']);

    $this->actingAs($admin, 'admin')->get(route('admin.invoices.index'))
        ->assertOk()->assertSee(route('admin.invoices.generate-due'), false);

    $this->actingAs($admin, 'admin')->get(route('admin.clients.show', [$service->client, 'tab' => 'invoices']))
        ->assertOk()->assertSee(route('admin.invoices.generate-due'), false)
        ->assertSee('name="client_id" value="'.$service->client_id.'"', false);
});

it('hides the button from staff who cannot create invoices', function () {
    $this->actingAs(gdAdmin(['list_invoices']), 'admin')->get(route('admin.invoices.index'))
        ->assertOk()->assertDontSee(route('admin.invoices.generate-due'), false);
});
