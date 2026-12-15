<?php

use App\Models\Admin;
use App\Models\BannedEmail;
use App\Models\Client;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\FraudDetectionService;
use App\Services\OrderService;
use App\Services\TorExitList;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Screening orders.
 *
 * Banning an email did nothing at all. The rule that checks the ban list asked
 * for a column that is not on the table, so the evaluation threw, and nothing
 * ran it on the path customers order through in the first place — it was
 * reachable only from an API endpoint that reports a number and acts on
 * nothing.
 */
function fraudShop(string $email): array
{
    $currency = Currency::where('is_default', true)->first()
        ?? Currency::create(['code' => 'USD', 'prefix' => '$', 'suffix' => '', 'rate' => 1, 'is_default' => true]);

    $product = Product::factory()->create([
        'group_id' => ProductGroup::factory()->create()->id,
        'server_type' => null,
        'auto_setup' => 'payment',
        'tax' => false,
        'hidden' => false,
        'retired' => false,
    ]);
    Pricing::updateOrCreate(
        ['type' => 'product', 'rel_id' => $product->id, 'currency_id' => $currency->id],
        ['monthly' => 25]
    );

    $user = User::factory()->create(['email' => $email]);
    $client = Client::factory()->create(['email' => $email, 'tax_exempt' => true]);
    $user->clients()->attach($client->id);

    return compact('product', 'client', 'user');
}

test('the fraud check runs at all', function () {
    $fx = fraudShop('someone@example.com');

    $order = Order::create([
        'order_num' => 'FRAUD1',
        'client_id' => $fx['client']->id,
        'date' => now(),
        'amount' => 25,
        'payment_method' => 'banktransfer',
        'status' => 'pending',
        'ip_address' => '1.2.3.4',
    ]);

    $result = app(FraudDetectionService::class)->evaluate($order);

    expect($result['score'])->toBe(0)
        ->and($result['risk_level'])->toBe('low');
});

test('a banned address scores as high risk', function () {
    BannedEmail::create(['domain' => 'crook@spam.test', 'reason' => 'chargebacks']);
    $fx = fraudShop('crook@spam.test');

    $order = Order::create([
        'order_num' => 'FRAUD2', 'client_id' => $fx['client']->id, 'date' => now(),
        'amount' => 25, 'payment_method' => 'banktransfer', 'status' => 'pending', 'ip_address' => '1.2.3.4',
    ]);

    $result = app(FraudDetectionService::class)->evaluate($order);

    expect($result['score'])->toBeGreaterThanOrEqual(60)
        ->and($result['risk_level'])->toBe('high');
});

test('a banned domain catches every address on it', function () {
    BannedEmail::create(['domain' => 'spam.test', 'reason' => 'throwaway domain']);
    $fx = fraudShop('anyone@spam.test');

    $order = Order::create([
        'order_num' => 'FRAUD3', 'client_id' => $fx['client']->id, 'date' => now(),
        'amount' => 25, 'payment_method' => 'banktransfer', 'status' => 'pending', 'ip_address' => '1.2.3.4',
    ]);

    expect(app(FraudDetectionService::class)->evaluate($order)['risk_level'])->toBe('high');
});

test('an order from a banned customer is held, not provisioned', function () {
    Mail::fake();
    BannedEmail::create(['domain' => 'spam.test', 'reason' => 'throwaway domain']);
    $fx = fraudShop('buyer@spam.test');
    $admin = Admin::factory()->create();

    $this->actingAs($fx['user'])->post(route('client.cart.add'), [
        'product_id' => $fx['product']->id,
        'billing_cycle' => 'monthly',
        'domain' => 'held.com',
    ])->assertSessionHasNoErrors();

    $this->actingAs($fx['user'])->post(route('client.cart.process'), [
        'payment_method' => 'banktransfer', 'terms' => '1',
    ])->assertRedirect();

    $order = Order::where('client_id', $fx['client']->id)->firstOrFail();

    expect($order->status)->toBe('fraud');

    // Paying for a held order is not a reason to hand over an account.
    $this->actingAs($admin, 'admin')
        ->post(route('admin.invoices.mark-paid', Invoice::findOrFail($order->invoice_id)), ['gateway' => 'banktransfer'])
        ->assertRedirect();

    expect($order->fresh()->status)->toBe('fraud')
        ->and(Service::where('order_id', $order->id)->first()?->status)->toBe('pending');
});

