<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\TicketDepartment;

/**
 * Sorting the admin lists by clicking a column heading (#566).
 *
 * One ?sort=&dir= convention for clients, services, invoices, domains and
 * tickets. Only the keys a list offers are honoured; anything else gives the
 * list the order it always had. The chosen order is remembered per list, and
 * it rides along on the page links and through the filters.
 */
function listSortingAdmin(): Admin
{
    return Admin::factory()->create();
}

/** The ids on the page, in the order shown. */
function listedIds($response, string $key): array
{
    return $response->viewData($key)->getCollection()->pluck('id')->all();
}

it('sorts the client list by each offered heading', function () {
    $admin = listSortingAdmin();
    $anna = Client::factory()->create(['first_name' => 'Anna', 'last_name' => 'Zee', 'company_name' => 'Zulu Ltd', 'status' => 'inactive', 'created_at' => now()->subDays(1)]);
    $bert = Client::factory()->create(['first_name' => 'Bert', 'last_name' => 'Abe', 'company_name' => 'Alpha Ltd', 'status' => 'active', 'created_at' => now()->subDays(3)]);

    $get = fn (array $q) => $this->actingAs($admin, 'admin')->get(route('admin.clients.index', $q))->assertOk();

    expect(listedIds($get(['sort' => 'name', 'dir' => 'asc']), 'clients'))->toBe([$anna->id, $bert->id])
        ->and(listedIds($get(['sort' => 'name', 'dir' => 'desc']), 'clients'))->toBe([$bert->id, $anna->id])
        ->and(listedIds($get(['sort' => 'company', 'dir' => 'asc']), 'clients'))->toBe([$bert->id, $anna->id])
        ->and(listedIds($get(['sort' => 'status', 'dir' => 'asc']), 'clients'))->toBe([$bert->id, $anna->id])
        ->and(listedIds($get(['sort' => 'created', 'dir' => 'asc']), 'clients'))->toBe([$bert->id, $anna->id])
        ->and(listedIds($get(['sort' => 'created', 'dir' => 'desc']), 'clients'))->toBe([$anna->id, $bert->id]);
});

it('sorts the client list by the name itself, not by the order it already had', function () {
    $admin = listSortingAdmin();
    // Inserted in an order that is neither the ascending nor the descending
    // answer, and created in a third order, so a sort that quietly falls back
    // to the list's own order cannot satisfy both directions by luck. Two
    // clients share a first name, which only the second column separates.
    $mia = Client::factory()->create(['first_name' => 'Mia', 'last_name' => 'Brown', 'status' => 'active', 'created_at' => now()->subDays(2)]);
    $alanYoung = Client::factory()->create(['first_name' => 'Alan', 'last_name' => 'Young', 'status' => 'active', 'created_at' => now()->subDays(4)]);
    $zoe = Client::factory()->create(['first_name' => 'Zoe', 'last_name' => 'Adams', 'status' => 'active', 'created_at' => now()->subDays(1)]);
    $alanAbbott = Client::factory()->create(['first_name' => 'Alan', 'last_name' => 'Abbott', 'status' => 'active', 'created_at' => now()->subDays(3)]);

    $get = fn (array $q) => $this->actingAs($admin, 'admin')->get(route('admin.clients.index', $q))->assertOk();

    expect(listedIds($get(['sort' => 'name', 'dir' => 'asc']), 'clients'))
        ->toBe([$alanAbbott->id, $alanYoung->id, $mia->id, $zoe->id])
        ->and(listedIds($get(['sort' => 'name', 'dir' => 'desc']), 'clients'))
        ->toBe([$zoe->id, $mia->id, $alanYoung->id, $alanAbbott->id]);
});

it('sorts the service list by product, client, due date, amount and status', function () {
    $admin = listSortingAdmin();
    $zed = Client::factory()->create(['first_name' => 'Zed', 'last_name' => 'One']);
    $amy = Client::factory()->create(['first_name' => 'Amy', 'last_name' => 'Two']);
    $first = Service::factory()->create([
        'client_id' => $zed->id, 'product_id' => Product::factory()->create(['name' => 'Alpha plan'])->id,
        'amount' => 50, 'next_due_date' => now()->addDays(20), 'status' => 'suspended',
    ]);
    $second = Service::factory()->create([
        'client_id' => $amy->id, 'product_id' => Product::factory()->create(['name' => 'Beta plan'])->id,
        'amount' => 10, 'next_due_date' => now()->addDays(5), 'status' => 'active',
    ]);

    $get = fn (array $q) => $this->actingAs($admin, 'admin')->get(route('admin.services.index', $q))->assertOk();

    expect(listedIds($get(['sort' => 'product', 'dir' => 'asc']), 'services'))->toBe([$first->id, $second->id])
        ->and(listedIds($get(['sort' => 'product', 'dir' => 'desc']), 'services'))->toBe([$second->id, $first->id])
        ->and(listedIds($get(['sort' => 'client', 'dir' => 'asc']), 'services'))->toBe([$second->id, $first->id])
        ->and(listedIds($get(['sort' => 'next_due', 'dir' => 'asc']), 'services'))->toBe([$second->id, $first->id])
        ->and(listedIds($get(['sort' => 'amount', 'dir' => 'desc']), 'services'))->toBe([$first->id, $second->id])
        ->and(listedIds($get(['sort' => 'status', 'dir' => 'asc']), 'services'))->toBe([$second->id, $first->id]);
});

