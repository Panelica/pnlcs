<?php

use App\Models\Client;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\ProvisioningService;
use Modules\Servers\Panelica\PanelicaModule;

/*
 * The email tab offers mailboxes on the domains the module says carry mail.
 * A module may have fewer of those than the account has domains (a site on a
 * panel sub-domain has none of its own), so it can name them with
 * mailDomains() and explain an empty list with mailDomainsNotice(). A module
 * with neither keeps the account's domains and the stock wording.
 */

/** A signed-in customer with a live service on a panel server. */
function mailDomainsService(): array
{
    $server = Server::create([
        'name' => 'Panel', 'hostname' => 's1.example.net', 'ip_address' => '10.0.0.9',
        'type' => 'panelica', 'username' => 'u', 'password' => 'pk', 'access_hash' => 'sk',
        'port' => 8443, 'active' => true,
    ]);
    $client = Client::factory()->create();
    $user = User::factory()->create();
    $user->clients()->attach($client->id);
    $service = Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => Product::factory()->create(['server_type' => 'panelica'])->id,
        'server_id' => $server->id, 'domain' => 'shop.example.com', 'status' => 'active',
    ]);

    return [$user, $service];
}

/** Make the page resolve the given module for every service. */
function resolveModuleAs(object $module): void
{
    $provisioning = Mockery::mock(ProvisioningService::class)->makePartial();
    $provisioning->shouldReceive('resolveModule')->andReturn($module);
    app()->instance(ProvisioningService::class, $provisioning);
}

test('the email tab offers only the domains the module says carry mail', function () {
    [$user, $service] = mailDomainsService();

    resolveModuleAs(new class extends PanelicaModule
    {
        public function hostingFeatures($service): array
        {
            return ['emails'];
        }

        public function listEmails($service): array
        {
            return [];
        }

        public function accountDomains($service): array
        {
            return ['d1' => 'shop.example.com', 'd2' => 'shop.panel.example.net'];
        }

        public function mailDomains($service): array
        {
            return ['d1' => 'shop.example.com'];
        }
    });

    $this->actingAs($user)
        ->get(route('client.services.emails', $service))
        ->assertOk()
        ->assertSee('shop.example.com')
        ->assertDontSee('shop.panel.example.net');
});

test('the module explains why no domain can carry mail', function () {
    [$user, $service] = mailDomainsService();

    resolveModuleAs(new class extends PanelicaModule
    {
        public function hostingFeatures($service): array
        {
            return ['emails'];
        }

        public function listEmails($service): array
        {
            return [];
        }

        public function mailDomains($service): array
        {
            return [];
        }

        public function mailDomainsNotice($service): ?string
        {
            return 'Mail needs a domain of your own.';
        }
    });

    $this->actingAs($user)
        ->get(route('client.services.emails', $service))
        ->assertOk()
        ->assertSee('Mail needs a domain of your own.')
        ->assertDontSee(__('client.hosting.email.no_domains'));
});

test('a module with neither method keeps the account domains and the standard wording', function () {
    [$user, $service] = mailDomainsService();
    $offer = fn (array $domains) => resolveModuleAs(new class($domains) extends PanelicaModule
    {
        public function __construct(private array $domains) {}

        public function hostingFeatures($service): array
        {
            return ['emails'];
        }

        public function listEmails($service): array
        {
            return [];
        }

        public function accountDomains($service): array
        {
            return $this->domains;
        }
    });

    $offer(['d1' => 'shop.example.com', 'd2' => 'shop.panel.example.net']);
    $this->actingAs($user)->get(route('client.services.emails', $service))
        ->assertOk()->assertSee('value="d1"', false)->assertSee('value="d2"', false);

    $offer([]);
    $this->actingAs($user)->get(route('client.services.emails', $service))
        ->assertOk()->assertSee(__('client.hosting.email.no_domains'));
});
