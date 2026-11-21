@extends("client.layouts.app")
@section("title", "#". $ticket->tid ." - ". $ticket->title)
@section("content")

<nav class="ds-crumbs" aria-label="{{ __('common.misc.breadcrumb') }}">
    <a href="{{ route('client.home') }}"><i class="ri-home-5-line" aria-hidden="true"></i> {{ __('client.nav.dashboard') }}</a>
    <span aria-hidden="true">/</span>
    <a href="{{ route('client.tickets.index') }}">{{ __('client.tickets.page_title') }}</a>
    <span aria-hidden="true">/</span>
    <span aria-current="page">#{{ $ticket->tid }} — {{ Str::limit($ticket->title, 60) }}</span>
</nav>

<a href="{{ route("client.tickets.index") }}" class="pn-back">
    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
    {{ __('client.tickets.back_to_tickets') }}
</a>

<div class="pn-page-header">
    <div>
        <h1 class="pn-page-title">#{{ $ticket->tid }} &mdash; {{ $ticket->title }}</h1>
        <p class="pn-page-subtitle">
            {{ $ticket->department?->localizedName() ?? __('client.tickets.general_dept') }}
            &nbsp;&middot;&nbsp; {{ __('client.tickets.opened') }} {{ $ticket->created_at->timezone(display_tz())->format(datetime_fmt()) }}
            @if($ticket->last_reply) &nbsp;&middot;&nbsp; {{ __('client.tickets.last_reply') }} {{ $ticket->last_reply->diffForHumans() }} @endif
        </p>
    </div>
    <div class="flex gap-8 items-center">
        <span class="badge badge-{{ strtolower(str_replace(" ", "-", $ticket->status)) }}" style="font-size:12.5px;padding:4px 12px">{{ __('client.status.' . strtolower(str_replace(' ', '-', $ticket->status))) }}</span>
        <span class="badge badge-{{ strtolower($ticket->priority ?? "medium") }}" style="font-size:12.5px;padding:4px 12px">{{ __('client.status.' . strtolower($ticket->priority ?? 'medium')) }}</span>
    </div>
</div>

{{-- Original message --}}
<div class="pn-msg">
    <div class="pn-msg-head">
        <span class="pn-msg-author">{{ $ticket->name ?? auth()->user()->full_name }}</span>
        <span class="pn-msg-date">{{ $ticket->created_at->timezone(display_tz())->format(datetime_fmt()) }}</span>
    </div>
    <div class="pn-msg-body">{{ $ticket->message }}</div>
    @if($ticket->edited_at && $showEditMarks)<div class="pn-msg-edited text-muted text-sm" style="margin-top:4px;">{{ __('client.tickets.message_edited') }}</div>@endif
    @if($ticket->attachmentPaths())
    {{-- Mail import puts several files on one message: one link each. --}}
    <div style="margin-top:8px;padding-top:8px;border-top:1px solid var(--border, #eee);display:flex;flex-direction:column;gap:4px">
        @foreach($ticket->attachmentPaths() as $index => $path)
        <a href="{{ route("client.tickets.attachment", [$ticket, 'file' => $index]) }}" style="color:#405189;font-size:12px;text-decoration:none;display:inline-flex;align-items:center;gap:4px">
            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"/></svg>
            {{ __('client.tickets.download_attachment') }}: {{ basename($path) }}
        </a>
        @endforeach
    </div>
    @endif
</div>

{{-- Replies: newest-first toggle, then the thread --}}
@php
    $newestFirst = request('order') === 'newest';
@endphp
<div style="text-align:right;margin-bottom:8px;">
    <a href="{{ route('client.tickets.show', array_filter(['ticket' => $ticket, 'order' => $newestFirst ? null : 'newest'])) }}" id="reply-order-toggle" data-order="{{ $newestFirst ? 'oldest' : 'newest' }}" style="font-size:12px;">
        {{ $newestFirst ? __('client.tickets.order_oldest_first') : __('client.tickets.order_newest_first') }}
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
@if($reply->removed_at)
    {{-- Staff removed it: a line where it was, or nothing if the operator hides the marks. --}}
    @if($showEditMarks)<div class="pn-msg pn-msg-removed text-muted text-sm" style="font-style:italic;">{{ __('client.tickets.message_removed') }}</div>@endif
    @continue
