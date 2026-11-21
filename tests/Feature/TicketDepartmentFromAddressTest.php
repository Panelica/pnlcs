<?php

use App\Events\TicketOpened;
use App\Events\TicketReplied;
use App\Mail\TicketOpenedMail;
use App\Mail\TicketReplyMail;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use Illuminate\Support\Facades\Mail;

/*
 * Ticket mail always left with the global From, so a reply to the Sales
 * address landed in the customer's inbox from the company address instead.
 * The ticket mailables now set their From to the department's own address
 * when it has one; the global From still applies when it does not.
 */

function fromAddressTicket(?string $departmentEmail): Ticket
{
    $client = Client::factory()->create();
    $department = TicketDepartment::create([
        'name' => 'From '.uniqid(),
        'email' => $departmentEmail,
        'hidden' => false,
    ]);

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

test('ticket mail is sent from the department address when it has one', function () {
    Mail::fake();
    $ticket = fromAddressTicket('sales@example.test');

    event(new TicketOpened($ticket, false));
    event(new TicketReplied($ticket, 'our answer', true));

    Mail::assertQueued(TicketOpenedMail::class, fn ($mail) => (envelopeFromAddresses($mail)[0] ?? null)?->address === 'sales@example.test');
    Mail::assertQueued(TicketReplyMail::class, fn ($mail) => (envelopeFromAddresses($mail)[0] ?? null)?->address === 'sales@example.test');
});

test('ticket mail keeps the global sender when the department has none', function () {
    Mail::fake();
    $ticket = fromAddressTicket(null);

    event(new TicketOpened($ticket, false));
    event(new TicketReplied($ticket, 'our answer', true));

    Mail::assertQueued(TicketOpenedMail::class, fn ($mail) => envelopeFromAddresses($mail) === []);
    Mail::assertQueued(TicketReplyMail::class, fn ($mail) => envelopeFromAddresses($mail) === []);
});
