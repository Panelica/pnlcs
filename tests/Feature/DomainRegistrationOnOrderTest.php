<?php

use App\Contracts\RegistrarModuleInterface;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Order;
use App\Services\Module\ModuleRegistry;
use App\Services\NotificationService;
use App\Services\OrderService;

/**
 * A domain nobody registered.
 *
 * Accepting a paid order flips every pending domain on it to active with a
 * single update. No registrar is told. register() is written in all four
 * registrar modules and the order flow calls none of them.
 *
 * So a customer buys a domain, pays for it, and the panel shows it as active
 * while no registry has ever heard of it. Services on the same order go
 * through the provisioning service and reach a server; domains do not.
 */
function registeringRegistrar(string $name = 'registeringreg', bool $succeeds = true): ArrayObject
{
    $calls = new ArrayObject;

    $fake = Mockery::mock(RegistrarModuleInterface::class);
    $fake->shouldReceive('register')->andReturnUsing(function ($domain, $years, $params = []) use ($calls, $succeeds) {
        $calls[] = ['domain' => $domain->domain, 'years' => $years];

        if ($succeeds) {
            $domain->update(['status' => 'active']);
        }

        return ['success' => $succeeds, 'message' => $succeeds ? 'registered' : 'registry refused'];
    });
    $fake->shouldReceive('getModuleName')->andReturn($name);

    app()->instance(RegistrarModuleInterface::class, $fake);
    app(ModuleRegistry::class)->registerRegistrar($name, RegistrarModuleInterface::class);
    \App\Models\RegistrarSettings::updateOrCreate(['registrar' => $name, 'setting' => 'visible'], ['value' => '1']);

    return $calls;
}

function domainOrderFor(string $registrar, string $domainName = 'boughtdomain.com'): Order
{
    $client = Client::factory()->create(['tax_exempt' => true]);

    return app(OrderService::class)->processOrder($client, [
        [
            'type' => 'domain',
            'domain' => $domainName,
            'amount' => 12.00,
            'domain_type' => 'register',
            'registrar' => $registrar,
            'registration_period' => 2,
        ],
    ], 'banktransfer');
}

it('registers the domain with the registrar when the order is accepted', function () {
    $calls = registeringRegistrar();
    $order = domainOrderFor('registeringreg');

    app(OrderService::class)->acceptOrder($order);

    expect($calls->count())->toBe(1);
    expect($calls[0]['domain'])->toBe('boughtdomain.com');
    expect($calls[0]['years'])->toBe(2);
});

it('does not call a domain active when the registry refused it', function () {
    registeringRegistrar('refusingreg', succeeds: false);
    $order = domainOrderFor('refusingreg');

    app(OrderService::class)->acceptOrder($order);

    $domain = Domain::where('order_id', $order->id)->firstOrFail();

    expect(strtolower((string) $domain->status))->not->toBe('active');
});

it('tells somebody when the registry refused', function () {
    registeringRegistrar('refusingreg2', succeeds: false);

    $seen = new ArrayObject;
    $spy = Mockery::mock(NotificationService::class);
    $spy->shouldReceive('dispatch')->andReturnUsing(function ($event, $data = []) use ($seen) {
        $seen[] = $event;
    });
    app()->instance(NotificationService::class, $spy);

    $order = domainOrderFor('refusingreg2');
    app(OrderService::class)->acceptOrder($order);

    expect(in_array('domain.registration_failed', $seen->getArrayCopy(), true))->toBeTrue();
});

// A registrar name this installation cannot load used to be treated like no
// registrar at all: the paid domain was marked active and never registered
// (reported by ENA Hosting, 2026-09-24). It waits now; EnaHostingFixesTest
// holds the alert, and a domain with no registrar at all stays active.
it('leaves a paid domain pending when its registrar cannot be loaded', function () {
    $order = domainOrderFor('nobody-registers-here');

    app(OrderService::class)->acceptOrder($order);

    $domain = Domain::where('order_id', $order->id)->firstOrFail();

    expect(strtolower((string) $domain->status))->toBe('pending');
});

