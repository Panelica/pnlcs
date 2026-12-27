<?php

use App\Events\TicketOpened;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketMessageRevision;
use App\Models\TicketNote;
use App\Models\TicketReply;
use Illuminate\Support\Facades\Event;

/*
 * Customers raise a new subject inside an old ticket, or open two tickets for
 * one problem. The ticket page could neither split replies off nor merge two
 * tickets; merging was an API action alone, and it left the merged ticket's
 * opening message behind on the closed ticket.
 */

function tsmAdmin(array $permissions = ['view_tickets', 'manage_tickets']): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => $permissions])->id]);
}

function tsmDepartment(string $name = 'Support'): TicketDepartment
{
    return TicketDepartment::create(['name' => $name, 'hidden' => false, 'sort_order' => 1]);
}

function tsmTicket(Client $client, array $attributes = []): Ticket
{
    return Ticket::factory()->create($attributes + [
        'client_id' => $client->id,
        'department_id' => tsmDepartment()->id,
        'status' => 'Open',
    ]);
}

function tsmReply(Ticket $ticket, string $message, string $at, ?string $admin = null): TicketReply
{
    $reply = TicketReply::factory()->create(['ticket_id' => $ticket->id, 'message' => $message, 'admin' => $admin]);
    $reply->forceFill(['created_at' => $at])->save();

    return $reply;
}

test('a merge moves the opening message, replies and notes, in time order, and keeps the survivor as it was', function () {
    $client = Client::factory()->create();
    $billing = tsmDepartment('Billing');
    $staff = tsmAdmin();
    $into = tsmTicket($client, ['message' => 'First problem', 'status' => 'In Progress', 'department_id' => $billing->id, 'flag' => $staff->id, 'created_at' => '2026-01-01 09:00:00']);
    tsmReply($into, 'Answer to first', '2026-01-01 12:00:00', 'agent');
    $from = tsmTicket($client, ['message' => 'Same problem again', 'created_at' => '2026-01-01 10:00:00']);
    tsmReply($from, 'More detail', '2026-01-01 11:00:00');
    TicketNote::create(['ticket_id' => $from->id, 'admin' => 'agent', 'message' => 'Internal']);

    $this->actingAs($staff, 'admin')->post(route('admin.tickets.merge', $from), ['into' => '#'.$into->tid])
        ->assertRedirect(route('admin.tickets.show', $into));

    $into->refresh();
    expect($into->replies->pluck('message')->all())->toBe(['Same problem again', 'More detail', 'Answer to first'])
        ->and($into->status)->toBe('In Progress')
        ->and($into->department_id)->toBe($billing->id)
        ->and((int) $into->flag)->toBe($staff->id)
        ->and($into->notes()->pluck('message')->all())->toContain('Internal', "Ticket #{$from->tid} ({$from->title}) was merged into this ticket.")
        ->and($from->fresh()->status)->toBe('Closed')
        ->and($from->fresh()->merged_ticket_id)->toBe($into->id)
        ->and($from->notes()->pluck('message')->all())->toBe(["Merged into ticket #{$into->tid}."]);
});

test('a ticket is not merged into another customer\'s ticket, nor into itself', function () {
    $from = tsmTicket(Client::factory()->create());
    $other = tsmTicket(Client::factory()->create());

    $this->actingAs(tsmAdmin(), 'admin')->post(route('admin.tickets.merge', $from), ['into' => $other->tid])
        ->assertSessionHasErrors(['into' => __('admin.tickets.merge_other_client')]);
    $this->actingAs(tsmAdmin(), 'admin')->post(route('admin.tickets.merge', $from), ['into' => $from->tid])
        ->assertSessionHasErrors(['into' => __('admin.tickets.merge_not_found')]);

    expect($from->fresh()->status)->toBe('Open');
});

test('a split opens a ticket from the chosen replies, with their dates and files', function () {
    Event::fake([TicketOpened::class]);
    $client = Client::factory()->create();
    $ticket = tsmTicket($client, ['title' => 'Hosting', 'message' => 'Site slow']);
    $keep = tsmReply($ticket, 'Still slow', '2026-02-01 10:00:00');
    $a = tsmReply($ticket, 'Also, my invoice is wrong', '2026-02-01 11:00:00');
    $a->update(['attachment' => "ticket-attachments/{$ticket->id}/invoice.pdf"]);
    $b = tsmReply($ticket, 'We will fix the invoice', '2026-02-01 12:00:00', 'agent');
    $billing = tsmDepartment('Billing');

    $this->actingAs(tsmAdmin(), 'admin')->post(route('admin.tickets.split', $ticket), [
        'reply_ids' => [$b->id, $a->id],
        'title' => 'Invoice',
        'department_id' => $billing->id,
        'priority' => 'High',
    ])->assertRedirect();

    $new = Ticket::where('title', 'Invoice')->firstOrFail();
    expect($new->client_id)->toBe($client->id)
        ->and($new->department_id)->toBe($billing->id)
        ->and($new->priority)->toBe('High')
        ->and($new->message)->toBe('Also, my invoice is wrong')
        ->and($new->attachment)->toBe("ticket-attachments/{$ticket->id}/invoice.pdf")
        ->and($new->created_at->toDateTimeString())->toBe('2026-02-01 11:00:00')
        ->and($new->replies->pluck('message')->all())->toBe(['We will fix the invoice'])
        ->and($new->replies->first()->created_at->toDateTimeString())->toBe('2026-02-01 12:00:00')
        ->and($new->status)->toBe('Answered')
        ->and($ticket->fresh()->replies->pluck('id')->all())->toBe([$keep->id])
        ->and($ticket->notes()->pluck('message')->all())->toBe(["2 message(s) split into ticket #{$new->tid}."]);

    Event::assertNotDispatched(TicketOpened::class);
});

