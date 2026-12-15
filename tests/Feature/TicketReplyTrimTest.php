<?php

use App\Contracts\MailboxClientInterface;
use App\Mail\TicketOpenedMail;
use App\Mail\TicketReplyMail;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketReply;
use App\Services\Mail\RawMessageParser;
use App\Services\TicketMailImportService;
use App\Services\TicketReplyTrimmer;

/*
 * A customer answers a ticket from their mail program, which puts the whole
 * earlier conversation under the new text. Stored as it arrived, every message
 * in the thread repeated the ones before it (#627). The import keeps the new
 * text and puts the mail as it arrived beside it.
 */

function trimDept(array $attrs = []): TicketDepartment
{
    return TicketDepartment::factory()->create(array_merge(['email' => 'support@pnlcs-test.com', 'import_active' => true], $attrs));
}

function trimImport(TicketDepartment $dept, string $raw): string
{
    app()->instance(MailboxClientInterface::class, new class implements MailboxClientInterface
    {
        public function fetchMessages(TicketDepartment $department, int $limit = 25): array
        {
            return [];
        }

        public function markProcessed(TicketDepartment $department, string $uid): void {}

        public function disconnect(): void {}
    });

    return app(TicketMailImportService::class)->importRawMessage($dept, $raw);
}

function trimMail(string $from, string $subject, string $body, string $type = 'text/plain'): string
{
    return "From: Customer <{$from}>\r\nTo: support@pnlcs-test.com\r\nSubject: {$subject}\r\n"
        .'Message-ID: <'.uniqid()."@test>\r\nContent-Type: {$type}; charset=UTF-8\r\n\r\n".$body."\r\n";
}

function trimTicket(TicketDepartment $dept): array
{
    $client = Client::factory()->create(['email' => 'owner@example.com']);
    $ticket = Ticket::factory()->create([
        'client_id' => $client->id, 'department_id' => $dept->id, 'email' => 'owner@example.com', 'status' => 'answered',
    ]);

    return [$client, $ticket];
}

test('the marker line cuts the reply, whatever stands above the quote', function () {
    $marker = __('email.ticket_reply.reply_above');

    $kept = app(TicketReplyTrimmer::class)->trim(
        "It works now, thank you.\n\nAm 12.12.2026 um 10:04 schrieb Support <help@example.com>:\n> {$marker}\n>\n> Hello, we restarted the service.\n> Regards"
    );

    expect($kept)->toBe('It works now, thank you.');
});

test('the marker is found in another shipped language than the request runs in', function () {
    $turkish = trans('email.ticket_reply.reply_above', [], 'tr');
    expect($turkish)->not->toBe(__('email.ticket_reply.reply_above'));

    expect(app(TicketReplyTrimmer::class)->trim("Tamamdır.\n\n{$turkish}\n\nMerhaba, hizmeti yeniden başlattık."))->toBe('Tamamdır.');
});

test('without the marker the usual quote starts cut it', function (string $mail, string $kept) {
    expect(app(TicketReplyTrimmer::class)->trim($mail))->toBe($kept);
})->with([
    'a quoted block under an "On ... wrote:" line' => [
        "Still broken, see below.\n\nOn Sat, 12 Dec 2026 at 10:04, Support <help@example.com> wrote:\n> Please try again.\n> Regards",
        'Still broken, see below.',
    ],
    'an attribution wrapped over two lines' => [
        "Thanks.\n\nOn Sat, 12 Dec 2026 at 10:04, Support Team\n<help@example.com> wrote:\n> Please try again.",
        'Thanks.',
    ],
    'the Original Message separator' => [
        "Here is the log.\n\n-----Original Message-----\nFrom: Support\nSubject: Re: [Ticket #123456] Site down\n\nPlease send the log.",
        'Here is the log.',
    ],
    'the header block Outlook writes' => [
        "Done.\n\n________________________________\nFrom: Support <help@example.com>\nSent: Saturday, December 12, 2026 10:04\nTo: Customer\nSubject: Re: [Ticket #123456] Site down\n\nPlease restart it.",
        'Done.',
    ],
    'the same block in German' => [
        "Erledigt.\n\nVon: Support <help@example.com>\nGesendet: Samstag, 12. Dezember 2026 10:04\nAn: Kunde\nBetreff: AW: [Ticket #123456]\n\nBitte neu starten.",
        'Erledigt.',
    ],
]);

test('what is not a quote stays', function (string $mail) {
    expect(app(TicketReplyTrimmer::class)->trim($mail))->toBe($mail);
})->with([
    'a signature' => ["It works.\n\n-- \nJane Doe\nExample Ltd"],
    'a line that ends in a colon' => ["These are the domains:\n\nexample.com\nexample.org"],
    'a "From:" the customer wrote, with no "Sent:" after it' => ["From: my old host I moved two sites.\nCan you check them?"],
    'a quote in the middle of the text, answered underneath' => ["> Did you restart it?\n\nYes, twice."],
]);

test('a reply written only inside the quote is kept whole', function () {
    $mail = "On Sat, 12 Dec 2026 at 10:04, Support <help@example.com> wrote:\n> Did you restart it?\n> Yes, twice. (my answer)";

    expect(app(TicketReplyTrimmer::class)->trim($mail))->toBe($mail);
});

