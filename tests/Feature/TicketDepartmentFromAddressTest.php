<?php

use App\Events\TicketOpened;
use App\Events\TicketReplied;
use App\Mail\TicketOpenedMail;
use App\Mail\TicketReplyMail;
use App\Models\Admin;
use App\Models\Client;
use App\Models\EmailTemplate;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/*
 * Ticket mail always left with the global From, so an answer from Sales
 * reached the customer from the company address. A department can now send from
 * its own address. It has to be switched on: the address was only read from
 * until now, and its domain may not let this server send.
 */

function fromAddressTicket(?string $departmentEmail, bool $sendFromIt = true): Ticket
{
    $client = Client::factory()->create();
    $department = TicketDepartment::create([
        'name' => 'From '.uniqid(),
        'email' => $departmentEmail,
        'hidden' => false,
    ] + ($sendFromIt ? ['send_from_address' => true] : []));

    return Ticket::create([
        'client_id' => $client->id,
        'department_id' => $department->id,
        'title' => 'which address sent this',
        'message' => 'the opening message',
        'tid' => (string) random_int(100000, 999999),
        'status' => 'open',
        'priority' => 'low',
        'name' => $client->first_name,
        'email' => 'customer@example.test',
    ]);
}

/** @param object $mail */
function envelopeFromAddresses($mail): array
{
    $from = $mail->envelope()->from;

    return match (true) {
        $from === null => [],
        is_array($from) => $from,
        default => [$from],
    };
}

test('ticket mail is sent from the department address when that is switched on', function () {
    Mail::fake();
    $ticket = fromAddressTicket('sales@example.test');

    event(new TicketOpened($ticket, false));
    event(new TicketReplied($ticket, 'our answer', true));

    Mail::assertQueued(TicketOpenedMail::class, fn ($mail) => (envelopeFromAddresses($mail)[0] ?? null)?->address === 'sales@example.test');
    Mail::assertQueued(TicketReplyMail::class, fn ($mail) => (envelopeFromAddresses($mail)[0] ?? null)?->address === 'sales@example.test');
});

test('ticket mail keeps the global sender unless the department has both the address and the switch', function (?string $email, bool $switch) {
    Mail::fake();
    $ticket = fromAddressTicket($email, $switch);

    event(new TicketOpened($ticket, false));
    event(new TicketReplied($ticket, 'our answer', true));

    Mail::assertQueued(TicketOpenedMail::class, fn ($mail) => envelopeFromAddresses($mail) === []);
    Mail::assertQueued(TicketReplyMail::class, fn ($mail) => envelopeFromAddresses($mail) === []);
})->with([
    'an address, never switched on' => ['sales@example.test', false],
    'switched on without an address' => [null, true],
]);

test('the sender set on the email template wins over the department', function () {
    $ticket = fromAddressTicket('sales@example.test');
    EmailTemplate::updateOrCreate(['name' => 'Support Ticket Reply', 'language' => 'en'], [
        'type' => 'support', 'subject' => 'Re: [Ticket #{ticket_id}] {ticket_subject}', 'message' => 'x',
        'from_email' => 'desk@example.test', 'from_name' => 'Desk',
    ]);
    $from = new ArrayObject;
    Event::listen(MessageSent::class, fn ($event) => $from->append($event->message->getFrom()[0]->toString()));

    Mail::to('customer@example.test')->sendNow(new TicketOpenedMail($ticket));
    Mail::to('customer@example.test')->sendNow(new TicketReplyMail($ticket, 'our answer', true));

    expect($from[0])->toContain('<sales@example.test>')
        ->and($from[1])->toBe('"Desk" <desk@example.test>');
});

test('the department form shows the switch with its note, and saves it', function () {
    $department = fromAddressTicket('sales@example.test', false)->department;
    $this->actingAs(Admin::factory()->create(), 'admin');

    $this->get(route('admin.config.ticket-departments'))->assertOk()
        ->assertSee('name="send_from_address"', false)
        ->assertSee(__('admin.ticket_departments.send_from_hint'));

    $form = ['name' => $department->name, 'email' => $department->email];
    $this->put(route('admin.config.ticket-departments.update', $department), $form + ['send_from_address' => '1'])->assertSessionHasNoErrors();
    expect($department->fresh()->send_from_address)->toBeTrue();

    $this->put(route('admin.config.ticket-departments.update', $department), $form)->assertSessionHasNoErrors();
    expect($department->fresh()->send_from_address)->toBeFalse();
});
