<?php

use App\Models\Client;
use App\Models\Domain;
use App\Models\RegistrarSettings;
use App\Services\Module\ModuleRegistry;
use Modules\Registrars\RealtimeRegister\RealtimeRegisterRegistrar;

/*
 * The Realtime Register module, against the published API v2 contract.
 *
 * Every request shape mirrors the official documentation
 * (dm.realtimeregister.com/docs/api): the OT&E/production base URLs, the
 * Authorization: ApiKey header, the month-based period, the contact creation
 * path (/customers/{customer}/contacts/{handle}) and the domain operations.
 * The fakes answer with the documented response fields so drift in what we
 * send is caught by asserting the recorded requests.
 */

function rtrSettings(): void
{
    foreach ([
        'api_key' => 'rtr-test-key',
        'customer' => 'CUST123',
        'test_mode' => '1',
    ] as $key => $value) {
        RegistrarSettings::updateOrCreate(
            ['registrar' => 'realtimeregister', 'setting' => $key],
            ['value' => $value]
        );
    }
}

function rtrDomain(): Domain
{
    $client = Client::factory()->create([
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'company_name' => 'ACME',
        'email' => 'ada@example.test',
        'phone_number' => '+31612345678',
        'address1' => 'Keizersgracht 1',
        'address2' => 'Suite 2',
        'city' => 'Amsterdam',
        'state' => 'North Holland',
        'postcode' => '1012 AB',
        'country' => 'NL',
    ]);

    return Domain::factory()->create([
        'client_id' => $client->id,
        'domain' => 'example.com',
        'registrar' => 'realtimeregister',
        'id_protection' => true,
    ]);
}

function rtrStoreHandle(Domain $domain, string $handle = 'cl1'): void
{
    RegistrarSettings::updateOrCreate(
        ['registrar' => 'realtimeregister', 'setting' => 'handle_client_'.$domain->client_id],
        ['value' => $handle]
    );
}

test('availability uses the OT&E base URL and the ApiKey header', function () {
    rtrSettings();

    Http::fake([
        '*/v2/domains/example.com/check' => Http::response(['available' => true, 'reason' => null]),
    ]);

    $result = (new RealtimeRegisterRegistrar)->checkAvailability('example.com');

    expect($result['available'])->toBeTrue();

    Http::assertSent(fn ($request) => str_contains($request->url(), 'https://api.yoursrs-ote.com/v2/domains/example.com/check')
        && $request->hasHeader('Authorization', 'ApiKey rtr-test-key'));
});

test('production uses api.yoursrs.com when sandbox mode is off', function () {
    rtrSettings();
    RegistrarSettings::where('registrar', 'realtimeregister')->where('setting', 'test_mode')->update(['value' => '0']);

    Http::fake([
        '*/v2/domains/example.com/check' => Http::response(['available' => false, 'reason' => 'taken']),
    ]);

    $result = (new RealtimeRegisterRegistrar)->checkAvailability('example.com');

    expect($result['available'])->toBeFalse()
        ->and($result['reason'])->toBe('taken');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'https://api.yoursrs.com/v2/domains/example.com/check')
        && ! str_contains($request->url(), 'yoursrs-ote'));
});