it('keeps the service search working while sorted by a related column', function () {
    $admin = listSortingAdmin();
    $wanted = Service::factory()->create(['domain' => 'needle.example']);
    Service::factory()->create(['domain' => 'hay.example']);

    $response = $this->actingAs($admin, 'admin')
        ->get(route('admin.services.index', ['q' => 'needle.example', 'sort' => 'client', 'dir' => 'asc']))
        ->assertOk();

    expect(listedIds($response, 'services'))->toBe([$wanted->id]);
});

it('sorts the invoice list by number, client, dates, total and status', function () {
    $admin = listSortingAdmin();
    $zed = Client::factory()->create(['first_name' => 'Zed', 'last_name' => 'One']);
    $amy = Client::factory()->create(['first_name' => 'Amy', 'last_name' => 'Two']);
    $ninety = Invoice::factory()->create([
        'client_id' => $zed->id, 'invoice_num' => 'INV-99', 'date' => now()->subDays(2),
        'due_date' => now()->addDays(30), 'total' => 5, 'status' => 'unpaid',
    ]);
    $hundred = Invoice::factory()->create([
        'client_id' => $amy->id, 'invoice_num' => 'INV-100', 'date' => now()->subDays(9),
        'due_date' => now()->addDays(3), 'total' => 80, 'status' => 'overdue',
    ]);

    $get = fn (array $q) => $this->actingAs($admin, 'admin')->get(route('admin.invoices.index', $q + ['status' => 'all']))->assertOk();

    // INV-99 before INV-100: by number, not by the characters.
    expect(listedIds($get(['sort' => 'number', 'dir' => 'asc']), 'invoices'))->toBe([$ninety->id, $hundred->id])
        ->and(listedIds($get(['sort' => 'number', 'dir' => 'desc']), 'invoices'))->toBe([$hundred->id, $ninety->id])
        ->and(listedIds($get(['sort' => 'client', 'dir' => 'asc']), 'invoices'))->toBe([$hundred->id, $ninety->id])
        ->and(listedIds($get(['sort' => 'date', 'dir' => 'asc']), 'invoices'))->toBe([$hundred->id, $ninety->id])
        ->and(listedIds($get(['sort' => 'due_date', 'dir' => 'desc']), 'invoices'))->toBe([$ninety->id, $hundred->id])
        ->and(listedIds($get(['sort' => 'total', 'dir' => 'desc']), 'invoices'))->toBe([$hundred->id, $ninety->id])
        ->and(listedIds($get(['sort' => 'status', 'dir' => 'asc']), 'invoices'))->toBe([$hundred->id, $ninety->id]);
});

it('keeps the invoice search by client name working while sorted by client', function () {
    $admin = listSortingAdmin();
    $wanted = Invoice::factory()->create(['client_id' => Client::factory()->create(['first_name' => 'Needle'])->id]);
    Invoice::factory()->create(['client_id' => Client::factory()->create(['first_name' => 'Hay'])->id]);

    $response = $this->actingAs($admin, 'admin')
        ->get(route('admin.invoices.index', ['search' => 'Needle', 'sort' => 'client', 'dir' => 'desc']))
        ->assertOk();

    expect(listedIds($response, 'invoices'))->toBe([$wanted->id]);
});

