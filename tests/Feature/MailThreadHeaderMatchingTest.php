<?php

use App\Listeners\SetTicketMailMessageId;
use App\Mail\InvoicePaidMail;
use App\Mail\TicketReplyMail;
use App\Models\Client;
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
 * ticket. Ticket mail now carries a Message-ID naming the ticket number
 * (<ticket-551234-r2@host>, plus a tag of the recipient on each copy), and the importer falls back to the
 * ticket id inside In-Reply-To/References when the subject has none. The same
 * sender rules as the subject match apply, so a wrong sender still gets a new
 * ticket instead of a merged thread.
 */

function threadDept(): TicketDepartment
{
    return TicketDepartment::factory()->create([
        'email' => 'support@pnlcs-test.com',
        'import_active' => true,
        'import_allow_unknown' => true,
    ]);
}

function threadTicket(): Ticket
{
    $client = Client::factory()->create(['email' => 'owner@example.test']);

    return Ticket::factory()->create([
        'client_id' => $client->id,
        'department_id' => threadDept()->id,
        'tid' => '551234',
        'email' => $client->email,
        'status' => 'Open',
    ]);
}

function threadRaw(array $headers): string
{
    $base = "From: Owner <owner@example.test>\r\nTo: support@pnlcs-test.com\r\n";

    return $base.implode('', array_map(fn ($h) => $h."\r\n", $headers))."\r\nAny news?\r\n";
}

test('the message id helper round-trips a ticket id', function () {
    $ticket = threadTicket();
    $host = parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost';
    $id = TicketMailReferences::messageIdFor($ticket, 2);

    expect($id)->toBe('<ticket-551234-r2@'.$host.'>')
        // Deterministic: the same mail always gets the same id.
        ->and(TicketMailReferences::messageIdFor($ticket, 2))->toBe($id)
        ->and(TicketMailReferences::ticketIdFrom(null, 'other@mail.test '.$id.' <x@y>'))->toBe('551234')
        // Six digits as a whole number, like the subject match.
        ->and(TicketMailReferences::ticketIdFrom('<ticket-5512349-r1@host>'))->toBeNull()
        ->and(TicketMailReferences::ticketIdFrom(null, null))->toBeNull();
});

test('each copy of one mail gets an id of its own', function () {
    $ticket = threadTicket();
    $first = TicketMailReferences::messageIdFor($ticket, 1, 'owner@example.test');
    $second = TicketMailReferences::messageIdFor($ticket, 1, 'staff@example.test');

    expect($first)->not->toBe($second)
        // Case and padding of the address do not change the tag.
        ->and(TicketMailReferences::messageIdFor($ticket, 1, ' Owner@Example.test '))->toBe($first)
        ->and(TicketMailReferences::ticketIdFrom($first))->toBe('551234');
});

test('only an id minted here for this host counts as our own', function () {
    $ticket = threadTicket();
    $host = parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost';

    expect(TicketMailReferences::isOwnMessageId(TicketMailReferences::messageIdFor($ticket, 0)))->toBeTrue()
        ->and(TicketMailReferences::isOwnMessageId(TicketMailReferences::messageIdFor($ticket, 3, 'owner@example.test')))->toBeTrue()
        ->and(TicketMailReferences::isOwnMessageId('ticket-551234-r0@elsewhere.test'))->toBeFalse()
        ->and(TicketMailReferences::isOwnMessageId('CAE1234@mail.'.$host))->toBeFalse()
        ->and(TicketMailReferences::isOwnMessageId(null))->toBeFalse()
        ->and(TicketMailReferences::isOwnMessageId(''))->toBeFalse();
});

test('a reply whose subject lost the token still threads via In-Reply-To', function () {
    $ticket = threadTicket();

    $result = app(TicketMailImportService::class)->importRawMessage(
        $ticket->department,
        threadRaw([
            'Subject: Re: Website is slow',
            'In-Reply-To: '.TicketMailReferences::messageIdFor($ticket, 0),
        ])
    );

    expect($result)->toBe('replied')
        ->and($ticket->replies()->count())->toBe(1);
});

test('a References header works too', function () {
    $ticket = threadTicket();

    $result = app(TicketMailImportService::class)->importRawMessage(
        $ticket->department,
        threadRaw([
            'Subject: (no subject)',
            'References: <old@elsewhere> '.TicketMailReferences::messageIdFor($ticket, 0),
        ])
    );

    expect($result)->toBe('replied');
});

test('a foreign sender does not get merged into the thread', function () {
    $ticket = threadTicket();
    $raw = "From: Stranger <stranger@example.test>\r\nTo: support@pnlcs-test.com\r\n"
        .'Subject: Re: Website is slow'."\r\n"
        .'In-Reply-To: '.TicketMailReferences::messageIdFor($ticket, 0)."\r\n"
        ."\r\nLet me in.\r\n";

    $result = app(TicketMailImportService::class)->importRawMessage($ticket->department, $raw);

    expect($result)->not->toBe('replied')
        ->and($ticket->replies()->count())->toBe(0);
});

test('a sent ticket reply carries a Message-ID the importer can read back', function () {
    $ticket = threadTicket();

    // An object, not an array: a returned array is a copy and the listener
    // would fill in something the test never sees.
    $ids = new ArrayObject;
    $marks = new ArrayObject;
    Event::listen(MessageSent::class, function ($event) use ($ids, $marks) {
        $ids->append($event->message->getHeaders()->get('Message-ID')?->getBodyAsString());
        $marks->append($event->message->getHeaders()->get(TicketMailReferences::OWN_MAIL_HEADER)?->getBodyAsString());
    });

    // Not Mail::fake(): the fake replaces the mailer, so the MessageSending
    // listener that writes the id never runs and the framework never builds
    // the event data the listener reads. sendNow because the mailable queues.
    Mail::to('owner@example.test')->sendNow(new TicketReplyMail($ticket, 'Looking into it.', true));

    expect($ids->count())->toBe(1)
        ->and(TicketMailReferences::ticketIdFrom($ids[0]))->toBe('551234')
        ->and(TicketMailReferences::isOwnMessageId($ids[0]))->toBeTrue()
        // The second signal that this mail is ours, for relays that rewrite
        // the Message-ID.
        ->and($marks[0])->toBe('1');
});

test('non-ticket mail keeps its own Message-ID', function () {
    $message = new Email;
    $message->getHeaders()->addIdHeader('Message-ID', 'own@elsewhere');

    (new SetTicketMailMessageId)->handle(new MessageSending($message, [
        '__laravel_mailable' => InvoicePaidMail::class,
    ]));

    expect($message->getHeaders()->get('Message-ID')->getBodyAsString())->toBe('<own@elsewhere>');
});
