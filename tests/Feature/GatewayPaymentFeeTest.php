<?php

use App\Enums\InvoiceStatus;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\GatewaySettings;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\PaymentFeeService;
use App\Services\PaymentService;

/*
 * A gateway's payment fee (#522, the half the display name left open).
 *
 * Agreed in the issue: a fixed fee, a percentage fee or both, per gateway; a
 * line of its own on the invoice, priced when the customer picks the gateway
 * and replaced when they pick another; on the amount being paid, so account
 * credit carries none; kept on a refund unless the gateway is set to refund
 * it; an empty fee changes nothing.
 */

function feeGateway(string $gateway, array $settings = []): void
{
    $settings = ['active' => '1'] + $settings;
    if ($gateway === 'paypal') {
        $settings += ['client_id' => 'id', 'client_secret' => 'secret'];
    }

    foreach ($settings as $key => $value) {
        GatewaySettings::updateOrCreate(['gateway' => $gateway, 'setting' => $key], ['value' => (string) $value]);
    }

    app()->forgetInstance('pnlcs.payment_fee_terms');
}

/** @return array{0: User, 1: Client, 2: Invoice} */
function feeInvoice(float $amount = 100.0, string $method = 'banktransfer', array $client = []): array
{
    $client = Client::factory()->create(array_merge(['tax_exempt' => true, 'credit' => 0], $client));
    $user = User::factory()->create();
    $client->users()->attach($user->id, ['owner' => true]);

    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['type' => 'Hosting', 'rel_id' => 0, 'description' => 'A month of hosting', 'amount' => $amount, 'taxed' => false],
    ], ['due_date' => now()->addDays(7)->toDateString(), 'payment_method' => $method]);

    return [$user, $client, $invoice->fresh()];
}

function feeProduct(): \App\Models\Product
{
    $product = \App\Models\Product::factory()->create([
        'group_id' => \App\Models\ProductGroup::factory()->create()->id,
        'server_type' => '', 'type' => 'other', 'hidden' => false, 'retired' => false,
    ]);

    \App\Models\Pricing::create([
        'type' => 'product',
        'currency_id' => \App\Models\Currency::getDefault()?->id ?? \App\Models\Currency::factory()->create()->id,
        'rel_id' => $product->id,
        'monthly' => 10,
    ]);

    return $product;
}

function feeLines(Invoice $invoice)
{
    return InvoiceItem::where('invoice_id', $invoice->id)->where('type', PaymentFeeService::ITEM_TYPE)->get();
}

test('without a fee nothing is added', function () {
    feeGateway('banktransfer');
    [$user, , $invoice] = feeInvoice();

    $this->actingAs($user)->get(route('client.invoices.show', $invoice))->assertOk();

    expect(feeLines($invoice))->toHaveCount(0)
        ->and((float) $invoice->fresh()->total)->toBe(100.0);
});

test('the invoice carries the fee of the method it opens with', function () {
    feeGateway('banktransfer', ['payment_fee_fixed' => '1.50', 'payment_fee_percent' => '2']);
    [$user, , $invoice] = feeInvoice();

    $this->actingAs($user)->get(route('client.invoices.show', $invoice))
        ->assertOk()
        ->assertSee(__('client.invoices.payment_fee_line', ['gateway' => payment_method_label('banktransfer')]));

    // 1.50 + 2% of 100
    expect(feeLines($invoice))->toHaveCount(1)
        ->and((float) feeLines($invoice)->first()->amount)->toBe(3.5)
        ->and((float) $invoice->fresh()->total)->toBe(103.5);

    // Opening the page again does not add it twice.
    $this->actingAs($user)->get(route('client.invoices.show', $invoice))->assertOk();
    expect(feeLines($invoice))->toHaveCount(1);
});

test('another method shows its fee first and replaces the line when picked', function () {
    feeGateway('banktransfer', ['payment_fee_fixed' => '1']);
    feeGateway('paypal', ['payment_fee_percent' => '4']);
    [$user, , $invoice] = feeInvoice();

    $this->actingAs($user)->get(route('client.invoices.show', $invoice))
        ->assertOk()
        ->assertSee(route('client.invoices.payment-method', $invoice), false)
        ->assertSee(__('client.invoices.payment_fee_quote', [
            'fee' => invoice_money_fmt(4.0, $invoice), 'total' => invoice_money_fmt(104.0, $invoice),
        ]), false);

    $this->actingAs($user)->post(route('client.invoices.payment-method', $invoice), ['gateway' => 'paypal'])
        ->assertRedirect(route('client.invoices.show', $invoice));

    $invoice->refresh();
    expect($invoice->payment_method)->toBe('paypal')
        ->and(feeLines($invoice))->toHaveCount(1)
        ->and((float) feeLines($invoice)->first()->amount)->toBe(4.0)
        ->and((float) $invoice->total)->toBe(104.0);
});

