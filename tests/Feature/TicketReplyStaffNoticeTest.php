<?php

use App\Events\TicketReplied;
use App\Mail\TicketReplyMail;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use Illuminate\Support\Facades\Mail;

/*
 * Department staff hear about new tickets in the departments they handle;
 * a customer's REPLY to one of those tickets told only the global address.
 * The reply notification now reaches the same staff, with the same
 * ticket_notifications opt-in and the same deduplication. A staff reply
 * still goes only to the customer.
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

function replyNoticeStaff(TicketDepartment $department, string $email): Admin
{
    return Admin::factory()->create([
        'email' => $email,
        'is_disabled' => false,
        'ticket_notifications' => true,
        'support_departments' => [$department->id],
    ]);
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
