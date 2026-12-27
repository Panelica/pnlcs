<?php

use App\Models\Client;
use App\Models\Domain;
use App\Models\RegistrarSettings;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * A domain with no hosting behind it had nowhere to keep DNS records: the
 * domain page sent the customer to a hosting account's zone editor or showed
 * nothing (#709). A registrar that keeps a zone now offers an editor on the
 * domain itself. The records live at the registrar; the panel stores none.
 *
 * The DomainNameAPI answers below are the shapes its own client library
 * records (domainreseller/php-dna, conformance/fixtures).
 */

function dnsFixture(string $registrar = 'domainnameapi', array $attrs = []): array
{
    Sleep::fake();
    RegistrarSettings::updateOrCreate(['registrar' => 'domainnameapi', 'setting' => 'reseller_id'], ['value' => 'reseller-1']);
    RegistrarSettings::updateOrCreate(['registrar' => 'domainnameapi', 'setting' => 'api_key'], ['value' => 'key-1']);
    $user = User::factory()->create();
    $client = Client::factory()->create();
    $user->clients()->attach($client->id, ['owner' => true]);
    $domain = Domain::factory()->create(array_merge([
        'client_id' => $client->id, 'domain' => 'zone-shop.com', 'registrar' => $registrar, 'status' => 'active',
        'dns_management' => true, 'nameservers' => json_encode(['ns1.elsewhere.net', 'ns2.elsewhere.net']),
        'expiry_date' => now()->addYear(), 'next_due_date' => now()->addYear(),
    ], $attrs));

    return [$user, $domain];
}

/** The zone as GET domains/zones returns it: whole dotted names, one set per name and type. */
function dnsZone(array $extra = []): array
{
    return array_merge([
        ['name' => 'zone-shop.com.', 'ttl' => 3600, 'type' => 'A', 'changeType' => null, 'records' => [['content' => '192.0.2.1', 'disabled' => false]]],
        ['name' => 'www.zone-shop.com.', 'ttl' => 300, 'type' => 'CNAME', 'records' => [['content' => 'zone-shop.com.', 'disabled' => false]]],
        ['name' => 'zone-shop.com.', 'ttl' => 3600, 'type' => 'MX', 'records' => [['content' => '10 mx1.zone-shop.com.', 'disabled' => false], ['content' => '20 mx2.zone-shop.com.', 'disabled' => false]]],
        ['name' => 'zone-shop.com.', 'ttl' => 3600, 'type' => 'TXT', 'records' => [['content' => '"v=spf1 -all"']]],
        ['name' => 'empty.zone-shop.com.', 'ttl' => 60, 'type' => 'AAAA', 'records' => []],
    ], $extra);
}

function dnsFake(?array $zone = null, array $more = []): void
{
    Http::fake($more + [
        '*domains/zones/apply*' => Http::response(['nameServersChanged' => true, 'previousNameServers' => ['ns1.elsewhere.net'], 'currentNameServers' => ['eu.apiname.com', 'tr.apiname.com'], 'systemNameServers' => ['tr.apiname.com', 'eu.apiname.com']]),
        '*domains/zones*' => fn (Request $r) => $r->method() === 'GET' ? Http::response($zone ?? dnsZone()) : Http::response('', 200),
        '*' => Http::response([], 200),
    ]);
}

/** The id the editor posts back for one listed record. */
function dnsRecordId($user, Domain $domain, string $type, string $content): string
{
    $records = test()->actingAs($user)->get(route('client.domains.dns', $domain))->viewData('records');

    return collect($records)->first(fn ($r) => $r['type'] === $type && $r['content'] === $content)['id'];
}

function dnsWrites(): Collection
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => $r->method() !== 'GET' && str_contains($r->url(), 'domains/zones'))->values();
}

it('offers the editor on a domain with no hosting and lists the zone under names relative to the domain', function () {
    dnsFake();
    [$user, $domain] = dnsFixture();

    test()->actingAs($user)->get(route('client.domains.show', $domain))->assertOk()->assertSee(route('client.domains.dns', $domain), false);

    $response = test()->actingAs($user)->get(route('client.domains.dns', $domain))->assertOk()->assertSee('192.0.2.1')->assertSee('mx2.zone-shop.com.');
    $records = collect($response->viewData('records'));

    expect($records)->toHaveCount(5)
        ->and($records->pluck('type')->all())->toBe(['A', 'CNAME', 'MX', 'MX', 'TXT'])
        ->and($records->firstWhere('type', 'CNAME')['name'])->toBe('www')
        ->and($records->firstWhere('type', 'A')['name'])->toBe('@')
        ->and($records->where('type', 'MX')->pluck('priority', 'content')->all())->toBe(['mx1.zone-shop.com.' => 10, 'mx2.zone-shop.com.' => 20]);
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), 'domains/zones') && $r['domainName'] === 'zone-shop.com');
});

