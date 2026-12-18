<?php

use App\Models\Client;
use App\Models\Currency;
use App\Models\User;

/*
 * The add funds page wrote every amount as "250 Rs.": the sign always after
 * the number and a dot between thousands, whatever the currency said. The
 * custom amount field kept 34px for the sign, which fits "$" but not "Rs.",
 * so the number the customer typed ran into it.
 */

function amountFormatCustomer(): User
{
    $client = Client::factory()->create();
    $user = User::factory()->create();
    $user->clients()->attach($client->id);

    return $user;
}

function onlyCurrency(array $attributes): void
{
    Currency::query()->update(['is_default' => false]);
    Currency::updateOrCreate(['code' => $attributes['code']], array_merge(['name' => $attributes['code'], 'rate' => 1, 'is_default' => true], $attributes));
}

it('writes amounts with the sign on the side the currency puts it', function () {
    onlyCurrency(['code' => 'INR', 'prefix' => 'Rs. ', 'suffix' => '', 'format' => 1]);

    $html = $this->actingAs(amountFormatCustomer())->get(route('client.funds.index'))->assertOk()->getContent();

    expect($html)->toContain('Rs. 250')
        ->and($html)->toContain('Rs. 5 – Rs. 10,000')
        ->and($html)->not->toContain('250 Rs.');
});

it('leaves room in the amount field for a sign longer than one character', function () {
    onlyCurrency(['code' => 'INR', 'prefix' => 'Rs. ', 'suffix' => '', 'format' => 1]);

    $html = $this->actingAs(amountFormatCustomer())->get(route('client.funds.index'))->assertOk()->getContent();

    expect($html)->toContain('padding-left:calc(3ch + 26px)')
        ->and($html)->not->toContain('padding-left:34px');
});

it('writes a suffix currency after the number with its own grouping', function () {
    onlyCurrency(['code' => 'SEK', 'prefix' => '', 'suffix' => ' kr', 'format' => 3]);

    $html = $this->actingAs(amountFormatCustomer())->get(route('client.funds.index'))->assertOk()->getContent();

    expect($html)->toContain('250 kr')
        ->and($html)->toContain("5 kr – 10\u{00A0}000 kr")
        ->and($html)->toContain('padding-right:calc(2ch + 26px)');
});
