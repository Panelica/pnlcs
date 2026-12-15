<?php

use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Services\TicketMailImportService;

/*
 * Replies are matched back to their ticket by the number in the subject. A
 * longer digit run after the word Ticket - a foreign helpdesk reference, an
 * order or invoice number - used to match on its first six digits, which
 * threaded the reply onto whichever ticket of that account owned those
 * digits. The importer now requires the six digits to be a whole number.
 */

function tokenGuardDept(): TicketDepartment
{
    return TicketDepartment::factory()->create([
        'email' => 'support@pnlcs-test.com',
        'import_active' => true,
        'import_allow_unknown' => true,
    ]);
}

function tokenGuardRaw(string $subject): string
{
    return "From: Owner <owner@example.test>\r\n"
        ."To: support@pnlcs-test.com\r\n"
        ."Subject: {$subject}\r\n"
        .'Message-ID: <'.uniqid().'@example.test>'."\r\n"
        ."\r\n"
        ."Any news?\r\n";
}

test('a longer number in the subject does not match a ticket id by its first six digits', function () {
    $client = Client::factory()->create(['email' => 'owner@example.test']);
    $ticket = Ticket::factory()->create([
        'client_id' => $client->id,
        'department_id' => tokenGuardDept()->id,
        'tid' => '551234',
        'email' => $client->email,
        'status' => 'Open',
    ]);
    $repliesBefore = $ticket->replies()->count();

    $result = app(TicketMailImportService::class)
        ->importRawMessage($ticket->department, tokenGuardRaw('Re: [Ticket #5512349] Website is slow'));

    // Not a reply to #551234: a fresh ticket for the same sender instead.
    expect($result)->toBe('created')
        ->and($ticket->replies()->count())->toBe($repliesBefore);
});

test('an exact six digit number still threads the reply', function () {
    $client = Client::factory()->create(['email' => 'owner@example.test']);
    $ticket = Ticket::factory()->create([
        'client_id' => $client->id,
        'department_id' => tokenGuardDept()->id,
        'tid' => '551234',
        'email' => $client->email,
        'status' => 'Open',
    ]);

    $result = app(TicketMailImportService::class)
        ->importRawMessage($ticket->department, tokenGuardRaw('Re: [Ticket #551234] Website is slow'));

    expect($result)->toBe('replied')
        ->and($ticket->replies()->count())->toBe(1);
});

test('a reply to a translated subject threads onto its ticket', function (string $subject) {
    $client = Client::factory()->create(['email' => 'owner@example.test']);
    $ticket = Ticket::factory()->create([
        'client_id' => $client->id,
        'department_id' => tokenGuardDept()->id,
        'tid' => '551234',
        'email' => $client->email,
        'status' => 'Open',
    ]);

    app(TicketMailImportService::class)->importRawMessage($ticket->department, tokenGuardRaw($subject));

    expect(Ticket::count())->toBe(1)
        ->and($ticket->replies()->count())->toBe(1);
})->with([
    'the shipped Polish reply subject' => ['Odp: [Zgłoszenie #551234] Nie działa poczta'],
    'a mail client reply prefix' => ['RE: [Zgłoszenie #551234] Nie działa poczta'],
    'a blank after the bracket' => ['[ Anfrage #551234 ] Mail'],
]);

test('a translated token is only taken in its full bracketed form', function (string $subject) {
    $client = Client::factory()->create(['email' => 'owner@example.test']);
    $ticket = Ticket::factory()->create([
        'client_id' => $client->id,
        'department_id' => tokenGuardDept()->id,
        'tid' => '551234',
        'email' => $client->email,
        'status' => 'Open',
    ]);

    app(TicketMailImportService::class)->importRawMessage($ticket->department, tokenGuardRaw($subject));

    expect($ticket->replies()->count())->toBe(0)
        ->and(Ticket::count())->toBe(2);
})->with([
    'no brackets' => ['Zgłoszenie #551234'],
    'seven digits' => ['[Zgłoszenie #5512345] x'],
    'no hash' => ['[Zgłoszenie 551234] x'],
    'two words' => ['[Order ref #551234] x'],
    'bare number' => ['[#551234] x'],
]);
