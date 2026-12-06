@extends('admin.layouts.app')
@section('title', __('admin.orders.order_hash') . $order->order_num)
@section('content')

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <h1>{{ __('admin.search.order_title', ['num' => $order->order_num]) }} <span class="badge-{{ strtolower($order->status) }}" style="font-size:14px;vertical-align:middle;">{{ status_label($order->status) }}</span></h1>
    <a href="{{ route('admin.orders.index') }}" class="btn btn-default btn-sm">&larr; {{ __('admin.orders.back') }}</a>
</div>
@php $refundDue = $order->refundDue(); @endphp
@if($refundDue > 0.009)
{{-- Cancelled after it was paid: the invoice stays paid until staff refund it. --}}
<div class="alert alert-warning" role="alert" style="margin-bottom:15px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
    <span>{{ __('admin.orders.refund_due', ['amount' => money_fmt($refundDue), 'invoice' => $order->invoice->invoice_num ?: '#'.$order->invoice->id]) }}</span>
    <a href="{{ route('admin.invoices.show', $order->invoice) }}" class="btn btn-warning btn-sm" style="white-space:nowrap;">{{ __('admin.orders.refund_due_open') }}</a>
</div>
@endif
<div style="display:grid;grid-template-columns:2fr 1fr;gap:15px;">

    {{-- Left column --}}
    <div>
        <div class="panel" style="margin-bottom:15px;">
            <div class="panel-heading panel-primary">{{ __('admin.orders.order_details') }}</div>
            <div class="panel-body">
                <table style="width:100%;font-size:13px;border-collapse:collapse;">
                    <tr><td style="padding:5px 0;color:#777;width:35%;">{{ __('admin.orders.order_number') }}</td><td style="padding:5px 0;font-family:monospace;font-weight:600;">{{ $order->order_num }}</td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.orders.date') }}</td><td style="padding:5px 0;">{{ $order->date?->format(date_fmt()) }}</td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.orders.amount') }}</td><td style="padding:5px 0;font-weight:700;font-size:15px;">{{ money_fmt($order->amount) }}</td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.orders.payment_method_label') }}</td><td style="padding:5px 0;">{{ $order->payment_method ? payment_method_label((string) $order->payment_method) : '—' }}</td></tr>
                    @if($order->promo_code)
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.orders.promo_code_label') }}</td><td style="padding:5px 0;"><span style="background:#fcf8e3;color:#8a6d3b;padding:2px 6px;border-radius:3px;font-family:monospace;font-size:12px;">{{ $order->promo_code }}</span></td></tr>
                    @endif
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.orders.ip_address') }}</td><td style="padding:5px 0;font-family:monospace;font-size:12px;color:#777;">{{ $order->ip_address }}</td></tr>
                </table>
            </div>
        </div>

        @if($order->services->count() > 0)
        <div class="card" style="margin-bottom:15px;">
            <div class="card-header"><strong>{{ __('admin.orders.services_header') }} ({{ $order->services->count() }})</strong></div>
            {{-- Accepting an order queues the setup (ProvisionOrderedService),
                 so its services show as Pending for a while. Say so, and
                 reload until they are done, instead of leaving staff to guess
                 whether anything is happening. Only for the first 15 minutes
                 after the order was accepted: past that the setup is not
                 simply still running, and an endless reload would keep
                 clearing the domain form below. --}}
            @php($orderSettingUp = strtolower($order->status) === 'active'
                && $order->updated_at?->gt(now()->subMinutes(15))
                && $order->services->contains(fn ($s) => strtolower($s->status) === 'pending' && $s->product?->server_type))
            @if($orderSettingUp)
            <div class="alert alert-info" style="margin:0 0 12px">
                {{ __('admin.orders.setting_up_notice') }}
            </div>
            <script>
            (function () {
                // Do not reload over a field somebody is filling in: the row of
                // a refused service carries the domain form staff need.
                var edited = false;
                document.addEventListener('input', function () { edited = true; }, true);
                setTimeout(function () {
                    var el = document.activeElement;
                    var busy = el && ['INPUT', 'SELECT', 'TEXTAREA'].indexOf(el.tagName) !== -1;
                    if (!edited && !busy) { location.reload(); }
                }, 10000);
            })();
            </script>
            @endif
            <table class="data-table">
                <thead><tr><th>{{ __('common.table.product') }}</th><th>{{ __('common.table.domain') }}</th><th>{{ __('admin.orders.billing') }}</th><th style="text-align:right;">{{ __('common.table.amount') }}</th><th>{{ __('common.table.status') }}</th></tr></thead>
                <tbody>
                @foreach($order->services as $svc)
                <tr>
                    <td><a href="{{ route('admin.services.show', $svc) }}" style="color:#337ab7;">{{ $svc->product?->name ?? 'N/A' }}</a></td>
                    <td style="font-family:monospace;font-size:12px;">
                        @if(strtolower($svc->status) === 'pending' && empty($svc->username))
                        <form method="POST" action="{{ route('admin.orders.service-domain', [$order, $svc]) }}" style="display:flex;gap:4px;align-items:center;">
                            @csrf @method('PUT')
                            <input type="text" name="domain" value="{{ $svc->domain }}" class="form-control" style="height:26px;font-size:12px;padding:2px 6px;max-width:180px;" placeholder="domain.com">
                            <button type="submit" class="btn btn-default btn-xs">{{ __('common.actions.save') }}</button>
                        </form>
                        @else
                        {{ $svc->domain ?? '—' }}
                        @endif
                    </td>
                    <td>{{ cycle_label($svc->billing_cycle) }}</td>
                    <td style="text-align:right;font-family:monospace;">{{ money_fmt($svc->amount) }}</td>
                    <td><span class="badge-{{ strtolower($svc->status) }}">{{ status_label($svc->status) }}</span></td>
                </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif

        @if($order->domains->count() > 0)
        <div class="card" style="margin-bottom:15px;">
            <div class="card-header"><strong>{{ __('admin.orders.domains_header') }} ({{ $order->domains->count() }})</strong></div>
            <table class="data-table">
                <thead><tr><th>{{ __('common.table.domain') }}</th><th>{{ __('common.table.type') }}</th><th>{{ __('admin.orders.expiry') }}</th><th>{{ __('common.table.status') }}</th></tr></thead>
                <tbody>
                @foreach($order->domains as $dom)
                <tr>
                    <td style="font-family:monospace;font-weight:600;">{{ $dom->domain }}</td>
                    <td style="text-transform:capitalize;">{{ $dom->type }}</td>
                    <td>{{ $dom->expiry_date?->format(date_fmt()) ?? '—' }}</td>
                    <td><span class="badge-{{ strtolower($dom->status) }}">{{ status_label($dom->status) }}</span></td>
                </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif

        @if($order->addons->count() > 0)
        <div class="card" style="margin-bottom:15px;">
            <div class="card-header"><strong>{{ __('admin.orders.addons_header') }} ({{ $order->addons->count() }})</strong></div>
            <table class="data-table">
                <thead><tr><th>{{ __('common.table.name') }}</th><th>{{ __('admin.orders.service') }}</th><th style="text-align:right;">{{ __('common.table.amount') }}</th><th>{{ __('common.table.billing_cycle') }}</th><th>{{ __('client.services.next_due_date') }}</th><th>{{ __('common.table.status') }}</th></tr></thead>
                <tbody>
                @foreach($order->addons as $addon)
                <tr>
                    <td>{{ $addon->label() }}@if($addon->addon?->description)<br><small style="color:#777;">{{ \Illuminate\Support\Str::limit($addon->addon->description, 80) }}</small>@endif</td>
                    <td>@if($addon->service)<a href="{{ route('admin.services.show', $addon->service) }}" style="color:#337ab7;">{{ $addon->service->domain ?: '#'.$addon->service->id }}</a>@else &mdash; @endif</td>
                    <td style="text-align:right;">{{ number_format((float) $addon->amount, 2) }}</td>
                    <td>{{ cycle_label($addon->billing_cycle) }}</td>
                    <td>{{ $addon->next_due_date?->format(date_fmt()) ?? '—' }}</td>
                    <td><span class="badge-{{ strtolower($addon->status) }}">{{ status_label($addon->status) }}</span></td>
                </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif

        @if(strtolower($order->status) === 'fraud' && $order->fraud_output)
        <div style="padding:12px 15px;background:#f2dede;border:1px solid #ebccd1;border-radius:4px;margin-bottom:15px;">
            <strong style="color:#a94442;">{{ __('admin.orders.fraud_info') }}</strong>
            <p style="margin:6px 0 0;font-size:13px;color:#a94442;">{{ $order->fraud_output }}</p>
        </div>
        @endif

        @if($order->notes)
        <div class="card">
            <div class="card-header"><strong>{{ __('admin.orders.notes') }}</strong></div>
            <div class="card-body" style="font-size:13px;white-space:pre-wrap;color:#555;">{{ $order->notes }}</div>
        </div>
        @endif
    </div>

    {{-- Right column --}}
    <div>
        @if($order->client)
        <div class="panel" style="margin-bottom:15px;">
            <div class="panel-heading panel-primary">{{ __('admin.orders.client_info') }}</div>
            <div class="panel-body">
                <table style="width:100%;font-size:13px;border-collapse:collapse;">
                    <tr><td style="padding:4px 0;color:#777;width:35%;">{{ __('admin.orders.name') }}</td><td style="padding:4px 0;"><a href="{{ $order->client ? route("admin.clients.show", $order->client) : "#" }}" style="color:#337ab7;font-weight:600;">{{ $order->client?->display_name ?? "Deleted Client" }}</a></td></tr>
                    <tr><td style="padding:4px 0;color:#777;">{{ __('admin.orders.email') }}</td><td style="padding:4px 0;">{{ $order->client?->email ?? "-" }}</td></tr>
                    @if($order->client?->company_name)
                    <tr><td style="padding:4px 0;color:#777;">{{ __('admin.orders.company') }}</td><td style="padding:4px 0;">{{ $order->client?->company_name }}</td></tr>
                    @endif
                </table>
            </div>
        </div>
        @endif

        <div class="panel">
            <div class="panel-heading panel-primary">{{ __('admin.orders.actions') }}</div>
            <div class="panel-body" style="display:flex;flex-direction:column;gap:6px;">
                @if(in_array(strtolower($order->status), ['cancelled', 'fraud']))
                <form method="POST" action="{{ route('admin.orders.reopen', $order) }}">
                    @csrf
                    <button type="submit" class="btn btn-default btn-sm" style="width:100%;">{{ __('admin.orders.set_pending') }}</button>
                </form>
                @endif

                @if(strtolower($order->status) === 'pending')
                <form method="POST" action="{{ route('admin.orders.accept', $order) }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm" style="width:100%;">{{ __('admin.orders.accept_order') }}</button>
                </form>
                @endif

                @if(! in_array(strtolower($order->status), ['cancelled', 'fraud']))
                <form method="POST" action="{{ route('admin.orders.cancel', $order) }}" onsubmit="return pnConfirm(event, @js(__('admin.orders.confirm_cancel')))">
                    @csrf
                    <button type="submit" class="btn btn-warning btn-sm" style="width:100%;">{{ __('admin.orders.cancel_order') }}</button>
                </form>
                @endif

                @if(strtolower($order->status) !== 'fraud')
                <form method="POST" action="{{ route('admin.orders.fraud', $order) }}" onsubmit="return pnConfirm(event, @js(__('admin.orders.confirm_fraud')))">
                    @csrf
                    <button type="submit" class="btn btn-danger btn-sm" style="width:100%;">{{ __('common.actions.mark_fraud') }}</button>
                </form>
                @endif

                @if(in_array(strtolower($order->status), ['cancelled', 'fraud', 'pending']))
                <form method="POST" action="{{ route('admin.orders.delete', $order) }}" onsubmit="return pnConfirm(event, @js(__('admin.orders.confirm_delete')))">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-default btn-sm" style="width:100%;color:#d9534f;">{{ __('admin.orders.delete_order') }}</button>
                </form>
                @endif

                @if($order->invoice)
                <a href="{{ route('admin.invoices.show', $order->invoice) }}" class="btn btn-default btn-sm" style="width:100%;text-align:center;">
                    {{ __('admin.orders.view_invoice') }} #{{ $order->invoice->invoice_num }}
                </a>
                @endif
            </div>
        </div>
    </div>
</div>

@endsection
