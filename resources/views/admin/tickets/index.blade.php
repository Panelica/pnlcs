@extends("admin.layouts.app")
@section("title", __("admin.tickets.title"))
@section("content")

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <h1>{{ __('admin.tickets.title') }}</h1>
    <div style="display:flex;gap:8px;align-items:center;">
        <select id="ticket-autorefresh" class="form-control" style="width:auto;padding:4px 8px;font-size:12px;" title="{{ __('admin.tickets.auto_refresh') }}">
            <option value="0">{{ __('admin.tickets.auto_refresh') }}: {{ __('admin.tickets.auto_refresh_off') }}</option>
            <option value="60">{{ __('admin.tickets.auto_refresh_1') }}</option>
            <option value="300">{{ __('admin.tickets.auto_refresh_5') }}</option>
            <option value="900">{{ __('admin.tickets.auto_refresh_15') }}</option>
        </select>
        <span id="ticket-autorefresh-status" style="font-size:11px;color:#777;white-space:nowrap;"></span>
        <a href="{{ route('admin.tickets.create') }}" class="btn btn-primary btn-sm">+ {{ __('admin.tickets.open_ticket') }}</a>
    </div>
</div>

<!-- Status Filter Tabs -->
<div style="margin-bottom:16px;border-bottom:1px solid #ddd;display:flex;gap:0;flex-wrap:wrap;">
    @foreach(["", "open", "answered", "customer-reply", "closed", "on hold"] as $val)
    @php
        $label = $val === "" ? __('common.form.all') : status_label($val);
        $isActive = (request("status", "") == $val);
    @endphp
    <a href="{{ route("admin.tickets.index", ["status" => $val]) }}"
       style="display:inline-block;padding:8px 16px;font-size:13px;text-decoration:none;color:{{ $isActive ? "#1a4d80" : "#666" }};font-weight:{{ $isActive ? "700" : "400" }};border-bottom:{{ $isActive ? "3px solid #1a4d80" : "3px solid transparent" }};margin-bottom:-1px;">
        {{ $label }}
    </a>
    @endforeach
    <a href="{{ request()->boolean('mine') ? route('admin.tickets.index', request()->except('mine', 'page')) : route('admin.tickets.index', array_merge(request()->except('page'), ['mine' => 1])) }}"
       style="margin-left:auto;align-self:center;font-size:12px;text-decoration:none;padding:4px 10px;border-radius:12px;border:1px solid {{ request()->boolean('mine') ? '#1a4d80' : '#ddd' }};color:{{ request()->boolean('mine') ? '#1a4d80' : '#666' }};">
        <i class="fas fa-user-check"></i> {{ __('admin.tickets.only_mine') }}
    </a>
    <a href="{{ request()->boolean('guests') ? route('admin.tickets.index', request()->except('guests', 'page')) : route('admin.tickets.index', array_merge(request()->except('page'), ['guests' => 1])) }}"
       style="margin-left:8px;align-self:center;font-size:12px;text-decoration:none;padding:4px 10px;border-radius:12px;border:1px solid {{ request()->boolean('guests') ? '#1a4d80' : '#ddd' }};color:{{ request()->boolean('guests') ? '#1a4d80' : '#666' }};">
        <i class="fas fa-user-slash"></i> {{ __('admin.tickets.only_guests') }}
    </a>
</div>

@php $canDelete = auth('admin')->user()?->hasPermission('manage_tickets'); @endphp

<!-- Table -->
<form id="ticket-bulk-form" method="POST" action="{{ route('admin.tickets.bulk-delete') }}">
@csrf
<div class="card">
    @if($canDelete)
    <div style="padding:10px 16px;border-bottom:1px solid #e5e7eb;display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
        <strong style="font-size:12px;color:#777;margin-right:6px;">{{ __('admin.invoices.bulk_actions') }}:</strong>
        <button type="submit" class="btn btn-danger btn-sm" id="ticket-bulk-delete"><i class="fas fa-trash"></i> {{ __('admin.tickets.bulk_delete') }}</button>
        <button type="submit" class="btn btn-warning btn-sm" id="ticket-bulk-close" formaction="{{ route('admin.tickets.bulk-close') }}"><i class="fas fa-check-double"></i> {{ __('admin.tickets.bulk_close') }}</button>
    </div>
    @endif
    <table class="data-table">
        <thead>
            <tr>
                @if($canDelete)<th style="width:30px;"><input type="checkbox" id="ticket-select-all"></th>@endif
                <th>{{ __('admin.tickets.ticket_num') }}</th>
                <x-sort-heading :sorting="$sorting" column="department" :label="__('common.table.department')" />
                <x-sort-heading :sorting="$sorting" column="subject" :label="__('common.table.subject')" />
                <th>{{ __('common.table.client') }}</th>
                <x-sort-heading :sorting="$sorting" column="priority" :label="__('common.table.priority')" />
                <x-sort-heading :sorting="$sorting" column="status" :label="__('common.table.status')" />
                <x-sort-heading :sorting="$sorting" column="last_reply" :label="__('common.table.last_reply')" />
            </tr>
        </thead>
        <tbody>
            @forelse($tickets as $ticket)
            @php
            $statusBadge = match(strtolower($ticket->status ?? "")) {
                "open"            => "badge-open",
                "answered"        => "badge-answered",
                "customer-reply"  => "badge-customer-reply",
                "closed"          => "badge-terminated",
                "on hold"         => "badge-suspended",
                "in progress"     => "badge-pending",
                default           => "badge-cancelled",
            };
            $priorityBadge = match(strtolower($ticket->priority ?? "")) {
                "high", "critical" => "badge-terminated",
                "medium"           => "badge-pending",
                "low"              => "badge-active",
                default            => "badge-cancelled",
            };
            @endphp
            <tr>
                @if($canDelete)<td><input type="checkbox" name="ticket_ids[]" value="{{ $ticket->id }}" class="ticket-row-checkbox"></td>@endif
                <td><a href="{{ route("admin.tickets.show", $ticket) }}" style="color:#337ab7;text-decoration:none;font-family:monospace;">#{{ $ticket->tid }}</a></td>
                <td style="color:#666;">{{ $ticket->department->name ?? "N/A" }}</td>
                <td><a href="{{ route("admin.tickets.show", $ticket) }}" style="color:#337ab7;text-decoration:none;font-weight:500;">{{ Str::limit($ticket->title, 55) }}</a></td>
                <td>{{ $ticket->client?->full_name ?? $ticket->name ?? $ticket->email }}@if(! $ticket->client_id) <span class="badge badge-cancelled" style="font-size:10px;">{{ __('admin.tickets.guest') }}</span>@endif</td>
                <td><span class="badge {{ $priorityBadge }}">{{ Lang::has('admin.tickets.priority_'.strtolower((string) $ticket->priority)) ? __('admin.tickets.priority_'.strtolower((string) $ticket->priority)) : ucfirst((string) $ticket->priority) }}</span></td>
                <td><span class="badge {{ $statusBadge }}">{{ status_label($ticket->status ?? "") }}</span></td>
                <td style="color:#666;font-size:12px;">{{ $ticket->last_reply?->diffForHumans() ?? "-" }}</td>
            </tr>
            @empty
            <tr>
                <td colspan="{{ $canDelete ? 8 : 7 }}" style="text-align:center;padding:32px;color:#999;">{{ __('admin.tickets.no_tickets') }}</td>
            </tr>
            @endforelse
        </tbody>
    </table>
    <div style="padding:10px 16px;border-top:1px solid #e5e7eb;">
        {{ $tickets->withQueryString()->links() }}
    </div>
