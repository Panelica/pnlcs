<?php

/*
 * Files on tickets in the admin area.
 *
 * A customer's attachment was stored and the staff ticket page never showed
 * it: no link, no download route, and no way to send a file back.
 */

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketReply;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function taStaff(array $permissions = ['list_tickets', 'view_tickets', 'reply_tickets']): Admin
{
    return Admin::factory()->create([
        'username' => 'staff'.Str::random(6),
        'role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => $permissions])->id,
    ]);
}

function taTicket(array $attributes = []): Ticket
{
    return Ticket::factory()->create($attributes + [
        'client_id' => Client::factory()->create()->id,
        'department_id' => TicketDepartment::factory()->create()->id,
    ]);
}

function taFile(Ticket $ticket, string $name, string $contents): string
{
    $path = "ticket-attachments/{$ticket->id}/{$name}";
    Storage::disk('local')->put($path, $contents);

    return $path;
}

beforeEach(fn () => Storage::fake('local'));

test('the staff ticket page links the files on the ticket and on its replies, and they download', function () {
    $ticket = taTicket();
    $ticket->update(['attachment' => taFile($ticket, 'invoice.pdf', 'the invoice')]);
    // Mail import keeps several files in the one column, separated by commas.
    $reply = TicketReply::create([
        'ticket_id' => $ticket->id,
        'client_id' => $ticket->client_id,
        'message' => 'two more',
        'attachment' => taFile($ticket, 'log.txt', 'the log').','.taFile($ticket, 'shot.png', 'the shot'),
    ]);
    $staff = taStaff();

    $page = $this->actingAs($staff, 'admin')->get(route('admin.tickets.show', $ticket))->assertOk();
    $page->assertSee(['invoice.pdf', 'log.txt', 'shot.png']);
    $page->assertSee([
        route('admin.tickets.attachment', [$ticket, 0]),
        route('admin.tickets.reply.attachment', [$ticket, $reply->id, 0]),
        route('admin.tickets.reply.attachment', [$ticket, $reply->id, 1]),
    ], false);

    $first = $this->actingAs($staff, 'admin')->get(route('admin.tickets.attachment', [$ticket, 0]))
        ->assertOk()->assertDownload('invoice.pdf');
    expect($first->streamedContent())->toBe('the invoice');

    $second = $this->actingAs($staff, 'admin')->get(route('admin.tickets.reply.attachment', [$ticket, $reply->id, 1]))
        ->assertOk()->assertDownload('shot.png');
    expect($second->streamedContent())->toBe('the shot');
});

test('a staff download needs the view permission and a file that belongs to the ticket', function () {
    $ticket = taTicket();
    $ticket->update(['attachment' => taFile($ticket, 'invoice.pdf', 'x')]);
    $other = taTicket();
    $foreign = TicketReply::create(['ticket_id' => $other->id, 'message' => 'm', 'attachment' => taFile($other, 'secret.txt', 'y')]);

    $this->get(route('admin.tickets.attachment', [$ticket, 0]))->assertRedirect();
    $this->actingAs(taStaff(['list_tickets']), 'admin')->get(route('admin.tickets.attachment', [$ticket, 0]))->assertForbidden();

    $staff = taStaff();
    // The admin area answers a record it cannot find with a redirect and a notice.
    $this->actingAs($staff, 'admin')->get(route('admin.tickets.reply.attachment', [$ticket, $foreign->id, 0]))
        ->assertRedirect()->assertSessionHas('error');
    $this->actingAs($staff, 'admin')->get(route('admin.tickets.attachment', [$ticket, 1]))->assertNotFound();
    $this->actingAs($staff, 'admin')->get(route('admin.tickets.attachment', [$other, 0]))->assertNotFound();
});

test('staff can attach a file to a reply, and the customer can download it', function () {
    $ticket = taTicket();
    $staff = taStaff();

    $page = $this->actingAs($staff, 'admin')->get(route('admin.tickets.show', $ticket))->assertOk()->getContent();
    expect($page)->toContain('enctype="multipart/form-data"')->toContain('name="attachment"');

    $this->actingAs($staff, 'admin')->post(route('admin.tickets.reply', $ticket), [
        'message' => 'see attached',
        'attachment' => UploadedFile::fake()->create('guide.pdf', 10, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    $reply = $ticket->replies()->sole();
    expect($reply->attachment)->toStartWith("ticket-attachments/{$ticket->id}/");
    Storage::disk('local')->assertExists($reply->attachment);

    $owner = User::factory()->create();
    $owner->clients()->attach($ticket->client_id);
    $this->actingAs($owner)
        ->get(route('client.tickets.reply.attachment', [$ticket, $reply->id]))
        ->assertOk();
});

test('staff can attach a file to a ticket they open for a client', function () {
    $client = Client::factory()->create();
    $department = TicketDepartment::factory()->create();
    $staff = taStaff();

    $page = $this->actingAs($staff, 'admin')->get(route('admin.tickets.create'))->assertOk()->getContent();
    expect($page)->toContain('enctype="multipart/form-data"')->toContain('name="attachment"');

    $this->actingAs($staff, 'admin')->post(route('admin.tickets.store'), [
        'client' => (string) $client->id,
        'department_id' => $department->id,
        'subject' => 'Your contract',
        'message' => 'Attached.',
        'priority' => 'Medium',
        'attachment' => UploadedFile::fake()->create('contract.pdf', 10, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    $ticket = Ticket::where('client_id', $client->id)->sole();
    expect($ticket->attachment)->toStartWith("ticket-attachments/{$ticket->id}/");
    Storage::disk('local')->assertExists($ticket->attachment);
});

test('a staff upload is held to the same file types as a customer upload', function () {
    $ticket = taTicket();

    $this->actingAs(taStaff(), 'admin')->post(route('admin.tickets.reply', $ticket), [
        'message' => 'run this',
        'attachment' => UploadedFile::fake()->create('tool.php', 1, 'application/x-php'),
    ])->assertSessionHasErrors('attachment');

    expect($ticket->replies()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});
