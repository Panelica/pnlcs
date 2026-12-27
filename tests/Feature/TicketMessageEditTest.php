<?php

use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketReply;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * A single ticket message could not be corrected or removed by anybody: a
 * reply sent to the wrong ticket, a typo, a password a customer pasted stayed
 * in the thread for good. Staff with edit_ticket_messages can now edit one
 * (the earlier text is kept) or remove a reply (a line stays where it was),
 * and the operator decides whether customers see those marks.
 */

beforeEach(fn () => Storage::fake('local'));

function tmeAdmin(array $permissions = ['view_tickets', 'edit_ticket_messages']): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => $permissions])->id]);
}

/** @return array{0: User, 1: Ticket, 2: TicketReply} */
function tmeTicket(): array
{
    $user = User::factory()->create();
    $client = Client::factory()->create();
    $user->clients()->attach($client->id);

    $ticket = Ticket::factory()->create([
        'client_id' => $client->id,
        'message' => 'My server is down.',
        'department_id' => TicketDepartment::create(['name' => 'Support', 'hidden' => false, 'sort_order' => 1])->id,
    ]);
    $path = "ticket-attachments/{$ticket->id}/screenshot.png";
    Storage::disk('local')->put($path, 'png');
    $reply = TicketReply::factory()->create(['ticket_id' => $ticket->id, 'admin' => null, 'message' => 'My password is hunter2', 'attachment' => $path]);

    return [$user, $ticket, $reply];
}

test('an edit replaces the text, keeps the earlier one and marks the reply edited', function () {
    [, $ticket, $reply] = tmeTicket();
    $admin = tmeAdmin();

    $this->actingAs($admin, 'admin')->put(route('admin.tickets.replies.update', [$ticket, $reply]), ['message' => 'My password is (removed)'])
        ->assertSessionHas('success');

    $reply->refresh();
    expect($reply->message)->toBe('My password is (removed)')
        ->and($reply->editor)->toBe($admin->username)
        ->and($reply->edited_at)->not->toBeNull()
        ->and($reply->revisions()->pluck('message')->all())->toBe(['My password is hunter2'])
        ->and(ActivityLog::where('description', "Ticket #{$ticket->tid}: reply #{$reply->id} edited")->exists())->toBeTrue();

    $this->actingAs($admin, 'admin')->get(route('admin.tickets.show', $ticket))->assertOk()
        ->assertSee(__('admin.tickets.message_earlier_versions', ['count' => 1]))
        ->assertSee('My password is hunter2');
});

test('the opening message can be edited too, and the ticket\'s age does not move', function () {
    [, $ticket] = tmeTicket();
    DB::table('tickets')->where('id', $ticket->id)->update(['updated_at' => now()->subDays(40)]);
    $before = $ticket->fresh()->updated_at->toDateTimeString();

    $this->actingAs(tmeAdmin(), 'admin')->put(route('admin.tickets.message.update', $ticket), ['message' => 'My VPS is down.'])
        ->assertSessionHas('success');

    $ticket->refresh();
    expect($ticket->message)->toBe('My VPS is down.')
        ->and($ticket->edited_at)->not->toBeNull()
        ->and($ticket->updated_at->toDateTimeString())->toBe($before)
        ->and($ticket->revisions()->pluck('message')->all())->toBe(['My server is down.']);
});

test('removing a reply takes its text, earlier versions and files, and leaves a line', function () {
    [, $ticket, $reply] = tmeTicket();
    $admin = tmeAdmin();
    $this->actingAs($admin, 'admin')->put(route('admin.tickets.replies.update', [$ticket, $reply]), ['message' => 'typo fixed']);

    $this->actingAs($admin, 'admin')->delete(route('admin.tickets.replies.destroy', [$ticket, $reply]))
        ->assertSessionHas('success');

    $reply->refresh();
    expect($reply->removed_at)->not->toBeNull()
        ->and($reply->message)->toBe('')
        ->and($reply->attachment)->toBeNull()
        ->and($reply->revisions()->count())->toBe(0)
        ->and(Storage::disk('local')->exists("ticket-attachments/{$ticket->id}/screenshot.png"))->toBeFalse()
        ->and(ActivityLog::where('description', "Ticket #{$ticket->tid}: reply #{$reply->id} removed")->exists())->toBeTrue();

    $this->actingAs($admin, 'admin')->get(route('admin.tickets.show', $ticket))->assertOk()
        ->assertSee('ticket-message-removed', false)
        ->assertDontSee('hunter2');
});

