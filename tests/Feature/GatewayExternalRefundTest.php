<?php

use App\Contracts\GatewayModuleInterface;
use App\Models\Client;
use App\Models\GatewayEvent;
use App\Models\GatewaySettings;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Services\InvoiceService;
use App\Services\Module\ModuleRegistry;
use App\Services\NotificationService;
use App\Services\PaymentFeeService;
use App\Services\PaymentService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/*
 * Money that goes back at the gateway - a refund made in its dashboard, a
 * dispute that was lost - has to reach the books. Until now only a refund
 * started from the invoice page did, so a refund made anywhere else left the
 * invoice Paid and the service running.
 *
 * Each gateway names the refund and the payment it came out of; the share of
 * the payment that returned is booked once, by the gateway's refund id, which
 * is also the id a refund made from here is stored under.
 */

function gerSettings(string $gateway, array $values): void
{
    foreach ($values as $k => $v) {
        GatewaySettings::updateOrCreate(['gateway' => $gateway, 'setting' => $k], ['value' => $v]);
    }
}

/** An invoice paid in full by $gateway under $txn. */
function gerPaidInvoice(string $gateway, string $txn, float $total = 100.0): Invoice
{
    $invoice = Invoice::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'status' => 'unpaid',
        'total' => $total,
        'subtotal' => $total,
    ]);
    app(PaymentService::class)->applyPayment($invoice, $gateway, $txn, $total);

    return $invoice->fresh();
}

function gerRefunds(Invoice $invoice)
{
    return Transaction::where('invoice_id', $invoice->id)->where('amount_out', '>', 0);
}

function gerStripe(array $event, string $secret = 'whsec_ger')
{
    $body = json_encode($event);
    $t = time();

    return test()->call('POST', '/gateway/stripe/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', "{$t}.{$body}", $secret),
    ], $body);
}

function gerStripeCharge(string $eventId, int $amount, int $refunded, array $refunds, string $pi = 'pi_ger'): array
{
    return ['id' => $eventId, 'type' => 'charge.refunded', 'data' => ['object' => [
        'id' => 'ch_ger', 'payment_intent' => $pi, 'amount' => $amount, 'amount_refunded' => $refunded,
        'currency' => 'usd', 'refunds' => ['data' => $refunds],
    ]]];
}

beforeEach(function () {
    gerSettings('stripe', ['webhook_secret' => 'whsec_ger', 'secret_key' => 'sk_test_ger']);
});

// ---------------------------------------------------------------- Stripe

test('a refund made in the Stripe dashboard is booked and refunds the invoice', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');

    gerStripe(gerStripeCharge('evt_1', 10000, 10000, [['id' => 're_1', 'amount' => 10000, 'status' => 'succeeded']]))->assertOk();

    expect((float) gerRefunds($invoice)->sum('amount_out'))->toBe(100.0)
        ->and(gerRefunds($invoice)->value('transaction_id'))->toBe('re_1')
        ->and($invoice->fresh()->status)->toBe('refunded');
});

test('a partial refund leaves a paid invoice paid and books its share', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');

    gerStripe(gerStripeCharge('evt_2', 10000, 2500, [['id' => 're_p', 'amount' => 2500, 'status' => 'succeeded']]))->assertOk();

    expect((float) gerRefunds($invoice)->sum('amount_out'))->toBe(25.0)
        ->and($invoice->fresh()->status)->toBe('paid');
});

test('the same refund delivered twice, or under two event ids, is booked once', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');
    $refund = [['id' => 're_dup', 'amount' => 4000, 'status' => 'succeeded']];

    gerStripe(gerStripeCharge('evt_a', 10000, 4000, $refund))->assertOk();
    // The event is held until its work is known to be finished, so an immediate
    // repeat is asked to come back; once the lease has run out it is processed
    // again and recognised by the refund's id.
    gerStripe(gerStripeCharge('evt_a', 10000, 4000, $refund))->assertStatus(409);
    GatewayEvent::where('event_id', 'evt_a')->update(['claimed_at' => now()->subSeconds(GatewayEvent::CLAIM_LEASE_SECONDS + 60)]);
    gerStripe(gerStripeCharge('evt_a', 10000, 4000, $refund))->assertOk();
    gerStripe(gerStripeCharge('evt_b', 10000, 4000, $refund))->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(1)
        ->and((float) gerRefunds($invoice)->sum('amount_out'))->toBe(40.0);
});

