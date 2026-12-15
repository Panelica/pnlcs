<?php

use App\Models\ApiCredential;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketReply;
use App\Services\TicketService;
use Database\Factories\ApiCredentialFactory;
use Illuminate\Support\Facades\Storage;

/**
 * A message that arrived by mail keeps several files in its one attachment
 * column, comma separated (HasAttachmentPaths). The API listing and the
 * ticket delete both read that column as a single path: the listing showed
 * one entry whose name was the last file's and whose path matched nothing,
 * and a deleted ticket left every such file on disk.
 */
function multiFileTicket(): Ticket
{
    Storage::fake('local');

    $ticket = Ticket::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'department_id' => TicketDepartment::factory()->create()->id,
        'attachment' => 'mail-attachments/a/one.txt,mail-attachments/a/two.txt',
    ]);

    TicketReply::create([
        'ticket_id' => $ticket->id,
        'client_id' => $ticket->client_id,
        'message' => 'two more',
        'attachment' => 'mail-attachments/b/three.txt,mail-attachments/b/four.txt',
    ]);

    foreach (['a/one', 'a/two', 'b/three', 'b/four'] as $name) {
        Storage::disk('local')->put("mail-attachments/{$name}.txt", $name);
    }

    return $ticket;
}

test('the API lists every file of a multi-file message', function () {
    $ticket = multiFileTicket();

    $headers = [
        'X-API-Key' => ApiCredential::factory()->create()->identifier,
        'X-API-Secret' => ApiCredentialFactory::PLAINTEXT_SECRET,
    ];

    $this->getJson('/api/v1/getticketattachment?ticketid='.$ticket->id, $headers)
        ->assertOk()
        ->assertJsonCount(4, 'attachments')
        ->assertJsonPath('attachments.0.filename', 'one.txt')
        ->assertJsonPath('attachments.1.filename', 'two.txt')
        ->assertJsonPath('attachments.1.replyid', null)
        ->assertJsonPath('attachments.3.filename', 'four.txt');

    $this->getJson('/api/v1/getticketattachment?ticketid='.$ticket->id.'&attachmentindex=3', $headers)
        ->assertOk()
        ->assertJsonPath('data', base64_encode('b/four'));
});

test('deleting a ticket removes every file of a multi-file message', function () {
    $ticket = multiFileTicket();

    app(TicketService::class)->deleteTicket($ticket, 'Test');

    foreach (['a/one', 'a/two', 'b/three', 'b/four'] as $name) {
        Storage::disk('local')->assertMissing("mail-attachments/{$name}.txt");
    }
});
