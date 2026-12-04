<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\InvoiceProduct;
use App\Models\TaxRule;

function invoiceVatLabelAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
}

function invoiceVatLabelProduct(array $attrs = []): InvoiceProduct
{
    return InvoiceProduct::create(array_merge([
        'name' => 'Legacy line',
        'price' => 80,
        'unit' => 'godz.',
        'tax_rate' => 23,
        'tax_label' => null,
        'tax_rule_id' => null,
    ], $attrs));
}

it('shows a tax label for legacy catalog items that only have a rate', function () {
    invoiceVatLabelProduct();

    $response = $this->actingAs(invoiceVatLabelAdmin(), 'admin')
        ->get(route('admin.invoices.create'))
        ->assertOk();

    $items = collect($response->viewData('products'))->keyBy('name');
    $taxOptions = collect($response->viewData('catalogTaxOptions'))->keyBy('name');

    expect($items['Legacy line']['tax_rate'])->toBe(23.0)
        ->and($items['Legacy line']['tax_label'])->toBe('23%')
        ->and($taxOptions['23%']['rate'])->toBe(23.0)
        ->and($taxOptions['23%']['id'])->toBeNull();
});

it('keeps an explicit catalog label and uses the linked rule name when needed', function () {
    $rule = TaxRule::create([
        'name' => 'VAT 8',
        'country' => '',
        'state' => '',
        'tax_rate' => 8,
        'is_default' => false,
    ]);

    invoiceVatLabelProduct([
        'name' => 'Explicit line',
        'tax_rate' => 5,
        'tax_label' => 'VAT 5',
    ]);
    invoiceVatLabelProduct([
        'name' => 'Rule line',
        'tax_rate' => 8,
        'tax_label' => null,
        'tax_rule_id' => $rule->id,
    ]);
    invoiceVatLabelProduct([
        'name' => 'Zero line',
        'tax_rate' => 0,
        'tax_label' => null,
        'tax_rule_id' => null,
    ]);

    $response = $this->actingAs(invoiceVatLabelAdmin(), 'admin')
        ->get(route('admin.invoices.create'))
        ->assertOk();

    $items = collect($response->viewData('products'))->keyBy('name');
    $taxOptions = collect($response->viewData('catalogTaxOptions'))->keyBy('name');

    expect($items['Explicit line']['tax_label'])->toBe('VAT 5')
        ->and($items['Rule line']['tax_label'])->toBe('VAT 8')
        ->and($items['Zero line']['tax_label'])->toBe('')
        ->and($taxOptions['VAT 5']['rate'])->toBe(5.0)
        ->and($taxOptions['VAT 8']['rate'])->toBe(8.0)
        ->and($taxOptions->has(''))->toBeFalse();
});