test('an HTML mail is cut at its quote container before the tags are removed', function (string $html) {
    $text = app(RawMessageParser::class)->htmlToText($html);

    expect($text)->toContain('Please try again')
        ->and(app(TicketReplyTrimmer::class)->trim($text, $html))->toBe('It works now.');
})->with([
    'Gmail' => ['<div dir="ltr">It works now.</div><br><div class="gmail_quote"><div dir="ltr" class="gmail_attr">On Sat, 12 Dec 2026 at 10:04, Support wrote:<br></div><blockquote class="gmail_quote">Please try again</blockquote></div>'],
    'a bare blockquote' => ['<p>It works now.</p><blockquote type="cite">Please try again</blockquote>'],
    'Outlook on the web' => ['<div>It works now.</div><div id="appendonsend"></div><hr><div id="divRplyFwdMsg"><b>From:</b> Support<br><b>Sent:</b> Saturday</div><div>Please try again</div>'],
]);

test('an emailed reply is stored without the quote, and the mail as it arrived is kept beside it', function () {
    $dept = trimDept();
    [, $ticket] = trimTicket($dept);
    $body = "Thanks, it works.\n\nOn Sat, 12 Dec 2026 at 10:04, Support <help@example.com> wrote:\n> ".__('email.ticket_reply.reply_above')."\n> We restarted it.";

    expect(trimImport($dept, trimMail('owner@example.com', "Re: [Ticket #{$ticket->tid}] Site down", $body)))->toBe('replied');

    $reply = TicketReply::where('ticket_id', $ticket->id)->sole();
    expect($reply->message)->toBe('Thanks, it works.')
        ->and($reply->original_message)->toContain('We restarted it.');
});

test('an HTML-only reply is cut the same way', function () {
    $dept = trimDept();
    [, $ticket] = trimTicket($dept);
    $html = '<div>Thanks, it works.</div><div class="gmail_quote">On Sat, Support wrote:<blockquote>We restarted it.</blockquote></div>';

    trimImport($dept, trimMail('owner@example.com', "Re: [Ticket #{$ticket->tid}] Site down", $html, 'text/html'));

    $reply = TicketReply::where('ticket_id', $ticket->id)->sole();
    expect($reply->message)->toBe('Thanks, it works.')
        ->and($reply->original_message)->toContain('We restarted it.');
});

test('a reply with nothing to cut keeps no second copy', function () {
    $dept = trimDept();
    [, $ticket] = trimTicket($dept);

    trimImport($dept, trimMail('owner@example.com', "Re: [Ticket #{$ticket->tid}] Site down", 'Thanks, it works.'));

    expect(TicketReply::where('ticket_id', $ticket->id)->sole()->original_message)->toBeNull();
});

test('a department that switched it off stores the mail as it arrived', function () {
    $dept = trimDept(['import_trim_quotes' => false]);
    [, $ticket] = trimTicket($dept);
    $body = "Thanks.\n\nOn Sat, 12 Dec 2026 at 10:04, Support <help@example.com> wrote:\n> We restarted it.";

    trimImport($dept, trimMail('owner@example.com', "Re: [Ticket #{$ticket->tid}] Site down", $body));

    $reply = TicketReply::where('ticket_id', $ticket->id)->sole();
    expect($reply->message)->toContain('We restarted it.')
        ->and($reply->original_message)->toBeNull();
});

test('a new ticket opened by email is not cut', function () {
    $dept = trimDept();
    Client::factory()->create(['email' => 'owner@example.com']);
    $body = "Forwarding what my developer said.\n\n-----Original Message-----\nFrom: Dev\n\nThe DNS is wrong.";

    expect(trimImport($dept, trimMail('owner@example.com', 'DNS problem', $body)))->toBe('created');
    expect(Ticket::where('title', 'DNS problem')->sole()->message)->toContain('The DNS is wrong.');
});

test('the ticket emails to the customer carry the marker when the department reads its mailbox', function () {
    $marker = __('email.ticket_reply.reply_above');
    [, $ticket] = trimTicket(trimDept());
    [, $quiet] = [null, Ticket::factory()->create(['department_id' => trimDept(['import_active' => false])->id])];

    expect((new TicketReplyMail($ticket, 'We restarted it.', true))->render())->toContain($marker)
        ->and((new TicketOpenedMail($ticket))->render())->toContain($marker)
        // To staff, or from a department nobody can answer by mail: no marker.
        ->and((new TicketReplyMail($ticket, 'Thanks.', false))->render())->not->toContain($marker)
        ->and((new TicketReplyMail($quiet, 'We restarted it.', true))->render())->not->toContain($marker);
});

test('staff can open the mail as it arrived, and the setting is saved with the department', function () {
    $dept = trimDept();
    [, $ticket] = trimTicket($dept);
    TicketReply::create(['ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'message' => 'Thanks.', 'original_message' => "Thanks.\n> the quoted part"]);
    $admin = Admin::factory()->create();

    $this->actingAs($admin, 'admin')->get(route('admin.tickets.show', $ticket))->assertOk()
        ->assertSee(__('admin.tickets.show_original_email'))
        ->assertSee('the quoted part');

    $this->actingAs($admin, 'admin')->put(route('admin.config.ticket-departments.update', $dept), ['name' => $dept->name, 'import_active' => 1]);
    expect($dept->fresh()->import_trim_quotes)->toBeFalse();
    $this->actingAs($admin, 'admin')->put(route('admin.config.ticket-departments.update', $dept), ['name' => $dept->name, 'import_active' => 1, 'import_trim_quotes' => 1]);
    expect($dept->fresh()->import_trim_quotes)->toBeTrue();
});
