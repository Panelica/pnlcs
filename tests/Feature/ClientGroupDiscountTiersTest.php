<?php

use App\Enums\InvoiceStatus;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\ClientGroup;
use App\Models\ClientGroupDiscount;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Services\CartService;
use App\Services\InvoiceService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/*
 * A client group's discount on a product group can grow by volume.
 *
 * A reseller's price usually depends on how much they sell: 10% from the
 * first licence, 20% from the tenth, 30% from the twentieth. The discount a
 * group is given on a product group can now have steps, counted either on the
 * client's active products of that product group or on the amount invoiced to
 * them in it over the last full month or the last twelve.
 */

/**
 * A client in a group whose discount on the product group grows by volume.
 *
 * @param  array<int|string, float|int>  $tiers  percent by threshold
 */
function cgtClient(ProductGroup $productGroup, string $basis, array $tiers, float $below = 0, float $general = 0): Client
{
    $group = ClientGroup::create(['name' => 'Partners', 'discount_percent' => $general]);
    $own = $group->productGroupDiscounts()->create(['product_group_id' => $productGroup->id, 'discount_percent' => $below, 'basis' => $basis]);

    foreach ($tiers as $threshold => $percent) {
        $own->tiers()->create(['threshold' => $threshold, 'discount_percent' => $percent]);
    }

    return Client::factory()->create(['tax_exempt' => true, 'group_id' => $group->id]);
}

/** @return Collection<int, Service> services of one product of the product group */
function cgtServices(Client $client, ProductGroup $productGroup, int $count, array $over = [])
{
    $product = Product::factory()->create(['group_id' => $productGroup->id]);

    return Service::factory()->count($count)->create(array_merge(
        ['client_id' => $client->id, 'product_id' => $product->id, 'status' => 'active', 'amount' => 100], $over,
    ));
}

/** An invoice with one line of 100 for the service; the discount it was given, as a positive figure. */
function cgtDiscountOn(Client $client, Service $service, float $amount = 100): float
{
    $invoice = app(InvoiceService::class)->createInvoice($client->fresh(), [
        ['type' => 'Hosting', 'rel_id' => $service->id, 'description' => 'Licence', 'amount' => $amount],
    ]);

    return -1 * (float) $invoice->items->where('type', 'Discount')->sum('amount');
}

function cgtAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
}

beforeEach(function () {
    Mail::fake();
});

test('the discount follows the number of active products of the product group', function (int $held, float $discount) {
    $licences = ProductGroup::factory()->create();
    $client = cgtClient($licences, ClientGroupDiscount::BASIS_COUNT, [1 => 10, 10 => 20, 20 => 30]);
    $services = cgtServices($client, $licences, $held);

    expect(cgtDiscountOn($client, $services->first()))->toEqual($discount);
})->with([
    'one product: the first step' => [1, 10.0],
    'nine: still the first step' => [9, 10.0],
    'ten: the second step' => [10, 20.0],
    'twenty-five: the last step' => [25, 30.0],
]);

test('the product that reaches a threshold is charged at the new rate', function () {
    $licences = ProductGroup::factory()->create();
    $client = cgtClient($licences, ClientGroupDiscount::BASIS_COUNT, [1 => 10, 10 => 20]);
    cgtServices($client, $licences, 9);
    $tenth = cgtServices($client, $licences, 1, ['status' => 'pending'])->first();

    // Not active yet, but it is on the invoice that sells it.
    expect(cgtDiscountOn($client, $tenth))->toEqual(20.0);
});

test('only active, paid-for products of that product group count', function () {
    $licences = ProductGroup::factory()->create();
    $client = cgtClient($licences, ClientGroupDiscount::BASIS_COUNT, [1 => 10, 10 => 20]);
    $held = cgtServices($client, $licences, 9);
    cgtServices($client, $licences, 3, ['status' => 'suspended']);
    cgtServices($client, $licences, 3, ['status' => 'terminated']);
    cgtServices($client, $licences, 3, ['amount' => 0]);
    cgtServices($client, ProductGroup::factory()->create(), 3);
    cgtServices(Client::factory()->create(), $licences, 3);

    expect(cgtDiscountOn($client, $held->first()))->toEqual(10.0);
});

test('below the first step the percentage of the product group applies', function () {
    $licences = ProductGroup::factory()->create();
    $client = cgtClient($licences, ClientGroupDiscount::BASIS_COUNT, [10 => 20], below: 5);

    expect(cgtDiscountOn($client, cgtServices($client, $licences, 2)->first()))->toEqual(5.0);
});

test('a line of another product group keeps the general discount', function () {
    $licences = ProductGroup::factory()->create();
    $client = cgtClient($licences, ClientGroupDiscount::BASIS_COUNT, [1 => 30], general: 5);
    cgtServices($client, $licences, 1);

    expect(cgtDiscountOn($client, cgtServices($client, ProductGroup::factory()->create(), 1)->first()))->toEqual(5.0);
});