test('removing an emailed reply takes the original email with it', function () {
    [, $ticket, $reply] = tmeTicket();
    $reply->update(['original_message' => "Thanks.\n> the quoted part"]);

    $this->actingAs(tmeAdmin(), 'admin')->delete(route('admin.tickets.replies.destroy', [$ticket, $reply]))
        ->assertSessionHas('success');

    expect($reply->fresh()->removed_at)->not->toBeNull()
        ->and($reply->fresh()->original_message)->toBeNull();
});

test('the update clears the original email of replies removed before, and only of those', function () {
    [, $ticket, $removed] = tmeTicket();
    $removed->update(['message' => '', 'removed_at' => now()->subDay(), 'original_message' => 'the email']);
    $kept = TicketReply::factory()->create(['ticket_id' => $ticket->id, 'message' => 'Thanks.', 'original_message' => 'the email']);

    (require database_path('migrations/2026_12_27_110000_clear_original_message_of_removed_replies.php'))->up();

    expect($removed->fresh()->original_message)->toBeNull()
        ->and($kept->fresh()->original_message)->toBe('the email');
});

test('the customer sees the marks by default', function () {
    [$user, $ticket, $reply] = tmeTicket();
    $other = TicketReply::factory()->create(['ticket_id' => $ticket->id, 'admin' => null, 'message' => 'Second message']);
    $admin = tmeAdmin();
    $this->actingAs($admin, 'admin')->put(route('admin.tickets.replies.update', [$ticket, $other]), ['message' => 'Second message, corrected']);
    $this->actingAs($admin, 'admin')->delete(route('admin.tickets.replies.destroy', [$ticket, $reply]));

    $this->actingAs($user)->get(route('client.tickets.show', $ticket))->assertOk()
        ->assertSee(__('client.tickets.message_removed'))
        ->assertSee('pn-msg-edited', false)
        ->assertSee('Second message, corrected')
        ->assertDontSee('hunter2');
});

test('with the marks hidden the customer sees neither', function () {
    [$user, $ticket, $reply] = tmeTicket();
    $other = TicketReply::factory()->create(['ticket_id' => $ticket->id, 'admin' => null, 'message' => 'Second message']);
    $admin = tmeAdmin();
    $this->actingAs($admin, 'admin')->put(route('admin.tickets.replies.update', [$ticket, $other]), ['message' => 'Second message, corrected']);
    $this->actingAs($admin, 'admin')->delete(route('admin.tickets.replies.destroy', [$ticket, $reply]));

    $this->actingAs(tmeAdmin(['manage_ticket_config']), 'admin')->post(route('admin.config.ticket-statuses.edit-marks'), ['show' => '0'])
        ->assertSessionHas('success');
    expect(Setting::get('TicketShowEditMarks'))->toBe('0');

    $this->actingAs($user)->get(route('client.tickets.show', $ticket))->assertOk()
        ->assertDontSee(__('client.tickets.message_removed'))
        ->assertDontSee('pn-msg-edited', false)
        ->assertSee('Second message, corrected');
});

test('staff without the permission, and a reply of another ticket, are refused', function () {
    [, $ticket, $reply] = tmeTicket();
    [, $other] = tmeTicket();

    $this->actingAs(tmeAdmin(['view_tickets', 'reply_tickets', 'manage_tickets']), 'admin')
        ->put(route('admin.tickets.replies.update', [$ticket, $reply]), ['message' => 'x'])->assertForbidden();
    $this->actingAs(tmeAdmin(['view_tickets', 'reply_tickets', 'manage_tickets']), 'admin')
        ->delete(route('admin.tickets.replies.destroy', [$ticket, $reply]))->assertForbidden();
    $this->actingAs(tmeAdmin(), 'admin')
        ->put(route('admin.tickets.replies.update', [$other, $reply]), ['message' => 'x'])->assertNotFound();

    expect($reply->fresh()->message)->toBe('My password is hunter2');
});

test('the ticket page offers Edit only to staff with the permission', function () {
    [, $ticket] = tmeTicket();

    $this->actingAs(tmeAdmin(), 'admin')->get(route('admin.tickets.show', $ticket))->assertOk()
        ->assertSee(route('admin.tickets.message.update', $ticket), false);
    $this->actingAs(tmeAdmin(['view_tickets', 'reply_tickets']), 'admin')->get(route('admin.tickets.show', $ticket))->assertOk()
        ->assertDontSee(route('admin.tickets.message.update', $ticket), false);
});
