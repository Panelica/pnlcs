<?php

use App\Contracts\GatewayModuleInterface;
use App\Contracts\TokenizableGatewayInterface;
use App\Enums\InvoiceStatus;
use App\Models\Client;
use App\Models\Domain;
use App\Models\GatewaySettings;
use App\Models\Invoice;
use App\Models\InvoiceChargeAttempt;
use App\Models\InvoiceItem;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\AutoChargeService;
use App\Services\Module\ModuleRegistry;
use App\Services\OrderService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * A customer who ordered a new domain was offered their stored card on its
 * invoice, and the click answered "This card cannot be used for this invoice".
 * What an order buys is 'pending' until it is paid, and the automatic charger
 * takes anything but an active domain or service for one the customer has
 * ended. That rule protects people who are charged unattended; a customer who
 * presses the button is there, and has asked to pay.
 */

beforeEach(function () {
    Sleep::fake();
    Http::fake();

    $this->charges = new ArrayObject;
    $fake = Mockery::mock(GatewayModuleInterface::class.', '.TokenizableGatewayInterface::class);
    $fake->shouldReceive('getModuleName')->andReturn('fake');
    $fake->shouldReceive('isTokenised')->andReturn(true);
    $fake->shouldReceive('getConfigFields')->andReturn([]);
    $fake->shouldReceive('getPaymentForm')->andReturn('<div>card form</div>');
    $fake->shouldReceive('chargeStoredMethod')->andReturnUsing(function ($invoice, $method, $amount) {
        $this->charges[] = [$invoice->id, $method->id, round((float) $amount, 2)];

        return ['success' => true, 'status' => 'succeeded', 'transaction_id' => 'pi_'.$invoice->id, 'amount' => $amount];
    });
    app()->instance(GatewayModuleInterface::class, $fake);
    app(ModuleRegistry::class)->registerGateway('stripe', GatewayModuleInterface::class);
    GatewaySettings::updateOrCreate(['gateway' => 'stripe', 'setting' => 'active'], ['value' => '1']);
    Setting::set('AutoChargeEnabled', '1');

    $this->user = User::factory()->create();
    $this->client = Client::factory()->create(['auto_charge' => true, 'tax_exempt' => true]);
    $this->user->clients()->attach($this->client->id);
    $this->card = PaymentMethod::create([
        'client_id' => $this->client->id, 'gateway_name' => 'stripe', 'payment_type' => 'cc', 'description' => 'Visa 4242',
        'remote_token' => 'pm_order', 'gateway_customer_id' => 'cus_order', 'last_four' => '4242', 'card_brand' => 'visa',
        'expiry_date' => '2030-07', 'status' => PaymentMethod::STATUS_ACTIVE, 'is_default' => true,
    ]);
    $this->payWithCard = fn (Invoice $invoice) => $this->actingAs($this->user)
        ->post(route('client.invoices.pay-with-card', $invoice), ['payment_method_id' => $this->card->id]);
});

afterEach(fn () => Sleep::fake(false));

test('a new domain\'s invoice can be paid with a stored card', function () {
    $order = app(OrderService::class)->processOrder($this->client, [[
        'type' => 'domain', 'domain' => 'stored-card-order.com', 'amount' => 12.0,
        'domain_type' => 'register', 'registrar' => 'Manual', 'registration_period' => 1,
    ]], 'stripe');
    $invoice = $order->invoice;

    expect(strtolower((string) Domain::where('order_id', $order->id)->value('status')))->toBe('pending');
    $this->actingAs($this->user)->get(route('client.invoices.show', $invoice))->assertOk()
        ->assertSee(route('client.invoices.pay-with-card', $invoice), false);

    ($this->payWithCard)($invoice)->assertSessionHas('success', __('client.invoices.card_payment_taken'));

    expect($this->charges->getArrayCopy())->toBe([[$invoice->id, $this->card->id, 12.0]])
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Paid->value);
});

test('a new service\'s invoice can be paid with a stored card', function () {
    $order = app(OrderService::class)->processOrder($this->client, [[
        'type' => 'product', 'product_id' => Product::factory()->create(['auto_setup' => 'payment'])->id, 'amount' => 20.0, 'billing_cycle' => 'Monthly',
    ]], 'stripe');

    expect(strtolower((string) Service::where('order_id', $order->id)->value('status')))->toBe('pending');
    ($this->payWithCard)($order->invoice)->assertSessionHas('success', __('client.invoices.card_payment_taken'));

    expect($this->charges->count())->toBe(1)
        ->and($order->invoice->fresh()->status)->toBe(InvoiceStatus::Paid->value);
});

test('a service whose renewal was switched off is paid when the customer asks, and never unattended', function () {
    $service = Service::factory()->create(['client_id' => $this->client->id, 'status' => 'active', 'auto_renew' => false]);
    $invoice = Invoice::factory()->create(['client_id' => $this->client->id, 'status' => InvoiceStatus::Unpaid->value, 'subtotal' => 40, 'total' => 40, 'due_date' => now()]);
    InvoiceItem::create(['invoice_id' => $invoice->id, 'client_id' => $this->client->id, 'type' => 'Hosting', 'rel_id' => $service->id, 'description' => 'Renewal', 'amount' => 40, 'taxed' => false]);

    app(AutoChargeService::class)->run();
    expect(app(AutoChargeService::class)->chargeNow($invoice))->toBe('service_the_customer_ended')
        ->and($this->charges->count())->toBe(0)
        ->and(InvoiceChargeAttempt::where('invoice_id', $invoice->id)->exists())->toBeFalse();

    ($this->payWithCard)($invoice)->assertSessionHas('success');
    expect($this->charges->count())->toBe(1);
});
