<?php

use App\Models\Currency;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\ProductGroup;

/*
 * The order page named the billing cycles with their technical words
 * ("monthly", "annually") whatever the customer's language.
 */

it('names the billing cycles of the order page in the customer language', function () {
    $currency = Currency::where('is_default', true)->first()
        ?? Currency::create(['code' => 'EUR', 'prefix' => '€', 'suffix' => '', 'rate' => 1, 'is_default' => true]);
    $product = Product::factory()->create([
        'group_id' => ProductGroup::factory()->create(['hidden' => false])->id, 'type' => 'other',
        'server_type' => null, 'pay_type' => 'recurring', 'hidden' => false, 'retired' => false,
    ]);
    Pricing::updateOrCreate(['type' => 'product', 'rel_id' => $product->id, 'currency_id' => $currency->id],
        ['monthly' => 6, 'quarterly' => -1, 'semiannually' => -1, 'annually' => 60, 'biennially' => -1, 'triennially' => -1]);

    app()->setLocale('de');

    $this->get(route('client.store.configure', $product))->assertOk()
        ->assertSeeInOrder(['<div class="cycle-label">Monatlich</div>', '<div class="cycle-label">Jährlich</div>'], false)
        ->assertDontSee('<div class="cycle-label">monthly</div>', false);
});