it('sorts the domain list by name, client, dates and status from its headings', function () {
    $admin = listSortingAdmin();
    $zed = Client::factory()->create(['first_name' => 'Zed', 'last_name' => 'One']);
    $amy = Client::factory()->create(['first_name' => 'Amy', 'last_name' => 'Two']);
    $alpha = Domain::factory()->create([
        'client_id' => $zed->id, 'domain' => 'alpha.example', 'registration_date' => now()->subYears(2),
        'expiry_date' => now()->addDays(300), 'status' => 'pending',
    ]);
    $beta = Domain::factory()->create([
        'client_id' => $amy->id, 'domain' => 'beta.example', 'registration_date' => now()->subYear(),
        'expiry_date' => now()->addDays(10), 'status' => 'active',
    ]);

    $get = fn (array $q) => $this->actingAs($admin, 'admin')->get(route('admin.domains.index', $q))->assertOk();

    expect(listedIds($get(['sort' => 'domain', 'dir' => 'asc']), 'domains'))->toBe([$alpha->id, $beta->id])
        ->and(listedIds($get(['sort' => 'domain', 'dir' => 'desc']), 'domains'))->toBe([$beta->id, $alpha->id])
        ->and(listedIds($get(['sort' => 'client', 'dir' => 'asc']), 'domains'))->toBe([$beta->id, $alpha->id])
        ->and(listedIds($get(['sort' => 'registration_date', 'dir' => 'asc']), 'domains'))->toBe([$alpha->id, $beta->id])
        ->and(listedIds($get(['sort' => 'expiry_date', 'dir' => 'asc']), 'domains'))->toBe([$beta->id, $alpha->id])
        ->and(listedIds($get(['sort' => 'status', 'dir' => 'asc']), 'domains'))->toBe([$beta->id, $alpha->id]);
});

it('replaces the domain sort box with headings', function () {
    Domain::factory()->create();

    $page = $this->actingAs(listSortingAdmin(), 'admin')
        ->get(route('admin.domains.index'))
        ->assertOk()
        ->getContent();

    expect($page)->not->toContain('<select name="sort"')
        ->and($page)->toContain('sort=expiry_date&amp;dir=asc')
        ->and($page)->toContain('sort=registration_date&amp;dir=asc');
});

it('sorts the ticket list by subject, department, priority, status and last reply', function () {
    $admin = listSortingAdmin();
    $billing = TicketDepartment::factory()->create(['name' => 'Billing']);
    $technical = TicketDepartment::factory()->create(['name' => 'Technical']);
    $low = Ticket::factory()->create([
        'title' => 'Zebra crossing', 'department_id' => $technical->id, 'priority' => 'Low',
        'status' => 'Open', 'last_reply' => now()->subHours(1),
    ]);
    $high = Ticket::factory()->create([
        'title' => 'Apple pie', 'department_id' => $billing->id, 'priority' => 'High',
        'status' => 'Answered', 'last_reply' => now()->subDays(2),
    ]);
    $medium = Ticket::factory()->create([
        'title' => 'Mango', 'department_id' => $billing->id, 'priority' => 'Medium',
        'status' => 'Closed', 'last_reply' => now()->subDays(5),
    ]);

    $get = fn (array $q) => $this->actingAs($admin, 'admin')->get(route('admin.tickets.index', $q))->assertOk();

    expect(listedIds($get(['sort' => 'subject', 'dir' => 'asc']), 'tickets'))->toBe([$high->id, $medium->id, $low->id])
        ->and(listedIds($get(['sort' => 'subject', 'dir' => 'desc']), 'tickets'))->toBe([$low->id, $medium->id, $high->id])
        ->and(listedIds($get(['sort' => 'department', 'dir' => 'desc']), 'tickets')[0])->toBe($low->id)
        // By urgency, not alphabetically.
        ->and(listedIds($get(['sort' => 'priority', 'dir' => 'asc']), 'tickets'))->toBe([$low->id, $medium->id, $high->id])
        ->and(listedIds($get(['sort' => 'priority', 'dir' => 'desc']), 'tickets'))->toBe([$high->id, $medium->id, $low->id])
        ->and(listedIds($get(['sort' => 'status', 'dir' => 'asc']), 'tickets'))->toBe([$high->id, $medium->id, $low->id])
        ->and(listedIds($get(['sort' => 'last_reply', 'dir' => 'asc']), 'tickets'))->toBe([$medium->id, $high->id, $low->id]);
});

it('falls back to the default order on a key that is not offered', function (string $route, array $value) {
    $admin = listSortingAdmin();
    Client::factory()->create();
    Domain::factory()->create();
    Ticket::factory()->create();
    Invoice::factory()->create();
    Service::factory()->create();

    $this->actingAs($admin, 'admin')
        ->get(route($route, $value))
        ->assertOk();
})->with([
    'clients' => ['admin.clients.index', ['sort' => 'password', 'dir' => 'asc']],
    'services' => ['admin.services.index', ['sort' => 'id;DROP TABLE services', 'dir' => 'desc']],
    'invoices' => ['admin.invoices.index', ['sort' => '(select 1)', 'dir' => 'asc; drop']],
    'domains' => ['admin.domains.index', ['sort' => ['domain'], 'dir' => ['x']]],
    'tickets' => ['admin.tickets.index', ['sort' => 'tickets.title`', 'dir' => 'sideways']],
]);