test('the discount follows the amount invoiced in the product group over the last full month', function () {
    $licences = ProductGroup::factory()->create();
    $client = cgtClient($licences, ClientGroupDiscount::BASIS_INVOICED_MONTH, [1000 => 10, 5000 => 20]);
    $licence = cgtServices($client, $licences, 1)->first();
    $other = cgtServices($client, ProductGroup::factory()->create(), 1)->first();
    $invoices = app(InvoiceService::class);

    // February: 1,200 of licences, 9,000 of something else.
    $this->travelTo('2027-02-10 10:00:00');
    $invoices->createInvoice($client, [['type' => 'Hosting', 'rel_id' => $licence->id, 'description' => 'Licences', 'amount' => 1200]]);
    $invoices->createInvoice($client, [['type' => 'Hosting', 'rel_id' => $other->id, 'description' => 'Other', 'amount' => 9000]]);

    // Nothing was invoiced in January: no discount yet in February.
    expect(cgtDiscountOn($client, $licence))->toEqual(0.0);

    // March: February reached the first step, and the figure holds all month.
    $this->travelTo('2027-03-01 00:30:00');
    expect(cgtDiscountOn($client, $licence))->toEqual(10.0);
    $this->travelTo('2027-03-31 23:00:00');
    expect(cgtDiscountOn($client, $licence, 9000))->toEqual(900.0);

    // April: March reached the second step.
    $this->travelTo('2027-04-02 10:00:00');
    expect(cgtDiscountOn($client, $licence))->toEqual(20.0);
});

test('drafts, cancelled and refunded invoices, proformas and credit notes are not invoiced amounts', function () {
    $licences = ProductGroup::factory()->create();
    $client = cgtClient($licences, ClientGroupDiscount::BASIS_INVOICED_MONTH, [1000 => 10]);
    $licence = cgtServices($client, $licences, 1)->first();
    $line = [['type' => 'Hosting', 'rel_id' => $licence->id, 'description' => 'Licences', 'amount' => 2000]];
    $invoices = app(InvoiceService::class);

    $this->travelTo('2027-02-10 10:00:00');
    $invoices->createInvoice($client, $line)->update(['status' => InvoiceStatus::Draft->value]);
    $invoices->createInvoice($client, $line)->update(['status' => InvoiceStatus::Cancelled->value]);
    $invoices->createInvoice($client, $line)->update(['status' => InvoiceStatus::Refunded->value]);
    $invoices->createInvoice($client, $line)->update(['type' => 'proforma']);
    $original = $invoices->createInvoice($client, [['type' => 'Hosting', 'rel_id' => $licence->id, 'description' => 'Licences', 'amount' => 900]]);
    $invoices->createInvoice($client, $line)->update(['credited_invoice_id' => $original->id]);

    // Only the 900 of the one real invoice: below the step.
    $this->travelTo('2027-03-05 10:00:00');
    expect(cgtDiscountOn($client, $licence))->toEqual(0.0);
});

test('the discount follows the amount invoiced over the last twelve full months', function () {
    $licences = ProductGroup::factory()->create();
    $client = cgtClient($licences, ClientGroupDiscount::BASIS_INVOICED_YEAR, [1000 => 10, 2000 => 20]);
    $licence = cgtServices($client, $licences, 1)->first();
    $invoices = app(InvoiceService::class);

    foreach (['2026-02-20', '2026-03-01', '2027-02-28'] as $day) {
        $this->travelTo($day.' 10:00:00');
        $invoices->createInvoice($client, [['type' => 'Hosting', 'rel_id' => $licence->id, 'description' => 'Licences', 'amount' => 800]]);
    }

    // March 2027 looks at March 2026 - February 2027: two of the three.
    $this->travelTo('2027-03-15 10:00:00');
    expect(cgtDiscountOn($client, $licence))->toEqual(10.0);

    // April 2027 looks at April 2026 - March 2027: the one of February, and March's own 100.
    $this->travelTo('2027-04-15 10:00:00');
    expect(cgtDiscountOn($client, $licence))->toEqual(0.0);
});

test('the basket quotes the step the invoice charges, counting the product in the basket', function () {
    $currency = Currency::where('is_default', true)->first()
        ?? Currency::create(['code' => 'USD', 'prefix' => '$', 'suffix' => '', 'rate' => 1, 'is_default' => true]);
    $licences = ProductGroup::factory()->create();
    $client = cgtClient($licences, ClientGroupDiscount::BASIS_COUNT, [1 => 10, 10 => 20]);
    cgtServices($client, $licences, 9);

    $product = Product::factory()->create(['group_id' => $licences->id, 'tax' => true, 'auto_setup' => 'payment', 'server_type' => null]);
    Pricing::updateOrCreate(['type' => 'product', 'rel_id' => $product->id, 'currency_id' => $currency->id], ['monthly' => 100]);

    $cartService = app(CartService::class);
    $cart = $cartService->getOrCreateCart($client->id);
    $cartService->addProduct($cart, $product, 'monthly', 'tenth.example');

    $quoted = $cartService->calculateTotal($cart->fresh());
    $invoice = Invoice::find($cartService->checkout($cart->fresh(), $client->id, 'banktransfer')->invoice_id);

    // The tenth licence: 20% in the basket and on the invoice.
    expect((float) $quoted['group_discount'])->toEqual(20.0)
        ->and(round((float) $quoted['total'], 2))->toEqual(80.0)
        ->and(round((float) $invoice->total, 2))->toEqual(80.0);
});