@endif
<div class="pn-msg {{ $reply->admin ? "staff" : "" }}">
    <div class="pn-msg-head">
        <span class="pn-msg-author">
            @if($reply->admin)
                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="display:inline;vertical-align:-1px;margin-right:4px"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                {{ __('client.tickets.support_staff') }}@if(filled($staffNames[$reply->admin] ?? null)): {{ $staffNames[$reply->admin] }}@endif
            @else
                {{ auth()->user()->full_name }}
            @endif
        </span>
        <span class="pn-msg-date">{{ $reply->created_at->timezone(display_tz())->format(datetime_fmt()) }}</span>
    </div>
    <div class="pn-msg-body">{{ $reply->message }}</div>
    @if($reply->edited_at && $showEditMarks)<div class="pn-msg-edited text-muted text-sm" style="margin-top:4px;">{{ __('client.tickets.message_edited') }}</div>@endif
    @if($reply->attachmentPaths())
    {{-- Mail import puts several files on one message: one link each. --}}
    <div style="margin-top:8px;padding-top:8px;border-top:1px solid var(--border, #eee);display:flex;flex-direction:column;gap:4px">
        @foreach($reply->attachmentPaths() as $index => $path)
        <a href="{{ route("client.tickets.reply.attachment", [$ticket, $reply->id, 'file' => $index]) }}" style="color:#405189;font-size:12px;text-decoration:none;display:inline-flex;align-items:center;gap:4px">
            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"/></svg>
            {{ __('client.tickets.download_attachment') }}: {{ basename($path) }}
        </a>
        @endforeach
    </div>
    @endif
</div>
@endforeach

{{-- Closed: how did we do? One rating per ticket. --}}
@if(strtolower($ticket->status) === 'closed')
<div class="pn-card mt-24">
    <div class="pn-card-header"><span class="pn-card-title">{{ __('client.tickets.feedback_title') }}</span></div>
    <div class="pn-card-body">
        @if($ticket->feedback)
        <p style="margin:0;">{{ __('client.tickets.feedback_given', ['rating' => $ticket->feedback->rating]) }}</p>
        @if($ticket->feedback->comments)<p class="text-muted text-sm" style="margin:6px 0 0;">{{ $ticket->feedback->comments }}</p>@endif
        @else
        <form method="POST" action="{{ route('client.tickets.feedback', $ticket) }}">
            @csrf
            <fieldset style="border:0;padding:0;margin:0 0 12px;">
                <legend class="form-label">{{ __('client.tickets.feedback_question') }}</legend>
                <div style="display:flex;gap:10px;flex-wrap:wrap;">
                    @foreach([1, 2, 3, 4, 5] as $score)
                    <label style="display:flex;align-items:center;gap:4px;cursor:pointer;"><input type="radio" name="rating" value="{{ $score }}" required> {{ __('client.tickets.feedback_score_'.$score) }}</label>
                    @endforeach
                </div>
            </fieldset>
            <div class="form-group">
                <label class="form-label" for="fb-comments">{{ __('client.tickets.feedback_comments') }}</label>
                <textarea id="fb-comments" name="comments" rows="3" maxlength="2000" class="form-control"></textarea>
            </div>
            <button type="submit" class="btn btn-primary btn-sm">{{ __('client.tickets.feedback_send') }}</button>
        </form>
        @endif
    </div>
</div>
@endif

{{-- Reply form --}}
@if(strtolower($ticket->status) !== 'closed')
<div class="pn-card mt-24">
    <div class="pn-card-header"><span class="pn-card-title">{{ __('client.tickets.post_reply') }}</span></div>
    <div class="pn-card-body">
        <form method="POST" action="{{ route("client.tickets.reply", $ticket) }}" enctype="multipart/form-data">
            @csrf
            @if($errors->any())
            <div class="pn-alert pn-alert-error">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                {{ $errors->first() }}
            </div>
            @endif
            <div class="form-group">
                <label class="form-label" for="message">{{ __('client.tickets.your_reply') }} <span class="req">*</span></label>
                <textarea id="message" name="message" rows="6" required class="form-control" placeholder="{{ __('client.tickets.reply_placeholder') }}"></textarea>
            </div>
            <div class="form-group">
                <label class="form-label">{{ __('client.tickets.attachment') }} <span style="font-weight:400;color:var(--muted)">({{ __('client.form.optional') }}, {{ __('client.tickets.max_10mb') }})</span></label>
                <input type="file" name="attachment" accept=".jpg,.png,.gif,.pdf,.doc,.docx,.txt,.zip" class="form-control" style="padding:6px 10px;">
            </div>
            <div class="flex gap-8" style="flex-wrap:wrap">
                <button type="submit" class="btn btn-primary">{{ __('client.tickets.post_reply_btn') }}</button>
                <a href="{{ route("client.tickets.index") }}" class="btn btn-outline">{{ __('client.tickets.back_to_tickets') }}</a>
            </div>
        </form>
        {{-- A separate form: the reply form cannot hold a second action. --}}
        <form method="POST" action="{{ route('client.tickets.close', $ticket) }}" style="margin-top:12px;">
            @csrf
            <button type="submit" class="btn btn-outline">{{ __('client.tickets.close_ticket') }}</button>
        </form>
    </div>
</div>
@else
<div class="pn-alert pn-alert-info mt-24">
    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
    {{ __('client.tickets.ticket_closed') }} <a href="{{ route("client.tickets.create") }}" class="link">{{ __('client.tickets.open_new_ticket') }}</a> {{ __('client.tickets.need_further_assistance') }}
</div>
@endif

@endsection