it('offers nothing without the capability, without DNS management on the domain, or to another customer', function () {
    dnsFake();
    [$user, $domain] = dnsFixture();
    [$user2, $manual] = dnsFixture('manual', ['domain' => 'manual-zone.com']);
    [$user3, $unsold] = dnsFixture('domainnameapi', ['domain' => 'unsold-zone.com', 'dns_management' => false]);

    test()->actingAs($user2)->get(route('client.domains.show', $manual))->assertDontSee(route('client.domains.dns', $manual), false);
    test()->actingAs($user2)->get(route('client.domains.dns', $manual))->assertRedirect(route('client.domains.show', $manual));
    test()->actingAs($user3)->get(route('client.domains.show', $unsold))->assertDontSee(route('client.domains.dns', $unsold), false);
    test()->actingAs($user3)->post(route('client.domains.dns.store', $unsold), ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.10', 'ttl' => 3600])->assertRedirect(route('client.domains.show', $unsold));
    test()->actingAs($user2)->get(route('client.domains.dns', $domain))->assertForbidden();
    test()->actingAs($user2)->post(route('client.domains.dns.store', $domain), ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.10', 'ttl' => 3600])->assertForbidden();

    expect(dnsWrites())->toBeEmpty();
});

it('adds a record under a new name with the name relative, and never moves the nameservers while saving', function () {
    dnsFake();
    [$user, $domain] = dnsFixture();

    test()->actingAs($user)->post(route('client.domains.dns.store', $domain), ['type' => 'A', 'name' => 'Shop.zone-shop.com.', 'content' => '203.0.113.10', 'ttl' => 600])
        ->assertRedirect(route('client.domains.dns', $domain))->assertSessionHas('success');

    $writes = dnsWrites();
    expect($writes)->toHaveCount(1)
        ->and($writes[0]->method())->toBe('POST')
        ->and($writes[0]->url())->toContain('domains/zones?domainName=zone-shop.com')
        ->and($writes[0]['zoneStruct'])->toBe(['name' => 'shop', 'ttl' => 600, 'type' => 'A', 'contents' => ['203.0.113.10']]);
    expect($domain->fresh()->nameserverList())->toBe(['ns1.elsewhere.net', 'ns2.elsewhere.net']);
});

it('adds a value to a name that already has one by writing the whole set, since the registrar replaces it', function () {
    dnsFake();
    [$user, $domain] = dnsFixture();

    test()->actingAs($user)->post(route('client.domains.dns.store', $domain), ['type' => 'MX', 'name' => '@', 'content' => 'mx3.zone-shop.com', 'priority' => 30, 'ttl' => 3600])->assertSessionHas('success');

    expect(dnsWrites()[0]['zoneStruct'])->toBe(['name' => '', 'ttl' => 3600, 'type' => 'MX', 'contents' => ['10 mx1.zone-shop.com.', '20 mx2.zone-shop.com.', '30 mx3.zone-shop.com']]);
});

it('refuses a value the name already holds, however the registrar spells it', function () {
    dnsFake();
    [$user, $domain] = dnsFixture();

    test()->actingAs($user)->post(route('client.domains.dns.store', $domain), ['type' => 'TXT', 'name' => '', 'content' => 'v=spf1 -all', 'ttl' => 3600])->assertSessionHas('error');
    test()->actingAs($user)->post(route('client.domains.dns.store', $domain), ['type' => 'MX', 'name' => '', 'content' => 'MX1.zone-shop.com', 'priority' => 10, 'ttl' => 3600])->assertSessionHas('error');

    expect(dnsWrites())->toBeEmpty();
});

it('changes one value and keeps its siblings', function () {
    dnsFake();
    [$user, $domain] = dnsFixture();
    $id = dnsRecordId($user, $domain, 'MX', 'mx2.zone-shop.com.');

    test()->actingAs($user)->put(route('client.domains.dns.update', $domain), ['record_id' => $id, 'type' => 'MX', 'content' => 'backup.zone-shop.com.', 'priority' => 50, 'ttl' => 1800])
        ->assertRedirect(route('client.domains.dns', $domain))->assertSessionHas('success');

    expect(dnsWrites()[0]['zoneStruct'])->toBe(['name' => '', 'ttl' => 1800, 'type' => 'MX', 'contents' => ['10 mx1.zone-shop.com.', '50 backup.zone-shop.com.']]);
});

it('deletes one value of several by writing the rest, and the last one by deleting the set under its whole name', function () {
    dnsFake();
    [$user, $domain] = dnsFixture();

    test()->actingAs($user)->delete(route('client.domains.dns.destroy', $domain), ['record_id' => dnsRecordId($user, $domain, 'MX', 'mx1.zone-shop.com.')])->assertSessionHas('success');
    test()->actingAs($user)->delete(route('client.domains.dns.destroy', $domain), ['record_id' => dnsRecordId($user, $domain, 'CNAME', 'zone-shop.com.')])->assertSessionHas('success');

    $writes = dnsWrites();
    expect($writes)->toHaveCount(2)
        ->and($writes[0]->method())->toBe('POST')
        ->and($writes[0]['zoneStruct'])->toBe(['name' => '', 'ttl' => 3600, 'type' => 'MX', 'contents' => ['20 mx2.zone-shop.com.']])
        ->and($writes[1]->method())->toBe('DELETE');
    parse_str((string) parse_url($writes[1]->url(), PHP_URL_QUERY), $query);
    expect($query)->toBe(['domainName' => 'zone-shop.com', 'Name' => 'www.zone-shop.com.', 'Record' => 'zone-shop.com.', 'RecordType' => 'CNAME']);
});

it('shows a record it cannot write back whole and leaves it alone', function () {
    // A write carries values only: rewriting a set would switch a disabled
    // value back on. A type the editor does not manage is the same case.
    dnsFake(dnsZone([
        ['name' => 'old.zone-shop.com.', 'ttl' => 3600, 'type' => 'A', 'records' => [['content' => '192.0.2.7', 'disabled' => false], ['content' => '192.0.2.8', 'disabled' => true]]],
        ['name' => '_443._tcp.zone-shop.com.', 'ttl' => 3600, 'type' => 'TLSA', 'records' => [['content' => '3 1 1 abcdef', 'disabled' => false]]],
    ]));
    [$user, $domain] = dnsFixture();

    $records = collect(test()->actingAs($user)->get(route('client.domains.dns', $domain))->assertSee('192.0.2.8')->assertSee('3 1 1 abcdef')->viewData('records'));
    expect($records->firstWhere('content', '192.0.2.7')['editable'])->toBeFalse()
        ->and($records->firstWhere('type', 'TLSA')['editable'])->toBeFalse()
        ->and($records->firstWhere('content', '192.0.2.1')['editable'])->toBeTrue();

    test()->actingAs($user)->delete(route('client.domains.dns.destroy', $domain), ['record_id' => $records->firstWhere('content', '192.0.2.7')['id']])->assertSessionHas('error');
    test()->actingAs($user)->post(route('client.domains.dns.store', $domain), ['type' => 'A', 'name' => 'old', 'content' => '192.0.2.9', 'ttl' => 3600])->assertSessionHas('error');
    test()->actingAs($user)->post(route('client.domains.dns.store', $domain), ['type' => 'TLSA', 'name' => 'x', 'content' => '3 1 1 ff', 'ttl' => 3600])->assertSessionHasErrors('type');

    expect(dnsWrites())->toBeEmpty();
});

it('refuses a bad address, a name outside the domain and a mail record with no priority before calling the registrar', function () {
    dnsFake();
    [$user, $domain] = dnsFixture();
    $post = fn (array $data) => test()->actingAs($user)->post(route('client.domains.dns.store', $domain), $data + ['ttl' => 3600]);

    $post(['type' => 'A', 'name' => 'www', 'content' => '999.1.1.1'])->assertSessionHasErrors('content');
    $post(['type' => 'AAAA', 'name' => 'www', 'content' => '203.0.113.10'])->assertSessionHasErrors('content');
    $post(['type' => 'A', 'name' => '-bad', 'content' => '203.0.113.10'])->assertSessionHasErrors('name');
    $post(['type' => 'A', 'name' => 'www.other.com/x', 'content' => '203.0.113.10'])->assertSessionHasErrors('name');
    $post(['type' => 'MX', 'name' => '', 'content' => 'mx9.zone-shop.com'])->assertSessionHasErrors('priority');
    $post(['type' => 'A', 'name' => 'www', 'content' => '203.0.113.10', 'ttl' => 5])->assertSessionHasErrors('ttl');

    Http::assertNothingSent();

    // An underscore label and a wildcard are names a zone holds.
    $post(['type' => 'TXT', 'name' => '_dmarc', 'content' => 'v=DMARC1; p=none'])->assertSessionHas('success');
    $post(['type' => 'A', 'name' => '*', 'content' => '203.0.113.10'])->assertSessionHas('success');
});

it('says the zone could not be read and writes nothing blind', function () {
    dnsFake(null, ['*domains/zones*' => Http::response(['error' => ['code' => 'Dna.DomainService:General:10001', 'message' => 'An internal error has occurred.']], 500)]);
    [$user, $domain] = dnsFixture();

    test()->actingAs($user)->get(route('client.domains.dns', $domain))->assertOk()->assertSee(__('client.domains.dns_unreadable'));
    test()->actingAs($user)->post(route('client.domains.dns.store', $domain), ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.10', 'ttl' => 3600])->assertSessionHas('error');

    expect(dnsWrites())->toBeEmpty();
});

it('says so when the registrar refuses a write', function () {
    Sleep::fake();
    Http::fake([
        '*domains/zones*' => fn (Request $r) => $r->method() === 'GET' ? Http::response(dnsZone()) : Http::response(['error' => ['code' => 'ZoneClient:10011', 'message' => 'You have entered an invalid value.']], 400),
        '*' => Http::response([], 200),
    ]);
    [$user, $domain] = dnsFixture();

    test()->actingAs($user)->post(route('client.domains.dns.store', $domain), ['type' => 'A', 'name' => 'www2', 'content' => '203.0.113.10', 'ttl' => 3600])
        ->assertSessionHas('error', fn ($message) => str_contains($message, 'You have entered an invalid value.'));
});

it('points the domain at the registrar\'s nameservers only when asked, and records what the registrar answered', function () {
    dnsFake();
    [$user, $domain] = dnsFixture();

    test()->actingAs($user)->post(route('client.domains.dns.nameservers', $domain))
        ->assertRedirect(route('client.domains.dns', $domain))->assertSessionHas('success', fn ($message) => str_contains($message, 'eu.apiname.com'));

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), 'domains/zones/apply?domainName=zone-shop.com'));
    expect($domain->fresh()->nameserverList())->toBe(['eu.apiname.com', 'tr.apiname.com']);
});

