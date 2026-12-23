<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use Illuminate\Support\Facades\Mail;

/*
 * The admin forms that list every client use Client::forAdminSelect():
 * active clients first, then by the label the lists print, which is the same
 * in all of them. Inactive clients stay selectable - billing a closing account
 * is legitimate - they just stop crowding the top of the list.
 */

test('forAdminSelect orders active clients first, then company and names', function () {
    $inactive = Client::factory()->create([
        'status' => 'closed', 'company_name' => null, 'first_name' => 'Anna', 'last_name' => 'Able',
    ]);
    $company = Client::factory()->create([
        'status' => 'active', 'company_name' => 'Zebra Corp', 'first_name' => 'Xena', 'last_name' => 'Yates',
    ]);
    $named = Client::factory()->create([
        'status' => 'active', 'company_name' => null, 'first_name' => 'Mid', 'last_name' => 'Bee',
    ]);

    $ordered = Client::forAdminSelect()
        ->whereIn('id', [$named->id, $company->id, $inactive->id])
        ->pluck('id')->all();

    expect($ordered)->toBe([$named->id, $company->id, $inactive->id]);
});

test('the create-invoice client dropdown follows that order', function () {
    $admin = Admin::factory()->create();
    $inactive = Client::factory()->create([
        'status' => 'closed', 'company_name' => null, 'first_name' => 'Anna', 'last_name' => 'Able',
    ]);
    $company = Client::factory()->create([
        'status' => 'active', 'company_name' => 'Zebra Corp', 'first_name' => 'Xena', 'last_name' => 'Yates',
    ]);
    $named = Client::factory()->create([
        'status' => 'active', 'company_name' => null, 'first_name' => 'Mid', 'last_name' => 'Bee',
    ]);

    $html = $this->actingAs($admin, 'admin')
        ->get(route('admin.invoices.create'))
        ->assertOk()
        ->getContent();

    // Only the client picker: the ids are small numbers and value="1" appears
    // all over the page.
    expect(preg_match('/<select name="client_id".*?<\/select>/s', $html, $picker))->toBe(1);

    $posNamed = strpos($picker[0], "value=\"{$named->id}\"");
    $posCompany = strpos($picker[0], "value=\"{$company->id}\"");
    $posInactive = strpos($picker[0], "value=\"{$inactive->id}\"");

    expect($posNamed)->not->toBeFalse()
        ->and($posCompany)->not->toBeFalse()
        ->and($posInactive)->not->toBeFalse()
        ->and($posNamed)->toBeLessThan($posCompany)
        ->and($posCompany)->toBeLessThan($posInactive);
});

test('Create Ticket suggests the clients by name and still takes an id or an email address', function () {
    // It was a bare text box: opening a ticket for somebody meant knowing
    // their id or copying their address from another screen.
    Mail::fake();
    $admin = Admin::factory()->create();
    $client = Client::factory()->create(['status' => 'active', 'first_name' => 'Pia', 'last_name' => 'Picked']);
    $department = TicketDepartment::create(['name' => 'Support', 'hidden' => false, 'sort_order' => 1]);

    $html = $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.create'))
        ->assertOk()
        ->assertSee('name="client"', false)
        ->assertSee('list="t-clients"', false)
        ->getContent();

    expect(preg_match('/<datalist id="t-clients">.*?<\/datalist>/s', $html, $suggestions))->toBe(1)
        ->and($suggestions[0])->toContain("value=\"{$client->id}\"", e($client->email));

    $open = fn (string $typed) => $this->actingAs($admin, 'admin')
        ->post(route('admin.tickets.store'), [
            'client' => $typed,
            'department_id' => $department->id,
            'subject' => 'Opened from the client box',
            'message' => 'For this customer.',
            'priority' => 'Medium',
        ])
        ->assertSessionHasNoErrors();

    // What picking a suggestion puts in the box, and what staff could always type.
    $open((string) $client->id);
    $open($client->email);

    expect(Ticket::where('client_id', $client->id)->count())->toBe(2);
});

test('companies and people share one alphabet, and an empty company is no company', function () {
    $ids = collect([
        ['company_name' => 'Beta Ltd', 'first_name' => 'Zoe', 'last_name' => 'Zane'],
        ['company_name' => null, 'first_name' => 'Cara', 'last_name' => 'Able'],
        ['company_name' => '', 'first_name' => 'Anna', 'last_name' => 'Young'],
        ['company_name' => null, 'first_name' => 'Anna', 'last_name' => 'Bell'],
    ])->map(fn (array $name) => Client::factory()->create(['status' => 'active', 'email' => strtolower($name['last_name']).'@example.test'] + $name)->id);

    expect(Client::forAdminSelect()->whereIn('id', $ids)->get()->map->select_label->all())->toBe([
        'Anna Bell (bell@example.test)',
        'Anna Young (young@example.test)',
        'Beta Ltd — Zoe Zane (zane@example.test)',
        'Cara Able (able@example.test)',
    ]);
});

test('every list that picks a client prints the same label', function (string $route) {
    $client = Client::factory()->create(['status' => 'active', 'company_name' => 'Zebra Corp', 'first_name' => 'Xena', 'last_name' => 'Yates', 'email' => 'xena@example.test']);

    $this->actingAs(Admin::factory()->create(), 'admin')
        ->get(route($route))
        ->assertOk()
        ->assertSee($client->select_label)
        ->assertSee('Zebra Corp — Xena Yates (xena@example.test)');
})->with(['admin.invoices.create', 'admin.quotes.create', 'admin.projects.create', 'admin.bulk.mass-email', 'admin.config.billable-items', 'admin.tickets.create']);

test('a role that may not list clients gets the box without the suggestions', function () {
    $client = Client::factory()->create(['status' => 'active', 'first_name' => 'Pia', 'last_name' => 'Private', 'email' => 'pia@example.test']);
    $role = AdminRole::factory()->create(['is_full_admin' => false, 'permissions' => ['list_tickets', 'view_tickets', 'reply_tickets']]);
    $admin = Admin::factory()->create(['role_id' => $role->id]);

    $this->actingAs($admin, 'admin')->get(route('admin.tickets.create'))
        ->assertOk()
        ->assertSee('name="client"', false)
        ->assertDontSee('t-clients', false)
        ->assertDontSee('pia@example.test');

    // An address typed from the customer's own message still works.
    Mail::fake();
    $department = TicketDepartment::create(['name' => 'Support', 'hidden' => false, 'sort_order' => 1]);
    $this->actingAs($admin, 'admin')->post(route('admin.tickets.store'), [
        'client' => 'pia@example.test', 'department_id' => $department->id,
        'subject' => 'By address', 'message' => 'Hello.', 'priority' => 'Medium',
    ])->assertSessionHasNoErrors();
    expect(Ticket::where('client_id', $client->id)->count())->toBe(1);
});
