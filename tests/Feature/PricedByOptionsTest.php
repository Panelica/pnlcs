<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\ConfigOption;
use App\Models\ConfigOptionGroup;
use App\Models\ConfigOptionLink;
use App\Models\ConfigOptionSub;
use App\Models\Currency;
use App\Models\GatewaySettings;
use App\Models\Order;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceConfigOption;
use App\Services\BillingCycleChange;
use App\Services\CartService;
use App\Services\UpgradeService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/*
 * A product that costs nothing by itself and is priced by the options chosen
 * (a licence whose price is its modules'). The cart refused any recurring
 * product at zero, so such a product could not be sold at all.
 */

/** @param  array<string, float>  $product */
function pboPrice(string $type, int $id, array $product): void
{
    $currency = Currency::where('is_default', true)->first()
        ?? Currency::create(['code' => 'EUR', 'prefix' => '€', 'suffix' => '', 'rate' => 1, 'is_default' => true]);

    Pricing::updateOrCreate(['type' => $type, 'rel_id' => $id, 'currency_id' => $currency->id],
        $product + ['monthly' => -1, 'quarterly' => -1, 'semiannually' => -1, 'annually' => -1, 'biennially' => -1, 'triennially' => -1]);
}

/** @return array{product: Product, option: ConfigOption, none: ConfigOptionSub, module: ConfigOptionSub} */
function pboProduct(bool $marked = true): array
{
    $product = Product::factory()->create([
        'group_id' => ProductGroup::factory()->create(['hidden' => false])->id, 'type' => 'other', 'server_type' => null,
        'pay_type' => 'recurring', 'hidden' => false, 'retired' => false, 'tax' => false,
        'config_options' => $marked ? ['priced_by_options' => true] : [],
    ]);
    pboPrice('product', $product->id, ['monthly' => 0, 'annually' => 0]);

    $group = ConfigOptionGroup::create(['name' => 'Modules']);
    ConfigOptionLink::create(['group_id' => $group->id, 'product_id' => $product->id]);
    $option = ConfigOption::create(['group_id' => $group->id, 'option_name' => 'Logs', 'option_type' => 'dropdown', 'sort_order' => 1]);
    $none = ConfigOptionSub::create(['config_id' => $option->id, 'option_name' => 'None', 'sort_order' => 1]);
    $module = ConfigOptionSub::create(['config_id' => $option->id, 'option_name' => '25 devices', 'sort_order' => 2]);
    pboPrice(ConfigOptionSub::PRICING_TYPE, $none->id, ['monthly' => 0, 'annually' => 0]);
    pboPrice(ConfigOptionSub::PRICING_TYPE, $module->id, ['monthly' => 15, 'annually' => 150]);

    return ['product' => $product->fresh(), 'option' => $option, 'none' => $none, 'module' => $module];
}

/** A service on the product with its paid option, at 15 a month. */
function pboService(array $fx): Service
{
    $service = Service::factory()->create([
        'client_id' => Client::factory()->create()->id, 'product_id' => $fx['product']->id, 'status' => 'active',
        'amount' => 15, 'billing_cycle' => 'Monthly', 'next_due_date' => now()->addDays(12)->startOfDay(), 'server_id' => null,
    ]);
    ServiceConfigOption::create(['service_id' => $service->id, 'config_id' => $fx['option']->id, 'option_id' => $fx['module']->id, 'qty' => 1, 'unit_price' => 15]);

    return $service;
}

function pboAdmin(array $permissions): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => $permissions])->id]);
}

it('sells the product on its cycles, at the price of the options chosen', function () {
    $fx = pboProduct();
    $carts = app(CartService::class);

    expect(array_keys($fx['product']->pricedCycles()))->toBe(['monthly', 'annually']);

    $cart = $carts->addProduct($carts->getOrCreateCart(), $fx['product'], 'annually', null, [$fx['option']->id => $fx['module']->id]);

    expect((float) json_decode((string) $cart->fresh()->data, true)['items'][0]['price'])->toBe(150.0);
});

it('refuses an order with no paid option', function () {
    $fx = pboProduct();
    $carts = app(CartService::class);

    expect(fn () => $carts->addProduct($carts->getOrCreateCart(), $fx['product'], 'annually', null, [$fx['option']->id => $fx['none']->id]))
        ->toThrow(ValidationException::class, __('client.cart.choose_an_option'));
});

it('still refuses a recurring product at zero that is not marked', function () {
    $fx = pboProduct(marked: false);
    $carts = app(CartService::class);

    expect($fx['product']->pricedCycles())->toBe([])
        ->and(fn () => $carts->addProduct($carts->getOrCreateCart(), $fx['product'], 'annually', null, [$fx['option']->id => $fx['module']->id]))
        ->toThrow(ValidationException::class, __('client.cart.cycle_unavailable'));
});

it('lists the product from its cheapest order', function () {
    $fx = pboProduct();
    $option = ConfigOption::create(['group_id' => $fx['option']->group_id, 'option_name' => 'Uptime', 'option_type' => 'checkbox', 'sort_order' => 2]);
    $hosts = ConfigOptionSub::create(['config_id' => $option->id, 'option_name' => 'Uptime', 'sort_order' => 1]);
    pboPrice(ConfigOptionSub::PRICING_TYPE, $hosts->id, ['monthly' => 10]);

    // The second option is not sold yearly, so the year starts at the first one's price.
    expect($fx['product']->startingPriceFor('monthly'))->toBe(10.0)
        ->and($fx['product']->startingPriceFor('annually'))->toBe(150.0);

    $this->get(route('client.store'))->assertOk()->assertSee(__('client.cart.price_from', ['price' => display_money_fmt(10)]));
    $this->get(route('client.store.configure', $fx['product']))->assertOk()->assertSee(__('client.cart.price_from', ['price' => display_money_fmt(150)]));
});

