<?php

use App\Models\Client;
use App\Models\ConfigOption;
use App\Models\ConfigOptionGroup;
use App\Models\ConfigOptionLink;
use App\Models\ConfigOptionSub;
use App\Models\Currency;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceConfigOption;
use App\Models\Upgrade;
use App\Models\User;
use App\Services\Module\ModuleRegistry;
use App\Services\UpgradeService;
use Modules\Servers\Custom\CustomModule;

/*
 * The options of a service that moves to another product.
 *
 * Plans that price their options by plan (a remote copy at 70% of the plan)
 * each have their own option group. A move used to drop every option of the
 * old plan from the price, the new plan offering "other" options, while the
 * server went on providing them. Now an option the new plan sells under the
 * same name is carried over at the new plan's price, and on the change page
 * the customer chooses which to keep.
 */

/** A plan with its own "Remote copy" (None / Yes) and "Extra accounts" options. */
function pcoPlan(string $name, float $monthly, float $copy, Currency $currency): array
{
    $product = Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id, 'name' => $name, 'server_type' => null, 'tax' => false, 'hidden' => false]);
    Pricing::updateOrCreate(['type' => 'product', 'rel_id' => $product->id, 'currency_id' => $currency->id], ['monthly' => $monthly]);

    $group = ConfigOptionGroup::create(['name' => 'Add-ons of '.$name]);
    ConfigOptionLink::create(['group_id' => $group->id, 'product_id' => $product->id]);
    $option = ConfigOption::create(['group_id' => $group->id, 'option_name' => 'addon|Remote copy', 'option_type' => 'dropdown', 'sort_order' => 1]);
    $none = ConfigOptionSub::create(['config_id' => $option->id, 'option_name' => 'none|None', 'sort_order' => 1]);
    $yes = ConfigOptionSub::create(['config_id' => $option->id, 'option_name' => 'Copy|Yes', 'sort_order' => 2]);
    $accounts = ConfigOption::create(['group_id' => $group->id, 'option_name' => 'addon|Extra accounts', 'option_type' => 'dropdown', 'sort_order' => 2]);
    $noAccounts = ConfigOptionSub::create(['config_id' => $accounts->id, 'option_name' => 'none|None', 'sort_order' => 1]);
    $moreAccounts = ConfigOptionSub::create(['config_id' => $accounts->id, 'option_name' => 'Accounts|+10 accounts', 'sort_order' => 2]);
    foreach ([[$none, 0], [$yes, $copy], [$noAccounts, 0], [$moreAccounts, 4]] as [$sub, $price]) {
        Pricing::updateOrCreate(['type' => ConfigOptionSub::PRICING_TYPE, 'rel_id' => $sub->id, 'currency_id' => $currency->id], ['monthly' => $price]);
    }

    return compact('product', 'option', 'none', 'yes', 'accounts', 'noAccounts', 'moreAccounts');
}

function pco(): array
{
    $currency = Currency::where('is_default', true)->first()
        ?? Currency::create(['code' => 'USD', 'prefix' => '$', 'suffix' => '', 'rate' => 1, 'is_default' => true]);
    $small = pcoPlan('Backup 100', 20, 14, $currency);
    $large = pcoPlan('Backup 500', 50, 35, $currency);

    $user = User::factory()->create();
    $client = Client::factory()->create();
    $user->clients()->attach($client->id, ['owner' => true]);
    $service = Service::factory()->create([
        'client_id' => $client->id, 'product_id' => $small['product']->id, 'server_id' => null, 'status' => 'active', 'amount' => 34,
        'billing_cycle' => 'Monthly', 'next_due_date' => now()->addDays(15),
    ]);
    ServiceConfigOption::create(['service_id' => $service->id, 'config_id' => $small['option']->id, 'option_id' => $small['yes']->id, 'qty' => 1, 'unit_price' => 14]);
    ServiceConfigOption::create(['service_id' => $service->id, 'config_id' => $small['accounts']->id, 'option_id' => $small['noAccounts']->id, 'qty' => 1, 'unit_price' => 0]);

    return compact('user', 'service', 'small', 'large');
}

it('carries an option over to the same-named option of the new plan, at the new plan\'s price', function () {
    $fx = pco();
    $upgrades = app(UpgradeService::class);

    expect($upgrades->carriedSelection($fx['service'], $fx['large']['product']))->toBe([
        $fx['large']['option']->id => $fx['large']['yes']->id,
        $fx['large']['accounts']->id => $fx['large']['noAccounts']->id,
    ])->and($upgrades->calculateProration($fx['service'], $fx['large']['product'])['new_recurring'])->toBe(85.0);

    $result = $upgrades->requestProductChange($fx['service'], $fx['large']['product']);
    expect($result['success'])->toBeTrue()->and($result['invoice'])->not->toBeNull();

    $upgrades->apply($result['upgrade']);
    $service = $fx['service']->fresh();

    expect($service->product_id)->toBe($fx['large']['product']->id)
        ->and((float) $service->amount)->toBe(85.0)
        ->and(ServiceConfigOption::where('service_id', $service->id)->pluck('unit_price', 'option_id')->map(fn ($p) => (float) $p)->all())
        ->toBe([$fx['large']['yes']->id => 35.0, $fx['large']['noAccounts']->id => 0.0]);
});

