<?php

use App\Listeners\SetTicketMailMessageId;
use App\Mail\InvoicePaidMail;
use App\Mail\TicketOpenedMail;
use App\Mail\TicketReplyMail;
use App\Models\Client;
use App\Models\EmailTemplate;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Services\TicketMailImportService;
use App\Support\TicketMailReferences;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

/*
 * Mail clients that drop or rewrite the subject broke threading: the
 * "[Ticket #…]" token was the only matcher, so the answer opened a new
 * ticket. Ticket mail now carries a Message-ID that names the ticket, and the
 * importer falls back to it (In-Reply-To, References) when the subject has no
 * number. The same sender rules as for the subject apply.
 */

function threadTicket(array $attributes = []): Ticket
{
    $client = Client::factory()->create(['email' => 'owner@example.test']);
    $department = TicketDepartment::factory()->create([
        'email' => 'support@pnlcs-test.com',
        'import_active' => true,
        'import_allow_unknown' => true,
    ]);

    return Ticket::factory()->create(array_merge([
        'client_id' => $client->id,
        'department_id' => $department->id,
        'tid' => '551234',
        'email' => $client->email,
        'status' => 'Answered',
    ], $attributes));
}

/** Import a mail with these headers, from the ticket's owner unless said otherwise. */
function importThreadMail(Ticket $ticket, array $headers, string $from = 'Owner <owner@example.test>'): string
{
    $raw = implode("\r\n", array_merge(['From: '.$from, 'To: support@pnlcs-test.com'], $headers))."\r\n\r\nAny news?\r\n";

    return app(TicketMailImportService::class)->importRawMessage($ticket->department, $raw);
}

/** The Message-ID, brackets included, each of these mails is really sent with. */
function sentMessageIds(callable $send): array
{
    // Not Mail::fake(): the fake replaces the mailer, so the MessageSending
    // listeners never run. Read from the sent message: an id the framework
    // makes is not on the original one.
    $ids = new ArrayObject;
    Event::listen(MessageSent::class, fn ($event) => $ids->append('<'.$event->sent->getMessageId().'>'));
    $send();

    return $ids->getArrayCopy();
}

test('a reply whose subject lost the number threads by the mail it answers', function () {
    $ticket = threadTicket();
    [$id] = sentMessageIds(fn () => Mail::to('owner@example.test')->sendNow(new TicketReplyMail($ticket, 'Looking into it.', true)));

    expect(importThreadMail($ticket, ['Subject: Website is slow', 'In-Reply-To: '.$id]))->toBe('replied')
        // A long id is folded onto a line of its own.
        ->and(importThreadMail($ticket, ['Subject: Website is slow', "In-Reply-To:\r\n ".$id]))->toBe('replied')
        ->and(importThreadMail($ticket, ['Subject: ', "References: <old@elsewhere.test>\r\n ".$id."\r\n <later@elsewhere.test>"]))->toBe('replied')
        ->and($ticket->replies()->count())->toBe(3)
        ->and(Ticket::count())->toBe(1);
});

test('the number in the subject still decides', function () {
    $ticket = threadTicket();
    $other = threadTicket(['tid' => '662345', 'client_id' => $ticket->client_id]);
    $id = '<'.TicketMailReferences::messageIdFor($other, '@pnlcs-test.com').'>';

    expect(importThreadMail($ticket, ['Subject: Re: [Ticket #551234] Website is slow', 'In-Reply-To: '.$id]))->toBe('replied')
        ->and($ticket->replies()->count())->toBe(1)
        ->and($other->replies()->count())->toBe(0);
});

test('somebody else quoting the id does not get into the thread', function () {
    $ticket = threadTicket();
    $id = '<'.TicketMailReferences::messageIdFor($ticket, '@pnlcs-test.com').'>';

    expect(importThreadMail($ticket, ['Subject: Website is slow', 'In-Reply-To: '.$id], 'Stranger <stranger@example.test>'))->toBe('created')
        ->and($ticket->replies()->count())->toBe(0);
});

test('a new subject on an old mail opens a new ticket once the old one is closed', function () {
    $ticket = threadTicket(['status' => 'Closed']);
    $id = '<'.TicketMailReferences::messageIdFor($ticket, '@pnlcs-test.com').'>';

    expect(importThreadMail($ticket, ['Subject: Something else', 'In-Reply-To: '.$id]))->toBe('created')
        ->and($ticket->fresh()->status)->toBe('Closed')
        ->and($ticket->replies()->count())->toBe(0);
});