it('starts at what the form makes the customer take', function () {
    $fx = pboProduct();
    $fx['none']->delete();
    $seats = ConfigOption::create(['group_id' => $fx['option']->group_id, 'option_name' => 'Seats', 'option_type' => 'quantity', 'qty_minimum' => 2, 'qty_maximum' => 9, 'sort_order' => 2]);
    $seat = ConfigOptionSub::create(['config_id' => $seats->id, 'option_name' => 'Seat', 'sort_order' => 1]);
    pboPrice(ConfigOptionSub::PRICING_TYPE, $seat->id, ['monthly' => 3]);

    expect($fx['product']->fresh()->startingPriceFor('monthly'))->toBe(21.0);
});

it('shows an ordinary product at its own price', function () {
    $product = Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id, 'pay_type' => 'recurring']);
    pboPrice('product', $product->id, ['monthly' => 12]);

    expect($product->fresh()->startingPriceFor('monthly'))->toBe(12.0)
        ->and($product->fresh()->priceWithoutOptions('monthly'))->toBe(12.0)
        ->and($product->fresh()->startingPriceFor('annually'))->toBeNull();
});

it('does not let staff place it at nothing, and takes the price they give', function () {
    Mail::fake();
    GatewaySettings::updateOrCreate(['gateway' => 'banktransfer', 'setting' => 'active'], ['value' => '1']);
    $fx = pboProduct();
    $client = Client::factory()->create(['tax_exempt' => true]);
    $admin = pboAdmin(['list_orders', 'view_orders', 'manage_orders']);
    $order = ['client' => $client->email, 'product_id' => $fx['product']->id, 'billing_cycle' => 'monthly', 'domain' => 'licence-1', 'payment_method' => 'banktransfer'];

    $this->actingAs($admin, 'admin')->post(route('admin.orders.store'), $order)->assertSessionHasErrors('billing_cycle');
    expect(Order::where('client_id', $client->id)->exists())->toBeFalse();

    $this->actingAs($admin, 'admin')->post(route('admin.orders.store'), $order + ['price' => 40])->assertSessionHasNoErrors();
    expect((float) Order::where('client_id', $client->id)->firstOrFail()->invoice->total)->toBe(40.0);
});

it('moves a service to another cycle at the price of its options, not to one they are not sold on', function () {
    $fx = pboProduct();
    $service = pboService($fx);

    expect(app(BillingCycleChange::class)->options($service))->toBe(['Annually' => 150.0]);

    pboPrice(ConfigOptionSub::PRICING_TYPE, $fx['module']->id, ['monthly' => 15]);

    expect(app(BillingCycleChange::class)->options($service->fresh()))->toBe([]);
});

it('does not make a service free by a change of package with no paid option', function () {
    $from = pboProduct();
    $to = pboProduct();
    $service = pboService($from);

    $refused = app(UpgradeService::class)->requestProductChange($service, $to['product'], [$to['option']->id => $to['none']->id]);

    expect($refused['success'])->toBeFalse()
        ->and($refused['message'])->toBe(__('client.cart.choose_an_option'))
        ->and($service->fresh()->product_id)->toBe($from['product']->id);

    $moved = app(UpgradeService::class)->requestProductChange($service, $to['product'], [$to['option']->id => $to['module']->id]);

    expect($moved['applied'])->toBeTrue()
        ->and($service->fresh()->product_id)->toBe($to['product']->id)
        ->and((float) $service->fresh()->amount)->toBe(15.0);
});

it('is ticked and cleared on the product form, and the rest of the config stays', function () {
    $fx = pboProduct(marked: false);
    $product = $fx['product'];
    $product->update(['config_options' => ['package_name' => 'plan-7']]);
    $form = ['name' => $product->name, 'group_id' => $product->group_id, 'type' => 'other', 'pay_type' => 'recurring'];
    $admin = pboAdmin(['view_products', 'manage_products']);

    $this->actingAs($admin, 'admin')->get(route('admin.products.edit', $product))->assertOk()->assertSee('name="priced_by_options"', false);

    $this->actingAs($admin, 'admin')->put(route('admin.products.update', $product), $form + ['priced_by_options' => '1'])->assertSessionHasNoErrors();
    expect($product->fresh()->config_options)->toEqual(['package_name' => 'plan-7', 'priced_by_options' => true]);

    // A form without the box (another tool) leaves it as it is.
    $this->actingAs($admin, 'admin')->put(route('admin.products.update', $product), $form)->assertSessionHasNoErrors();
    expect($product->fresh()->pricedByOptions())->toBeTrue();

    $this->actingAs($admin, 'admin')->put(route('admin.products.update', $product), $form + ['priced_by_options' => '0'])->assertSessionHasNoErrors();
    expect($product->fresh()->config_options)->toEqual(['package_name' => 'plan-7']);
});

it('can be ticked when the product is made', function () {
    $this->actingAs(pboAdmin(['view_products', 'manage_products']), 'admin')->post(route('admin.products.store'), [
        'name' => 'Licence', 'group_id' => ProductGroup::factory()->create()->id, 'type' => 'other', 'pay_type' => 'recurring', 'priced_by_options' => '1',
    ])->assertSessionHasNoErrors();

    expect(Product::where('name', 'Licence')->latest('id')->firstOrFail()->pricedByOptions())->toBeTrue();
});