// A registrar switched off on the registrars screen is not sent the paid
// domain: its credentials may be gone. The domain waits and staff hear about
// it, as for a registrar that cannot be loaded. The availability check already
// skips a switched-off registrar (DomainAvailability).
it('does not send a paid domain to a registrar that was switched off', function () {
    $calls = registeringRegistrar('switchedoffreg');
    \App\Models\RegistrarSettings::updateOrCreate(['registrar' => 'switchedoffreg', 'setting' => 'visible'], ['value' => '0']);

    $seen = new ArrayObject;
    $spy = Mockery::mock(NotificationService::class);
    $spy->shouldReceive('dispatch')->andReturnUsing(function ($event, $data = []) use ($seen) {
        $seen[] = $event;
    });
    app()->instance(NotificationService::class, $spy);

    $order = domainOrderFor('switchedoffreg');
    app(OrderService::class)->acceptOrder($order);

    $domain = Domain::where('order_id', $order->id)->firstOrFail();

    expect($calls->count())->toBe(0)
        ->and(strtolower((string) $domain->status))->toBe('pending')
        ->and(in_array('domain.registration_failed', $seen->getArrayCopy(), true))->toBeTrue();
});

// A paid transfer to a registrar that is switched off, or cannot be loaded,
// was marked active with only a log line. It waits and staff are told, as a
// registration does. A transfer with no registrar at all is still left for
// somebody to start by hand.
it('holds a paid transfer to a registrar that cannot be used, and tells staff', function (bool $switchedOff) {
    $name = $switchedOff ? 'offtransferreg' : 'not-installed-reg';
    if ($switchedOff) {
        $fake = Mockery::mock(RegistrarModuleInterface::class);
        $fake->shouldNotReceive('transfer');
        $fake->shouldReceive('getModuleName')->andReturn($name);
        app()->instance(RegistrarModuleInterface::class, $fake);
        app(ModuleRegistry::class)->registerRegistrar($name, RegistrarModuleInterface::class);
        \App\Models\RegistrarSettings::updateOrCreate(['registrar' => $name, 'setting' => 'visible'], ['value' => '0']);
    }

    $seen = new ArrayObject;
    $spy = Mockery::mock(NotificationService::class);
    $spy->shouldReceive('dispatch')->andReturnUsing(function ($event, $data = []) use ($seen) {
        $seen[] = [$event, $data['subject'] ?? ''];
    });
    app()->instance(NotificationService::class, $spy);

    $order = app(OrderService::class)->processOrder(Client::factory()->create(['tax_exempt' => true]), [[
        'type' => 'domain', 'domain' => 'movingin.com', 'amount' => 12.00, 'domain_type' => 'transfer',
        'registrar' => $name, 'registration_period' => 1, 'epp_code' => 'abc123',
    ]], 'banktransfer');
    app(OrderService::class)->acceptOrder($order);

    expect(strtolower((string) Domain::where('order_id', $order->id)->firstOrFail()->status))->toBe('pending')
        ->and($seen->getArrayCopy())->toContain(['domain.registration_failed', 'Domain transfer skipped - registrar module not available']);
})->with(['switched off' => true, 'not installed' => false]);

it('still leaves a paid transfer with no registrar to be started by hand', function () {
    $order = app(OrderService::class)->processOrder(Client::factory()->create(['tax_exempt' => true]), [[
        'type' => 'domain', 'domain' => 'byhand.com', 'amount' => 12.00, 'domain_type' => 'transfer',
        'registrar' => '', 'registration_period' => 1, 'epp_code' => 'abc123',
    ]], 'banktransfer');
    app(OrderService::class)->acceptOrder($order);

    expect(strtolower((string) Domain::where('order_id', $order->id)->firstOrFail()->status))->toBe('active');
});