</div>
</form>

@if($canDelete)
<script>
document.getElementById('ticket-select-all').addEventListener('change', function () {
    document.querySelectorAll('.ticket-row-checkbox').forEach(function (cb) { cb.checked = this.checked; }, this);
});
// Both bulk buttons share the none-selected guard and a count confirm; each
// submits to its own endpoint via formaction.
function wireBulkButton(id, confirmText, opts) {
    document.getElementById(id).addEventListener('click', function (e) {
        var count = document.querySelectorAll('.ticket-row-checkbox:checked').length;
        if (count === 0) {
            e.preventDefault();
            pnDialog.alert(@js(__('admin.tickets.select_none')), { icon: 'warning' });
            return;
        }
        return pnConfirm(e, confirmText.replace(':count', count), opts);
    });
}
wireBulkButton('ticket-bulk-close', @js(__('admin.tickets.bulk_close_confirm')), {});
wireBulkButton('ticket-bulk-delete', @js(__('admin.tickets.bulk_delete_confirm')), { danger: true });
</script>
@endif

@endsection

@push('scripts')
<script>
// Auto-refresh for the ticket list: reload the page on a timer. The choice
// is remembered (cookie fallback for browsers that refuse localStorage), the
// countdown beside the picker shows it working, and a ticked bulk selection
// is put through sessionStorage so the part of it still on the reloaded page
// is re-ticked. Rows the reload moved to another page lose their tick.
(function () {
    var sel = document.getElementById('ticket-autorefresh');
    if (! sel) return;
    var KEY = 'pn_tickets_autorefresh';
    var status = document.getElementById('ticket-autorefresh-status');
    var timer = null, left = 0;

    function readSetting() {
        try { var v = localStorage.getItem(KEY); if (v) return v; } catch (e) {}
        var m = document.cookie.match(/(?:^|;\s*)pn_tickets_autorefresh=(\d+)/);
        return m ? m[1] : '0';
    }
    function writeSetting(v) {
        try { localStorage.setItem(KEY, v); } catch (e) {}
        try { document.cookie = KEY + '=' + v + ';path=/;max-age=31536000;SameSite=Lax'; } catch (e) {}
    }
    function paint() {
        if (! status) return;
        status.textContent = parseInt(sel.value, 10) > 0 ? ('\u00b7 ' + left + 's') : '';
    }
    function stop() { if (timer) { clearTimeout(timer); timer = null; } }
    function tick() {
        paint();
        if (--left <= 0) {
            var ids = Array.prototype.map.call(
                document.querySelectorAll('.ticket-row-checkbox:checked'),
                function (cb) { return cb.value; }
            );
            try { sessionStorage.setItem('pn_tickets_bulk_selection', JSON.stringify(ids)); } catch (e) {}
            location.reload();
            return;
        }
        timer = setTimeout(tick, 1000);
    }
    function start() {
        stop();
        var secs = parseInt(sel.value, 10);
        if (secs > 0) { left = secs; tick(); } else { paint(); }
    }
    // A timer-driven reload stashed the ticked ids; re-tick the rows this page
    // still renders, once.
    try {
        var picked = sessionStorage.getItem('pn_tickets_bulk_selection');
        if (picked) {
            sessionStorage.removeItem('pn_tickets_bulk_selection');
            JSON.parse(picked).forEach(function (id) {
                var cb = document.querySelector('.ticket-row-checkbox[value="' + id + '"]');
                if (cb) cb.checked = true;
            });
        }
    } catch (e) {}
    sel.addEventListener('change', function () { writeSetting(sel.value); start(); });
    var saved = readSetting();
    if (sel.querySelector('option[value="' + saved + '"]')) sel.value = saved;
    start();
})();
</script>
@endpush
