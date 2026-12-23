@extends('admin.layouts.app')
@section('title', '#' . $ticket->tid . ' - ' . $ticket->title)
@section('content')
<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <h1>
        #{{ $ticket->tid }} &mdash; {{ $ticket->title }}
        <span class="badge-{{ strtolower($ticket->status) }}" style="font-size:12px;vertical-align:middle;margin-left:6px;">{{ status_label($ticket->status) }}</span>
        <span style="font-size:12px;vertical-align:middle;margin-left:4px;padding:2px 8px;background:#e9e9e9;border-radius:3px;color:#555;">{{ Lang::has('admin.tickets.priority_'.strtolower((string) $ticket->priority)) ? __('admin.tickets.priority_'.strtolower((string) $ticket->priority)) : ucfirst((string) $ticket->priority) }}</span>
    </h1>
    <div style="display:flex;gap:6px;align-items:center;">
        @if(auth('admin')->user()?->hasPermission('manage_tickets'))
        <form method="POST" action="{{ route('admin.tickets.destroy', $ticket) }}" style="margin:0;" onsubmit="return pnConfirm(event, @js(__('admin.tickets.delete_confirm')))">
            @csrf @method('DELETE')
            <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i> {{ __('admin.tickets.delete') }}</button>
        </form>
        @endif
        <a href="{{ route('admin.tickets.index') }}" class="btn btn-default btn-sm">&larr; {{ __('admin.tickets.back') }}</a>
    </div>
</div>

{{-- Ticket Info Bar --}}
<div class="card" style="margin-bottom:15px;">
    <div class="card-body" style="padding:10px 15px;display:flex;gap:20px;flex-wrap:wrap;font-size:13px;">
        <div><strong style="color:#777;">{{ __('admin.tickets.department_label') }}</strong> {{ $ticket->department->name ?? 'N/A' }}</div>
        @php $relatedService = $ticket->service ? \App\Models\Service::with('product')->find($ticket->service) : null; @endphp
        @if($relatedService)
        <div><strong style="color:#777;">{{ __('admin.tickets.related_service_label') }}</strong>
            <a href="{{ route('admin.services.show', $relatedService) }}">{{ $relatedService->product->name ?? __('admin.tickets.service') }}{{ $relatedService->domain ? ' ('.$relatedService->domain.')' : '' }}</a>@if($relatedService->primaryIp()) <code>{{ $relatedService->primaryIp() }}</code>@endif
        </div>
        @endif
        <div><strong style="color:#777;">{{ __('admin.tickets.client_label') }}</strong>
            @if($ticket->client)
            <a href="{{ $ticket->client ? route("admin.clients.show", $ticket->client) : "#" }}" style="color:#337ab7;">{{ $ticket->client?->full_name ?? $ticket->name ?? $ticket->email }}</a>
            @else
            {{ $ticket->name ?? $ticket->email }}
            @endif
        </div>
        <div><strong style="color:#777;">{{ __('admin.tickets.email_label') }}</strong> {{ $ticket->email }}</div>
        @if($ticket->flag && ($assignee = \App\Models\Admin::find($ticket->flag)))
        <div><strong style="color:#777;">{{ __('admin.tickets.assigned_to') }}</strong> {{ $assignee->username }}</div>
        @endif
        <div><strong style="color:#777;">{{ __('admin.tickets.created_label') }}</strong> {{ $ticket->created_at->timezone(display_tz())->format(datetime_fmt()) }}</div>
    </div>
</div>

@if($options ?? null)
{{-- Status, priority, department and assignee. --}}
<div class="card" style="margin-bottom:15px;">
    <div class="card-body" style="padding:10px 15px;">
        <form method="POST" action="{{ route('admin.tickets.update', $ticket) }}" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;font-size:13px;">
            @csrf @method('PUT')
            <label>{{ __('common.table.status') }}<br>
                <select name="status" class="form-control input-sm">
                    @foreach($options['statuses'] as $title)
                    <option value="{{ $title }}" @selected(strcasecmp($title, (string) $ticket->status) === 0)>{{ $title }}</option>
                    @endforeach
                </select></label>
            <label>{{ __('common.table.priority') }}<br>
                <select name="priority" class="form-control input-sm">
                    @foreach(['Low', 'Medium', 'High'] as $p)
                    <option value="{{ $p }}" @selected(strcasecmp($p, (string) $ticket->priority) === 0)>{{ __('admin.tickets.priority_'.strtolower($p)) }}</option>
                    @endforeach
                </select></label>
            <label>{{ __('admin.tickets.department_label') }}<br>
                <select name="department_id" class="form-control input-sm">
                    @foreach($options['departments'] as $dep)
                    <option value="{{ $dep->id }}" @selected($dep->id === $ticket->department_id)>{{ $dep->name }}</option>
                    @endforeach
                </select></label>
            <label>{{ __('admin.tickets.assigned_to') }}<br>
                <select name="flag" class="form-control input-sm">
                    <option value="">{{ __('admin.tickets.unassigned') }}</option>
                    @foreach($options['staff'] as $staff)
                    <option value="{{ $staff->id }}" @selected((int) $ticket->flag === $staff->id)>{{ $staff->username }}</option>
                    @endforeach
                </select></label>
            <button type="submit" class="btn btn-default btn-sm">{{ __('common.actions.save') }}</button>
        </form>
    </div>