test('two refunds on one charge are each booked, and an old one is not booked again', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');
    $first = ['id' => 're_1', 'amount' => 3000, 'status' => 'succeeded'];
    $second = ['id' => 're_2', 'amount' => 2000, 'status' => 'succeeded'];

    gerStripe(gerStripeCharge('evt_c', 10000, 3000, [$first]))->assertOk();
    gerStripe(gerStripeCharge('evt_d', 10000, 5000, [$second, $first]))->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(2)
        ->and((float) gerRefunds($invoice)->sum('amount_out'))->toBe(50.0);
});

test('a refund made from the invoice page and then announced by Stripe is booked once', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');
    Http::fake(['api.stripe.com/v1/refunds' => Http::response(['id' => 're_own', 'status' => 'succeeded'], 200)]);

    $result = app(PaymentService::class)->refundInvoice($invoice, 30.0);
    expect($result['success'])->toBeTrue();

    gerStripe(gerStripeCharge('evt_e', 10000, 3000, [['id' => 're_own', 'amount' => 3000, 'status' => 'succeeded']]))->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(1)
        ->and((float) gerRefunds($invoice)->sum('amount_out'))->toBe(30.0);
});

test('a partial refund booked by hand is not booked again when the gateway announces it', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');
    app(PaymentService::class)->refundInvoice($invoice, 30.0, ['gateway_refund' => false]);
    $refund = ['id' => 're_hand', 'amount' => 3000, 'status' => 'succeeded'];

    gerStripe(gerStripeCharge('evt_hand', 10000, 3000, [$refund]))->assertOk();

    expect(gerRefunds($invoice)->pluck('transaction_id')->all())->toBe(['re_hand'])
        ->and((float) gerRefunds($invoice)->sum('amount_out'))->toBe(30.0);

    // A second refund of the same amount is new money.
    gerStripe(gerStripeCharge('evt_hand2', 10000, 6000, [['id' => 're_next', 'amount' => 3000, 'status' => 'succeeded'], $refund]))->assertOk();

    expect((float) gerRefunds($invoice)->sum('amount_out'))->toBe(60.0);
});

test('a gateway refund of another amount than the one booked by hand is booked', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');
    app(PaymentService::class)->refundInvoice($invoice, 30.0, ['gateway_refund' => false]);

    gerStripe(gerStripeCharge('evt_other', 10000, 2000, [['id' => 're_other', 'amount' => 2000, 'status' => 'succeeded']]))->assertOk();

    expect((float) gerRefunds($invoice)->sum('amount_out'))->toBe(50.0);
});

test('a refund that failed or was cancelled books nothing', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');

    gerStripe(gerStripeCharge('evt_f', 10000, 0, [
        ['id' => 're_f', 'amount' => 10000, 'status' => 'failed'],
        ['id' => 're_c', 'amount' => 10000, 'status' => 'canceled'],
    ]))->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(0)->and($invoice->fresh()->status)->toBe('paid');
});

test('the refunds are fetched from Stripe when the charge does not carry them', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');
    Http::fake(['api.stripe.com/v1/refunds*' => Http::response(['data' => [['id' => 're_fetched', 'amount' => 10000, 'status' => 'succeeded']]], 200)]);

    $event = ['id' => 'evt_g', 'type' => 'charge.refunded', 'data' => ['object' => [
        'id' => 'ch_ger', 'payment_intent' => 'pi_ger', 'amount' => 10000, 'amount_refunded' => 10000, 'currency' => 'usd',
    ]]];
    gerStripe($event)->assertOk();

    expect(gerRefunds($invoice)->value('transaction_id'))->toBe('re_fetched');
});

