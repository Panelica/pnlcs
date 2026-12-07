<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Product;
use App\Models\Setting;
use App\Services\InvoiceService;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Support\Facades\Mail;

/*
 * Cancelling an order closes its invoice. It used to close it only when the
 * invoice was plain unpaid or overdue: one the customer had paid part of, or
 * had filed a transfer notification for, stayed open and kept being chased
 * for an order that no longer existed.
 */

function openOrder(): array
{
    $client = Client::factory()->create(['tax_exempt' => true, 'credit' => 0]);
    $product = Product::factory()->create(['tax' => false, 'auto_setup' => 'payment']);
    $order = app(OrderService::class)->processOrder($client, [
        ['type' => 'service', 'product_id' => $product->id, 'domain' => 'example.com', 'amount' => 100, 'billing_cycle' => 'Monthly'],
    ], 'banktransfer');

    return [$order, $client];
}

test('cancelling an order closes an invoice the customer had paid part of, and returns that part', function () {
    [$order, $client] = openOrder();
    app(PaymentService::class)->applyPayment($order->invoice, 'banktransfer', 'tx-part', 30.0);
    expect($order->invoice->fresh()->status)->toBe('partially_paid');

    app(OrderService::class)->cancelOrder($order->fresh());

    expect($order->invoice->fresh()->status)->toBe('cancelled')
        ->and((float) $client->fresh()->credit)->toBe(30.0);
});

test('cancelling an order closes an invoice awaiting transfer approval', function () {
    [$order] = openOrder();
    $order->invoice->update(['status' => 'payment_pending']);

    app(OrderService::class)->cancelOrder($order->fresh());

    expect($order->invoice->fresh()->status)->toBe('cancelled');
});

test('holding an order as fraud closes a partially paid invoice the same way', function () {
    [$order, $client] = openOrder();
    app(PaymentService::class)->applyPayment($order->invoice, 'banktransfer', 'tx-part2', 30.0);

    app(OrderService::class)->markFraud($order->fresh());

    expect($order->invoice->fresh()->status)->toBe('cancelled')
        ->and((float) $client->fresh()->credit)->toBe(30.0);
});

test('a paid invoice is never cancelled by an order cancellation', function () {
    [$order] = openOrder();
    app(InvoiceService::class)->markPaid($order->invoice, 'tx-full', 'banktransfer');

    app(OrderService::class)->cancelOrder($order->fresh());

    expect($order->invoice->fresh()->status)->toBe('paid');
});

/*
 * An order paid in full and then cancelled: its invoice stays paid, since
 * cancelling closes only an invoice not yet settled. What the customer paid
 * is owed back, and staff send it from the invoice page; they are told, and
 * the order page says so until the refund is recorded.
 */
test('cancelling a paid order tells staff what is owed back, until the invoice is refunded', function () {
    Mail::fake();
    Setting::set('Email', 'staff@example.test');
    [$order] = openOrder();
    app(PaymentService::class)->applyPayment($order->invoice, 'banktransfer', 'tx-full', 100.0);
    expect($order->invoice->fresh()->status)->toBe('paid')->and($order->fresh()->refundDue())->toBe(0.0);

    $cancelled = app(OrderService::class)->cancelOrder($order->fresh());

    expect($cancelled->refundDue())->toBe(100.0);

    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
    $this->actingAs($admin, 'admin')->get(route('admin.orders.show', $cancelled))->assertOk()
        ->assertSee(route('admin.invoices.show', $cancelled->invoice), false)
        ->assertSee(__('admin.orders.refund_due_open'));

    expect(app(PaymentService::class)->refundInvoice($cancelled->invoice->fresh(), null, ['gateway_refund' => false])['success'])->toBeTrue()
        ->and($cancelled->fresh()->refundDue())->toBe(0.0);
    $this->actingAs($admin, 'admin')->get(route('admin.orders.show', $cancelled))->assertOk()
        ->assertDontSee(__('admin.orders.refund_due_open'));
});

test('an order cancelled before it was paid owes nothing back', function () {
    Mail::fake();
    [$order] = openOrder();

    expect(app(OrderService::class)->cancelOrder($order->fresh())->refundDue())->toBe(0.0);
});
