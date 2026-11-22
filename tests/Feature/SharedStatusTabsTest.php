<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Domain;

/*
 * Six admin lists filter by status. The ticket, service, order and invoice
 * lists each carried a copy of the same underline tabs, and the client and
 * domain lists answered with a status dropdown instead. All six now render
 * the x-status-tabs component, which is what the data-status-tabs marker
 * below asserts; the client and domain lists keep their own forms for the
 * rest of their filters.
 */

test('every admin list renders the shared status tabs', function () {
    $admin = Admin::factory()->create();

    foreach ([
        'admin.tickets.index' => __('common.form.all'),
        'admin.services.index' => __('common.form.all'),
        'admin.orders.index' => __('common.form.all'),
        'admin.invoices.index' => __('admin.invoices.filter_unpaid'),
        'admin.clients.index' => __('common.misc.all_statuses'),
        'admin.domains.index' => __('common.misc.all_statuses'),
    ] as $route => $expectedTab) {
        $html = $this->actingAs($admin, 'admin')->get(route($route))->assertOk()->getContent();

        expect($html)->toContain('data-status-tabs')
            ->and($html)->toContain($expectedTab);
    }
});

test('the tickets tabs carry the guests-only pill and no stray markup', function () {
    $admin = Admin::factory()->create();

    $html = $this->actingAs($admin, 'admin')->get(route('admin.tickets.index'))->assertOk()->getContent();

    expect($html)->toContain(__('admin.tickets.only_guests'))
        ->and($html)->not->toContain('{<a')
        ->and($html)->not->toContain('</div>}');
});

test('the domains list keeps its registrar filter beside the tabs', function () {
    $admin = Admin::factory()->create();
    // Manual is the one registrar module on by default, so the select renders.
    Domain::factory()->create(['registrar' => 'manual']);

    $html = $this->actingAs($admin, 'admin')->get(route('admin.domains.index'))->assertOk()->getContent();

    expect($html)->toContain('data-status-tabs')
        ->and($html)->toContain('name="registrar"');
});

test('the clients list filters by tabs like the others, not a dropdown', function () {
    $admin = Admin::factory()->create();
    Client::factory()->create(['status' => 'active', 'first_name' => 'Zorana', 'last_name' => 'Qvistgaard', 'company_name' => null]);
    Client::factory()->create(['status' => 'closed', 'first_name' => 'Yevhenia', 'last_name' => 'Xolani', 'company_name' => null]);

    $html = $this->actingAs($admin, 'admin')->get(route('admin.clients.index'))->assertOk()->getContent();

    // The tabs exist and link the statuses; the old dropdown control is gone.
    expect($html)->toContain(__('admin.clients.active'))
        ->and($html)->toContain(__('admin.clients.closed'))
        ->and($html)->not->toContain('<select name="status"')
        // Filtering still works through the query parameter.
        ->and($this->actingAs($admin, 'admin')->get(route('admin.clients.index', ['status' => 'closed']))->assertOk()->getContent())
        ->toContain('Xolani')
        ->not->toContain('Qvistgaard');
});
