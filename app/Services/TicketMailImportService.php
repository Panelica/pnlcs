<?php

namespace App\Services;

use App\Contracts\MailboxClientInterface;
use App\Events\TicketOpened;
use App\Events\TicketReplied;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketMailLog;
use App\Services\Mail\RawMessageParser;
use App\Support\TicketMailReferences;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Email → ticket pipeline (WHMCS mail import parity).
 *
 * Subject containing [Ticket #123456] appends a reply to that ticket, and so
 * does an answer to one of our ticket mails while the ticket is open;
 * anything else opens a new ticket. Auto-replies and mail loops are
 * dropped, unknown senders are rejected unless the department allows them.
 */
class TicketMailImportService
{
    // The trailing lookahead makes the six digits a whole number. Without it
    // any longer digit run after the word Ticket - a foreign helpdesk
    // reference, an order or invoice number - matched on its first six
    // digits, so a subject carrying one attached the reply to the ticket that
    // happened to own those digits. The whitespace runs are possessive
    // because nothing that follows them can match a space: without that, a
    // subject padded with a long run of spaces enumerates the partitions of
    // that run and exhausts pcre.backtrack_limit.
    //
    // The second alternative is for translated templates. The shipped Polish
    // subjects read "[Zgłoszenie #551234]", which the word Ticket never
    // matched, so every reply to them opened a new ticket. A translated token
    // is accepted only in its full bracketed form: one word, "#", six digits.
    private const TID_PATTERN = '/(?|\[?\s*+Ticket\s*+(?:ID\s*+)?[:#]?\s*+#?\s*+(\d{6})(?!\d)\s*\]?|\[\s*+[^\s\d\[\]#]{2,40}\s*+#(\d{6})\s*+\])/i';

    private const MAX_ATTACHMENTS = 5;

    private const MAX_ATTACHMENT_BYTES = 5 * 1024 * 1024;

    private const ALLOWED_ATTACHMENT_EXT = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'txt', 'log', 'zip'];

    public function __construct(
        private MailboxClientInterface $mailbox,
        private RawMessageParser $parser,
        private TicketService $tickets,
        private TicketReplyTrimmer $trimmer,
    ) {}

    /**
     * Import every active department's mailbox.
     *
     * @return array<string, int> counters
     */
    public function importAll(): array
    {
        $totals = ['created' => 0, 'replied' => 0, 'rejected' => 0, 'skipped' => 0, 'errors' => 0];

        $departments = TicketDepartment::where('import_active', true)->get();

        foreach ($departments as $department) {
            $counters = $this->importDepartment($department);
            foreach ($counters as $key => $count) {
                $totals[$key] += $count;
            }
        }

        return $totals;
    }

    /** @return array<string, int> */
    public function importDepartment(TicketDepartment $department): array
    {
        $counters = ['created' => 0, 'replied' => 0, 'rejected' => 0, 'skipped' => 0, 'errors' => 0];

        try {
            $messages = $this->mailbox->fetchMessages($department);

            foreach ($messages as $message) {
                try {
                    $outcome = $this->importRawMessage($department, $message['raw']);
                    $counters[$outcome]++;
                    $this->mailbox->markProcessed($department, $message['uid']);
                } catch (\Throwable $e) {
                    $counters['errors']++;
                    Log::error('Mail import: message failed', [
                        'department_id' => $department->id, 'uid' => $message['uid'], 'error' => $e->getMessage(),
                    ]);
                    // Message intentionally NOT marked processed — retried next run.
                }
            }

            $department->update(['last_import_at' => now()]);
        } finally {
            $this->mailbox->disconnect();
        }

        return $counters;
    }

    /**
     * Import one raw MIME message. Returns the outcome counter key:
     * created | replied | rejected | skipped.
     */
    public function importRawMessage(TicketDepartment $department, string $raw): string
    {
        $mail = $this->parser->parse($raw);

        // Loop / auto-reply protection
        if ($mail['auto_submitted']
            || $mail['from_email'] === ''
            || preg_match('/mailer-daemon|postmaster@|no-?reply@/i', $mail['from_email'])
            || strcasecmp($mail['from_email'], (string) $department->email) === 0) {
            $this->log($department, $mail, 'skipped_auto');

            return 'skipped';
        }

        $client = Client::whereRaw('LOWER(email) = ?', [$mail['from_email']])->first();
        $subject = $mail['subject'] !== '' ? $mail['subject'] : '(no subject)';
        $body = $mail['body_text'] !== '' ? $mail['body_text'] : '(empty message)';

        // Reply to an existing ticket?
        if (($ticket = $this->ticketAnswered($subject, $mail)) !== null) {
            if ($this->senderMayReply($ticket, $client, $mail['from_email'])) {
                $attachment = $this->storeAttachments($ticket, $mail['attachments']);

                // Only what the sender wrote: the mail program put the whole
                // earlier conversation under it (#627). The mail as it
                // arrived is kept beside the reply whenever something was cut.
                $arrived = $body;
                if ($department->import_trim_quotes ?? true) {
                    $body = $this->trimmer->trim($body, $mail['body_html'] ?? '');
                }

                $reply = $this->tickets->addReply($ticket, [
                    'client_id' => $ticket->client_id,
                    'message' => $body,
                ]);
                $extra = array_filter([
                    'attachment' => $attachment,
                    'original_message' => $body !== $arrived ? $arrived : null,
                ]);
                if ($extra !== []) {
                    $reply->update($extra);
                }

                event(new TicketReplied($ticket->fresh(), $body, false));
                $this->log($department, $mail, "reply_added:{$ticket->tid}");

                return 'replied';
            }
            // Not the sender's ticket → fall through and treat as a new ticket request.
        }

        if (! $client && ! $department->import_allow_unknown) {
            $this->log($department, $mail, 'rejected_unknown');

            return 'rejected';
        }

        // Mail is where the spam arrives. The screen that configures the
        // filters was only ever consulted on the logged-in ticket form.
        if (app(TicketSpamService::class)->isSpam($mail['from_email'], $subject, $body)) {
            $this->log($department, $mail, 'rejected_spam');

            return 'rejected';
        }

        $ticket = $this->tickets->createTicket([
            'department_id' => $department->id,
            'client_id' => $client?->id,
            'name' => $mail['from_name'] ?: ($client ? trim($client->first_name.' '.$client->last_name) : $mail['from_email']),
            'email' => $mail['from_email'],
            'title' => Str::limit($subject, 250, ''),
            'message' => $body,
            'priority' => 'medium',
        ]);

        $attachment = $this->storeAttachments($ticket, $mail['attachments']);
        if ($attachment) {
            $ticket->update(['attachment' => $attachment]);
        }

        event(new TicketOpened($ticket->fresh(), false));
        $this->log($department, $mail, "ticket_created:{$ticket->tid}");

        return 'created';
    }

    /**
     * The ticket this mail answers, or null for none.
     *
     * The subject decides. Where it carries no ticket number, the message the
     * mail answers does, but only for a ticket that is still open: people also
     * start a new request by answering an old mail and writing a new subject,
     * and that must open a ticket of its own, as it always has.
     */
    private function ticketAnswered(string $subject, array $mail): ?Ticket
    {
        if (($tid = self::tidInSubject($subject)) !== null) {
            return Ticket::where('tid', $tid)->first();
        }

        $tid = TicketMailReferences::ticketIdFrom($mail['in_reply_to'] ?? null, $mail['references'] ?? null);
        $ticket = $tid !== null ? Ticket::where('tid', $tid)->first() : null;

        return $ticket && strcasecmp((string) $ticket->status, 'Closed') !== 0 ? $ticket : null;
    }

    /**
     * The ticket id this subject threads a reply onto, or null for none.
     *
     * A failed match is not the same as no ticket id: preg_match returns
     * false when it gives up on a subject, and treating that as "no ticket
     * id" would open a new ticket without a trace of why. Log it instead.
     */
    private static function tidInSubject(string $subject): ?string
    {
        $hit = preg_match(self::TID_PATTERN, $subject, $m);

        if ($hit === false) {
            Log::warning('Mail import: subject match aborted', ['error' => preg_last_error_msg()]);

            return null;
        }

        return $hit === 1 ? $m[1] : null;
    }

    /**
     * Would a reply carrying this subject be matched back to its ticket?
     *
     * Shared with the email template form so the warning it shows and the
     * match the importer actually makes cannot drift apart.
     */
    public static function threadsInSubject(string $subject): bool
    {
        return self::tidInSubject($subject) !== null;
    }

    /**
     * A reply is accepted when the sender owns the ticket (same client) or
     * the sender address matches the ticket's email.
     */
    private function senderMayReply(Ticket $ticket, ?Client $client, string $fromEmail): bool
    {
        if ($client && $ticket->client_id && $ticket->client_id === $client->id) {
            return true;
        }

        if (strcasecmp((string) $ticket->email, $fromEmail) === 0) {
            return true;
        }

        // A colleague on the same account: support mail is copied to the
        // contacts who asked for it, and an answer from one of them belongs on
        // the thread rather than in a ticket of its own.
        return $ticket->client_id
            && Contact::where('client_id', $ticket->client_id)
                ->whereRaw('LOWER(email) = ?', [strtolower($fromEmail)])
                ->exists();
    }

    /**
     * Store safe attachments under ticket-attachments/{id}; returns the
     * comma-separated path list (matches TicketController convention).
     */
    private function storeAttachments(Ticket $ticket, array $attachments): ?string
    {
        $stored = [];

        foreach (array_slice($attachments, 0, self::MAX_ATTACHMENTS) as $attachment) {
            $ext = strtolower(pathinfo($attachment['filename'], PATHINFO_EXTENSION));
            if (! in_array($ext, self::ALLOWED_ATTACHMENT_EXT, true)) {
                continue;
            }
            if (strlen($attachment['content']) > self::MAX_ATTACHMENT_BYTES || $attachment['content'] === '') {
                continue;
            }

            $safeName = Str::random(20).'.'.$ext;
            $path = "ticket-attachments/{$ticket->id}/{$safeName}";
            Storage::disk('local')->put($path, $attachment['content']);
            $stored[] = $path;
        }

        return $stored ? implode(',', $stored) : null;
    }

    private function log(TicketDepartment $department, array $mail, string $status): void
    {
        try {
            TicketMailLog::create([
                'date' => now(),
                'to' => $department->email ?: $department->import_username,
                'name' => Str::limit((string) $mail['from_name'], 250, ''),
                'email' => Str::limit((string) $mail['from_email'], 250, ''),
                'subject' => Str::limit((string) $mail['subject'], 250, ''),
                'message' => Str::limit((string) $mail['body_text'], 5000),
                'status' => $status,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Mail import: log write failed: '.$e->getMessage());
        }
    }
}