test('a method that is not offered cannot be picked', function () {
    feeGateway('banktransfer', ['payment_fee_fixed' => '1']);
    [$user, , $invoice] = feeInvoice();

    $this->actingAs($user)->post(route('client.invoices.payment-method', $invoice), ['gateway' => 'stripe'])
        ->assertSessionHasErrors('gateway');
});

test('another customer cannot reprice an invoice', function () {
    feeGateway('banktransfer', ['payment_fee_fixed' => '1']);
    [, , $invoice] = feeInvoice();
    [$stranger] = feeInvoice();

    $this->actingAs($stranger)->post(route('client.invoices.payment-method', $invoice), ['gateway' => 'banktransfer'])
        ->assertForbidden();
    expect(feeLines($invoice))->toHaveCount(0);
});

test('account credit carries no fee, and the rest is priced on what is left', function () {
    feeGateway('banktransfer', ['payment_fee_percent' => '10']);
    [, $client, $invoice] = feeInvoice();
    app(PaymentFeeService::class)->price($invoice, 'banktransfer');
    expect((float) $invoice->fresh()->total)->toBe(110.0);

    $client->update(['credit' => 40]);
    app(InvoiceService::class)->applyCredit($invoice->fresh(), 40);

    // 60 left, 10% of it
    $invoice->refresh();
    expect(feeLines($invoice))->toHaveCount(1)
        ->and((float) feeLines($invoice)->first()->amount)->toBe(6.0)
        ->and(app(PaymentService::class)->balance($invoice))->toBe(66.0);
});

test('an invoice paid wholly from credit has no fee', function () {
    feeGateway('banktransfer', ['payment_fee_percent' => '10']);
    [, $client, $invoice] = feeInvoice();
    app(PaymentFeeService::class)->price($invoice, 'banktransfer');

    $client->update(['credit' => 500]);
    app(InvoiceService::class)->applyCredit($invoice->fresh(), 500);

    $invoice->refresh();
    expect($invoice->status)->toBe(InvoiceStatus::Paid->value)
        ->and(feeLines($invoice))->toHaveCount(0)
        ->and((float) $client->fresh()->credit)->toBe(400.0);
});

test('a payment with the priced method settles the fee line', function () {
    feeGateway('banktransfer', ['payment_fee_fixed' => '5']);
    [, , $invoice] = feeInvoice();
    app(PaymentFeeService::class)->price($invoice, 'banktransfer');

    app(PaymentService::class)->applyPayment($invoice->fresh(), 'banktransfer', 'BT-FEE-1');

    $invoice->refresh();
    $payment = Transaction::where('invoice_id', $invoice->id)->firstOrFail();
    expect($invoice->status)->toBe(InvoiceStatus::Paid->value)
        ->and((float) $payment->amount_in)->toBe(105.0)
        ->and((int) feeLines($invoice)->first()->rel_id)->toBe($payment->id);
});

test('money arriving by another method is not charged the fee it was never shown', function () {
    feeGateway('banktransfer', ['payment_fee_fixed' => '5']);
    feeGateway('paypal', ['payment_fee_fixed' => '3']);
    [, , $invoice] = feeInvoice(100.0, 'paypal');
    app(PaymentFeeService::class)->price($invoice, 'paypal');
    expect((float) $invoice->fresh()->total)->toBe(103.0);

    app(PaymentService::class)->applyPayment($invoice->fresh(), 'banktransfer', 'BT-FEE-2', 100.0);

    $invoice->refresh();
    expect($invoice->status)->toBe(InvoiceStatus::Paid->value)
        ->and(feeLines($invoice))->toHaveCount(0)
        ->and((float) $invoice->total)->toBe(100.0);
});