test('when Stripe cannot be asked for the refunds the delivery is sent again', function () {
    gerPaidInvoice('stripe', 'pi_ger');
    Http::fake(['api.stripe.com/v1/refunds*' => Http::response([], 500)]);

    gerStripe(['id' => 'evt_h', 'type' => 'charge.refunded', 'data' => ['object' => [
        'id' => 'ch_ger', 'payment_intent' => 'pi_ger', 'amount' => 10000, 'amount_refunded' => 10000,
    ]]])->assertStatus(409);
});

test('a refund for a payment this shop never took changes nothing', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');

    gerStripe(gerStripeCharge('evt_i', 10000, 10000, [['id' => 're_x', 'amount' => 10000, 'status' => 'succeeded']], 'pi_stranger'))->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(0);
});

test('an unsigned refund event is refused and books nothing', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');

    $this->postJson('/gateway/stripe/webhook', gerStripeCharge('evt_j', 10000, 10000, [['id' => 're_u', 'amount' => 10000, 'status' => 'succeeded']]))->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(0);
});

test('a refund in the billing currency is booked as the share of the payment it returned', function () {
    // Charged 400 of some other currency for a 100 invoice; refunding a quarter
    // of the charge is a quarter of the recorded 100, whatever today's rate is.
    $invoice = gerPaidInvoice('stripe', 'pi_ger', 100.0);

    gerStripe(gerStripeCharge('evt_k', 40000, 10000, [['id' => 're_q', 'amount' => 10000, 'status' => 'succeeded']]))->assertOk();

    expect((float) gerRefunds($invoice)->sum('amount_out'))->toBe(25.0);
});

test('a lost dispute is booked as a refund and staff are told', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');
    Http::fake(['api.stripe.com/v1/charges/*' => Http::response(['id' => 'ch_ger', 'amount' => 10000, 'payment_intent' => 'pi_ger'], 200)]);
    $notices = [];
    $this->mock(NotificationService::class, function ($mock) use (&$notices) {
        $mock->shouldReceive('dispatch')->andReturnUsing(function ($type, $data) use (&$notices) {
            $notices[] = [$type, $data['subject'] ?? null];
        });
    });

    gerStripe(['id' => 'evt_l', 'type' => 'charge.dispute.closed', 'data' => ['object' => [
        'id' => 'dp_1', 'status' => 'lost', 'charge' => 'ch_ger', 'payment_intent' => 'pi_ger', 'amount' => 10000, 'currency' => 'usd',
    ]]])->assertOk();

    expect(gerRefunds($invoice)->value('transaction_id'))->toBe('dp_1')
        ->and($invoice->fresh()->status)->toBe('refunded')
        ->and($notices)->toBe([['payment.disputed', 'Dispute lost']]);
});

test('an opened dispute tells staff and leaves the books alone', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');
    $notices = [];
    $this->mock(NotificationService::class, function ($mock) use (&$notices) {
        $mock->shouldReceive('dispatch')->andReturnUsing(function ($type, $data) use (&$notices) {
            $notices[] = [$type, $data['invoice_id'] ?? null];
        });
    });

    gerStripe(['id' => 'evt_m', 'type' => 'charge.dispute.created', 'data' => ['object' => [
        'id' => 'dp_2', 'payment_intent' => 'pi_ger', 'amount' => 10000, 'currency' => 'usd', 'reason' => 'fraudulent',
    ]]])->assertOk();

    expect($notices)->toBe([['payment.disputed', $invoice->id]])
        ->and(gerRefunds($invoice)->count())->toBe(0)
        ->and($invoice->fresh()->status)->toBe('paid');
});

