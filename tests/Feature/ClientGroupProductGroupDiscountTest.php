<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\ClientGroup;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\TaxRule;
use App\Services\CartService;
use App\Services\InvoiceService;
use Illuminate\Support\Facades\Mail;

/*
 * A client group's discount can differ by product group.
 *
 * The group's percentage came off everything its clients bought. A reseller
 * who gets 20% on licences got 20% on domains sold at cost too, and there was
 * no way to give a group a discount on one line of products only. A group now
 * keeps its general discount and can be given another one - zero included -
 * on single product groups; each invoice line takes the discount of the
 * product group it was sold from.
 */

function cgpGroup(float $general, array $byProductGroup = []): ClientGroup
{
    $group = ClientGroup::create(['name' => 'Partners', 'discount_percent' => $general]);

    foreach ($byProductGroup as $productGroupId => $percent) {
        $group->productGroupDiscounts()->create(['product_group_id' => $productGroupId, 'discount_percent' => $percent]);
    }

    return $group;
}

/** A service of a product of the given product group, owned by the client. */
function cgpService(Client $client, ProductGroup $productGroup): Service
{
    return Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => Product::factory()->create(['group_id' => $productGroup->id])->id,
    ]);
}

/** @return array<int, float> the discount lines of the invoice, by percentage as written in them */
function cgpDiscounts(Invoice $invoice): array
{
    return $invoice->items->where('type', 'Discount')
        ->mapWithKeys(fn ($item) => [(int) preg_replace('/\D+/', '', strstr($item->description, '(')) => (float) $item->amount])
        ->all();
}

function cgpAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
}

beforeEach(function () {
    Mail::fake();
});

test('a line takes the discount set for its product group, the others the general one', function () {
    $licences = ProductGroup::factory()->create();
    $hosting = ProductGroup::factory()->create();
    $client = Client::factory()->create(['tax_exempt' => true, 'group_id' => cgpGroup(5, [$licences->id => 20])->id]);

    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['type' => 'Hosting', 'rel_id' => cgpService($client, $licences)->id, 'description' => 'Licence', 'amount' => 100],
        ['type' => 'Hosting', 'rel_id' => cgpService($client, $hosting)->id, 'description' => 'Hosting', 'amount' => 100],
    ]);

    // 20% of the licence and 5% of the hosting, a line each.
    expect(cgpDiscounts($invoice))->toBe([20 => -20.0, 5 => -5.0])
        ->and((float) $invoice->total)->toEqual(175.0);
});

test('a group with no general discount is discounted on the chosen product group only', function () {
    $licences = ProductGroup::factory()->create();
    $hosting = ProductGroup::factory()->create();
    $client = Client::factory()->create(['tax_exempt' => true, 'group_id' => cgpGroup(0, [$licences->id => 10])->id]);

    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['type' => 'Hosting', 'rel_id' => cgpService($client, $licences)->id, 'description' => 'Licence', 'amount' => 100],
        ['type' => 'Hosting', 'rel_id' => cgpService($client, $hosting)->id, 'description' => 'Hosting', 'amount' => 100],
        ['type' => 'Domain', 'rel_id' => 0, 'description' => 'Domain', 'amount' => 12],
    ]);

    expect(cgpDiscounts($invoice))->toBe([10 => -10.0])
        ->and((float) $invoice->total)->toEqual(202.0);
});

test('zero on a product group keeps it at full price inside a discounted group', function () {
    $domainsAtCost = ProductGroup::factory()->create();
    $hosting = ProductGroup::factory()->create();
    $client = Client::factory()->create(['tax_exempt' => true, 'group_id' => cgpGroup(15, [$domainsAtCost->id => 0])->id]);

    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['type' => 'Hosting', 'rel_id' => cgpService($client, $domainsAtCost)->id, 'description' => 'At cost', 'amount' => 100],
        ['type' => 'Hosting', 'rel_id' => cgpService($client, $hosting)->id, 'description' => 'Hosting', 'amount' => 100],
    ]);

    expect(cgpDiscounts($invoice))->toBe([15 => -15.0])
        ->and((float) $invoice->total)->toEqual(185.0);
});

test('the setup fee of a service follows its product group, a line of no product the general discount', function () {
    $licences = ProductGroup::factory()->create();
    $client = Client::factory()->create(['tax_exempt' => true, 'group_id' => cgpGroup(5, [$licences->id => 20])->id]);
    $service = cgpService($client, $licences);

    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['type' => 'Hosting', 'rel_id' => $service->id, 'description' => 'Licence', 'amount' => 100],
        ['type' => 'Setup', 'rel_id' => $service->id, 'description' => 'Setup fee', 'amount' => 50],
        ['type' => 'Other', 'description' => 'Consulting', 'amount' => 200],
    ]);

    // 20% of 150, 5% of 200.
    expect(cgpDiscounts($invoice))->toBe([20 => -30.0, 5 => -10.0]);
});

