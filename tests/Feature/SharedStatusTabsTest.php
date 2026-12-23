<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Domain;

/*
 * Six admin lists filter by status. The ticket, service, order and invoice
 * lists each carried a copy of the same underline tabs, and the client and
 * domain lists answered with a status dropdown instead. All six now render
 * the x-status-tabs component; the client and domain lists keep their own
 * forms for the rest of their filters.
 */

/** The tabs of a list as label => [link, active]. */
function statusTabs(string $url): array
{
    $html = test()->actingAs(Admin::factory()->create(), 'admin')->get($url)->assertOk()->getContent();
    preg_match('~<div data-status-tabs[^>]*>(.*?)</div>~s', $html, $box);
    preg_match_all('~<a href="([^"]*)"\s+style="([^"]*)">\s*([^<]*?)\s*</a>~s', $box[1] ?? '', $tabs, PREG_SET_ORDER);

    return collect($tabs)->mapWithKeys(fn ($tab) => [
        html_entity_decode($tab[3]) => [html_entity_decode($tab[1]), str_contains($tab[2], '3px solid #1a4d80')],
    ])->all();
}

test('every list links its statuses and opens where it always has', function (string $list, array $statuses, string $all, string $open) {
    $labels = [
        'invoices' => fn ($s) => __('admin.invoices.filter_'.$s),
        'clients' => fn ($s) => __('admin.clients.'.$s),
    ];
    $expected = [$all => [route("admin.$list.index", $list === 'invoices' ? ['status' => 'all'] : []), $open === '']];
    foreach ($statuses as $status) {
        $expected[($labels[$list] ?? 'status_label')($status)] = [route("admin.$list.index", ['status' => $status]), $open === $status];
    }

    expect(statusTabs(route("admin.$list.index")))->toBe($expected);
})->with([
    ['tickets', ['open', 'answered', 'customer-reply', 'closed', 'on hold'], 'All', ''],
    ['services', ['active', 'suspended', 'terminated', 'pending', 'cancelled'], 'All', ''],
    ['orders', ['pending', 'active', 'fraud', 'cancelled'], 'All', ''],
    ['invoices', ['unpaid', 'payment_pending', 'paid', 'overdue', 'cancelled', 'draft'], 'All', 'unpaid'],
    ['clients', ['active', 'inactive', 'closed'], 'All Statuses', ''],
    ['domains', ['active', 'pending', 'grace', 'redemption', 'expired', 'cancelled', 'transferred_away'], 'All Statuses', ''],
]);

test('a tab keeps the other filters of the list, and the form keeps the status', function () {
    Domain::factory()->create(['registrar' => 'manual']);

    $tabs = statusTabs(route('admin.domains.index', ['status' => 'grace', 'search' => 'example', 'registrar' => 'manual']));
    expect($tabs[status_label('expired')][0])->toBe(route('admin.domains.index', ['status' => 'expired', 'search' => 'example', 'registrar' => 'manual']))
        ->and($tabs['All Statuses'][0])->toBe(route('admin.domains.index', ['search' => 'example', 'registrar' => 'manual']))
        ->and($tabs[status_label('grace')][1])->toBeTrue();

    $tabs = statusTabs(route('admin.clients.index', ['search' => 'x', 'group_id' => 7]));
    expect($tabs[__('admin.clients.closed')][0])->toBe(route('admin.clients.index', ['status' => 'closed', 'search' => 'x', 'group_id' => 7]));

    foreach (['clients', 'domains'] as $list) {
        $this->get(route("admin.$list.index", ['status' => 'active']))
            ->assertSee('<input type="hidden" name="status" value="active">', false)
            ->assertDontSee('<select name="status"', false);
    }
});

test('the tickets tabs carry the two pills', function () {
    $this->actingAs(Admin::factory()->create(), 'admin')->get(route('admin.tickets.index', ['status' => 'open']))
        ->assertSeeInOrder(['data-status-tabs', __('admin.tickets.only_mine'), __('admin.tickets.only_guests')], false)
        ->assertSee(route('admin.tickets.index', ['status' => 'open', 'guests' => 1]));
});

test('a status that is not a word leaves the page standing', function (string $list) {
    expect(collect(statusTabs(route("admin.$list.index").'?status[]=x'))->pluck(1)->contains(true))->toBeFalse();
})->with(['tickets', 'orders', 'clients', 'domains']);

test('a tab filters its list', function () {
    $admin = Admin::factory()->create();
    Client::factory()->create(['status' => 'active', 'first_name' => 'Zorana', 'last_name' => 'Qvistgaard', 'company_name' => null]);
    Client::factory()->create(['status' => 'closed', 'first_name' => 'Yevhenia', 'last_name' => 'Xolani', 'company_name' => null]);

    $this->actingAs($admin, 'admin')->get(route('admin.clients.index', ['status' => 'closed']))->assertOk()
        ->assertSee('Xolani')->assertDontSee('Qvistgaard');
    $this->get(route('admin.clients.index'))->assertSee('Xolani')->assertSee('Qvistgaard');
});