test('a won dispute books nothing', function () {
    $invoice = gerPaidInvoice('stripe', 'pi_ger');
    $this->mock(NotificationService::class, fn ($mock) => $mock->shouldReceive('dispatch')->andReturnNull());

    gerStripe(['id' => 'evt_n', 'type' => 'charge.dispute.closed', 'data' => ['object' => [
        'id' => 'dp_3', 'status' => 'won', 'charge' => 'ch_ger', 'payment_intent' => 'pi_ger', 'amount' => 10000,
    ]]])->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(0)->and($invoice->fresh()->status)->toBe('paid');
});

test('a full refund at the gateway is booked when the payment carried a fee the shop keeps', function () {
    gerSettings('stripe', ['active' => '1', 'payment_fee_fixed' => '5']);
    app()->forgetInstance('pnlcs.payment_fee_terms');
    $client = Client::factory()->create(['tax_exempt' => true, 'credit' => 0]);
    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['type' => 'Hosting', 'rel_id' => 0, 'description' => 'Hosting', 'amount' => 100, 'taxed' => false],
    ], ['due_date' => now()->addDays(7)->toDateString(), 'payment_method' => 'stripe']);
    app(PaymentFeeService::class)->price($invoice->fresh(), 'stripe');
    app(PaymentService::class)->applyPayment($invoice->fresh(), 'stripe', 'pi_ger');
    expect((float) Transaction::where('transaction_id', 'pi_ger')->value('amount_in'))->toBe(105.0);

    gerStripe(gerStripeCharge('evt_fee', 10500, 10500, [['id' => 're_fee', 'amount' => 10500, 'status' => 'succeeded']]))->assertOk();

    expect((float) gerRefunds($invoice)->sum('amount_out'))->toBe(105.0)
        ->and($invoice->fresh()->status)->toBe('refunded');
});

// ---------------------------------------------------------------- Mollie

function gerMollie(string $payment, array $extra, array $lists = []): void
{
    Http::fake(function (Request $request) use ($payment, $extra, $lists) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        foreach ($lists as $kind => $items) {
            if (str_ends_with($path, "/payments/{$payment}/{$kind}")) {
                return Http::response(['_embedded' => [$kind => $items]], 200);
            }
        }
        if (str_ends_with($path, "/payments/{$payment}")) {
            return Http::response(['id' => $payment, 'status' => 'paid', 'amount' => ['currency' => shop_currency_code(), 'value' => '100.00'],
                'metadata' => ['invoice_id' => 0]] + $extra, 200);
        }

        return Http::response([], 404);
    });
}

test('a Mollie refund is booked once however often Mollie calls', function () {
    gerSettings('mollie', ['api_key' => 'test_key', 'test_mode' => '1']);
    $invoice = gerPaidInvoice('mollie', 'tr_ger');
    gerMollie('tr_ger', ['amountRefunded' => ['value' => '40.00']], ['refunds' => [
        ['id' => 're_m1', 'status' => 'refunded', 'amount' => ['value' => '40.00']],
        ['id' => 're_m2', 'status' => 'failed', 'amount' => ['value' => '10.00']],
    ]]);

    $this->post('/gateway/mollie/webhook', ['id' => 'tr_ger'])->assertOk();
    $this->post('/gateway/mollie/webhook', ['id' => 'tr_ger'])->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(1)
        ->and((float) gerRefunds($invoice)->sum('amount_out'))->toBe(40.0)
        ->and($invoice->fresh()->status)->toBe('paid');
});

test('a Mollie chargeback is booked, and a reversed one is not', function () {
    gerSettings('mollie', ['api_key' => 'test_key', 'test_mode' => '1']);
    $invoice = gerPaidInvoice('mollie', 'tr_ger');
    gerMollie('tr_ger', ['amountChargedBack' => ['value' => '100.00']], ['chargebacks' => [
        ['id' => 'chb_1', 'amount' => ['value' => '100.00']],
        ['id' => 'chb_2', 'amount' => ['value' => '100.00'], 'reversedAt' => '2026-01-01T00:00:00+00:00'],
    ]]);

    $this->post('/gateway/mollie/webhook', ['id' => 'tr_ger'])->assertOk();

    expect(gerRefunds($invoice)->pluck('transaction_id')->all())->toBe(['chb_1'])
        ->and($invoice->fresh()->status)->toBe('refunded');
});