test('an ordinary customer orders exactly as before', function () {
    Mail::fake();
    $fx = fraudShop('honest@example.com');
    $admin = Admin::factory()->create();

    $this->actingAs($fx['user'])->post(route('client.cart.add'), [
        'product_id' => $fx['product']->id,
        'billing_cycle' => 'monthly',
        'domain' => 'fine.com',
    ])->assertSessionHasNoErrors();

    $this->actingAs($fx['user'])->post(route('client.cart.process'), [
        'payment_method' => 'banktransfer', 'terms' => '1',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $order = Order::where('client_id', $fx['client']->id)->firstOrFail();

    expect($order->status)->toBe('pending');

    $this->actingAs($admin, 'admin')
        ->post(route('admin.invoices.mark-paid', Invoice::findOrFail($order->invoice_id)), ['gateway' => 'banktransfer'])
        ->assertRedirect();

    expect(Service::where('order_id', $order->id)->firstOrFail()->status)->toBe('active');
});

// Marking an order as fraud suspended the service with a query-builder update:
// no server was told, so the account a fraudster ordered carried on serving.
test('marking an order as fraud suspends the account on the server', function () {
    Http::fake(['*' => Http::response(['metadata' => ['result' => 1, 'reason' => 'OK']], 200)]);

    $client = Client::factory()->create();
    $server = Server::factory()->create([
        'type' => 'cpanel', 'hostname' => 'whm.fraud.test',
        'access_hash' => 'token-123', 'active' => true,
    ]);
    $product = Product::factory()->create([
        'group_id' => ProductGroup::factory()->create()->id,
        'server_type' => 'cpanel',
    ]);
    $order = Order::factory()->create(['client_id' => $client->id, 'status' => 'pending']);
    $service = Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => $product->id,
        'server_id' => $server->id,
        'order_id' => $order->id,
        'username' => 'frauduser',
        'status' => 'active',
    ]);

    app(OrderService::class)->markFraud($order);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'suspendacct'));
    expect(strtolower($service->fresh()->status))->toBe('suspended');
});

/** The Tor Project's exit list, kept locally, with $exit on it. */
function fraudTorExits(string $exit): void
{
    Storage::fake('local');
    $others = array_map(fn (int $i) => '171.25.193.'.$i, range(1, 120));
    Http::fake([TorExitList::SOURCE => Http::response(implode(PHP_EOL, [...$others, $exit]).PHP_EOL)]);
    app(TorExitList::class)->refresh();
}

function fraudTorOrder(string $ip, string $num): Order
{
    $fx = fraudShop($num.'@example.com');

    return Order::create([
        'order_num' => $num, 'client_id' => $fx['client']->id, 'date' => now(),
        'amount' => 25, 'payment_method' => 'banktransfer', 'status' => 'pending', 'ip_address' => $ip,
    ]);
}

test('an order from a Tor exit scores nothing while the Tor score is off', function () {
    fraudTorExits('185.220.101.26');

    $result = app(FraudDetectionService::class)->evaluate(fraudTorOrder('185.220.101.26', 'TOR0'));

    expect(TorExitList::score())->toBe(0)
        ->and($result['score'])->toBe(0)
        ->and($result['reasons'])->not->toContain('Order IP is a Tor exit node');
});

test('an order from a Tor exit gets the Tor score, and one from elsewhere does not', function () {
    fraudTorExits('185.220.101.26');
    Setting::set(TorExitList::SCORE_SETTING, '60', 'general');

    $tor = app(FraudDetectionService::class)->evaluate(fraudTorOrder('185.220.101.26', 'TOR1'));
    $clean = app(FraudDetectionService::class)->evaluate(fraudTorOrder('192.0.2.10', 'TOR2'));

    expect($tor['score'])->toBe(60)
        ->and($tor['risk_level'])->toBe('high')
        ->and($tor['module'])->toBe('internal')
        ->and($tor['reasons'])->toContain('Order IP is a Tor exit node')
        ->and($clean['score'])->toBe(0);
});

test('the Tor score is the worst signal with a local rule, not added to it', function () {
    fraudTorExits('185.220.101.26');
    Setting::set(TorExitList::SCORE_SETTING, '50', 'general');
    foreach (['TOR3', 'TOR4', 'TOR5'] as $num) {
        fraudTorOrder('185.220.101.26', $num);
    }

    $result = app(FraudDetectionService::class)->evaluate(fraudTorOrder('185.220.101.26', 'TOR6'));

    expect($result['score'])->toBe(50)
        ->and($result['reasons'])->toContain('3 orders from same IP in 24h', 'Order IP is a Tor exit node');
});
