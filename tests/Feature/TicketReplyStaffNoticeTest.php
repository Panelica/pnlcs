<?php

use App\Events\TicketOpened;
use App\Events\TicketReplied;
use App\Mail\TicketReplyMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Contact;
use App\Models\EmailTemplate;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/*
 * Department staff can hear about new tickets in the departments they handle;
 * a customer's reply to one of those tickets told only the company address.
 * Staff can now ask for the replies too, with a switch of their own that is
 * off by default. A staff reply still goes only to the customer.
 */

function replyNoticeTicket(): Ticket
{
    $client = Client::factory()->create();
    $department = TicketDepartment::create(['name' => 'Reply Notice '.uniqid(), 'hidden' => false]);

    return Ticket::create([
        'client_id' => $client->id,
        'department_id' => $department->id,
        'title' => 'reply notice',
        'message' => 'the opening message',
        'tid' => (string) random_int(100000, 999999),
        'status' => 'open',
        'priority' => 'low',
        'name' => $client->first_name,
        'email' => 'customer@example.test',
    ]);
}

function replyNoticeStaff(TicketDepartment $department, string $email, array $attributes = []): Admin
{
    return Admin::factory()->create(array_merge([
        'email' => $email,
        'is_disabled' => false,
        'ticket_notifications' => false,
        'preferences' => ['ticket_reply_notifications' => true],
        'support_departments' => [$department->id],
    ], $attributes));
}

it('notifies department staff of a customer reply', function () {
    Mail::fake();
    Setting::set('Email', 'support@company.test');
    $ticket = replyNoticeTicket();
    replyNoticeStaff($ticket->department, 'staff@example.test');

    event(new TicketReplied($ticket, 'I still need help with this', false));

    Mail::assertQueued(TicketReplyMail::class, 2);
    Mail::assertQueued(TicketReplyMail::class, fn ($mail) => $mail->hasTo('staff@example.test'));
    Mail::assertQueued(TicketReplyMail::class, fn ($mail) => $mail->hasTo('support@company.test'));
});

it('does not notify a staff member twice when they are the global address', function () {
    Mail::fake();
    Setting::set('Email', 'support@company.test');
    $ticket = replyNoticeTicket();
    replyNoticeStaff($ticket->department, 'support@company.test');

    event(new TicketReplied($ticket, 'anyone there?', false));

    Mail::assertQueued(TicketReplyMail::class, 1);
    Mail::assertQueued(TicketReplyMail::class, fn ($mail) => $mail->hasTo('support@company.test'));
});

it('does not notify department staff of a staff reply', function () {
    Mail::fake();
    Setting::set('Email', 'support@company.test');
    $ticket = replyNoticeTicket();
    replyNoticeStaff($ticket->department, 'staff@example.test');

    event(new TicketReplied($ticket, 'We are on it', true));

    Mail::assertQueued(TicketReplyMail::class, 1);
    Mail::assertNotQueued(TicketReplyMail::class, fn ($mail) => $mail->hasTo('staff@example.test'));
    Mail::assertQueued(TicketReplyMail::class, fn ($mail) => $mail->hasTo('customer@example.test'));
});

it('tells only the staff who asked for replies', function (array $attributes) {
    Mail::fake();
    Setting::set('Email', 'support@company.test');
    $ticket = replyNoticeTicket();
    replyNoticeStaff($ticket->department, 'staff@example.test', $attributes);

    event(new TicketReplied($ticket, 'anyone there?', false));

    Mail::assertQueued(TicketReplyMail::class, 1);
    Mail::assertQueued(TicketReplyMail::class, fn ($mail) => $mail->hasTo('support@company.test'));
})->with([
    // Who gets new tickets today must not start to get every reply.
    'new tickets only, as before the update' => [['ticket_notifications' => true, 'preferences' => null]],
    'replies switched off' => [['preferences' => ['ticket_reply_notifications' => false]]],
    'another department' => [['support_departments' => [0]]],
    'a disabled account' => [['is_disabled' => true]],
]);

it('writes to the member of staff, not to the customer', function () {
    $ticket = replyNoticeTicket();

    $notice = new TicketReplyMail($ticket, 'I still need help', toStaff: true);
    $notice->assertSeeInHtml(route('admin.tickets.show', $ticket->id));
    $notice->assertSeeInHtml(__('email.ticket_reply.customer_replied'));
    $notice->assertDontSeeInHtml(route('client.tickets.show', $ticket->id));

    $customer = new TicketReplyMail($ticket, 'our answer', true);
    $customer->assertSeeInHtml(route('client.tickets.show', $ticket->id));
    $customer->assertDontSeeInHtml(route('admin.tickets.show', $ticket->id));
});

it('does not copy the staff notices to the contacts of the customer', function () {
    // Each notice was a mail to the contact as well, with the address of the
    // member of staff on it: the new-ticket ones did that before.
    Setting::set('Email', 'support@company.test');
    foreach (['Support Ticket Opened', 'Support Ticket Reply'] as $name) {
        EmailTemplate::updateOrCreate(['name' => $name, 'language' => 'en'], [
            'type' => 'support', 'subject' => '[Ticket #{ticket_id}] {ticket_subject}', 'message' => 'x', 'custom' => false,
        ]);
    }
    $ticket = replyNoticeTicket();
    Contact::factory()->create(['client_id' => $ticket->client_id, 'email' => 'colleague@example.test', 'support_emails' => true]);
    replyNoticeStaff($ticket->department, 'staff@example.test', ['ticket_notifications' => true]);

    $copies = new ArrayObject;
    Event::listen(MessageSent::class, fn ($event) => $copies->append(
        $event->message->getTo()[0]->getAddress().' > '.implode(',', array_map(fn ($cc) => $cc->getAddress(), $event->message->getCc()))
    ));
    event(new TicketOpened($ticket, false));
    event(new TicketReplied($ticket, 'any news?', false));

    expect($copies->getArrayCopy())->toBe([
        'customer@example.test > colleague@example.test',
        'support@company.test > colleague@example.test',
        'staff@example.test > ',
        'support@company.test > colleague@example.test',
        'staff@example.test > ',
    ]);
});

it('is switched on the staff form, off until somebody does, and keeps the other preferences', function () {
    $ticket = replyNoticeTicket();
    $this->actingAs(Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]), 'admin');
    $staff = replyNoticeStaff($ticket->department, 'staff@example.test', ['preferences' => ['ticket_reply_order' => 'newest']]);

    $page = $this->get(route('admin.config.admins'))->assertOk()->getContent();
    expect(substr_count($page, 'name="ticket_reply_notifications"'))->toBeGreaterThan(1)
        ->and($page)->not->toMatch('/name="ticket_reply_notifications" value="1" *checked/');

    $form = ['username' => $staff->username, 'email' => $staff->email, 'first_name' => 'A', 'last_name' => 'B', 'role_id' => $staff->role_id,
        'notification_settings' => '1', 'support_departments' => [$ticket->department_id]];
    $this->put(route('admin.config.admins.update', $staff), $form + ['ticket_reply_notifications' => '1'])->assertSessionHasNoErrors();
    expect($staff->fresh()->preferences)->toEqual(['ticket_reply_order' => 'newest', 'ticket_reply_notifications' => true]);
    expect($this->get(route('admin.config.admins'))->getContent())->toMatch('/name="ticket_reply_notifications" value="1" *checked/');

    $this->put(route('admin.config.admins.update', $staff), $form)->assertSessionHasNoErrors();
    expect($staff->fresh()->preferences['ticket_reply_notifications'])->toBeFalse();
});