test('a refund keeps the fee unless the gateway refunds it', function (string $refundFee, float $refundable, string $status) {
    feeGateway('banktransfer', ['payment_fee_fixed' => '5', 'payment_fee_refund' => $refundFee]);
    [, , $invoice] = feeInvoice();
    app(PaymentFeeService::class)->price($invoice, 'banktransfer');
    app(PaymentService::class)->applyPayment($invoice->fresh(), 'banktransfer', 'BT-FEE-3');

    $result = app(PaymentService::class)->refundInvoice($invoice->fresh(), null, ['gateway_refund' => false]);

    expect($result['success'])->toBeTrue()
        ->and($result['amount'])->toBe($refundable)
        ->and($invoice->fresh()->status)->toBe($status);

    // Nothing more can be refunded.
    expect(app(PaymentService::class)->refundInvoice($invoice->fresh(), 1.0, ['gateway_refund' => false])['success'])->toBeFalse();
})->with([
    'kept by default' => ['0', 100.0, InvoiceStatus::Refunded->value],
    'refunded when set' => ['1', 105.0, InvoiceStatus::Refunded->value],
]);

test('the fee line takes the tax the invoice lines carry', function () {
    feeGateway('banktransfer', ['payment_fee_fixed' => '10']);
    [, $client, ] = feeInvoice(100.0, 'banktransfer', ['tax_exempt' => false]);
    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['type' => 'Hosting', 'rel_id' => 0, 'description' => 'Hosting', 'amount' => 100, 'tax_rate' => 20, 'tax_label' => 'VAT'],
    ], ['due_date' => now()->addDays(7)->toDateString(), 'payment_method' => 'banktransfer']);
    $before = (float) $invoice->fresh()->total;

    app(PaymentFeeService::class)->price($invoice->fresh(), 'banktransfer');

    $line = feeLines($invoice)->first();
    expect((float) $line->tax_rate)->toBe(20.0)
        ->and((float) $line->tax_rate)->toBe((float) InvoiceItem::where('invoice_id', $invoice->id)->where('type', 'Hosting')->value('tax_rate'))
        ->and($line->tax_label)->toBe(InvoiceItem::where('invoice_id', $invoice->id)->where('type', 'Hosting')->value('tax_label'))
        ->and(round((float) $invoice->fresh()->total - $before, 2))->toBe(app(PaymentFeeService::class)->grossOf($invoice->fresh(), $line));
});

test('a payment for several invoices carries no fee of its own', function () {
    feeGateway('banktransfer', ['payment_fee_fixed' => '5']);
    [, , $invoice] = feeInvoice();
    $invoice->update(['type' => \App\Services\MassPaymentService::TYPE]);

    app(PaymentFeeService::class)->price($invoice->fresh(), 'banktransfer');

    expect(feeLines($invoice))->toHaveCount(0);
});

test('the fee is set on the gateway card, and a bad value is refused', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->post(route('admin.config.gateways.settings.update', 'banktransfer'), [
        'active' => '1',
        'settings' => ['payment_fee_fixed' => '2.5', 'payment_fee_percent' => '3', 'payment_fee_refund' => '1'],
    ])->assertSessionHasNoErrors();

    expect(app(PaymentFeeService::class)->terms('banktransfer'))->toBe(['fixed' => 2.5, 'percent' => 3.0, 'refund' => true]);

    $this->actingAs($admin, 'admin')->post(route('admin.config.gateways.settings.update', 'banktransfer'), [
        'active' => '1',
        'settings' => ['payment_fee_percent' => '150'],
    ])->assertSessionHasErrors('settings.payment_fee_percent');

    $this->actingAs($admin, 'admin')->get(route('admin.config.gateways'))
        ->assertOk()->assertSee('name="settings[payment_fee_fixed]"', false);
});

test('checkout shows each method\'s fee and puts the chosen one on the order invoice', function () {
    feeGateway('banktransfer', ['payment_fee_fixed' => '2']);
    $client = Client::factory()->create(['tax_exempt' => true, 'credit' => 0]);
    $user = User::factory()->create();
    $client->users()->attach($user->id, ['owner' => true]);

    $this->actingAs($user);
    $this->post(route('client.cart.add'), ['product_id' => feeProduct()->id, 'billing_cycle' => 'monthly']);

    $this->get(route('client.cart.checkout'))->assertOk()
        ->assertSee(__('client.checkout.payment_fee', ['fee' => display_money_fmt(2.0), 'total' => display_money_fmt(12.0)]), false);

    $this->post(route('client.cart.process'), ['payment_method' => 'banktransfer', 'terms' => '1'])->assertSessionHasNoErrors();

    $invoice = Invoice::where('client_id', $client->id)->latest('id')->firstOrFail();
    expect(feeLines($invoice))->toHaveCount(1)
        ->and((float) $invoice->total)->toBe(12.0);
});