test('the email a trimmed reply arrived as, and its earlier texts, survive a split and a merge', function () {
    $client = Client::factory()->create();
    $ticket = tsmTicket($client);
    $reply = tsmReply($ticket, 'New text, corrected', '2026-02-01 11:00:00');
    $reply->update(['original_message' => "New text\n> the quoted conversation", 'editor' => 'agent', 'edited_at' => '2026-02-01 12:00:00']);
    TicketMessageRevision::create(['ticket_id' => $ticket->id, 'ticket_reply_id' => $reply->id, 'message' => 'New text', 'editor' => 'agent']);
    $staff = tsmAdmin();

    $this->actingAs($staff, 'admin')->post(route('admin.tickets.split', $ticket), [
        'reply_ids' => [$reply->id], 'title' => 'Split off', 'department_id' => $ticket->department_id, 'priority' => 'Medium',
    ])->assertRedirect();

    $new = Ticket::where('title', 'Split off')->firstOrFail();
    expect($new->original_message)->toContain('the quoted conversation')
        ->and($new->editor)->toBe('agent')
        ->and($new->edited_at->toDateTimeString())->toBe('2026-02-01 12:00:00')
        ->and($new->revisions()->pluck('message')->all())->toBe(['New text']);
    $this->actingAs($staff, 'admin')->get(route('admin.tickets.show', $new))->assertOk()->assertSee('the quoted conversation');

    $this->actingAs($staff, 'admin')->post(route('admin.tickets.merge', $new), ['into' => $ticket->tid])->assertRedirect();
    expect($ticket->replies()->value('original_message'))->toContain('the quoted conversation');
});

test('the customer is told about a split ticket only when staff ask', function () {
    Event::fake([TicketOpened::class]);
    $ticket = tsmTicket(Client::factory()->create());
    $reply = tsmReply($ticket, 'New subject', '2026-02-01 10:00:00');

    $this->actingAs(tsmAdmin(), 'admin')->post(route('admin.tickets.split', $ticket), [
        'reply_ids' => [$reply->id], 'title' => 'New', 'department_id' => $ticket->department_id, 'priority' => 'Medium', 'notify' => '1',
    ])->assertRedirect();

    Event::assertDispatched(TicketOpened::class, fn ($e) => $e->ticket->title === 'New' && $e->isAdmin);
});

test('a reply of another ticket cannot be split off, and staff without manage_tickets cannot split or merge', function () {
    $client = Client::factory()->create();
    $ticket = tsmTicket($client);
    $foreign = tsmReply(tsmTicket($client), 'Not here', '2026-02-01 10:00:00');

    $this->actingAs(tsmAdmin(), 'admin')->post(route('admin.tickets.split', $ticket), [
        'reply_ids' => [$foreign->id], 'title' => 'X', 'department_id' => $ticket->department_id, 'priority' => 'Low',
    ])->assertSessionHasErrors('reply_ids');

    $this->actingAs(tsmAdmin(['view_tickets', 'reply_tickets']), 'admin')->post(route('admin.tickets.merge', $ticket), ['into' => '1'])->assertForbidden();
    $this->actingAs(tsmAdmin(['view_tickets', 'reply_tickets']), 'admin')->post(route('admin.tickets.split', $ticket), ['reply_ids' => [$foreign->id]])->assertForbidden();
});

test('the ticket page offers split and merge to staff who manage tickets', function () {
    $ticket = tsmTicket(Client::factory()->create());
    tsmReply($ticket, 'Hello', '2026-02-01 10:00:00');

    $this->actingAs(tsmAdmin(), 'admin')->get(route('admin.tickets.show', $ticket))->assertOk()
        ->assertSee(route('admin.tickets.split', $ticket), false)
        ->assertSee(route('admin.tickets.merge', $ticket), false)
        ->assertSee('form="split-form"', false);
});
