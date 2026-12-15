<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\DomainPricing;
use Illuminate\Http\UploadedFile;

/*
 * A margin per extension for the registrar price sync, and a switch that
 * keeps an extension's prices out of the sync. Set on the pricing screen and
 * carried through the CSV export and import.
 */

function dpmAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => ['manage_servers']])->id]);
}

function dpmTld(array $attributes = []): DomainPricing
{
    return DomainPricing::create(array_merge([
        'extension' => '.com', 'register_price' => 10, 'transfer_price' => 10, 'renew_price' => 10, 'auto_registrar' => 'ovh',
    ], $attributes));
}

test('a new extension syncs with the registrar margin until it is given one', function () {
    $tld = dpmTld()->fresh();

    expect($tld->margin_percent)->toBeNull()
        ->and($tld->sync_prices)->toBeTrue()
        ->and($tld->marginOr(20.0))->toBe(20.0);

    $tld->update(['margin_percent' => 0]);
    expect($tld->fresh()->marginOr(20.0))->toBe(0.0);
});

test('the pricing screen saves a margin, clears it and switches the sync off', function () {
    $admin = dpmAdmin();
    $tld = dpmTld();

    $this->actingAs($admin, 'admin')
        ->put(route('admin.config.domain-pricing.update', $tld), ['extension' => '.com', 'margin_percent' => '35.5', 'sync_prices' => '0'])
        ->assertSessionHas('success');
    expect($tld->fresh()->margin_percent)->toBe(35.5)
        ->and($tld->fresh()->sync_prices)->toBeFalse();

    // A form without the switch (an older client, another tool) leaves it as it is.
    $this->actingAs($admin, 'admin')
        ->put(route('admin.config.domain-pricing.update', $tld), ['extension' => '.com', 'margin_percent' => ''])
        ->assertSessionHas('success');
    expect($tld->fresh()->margin_percent)->toBeNull()
        ->and($tld->fresh()->sync_prices)->toBeFalse();
});

test('a negative or non-numeric margin is refused', function (string $margin) {
    $tld = dpmTld();

    $this->actingAs(dpmAdmin(), 'admin')
        ->put(route('admin.config.domain-pricing.update', $tld), ['extension' => '.com', 'margin_percent' => $margin])
        ->assertSessionHasErrors('margin_percent');
})->with(['-5', 'abc']);

test('the csv carries the margin and the switch, and an older file still imports', function () {
    $admin = dpmAdmin();
    dpmTld(['margin_percent' => 40, 'sync_prices' => false]);

    $export = $this->actingAs($admin, 'admin')->get(route('admin.config.domain-pricing.export'))->streamedContent();
    $lines = array_map('str_getcsv', array_filter(explode("\n", trim($export))));
    $header = $lines[0];
    $row = array_combine($header, $lines[1]);
    expect(array_slice($header, -2))->toBe(['margin_percent', 'sync_prices'])
        ->and((float) $row['margin_percent'])->toBe(40.0)
        ->and($row['sync_prices'])->toBe('0');

    $csv = implode(',', $header)."\n"
        .".it,9,9,10,,,,,,,,,,,,100,1\n"
        // The 15 columns of a file exported before the margin existed.
        .".com,20,20,20,,,,,,,,,,,\n";

    $this->actingAs($admin, 'admin')
        ->post(route('admin.config.domain-pricing.import'), ['file' => UploadedFile::fake()->createWithContent('prices.csv', $csv)])
        ->assertSessionHas('success');

    $it = DomainPricing::where('extension', '.it')->sole();
    $com = DomainPricing::where('extension', '.com')->sole();
    expect($it->margin_percent)->toBe(100.0)
        ->and($it->sync_prices)->toBeTrue()
        ->and((float) $com->register_price)->toBe(20.0)
        ->and($com->margin_percent)->toBe(40.0)
        ->and($com->sync_prices)->toBeFalse();
});
