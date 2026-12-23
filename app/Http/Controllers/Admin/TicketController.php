<?php

namespace App\Http\Controllers\Admin;

use App\Events\TicketReplied;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Support\ListSorting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TicketController extends Controller
{
    /** The same files a customer may attach in the client area. */
    private const ATTACHMENT_RULE = 'nullable|file|max:10240|mimes:jpg,png,gif,pdf,doc,docx,txt,zip';

    public function index(Request $request)
    {
        $query = Ticket::with('department', 'client');
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }
        if ($request->filled('priority')) {
            $query->where('priority', $request->priority);
        }
        // Tickets with no account behind them: the public contact form, or
        // mail from an unknown sender. Where contact-form spam collects.
        if ($request->boolean('guests')) {
            $query->whereNull('client_id');
        }
        // The staff member's own queue. tickets.flag holds the assignee's
        // admin id (the "assigned to" box on the ticket page writes it); a
        // member of staff with none assigned gets an empty list rather than
        // everybody else's, which is the honest answer.
        if ($request->boolean('mine')) {
            $query->where('flag', auth('admin')->id());
        }
        $sorting = ListSorting::for($request, 'tickets', [
            'subject' => 'tickets.title',
            'department' => fn ($q, $dir) => $q->orderBy(
                TicketDepartment::query()->select('name')->whereColumn('ticket_departments.id', 'tickets.department_id')->limit(1),
                $dir
            ),
            // By urgency, not by the alphabet, which would put High before Low
            // before Medium.
            'priority' => fn ($q, $dir) => $q->orderByRaw(
                "CASE LOWER(tickets.priority) WHEN 'low' THEN 1 WHEN 'medium' THEN 2 WHEN 'high' THEN 3 WHEN 'critical' THEN 4 ELSE 0 END ".$dir
            ),
            'status' => 'tickets.status',
            'last_reply' => 'tickets.last_reply',
        ]);
        $tickets = $sorting->paginate(
            $sorting->apply($query, fn ($q) => $q->orderBy('last_reply', 'desc')->orderBy('created_at', 'desc'))->paginate(25)
        );
        $departments = TicketDepartment::all();

        return view('admin.tickets.index', compact('tickets', 'departments', 'sorting'));
    }

    /**
     * Open a ticket for a customer: the customer rang, wrote from somewhere
     * else, or staff need something from them. Nothing in the admin area
     * could; the client page's "New ticket" link went to the ticket list.
     */
    public function create(Request $request)
    {
        $client = $request->filled('client') ? $this->findClient((string) $request->input('client')) : null;

        return view('admin.tickets.create', [
            'client' => $client,
            // Suggestions for the client box, in the order of the other admin
            // client lists, so staff can pick by name as well as type an id or
            // an email address. Only for a role that may see the client list:
            // answering tickets does not include reading everybody's address.
            'clients' => ! $client && auth('admin')->user()?->hasPermission('list_clients')
                ? Client::forAdminSelect()->get(['id', 'first_name', 'last_name', 'company_name', 'email'])
                : collect(),
            'departments' => TicketDepartment::orderBy('sort_order')->get(['id', 'name']),
            'services' => $client ? \App\Models\Service::where('client_id', $client->id)->with('product:id,name')->orderByDesc('id')->get(['id', 'product_id', 'domain', 'module_data']) : collect(),
        ]);
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'client' => 'required|string|max:255',
            'department_id' => 'required|exists:ticket_departments,id',
            'subject' => 'required|string|max:255',
            'message' => 'required|string',
            'priority' => 'required|in:Low,Medium,High',
            'related_service' => 'nullable|integer',
            'attachment' => self::ATTACHMENT_RULE,
        ]);

        $client = $this->findClient($v['client']);
        if (! $client) {
            return back()->withInput()->withErrors(['client' => __('admin.tickets.open_no_client')]);
        }
        if (! empty($v['related_service']) && ! \App\Models\Service::where('id', $v['related_service'])->where('client_id', $client->id)->exists()) {
            return back()->withInput()->withErrors(['related_service' => __('admin.tickets.open_service_not_theirs')]);
        }

        // Staff wrote the first message, so the next move is the customer's:
        // the ticket starts as Answered, like one staff have replied to.
        $ticket = app(\App\Services\TicketService::class)->createTicket([
            'department_id' => $v['department_id'],
            'client_id' => $client->id,
            'name' => trim($client->first_name.' '.$client->last_name),
            'email' => $client->email,
            'title' => $v['subject'],
            'message' => $v['message'],
            'priority' => $v['priority'],
            'admin' => (string) auth('admin')->user()?->username,
            'status' => 'Answered',
            'service' => ! empty($v['related_service']) ? (string) $v['related_service'] : null,
        ]);
        if ($path = $this->storeAttachment($request, $ticket)) {
            $ticket->update(['attachment' => $path]);
        }
        // As every other door does; isAdmin tells the customer's mail that
        // staff opened it, and leaves support's own alert out.
        event(new \App\Events\TicketOpened($ticket, true));

        return redirect()->route('admin.tickets.show', $ticket)->with('success', __('admin.tickets.open_done', ['tid' => $ticket->tid]));
    }

    private function findClient(string $input): ?\App\Models\Client
    {
        $input = trim($input);

        return ctype_digit($input) ? \App\Models\Client::find((int) $input) : \App\Models\Client::where('email', $input)->first();
    }

    public function show(Request $request, Ticket $ticket)
    {
        $ticket->load('department', 'client', 'replies.revisions', 'revisions', 'notes', 'feedback');

        // Which end of the thread comes first: what the link above the replies
        // asks for (?order=), else the staff member's own choice under My
        // Account, else the oldest. Display only; the stored order is untouched.
        $newestFirst = ($request->query('order') ?? auth('admin')->user()?->preferences['ticket_reply_order'] ?? 'oldest') === 'newest';
        if ($newestFirst) {
            $ticket->setRelation('replies', $ticket->replies->reverse()->values());
        }

        // For the options panel.
        $options = auth('admin')->user()?->hasPermission('manage_tickets') ? [
            'statuses' => self::statusTitles(),
            'departments' => \App\Models\TicketDepartment::orderBy('sort_order')->get(['id', 'name']),
            'staff' => \App\Models\Admin::orderBy('username')->get(['id', 'username', 'first_name', 'last_name']),
        ] : null;

        return view('admin.tickets.show', compact('ticket', 'options', 'newestFirst'));
    }

    public function reply(Request $request, Ticket $ticket)
    {
        $validated = $request->validate([
            'message' => 'required|string',
            'attachment' => self::ATTACHMENT_RULE,
        ]);
        $reply = $ticket->replies()->create([
            'message' => $validated['message'],
            'admin' => auth('admin')->user()->username,
            'attachment' => $this->storeAttachment($request, $ticket),
        ]);
        $ticket->recordReply('Answered');
        event(new TicketReplied($ticket->fresh(), $validated['message'], true, $reply->id));

        return back()->with('success', __('admin.messages.reply_added'));
    }

    /** Download one of the files on the ticket's first message. */
    public function downloadAttachment(Ticket $ticket, int $index): StreamedResponse
    {
        return $this->download($ticket->attachmentPaths()[$index] ?? null);
    }

    /** Download one of the files on a reply to this ticket. */
    public function downloadReplyAttachment(Ticket $ticket, int $replyId, int $index): StreamedResponse
    {
        return $this->download($ticket->replies()->findOrFail($replyId)->attachmentPaths()[$index] ?? null);
    }

    private function download(?string $path): StreamedResponse
    {
        abort_if(! $path || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, basename($path));
    }

    /** The path the uploaded file was stored under, or null when none was sent. */
    private function storeAttachment(Request $request, Ticket $ticket): ?string
    {
        return $request->file('attachment')?->store("ticket-attachments/{$ticket->id}", 'local') ?: null;
    }

    /**
     * Add a staff-only note to the ticket. Notes were shown on this page but
     * could only be written through the API or by escalation rules.
     */
    public function storeNote(Request $request, Ticket $ticket)
    {
        $validated = $request->validate(['note' => 'required|string|max:10000']);

        $ticket->notes()->create([
            'admin' => auth('admin')->user()->username,
            'message' => $validated['note'],
        ]);

        return back()->with('success', __('admin.tickets.note_added'));
    }

    /** Remove a note: only the staff member who wrote it. */
    public function destroyNote(Ticket $ticket, \App\Models\TicketNote $note)
    {
        abort_unless($note->ticket_id === $ticket->id, 404);
        abort_unless($note->admin === auth('admin')->user()->username, 403);

        $note->delete();

        return back()->with('success', __('admin.tickets.note_deleted'));
    }

    /** The statuses a ticket can be put in: the configured ones, or the usual set before any are configured. */
    public static function statusTitles(): array
    {
        $titles = \App\Models\TicketStatus::orderBy('sort_order')->pluck('title')->all();

        return $titles !== [] ? $titles : ['Open', 'Answered', 'Customer-Reply', 'On Hold', 'In Progress', 'Closed'];
    }

    /**
     * Change a ticket's status, priority, department or assignee from its
     * page. The page could only reply; closing a ticket, raising its priority
     * or handing it to a colleague needed the API.
     */
    public function update(Request $request, Ticket $ticket)
    {
        $validated = $request->validate([
            'status' => ['required', \Illuminate\Validation\Rule::in(self::statusTitles())],
            'priority' => 'required|in:Low,Medium,High',
            'department_id' => 'required|exists:ticket_departments,id',
            'flag' => 'nullable|integer|exists:admins,id',
        ]);

        $wasClosed = strtolower((string) $ticket->status) === 'closed';
        $closing = strtolower($validated['status']) === 'closed' && ! $wasClosed;

        $ticket->update([
            'priority' => $validated['priority'],
            'department_id' => $validated['department_id'],
            'flag' => $validated['flag'] ?? null,
        ]);

        // Closing goes through the service so TicketClosed (and its hook) fires.
        if ($closing) {
            app(\App\Services\TicketService::class)->closeTicket($ticket);
        } else {
            $ticket->update(['status' => $validated['status']]);
        }

        \App\Models\ActivityLog::log("Ticket #{$ticket->tid} updated: status {$validated['status']}, priority {$validated['priority']}", auth('admin')->user()->username, $ticket->client_id);

        return back()->with('success', __('admin.tickets.options_saved'));
    }

    /** Delete one ticket, with everything attached to it. */
    public function destroy(Ticket $ticket)
    {
        $tid = $ticket->tid;
        app(\App\Services\TicketService::class)->deleteTicket($ticket, auth('admin')->user()->username);

        return redirect()->route('admin.tickets.index')->with('success', __('admin.tickets.deleted', ['tid' => $tid]));
    }

    /**
     * Merge this ticket into another of the same customer (#560). The other
     * one survives with its status, department and assignee.
     */
    public function merge(Request $request, Ticket $ticket)
    {
        $number = trim((string) $request->validate(['into' => 'required|string|max:32'])['into'], " #\t");
        $into = Ticket::where('tid', $number)->first();

        if (! $into || $into->id === $ticket->id) {
            return back()->withErrors(['into' => __('admin.tickets.merge_not_found')]);
        }
        // Another customer's ticket would show them this conversation.
        if (! $this->sameCustomer($ticket, $into)) {
            return back()->withErrors(['into' => __('admin.tickets.merge_other_client')]);
        }

        app(\App\Services\TicketMergeService::class)->merge($ticket, $into, auth('admin')->user()->username);

        return redirect()->route('admin.tickets.show', $into)->with('success', __('admin.tickets.merge_done', ['from' => $ticket->tid, 'into' => $into->tid]));
    }

    /** Move the chosen replies into a new ticket of the same customer (#560). */
    public function split(Request $request, Ticket $ticket)
    {
        $v = $request->validate([
            'reply_ids' => 'required|array|min:1',
            'reply_ids.*' => 'integer',
            'title' => 'required|string|max:255',
            'department_id' => 'required|exists:ticket_departments,id',
            'priority' => 'required|in:Low,Medium,High',
            'notify' => 'nullable|boolean',
        ]);

        $replies = $ticket->replies()->whereIn('id', $v['reply_ids'])->get();
        if ($replies->count() !== count(array_unique($v['reply_ids']))) {
            return back()->withErrors(['reply_ids' => __('admin.tickets.split_not_this_ticket')]);
        }

        $new = app(\App\Services\TicketMergeService::class)->split($ticket, $replies, $v, auth('admin')->user()->username, $request->boolean('notify'));

        return redirect()->route('admin.tickets.show', $new)->with('success', __('admin.tickets.split_done', ['tid' => $new->tid, 'from' => $ticket->tid]));
    }

    private function sameCustomer(Ticket $a, Ticket $b): bool
    {
        if ($a->client_id || $b->client_id) {
            return (int) $a->client_id === (int) $b->client_id;
        }

        // Guest tickets: the address they came from.
        return $a->email !== null && strcasecmp(trim((string) $a->email), trim((string) $b->email)) === 0;
    }

    /** Correct the ticket's opening message; the text it replaces is kept. */
    public function updateMessage(Request $request, Ticket $ticket)
    {
        $message = $request->validate(['message' => 'required|string|max:65000'])['message'];
        app(\App\Services\TicketMessageEditor::class)->edit($ticket, null, $message, auth('admin')->user()->username);

        return back()->with('success', __('admin.tickets.message_edited'));
    }

    /** Correct one reply; the text it replaces is kept. */
    public function updateReply(Request $request, Ticket $ticket, \App\Models\TicketReply $reply)
    {
        abort_unless($reply->ticket_id === $ticket->id && $reply->removed_at === null, 404);
        $message = $request->validate(['message' => 'required|string|max:65000'])['message'];
        app(\App\Services\TicketMessageEditor::class)->edit($ticket, $reply, $message, auth('admin')->user()->username);

        return back()->with('success', __('admin.tickets.message_edited'));
    }

    /** Remove one reply with its files; a line stays where it was. */
    public function destroyReply(Ticket $ticket, \App\Models\TicketReply $reply)
    {
        abort_unless($reply->ticket_id === $ticket->id, 404);
        app(\App\Services\TicketMessageEditor::class)->remove($ticket, $reply, auth('admin')->user()->username);

        return back()->with('success', __('admin.tickets.message_removed_done'));
    }

    /** Delete the tickets ticked on the list. */
    public function bulkDestroy(Request $request)
    {
        $validated = $request->validate([
            'ticket_ids' => 'required|array|min:1|max:500',
            'ticket_ids.*' => 'integer',
        ]);

        $service = app(\App\Services\TicketService::class);
        $by = auth('admin')->user()->username;
        $deleted = 0;
        foreach (Ticket::whereIn('id', $validated['ticket_ids'])->get() as $ticket) {
            $service->deleteTicket($ticket, $by);
            $deleted++;
        }

        return back()->with('success', __('admin.tickets.bulk_deleted', ['count' => $deleted]));
    }

    /**
     * Close the tickets ticked on the list. The same service path the options
     * panel uses, so TicketClosed (and its hook) fires per ticket;
     * already-closed tickets are skipped - no double event, no duplicate log.
     * Closing never emails the customer: TicketClosed has no listener in
     * EventServiceProvider, only the addon-hook bridge, and nothing in
     * modules/ registers those hooks.
     */
    public function bulkClose(Request $request): \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate([
            'ticket_ids' => 'required|array|min:1|max:500',
            'ticket_ids.*' => 'integer',
        ]);

        $service = app(\App\Services\TicketService::class);
        $by = auth('admin')->user()->username;
        $closed = 0;
        foreach (Ticket::whereIn('id', $validated['ticket_ids'])
            ->whereRaw('LOWER(status) <> ?', ['closed'])->get() as $ticket) {
            $service->closeTicket($ticket);
            \App\Models\ActivityLog::log("Ticket #{$ticket->tid} closed (bulk) by {$by}", $by, $ticket->client_id);
            $closed++;
        }

        return back()->with('success', __('admin.tickets.bulk_closed', ['count' => $closed]));
    }
}
