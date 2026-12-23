<?php

use App\Mail\TicketReplyMail;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use Illuminate\Http\Testing\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/*
 * Staff could not attach anything to a reply - a screenshot meant a separate
 * email thread. The admin reply form now takes one file (the client area's
 * type list and 10 MB limit), stores it beside the ticket's inbound
 * attachments, and the outgoing reply mail carries it, so a customer who
 * answers by mail receives it too.
 */

function outboundTicket(): Ticket
{
    $client = Client::factory()->create();
    $department = TicketDepartment::create(['name' => 'Outbound '.uniqid(), 'hidden' => false]);

    return Ticket::create([
        'client_id' => $client->id,
        'department_id' => $department->id,
        'title' => 'outbound attachment',
        'message' => 'please see the log',
        'tid' => (string) random_int(100000, 999999),
        'status' => 'Open',
        'priority' => 'low',
        'name' => $client->first_name,
        'email' => 'customer@example.test',
    ]);
}

// A fake disk: these write under ticket-attachments/, and on a real one the
// clean-up would be deleting an installation's own files.
beforeEach(fn () => Storage::fake('local'));

test('a staff reply can carry an attachment, stored and mailed', function () {
    Mail::fake();
    $admin = Admin::factory()->create();
    $ticket = outboundTicket();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.tickets.reply', $ticket), [
            'message' => 'here is the log',
            'attachment' => File::create('server.log', 24, 'text/plain'),
        ])
        ->assertRedirect();

    $reply = $ticket->replies()->latest('id')->first();
    expect($reply->attachment)->not->toBeNull()
        ->and(Storage::disk('local')->exists($reply->attachment))->toBeTrue();

    Mail::assertQueued(TicketReplyMail::class, fn ($mail) => $mail->replyId === $reply->id
        && count($mail->attachments()) === 1);
});

test('a reply mailed after a later reply exists still carries its own file, and only its own', function () {
    // The mail is queued. Built late, "the latest staff reply" is no longer
    // the one it is about.
    Mail::fake();
    $admin = Admin::factory()->create();
    $ticket = outboundTicket();

    $this->actingAs($admin, 'admin')->post(route('admin.tickets.reply', $ticket), [
        'message' => 'here is the log',
        'attachment' => File::create('server.log', 24, 'text/plain'),
    ]);
    $this->actingAs($admin, 'admin')->post(route('admin.tickets.reply', $ticket), [
        'message' => 'and one more thing, no file this time',
    ]);

    [$first, $second] = $ticket->replies()->orderBy('id')->get()->all();

    expect((new TicketReplyMail($ticket->fresh(), $first->message, true, $first->id))->attachments())->toHaveCount(1)
        ->and((new TicketReplyMail($ticket->fresh(), $second->message, true, $second->id))->attachments())->toBe([]);
});

test('a reply mail that names no reply carries nothing', function () {
    // The escalation auto-reply and the API raise the same event without one.
    $ticket = outboundTicket();
    $reply = $ticket->replies()->create(['message' => 'earlier, with a file', 'admin' => 'staff']);
    Storage::disk('local')->put("ticket-attachments/{$ticket->id}/old.pdf", 'old');
    $reply->update(['attachment' => "ticket-attachments/{$ticket->id}/old.pdf"]);

    expect((new TicketReplyMail($ticket->fresh(), 'automatic', true))->attachments())->toBe([]);
});

test('a file outside the whitelist is rejected', function () {
    $admin = Admin::factory()->create();
    $ticket = outboundTicket();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.tickets.reply', $ticket), [
            'message' => 'try a script',
            'attachment' => File::create('evil.sh', 10, 'text/x-shellscript'),
        ])
        ->assertSessionHasErrors('attachment');

    expect($ticket->replies()->count())->toBe(0);
});