test('registering creates the contact once and sends the documented body', function () {
    rtrSettings();
    $domain = rtrDomain();

    Http::fake([
        '*/v2/customers/CUST123/contacts' => Http::response(['entities' => [], 'pagination' => ['total' => 0]]),
        '*/v2/customers/CUST123/contacts/cl1' => Http::response([
            'handle' => 'cl1',
            'name' => 'Ada Lovelace',
            'organization' => 'ACME',
            'email' => 'ada@example.test',
        ]),
        '*/v2/domains/example.com' => Http::response([
            'domainName' => 'example.com',
            'expiryDate' => '2028-01-01T00:00:00Z',
            'status' => ['OK'],
        ]),
    ]);

    $result = (new RealtimeRegisterRegistrar)->register($domain, 2, [
        'nameservers' => ['ns1.example.net', 'ns2.example.net'],
        'privacy' => true,
    ]);

    expect($result['success'])->toBeTrue()
        ->and($result['status'])->toBe('active')
        ->and($result['expiry_date'])->toBe('2028-01-01');

    expect($domain->fresh()->expiry_date->toDateString())->toBe('2028-01-01')
        ->and($domain->fresh()->next_due_date->toDateString())->toBe('2028-01-01');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/customers/CUST123/contacts/cl1')
        && $request['name'] === 'Ada Lovelace'
        && $request['organization'] === 'ACME'
        && $request['addressLine'] === ['Keizersgracht 1', 'Suite 2']
        && $request['postalCode'] === '1012 AB'
        && $request['country'] === 'NL'
        && $request['email'] === 'ada@example.test'
        && $request['voice'] === '+31.612345678');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/domains/example.com')
        && $request['customer'] === 'CUST123'
        && $request['registrant'] === 'cl1'
        && $request['period'] === 24
        && $request['autoRenew'] === false
        && $request['privacyProtect'] === true
        && $request['ns'] === ['ns1.example.net', 'ns2.example.net']
        && $request['contacts'] === [
            ['role' => 'ADMIN', 'handle' => 'cl1'],
            ['role' => 'TECH', 'handle' => 'cl1'],
            ['role' => 'BILLING', 'handle' => 'cl1'],
        ]);

    // The handle is remembered: a second registration must not mint a second
    // identity for the same customer.
    expect(RegistrarSettings::where('registrar', 'realtimeregister')
        ->where('setting', 'handle_client_'.$domain->client_id)->value('value'))
        ->toBe('cl1');
});

test('registering reuses the stored contact handle', function () {
    rtrSettings();
    $domain = rtrDomain();
    rtrStoreHandle($domain, 'EXISTING');

    Http::fake([
        '*/v2/domains/example.com' => Http::response(['status' => ['PENDING_VALIDATION']]),
    ]);

    $result = (new RealtimeRegisterRegistrar)->register($domain, 1);

    expect($result['success'])->toBeTrue()
        ->and($result['status'])->toBe('pending');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/contacts'));

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/domains/example.com')
        && $request['registrant'] === 'EXISTING'
        && $request['period'] === 12);
});

test('transfer sends the auth code and marks the domain pending_transfer', function () {
    rtrSettings();
    $domain = rtrDomain();
    rtrStoreHandle($domain);

    Http::fake([
        '*/v2/domains/example.com/transfer' => Http::response([
            'domainName' => 'example.com',
            'status' => 'pending',
            'requestedDate' => '2026-12-21T00:00:00Z',
        ]),
    ]);

    $result = (new RealtimeRegisterRegistrar)->transfer($domain, 'epp-secret');

    expect($result['success'])->toBeTrue()
        ->and($result['status'])->toBe('pending_transfer');

    expect($domain->fresh()->status)->toBe('pending_transfer')
        ->and($domain->fresh()->registrar)->toBe('realtimeregister');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/domains/example.com/transfer')
        && $request['customer'] === 'CUST123'
        && $request['registrant'] === 'cl1'
        && $request['authcode'] === 'epp-secret'
        && $request['autoRenew'] === false
        && $request['privacyProtect'] === true);
});

test('renew sends months and moves the expiry from the response', function () {
    rtrSettings();
    $domain = rtrDomain();
    $domain->expiry_date = '2027-03-01';
    $domain->next_due_date = '2027-03-01';
    $domain->save();

    Http::fake([
        '*/v2/domains/example.com/renew' => Http::response([
            'domainName' => 'example.com',
            'expiryDate' => '2029-03-01T00:00:00Z',
        ]),
    ]);

    $result = (new RealtimeRegisterRegistrar)->renew($domain, 2);

    expect($result['success'])->toBeTrue()
        ->and($result['expiry_date'])->toBe('2029-03-01')
        ->and($domain->fresh()->expiry_date->toDateString())->toBe('2029-03-01');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/domains/example.com/renew')
        && $request['period'] === '24'
        && isset($request['expiryDate']));
});

test('nameservers are read and written through the domain update endpoint', function () {
    rtrSettings();
    $domain = rtrDomain();

    Http::fake([
        '*/v2/domains/example.com/update' => Http::response(['domainName' => 'example.com']),
        '*/v2/domains/example.com' => Http::response(['ns' => ['ns1.example.net', 'ns2.example.net']]),
    ]);

    $module = new RealtimeRegisterRegistrar;

    expect($module->getNameservers($domain))
        ->toBe(['ns1.example.net', 'ns2.example.net']);

    expect($module->saveNameservers($domain, ['ns3.example.net', 'ns4.example.net']))->toBeTrue();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/domains/example.com/update')
        && $request['ns'] === ['ns3.example.net', 'ns4.example.net']);

    expect(json_decode($domain->fresh()->nameservers, true))
        ->toBe(['ns3.example.net', 'ns4.example.net']);
});