test('an ordinary Mollie webhook costs the one request it always did', function () {
    gerSettings('mollie', ['api_key' => 'test_key', 'test_mode' => '1']);
    $invoice = gerPaidInvoice('mollie', 'tr_ger');
    gerMollie('tr_ger', []);

    $this->post('/gateway/mollie/webhook', ['id' => 'tr_ger'])->assertOk();

    Http::assertSentCount(1);
    expect(gerRefunds($invoice)->count())->toBe(0);
});

// -------------------------------------------------------------- Razorpay

function gerRazorpay(array $event, string $secret = 'rzp_secret')
{
    $body = json_encode($event);

    return test()->call('POST', '/gateway/razorpay/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, $secret),
    ], $body);
}

test('a Razorpay refund is booked from the signed payload', function () {
    gerSettings('razorpay', ['webhook_secret' => 'rzp_secret', 'key_id' => 'k', 'key_secret' => 's']);
    $invoice = gerPaidInvoice('razorpay', 'pay_ger');

    $event = ['event' => 'refund.processed', 'payload' => [
        'refund' => ['entity' => ['id' => 'rfnd_1', 'payment_id' => 'pay_ger', 'amount' => 5000]],
        'payment' => ['entity' => ['id' => 'pay_ger', 'amount' => 10000]],
    ]];
    gerRazorpay($event)->assertOk();
    gerRazorpay($event)->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(1)->and((float) gerRefunds($invoice)->sum('amount_out'))->toBe(50.0);
});

test('a Razorpay refund with a wrong signature books nothing', function () {
    gerSettings('razorpay', ['webhook_secret' => 'rzp_secret']);
    $invoice = gerPaidInvoice('razorpay', 'pay_ger');

    gerRazorpay(['event' => 'refund.processed', 'payload' => [
        'refund' => ['entity' => ['id' => 'rfnd_x', 'payment_id' => 'pay_ger', 'amount' => 10000]],
        'payment' => ['entity' => ['id' => 'pay_ger', 'amount' => 10000]],
    ]], 'wrong')->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(0);
});

test('a lost Razorpay dispute is booked as a refund', function () {
    gerSettings('razorpay', ['webhook_secret' => 'rzp_secret']);
    $invoice = gerPaidInvoice('razorpay', 'pay_ger');

    gerRazorpay(['event' => 'payment.dispute.lost', 'payload' => [
        'dispute' => ['entity' => ['id' => 'disp_1', 'payment_id' => 'pay_ger', 'amount' => 10000]],
        'payment' => ['entity' => ['id' => 'pay_ger', 'amount' => 10000]],
    ]])->assertOk();

    expect(gerRefunds($invoice)->value('transaction_id'))->toBe('disp_1')->and($invoice->fresh()->status)->toBe('refunded');
});

// ---------------------------------------------------------------- PayPal

