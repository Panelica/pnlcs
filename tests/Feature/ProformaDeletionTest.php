<?php

use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\BillableItem;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Models\PaymentNotification;
use App\Models\Transaction;

function proformaDeleteAdmin(): Admin
{
    return Admin::factory()->create([
        'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
    ]);
}

function proformaDeleteInvoice(array $overrides = []): Invoice
{
    $client = Client::factory()->create();

    return Invoice::factory()->create(array_merge([
        'client_id' => $client->id,
        'type' => 'proforma',
        'status' => 'unpaid',
        'invoice_num' => 'PRO-DEL-1',
        'total' => 10,
    ], $overrides));
}

it('deletes a clean proforma and its items', function () {
    $invoice = proformaDeleteInvoice();
    $item = InvoiceItem::factory()->create([
        'invoice_id' => $invoice->id,
        'client_id' => $invoice->client_id,
    ]);

    $this->actingAs(proformaDeleteAdmin(), 'admin')
        ->delete(route('admin.invoices.destroy', $invoice))
        ->assertRedirect(route('admin.invoices.index'))
        ->assertSessionHas('success');

    expect(Invoice::find($invoice->id))->toBeNull()
        ->and(InvoiceItem::find($item->id))->toBeNull();
});

it('detaches linked orders and says which ones need a new invoice', function () {
    $invoice = proformaDeleteInvoice();
    $order = Order::factory()->pending()->create([
        'client_id' => $invoice->client_id,
        'invoice_id' => $invoice->id,
        'order_num' => 'ORD-DEL-1',
    ]);

    $response = $this->actingAs(proformaDeleteAdmin(), 'admin')
        ->delete(route('admin.invoices.destroy', $invoice));

    $response->assertRedirect(route('admin.invoices.index'))->assertSessionHas('success');

    expect($order->fresh()->invoice_id)->toBeNull()
        ->and($order->fresh()->status)->toBe('pending')
        ->and(session('success'))->toContain('ORD-DEL-1')
        ->and(session('success'))->toContain('new invoice')
        ->and(Invoice::find($invoice->id))->toBeNull()
        ->and(ActivityLog::where('client_id', $invoice->client_id)->where('description', 'like', '%ORD-DEL-1%')->exists())->toBeTrue();
});

it('refuses to delete a VAT invoice', function () {
    $invoice = proformaDeleteInvoice(['type' => 'vat']);

    $this->actingAs(proformaDeleteAdmin(), 'admin')
        ->from(route('admin.invoices.show', $invoice))
        ->delete(route('admin.invoices.destroy', $invoice))
        ->assertRedirect(route('admin.invoices.show', $invoice))
        ->assertSessionHas('error');

    expect(Invoice::find($invoice->id))->not->toBeNull();
});

it('refuses to delete a paid proforma', function () {
    $invoice = proformaDeleteInvoice(['status' => 'paid']);
    $admin = proformaDeleteAdmin();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.invoices.show', $invoice))
        ->assertOk()
        ->assertSee('disabled title="'.e(__('admin.invoices.delete_proforma_blocked')).'"', false);

    $this->actingAs($admin, 'admin')
        ->from(route('admin.invoices.show', $invoice))
        ->delete(route('admin.invoices.destroy', $invoice))
        ->assertSessionHas('error');

    expect(Invoice::find($invoice->id))->not->toBeNull();
});

it('refuses to delete a proforma that has a payment', function () {
    $invoice = proformaDeleteInvoice();
    Transaction::factory()->create([
        'client_id' => $invoice->client_id,
        'invoice_id' => $invoice->id,
    ]);

    $this->actingAs(proformaDeleteAdmin(), 'admin')
        ->from(route('admin.invoices.show', $invoice))
        ->delete(route('admin.invoices.destroy', $invoice))
        ->assertSessionHas('error');

    expect(Invoice::find($invoice->id))->not->toBeNull();
});

it('refuses to delete a proforma replaced by a VAT invoice', function () {
    $invoice = proformaDeleteInvoice();
    Invoice::factory()->create([
        'client_id' => $invoice->client_id,
        'type' => 'vat',
        'status' => 'paid',
        'source_invoice_id' => $invoice->id,
    ]);

    $this->actingAs(proformaDeleteAdmin(), 'admin')
        ->from(route('admin.invoices.show', $invoice))
        ->delete(route('admin.invoices.destroy', $invoice))
        ->assertSessionHas('error');

    expect(Invoice::find($invoice->id))->not->toBeNull();
});

it('refuses to delete a proforma with a payment notification', function () {
    $invoice = proformaDeleteInvoice();
    PaymentNotification::create([
        'invoice_id' => $invoice->id,
        'client_id' => $invoice->client_id,
        'sender_name' => 'Customer',
        'amount' => 10,
        'transfer_date' => now()->toDateString(),
        'status' => 'pending',
    ]);

    $this->actingAs(proformaDeleteAdmin(), 'admin')
        ->from(route('admin.invoices.show', $invoice))
        ->delete(route('admin.invoices.destroy', $invoice))
        ->assertSessionHas('error');

    expect(Invoice::find($invoice->id))->not->toBeNull();
});

it('refuses to delete a proforma carrying a billable item', function () {
    $invoice = proformaDeleteInvoice();
    BillableItem::create([
        'client_id' => $invoice->client_id,
        'description' => 'Manual charge',
        'amount' => 10,
        'invoice_id' => $invoice->id,
    ]);

    $this->actingAs(proformaDeleteAdmin(), 'admin')
        ->from(route('admin.invoices.show', $invoice))
        ->delete(route('admin.invoices.destroy', $invoice))
        ->assertSessionHas('error');

    expect(Invoice::find($invoice->id))->not->toBeNull();
});

it('shows delete only for a deletable proforma and warns about detached orders', function () {
    $invoice = proformaDeleteInvoice();
    $order = Order::factory()->pending()->create([
        'client_id' => $invoice->client_id,
        'invoice_id' => $invoice->id,
        'order_num' => 'ORD-DEL-2',
    ]);

    $this->actingAs(proformaDeleteAdmin(), 'admin')
        ->get(route('admin.invoices.show', $invoice))
        ->assertOk()
        ->assertSee(route('admin.invoices.destroy', $invoice), false)
        ->assertSee('ORD-DEL-2', false)
        ->assertSee(e(__('admin.invoices.delete_proforma')), false);

    $vat = proformaDeleteInvoice(['type' => 'vat']);

    $this->actingAs(proformaDeleteAdmin(), 'admin')
        ->get(route('admin.invoices.show', $vat))
        ->assertOk()
        ->assertDontSee('action="'.route('admin.invoices.destroy', $vat).'"', false);
});

it('protects proforma deletion with the manage_invoices permission', function () {
    $invoice = proformaDeleteInvoice();
    $admin = Admin::factory()->create([
        'role_id' => AdminRole::factory()->create([
            'name' => 'Invoice viewer '.uniqid(),
            'permissions' => ['list_invoices', 'view_invoices'],
        ])->id,
    ]);

    $this->actingAs($admin, 'admin')
        ->delete(route('admin.invoices.destroy', $invoice))
        ->assertForbidden();

    expect(Invoice::find($invoice->id))->not->toBeNull();
});
