<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketMessageRevision;
use App\Models\TicketReply;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Staff correct or remove a single ticket message (#559).
 *
 * A support thread is a record somebody may rely on later, so neither is
 * silent: an edit keeps the text it replaced and marks the message edited,
 * and a removed reply leaves a line where it was. Whether the customer sees
 * those marks is the operator's choice (TicketShowEditMarks).
 *
 * Removing is how something that must not stay is taken out - a password or
 * a card number a customer pasted: the text, its earlier versions and its
 * files all go. An edit keeps the earlier text, by design.
 */
class TicketMessageEditor
{
    public const SHOW_MARKS_KEY = 'TicketShowEditMarks';

    public static function marksShownToClients(): bool
    {
        return Setting::get(self::SHOW_MARKS_KEY, '1') === '1';
    }

    /** Change the opening message, or a reply when one is given. */
    public function edit(Ticket $ticket, ?TicketReply $reply, string $message, string $by): void
    {
        $message = trim($message);
        $current = $reply ? (string) $reply->message : (string) $ticket->message;
        if ($message === $current) {
            return;
        }

        DB::transaction(function () use ($ticket, $reply, $message, $current, $by) {
            TicketMessageRevision::create([
                'ticket_id' => $ticket->id,
                'ticket_reply_id' => $reply?->id,
                'message' => $current,
                'editor' => $by,
            ]);

            // Correcting a message is not activity on the ticket: updated_at,
            // the age closed-ticket retention reads, stays as it was.
            $this->saveWithoutTouching($reply ?? $ticket, ['message' => $message, 'editor' => $by, 'edited_at' => now()]);
        });

        ActivityLog::log($reply
            ? "Ticket #{$ticket->tid}: reply #{$reply->id} edited"
            : "Ticket #{$ticket->tid}: opening message edited", $by, $ticket->client_id);
    }

    /** Take a reply out of the thread: its text, original email, earlier versions and files. */
    public function remove(Ticket $ticket, TicketReply $reply, string $by): void
    {
        if ($reply->removed_at !== null) {
            return;
        }

        $prefix = "ticket-attachments/{$ticket->id}/";
        $files = array_filter($reply->attachmentPaths(), fn ($path) => str_starts_with($path, $prefix) && ! str_contains($path, '..'));

        DB::transaction(function () use ($reply, $by) {
            $reply->revisions()->delete();
            $this->saveWithoutTouching($reply, ['message' => '', 'original_message' => null, 'attachment' => null, 'editor' => $by, 'removed_at' => now()]);
        });

        $disk = Storage::disk('local');
        foreach ($files as $path) {
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        }

        ActivityLog::log("Ticket #{$ticket->tid}: reply #{$reply->id} removed", $by, $ticket->client_id);
    }

    private function saveWithoutTouching(Ticket|TicketReply $model, array $attributes): void
    {
        $model->timestamps = false;
        try {
            $model->forceFill($attributes)->save();
        } finally {
            $model->timestamps = true;
        }
    }
}
