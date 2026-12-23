<?php

use App\Models\Client;
use App\Models\Currency;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductGroup;
use App\Services\OrderService;
use Illuminate\Support\Facades\Mail;

/*
 * The first invoice of an order lists each product, its setup fee and then the
 * addons bought with it, product by product - the way a renewal invoice reads.
 * The addon lines used to come out above the product they belong to.
 */

function lineOrderProduct(string $name): Product
{
    return Product::factory()->create([
        'group_id' => ProductGroup::factory()->create()->id,
        'name' => $name,
        'auto_setup' => 'payment',
        'server_type' => null,
        'tax' => false,
    ]);
}

function lineOrderAddon(string $name, Product $product): ProductAddon
{
    $addon = ProductAddon::create([
        'name' => $name, 'packages' => (string) $product->id,
        'hidden' => false, 'retired' => false, 'sort_order' => 1, 'tax' => false,
    ]);
    Pricing::create(['type' => ProductAddon::PRICING_TYPE, 'rel_id' => $addon->id,
        'currency_id' => Currency::where('is_default', true)->value('id'), 'monthly' => 5]);

    return $addon;
}

test('each product of an order is followed by its setup fee and its own addons', function () {
    Mail::fake();
    Currency::firstOrCreate(['is_default' => true], ['code' => 'USD', 'prefix' => '$', 'suffix' => '', 'rate' => 1]);
    $first = lineOrderProduct('First Hosting');
    $second = lineOrderProduct('Second Hosting');
    $ip = lineOrderAddon('Dedicated IP', $first);
    $backup = lineOrderAddon('Daily Backup', $first);
    $licence = lineOrderAddon('Panel Licence', $second);

    $order = app(OrderService::class)->processOrder(Client::factory()->create(), [
        ['type' => 'hosting', 'product_id' => $first->id, 'billing_cycle' => 'monthly', 'amount' => 20, 'setup_fee' => 15,
            'addons' => [['addon_id' => $ip->id, 'price' => 5], ['addon_id' => $backup->id, 'price' => 3]]],
        ['type' => 'hosting', 'product_id' => $second->id, 'billing_cycle' => 'monthly', 'amount' => 40,
            'addons' => [['addon_id' => $licence->id, 'price' => 7]]],
    ], 'banktransfer');

    $lines = $order->invoice->items()->orderBy('id')->get();

    expect($lines->map(fn ($line) => $line->type.' '.(float) $line->amount)->all())->toBe([
        'Hosting 20', 'Setup 15', 'Addon 5', 'Addon 3',
        'Hosting 40', 'Addon 7',
    ])->and((float) $order->invoice->total)->toBe(90.0);
});