test('only an id made here counts', function () {
    $ticket = threadTicket();
    $id = TicketMailReferences::messageIdFor($ticket, '@pnlcs-test.com');

    expect(TicketMailReferences::ticketIdFrom('<'.$id.'>', null))->toBe('551234')
        // The number exchanged, the signature of another number, no signature.
        ->and(TicketMailReferences::ticketIdFrom('<'.str_replace('551234', '662345', $id).'>', null))->toBeNull()
        ->and(TicketMailReferences::ticketIdFrom('<ticket-551234.0123456789abcdef.0123456789abcdef@pnlcs-test.com>', null))->toBeNull()
        ->and(TicketMailReferences::ticketIdFrom('<ticket-551234@pnlcs-test.com>', '<ticket-551234-r1@pnlcs-test.com>'))->toBeNull()
        ->and(TicketMailReferences::ticketIdFrom(null, null))->toBeNull();

    // Another installation has the same form and the same six digits, but not
    // the same key.
    config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
    expect(TicketMailReferences::ticketIdFrom('<'.$id.'>', null))->toBeNull();
});

test('the last ticket of a thread is the one answered', function () {
    $old = '<'.TicketMailReferences::messageIdFor(threadTicket(), '@pnlcs-test.com').'>';
    $new = '<'.TicketMailReferences::messageIdFor(new Ticket(['tid' => '662345']), '@pnlcs-test.com').'>';

    expect(TicketMailReferences::ticketIdFrom(null, $old.' '.$new))->toBe('662345')
        ->and(TicketMailReferences::ticketIdFrom($old, $old.' '.$new))->toBe('551234');
});

test('every ticket mail gets an id of its own, on the domain it is sent from', function () {
    $ticket = threadTicket();
    config(['mail.from.address' => 'billing@shop.test']);
    Mail::purge();

    $ids = sentMessageIds(function () use ($ticket) {
        Mail::to('owner@example.test')->sendNow(new TicketOpenedMail($ticket));
        Mail::to('staff@example.test')->sendNow(new TicketOpenedMail($ticket, true));
        EmailTemplate::updateOrCreate(['name' => 'Support Ticket Reply', 'language' => 'en'], [
            'type' => 'support', 'subject' => '', 'message' => 'x', 'from_email' => 'desk@template.test', 'from_name' => 'Desk',
        ]);
        Mail::to('owner@example.test')->sendNow(new TicketReplyMail($ticket, 'Looking into it.', true));
    });

    expect($ids)->toHaveCount(3)->and(array_unique($ids))->toHaveCount(3)
        ->and($ids[0])->toMatch('/^<ticket-551234\.[0-9a-f]{16}\.[0-9a-f]{16}@shop\.test>$/')
        ->and($ids[1])->toEndWith('@shop.test>')
        ->and($ids[2])->toMatch('/^<ticket-551234\..*@template\.test>$/');
});

test('a ticket number the importer could not read back leaves the id alone', function () {
    $ticket = threadTicket(['tid' => 'OLD 77/12']);

    [$id] = sentMessageIds(fn () => Mail::to('owner@example.test')->sendNow(new TicketReplyMail($ticket, 'Looking into it.', true)));

    expect($id)->toMatch('/^<[0-9a-f]{32}@[^>]+>$/');
});

test('other mail and an id somebody has set stay as they are', function () {
    $ticket = threadTicket();
    $message = (new Email)->from('billing@shop.test');

    (new SetTicketMailMessageId)->handle(new MessageSending($message, ['__laravel_mailable' => InvoicePaidMail::class, 'ticket' => $ticket]));
    expect($message->getHeaders()->has('Message-ID'))->toBeFalse();

    $message->getHeaders()->addIdHeader('Message-ID', 'own@elsewhere');
    (new SetTicketMailMessageId)->handle(new MessageSending($message, ['__laravel_mailable' => TicketReplyMail::class, 'ticket' => $ticket]));
    expect($message->getHeaders()->get('Message-ID')->getBodyAsString())->toBe('<own@elsewhere>');
});