it('lets the customer choose again on the change page which options to keep', function () {
    $fx = pco();
    $large = $fx['large'];

    test()->actingAs($fx['user'])->get(route('client.services.upgrade', $fx['service']))->assertOk()
        ->assertSee(__('client.services.plan_options_hint'))
        ->assertSee('name="plan_options['.$large['product']->id.']['.$large['option']->id.']"', false)
        ->assertSee('value="'.$large['yes']->id.'" selected', false);

    // Without the remote copy, with more accounts: 50 + 4, against 34 now.
    test()->actingAs($fx['user'])->post(route('client.services.upgrade.process', $fx['service']), [
        'new_product_id' => $large['product']->id,
        'plan_options_shown' => [$large['product']->id => 1],
        'plan_options' => [$large['product']->id => [$large['option']->id => $large['none']->id, $large['accounts']->id => $large['moreAccounts']->id]],
    ])->assertRedirect()->assertSessionMissing('error');

    $upgrade = Upgrade::where('rel_id', $fx['service']->id)->sole();
    expect((float) $upgrade->amount)->toBe(10.0);

    app(UpgradeService::class)->apply($upgrade);
    expect((float) $fx['service']->fresh()->amount)->toBe(54.0)
        ->and(ServiceConfigOption::where('service_id', $fx['service']->id)->pluck('option_id')->sort()->values()->all())
        ->toBe(collect([$large['none']->id, $large['moreAccounts']->id])->sort()->values()->all());
});

it('refuses a choice the new plan does not offer', function () {
    $fx = pco();

    test()->actingAs($fx['user'])->post(route('client.services.upgrade.process', $fx['service']), [
        'new_product_id' => $fx['large']['product']->id,
        'plan_options_shown' => [$fx['large']['product']->id => 1],
        'plan_options' => [$fx['large']['product']->id => [$fx['large']['option']->id => $fx['small']['yes']->id, $fx['large']['accounts']->id => $fx['large']['noAccounts']->id]],
    ])->assertSessionHas('error');

    expect($fx['service']->fresh()->product_id)->toBe($fx['small']['product']->id)
        ->and(Upgrade::where('rel_id', $fx['service']->id)->count())->toBe(0);
});

/** A server module that may refuse a package change, and warns what dropping an option loses. */
class PlanChangeTestModule extends CustomModule
{
    public static bool $refuse = false;

    public function getModuleName(): string
    {
        return 'planchangetest';
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return self::$refuse
            ? ['success' => false, 'message' => 'The account uses more space than the smaller plan has.']
            : ['success' => true];
    }

    public function optionRemovalWarnings(Service $service): array
    {
        return ['Dropping the remote copy deletes the copies kept so far.', '', ['not a line']];
    }
}

/** pco() with the service on a server of PlanChangeTestModule, moving down to the small plan. */
function pcoOnServer(): array
{
    PlanChangeTestModule::$refuse = false;
    app(ModuleRegistry::class)->registerServer('planchangetest', PlanChangeTestModule::class);
    $fx = pco();
    $server = Server::factory()->create(['type' => 'planchangetest', 'hostname' => 'node1.example.net', 'ip_address' => '198.51.100.10', 'active' => true]);
    $fx['small']['product']->update(['server_type' => 'planchangetest']);
    $fx['large']['product']->update(['server_type' => 'planchangetest']);
    ServiceConfigOption::where('service_id', $fx['service']->id)->delete();
    $fx['service']->update(['product_id' => $fx['large']['product']->id, 'server_id' => $server->id, 'amount' => 85]);
    ServiceConfigOption::create(['service_id' => $fx['service']->id, 'config_id' => $fx['large']['option']->id, 'option_id' => $fx['large']['yes']->id, 'qty' => 1, 'unit_price' => 35]);
    ServiceConfigOption::create(['service_id' => $fx['service']->id, 'config_id' => $fx['large']['accounts']->id, 'option_id' => $fx['large']['noAccounts']->id, 'qty' => 1, 'unit_price' => 0]);

    return $fx;
}

it('leaves product, price and options alone when the server refuses a change nobody paid for', function () {
    $fx = pcoOnServer();
    PlanChangeTestModule::$refuse = true;

    $result = app(UpgradeService::class)->requestProductChange($fx['service'], $fx['small']['product']);

    $service = $fx['service']->fresh();
    expect($result['success'])->toBeFalse()
        ->and($result['message'])->toContain('The account uses more space than the smaller plan has.')
        ->and($service->product_id)->toBe($fx['large']['product']->id)
        ->and((float) $service->amount)->toBe(85.0)
        ->and(ServiceConfigOption::where('service_id', $service->id)->pluck('option_id')->sort()->values()->all())
        ->toBe(collect([$fx['large']['yes']->id, $fx['large']['noAccounts']->id])->sort()->values()->all())
        ->and(Upgrade::where('rel_id', $service->id)->value('status'))->toBe('cancelled');
});

it('moves down at once when the server agrees, with the options carried over', function () {
    $fx = pcoOnServer();

    $result = app(UpgradeService::class)->requestProductChange($fx['service'], $fx['small']['product']);

    $service = $fx['service']->fresh();
    expect($result['success'])->toBeTrue()
        ->and($result['applied'])->toBeTrue()
        ->and($service->product_id)->toBe($fx['small']['product']->id)
        ->and((float) $service->amount)->toBe(34.0);
});

it('shows on the change page what the module says dropping an option loses', function () {
    $fx = pcoOnServer();

    test()->actingAs($fx['user'])->get(route('client.services.upgrade', $fx['service']))->assertOk()
        ->assertSee('Dropping the remote copy deletes the copies kept so far.');
});
