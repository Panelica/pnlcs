<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Language;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use Illuminate\Support\Facades\Mail;

/*
 * Long threads read from the fresh end, but which end is "the fresh one" is a
 * per-staff habit. The My Account form stores it (a preferences JSON column on
 * admins - the next preference should not need another migration), the ticket
 * page uses it as the default, and an explicit ?order from the header toggle
 * always wins.
 */

function prefTicket(): Ticket
{
    $client = Client::factory()->create();
    $department = TicketDepartment::create(['name' => 'Pref '.uniqid(), 'hidden' => false]);
    $ticket = Ticket::create([
        'client_id' => $client->id,
        'department_id' => $department->id,
        'subject' => 'reply order preference',
        'title' => 'reply order preference',
        'message' => 'the opening message',
        'tid' => (string) random_int(100000, 999999),
        'status' => 'open',
        'priority' => 'low',
        'name' => $client->first_name,
        'email' => 'customer@example.test',
    ]);
    $ticket->replies()->create(['message' => 'reply one', 'admin' => 'staffer']);
    $ticket->replies()->create(['message' => 'reply two', 'admin' => 'staffer']);

    return $ticket->fresh(['replies']);
}

test('a staff member with newest-first as preference opens tickets newest-first', function () {
    $admin = Admin::factory()->create(['preferences' => ['ticket_reply_order' => 'newest']]);
    $ticket = prefTicket();

    $html = $this->actingAs($admin, 'admin')->get(route('admin.tickets.show', $ticket))->assertOk()
        // The link says and does the opposite of what is on the page: it has
        // to name the order, or the saved choice would answer for it again.
        ->assertSee(__('admin.tickets.order_oldest_first'))
        ->assertSee(e(route('admin.tickets.show', ['ticket' => $ticket, 'order' => 'oldest'])), false)
        ->getContent();

    expect(strpos($html, 'reply two'))->toBeLessThan(strpos($html, 'reply one'));
});

test('the url parameter still beats the preference', function () {
    $admin = Admin::factory()->create(['preferences' => ['ticket_reply_order' => 'newest']]);
    $ticket = prefTicket();

    $html = $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.show', ['ticket' => $ticket, 'order' => 'oldest']))
        ->assertOk()->getContent();

    expect(strpos($html, 'reply one'))->toBeLessThan(strpos($html, 'reply two'));
});

test('the preference saves from the my account form and applies at once', function () {
    Mail::fake();
    $admin = Admin::factory()->create();
    $language = Language::firstOrCreate(['code' => 'en'], ['name' => 'English', 'native_name' => 'English', 'is_active' => true, 'sort_order' => 1])->code;

    $this->actingAs($admin, 'admin')
        ->post(route('admin.my-account.update'), [
            'first_name' => $admin->first_name,
            'last_name' => $admin->last_name,
            'email' => $admin->email,
            'language' => $language,
            'ticket_reply_order' => 'newest',
        ])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($admin->fresh()->preferences['ticket_reply_order'])->toBe('newest');

    $ticket = prefTicket();
    $html = $this->actingAs($admin, 'admin')->get(route('admin.tickets.show', $ticket))->assertOk()->getContent();
    expect(strpos($html, 'reply two'))->toBeLessThan(strpos($html, 'reply one'));
});

test('a form without the field leaves the saved preferences alone', function () {
    Mail::fake();
    $admin = Admin::factory()->create(['preferences' => ['ticket_reply_order' => 'newest', 'another_choice' => 'kept']]);
    $language = Language::firstOrCreate(['code' => 'en'], ['name' => 'English', 'native_name' => 'English', 'is_active' => true, 'sort_order' => 1])->code;
    $form = ['first_name' => 'New', 'last_name' => $admin->last_name, 'email' => $admin->email, 'language' => $language];

    $this->actingAs($admin, 'admin')->post(route('admin.my-account.update'), $form)->assertSessionHasNoErrors();
    expect($admin->fresh()->first_name)->toBe('New')
        ->and($admin->fresh()->preferences)->toEqual(['ticket_reply_order' => 'newest', 'another_choice' => 'kept']);

    $this->actingAs($admin, 'admin')->post(route('admin.my-account.update'), $form + ['ticket_reply_order' => 'oldest'])->assertSessionHasNoErrors();
    expect($admin->fresh()->preferences)->toEqual(['ticket_reply_order' => 'oldest', 'another_choice' => 'kept']);
});
