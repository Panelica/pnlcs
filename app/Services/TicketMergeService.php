<?php

namespace App\Services;

use App\Events\TicketClosed;
use App\Events\TicketOpened;
use App\Models\ActivityLog;
use App\Models\Ticket;
use App\Models\TicketMessageRevision;
use App\Models\TicketNote;
use App\Models\TicketReply;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Merge two tickets, or split replies off into a new one (#560).
 *
 * `tickets.merged_ticket_id` was there for it; only the API's mergeticket
 * wrote it, and that left the merged ticket's opening message behind on the
 * closed ticket.
 *
 * A merge keeps the surviving ticket's status, department and assignee. The
 * other ticket's opening message becomes a reply with its own date, its
 * replies and notes follow, the thread reads in time order (Ticket::replies),
 * and both tickets get a note saying what happened. Files stay where they are
 * stored: the rows that point at them move.
 */
class TicketMergeService
{
    /** Move $from into $into; $from is closed and points at $into. */
    public function merge(Ticket $from, Ticket $into, string $by): Ticket
    {
        if ($from->id === $into->id) {
            throw new \InvalidArgumentException('A ticket cannot be merged into itself.');
        }

        $wasClosed = strtolower((string) $from->status) === 'closed';

        DB::transaction(function () use ($from, $into, $by) {
            // The opening message, as the reply it is in the surviving thread.
            $opening = new TicketReply([
                'ticket_id' => $into->id,
                'client_id' => $from->client_id,
                'contact_id' => $from->contact_id,
                'admin' => (string) ($from->admin ?? ''),
                'message' => (string) $from->message,
                'attachment' => $from->attachment,
                'original_message' => $from->original_message,
            ]);
            $opening->created_at = $from->created_at;
            $opening->updated_at = $from->created_at;
            $opening->save();

            TicketReply::where('ticket_id', $from->id)->update(['ticket_id' => $into->id]);
            TicketNote::where('ticket_id', $from->id)->update(['ticket_id' => $into->id]);
            // A ticket merged into $from earlier now points at the survivor.
            Ticket::where('merged_ticket_id', $from->id)->update(['merged_ticket_id' => $into->id]);

            $from->update(['status' => 'Closed', 'merged_ticket_id' => $into->id]);

            TicketNote::create(['ticket_id' => $into->id, 'admin' => $by, 'message' => "Ticket #{$from->tid} ({$from->title}) was merged into this ticket."]);
            TicketNote::create(['ticket_id' => $from->id, 'admin' => $by, 'message' => "Merged into ticket #{$into->tid}."]);
        });

        // The merged ticket is closed like any other: TicketClosed fires.
        if (! $wasClosed) {
            event(new TicketClosed($from->fresh()));
        }

        ActivityLog::log("Ticket #{$from->tid} merged into #{$into->tid}", $by, $into->client_id);

        return $into->fresh();
    }

    /**
     * Move chosen replies into a new ticket of the same client.
     *
     * The earliest of them becomes the new ticket's opening message, with its
     * date and files; the rest follow as replies with theirs.
     *
     * @param  Collection<int, TicketReply>  $replies  replies of $from
     * @param  array{title: string, department_id: int, priority: string}  $data
     */
    public function split(Ticket $from, Collection $replies, array $data, string $by, bool $notify = false): Ticket
    {
        $replies = $replies->sortBy(fn (TicketReply $r) => [$r->created_at?->getTimestamp() ?? 0, $r->id])->values();
        $first = $replies->first();
        if (! $first) {
            throw new \InvalidArgumentException('Choose at least one reply.');
        }

        $new = DB::transaction(function () use ($from, $replies, $first, $data, $by) {
            $new = app(TicketService::class)->createTicket([
                'department_id' => $data['department_id'],
                'client_id' => $from->client_id,
                'contact_id' => $first->contact_id ?? $from->contact_id,
                'name' => $from->name,
                'email' => $from->email,
                'cc' => $from->cc,
                'title' => $data['title'],
                'message' => (string) $first->message,
                'attachment' => $first->attachment,
                'priority' => $data['priority'],
                'admin' => (string) ($first->admin ?? ''),
                'service' => $from->service,
                // The customer's move if the last message moved is theirs.
                'status' => $replies->last()->admin ? 'Answered' : 'Customer-Reply',
            ]);
            $new->created_at = $first->created_at;
            $new->last_reply = $replies->last()->created_at;
            // What the reply kept beside its text goes with it: the email as it
            // arrived, and who edited it from what.
            $new->original_message = $first->original_message;
            $new->editor = $first->editor;
            $new->edited_at = $first->edited_at;
            $new->save();
            TicketMessageRevision::where('ticket_reply_id', $first->id)->update(['ticket_id' => $new->id, 'ticket_reply_id' => null]);

            $first->delete();
            TicketReply::whereIn('id', $replies->slice(1)->pluck('id'))->update(['ticket_id' => $new->id]);

            TicketNote::create(['ticket_id' => $new->id, 'admin' => $by, 'message' => "Split from ticket #{$from->tid}."]);
            TicketNote::create(['ticket_id' => $from->id, 'admin' => $by, 'message' => "{$replies->count()} message(s) split into ticket #{$new->tid}."]);

            return $new;
        });

        if ($notify) {
            event(new TicketOpened($new, true));
        }

        ActivityLog::log("Ticket #{$from->tid}: {$replies->count()} message(s) split into #{$new->tid}", $by, $from->client_id);

        return $new;
    }
}
