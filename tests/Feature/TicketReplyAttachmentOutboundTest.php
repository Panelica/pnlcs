<?php

use App\Mail\TicketReplyMail;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketReply;
use Illuminate\Http\Testing\File;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/*
 * A file staff add to a reply was stored and shown on the ticket, but the
 * email about the reply did not mention it. It can now go with the email, up
 * to a size the operator sets; for a larger one the email says where it is.
 * Nothing is sent until that size is set.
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

/** A staff reply with a file of this many KB, stored as the reply form stores it. */
function outboundReply(Ticket $ticket, int $kilobytes): TicketReply
{
    $path = "ticket-attachments/{$ticket->id}/".uniqid().'.pdf';
    Storage::disk('local')->put($path, str_repeat('x', $kilobytes * 1024));

    return $ticket->replies()->create(['message' => 'here is the file', 'admin' => 'staff', 'attachment' => $path]);
}

// A fake disk: these write under ticket-attachments/, and on a real one the
// clean-up would be deleting an installation's own files.
beforeEach(function () {
    Storage::fake('local');
    Setting::set(TicketReplyMail::ATTACHMENT_LIMIT, '1');
});

test('nothing is sent along until a size is set', function (?string $limit) {
    Setting::where('setting', TicketReplyMail::ATTACHMENT_LIMIT)->delete();
    if ($limit !== null) {
        Setting::set(TicketReplyMail::ATTACHMENT_LIMIT, $limit);
    }
    $ticket = outboundTicket();
    $mail = new TicketReplyMail($ticket, 'here is the file', true, outboundReply($ticket, 10)->id);

    expect($mail->attachments())->toBe([]);
    $mail->assertDontSeeInHtml(__('email.ticket_reply.file_too_large'));
})->with(['never set' => [null], 'switched off' => ['0'], 'emptied' => ['']]);

test('a file over the size is named in the email instead of sent', function () {
    $ticket = outboundTicket();

    $fits = new TicketReplyMail($ticket, 'here is the file', true, outboundReply($ticket, 1024)->id);
    expect($fits->attachments())->toHaveCount(1);
    $fits->assertDontSeeInHtml(__('email.ticket_reply.file_too_large'));

    $over = new TicketReplyMail($ticket, 'here is the file', true, outboundReply($ticket, 1025)->id);
    expect($over->attachments())->toBe([]);
    $over->assertSeeInHtml(__('email.ticket_reply.file_too_large'));
    $over->assertSeeInHtml(route('client.tickets.show', $ticket->id));
});

test('the email is really sent with the file in it', function () {
    $ticket = outboundTicket();
    $reply = outboundReply($ticket, 10);
    $sent = new ArrayObject;
    Event::listen(MessageSent::class, fn ($event) => $sent->append($event->message));

    Mail::to('customer@example.test')->sendNow(new TicketReplyMail($ticket, 'here is the file', true, $reply->id));

    [$file] = $sent[0]->getAttachments();
    expect($file->getFilename())->toBe(basename($reply->attachment))
        ->and(strlen($file->getBody()))->toBe(10 * 1024);
});

test('a file that is gone, and a mail queued before the update, do not stop the email', function () {
    $ticket = outboundTicket();
    $reply = outboundReply($ticket, 10);
    Storage::disk('local')->delete($reply->attachment);
    expect((new TicketReplyMail($ticket, 'x', true, $reply->id))->attachments())->toBe([]);

    // What the queue holds from before: the properties were not there yet.
    $old = (new ReflectionClass(TicketReplyMail::class))->newInstanceWithoutConstructor();
    [$old->ticket, $old->replyMessage, $old->isStaffReply] = [$ticket, 'queued earlier', true];
    expect($old->attachments())->toBe([]);
    $old->assertSeeInHtml('queued earlier');
});

test('the size is a setting, up to what staff can upload', function () {
    $this->actingAs(Admin::factory()->create(), 'admin');

    $this->get(route('admin.settings.general'))->assertOk()
        ->assertSee('name="'.TicketReplyMail::ATTACHMENT_LIMIT.'"', false)
        ->assertSee(__('admin.settings.ticket_reply_attachment_max_hint'));
    $this->post(route('admin.settings.general.update'), [TicketReplyMail::ATTACHMENT_LIMIT => '5'])->assertSessionHasNoErrors();
    expect(Setting::get(TicketReplyMail::ATTACHMENT_LIMIT))->toBe('5');
    $this->post(route('admin.settings.general.update'), [TicketReplyMail::ATTACHMENT_LIMIT => '11'])
        ->assertSessionHasErrors(TicketReplyMail::ATTACHMENT_LIMIT);
});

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

    expect((new TicketReplyMail($ticket->fresh(), 'automatic', true))->attachments())->toBe([])
        // Nor does the notice about a customer's reply: they have the file.
        ->and((new TicketReplyMail($ticket->fresh(), 'from the customer', false, $reply->id))->attachments())->toBe([]);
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
