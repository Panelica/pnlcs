<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;

/*
 * The ticket list can be narrowed to the tickets assigned to the member of
 * staff looking at it. The assignee is tickets.flag, the admin id the
 * "assigned to" box on the ticket page writes.
 */

function atmAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
}

function atmTicket(string $title, array $attributes = []): Ticket
{
    return Ticket::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'department_id' => TicketDepartment::firstOrCreate(['name' => 'Support'], ['hidden' => false, 'sort_order' => 1])->id,
        'title' => $title,
        'status' => 'Open',
        'priority' => 'Medium',
        ...$attributes,
    ]);
}

it('lists only the tickets assigned to the member of staff asking', function () {
    $me = atmAdmin();
    $colleague = atmAdmin();
    atmTicket('Mine to answer', ['flag' => $me->id]);
    atmTicket('A colleague has this one', ['flag' => $colleague->id]);
    atmTicket('Nobody has picked this up');
    // Opened by me for a customer, but handed to a colleague: tickets.admin
    // carries my username and the ticket is still not mine.
    atmTicket('Opened by me, assigned elsewhere', ['admin' => $me->username, 'flag' => $colleague->id]);

    $this->actingAs($me, 'admin')
        ->get(route('admin.tickets.index', ['mine' => 1]))
        ->assertOk()
        ->assertSee('Mine to answer')
        ->assertDontSee('A colleague has this one')
        ->assertDontSee('Nobody has picked this up')
        ->assertDontSee('Opened by me, assigned elsewhere');
});

it('follows the assignment made on the ticket page', function () {
    $me = atmAdmin();
    $ticket = atmTicket('Handed over on the page');

    $this->actingAs(atmAdmin(), 'admin')
        ->put(route('admin.tickets.update', $ticket), [
            'status' => $ticket->status,
            'priority' => 'Medium',
            'department_id' => $ticket->department_id,
            'flag' => $me->id,
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($me, 'admin')
        ->get(route('admin.tickets.index', ['mine' => 1]))
        ->assertOk()
        ->assertSee('Handed over on the page');
});

it('shows staff with nothing assigned an empty list, not everybody else\'s', function () {
    atmTicket('Somebody else\'s', ['flag' => atmAdmin()->id]);
    atmTicket('Unassigned');

    $this->actingAs(atmAdmin(), 'admin')
        ->get(route('admin.tickets.index', ['mine' => 1]))
        ->assertOk()
        ->assertDontSee('Somebody else\'s')
        ->assertDontSee('Unassigned');
});

it('keeps the other filters when the toggle is switched on and off', function () {
    $me = atmAdmin();
    atmTicket('Mine and high', ['flag' => $me->id, 'priority' => 'High']);
    atmTicket('Mine and low', ['flag' => $me->id, 'priority' => 'Low']);

    $this->actingAs($me, 'admin')
        ->get(route('admin.tickets.index', ['mine' => 1, 'priority' => 'High']))
        ->assertOk()
        ->assertSee('Mine and high')
        ->assertDontSee('Mine and low')
        // The toggle's own link drops `mine` and keeps the rest.
        ->assertSee(e(route('admin.tickets.index', ['priority' => 'High'])), false);

    $this->actingAs($me, 'admin')
        ->get(route('admin.tickets.index', ['priority' => 'High']))
        ->assertSee(e(route('admin.tickets.index', ['priority' => 'High', 'mine' => 1])), false);
});
