<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\GatewaySettings;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ProformaService;

/*
 * The proforma scheme limited to new purchases (ProformaOrdersOnly).
 *
 * With the scheme on, every request for payment was a proforma: renewals
 * too, for customers used to receiving the invoice before they pay. Limited
 * to orders, an order called off before it is paid still leaves no VAT
 * invoice behind, and everything else is invoiced at once as before.
 */

function pooOrder(): Order
{
    $client = Client::factory()->create(['tax_exempt' => true, 'credit' => 0]);
    $product = Product::factory()->create(['tax' => false, 'auto_setup' => 'payment', 'server_type' => null]);

    return app(OrderService::class)->processOrder($client, [
        ['type' => 'service', 'product_id' => $product->id, 'amount' => 100, 'billing_cycle' => 'Monthly'],
    ], 'banktransfer');
}

test('limited to orders, an order raises a proforma and a renewal a VAT invoice', function () {
    Setting::set('ProformaEnabled', '1', 'general');
    Setting::set('ProformaOrdersOnly', '1', 'general');
    $invoices = app(InvoiceService::class);

    $order = pooOrder();
    $renewal = $invoices->createInvoice($order->client, [['type' => 'Hosting', 'description' => 'Renewal', 'amount' => 100]]);

    expect($order->invoice->type)->toBe('proforma')
        ->and($renewal->type)->toBe('vat')
        ->and($invoices->defaultType())->toBe('vat')
        ->and($invoices->orderType())->toBe('proforma');

    // Paid, the order's proforma becomes a VAT invoice as under the full
    // scheme. Asked of the service itself: the hook that does it on payment
    // is loaded once per process, so only the first test of a run has it.
    app(PaymentService::class)->applyPayment($order->invoice, 'banktransfer', 'tx-poo', 100.0);
    $vat = app(ProformaService::class)->issueVatInvoice($order->invoice->fresh());
    expect($vat?->type)->toBe('vat')->and($vat->source_invoice_id)->toBe($order->invoice_id);
});

test('without the limit every document is a proforma, and with the scheme off none is', function () {
    Setting::set('ProformaEnabled', '1', 'general');
    $invoices = app(InvoiceService::class);
    $order = pooOrder();

    expect($order->invoice->type)->toBe('proforma')
        ->and($invoices->createInvoice($order->client, [['type' => 'Hosting', 'description' => 'Renewal', 'amount' => 100]])->type)->toBe('proforma');

    Setting::set('ProformaEnabled', '0', 'general');
    Setting::set('ProformaOrdersOnly', '1', 'general');
    expect(pooOrder()->invoice->type)->toBe('vat');
});

test('a top-up raises a proforma when the scheme is limited to orders', function () {
    Setting::set('ProformaEnabled', '1', 'general');
    Setting::set('ProformaOrdersOnly', '1', 'general');
    GatewaySettings::updateOrCreate(['gateway' => 'banktransfer', 'setting' => 'active'], ['value' => '1']);
    $client = Client::factory()->create();
    $user = User::factory()->create();
    $user->clients()->attach($client->id);

    $this->actingAs($user)->post(route('client.funds.store'), ['amount' => 25, 'payment_method' => 'banktransfer'])->assertRedirect();

    $topUp = Invoice::where('client_id', $client->id)->latest('id')->firstOrFail();
    expect($topUp->type)->toBe('proforma')
        ->and($topUp->invoice_num)->toStartWith('PRO-');
});

test('the limit is saved from General Settings and shown in the form', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['ProformaEnabled' => '1', 'ProformaOrdersOnly' => '1'])->assertSessionHasNoErrors();
    expect(Setting::get('ProformaOrdersOnly'))->toBe('1');

    $this->actingAs($admin, 'admin')->get(route('admin.settings.general'))->assertOk()
        ->assertSee('name="ProformaOrdersOnly"', false)
        ->assertSee(__('admin.settings.proforma_orders_only'));
});
