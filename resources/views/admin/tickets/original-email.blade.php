{{-- An emailed message as it arrived, quote and all: the import kept only the new text (#627). --}}
@if($original)
<details class="ticket-original-email" style="margin-top:10px;">
    <summary style="cursor:pointer;font-size:12px;color:#777;">{{ __('admin.tickets.show_original_email') }}</summary>
    <div style="margin-top:8px;padding:10px 12px;background:#f9f9f9;border:1px solid #eee;border-radius:4px;font-size:12px;color:#555;">{!! nl2br(e($original)) !!}</div>
</details>
@endif