</div>
@endif

{{-- Original Message --}}
<div class="card" style="margin-bottom:10px;">
    <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;">
        <strong>{{ $ticket->name ?? $ticket->client?->full_name ?? $ticket->email }}</strong>
        <span style="font-size:12px;color:#777;">{{ $ticket->created_at->timezone(display_tz())->format(datetime_fmt()) }}</span>
    </div>
    <div class="card-body" style="font-size:13px;line-height:1.6;color:#333;">{!! nl2br(e($ticket->message)) !!}
        @if($ticket->attachmentPaths())
        @include('admin.tickets.attachments', ['paths' => $ticket->attachmentPaths(), 'url' => fn ($i) => route('admin.tickets.attachment', [$ticket, $i])])
        @endif
        @include('admin.tickets.message-edit', ['message' => $ticket, 'updateUrl' => route('admin.tickets.message.update', $ticket), 'removeUrl' => null])
    </div>
</div>

{{-- Replies --}}
@php
    $newestFirst = request('order') === 'newest';
@endphp
<div style="text-align:right;margin-bottom:8px;">
    <a href="{{ route('admin.tickets.show', array_filter(['ticket' => $ticket, 'order' => $newestFirst ? null : 'newest'])) }}" id="reply-order-toggle" data-order="{{ $newestFirst ? 'oldest' : 'newest' }}" style="font-size:12px;">
        {{ $newestFirst ? __('admin.tickets.order_oldest_first') : __('admin.tickets.order_newest_first') }}
    </a>