test('the group form keeps the basis and the steps of a product group', function () {
    $licences = ProductGroup::factory()->create();

    $this->actingAs(cgtAdmin(), 'admin')->post(route('admin.config.client-groups.store'), [
        'name' => 'Partners', 'discount_percent' => 0,
        'product_group_discounts' => [$licences->id => ''],
        'product_group_basis' => [$licences->id => 'count'],
        'product_group_tiers' => [$licences->id => '20=30, 1=10; 10:20'],
    ])->assertSessionHasNoErrors();

    $own = ClientGroup::where('name', 'Partners')->sole()->productGroupDiscounts()->sole();
    expect($own->basis)->toBe('count')
        ->and((float) $own->discount_percent)->toEqual(0.0)
        ->and($own->tiers->map(fn ($tier) => [(float) $tier->threshold, (float) $tier->discount_percent])->all())
        ->toBe([[1.0, 10.0], [10.0, 20.0], [20.0, 30.0]]);
});

test('saving a product group as fixed, or with no steps, drops its steps', function () {
    $licences = ProductGroup::factory()->create();
    $client = cgtClient($licences, ClientGroupDiscount::BASIS_COUNT, [1 => 10, 10 => 20]);
    $group = $client->group;

    $this->actingAs(cgtAdmin(), 'admin')->put(route('admin.config.client-groups.update', $group), [
        'name' => 'Partners', 'discount_percent' => 0,
        'product_group_discounts' => [$licences->id => '15'],
        'product_group_basis' => [$licences->id => 'fixed'],
        'product_group_tiers' => [$licences->id => '1=10, 10=20'],
    ])->assertSessionHasNoErrors();

    $own = $group->productGroupDiscounts()->sole();
    expect($own->basis)->toBe('fixed')
        ->and($own->tiers)->toBeEmpty()
        ->and((float) $own->discount_percent)->toEqual(15.0);

    // No percentage and no steps: the product group goes back to the general discount.
    $this->actingAs(cgtAdmin(), 'admin')->put(route('admin.config.client-groups.update', $group), [
        'name' => 'Partners', 'discount_percent' => 0,
        'product_group_discounts' => [$licences->id => ''],
        'product_group_basis' => [$licences->id => 'count'],
        'product_group_tiers' => [$licences->id => ''],
    ])->assertSessionHasNoErrors();

    expect($group->productGroupDiscounts()->count())->toBe(0);
});

test('steps that cannot be read are refused and nothing is saved', function (string $written) {
    $licences = ProductGroup::factory()->create();

    $this->actingAs(cgtAdmin(), 'admin')->post(route('admin.config.client-groups.store'), [
        'name' => 'Partners', 'discount_percent' => 0,
        'product_group_discounts' => [$licences->id => ''],
        'product_group_basis' => [$licences->id => 'count'],
        'product_group_tiers' => [$licences->id => $written],
    ])->assertSessionHasErrors('product_group_tiers.'.$licences->id);

    expect(ClientGroup::where('name', 'Partners')->exists())->toBeFalse();
})->with([
    'not a pair' => ['ten'],
    'a percentage above 100' => ['10=120'],
    'the same threshold twice' => ['10=20, 10=30'],
    'a negative threshold' => ['-1=10'],
]);

test('an unknown basis is refused', function () {
    $licences = ProductGroup::factory()->create();

    $this->actingAs(cgtAdmin(), 'admin')->post(route('admin.config.client-groups.store'), [
        'name' => 'Partners', 'discount_percent' => 0,
        'product_group_discounts' => [$licences->id => ''],
        'product_group_basis' => [$licences->id => 'by_weight'],
        'product_group_tiers' => [$licences->id => '1=10'],
    ])->assertSessionHasErrors('product_group_basis.'.$licences->id);
});

test('the groups page shows the steps and what they count', function () {
    $licences = ProductGroup::factory()->create(['name' => 'Licences']);
    cgtClient($licences, ClientGroupDiscount::BASIS_COUNT, [1 => 10, 10 => 20]);

    $this->actingAs(cgtAdmin(), 'admin')->get(route('admin.config.client-groups'))
        ->assertOk()
        ->assertSee('value="1=10, 10=20"', false)
        ->assertSee('from 10: 20%')
        ->assertSee('By active products');
});
