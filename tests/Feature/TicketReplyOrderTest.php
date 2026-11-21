<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\User;

/*
 * Long threads read from the fresh end. ?order=newest flips the reply list
 * on both the admin and the customer ticket view; the default stays
 * oldest-first, and a toggle link flips between them.
 */

function ticketWithReplies(): Ticket
{
    $client = Client::factory()->create();
    $department = TicketDepartment::create(['name' => 'Support', 'hidden' => false, 'sort_order' => 1]);
    $ticket = Ticket::create([
        'client_id' => $client->id,
        'department_id' => $department->id,
        'subject' => 'reply order',
        'title' => 'reply order',
        'message' => 'first post',
        'tid' => (string) random_int(100000, 999999),
        'status' => 'open',
        'priority' => 'low',
        'name' => $client->first_name,
        'email' => $client->email,
    ]);
    $ticket->replies()->create(['message' => 'reply one', 'admin' => 'staffer']);
    $ticket->replies()->create(['message' => 'reply two', 'admin' => 'staffer']);
    $ticket->replies()->create(['message' => 'reply three', 'admin' => 'staffer']);

    return $ticket->fresh(['replies']);
}

test('admin ticket view renders replies oldest-first by default and newest-first on request', function () {
    $admin = Admin::factory()->create();
    $ticket = ticketWithReplies();

    $oldest = $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.show', $ticket))
        ->assertOk()
        ->assertSee(__('admin.tickets.order_newest_first'))
        ->getContent();
    expect(strpos($oldest, 'reply one'))->toBeLessThan(strpos($oldest, 'reply three'));

    $newest = $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.show', ['ticket' => $ticket, 'order' => 'newest']))
        ->assertOk()
        ->assertSee(__('admin.tickets.order_oldest_first'))
        ->getContent();
    expect(strpos($newest, 'reply three'))->toBeLessThan(strpos($newest, 'reply one'));
});

test('client ticket view renders replies newest-first on request', function () {
    $ticket = ticketWithReplies();
    $user = User::factory()->create();
    $user->clients()->attach($ticket->client_id);

    $newest = $this->actingAs($user)
        ->get(route('client.tickets.show', ['ticket' => $ticket, 'order' => 'newest']))
        ->assertOk()
        ->getContent();
    expect(strpos($newest, 'reply three'))->toBeLessThan(strpos($newest, 'reply one'));
});
