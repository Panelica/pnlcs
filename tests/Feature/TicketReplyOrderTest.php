<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketReply;
use App\Models\User;

/*
 * Long threads read from the fresh end. ?order=newest flips the reply list
 * on both the admin and the customer ticket view; the default stays
 * oldest-first, and a toggle link flips between them. The customer's browser
 * remembers the choice in a cookie the server reads; staff have a preference
 * for it (TicketReplyOrderPreferenceTest).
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

/** The customer behind a ticket, able to open it. */
function replyOrderCustomer(Ticket $ticket): User
{
    $user = User::factory()->create();
    $user->clients()->attach($ticket->client_id);

    return $user;
}

test('the customer sees the oldest reply first until the browser remembers another choice', function () {
    $ticket = ticketWithReplies();
    $page = route('client.tickets.show', $ticket);
    $this->actingAs(replyOrderCustomer($ticket));

    $html = $this->get($page)->assertOk()
        ->assertSee(e(route('client.tickets.show', ['ticket' => $ticket, 'order' => 'newest'])), false)
        ->assertCookieMissing('pnlcs_ticket_order')
        ->getContent();
    expect(strpos($html, 'reply one'))->toBeLessThan(strpos($html, 'reply three'));

    $this->get($page.'?order=newest')->assertOk()->assertCookie('pnlcs_ticket_order', 'newest');

    // The next visit asks for nothing and still reads newest-first, with the
    // way back on the page.
    $html = $this->withCookie('pnlcs_ticket_order', 'newest')->get($page)->assertOk()
        ->assertSee(e(route('client.tickets.show', ['ticket' => $ticket, 'order' => 'oldest'])), false)
        ->getContent();
    expect(strpos($html, 'reply three'))->toBeLessThan(strpos($html, 'reply one'));

    $html = $this->withCookie('pnlcs_ticket_order', 'newest')->get($page.'?order=oldest')->assertOk()
        ->assertCookie('pnlcs_ticket_order', 'oldest')->getContent();
    expect(strpos($html, 'reply one'))->toBeLessThan(strpos($html, 'reply three'));
});

test('an order nobody offers changes nothing', function (string $query) {
    $ticket = ticketWithReplies();

    $html = $this->actingAs(replyOrderCustomer($ticket))
        ->get(route('client.tickets.show', $ticket).$query)
        ->assertOk()->assertCookieMissing('pnlcs_ticket_order')->getContent();
    expect(strpos($html, 'reply one'))->toBeLessThan(strpos($html, 'reply three'));

    $html = $this->actingAs(Admin::factory()->create(), 'admin')
        ->get(route('admin.tickets.show', $ticket).$query)->assertOk()->getContent();
    expect(strpos($html, 'reply one'))->toBeLessThan(strpos($html, 'reply three'));
})->with(['?order=sideways', '?order[]=newest']);

test('there is no link while there is nothing to turn round', function () {
    $ticket = ticketWithReplies();
    TicketReply::where('ticket_id', $ticket->id)->where('message', '!=', 'reply one')->delete();

    $this->actingAs(replyOrderCustomer($ticket))->get(route('client.tickets.show', $ticket))
        ->assertOk()->assertSee('reply one')->assertDontSee('reply-order-toggle', false);
    $this->actingAs(Admin::factory()->create(), 'admin')->get(route('admin.tickets.show', $ticket))
        ->assertOk()->assertSee('reply one')->assertDontSee('reply-order-toggle', false);
});

test('newest first goes by the date of a reply, not by the order it was stored in', function () {
    // Merging tickets stores the other ticket's first message last, with the
    // date it was written on.
    $ticket = ticketWithReplies();
    TicketReply::where('ticket_id', $ticket->id)->where('message', 'reply three')->update(['created_at' => now()->subYear()]);

    $order = fn (string $html) => collect(['reply one', 'reply two', 'reply three'])->sortBy(fn ($text) => strpos($html, $text))->values()->all();

    $html = $this->actingAs(Admin::factory()->create(), 'admin')
        ->get(route('admin.tickets.show', ['ticket' => $ticket, 'order' => 'newest']))->assertOk()->getContent();
    expect($order($html))->toBe(['reply two', 'reply one', 'reply three']);

    $html = $this->actingAs(replyOrderCustomer($ticket))
        ->get(route('client.tickets.show', ['ticket' => $ticket, 'order' => 'newest']))->assertOk()->getContent();
    expect($order($html))->toBe(['reply two', 'reply one', 'reply three']);
});
