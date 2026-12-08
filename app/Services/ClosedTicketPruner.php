<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Setting;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Old closed tickets, by the retention set under Logs > Log retention.
 *
 * Log retention pruned every log table and left tickets alone, so every closed
 * conversation, with the personal data and the files in it, was kept for ever.
 *
 * Three modes: off (the default), remove only the attachments, which are what
 * fills the disk while the thread stays a record of what was said, or delete
 * the whole ticket. A ticket's age is its last change (updated_at): closing
 * it is a change, and a customer's reply reopens it.
 */
class ClosedTicketPruner
{
    public const MODE_KEY = 'retention_closed_tickets_mode';

    public const DAYS_KEY = 'retention_closed_tickets_days';

    public const MODES = ['off', 'attachments', 'tickets'];

    public const DEFAULT_DAYS = 365;

    public function __construct(private readonly TicketService $tickets) {}

    public function mode(): string
    {
        $mode = (string) Setting::get(self::MODE_KEY, 'off');

        return in_array($mode, self::MODES, true) ? $mode : 'off';
    }

    public function days(): int
    {
        return max(0, (int) Setting::get(self::DAYS_KEY, (string) self::DEFAULT_DAYS));
    }

    /** False while it is off or kept for ever (0 days). */
    public function enabled(): bool
    {
        return $this->mode() !== 'off' && $this->days() > 0;
    }

    /**
     * What a run would remove now, without removing it.
     *
     * @return array{mode: string, days: int, tickets: int, files: int}
     */
    public function preview(): array
    {
        if (! $this->enabled()) {
            return ['mode' => $this->mode(), 'days' => $this->days(), 'tickets' => 0, 'files' => 0];
        }

        $tickets = 0;
        $files = 0;
        $this->candidates()->chunkById(200, function ($chunk) use (&$tickets, &$files) {
            foreach ($chunk as $ticket) {
                $tickets++;
                $files += count($this->files($ticket));
            }
        });

        return ['mode' => $this->mode(), 'days' => $this->days(), 'tickets' => $tickets, 'files' => $files];
    }

    /**
     * Apply the retention now.
     *
     * @return array{mode: string, days: int, tickets: int, files: int}
     */
    public function prune(string $by = 'System'): array
    {
        $result = ['mode' => $this->mode(), 'days' => $this->days(), 'tickets' => 0, 'files' => 0];
        if (! $this->enabled()) {
            return $result;
        }

        // Collected first: deleting while chunking by id skips rows.
        $ids = $this->candidates()->pluck('id');

        foreach ($ids->chunk(200) as $chunk) {
            foreach (Ticket::whereIn('id', $chunk)->get() as $ticket) {
                $result['files'] += count($this->files($ticket));
                $result['tickets']++;

                if ($result['mode'] === 'tickets') {
                    $this->tickets->deleteTicket($ticket, $by);
                } else {
                    $this->removeAttachments($ticket);
                }
            }
        }

        if ($result['tickets'] > 0) {
            ActivityLog::log($result['mode'] === 'tickets'
                ? "Retention: deleted {$result['tickets']} closed ticket(s) older than {$result['days']} days"
                : "Retention: removed {$result['files']} attachment(s) from {$result['tickets']} closed ticket(s) older than {$result['days']} days", $by);
        }

        return $result;
    }

    /** Closed tickets past the retention; with attachments only, the ones that still have a file. */
    private function candidates(): Builder
    {
        $query = Ticket::query()
            ->whereRaw('LOWER(status) = ?', ['closed'])
            ->where('updated_at', '<', now()->subDays($this->days()));

        if ($this->mode() === 'attachments') {
            $query->where(function (Builder $q) {
                $q->where(fn ($q) => $q->whereNotNull('attachment')->where('attachment', '<>', ''))
                    ->orWhereHas('replies', fn ($r) => $r->whereNotNull('attachment')->where('attachment', '<>', ''));
            });
        }

        return $query;
    }

    /**
     * The files of a ticket, its own and its replies'.
     *
     * Only paths under the ticket's own folder: a column holding anything else
     * is not this ticket's file to delete (the rule #581's download route keeps).
     *
     * @return list<string>
     */
    private function files(Ticket $ticket): array
    {
        $prefix = "ticket-attachments/{$ticket->id}/";

        return collect($ticket->attachmentPaths())
            ->merge($ticket->replies()->get(['id', 'attachment'])->flatMap->attachmentPaths())
            ->map(fn ($path) => trim((string) $path))
            ->filter(fn ($path) => str_starts_with($path, $prefix) && ! str_contains($path, '..'))
            ->unique()
            ->values()
            ->all();
    }

    private function removeAttachments(Ticket $ticket): void
    {
        $disk = Storage::disk('local');
        foreach ($this->files($ticket) as $path) {
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        }
        $disk->deleteDirectory("ticket-attachments/{$ticket->id}");

        // The query builder, so the ticket's age (updated_at) stays as it was.
        DB::table('tickets')->where('id', $ticket->id)->update(['attachment' => null]);
        DB::table('ticket_replies')->where('ticket_id', $ticket->id)->update(['attachment' => null]);
    }
}