test('tax falls by the discount given on each VAT rate', function () {
    $licences = ProductGroup::factory()->create();
    $client = Client::factory()->create(['tax_exempt' => false, 'group_id' => cgpGroup(0, [$licences->id => 10])->id]);

    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['type' => 'Hosting', 'rel_id' => cgpService($client, $licences)->id, 'description' => 'Licence', 'amount' => 100, 'tax_rate' => 20, 'tax_label' => 'VAT 20'],
        ['type' => 'Other', 'description' => 'Consulting', 'amount' => 100, 'tax_rate' => 20, 'tax_label' => 'VAT 20'],
    ]);

    // 90 + 100 net, 20% on both.
    expect((float) $invoice->tax)->toEqual(38.0)
        ->and((float) $invoice->total)->toEqual(228.0);
});

test('the basket quotes what the invoice charges', function () {
    $currency = Currency::where('is_default', true)->first()
        ?? Currency::create(['code' => 'USD', 'prefix' => '$', 'suffix' => '', 'rate' => 1, 'is_default' => true]);
    $licences = ProductGroup::factory()->create();
    $hosting = ProductGroup::factory()->create();
    $client = Client::factory()->create(['tax_exempt' => false, 'group_id' => cgpGroup(5, [$licences->id => 20])->id]);
    TaxRule::create(['name' => 'VAT', 'country' => $client->country, 'state' => '', 'tax_rate' => 10]);

    $cartService = app(CartService::class);
    $cart = $cartService->getOrCreateCart($client->id);

    foreach ([[$licences, 'licence.example'], [$hosting, 'hosting.example']] as [$productGroup, $domain]) {
        $product = Product::factory()->create(['group_id' => $productGroup->id, 'tax' => true, 'auto_setup' => 'payment', 'server_type' => null]);
        Pricing::updateOrCreate(['type' => 'product', 'rel_id' => $product->id, 'currency_id' => $currency->id], ['monthly' => 100]);
        $cartService->addProduct($cart, $product, 'monthly', $domain);
    }

    $quoted = $cartService->calculateTotal($cart->fresh());
    $order = $cartService->checkout($cart->fresh(), $client->id, 'banktransfer');
    $invoice = Invoice::find($order->invoice_id);

    // 200 less 20 and 5, plus 10% tax on 175.
    expect((float) $quoted['group_discount'])->toEqual(25.0)
        ->and(round((float) $quoted['total'], 2))->toEqual(192.5)
        ->and(round((float) $invoice->total, 2))->toEqual(192.5)
        ->and(cgpDiscounts($invoice))->toBe([20 => -20.0, 5 => -5.0]);
});

test('the group form keeps a discount for a product group, zero included, and an empty field removes it', function () {
    $licences = ProductGroup::factory()->create();
    $atCost = ProductGroup::factory()->create();
    $other = ProductGroup::factory()->create();

    $this->actingAs(cgpAdmin(), 'admin')->post(route('admin.config.client-groups.store'), [
        'name' => 'Partners', 'discount_percent' => 5,
        'product_group_discounts' => [$licences->id => '20', $atCost->id => '0', $other->id => ''],
    ])->assertSessionHasNoErrors();

    $group = ClientGroup::where('name', 'Partners')->sole();
    expect($group->discountFor($licences->id))->toEqual(20.0)
        ->and($group->discountFor($atCost->id))->toEqual(0.0)
        ->and($group->discountFor($other->id))->toEqual(5.0)
        ->and($group->productGroupDiscounts)->toHaveCount(2);

    $this->actingAs(cgpAdmin(), 'admin')->put(route('admin.config.client-groups.update', $group), [
        'name' => 'Partners', 'discount_percent' => 5,
        'product_group_discounts' => [$licences->id => '', $atCost->id => '0', $other->id => '12.5'],
    ])->assertSessionHasNoErrors();

    $group = $group->fresh();
    expect($group->discountFor($licences->id))->toEqual(5.0)
        ->and($group->discountFor($atCost->id))->toEqual(0.0)
        ->and($group->discountFor($other->id))->toEqual(12.5);
});

test('a request without the product group fields leaves their discounts alone', function () {
    $licences = ProductGroup::factory()->create();
    $group = cgpGroup(5, [$licences->id => 20]);

    $this->actingAs(cgpAdmin(), 'admin')->put(route('admin.config.client-groups.update', $group), [
        'name' => 'Partners', 'discount_percent' => 7,
    ])->assertSessionHasNoErrors();

    expect($group->fresh()->discountFor($licences->id))->toEqual(20.0)
        ->and($group->fresh()->discountFor(null))->toEqual(7.0);
});

test('a discount above 100 for a product group is refused', function () {
    $licences = ProductGroup::factory()->create();

    $this->actingAs(cgpAdmin(), 'admin')->post(route('admin.config.client-groups.store'), [
        'name' => 'Partners', 'discount_percent' => 5, 'product_group_discounts' => [$licences->id => '120'],
    ])->assertSessionHasErrors('product_group_discounts.'.$licences->id);

    expect(ClientGroup::where('name', 'Partners')->exists())->toBeFalse();
});

test('the groups page shows the field of every product group with its value', function () {
    $licences = ProductGroup::factory()->create(['name' => 'Licences']);
    cgpGroup(5, [$licences->id => 20]);

    $this->actingAs(cgpAdmin(), 'admin')->get(route('admin.config.client-groups'))
        ->assertOk()
        ->assertSee('name="product_group_discounts['.$licences->id.']"', false)
        ->assertSee('Licences: 20%');
});
