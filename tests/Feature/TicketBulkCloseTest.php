<?php

use App\Events\TicketClosed;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/*
 * Clearing a queue after an incident means closing many tickets. The list
 * already selects rows for bulk delete; "Close selected" closes them through
 * the same service path the per-ticket options panel uses - TicketClosed
 * fires per ticket, the activity log records it, already-closed tickets are
 * skipped, and no email goes out (closing never emails).
 */

function bulkCloseTicket(string $status = 'open'): Ticket
{
    $client = Client::factory()->create();
    $department = TicketDepartment::create(['name' => 'Bulk '.uniqid(), 'hidden' => false]);

    return Ticket::create([
        'client_id' => $client->id,
        'department_id' => $department->id,
        'title' => 'bulk close me',
        'message' => 'incident aftermath',
        'tid' => (string) random_int(100000, 999999),
        'status' => $status,
        'priority' => 'low',
        'name' => $client->first_name,
        'email' => 'customer@example.test',
    ]);
}

test('staff can close selected tickets in one action', function () {
    Event::fake([TicketClosed::class]);
    $admin = Admin::factory()->create();
    $one = bulkCloseTicket();
    $two = bulkCloseTicket();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.tickets.bulk-close'), ['ticket_ids' => [$one->id, $two->id]])
        ->assertRedirect();

    expect($one->fresh()->status)->toBe('Closed')
        ->and($two->fresh()->status)->toBe('Closed');
    Event::assertDispatchedTimes(TicketClosed::class, 2);
    $this->assertDatabaseHas('activity_logs', [
        'client_id' => $one->client_id,
        'user' => $admin->username,
        'description' => "Ticket #{$one->tid} closed (bulk) by {$admin->username}",
    ]);
});

test('already-closed tickets are skipped, not double-processed', function () {
    Event::fake([TicketClosed::class]);
    $admin = Admin::factory()->create();
    $open = bulkCloseTicket('open');
    $closed = bulkCloseTicket('Closed');

    $response = $this->actingAs($admin, 'admin')
        ->post(route('admin.tickets.bulk-close'), ['ticket_ids' => [$open->id, $closed->id]]);

    $response->assertSessionHas('success', __('admin.tickets.bulk_closed', ['count' => 1]));
    Event::assertDispatchedTimes(TicketClosed::class, 1);
    Event::assertDispatched(TicketClosed::class, fn ($e) => $e->ticket->id === $open->id);
});

test('an empty selection is rejected', function () {
    $admin = Admin::factory()->create();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.tickets.bulk-close'), ['ticket_ids' => []])
        ->assertSessionHasErrors('ticket_ids');
});

test('nobody is mailed, and the button says so', function () {
    Mail::fake();
    $admin = Admin::factory()->create();
    $ticket = bulkCloseTicket();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.index'))
        ->assertOk()
        ->assertSee(__('admin.tickets.bulk_close'))
        ->assertSee('no email');

    // No Event::fake() here: whatever listens to TicketClosed runs.
    $this->actingAs($admin, 'admin')
        ->post(route('admin.tickets.bulk-close'), ['ticket_ids' => [$ticket->id]])
        ->assertSessionHas('success');

    expect($ticket->fresh()->status)->toBe('Closed');
    Mail::assertNothingOutgoing();
});
