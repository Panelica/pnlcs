<?php

use App\Models\Client;
use App\Models\Domain;
use App\Models\DomainPricing;
use App\Models\Product;
use App\Models\Service;

/*
 * A domain free with a product that renews it free too stays free while that
 * service is active on a cycle the product gives it on, and from its next
 * renewal is charged at the list price once it is not. A domain at no charge
 * never reaches a renewal invoice, so the command renews it at the registrar
 * itself.
 */

function includedHosting(array $service = [], array $product = []): Service
{
    $client = Client::factory()->create();
    $product = Product::factory()->create(array_merge([
        'type' => 'hosting', 'free_domain' => true, 'free_domain_tlds' => '.example',
        'free_domain_cycles' => 'annually,biennially', 'free_domain_renewals' => true,
    ], $product));

    return Service::factory()->create(array_merge([
        'client_id' => $client->id, 'product_id' => $product->id, 'domain' => 'shop.example',
        'billing_cycle' => 'Annually', 'status' => 'active',
    ], $service));
}

function includedDomain(Service $hosting, array $domain = []): Domain
{
    DomainPricing::updateOrCreate(['extension' => '.example'], ['register_price' => 12, 'transfer_price' => 10, 'renew_price' => 14, 'privacy_price' => 3, 'enabled' => true]);

    return Domain::create(array_merge([
        'client_id' => $hosting->client_id, 'domain' => 'shop.example', 'registrar' => 'manual', 'status' => 'active',
        'payment_method' => 'banktransfer', 'registration_period' => 1, 'recurring_amount' => 0,
        'expiry_date' => now()->addDays(10)->toDateString(), 'next_due_date' => now()->addDays(10)->toDateString(),
        'included_with_service_id' => $hosting->id,
    ], $domain));
}

it('renews an included domain at the registrar while its service qualifies', function () {
    $domain = includedDomain(includedHosting());

    $this->artisan('pnlcs:included-domains')->expectsOutputToContain('shop.example: included, renewed at the registrar')->assertSuccessful();

    expect($domain->fresh()->expiry_date->toDateString())->toBe(now()->addDays(10)->addYear()->toDateString())
        ->and((float) $domain->fresh()->recurring_amount)->toBe(0.0);
});

it('leaves an included domain alone until it is close to due', function () {
    $domain = includedDomain(includedHosting(), ['expiry_date' => now()->addMonth()->toDateString(), 'next_due_date' => now()->addMonth()->toDateString()]);

    $this->artisan('pnlcs:included-domains')->assertSuccessful();

    expect($domain->fresh()->expiry_date->toDateString())->toBe(now()->addMonth()->toDateString());
});

it('charges the list price from the next renewal once the service no longer qualifies', function (array $service, array $product) {
    $domain = includedDomain(includedHosting($service, $product), ['id_protection' => true, 'next_due_date' => now()->addMonths(2)->toDateString()]);

    $this->artisan('pnlcs:included-domains')->expectsOutputToContain('renewal at the list price 17')->assertSuccessful();

    expect($domain->fresh())
        ->recurring_amount->toEqual('17.00')
        ->included_with_service_id->toBeNull()
        ->expiry_date->toDateString()->toBe(now()->addDays(10)->toDateString());
})->with([
    'terminated' => [['status' => 'terminated'], []],
    'moved to a cycle not listed' => [['billing_cycle' => 'Monthly'], []],
    'free renewals switched off on the product' => [[], ['free_domain_renewals' => false]],
]);

it('finds the list price of a domain stored with capitals', function () {
    $domain = includedDomain(includedHosting(['status' => 'terminated']), ['domain' => 'Shop.EXAMPLE', 'next_due_date' => now()->addMonths(2)->toDateString()]);

    $this->artisan('pnlcs:included-domains')->expectsOutputToContain('renewal at the list price 14')->assertSuccessful();

    expect($domain->fresh()->recurring_amount)->toEqual('14.00');
});

it('changes nothing on a dry run', function () {
    $domain = includedDomain(includedHosting(['status' => 'terminated']));

    $this->artisan('pnlcs:included-domains', ['--dry-run' => true])->assertSuccessful();

    expect($domain->fresh())->recurring_amount->toEqual('0.00')->included_with_service_id->not->toBeNull();
});