test('a PayPal refund is read back from PayPal and booked as the share of the capture', function () {
    gerSettings('paypal', ['client_id' => 'id', 'client_secret' => 'secret', 'sandbox' => '1']);
    $invoice = gerPaidInvoice('paypal', 'CAP123');
    Http::fake(function (Request $request) {
        $path = parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/v1/oauth2/token') => Http::response(['access_token' => 'tok'], 200),
            str_ends_with($path, '/v2/payments/refunds/REF1') => Http::response([
                'id' => 'REF1', 'status' => 'COMPLETED', 'amount' => ['value' => '20.00', 'currency_code' => 'USD'],
                'links' => [['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP123']],
            ], 200),
            str_ends_with($path, '/v2/payments/captures/CAP123') => Http::response(['id' => 'CAP123', 'amount' => ['value' => '100.00', 'currency_code' => 'USD']], 200),
            default => Http::response([], 404),
        };
    });

    $event = ['event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => ['id' => 'REF1']];
    $this->postJson('/gateway/paypal/webhook', $event)->assertOk();
    $this->postJson('/gateway/paypal/webhook', $event)->assertOk();

    expect(gerRefunds($invoice)->count())->toBe(1)
        ->and((float) gerRefunds($invoice)->sum('amount_out'))->toBe(20.0)
        ->and(gerRefunds($invoice)->value('transaction_id'))->toBe('REF1');
});

test('a PayPal refund that PayPal does not know books nothing', function () {
    gerSettings('paypal', ['client_id' => 'id', 'client_secret' => 'secret', 'sandbox' => '1']);
    $invoice = gerPaidInvoice('paypal', 'CAP123');
    Http::fake(function (Request $request) {
        return str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/v1/oauth2/token')
            ? Http::response(['access_token' => 'tok'], 200)
            : Http::response(['name' => 'RESOURCE_NOT_FOUND'], 404);
    });

    $this->postJson('/gateway/paypal/webhook', ['event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => ['id' => 'FORGED']]);

    expect(gerRefunds($invoice)->count())->toBe(0);
});

// ------------------------------------------- Mollie / Razorpay handling

test('an exception inside the Mollie module is logged and answered with a 500', function () {
    gerSettings('mollie', ['api_key' => 'test_key']);
    Http::fake(fn () => throw new RuntimeException('network down'));
    Log::spy();

    $this->post('/gateway/mollie/webhook', ['id' => 'tr_boom'])->assertStatus(500);

    Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'mollie') && str_contains($message, 'network down'))->once();
});

test('an exception inside the Razorpay module is logged and answered with a 500', function () {
    $module = Mockery::mock(GatewayModuleInterface::class);
    $module->shouldReceive('processWebhook')->andThrow(new RuntimeException('module broke'));
    $this->mock(ModuleRegistry::class, fn ($mock) => $mock->shouldReceive('getGatewayModule')->with('razorpay')->andReturn($module));
    Log::spy();

    gerRazorpay(['event' => 'payment.captured'])->assertStatus(500);

    Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'razorpay') && str_contains($message, 'module broke'))->once();
});
// ------------------------------------------------------ Rate limiting

test('every gateway webhook and callback route is rate limited', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'gateway/')
        && (str_ends_with($r->uri(), '/webhook') || str_ends_with($r->uri(), '/callback')));

    expect($routes)->not->toBeEmpty();
    $routes->each(fn ($r) => expect(collect($r->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')))
        ->toBeTrue("{$r->uri()} has no throttle"));
});

test('the customer capture endpoints are rate limited', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => preg_match('#^gateway/[a-z]+/(capture|intent|confirm|authenticate|init)/#', $r->uri()));

    expect($routes)->not->toBeEmpty();
    $routes->each(fn ($r) => expect(collect($r->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')))
        ->toBeTrue("{$r->uri()} has no throttle"));
});

test('a flood of webhook calls from one address is cut off', function () {
    for ($i = 0; $i < 300; $i++) {
        $this->postJson('/gateway/tpay/webhook', [])->assertStatus(200);
    }

    $this->postJson('/gateway/tpay/webhook', [])->assertStatus(429);
});

// -------------------------------------------------------------- Manifests

test('every built-in gateway module has a manifest', function () {
    foreach (glob(base_path('modules/Gateways/*'), GLOB_ONLYDIR) as $dir) {
        $manifest = json_decode((string) @file_get_contents($dir.'/pnlcs.json'), true);

        expect($manifest)->toBeArray(basename($dir).' has no valid pnlcs.json')
            ->and($manifest['type'] ?? null)->toBe('gateway');
    }
});
