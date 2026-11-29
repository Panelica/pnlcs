<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\InvoiceItemGroup;
use App\Models\InvoiceProduct;

function invoiceItemsAdmin(): Admin
{
    $role = AdminRole::factory()->fullAdmin()->create();

    return Admin::factory()->create(['role_id' => $role->id]);
}

function invoiceItem(string $name, string $price = '10.00', ?InvoiceItemGroup $group = null): InvoiceProduct
{
    return InvoiceProduct::create([
        'name' => $name,
        'price' => $price,
        'unit' => 'szt.',
        'tax_rate' => 23,
        'tax_label' => '23%',
        'invoice_item_group_id' => $group?->id,
    ]);
}

test('invoice items are paginated and keep the selected page size', function () {
    $admin = invoiceItemsAdmin();

    foreach (range(1, 30) as $number) {
        invoiceItem(sprintf('Pozycja %02d', $number));
    }

    $first = $this->actingAs($admin, 'admin')
        ->get(route('admin.products.invoice-items', ['per_page' => 25]))
        ->assertOk();

    $firstPage = $first->viewData('invoiceProducts');
    expect($firstPage->total())->toBe(30)
        ->and($firstPage->count())->toBe(25)
        ->and($firstPage->pluck('name')->all()[0])->toBe('Pozycja 01')
        ->and($firstPage->pluck('name')->all()[24])->toBe('Pozycja 25');

    $second = $this->actingAs($admin, 'admin')
        ->get(route('admin.products.invoice-items', ['per_page' => 25, 'page' => 2]))
        ->assertOk();

    expect($second->viewData('invoiceProducts')->pluck('name')->all())
        ->toBe(['Pozycja 26', 'Pozycja 27', 'Pozycja 28', 'Pozycja 29', 'Pozycja 30']);
});

test('invoice items are sorted by name, price and group', function () {
    $admin = invoiceItemsAdmin();
    $rootB = InvoiceItemGroup::create(['name' => 'Beta']);
    $rootA = InvoiceItemGroup::create(['name' => 'Alpha']);
    $subB = InvoiceItemGroup::create(['name' => 'Zeta', 'parent_id' => $rootA->id]);
    $subA = InvoiceItemGroup::create(['name' => 'Alpha child', 'parent_id' => $rootA->id]);

    invoiceItem('Beta item', '30.00', $rootB);
    invoiceItem('Zeta item', '10.00', $subB);
    invoiceItem('Alpha child item', '20.00', $subA);

    $byName = $this->actingAs($admin, 'admin')
        ->get(route('admin.products.invoice-items', ['sort' => 'name', 'direction' => 'desc']))
        ->assertOk();
    expect($byName->viewData('invoiceProducts')->pluck('name')->all())
        ->toBe(['Zeta item', 'Beta item', 'Alpha child item']);

    $byPrice = $this->actingAs($admin, 'admin')
        ->get(route('admin.products.invoice-items', ['sort' => 'price', 'direction' => 'asc']))
        ->assertOk();
    expect($byPrice->viewData('invoiceProducts')->pluck('name')->all())
        ->toBe(['Zeta item', 'Alpha child item', 'Beta item']);

    $byGroup = $this->actingAs($admin, 'admin')
        ->get(route('admin.products.invoice-items', ['sort' => 'group', 'direction' => 'asc']))
        ->assertOk();
    expect($byGroup->viewData('invoiceProducts')->pluck('name')->all())
        ->toBe(['Alpha child item', 'Zeta item', 'Beta item']);
});

test('a group filter includes its subgroups', function () {
    $admin = invoiceItemsAdmin();
    $root = InvoiceItemGroup::create(['name' => 'Hosting']);
    $sub = InvoiceItemGroup::create(['name' => 'VPS', 'parent_id' => $root->id]);
    invoiceItem('Root item', '10.00', $root);
    invoiceItem('Sub item', '20.00', $sub);
    invoiceItem('Other item');

    $response = $this->actingAs($admin, 'admin')
        ->get(route('admin.products.invoice-items', ['group' => $root->id]))
        ->assertOk();

    expect($response->viewData('invoiceProducts')->pluck('name')->all())
        ->toBe(['Root item', 'Sub item']);
});

test('groups and subgroups can be created and a third level is refused', function () {
    $admin = invoiceItemsAdmin();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.products.invoice-item-groups.store'), ['name' => 'Services'])
        ->assertRedirect()->assertSessionHas('success');

    $root = InvoiceItemGroup::where('name', 'Services')->firstOrFail();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.products.invoice-item-groups.store'), ['name' => 'Consulting', 'parent_id' => $root->id])
        ->assertRedirect()->assertSessionHas('success');

    $sub = InvoiceItemGroup::where('name', 'Consulting')->firstOrFail();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.products.invoice-item-groups.store'), ['name' => 'Too deep', 'parent_id' => $sub->id])
        ->assertSessionHasErrors('parent_id');

    expect($root->fresh()->parent_id)->toBeNull()
        ->and($sub->fresh()->parent_id)->toBe($root->id)
        ->and(InvoiceItemGroup::where('name', 'Too deep')->exists())->toBeFalse();
});

test('an item keeps its group and a subgroup delete only detaches its items', function () {
    $admin = invoiceItemsAdmin();
    $root = InvoiceItemGroup::create(['name' => 'Services']);
    $sub = InvoiceItemGroup::create(['name' => 'Consulting', 'parent_id' => $root->id]);

    $this->actingAs($admin, 'admin')
        ->post(route('admin.products.catalog.store'), [
            'name' => 'Consulting hour',
            'price' => '150.00',
            'unit' => 'godz.',
            'invoice_item_group_id' => $sub->id,
        ])
        ->assertRedirect()->assertSessionHas('success');

    $item = InvoiceProduct::where('name', 'Consulting hour')->firstOrFail();
    expect($item->invoice_item_group_id)->toBe($sub->id);

    $this->actingAs($admin, 'admin')
        ->delete(route('admin.products.invoice-item-groups.destroy', $sub))
        ->assertRedirect()->assertSessionHas('success');

    expect($item->fresh()->invoice_item_group_id)->toBeNull()
        ->and(InvoiceProduct::whereKey($item->id)->exists())->toBeTrue();
});

test('a group can be renamed and a subgroup can be moved to another group', function () {
    $admin = invoiceItemsAdmin();
    $first = InvoiceItemGroup::create(['name' => 'First']);
    $second = InvoiceItemGroup::create(['name' => 'Second']);
    $sub = InvoiceItemGroup::create(['name' => 'Child', 'parent_id' => $first->id]);

    $this->actingAs($admin, 'admin')
        ->put(route('admin.products.invoice-item-groups.update', $sub), ['name' => 'Renamed child', 'parent_id' => $second->id])
        ->assertRedirect()->assertSessionHas('success');

    expect($sub->fresh()->name)->toBe('Renamed child')
        ->and($sub->fresh()->parent_id)->toBe($second->id);
});

test('a group with subgroups cannot be deleted', function () {
    $admin = invoiceItemsAdmin();
    $root = InvoiceItemGroup::create(['name' => 'Services']);
    InvoiceItemGroup::create(['name' => 'Consulting', 'parent_id' => $root->id]);

    $this->actingAs($admin, 'admin')
        ->delete(route('admin.products.invoice-item-groups.destroy', $root))
        ->assertSessionHas('error');

    expect($root->fresh())->not->toBeNull();
});
