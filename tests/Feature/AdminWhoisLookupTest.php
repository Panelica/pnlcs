<?php

use App\Http\Controllers\Admin\WhoisController;
use App\Models\Admin;
use App\Models\AdminRole;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * The admin WHOIS tool kept a server list of its own, last touched before the
 * availability search's list was corrected against IANA (#480). It still sent
 * .tr to a server that no longer answers, knew no second-level name unless
 * the suffix was listed, and asked port 43 of registries that have closed it
 * (.dev, .app, .info, the Identity Digital TLDs), which answer over RDAP.
 */
function whoisToolAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
}

/** Records the port-43 server asked instead of opening a socket. */
function fakeWhoisSocket(): ArrayObject
{
    $asked = new ArrayObject;
    app()->bind(WhoisController::class, fn () => new class($asked) extends WhoisController
    {
        public function __construct(private ArrayObject $asked) {}

        protected function doWhoisLookup(string $domain, string $server): string
        {
            $this->asked->append($server);

            return "Registrar: Example Registrar\nName Server: ns1.example.net\n";
        }
    });

    return $asked;
}

test('a name is asked of the server the availability search uses', function (string $domain, string $server) {
    $asked = fakeWhoisSocket();
    Http::fake();

    $this->actingAs(whoisToolAdmin(), 'admin')->post(route('admin.whois.lookup'), ['domain' => $domain])
        ->assertOk()->assertSee($server)->assertSee('Example Registrar');

    expect($asked->getArrayCopy())->toBe([$server]);
    Http::assertNothingSent();
})->with([
    'TRABIS runs .tr' => ['ornek.com.tr', 'whois.trabis.gov.tr'],
    '.org moved' => ['https://www.example.org/', 'whois.publicinterestregistry.org'],
    'a second-level name' => ['example.co.uk', 'whois.nic.uk'],
    'a registry the old list did not know' => ['example.se', 'whois.iis.se'],
]);

test('a registry without port-43 WHOIS is asked over RDAP', function () {
    $asked = fakeWhoisSocket();
    Cache::put('rdap.dns-bootstrap', ['dev' => 'https://rdap.registry.example/'], 600);
    Http::fake(['rdap.registry.example/domain/example.dev' => Http::response([
        'objectClassName' => 'domain', 'ldhName' => 'example.dev', 'status' => ['client transfer prohibited'],
        'events' => [
            ['eventAction' => 'registration', 'eventDate' => '2019-02-28T16:00:00Z'],
            ['eventAction' => 'expiration', 'eventDate' => '2027-02-28T16:00:00Z'],
        ],
        'nameservers' => [['ldhName' => 'NS1.EXAMPLE.NET'], ['ldhName' => 'ns2.example.net']],
        'entities' => [['roles' => ['registrar'], 'publicIds' => [['type' => 'IANA Registrar ID', 'identifier' => '292']],
            'vcardArray' => ['vcard', [['version', [], 'text', '4.0'], ['fn', [], 'text', 'Example Registrar LLC']]]]],
        'secureDNS' => ['delegationSigned' => false],
    ], 200, ['Content-Type' => 'application/rdap+json'])]);

    $this->actingAs(whoisToolAdmin(), 'admin')->post(route('admin.whois.lookup'), ['domain' => 'Example.DEV'])
        ->assertOk()
        ->assertSee('rdap.registry.example')
        ->assertSee('Example Registrar LLC')
        ->assertSee('2027-02-28T16:00:00Z')
        ->assertSee('ns1.example.net')
        ->assertSee('client transfer prohibited')
        ->assertSee('&quot;objectClassName&quot;: &quot;domain&quot;', false);

    expect($asked->count())->toBe(0);
});

test('a name the registry does not have shows the registry\'s own answer', function () {
    fakeWhoisSocket();
    Cache::put('rdap.dns-bootstrap', ['dev' => 'https://rdap.registry.example/'], 600);
    Http::fake(['*' => Http::response(['errorCode' => 404, 'title' => 'Object not found'], 404, ['Content-Type' => 'application/rdap+json'])]);

    $this->actingAs(whoisToolAdmin(), 'admin')->post(route('admin.whois.lookup'), ['domain' => 'free-name.dev'])
        ->assertOk()->assertSee('Object not found')->assertDontSee(__('admin.whois.registered'));
});

test('a TLD with neither says so', function () {
    $asked = fakeWhoisSocket();
    Cache::put('rdap.dns-bootstrap', ['dev' => 'https://rdap.registry.example/'], 600);
    Http::fake();

    $this->actingAs(whoisToolAdmin(), 'admin')->post(route('admin.whois.lookup'), ['domain' => 'example.unknownzz'])
        ->assertOk()->assertSee(__('messages.whois.no_server_known', ['tld' => 'unknownzz']));

    expect($asked->count())->toBe(0);
    Http::assertNothingSent();
});

test('what is typed never reaches the RDAP address unchecked', function () {
    fakeWhoisSocket();
    Cache::put('rdap.dns-bootstrap', ['dev' => 'https://rdap.registry.example/'], 600);
    Http::fake();

    $this->actingAs(whoisToolAdmin(), 'admin')->post(route('admin.whois.lookup'), ['domain' => 'a/../../admin?x=.dev'])->assertOk();

    Http::assertNothingSent();
});

test('the tool keeps no server list of its own', function () {
    expect(file_get_contents(app_path('Http/Controllers/Admin/WhoisController.php')))
        ->not->toContain('whois.nic.tr')->not->toContain('whoisServers');
});
