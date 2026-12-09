<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketReply;
use App\Services\ClosedTicketPruner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Log retention pruned every log table and left tickets alone: every closed
 * conversation, with the personal data and the files in it, stayed for ever.
 * Closed tickets have their own row now: off, only the attachments, or the
 * whole ticket, after N days, with what a run would remove shown first.
 */

beforeEach(fn () => Storage::fake('local'));

function ctrAdmin(array $permissions = ['manage_settings']): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => $permissions])->id]);
}

/** A ticket in a status, last changed some days ago, with one file on it and one on a reply. */
function ctrTicket(string $status, int $daysAgo): Ticket
{
    $ticket = Ticket::factory()->create(['status' => $status]);
    $own = "ticket-attachments/{$ticket->id}/own.txt";
    $reply = "ticket-attachments/{$ticket->id}/reply.txt";
    Storage::disk('local')->put($own, 'a');
    Storage::disk('local')->put($reply, 'b');
    TicketReply::factory()->create(['ticket_id' => $ticket->id, 'attachment' => $reply]);
    DB::table('tickets')->where('id', $ticket->id)->update(['attachment' => $own, 'updated_at' => now()->subDays($daysAgo)]);

    return $ticket->fresh();
}

function ctrSet(string $mode, int $days): void
{
    Setting::set(ClosedTicketPruner::MODE_KEY, $mode, 'general');
    Setting::set(ClosedTicketPruner::DAYS_KEY, (string) $days, 'general');
}

test('closed tickets are kept unless the operator turns it on', function () {
    $ticket = ctrTicket('Closed', 4000);

    $this->artisan('pnlcs:prune-logs')->assertSuccessful();

    expect(Ticket::find($ticket->id))->not->toBeNull()
        ->and(Storage::disk('local')->exists("ticket-attachments/{$ticket->id}/own.txt"))->toBeTrue();
});

test('only the attachments go, and the conversation and its age stay', function () {
    ctrSet('attachments', 30);
    $old = ctrTicket('Closed', 60);
    $recent = ctrTicket('Closed', 10);
    $open = ctrTicket('Open', 60);
    $before = $old->updated_at->toDateTimeString();

    $this->artisan('pnlcs:prune-logs')->assertSuccessful();

    $disk = Storage::disk('local');
    expect($disk->exists("ticket-attachments/{$old->id}/own.txt"))->toBeFalse()
        ->and($disk->exists("ticket-attachments/{$old->id}/reply.txt"))->toBeFalse()
        ->and($old->fresh()->attachment)->toBeNull()
        ->and($old->replies()->first()->attachment)->toBeNull()
        ->and($old->replies()->count())->toBe(1)
        ->and($old->fresh()->updated_at->toDateTimeString())->toBe($before)
        ->and($disk->exists("ticket-attachments/{$recent->id}/own.txt"))->toBeTrue()
        ->and($disk->exists("ticket-attachments/{$open->id}/own.txt"))->toBeTrue();
});

test('the whole ticket goes with its replies and files', function () {
    ctrSet('tickets', 30);
    $old = ctrTicket('Closed', 60);
    $open = ctrTicket('Open', 60);

    $this->artisan('pnlcs:prune-logs')->assertSuccessful();

    expect(Ticket::find($old->id))->toBeNull()
        ->and(TicketReply::where('ticket_id', $old->id)->count())->toBe(0)
        ->and(Storage::disk('local')->exists("ticket-attachments/{$old->id}/own.txt"))->toBeFalse()
        ->and(Ticket::find($open->id))->not->toBeNull();
});

test('a dry run says what would go and removes nothing', function () {
    ctrSet('tickets', 30);
    $old = ctrTicket('Closed', 60);

    $this->artisan('pnlcs:prune-logs', ['--dry-run' => true])
        ->expectsOutputToContain('tickets: would remove 1 closed ticket(s), 2 file(s), older than 30d.')
        ->assertSuccessful();

    expect(Ticket::find($old->id))->not->toBeNull();
});

test('a file outside the ticket\'s own folder is not deleted', function () {
    ctrSet('attachments', 30);
    $old = ctrTicket('Closed', 60);
    Storage::disk('local')->put('invoices/keep.pdf', 'x');
    DB::table('tickets')->where('id', $old->id)->update(['attachment' => 'invoices/keep.pdf']);

    app(ClosedTicketPruner::class)->prune();

    expect(Storage::disk('local')->exists('invoices/keep.pdf'))->toBeTrue();
});

test('the page shows what a run would remove before anything is removed', function () {
    ctrSet('tickets', 30);
    ctrTicket('Closed', 60);
    ctrTicket('Closed', 5);

    $this->actingAs(ctrAdmin(), 'admin')->get(route('admin.settings.log-retention'))->assertOk()
        ->assertSee(__('admin.log_retention.tickets_title'))
        ->assertSee(trans_choice('admin.log_retention.tickets_preview_delete', 1, ['count' => 1, 'files' => 2]));

    expect(Ticket::count())->toBe(2);
});

test('the setting is saved, and prune now applies it', function () {
    $old = ctrTicket('Closed', 60);
    $admin = ctrAdmin();

    $this->actingAs($admin, 'admin')->put(route('admin.settings.log-retention.tickets'), ['mode' => 'tickets', 'days' => 30])
        ->assertSessionHas('success');
    expect((string) Setting::get(ClosedTicketPruner::MODE_KEY))->toBe('tickets');

    $this->actingAs($admin, 'admin')->post(route('admin.settings.log-retention.tickets.prune'))
        ->assertSessionHas('success', trans_choice('admin.log_retention.tickets_deleted', 1, ['count' => 1]));
    expect(Ticket::find($old->id))->toBeNull();
});

test('an unknown mode, prune now while off, and staff without the permission are refused', function () {
    $this->actingAs(ctrAdmin(), 'admin')->put(route('admin.settings.log-retention.tickets'), ['mode' => 'everything', 'days' => 30])
        ->assertSessionHasErrors('mode');
    $this->actingAs(ctrAdmin(), 'admin')->post(route('admin.settings.log-retention.tickets.prune'))->assertNotFound();
    $this->actingAs(ctrAdmin(['view_activity_log']), 'admin')->put(route('admin.settings.log-retention.tickets'), ['mode' => 'tickets', 'days' => 30])
        ->assertForbidden();
});
