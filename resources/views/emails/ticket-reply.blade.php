<!DOCTYPE html>
<html><head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px;">
@if($replyAbove ?? false)
{{-- Above everything, so that a reply by email can be cut here (#627). --}}
<p style="color:#888;font-size:12px;">{{ __('email.ticket_reply.reply_above') }}</p>
@endif
<h2 style="color:#405189;">{{ $companyName }}</h2>

@if($toStaff ?? false)
<p>{{ __('email.ticket_reply.customer_replied') }}</p>
@else
<p>{{ __('email.common.greeting', ['name' => $ticket->client?->first_name ?? __('email.common.customer')]) }}</p>

<p>{{ __('email.ticket_reply.new_reply') }}</p>
@endif

<table style="width:100%;border-collapse:collapse;margin:20px 0;">
<tr><td style="padding:8px;border-bottom:1px solid #eee;"><strong>{{ __('email.ticket_reply.ticket_id') }}</strong></td><td style="padding:8px;border-bottom:1px solid #eee;">#{{ $ticket->tid ?? $ticket->id }}</td></tr>
<tr><td style="padding:8px;border-bottom:1px solid #eee;"><strong>{{ __('email.common.subject_label') }}</strong></td><td style="padding:8px;border-bottom:1px solid #eee;">{{ $ticket->title }}</td></tr>
<tr><td style="padding:8px;border-bottom:1px solid #eee;"><strong>{{ __('email.ticket_reply.reply_from') }}</strong></td><td style="padding:8px;border-bottom:1px solid #eee;">{{ ($isStaffReply ?? false) ? __('email.common.staff') : __('email.common.client') }}</td></tr>
</table>

<div style="background:#f8f9fa;padding:15px;border-radius:4px;margin:15px 0;">
<p style="margin:0;"><strong>{{ __('email.common.reply_label') }}:</strong></p>
<p style="margin:5px 0 0 0;">{{ $replyMessage }}</p>
</div>

@if($fileTooLarge ?? false)
<p>{{ __('email.ticket_reply.file_too_large') }}</p>
@endif

@if($toStaff ?? false)
@include('emails.partials.action', ['url' => route('admin.tickets.show', $ticket->id), 'label' => __('email.common.view_ticket')])
@else
<p>{{ __('email.ticket_reply.view_conversation') }}</p>

@include('emails.partials.action', ['url' => route('client.tickets.show', $ticket->id), 'label' => __('email.common.view_ticket')])
@endif

<p style="color:#888;font-size:12px;margin-top:30px;">{{ $companyName }}</p>
</body></html>