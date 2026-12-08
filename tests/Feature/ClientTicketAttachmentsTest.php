<?php

use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketReply;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/*
 * Files on a ticket in the client area. Mail import keeps several paths in
 * the one attachment column, separated by commas; the client page handed the
 * whole column to the disk as one path, so a message with more than one file
 * had a single link that never downloaded anything. The staff page already
 * splits it (attachmentPaths()).
 */

function ctaTicket(): array
{
    $user = User::factory()->create();
    $client = Client::factory()->create();
    $user->clients()->attach($client->id);

    $ticket = Ticket::factory()->create([
        'client_id' => $client->id,
        'department_id' => TicketDepartment::create(['name' => 'Support', 'hidden' => false, 'sort_order' => 1])->id,
    ]);

    return [$user, $ticket];
}

function ctaFile(Ticket $ticket, string $name, string $contents): string
{
    $path = "ticket-attachments/{$ticket->id}/{$name}";
    Storage::disk('local')->put($path, $contents);

    return $path;
}

beforeEach(fn () => Storage::fake('local'));

it('links and downloads every file on a message that came in by mail', function () {
    [$user, $ticket] = ctaTicket();
    $ticket->update(['attachment' => ctaFile($ticket, 'invoice.pdf', 'the invoice').','.ctaFile($ticket, 'contract.pdf', 'the contract')]);
    $reply = TicketReply::create([
        'ticket_id' => $ticket->id,
        'client_id' => $ticket->client_id,
        'message' => 'two more',
        'attachment' => ctaFile($ticket, 'log.txt', 'the log').','.ctaFile($ticket, 'shot.png', 'the shot'),
    ]);

    $this->actingAs($user)->get(route('client.tickets.show', $ticket))
        ->assertOk()
        ->assertSee(['invoice.pdf', 'contract.pdf', 'log.txt', 'shot.png'])
        ->assertSee(route('client.tickets.attachment', [$ticket, 'file' => 1]), false)
        ->assertSee(route('client.tickets.reply.attachment', [$ticket, $reply->id, 'file' => 1]), false);

    expect($this->actingAs($user)->get(route('client.tickets.attachment', [$ticket, 'file' => 1]))->assertOk()->streamedContent())
        ->toBe('the contract')
        ->and($this->actingAs($user)->get(route('client.tickets.reply.attachment', [$ticket, $reply->id, 'file' => 0]))->assertOk()->streamedContent())
        ->toBe('the log');
});

it('serves the first file when no file is named, as the older links do', function () {
    [$user, $ticket] = ctaTicket();
    $ticket->update(['attachment' => ctaFile($ticket, 'single.pdf', 'one file')]);

    expect($this->actingAs($user)->get(route('client.tickets.attachment', $ticket))->assertOk()->streamedContent())
        ->toBe('one file');
});

it('answers 404 for a file that is not there', function (mixed $file) {
    [$user, $ticket] = ctaTicket();
    $ticket->update(['attachment' => ctaFile($ticket, 'single.pdf', 'one file')]);

    $this->actingAs($user)->get(route('client.tickets.attachment', [$ticket, 'file' => $file]))->assertNotFound();
})->with([
    'past the end' => 5,
    'negative' => -1,
    'not a number' => 'x',
]);

it('does not serve another customer\'s files', function () {
    [, $ticket] = ctaTicket();
    [$intruder] = ctaTicket();
    $ticket->update(['attachment' => ctaFile($ticket, 'secret.pdf', 'secret')]);

    $this->actingAs($intruder)->get(route('client.tickets.attachment', [$ticket, 'file' => 0]))->assertForbidden();
});