test('the EPP code and transfer lock come from the domain record', function () {
    rtrSettings();
    $domain = rtrDomain();

    Http::fake([
        '*/v2/domains/example.com/update' => Http::response(['domainName' => 'example.com', 'status' => ['OK']]),
        '*/v2/domains/example.com' => Http::response([
            'authcode' => 'the-code',
            'status' => ['OK', 'CLIENT_TRANSFER_PROHIBITED'],
        ]),
    ]);

    $module = new RealtimeRegisterRegistrar;

    expect($module->getEPPCode($domain))->toBe('the-code')
        ->and($module->getLockStatus($domain))->toBeTrue();

    expect($module->toggleLock($domain, false))->toBeTrue();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/domains/example.com/update')
        && $request['status'] === ['OK']);
});

test('sync maps expiry, status, privacy, lock and nameservers', function () {
    rtrSettings();
    $domain = rtrDomain();

    Http::fake([
        '*/v2/domains/example.com' => Http::response([
            'domainName' => 'example.com',
            'createdDate' => '2024-01-02T00:00:00Z',
            'expiryDate' => '2027-08-25T00:00:00Z',
            'status' => ['OK'],
            'ns' => ['ns1.example.net'],
            'privacyProtect' => true,
            'registrant' => 'cl1',
        ]),
    ]);

    $result = (new RealtimeRegisterRegistrar)->syncDomain($domain);

    expect($result['success'])->toBeTrue()
        ->and($result['registration_date'])->toBe('2024-01-02')
        ->and($result['expiry_date'])->toBe('2027-08-25')
        ->and($result['status'])->toBe('active')
        ->and($result['locked'])->toBeFalse()
        ->and($result['nameservers'])->toBe(['ns1.example.net'])
        ->and($result['id_protection'])->toBeTrue()
        ->and($result['registrar_contact_id'])->toBe('cl1');
});

test('sync maps an EXPIRED domain', function () {
    rtrSettings();
    $domain = rtrDomain();

    Http::fake([
        '*/v2/domains/example.com' => Http::response(['status' => ['EXPIRED']]),
    ]);

    expect((new RealtimeRegisterRegistrar)->syncDomain($domain)['status'])->toBe('expired');
});

test('sync maps a PENDING_TRANSFER domain', function () {
    rtrSettings();
    $domain = rtrDomain();

    Http::fake([
        '*/v2/domains/example.com' => Http::response(['status' => ['PENDING_TRANSFER']]),
    ]);

    expect((new RealtimeRegisterRegistrar)->syncDomain($domain)['status'])->toBe('pending_transfer');
});

test('a registrar error is surfaced with the API message', function () {
    rtrSettings();
    $domain = rtrDomain();
    rtrStoreHandle($domain);

    Http::fake([
        '*/v2/domains/example.com' => Http::response(['message' => 'TLD not supported'], 400),
    ]);

    $result = (new RealtimeRegisterRegistrar)->register($domain, 1);

    expect($result['success'])->toBeFalse()
        ->and($result['message'])->toContain('TLD not supported');
});

test('the connection test reaches the API', function () {
    rtrSettings();

    Http::fake([
        '*/v2/domains*' => Http::response(['entities' => [], 'pagination' => ['total' => 0]]),
    ]);

    $result = (new RealtimeRegisterRegistrar)->testConnection();

    expect($result['success'])->toBeTrue();

    Http::assertSent(fn ($request) => str_contains($request->url(), 'https://api.yoursrs-ote.com/v2/domains?limit=1'));
});

test('the module is registered with its config fields', function () {
    $module = app(ModuleRegistry::class)->getRegistrarModule('realtimeregister');

    expect($module)->toBeInstanceOf(RealtimeRegisterRegistrar::class)
        ->and(collect($module->getConfigFields())->pluck('name')->all())
        ->toBe(['api_key', 'customer', 'test_mode']);
});