it('keeps zone calls a second apart, which is what the registrar\'s gateway allows', function () {
    dnsFake();
    [$user, $domain] = dnsFixture();

    test()->actingAs($user)->post(route('client.domains.dns.store', $domain), ['type' => 'A', 'name' => 'paced', 'content' => '203.0.113.10', 'ttl' => 3600])->assertSessionHas('success');

    Sleep::assertSleptTimes(1);
});

it('opens the editor for a domain ordered in the shop when its extension is sold with DNS management', function (bool $sold) {
    [$user, $domain] = dnsFixture();
    dnsFake();
    \App\Models\Currency::where('is_default', true)->first()
        ?? \App\Models\Currency::create(['code' => 'EUR', 'prefix' => '€', 'suffix' => '', 'rate' => 1, 'is_default' => true]);
    \App\Models\DomainPricing::updateOrCreate(['extension' => '.com'], [
        'register_price' => 12, 'transfer_price' => 10, 'renew_price' => 14, 'enabled' => true, 'min_years' => 1, 'max_years' => 10,
        'auto_registrar' => 'domainnameapi', 'dns_management' => $sold,
    ]);

    $carts = app(\App\Services\CartService::class);
    $cart = $carts->addDomain($carts->getOrCreateCart($domain->client_id), 'ordered-zone.com', 'register', 1);
    $carts->checkout($cart->fresh(), $domain->client_id, 'banktransfer');

    $ordered = Domain::where('domain', 'ordered-zone.com')->sole();
    expect($ordered->dns_management)->toBe($sold);

    $ordered->update(['status' => 'active']);
    $page = $this->actingAs($user)->get(route('client.domains.dns', $ordered));
    $sold ? $page->assertOk() : $page->assertRedirect(route('client.domains.show', $ordered));
})->with(['sold with it' => true, 'sold without it' => false]);

it('lets the operator set DNS management on an extension, and leaves it alone when the form does not send it', function () {
    $admin = \App\Models\Admin::factory()->create();
    $prices = ['register_price' => 12, 'transfer_price' => 10, 'renew_price' => 14];
    $flag = fn () => \App\Models\DomainPricing::where('extension', '.dnsflag')->sole()->dns_management;

    $this->actingAs($admin, 'admin')->get(route('admin.config.domain-pricing'))->assertOk()->assertSee('name="dns_management"', false);

    $this->post(route('admin.config.domain-pricing.store'), ['extension' => '.dnsflag', 'dns_management' => '1'] + $prices)->assertSessionHasNoErrors();
    expect($flag())->toBeTrue();

    $row = \App\Models\DomainPricing::where('extension', '.dnsflag')->sole();
    $this->put(route('admin.config.domain-pricing.update', $row), ['extension' => '.dnsflag'] + $prices)->assertSessionHasNoErrors();
    expect($flag())->toBeTrue();

    $this->put(route('admin.config.domain-pricing.update', $row), ['extension' => '.dnsflag', 'dns_management' => '0'] + $prices)->assertSessionHasNoErrors();
    expect($flag())->toBeFalse();
});