</div>
<script>
(function(){
    var KEY='pnlcs_ticket_reply_order';
    try{
        var pref=localStorage.getItem(KEY);
        if(pref&&!new URLSearchParams(location.search).get('order')){
            var u=new URL(location.href);u.searchParams.set('order',pref);location.replace(u.toString());return;
        }
    }catch(e){}
    var t=document.getElementById('reply-order-toggle');
    if(t)t.addEventListener('click',function(){try{localStorage.setItem(KEY,t.getAttribute('data-order'));}catch(e){}});
})();
</script>
@foreach($ticket->replies as $reply)
<div style="margin-bottom:10px;border-radius:4px;overflow:hidden;border:1px solid {{ $reply->admin ? '#bce8f1' : '#ddd' }};border-left:4px solid {{ $reply->admin ? '#31708f' : '#ccc' }};">
    <div style="padding:8px 15px;background:{{ $reply->admin ? '#d9edf7' : '#f9f9f9' }};display:flex;justify-content:space-between;align-items:center;">
        <strong style="font-size:13px;">
            @if($options ?? null)<input type="checkbox" name="reply_ids[]" value="{{ $reply->id }}" form="split-form" aria-label="{{ __('admin.tickets.split_choose') }}" style="margin:0 6px 0 0;vertical-align:-2px;">@endif
            {{ $reply->admin ? 'Staff: '.$reply->admin : ($ticket->client?->full_name ?? $ticket->name ?? $ticket->email) }}</strong>
        <span style="font-size:12px;color:#777;">{{ $reply->created_at->timezone(display_tz())->format(datetime_fmt()) }}</span>
    </div>
    @if($reply->removed_at)
    <div class="ticket-message-removed" style="padding:12px 15px;font-size:13px;color:#999;font-style:italic;background:#fff;">{{ __('admin.tickets.message_removed_mark', ['time' => $reply->removed_at->timezone(display_tz())->format(datetime_fmt()), 'admin' => $reply->editor]) }}</div>
    @else
    <div style="padding:12px 15px;font-size:13px;line-height:1.6;color:#333;background:#fff;">{!! nl2br(e($reply->message)) !!}
        @if($reply->attachmentPaths())
        @include('admin.tickets.attachments', ['paths' => $reply->attachmentPaths(), 'url' => fn ($i) => route('admin.tickets.reply.attachment', [$ticket, $reply->id, $i])])
        @endif
        @if($reply->original_message)
        {{-- The emailed reply as it arrived, quote and all: the import kept only the new text (#627). --}}
        <details class="ticket-original-email" style="margin-top:10px;">
            <summary style="cursor:pointer;font-size:12px;color:#777;">{{ __('admin.tickets.show_original_email') }}</summary>
            <div style="margin-top:8px;padding:10px 12px;background:#f9f9f9;border:1px solid #eee;border-radius:4px;font-size:12px;color:#555;">{!! nl2br(e($reply->original_message)) !!}</div>
        </details>
        @endif
        @include('admin.tickets.message-edit', ['message' => $reply, 'updateUrl' => route('admin.tickets.replies.update', [$ticket, $reply]), 'removeUrl' => route('admin.tickets.replies.destroy', [$ticket, $reply])])
    </div>
    @endif
</div>
@endforeach

@if($options ?? null)
{{-- Split the ticked replies off into a new ticket, or merge this one into another (#560). --}}
<div class="card" style="margin-bottom:15px;" id="ticket-merge-split">
    <div class="card-body" style="display:flex;gap:30px;flex-wrap:wrap;font-size:13px;">
        @if($ticket->replies->isNotEmpty())
        <form method="POST" action="{{ route('admin.tickets.split', $ticket) }}" id="split-form" style="flex:2;min-width:320px;">
            @csrf
            <strong>{{ __('admin.tickets.split_title') }}</strong>
            <p style="color:#777;margin:4px 0 8px;">{{ __('admin.tickets.split_hint') }}</p>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;">
                <label>{{ __('admin.tickets.split_subject') }}<br><input type="text" name="title" required maxlength="255" value="{{ $ticket->title }}" class="form-control input-sm"></label>
                <label>{{ __('admin.tickets.department_label') }}<br>
                    <select name="department_id" class="form-control input-sm">
                        @foreach($options['departments'] as $dep)<option value="{{ $dep->id }}" @selected($dep->id === $ticket->department_id)>{{ $dep->name }}</option>@endforeach
                    </select></label>
                <label>{{ __('common.table.priority') }}<br>
                    <select name="priority" class="form-control input-sm">
                        @foreach(['Low', 'Medium', 'High'] as $p)<option value="{{ $p }}" @selected(strcasecmp($p, (string) $ticket->priority) === 0)>{{ __('admin.tickets.priority_'.strtolower($p)) }}</option>@endforeach
                    </select></label>
                <label style="font-weight:400;"><input type="checkbox" name="notify" value="1"> {{ __('admin.tickets.split_notify') }}</label>
                <button type="submit" class="btn btn-default btn-sm">{{ __('admin.tickets.split_button') }}</button>
            </div>
        </form>
        @endif
        <form method="POST" action="{{ route('admin.tickets.merge', $ticket) }}" style="flex:1;min-width:220px;" onsubmit="return pnConfirm(event, @js(__('admin.tickets.merge_confirm')))">
            @csrf
            <strong>{{ __('admin.tickets.merge_title') }}</strong>
            <p style="color:#777;margin:4px 0 8px;">{{ __('admin.tickets.merge_hint') }}</p>
            <div style="display:flex;gap:8px;align-items:flex-end;">
                <label>{{ __('admin.tickets.merge_into') }}<br><input type="text" name="into" required maxlength="32" placeholder="123456" class="form-control input-sm" style="width:120px;"></label>
                <button type="submit" class="btn btn-default btn-sm">{{ __('admin.tickets.merge_button') }}</button>
            </div>
        </form>
    </div>
</div>
@endif

@if($ticket->feedback)
{{-- The customer's rating of the closed ticket. --}}
<div class="card" style="margin-bottom:15px;">
    <div class="card-header"><strong>{{ __('admin.tickets.feedback') }}</strong></div>
    <div class="card-body" style="font-size:13px;">
        <strong>{{ __('admin.tickets.feedback_rating', ['rating' => $ticket->feedback->rating]) }}</strong>
        @if($ticket->feedback->comments)<div style="margin-top:6px;">{!! nl2br(e($ticket->feedback->comments)) !!}</div>@endif
    </div>
</div>
@endif

{{-- Reply Form --}}
<div class="card" style="margin-bottom:15px;">
    <div class="card-header"><strong>{{ __('admin.tickets.add_reply') }}</strong></div>
    <div class="card-body">
        <form method="POST" action="{{ route('admin.tickets.reply', $ticket) }}" enctype="multipart/form-data">
            @csrf
            @php $predefined = \App\Models\TicketPredefinedCategory::with(['replies' => fn ($q) => $q->orderBy('name')])->orderBy('name')->get()->filter(fn ($c) => $c->replies->isNotEmpty()); @endphp
            @if($predefined->isNotEmpty())
            {{-- A saved answer, added to what is already typed. --}}
            <div class="form-group" style="margin-bottom:8px;">
                <select id="predefined-reply" class="form-control input-sm" style="max-width:360px;" aria-label="{{ __('admin.tickets.insert_predefined') }}"
                        onchange="if (this.value) { var t = this.form.querySelector('textarea[name=message]'); t.value = (t.value ? t.value.replace(/\s*$/, '') + '\n\n' : '') + this.options[this.selectedIndex].dataset.reply; t.focus(); this.value = ''; }">
                    <option value="">{{ __('admin.tickets.insert_predefined') }}</option>
                    @foreach($predefined as $category)
                    <optgroup label="{{ $category->name }}">
                        @foreach($category->replies as $saved)
                        <option value="{{ $saved->id }}" data-reply="{{ $saved->reply }}">{{ $saved->name }}</option>
                        @endforeach
                    </optgroup>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="form-group">
                <textarea name="message" rows="6" required placeholder="{{ __('admin.tickets.reply_placeholder') }}" class="form-control"></textarea>
            </div>
            @include('admin.tickets.attachment-field')
            <div style="display:flex;gap:8px;margin-top:8px;">
                <button type="submit" class="btn btn-primary">{{ __('admin.tickets.send_reply') }}</button>
            </div>
        </form>
    </div>
</div>

{{-- Add a staff-only note. --}}
@if(auth('admin')->user()?->hasPermission('reply_tickets'))
<div class="card" style="margin-bottom:15px;">
    <div class="card-header"><strong>{{ __('admin.tickets.add_note') }}</strong> <span style="font-size:12px;color:#8a6d3b;">{{ __('admin.tickets.note_hint') }}</span></div>
    <div class="card-body">
        <form method="POST" action="{{ route('admin.tickets.notes.store', $ticket) }}">
            @csrf
            <textarea name="note" rows="3" required maxlength="10000" class="form-control" style="background:#fffdf2;"></textarea>
            <button type="submit" class="btn btn-warning btn-sm" style="margin-top:8px;">{{ __('admin.tickets.save_note') }}</button>
        </form>
    </div>
</div>
@endif

{{-- Internal Notes --}}
@if(isset($ticket->notes) && $ticket->notes->count() > 0)
<div>
    <h3 style="font-size:14px;font-weight:600;color:#555;margin-bottom:8px;">{{ __('admin.tickets.internal_notes') }}</h3>
    @foreach($ticket->notes as $note)
    <div style="margin-bottom:8px;background:#fcf8e3;border:1px solid #faebcc;border-left:4px solid #e6ac00;border-radius:3px;overflow:hidden;">
        <div style="padding:6px 12px;background:#faf3cd;display:flex;justify-content:space-between;align-items:center;">
            <strong style="font-size:12px;">{{ $note->admin }}</strong>
            <span style="font-size:11px;color:#8a6d3b;display:flex;align-items:center;gap:8px;">{{ $note->created_at->timezone(display_tz())->format(datetime_fmt()) }}
                @if($note->admin === auth('admin')->user()?->username)
                <form method="POST" action="{{ route('admin.tickets.notes.destroy', [$ticket, $note]) }}" style="margin:0;" onsubmit="return pnConfirm(event, @js(__('admin.tickets.note_confirm_delete')))">@csrf @method('DELETE')<button type="submit" class="btn btn-default btn-xs">{{ __('common.actions.delete') }}</button></form>
                @endif
            </span>
        </div>
        <div style="padding:10px 12px;font-size:13px;color:#333;">{!! nl2br(e($note->message)) !!}</div>
    </div>
    @endforeach
</div>
@endif

@endsection
