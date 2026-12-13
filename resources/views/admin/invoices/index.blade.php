@extends("admin.layouts.app")
@section("title", __("admin.invoices.title"))
@section("content")

<div class="page-header">
    <h1>{{ __('admin.invoices.title') }}</h1>
    <div style="display:flex;gap:8px;align-items:center;">
    @if(auth('admin')->user()?->hasPermission('create_invoices'))
    {{-- The run the scheduler starts every morning, started now (#562). --}}
    <form method="POST" action="{{ route('admin.invoices.generate-due') }}" style="display:inline;" title="{{ __('admin.invoices.generate_due_hint') }}">
        @csrf
        <button type="submit" class="btn btn-default" onclick="return pnConfirm(event, @js(__('admin.invoices.generate_due_confirm_all')))">{{ __('admin.invoices.generate_due') }}</button>
    </form>
    @endif
    <a href="{{ route("admin.invoices.create") }}" class="btn btn-primary">
        <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
        {{ __('admin.invoices.create_invoice') }}
    </a>
    </div>
</div>

<!-- Status Filter Tabs -->
<div style="margin-bottom:16px;border-bottom:1px solid #ddd;display:flex;gap:0;flex-wrap:wrap;">
    @foreach([
        "all" => __('common.form.all'),
        "unpaid" => __('admin.invoices.filter_unpaid'),
        {{-- Was missing: an invoice moves here when the customer files a
             transfer notification, and it showed under no tab at all - an
             invoice waiting for approval must be in plain sight. --}}
        "payment_pending" => __('admin.invoices.filter_payment_pending'),
        "paid" => __('admin.invoices.filter_paid'),
        "overdue" => __('admin.invoices.filter_overdue'),
        "cancelled" => __('admin.invoices.filter_cancelled'),
        "draft" => __('admin.invoices.filter_draft'),
    ] + (\App\Support\AutoCharge::enabled()
        {{-- Not a status. The invoices whose automatic card payment was sent
             and whose outcome could not be established, which is where the
             dashboard count links to. Offered only where the shop collects by
             card: a tab for something that cannot happen is worse than no
             tab. --}}
        ? [\App\Http\Controllers\Admin\InvoiceController::CHARGE_REVIEW_FILTER => __('admin.invoices.filter_charge_review')]
        : []) as $val => $label)
    @php $isActive = (request("status","unpaid") === $val); @endphp
    <a href="{{ route("admin.invoices.index", ["status" => $val]) }}"
       style="display:inline-block;padding:8px 16px;font-size:13px;text-decoration:none;color:{{ $isActive ? "#1a4d80" : "#666" }};font-weight:{{ $isActive ? "700" : "400" }};border-bottom:{{ $isActive ? "3px solid #1a4d80" : "3px solid transparent" }};margin-bottom:-1px;">
        {{ $label }}
    </a>
    @endforeach
</div>

<!-- Table -->
<form id="bulk-form" method="POST" action="{{ route("admin.bulk.invoice-action") }}">
    @csrf
    <input type="hidden" name="action" id="bulk-action" value="">

    <div class="card">
        <div style="padding:10px 16px;border-bottom:1px solid #e5e7eb;display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
            <strong style="font-size:12px;color:#777;margin-right:6px;">{{ __('admin.invoices.bulk_actions') }}:</strong>
            <button type="submit" class="btn btn-success btn-sm" data-action="paid">{{ __('admin.invoices.mark_paid_btn') }}</button>
            <button type="submit" class="btn btn-danger btn-sm" data-action="cancel">{{ __('common.actions.cancel') }}</button>
            <button type="submit" class="btn btn-danger btn-sm" data-action="cancel_no_rebill" data-confirm="{{ __('admin.invoices.confirm_cancel_no_rebill_selected') }}">{{ __('admin.invoices.cancel_no_rebill') }}</button>
            <button type="submit" class="btn btn-default btn-sm" data-action="send">{{ __('admin.invoices.send') }}</button>
            <button type="submit" class="btn btn-warning btn-sm" data-action="remind">{{ __('admin.invoices.remind') }}</button>
            <button type="submit" class="btn btn-default btn-sm" data-action="merge" data-confirm="{{ __('admin.invoices.confirm_merge') }}">{{ __('admin.invoices.merge') }}</button>
            @if(request('status') === 'draft')
            <button type="submit" class="btn btn-primary btn-sm" data-action="publish" data-confirm="{{ __('admin.invoices.confirm_publish_selected') }}">{{ __('admin.invoices.publish') }}</button>
            <button type="submit" class="btn btn-danger btn-sm" data-action="delete_draft" data-confirm="{{ __('admin.invoices.confirm_delete_draft') }}">{{ __('admin.invoices.delete_draft') }}</button>
            @endif
        </div>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:30px;"><input type="checkbox" id="select-all"></th>
                    <x-sort-heading :sorting="$sorting" column="number" :label="__('common.table.invoice_num')" />
                    <x-sort-heading :sorting="$sorting" column="client" :label="__('common.table.client')" />
                    <x-sort-heading :sorting="$sorting" column="date" :label="__('common.table.date')" />
                    <x-sort-heading :sorting="$sorting" column="due_date" :label="__('common.table.due_date')" />
                    <x-sort-heading :sorting="$sorting" column="total" :label="__('common.table.total')" style="text-align:right;" />
                    <x-sort-heading :sorting="$sorting" column="status" :label="__('common.table.status')" />
                    <th>{{ __('common.table.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($invoices as $invoice)
                @php
                $badgeClass = match(strtolower($invoice->status ?? "")) {
                    "active", "paid"     => "badge-paid",
                    "pending", "payment_pending" => "badge-pending",
                    "unpaid"             => "badge-unpaid",
                    "overdue"            => "badge-overdue",
                    "suspended"          => "badge-suspended",
                    "terminated"         => "badge-terminated",
                    "cancelled"          => "badge-cancelled",
                    "fraud"              => "badge-fraud",
                    "draft"              => "badge-draft",
                    "refunded"           => "badge-refunded",
                    default              => "badge-cancelled",
                };
                $statusKey = strtolower($invoice->status ?? "");
                $statusLabel = $statusKey === "overdue"
                    ? __('common.status.unpaid') . '/' . __('common.status.overdue')
                    : (__('common.status.' . $statusKey) !== 'common.status.' . $statusKey
                        ? __('common.status.' . $statusKey)
                        : status_label($invoice->status ?? ""));
                $badgeStyle = $statusKey === "overdue"
                    ? "background:#fff3cd !important;color:#856404 !important;"
                    : "";
                @endphp
                <tr>
                    <td><input type="checkbox" name="invoice_ids[]" value="{{ $invoice->id }}" class="row-checkbox"></td>
                    <td><a href="{{ route("admin.invoices.show", $invoice) }}" style="color:#337ab7;text-decoration:none;font-family:monospace;">{{ filled($invoice->invoice_num) ? '#'.$invoice->invoice_num : __('admin.invoices.draft_number') }}</a></td>
                    <td>
                        @if($invoice->client)
                        <a href="{{ route("admin.clients.show", $invoice->client_id) }}" style="color:#337ab7;text-decoration:none;">{{ $invoice->client->full_name }}</a>
                        @else N/A @endif
                    </td>
                    <td style="color:#666;">{{ $invoice->date?->format(date_fmt()) ?? "-" }}</td>
                    <td style="color:#666;">{{ $invoice->due_date?->format(date_fmt()) ?? "-" }}</td>
                    <td style="text-align:right;font-weight:500;">{{ dual_money_fmt($invoice->total, $invoice) }}</td>
                    <td><span class="badge {{ $badgeClass }}" style="{{ $badgeStyle }}">{{ $statusLabel }}</span></td>
                    <td>
                        <a href="{{ route("admin.invoices.show", $invoice) }}" class="btn btn-default btn-xs">{{ __('common.actions.view') }}</a>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="8" style="text-align:center;padding:32px;color:#999;">{{ __('admin.invoices.no_invoices') }}</td>
                </tr>
                @endforelse
            </tbody>
        </table>
        <div style="padding:10px 16px;border-top:1px solid #e5e7eb;">
            {{ $invoices->withQueryString()->links() }}
        </div>
    </div>
</form>

<script>
document.getElementById('select-all').addEventListener('change', function () {
    document.querySelectorAll('.row-checkbox').forEach(function (cb) { cb.checked = this.checked; }, this);
});
document.querySelectorAll('#bulk-form button[data-action]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
        var selected = document.querySelectorAll('.row-checkbox:checked');
        if (selected.length === 0) {
            e.preventDefault();
            pnDialog.alert(@js(__('admin.invoices.select_none')), { icon: 'warning' });
            return;
        }
        document.getElementById('bulk-action').value = this.getAttribute('data-action');
        if (this.dataset.confirm) {
            return pnConfirm(e, this.dataset.confirm);
        }
    });
});
</script>

@endsection