it('gives a list its default order for an unknown key', function () {
    $admin = listSortingAdmin();
    $older = Client::factory()->create(['created_at' => now()->subDays(5), 'first_name' => 'Aaron']);
    $newer = Client::factory()->create(['created_at' => now(), 'first_name' => 'Zack']);

    $response = $this->actingAs($admin, 'admin')
        ->get(route('admin.clients.index', ['sort' => 'email`; --', 'dir' => 'asc']))
        ->assertOk();

    // Newest first, as before the headings.
    expect(listedIds($response, 'clients'))->toBe([$newer->id, $older->id]);
});

it('remembers the chosen order per list on a later visit', function () {
    $admin = listSortingAdmin();
    $alpha = Domain::factory()->create(['domain' => 'alpha.example', 'created_at' => now()->subDay()]);
    $beta = Domain::factory()->create(['domain' => 'beta.example', 'created_at' => now()]);
    $ticket = Ticket::factory()->create();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.domains.index', ['sort' => 'domain', 'dir' => 'asc']))
        ->assertOk();

    // Another list's order is its own.
    $this->actingAs($admin, 'admin')->get(route('admin.tickets.index'))->assertOk();

    $later = $this->actingAs($admin, 'admin')->get(route('admin.domains.index'))->assertOk();
    expect(listedIds($later, 'domains'))->toBe([$alpha->id, $beta->id]);
    expect($later->viewData('sorting')->key())->toBe('domain');

    $tickets = $this->actingAs($admin, 'admin')->get(route('admin.tickets.index'))->assertOk();
    expect($tickets->viewData('sorting')->isActive())->toBeFalse();

    // Reset forgets it: the default order again, newest first.
    $reset = $this->actingAs($admin, 'admin')
        ->get($later->viewData('sorting')->resetUrl())
        ->assertOk();
    expect(listedIds($reset, 'domains'))->toBe([$beta->id, $alpha->id]);

    $afterReset = $this->actingAs($admin, 'admin')->get(route('admin.domains.index'))->assertOk();
    expect(listedIds($afterReset, 'domains'))->toBe([$beta->id, $alpha->id]);
});

it('keeps the order on the page links, also when it was remembered', function () {
    $admin = listSortingAdmin();
    Client::factory()->count(30)->create(['status' => 'active']);

    /** The link to page 2, its query read into an array. */
    $pageTwo = function ($response): array {
        preg_match('/href="([^"]*page=2[^"]*)"/', $response->getContent(), $match);
        parse_str((string) parse_url(html_entity_decode($match[1] ?? ''), PHP_URL_QUERY), $query);

        return $query;
    };

    $filtered = $this->actingAs($admin, 'admin')
        ->get(route('admin.clients.index', ['sort' => 'name', 'dir' => 'desc', 'status' => 'active']))
        ->assertOk();
    expect($pageTwo($filtered))->toMatchArray(['sort' => 'name', 'dir' => 'desc', 'status' => 'active']);

    // Without the order in the address, the remembered one is on the links.
    $remembered = $this->actingAs($admin, 'admin')->get(route('admin.clients.index'))->assertOk();
    expect($pageTwo($remembered))->toMatchArray(['sort' => 'name', 'dir' => 'desc']);

    $second = $this->actingAs($admin, 'admin')->get(route('admin.clients.index', $pageTwo($remembered)))->assertOk();
    expect($second->viewData('clients')->currentPage())->toBe(2)
        ->and($second->viewData('sorting')->key())->toBe('name');
});

it('keeps the order when a filter is applied', function () {
    $admin = listSortingAdmin();
    $amy = Client::factory()->create(['first_name' => 'Amy', 'last_name' => 'A', 'status' => 'active']);
    $zed = Client::factory()->create(['first_name' => 'Zed', 'last_name' => 'Z', 'status' => 'active']);
    Client::factory()->create(['first_name' => 'Closed', 'status' => 'closed']);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.clients.index', ['sort' => 'name', 'dir' => 'desc']))
        ->assertOk();

    // The filter form does not carry the order; it is kept all the same.
    $filtered = $this->actingAs($admin, 'admin')
        ->get(route('admin.clients.index', ['status' => 'active']))
        ->assertOk();

    expect(listedIds($filtered, 'clients'))->toBe([$zed->id, $amy->id]);
});

it('marks the active heading and links it to the other direction', function () {
    $admin = listSortingAdmin();
    Invoice::factory()->create();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.invoices.index', ['status' => 'all', 'sort' => 'total', 'dir' => 'asc']))
        ->assertOk()
        ->assertSee('aria-sort="ascending"', false)
        ->assertSee('sort=total&amp;dir=desc', false)
        ->assertSee('▲', false);
});
