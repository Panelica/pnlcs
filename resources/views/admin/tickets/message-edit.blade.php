{{--
    A ticket message's edited mark, its earlier texts, and Edit / Remove for
    staff with edit_ticket_messages (#559).
    $message: the ticket (opening message) or a reply; $updateUrl; $removeUrl (null for the opening message).
--}}
@php $canEdit = auth('admin')->user()?->hasPermission('edit_ticket_messages'); @endphp
@if($message->edited_at)
<div class="ticket-message-edited" style="margin-top:8px;font-size:12px;color:#777;">
    {{ __('admin.tickets.message_edited_mark', ['time' => $message->edited_at->timezone(display_tz())->format(datetime_fmt()), 'admin' => $message->editor]) }}
    @if($message->revisions->isNotEmpty())
    <details style="margin-top:4px;">
        <summary style="cursor:pointer;">{{ __('admin.tickets.message_earlier_versions', ['count' => $message->revisions->count()]) }}</summary>
        @foreach($message->revisions as $revision)
        <div style="margin-top:6px;padding:6px 8px;background:#f7f7f7;border-radius:3px;">
            <div style="color:#999;margin-bottom:2px;">{{ __('admin.tickets.message_replaced_by', ['time' => $revision->created_at->timezone(display_tz())->format(datetime_fmt()), 'admin' => $revision->editor]) }}</div>
            <div style="color:#555;">{!! nl2br(e($revision->message)) !!}</div>
        </div>
        @endforeach
    </details>
    @endif
</div>
@endif
@if($canEdit)
<details class="ticket-message-actions" style="margin-top:8px;font-size:12px;">
    <summary style="cursor:pointer;color:#337ab7;">{{ __('admin.tickets.message_edit') }}</summary>
    <form method="POST" action="{{ $updateUrl }}" style="margin-top:6px;">
        @csrf @method('PUT')
        <textarea name="message" rows="4" required class="form-control">{{ $message->message }}</textarea>
        <div style="display:flex;gap:6px;margin-top:6px;">
            <button type="submit" class="btn btn-primary btn-xs">{{ __('common.actions.save') }}</button>
        </div>
        <p style="margin:6px 0 0;color:#777;">{{ __('admin.tickets.message_edit_hint') }}</p>
    </form>
    @if($removeUrl)
    <form method="POST" action="{{ $removeUrl }}" style="margin-top:6px;" onsubmit="return pnConfirm(event, @js(__('admin.tickets.message_remove_confirm')), {danger: true})">
        @csrf @method('DELETE')
        <button type="submit" class="btn btn-danger btn-xs">{{ __('admin.tickets.message_remove') }}</button>
    </form>
    @endif
</details>
@endif
