@extends('admin.layouts.app')
@section('title', ($service->product?->name ?? 'Service') . ($service->domain ? ' - ' . $service->domain : ''))
@section('content')
@php
    $serviceStatusKey = strtolower((string) $service->status);
    $serviceStatusIcon = [
        'active' => 'fa-check-circle',
        'suspended' => 'fa-pause-circle',
        'terminated' => 'fa-stop-circle',
        'pending' => 'fa-hourglass-half',
        'cancelled' => 'fa-times-circle',
        'fraud' => 'fa-exclamation-triangle',
        'completed' => 'fa-flag-checkered',
    ][$serviceStatusKey] ?? 'fa-circle';
    $serviceStatusLabel = \Illuminate\Support\Facades\Lang::has('admin.services.status_'.$serviceStatusKey)
        ? __('admin.services.status_'.$serviceStatusKey)
        : status_label($service->status);
@endphp
<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <h1>
        {{ $service->product?->name ?? 'Service #'.$service->id }}
        @if($service->domain) &mdash; <span style="font-family:monospace;font-size:18px;">{{ $service->domain }}</span>@endif
        <span class="badge-{{ $serviceStatusKey }}" style="font-size:13px;vertical-align:middle;margin-left:8px;display:inline-flex;align-items:center;gap:6px;">
            <i class="fas {{ $serviceStatusIcon }}" aria-hidden="true"></i>{{ $serviceStatusLabel }}
        </span>
    </h1>
    <a href="{{ $service->client_id ? route('admin.clients.show', ['client' => $service->client_id, 'tab' => 'services']) : route('admin.services.index') }}" class="btn btn-default btn-sm"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('admin.services.back') }}</a>
</div>

@if($decision = session('server_decision'))
@php
    $decisionStatus = (string) ($decision['status'] ?? '');
    $decisionDelete = ($decision['action'] ?? '') === 'delete';
    $decisionServer = $service->server?->name ?: ($service->server?->hostname ?: __('admin.services.server_decision_the_server'));
@endphp
{{-- Closing the record while its account is still on the server (#212). --}}
<div class="card" id="server-decision" style="margin-bottom:15px;border:2px solid #d9534f;">
    <div class="card-header" style="background:#fdf2f2;"><strong style="color:#a12a1f;">{{ __('admin.services.server_decision_title', ['server' => $decisionServer]) }}</strong></div>
    <div class="card-body">
        <p style="margin:0 0 6px;font-size:14px;">
            @if(($decision['state'] ?? '') === 'unknown')
                {{ __('admin.services.server_decision_unknown', ['server' => $decisionServer]) }}
            @else
                {{ __('admin.services.server_decision_live', ['account' => $service->username ?: '-', 'domain' => $service->domain ?: '-', 'server' => $decisionServer]) }}
            @endif
        </p>
        <p style="margin:0 0 14px;font-size:13px;color:#666;">{{ $decisionDelete ? __('admin.services.server_decision_delete_why') : __('admin.services.server_decision_status_why', ['status' => status_label($decisionStatus)]) }}</p>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <form method="POST" action="{{ $decisionDelete ? route('admin.services.destroy', $service) : route('admin.services.status', $service) }}">
                @csrf @method($decisionDelete ? 'DELETE' : 'PUT')
                @unless($decisionDelete)<input type="hidden" name="status" value="{{ $decisionStatus }}">@endunless
                <input type="hidden" name="server" value="terminate">
                <button type="submit" class="btn btn-danger btn-sm" autofocus>{{ $decisionDelete ? __('admin.services.decision_terminate_delete') : __('admin.services.decision_terminate_status', ['status' => status_label($decisionStatus)]) }}</button>
            </form>
            <form method="POST" action="{{ $decisionDelete ? route('admin.services.destroy', $service) : route('admin.services.status', $service) }}">
                @csrf @method($decisionDelete ? 'DELETE' : 'PUT')
                @unless($decisionDelete)<input type="hidden" name="status" value="{{ $decisionStatus }}">@endunless
                <input type="hidden" name="server" value="keep">
                <button type="submit" class="btn btn-default btn-sm">{{ $decisionDelete ? __('admin.services.decision_keep_delete') : __('admin.services.decision_keep_status', ['status' => status_label($decisionStatus)]) }}</button>
            </form>
            <a href="{{ route('admin.services.show', $service) }}" class="btn btn-link btn-sm">{{ __('admin.services.decision_cancel') }}</a>
        </div>
    </div>
</div>
@endif

<div class="card" style="margin-bottom:15px;border:1px solid #e3e7ed;box-shadow:0 1px 2px rgba(0,0,0,.04);">
    <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
        <strong><i class="fas fa-sliders-h" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.services.manage_status') }}</strong>
        <span class="badge-{{ $serviceStatusKey }}" style="display:inline-flex;align-items:center;gap:6px;font-size:12px;">
            <i class="fas {{ $serviceStatusIcon }}" aria-hidden="true"></i>{{ $serviceStatusLabel }}
        </span>
    </div>
    <div class="card-body">
        <p style="margin:0 0 12px;font-size:12.5px;color:#777;">{{ __('admin.services.manage_status_hint', ['actions' => __('admin.services.module_actions')]) }}</p>
        @php
            $statusBtns = ['active', 'suspended', 'terminated', 'pending', 'cancelled'];
            $statusIcons = [
                'active' => 'fa-check-circle',
                'suspended' => 'fa-pause-circle',
                'terminated' => 'fa-stop-circle',
                'pending' => 'fa-hourglass-half',
                'cancelled' => 'fa-times-circle',
            ];
            $statusColors = ['active' => 'success', 'suspended' => 'warning', 'terminated' => 'danger', 'pending' => 'info', 'cancelled' => 'info'];
        @endphp
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            @foreach($statusBtns as $btn)
            <form method="POST" action="{{ route('admin.services.status', $service) }}" style="display:inline-block;text-align:center;" onsubmit="return pnConfirm(event, @js(__('admin.services.confirm_status', ['status' => __('admin.services.status_'.$btn)])))">
                @csrf @method('PUT')
                <input type="hidden" name="status" value="{{ $btn }}">
                <button type="submit" class="btn btn-{{ $service->status === $btn ? 'default' : $statusColors[$btn] }} btn-sm" @if($service->status === $btn) disabled aria-current="true" @endif title="{{ __('admin.services.status_'.$btn) }}">
                    <i class="fas {{ $statusIcons[$btn] }}" aria-hidden="true"></i> {{ __('admin.services.status_'.$btn) }}
                </button>
            </form>
            @endforeach
            <span style="width:1px;height:34px;background:#e1e4e8;display:inline-block;margin:0 8px;" aria-hidden="true"></span>
            <form method="POST" action="{{ route('admin.services.destroy', $service) }}" style="display:inline-block;text-align:center;" onsubmit="return pnConfirm(event, @js(__('admin.services.confirm_delete')))">
                @csrf @method('DELETE')
                <button type="submit" class="btn btn-danger btn-sm" title="{{ __('admin.services.delete') }}">
                    <i class="fas fa-trash-alt" aria-hidden="true"></i> {{ __('admin.services.delete') }}
                </button>
            </form>
        </div>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:15px;margin-bottom:15px;">

    <div class="panel">
        <div class="panel-heading panel-primary"><i class="fas fa-info-circle" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.services.service_info') }}</div>
        <div class="panel-body">
            <table style="width:100%;font-size:13px;border-collapse:collapse;">
                <tr><td style="padding:5px 0;color:#777;width:40%;">{{ __('admin.services.product') }}</td><td style="padding:5px 0;font-weight:600;">{{ $service->product?->name ?? 'N/A' }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.domain') }}</td><td style="padding:5px 0;font-family:monospace;font-size:12px;">{{ $service->domain ?? '-' }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.username') }}</td><td style="padding:5px 0;font-family:monospace;">{{ $service->username ?? '-' }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.client') }}</td><td style="padding:5px 0;"><a href="{{ route('admin.clients.show', $service->client_id) }}" style="color:#337ab7;">{{ $service->client->full_name ?? 'N/A' }}</a></td></tr>
                @if($service->order_id)
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.order') }}</td><td style="padding:5px 0;"><a href="{{ route('admin.orders.show', $service->order_id) }}" style="color:#337ab7;">#{{ $service->order_id }}</a></td></tr>
                @endif
            </table>
        </div>
    </div>

    <div class="panel">
        <div class="panel-heading panel-primary"><i class="fas fa-server" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.services.server_module') }}</div>
        <div class="panel-body">
            <table style="width:100%;font-size:13px;border-collapse:collapse;">
                <tr><td style="padding:5px 0;color:#777;width:40%;">{{ __('admin.services.server') }}</td><td style="padding:5px 0;font-weight:600;">{{ $service->server->name ?? __('admin.services.none_assigned') }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.module') }}</td><td style="padding:5px 0;">{{ $service->product?->server_type ?: ($service->product?->ssl_module ?: __('admin.services.none_label')) }}</td></tr>
                @if($service->suspension_date)
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.suspended') }}</td><td style="padding:5px 0;color:#d9534f;">{{ $service->suspension_date->format(date_fmt()) }}</td></tr>
                @endif
                @if($service->suspension_reason)
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.reason') }}</td><td style="padding:5px 0;color:#777;">{{ $service->suspension_reason }}</td></tr>
                @endif
                @if($service->termination_date)
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.terminated') }}</td><td style="padding:5px 0;color:#d9534f;">{{ $service->termination_date->format(date_fmt()) }}</td></tr>
                @endif
            </table>
        </div>
    </div>

    <div class="panel">
        <div class="panel-heading panel-primary"><i class="fas fa-file-invoice-dollar" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.services.billing') }}</div>
        <div class="panel-body">
            <table style="width:100%;font-size:13px;border-collapse:collapse;">
                <tr><td style="padding:5px 0;color:#777;width:45%;">{{ __('admin.services.amount') }}</td><td style="padding:5px 0;font-weight:700;font-size:15px;">{{ money_fmt($service->amount) }}<span style="font-size:11px;font-weight:400;color:#999;">/{{ cycle_label($service->billing_cycle) }}</span></td></tr>
                @php
                    $recurringTotal = $service->recurringTotalWithAddons();
                @endphp
                @if($recurringTotal > (float) $service->amount + 0.009)
                <tr><td style="padding:5px 0;color:#777;width:45%;">{{ __('admin.services.total_with_addons') }}</td><td style="padding:5px 0;font-weight:700;font-size:15px;">{{ money_fmt($recurringTotal) }}<span style="font-size:11px;font-weight:400;color:#999;">/{{ cycle_label($service->billing_cycle) }}</span></td></tr>
                @endif
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.first_payment') }}</td><td style="padding:5px 0;">{{ money_fmt($service->first_payment_amount) }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.registered') }}</td><td style="padding:5px 0;">{{ $service->registration_date?->format(date_fmt()) ?? '-' }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.next_due') }}</td><td style="padding:5px 0;">
                    <form method="POST" action="{{ route('admin.services.next-due', $service) }}" style="display:flex;gap:4px;align-items:center;">
                        @csrf @method('PUT')
                        <input type="date" name="next_due_date" value="{{ $service->next_due_date?->format('Y-m-d') ?? '' }}" class="form-control" style="width:145px;font-size:12px;padding:2px 6px;{{ $service->next_due_date?->isPast() ? 'border-color:#d9534f;' : '' }}" {{ $service->status === 'terminated' ? 'disabled' : '' }}>
                        @if($service->status !== 'terminated')
                        <button type="submit" class="btn btn-primary btn-xs">{{ __('admin.services.save') }}</button>
                        @endif
                    </form>
                </td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.services.payment') }}</td><td style="padding:5px 0;">{{ $service->payment_method ? payment_method_label((string) $service->payment_method) : '-' }}</td></tr>
            </table>
        </div>
    </div>
</div>

{{-- Edit the service's record. --}}
<details class="card" style="margin-bottom:15px;" @if($errors->any()) open @endif>
    <summary class="card-header" style="cursor:pointer;"><strong><i class="fas fa-edit" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.services.edit_service') }}</strong></summary>
    <div class="card-body">
        <form method="POST" action="{{ route('admin.services.update', $service) }}">
            @csrf @method('PUT')
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;font-size:13px;">
                <label>{{ __('admin.services.product') }}
                    <select name="product_id" class="form-control">
                        @foreach($products as $p)
                        <option value="{{ $p->id }}" @selected((int) old('product_id', $service->product_id) === $p->id)>{{ $p->name }}</option>
                        @endforeach
                    </select>
                    <small style="color:#777;">{{ __('admin.services.product_hint') }}</small></label>
                <label>{{ __('admin.services.domain') }}
                    <input type="text" name="domain" value="{{ old('domain', $service->domain) }}" class="form-control"></label>
                <label>{{ __('admin.services.username') }}
                    <input type="text" name="username" value="{{ old('username', $service->username) }}" class="form-control"></label>
                <label>{{ __('admin.services.billing_cycle') }}
                    <select name="billing_cycle" class="form-control">
                        @foreach($cycles as $cycle)
                        <option value="{{ $cycle }}" @selected(old('billing_cycle', $service->billing_cycle) === $cycle)>{{ $cycle }}</option>
                        @endforeach
                    </select></label>
                <label>{{ __('admin.services.recurring_amount') }}
                    <input type="number" step="0.01" min="0" name="amount" value="{{ old('amount', $service->amount) }}" class="form-control"></label>
                <label>{{ __('admin.services.no_suspend_until') }}
                    <input type="date" name="override_auto_suspend_date" value="{{ old('override_auto_suspend_date', $service->override_auto_suspend_date ? \Illuminate\Support\Carbon::parse($service->override_auto_suspend_date)->format('Y-m-d') : '') }}" class="form-control">
                    <small style="color:#777;">{{ __('admin.services.no_suspend_hint') }}</small></label>
                @if($payMethods->isNotEmpty() || $service->pay_method_id)
                <label>{{ __('admin.services.pay_method') }}
                    <select name="pay_method_id" class="form-control">
                        <option value="">{{ __('admin.services.pay_method_default') }}</option>
                        @if($service->pay_method_id && ! $payMethods->contains('id', $service->pay_method_id) && $service->payMethod)
                        <option value="{{ $service->pay_method_id }}" selected>{{ $service->payMethod->label() }} ({{ __('admin.services.pay_method_needs_update') }})</option>
                        @endif
                        @foreach($payMethods as $card)
                        <option value="{{ $card->id }}" @selected((int) old('pay_method_id', $service->pay_method_id) === $card->id)>{{ $card->label() }}</option>
                        @endforeach
                    </select>
                    <small style="color:#777;">{{ __('admin.services.pay_method_hint') }}</small></label>
                @endif
            </div>
            <label style="display:block;margin-top:12px;font-size:13px;">{{ __('admin.services.notes') }}
                <textarea name="notes" rows="3" class="form-control">{{ old('notes', $service->notes) }}</textarea></label>
            <button type="submit" class="btn btn-primary btn-sm" style="margin-top:10px;">{{ __('admin.services.save') }}</button>
        </form>
    </div>
</details>

@if($service->usageMetricRows->isNotEmpty())
@php
    $capacityMetrics = $service->usageMetricRows->where('unit', 'bytes');
    $counterMetrics = $service->usageMetricRows->where('unit', '!=', 'bytes');
    $capacityColors = ['#3b82f6', '#8b5cf6', '#0ea5e9', '#10b981'];
@endphp
<div class="card" style="margin-bottom:15px;">
    <div class="card-header"><strong><i class="fas fa-chart-pie" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.services.resource_usage') }}</strong></div>
    <div class="card-body">
        @if($capacityMetrics->isNotEmpty())
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;">
            @foreach($capacityMetrics as $metric)
            @php
                $metricLabel = \Illuminate\Support\Facades\Lang::has($metric->label) ? __($metric->label) : $metric->label;
                $used = $metric->used;
                $limit = $metric->limit;
                $pct = $used !== null && $limit !== null && $limit > 0 ? min(100, ($used / $limit) * 100) : 0;
                $usedText = $used === null ? '—' : mb_fmt($used / 1048576);
                $limitText = $limit !== null && $limit > 0 ? mb_fmt($limit / 1048576) : '∞';
                $barColor = $pct >= 95 ? '#ef4444' : ($pct >= 80 ? '#f59e0b' : $capacityColors[$loop->index % count($capacityColors)]);
            @endphp
            <div>
                <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:5px;gap:10px;">
                    <span style="color:#777;"><i class="fas {{ $metric->icon ?: 'fa-chart-bar' }}" style="margin-right:5px;" aria-hidden="true"></i>{{ $metricLabel }}</span>
                    <span style="font-weight:600;white-space:nowrap;">{{ $usedText }} / {{ $limitText }}</span>
                </div>
                <div style="background:#e9e9e9;border-radius:3px;height:12px;">
                    <div style="height:12px;border-radius:3px;background:{{ $barColor }};width:{{ $pct }}%;"></div>
                </div>
            </div>
            @endforeach
        </div>
        @endif
        @if($counterMetrics->isNotEmpty())
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;{{ $capacityMetrics->isNotEmpty() ? 'margin-top:16px;padding-top:14px;border-top:1px solid #eee;' : '' }}">
            @foreach($counterMetrics as $metric)
            @php
                $metricLabel = \Illuminate\Support\Facades\Lang::has($metric->label) ? __($metric->label) : $metric->label;
                $usedText = $metric->used === null ? '—' : number_format((int) $metric->used);
                $limitText = $metric->limit !== null && $metric->limit > 0 ? ' / '.number_format((int) $metric->limit) : '';
            @endphp
            <div style="display:flex;align-items:center;gap:8px;font-size:13px;">
                <i class="fas {{ $metric->icon ?: 'fa-chart-bar' }}" style="color:#6b7280;" aria-hidden="true"></i>
                <span style="color:#777;">{{ $metricLabel }}</span>
                <strong style="margin-left:auto;">{{ $usedText }}{{ $limitText }}</strong>
            </div>
            @endforeach
        </div>
        @endif
    </div>
</div>
@elseif($service->disk_limit > 0 || $service->bw_limit > 0 || $service->disk_usage > 0 || $service->bw_usage > 0)
<div class="card" style="margin-bottom:15px;">
    <div class="card-header"><strong><i class="fas fa-chart-pie" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.services.resource_usage') }}</strong></div>
    <div class="card-body" style="display:grid;grid-template-columns:1fr 1fr;gap:20px;">
        @php $diskPct = $service->disk_limit > 0 ? min(100, ($service->disk_usage / $service->disk_limit) * 100) : 0; @endphp
        <div>
            <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:5px;">
                <span style="color:#777;">{{ __('admin.services.disk_usage') }}</span>
                <span style="font-weight:600;">{{ mb_fmt($service->disk_usage) }} / {{ $service->disk_limit > 0 ? mb_fmt($service->disk_limit) : '∞' }}</span>
            </div>
            <div style="background:#e9e9e9;border-radius:3px;height:12px;">
                <div style="height:12px;border-radius:3px;background:{{ $diskPct > 85 ? '#d9534f' : '#337ab7' }};width:{{ $diskPct }}%;"></div>
            </div>
        </div>
        @php $bwPct = $service->bw_limit > 0 ? min(100, ($service->bw_usage / $service->bw_limit) * 100) : 0; @endphp
        <div>
            <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:5px;">
                <span style="color:#777;">{{ __('admin.services.bandwidth') }}</span>
                <span style="font-weight:600;">{{ mb_fmt($service->bw_usage) }} / {{ $service->bw_limit > 0 ? mb_fmt($service->bw_limit) : '∞' }}</span>
            </div>
            <div style="background:#e9e9e9;border-radius:3px;height:12px;">
                <div style="height:12px;border-radius:3px;background:{{ $bwPct > 85 ? '#d9534f' : '#5cb85c' }};width:{{ $bwPct }}%;"></div>
            </div>
        </div>
    </div>
</div>
@endif

<div class="card" style="margin-bottom:15px;border:1px solid #e3e7ed;box-shadow:0 1px 2px rgba(0,0,0,.04);">
    <div class="card-header"><strong><i class="fas fa-cogs" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.services.module_actions') }}</strong></div>
    <div class="card-body">
        @if(!$service->product?->server_type && !$service->product?->ssl_module)
        <p style="font-size:13px;color:#999;">{{ __('admin.services.no_module') }}</p>
        @elseif($service->product?->ssl_module)
        <p style="font-size:13px;margin-bottom:8px;">{{ __('admin.products.ssl_module') }}: <span style="font-family:monospace;">{{ $service->product->ssl_module }}</span></p>
        @if($service->sslOrder)
            <a href="{{ route('admin.ssl.show', $service->sslOrder) }}" class="btn btn-default btn-sm">{{ __('admin.ssl.order_details') }}</a>
        @else
            <p style="font-size:13px;color:#999;">{{ __('admin.services.no_ssl_order') }}</p>
        @endif
        @else
        @if($pendingSetup)
        {{-- Why the setup has not gone through, which used to show nowhere (#212). --}}
        <div style="margin-bottom:12px;padding:10px 12px;border-radius:5px;background:#fff4e0;border:1px solid #f0d49b;font-size:13px;color:#7a4b00;">
            <strong>{{ __('admin.services.setup_pending_title') }}</strong>
            <span style="display:block;margin-top:3px;font-family:monospace;font-size:12.5px;word-break:break-word;">{{ $pendingSetup->last_error ?: '-' }}</span>
            <span style="display:block;margin-top:3px;">
                @if($pendingSetup->status === 'failed')
                    {{ __('admin.services.setup_gave_up', ['button' => __('admin.services.create_account')]) }}
                @elseif($pendingSetup->next_attempt_at)
                    {{ __('admin.services.setup_next_try', ['time' => $pendingSetup->next_attempt_at->timezone(config('app.timezone'))->format(date_fmt().' H:i'), 'button' => __('admin.services.create_account')]) }}
                @endif
            </span>
        </div>
        @endif
        <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:10px;">
            {{-- Positive and neutral module actions stay on one line. --}}
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                {{-- Only while there is something to create. An active service with
                     an account already provisioned made this button a trap: pressing
                     it again just produced "domain already exists" errors. --}}
                {{-- A module that knows (isProvisioned) answers for itself: a
                     license has no username, so the old test kept offering Create
                     on one that was already bought. --}}
                @unless(($moduleScreen['provisioned'] ?? null) ?? (strtolower((string) $service->status) === 'active' && (string) $service->username !== ''))
                <form method="POST" action="{{ route('admin.services.module-action', [$service, 'create']) }}" onsubmit="return pnConfirm(event, @js(__('admin.services.confirm_create')))">
                    @csrf <button type="submit" class="btn btn-success btn-sm" title="{{ __('admin.services.create_account') }}"><i class="fas fa-user-plus" aria-hidden="true"></i> {{ __('admin.services.create_account') }}</button>
                </form>
                @endunless
                <form method="POST" action="{{ route('admin.services.module-action', [$service, 'unsuspend']) }}" onsubmit="return pnConfirm(event, @js(__('admin.services.confirm_unsuspend')))">
                    @csrf <button type="submit" class="btn btn-primary btn-sm" title="{{ __('admin.services.unsuspend') }}"><i class="fas fa-play-circle" aria-hidden="true"></i> {{ __('admin.services.unsuspend') }}</button>
                </form>
                <form method="POST" action="{{ route('admin.services.module-action', [$service, 'terminate']) }}" onsubmit="return pnConfirm(event, @js(__('admin.services.confirm_terminate')))">
                    @csrf <button type="submit" class="btn btn-danger btn-sm" title="{{ __('admin.services.terminate') }}"><i class="fas fa-stop-circle" aria-hidden="true"></i> {{ __('admin.services.terminate') }}</button>
                </form>
                @foreach(($moduleScreen['buttons'] ?? []) as $function => $label)
                <form method="POST" action="{{ route('admin.services.module-action', [$service, $function]) }}">
                    @csrf <button type="submit" class="btn btn-default btn-sm" title="{{ $label }}"><i class="fas fa-plug" aria-hidden="true"></i> {{ $label }}</button>
                </form>
                @endforeach
            </div>
            {{-- The reason travels with the suspension: the customer sees it on the service page and in the email,
                 the next member of staff on this page. The button sits on the left, the field fills the rest. --}}
            <form method="POST" action="{{ route('admin.services.module-action', [$service, 'suspend']) }}" onsubmit="return pnConfirm(event, @js(__('admin.services.confirm_suspend')))" style="display:grid;grid-template-columns:150px minmax(0,1fr);gap:8px;align-items:center;max-width:760px;">
                @csrf
                <button type="submit" class="btn btn-warning btn-sm" style="width:100%;white-space:nowrap;" title="{{ __('admin.services.suspend') }}"><i class="fas fa-user-slash" aria-hidden="true"></i> {{ __('admin.services.suspend') }}</button>
                <input type="text" name="reason" maxlength="255" class="form-control input-sm" style="width:100%;height:32px;" placeholder="{{ __('admin.services.suspend_reason_placeholder') }}" aria-label="{{ __('admin.services.suspend_reason_placeholder') }}">
            </form>
            @if($moduleScreen['change_password'] ?? true)
            {{-- The second field/button pair gets its own line for the same reason.
                 The generator, reveal and copy controls sit inside the field. --}}
            <form method="POST" action="{{ route('admin.services.module-action', [$service, 'changepassword']) }}" style="display:grid;grid-template-columns:150px minmax(0,1fr);gap:8px;align-items:center;max-width:760px;">
                @csrf
                <button type="submit" class="btn btn-default btn-sm" style="width:100%;white-space:nowrap;" title="{{ __('admin.services.change_password') }}"><i class="fas fa-key" aria-hidden="true"></i> {{ __('admin.services.change_password') }}</button>
                <div style="position:relative;display:flex;align-items:center;">
                    <input type="password" name="password" id="service-password" autocomplete="new-password" placeholder="{{ __('admin.services.new_password') }}" required minlength="6" class="form-control" style="width:100%;height:32px;font-size:13px;padding-right:104px;">
                    <div style="position:absolute;right:4px;display:flex;align-items:center;gap:1px;">
                        <button type="button" onclick="serviceGeneratePassword()" title="{{ __('admin.clients.generate_password') }}" aria-label="{{ __('admin.clients.generate_password') }}" style="border:0;background:transparent;color:#6b7280;padding:4px 6px;line-height:1;cursor:pointer;">
                            <i class="fas fa-magic" aria-hidden="true"></i>
                        </button>
                        <button type="button" onclick="serviceTogglePassword()" title="{{ __('common.actions.toggle') }}" aria-label="{{ __('common.actions.toggle') }}" style="border:0;background:transparent;color:#6b7280;padding:4px 6px;line-height:1;cursor:pointer;">
                            <i class="fas fa-eye" id="service-password-eye" aria-hidden="true"></i>
                        </button>
                        <button type="button" onclick="serviceCopyPassword(this)" title="{{ __('common.actions.copy') }}" aria-label="{{ __('common.actions.copy') }}" style="border:0;background:transparent;color:#6b7280;padding:4px 6px;line-height:1;cursor:pointer;">
                            <i class="far fa-copy" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            </form>
            @endif
        </div>
        <p style="font-size:11px;color:#999;">{{ __('admin.services.module_label') }}: <span style="font-family:monospace;">{{ $service->product?->server_type }}</span></p>
        @endif
    </div>
</div>

@if(! empty($moduleScreen['panel']))
<div style="margin-bottom:15px;">{{ $moduleScreen['panel'] }}</div>
@endif

@if(strtolower((string) ($service->server?->type ?? $service->product?->server_type)) === 'proxmox')
@php $pveData = $service->module_data ?? []; @endphp
<div style="margin-bottom:15px;" id="pve-admin">
    <div style="display:flex;justify-content:space-between;align-items:center;margin:4px 0 10px;">
        <strong style="font-size:15px;">{{ __('proxmox.admin.vm_title') }}</strong>
        @if(empty($pveData['proxmox_vmid']))<span style="font-size:12px;color:#666;">{{ __('proxmox.admin.no_vm') }}</span>@endif
    </div>
    @if(!empty($pveData['proxmox_vmid']))
    @php
        $vpsUrls = [];
        foreach (['status', 'graphs', 'power', 'password', 'reinstall', 'snapshots', 'backups'] as $name) {
            $vpsUrls[$name] = route('admin.services.vps.'.$name, $service);
        }
        $vpsUrls['snapshotAction'] = route('admin.services.vps.snapshots.action', $service);
        $vpsUrls['backupAction'] = route('admin.services.vps.backups.action', $service);
        $vpsCanChange = in_array(strtolower((string) $service->status), ['active', 'suspended'], true);
    @endphp
    <x-vps-panel :service="$service" :admin="true" :features="$vpsFeatures" :choices="$reinstallChoices" :can-change="$vpsCanChange" :urls="$vpsUrls"
    >
        <div class="vps-sec">
            @include('admin.services.partials.pve-claim')
        </div>
    </x-vps-panel>
    @else
    <div class="card"><div class="card-body">@include('admin.services.partials.pve-claim')</div></div>
    @endif
</div>
@endif

@if(($productFields ?? collect())->isNotEmpty())
<div class="card" style="margin-bottom:15px;">
    <div class="card-header"><strong><i class="fas fa-list-alt" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.products.fields_title') }}</strong></div>
    <form method="POST" action="{{ route('admin.services.fields', $service) }}">
        @csrf @method('PUT')
        <div class="card-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">
            @foreach($productFields as $field)
            @php($value = old("custom_fields.{$field->id}", $field->valueFor($service->id)))
            <div class="form-group" style="margin:0;">
                <label class="form-label" for="pf-{{ $field->id }}">{{ $field->field_name }}@if($field->admin_only) <span style="font-weight:400;color:#999;">({{ __('admin.products.fields_admin_only') }})</span>@endif</label>
                @if($field->field_type === 'select')
                <select id="pf-{{ $field->id }}" name="custom_fields[{{ $field->id }}]" class="form-control">
                    <option value="">—</option>
                    @foreach($field->options() as $opt)<option value="{{ $opt }}" @selected($value === $opt)>{{ $opt }}</option>@endforeach
                </select>
                @elseif($field->field_type === 'textarea')
                <textarea id="pf-{{ $field->id }}" name="custom_fields[{{ $field->id }}]" rows="2" class="form-control">{{ $value }}</textarea>
                @elseif($field->field_type === 'checkbox')
                <label style="font-weight:400;display:flex;gap:6px;align-items:center;"><input type="checkbox" id="pf-{{ $field->id }}" name="custom_fields[{{ $field->id }}]" value="1" @checked($value)> {{ __('common.yes') }}</label>
                @else
                <input type="{{ in_array($field->field_type, ['number', 'date'], true) ? $field->field_type : 'text' }}" id="pf-{{ $field->id }}" name="custom_fields[{{ $field->id }}]" value="{{ $value }}" class="form-control">
                @endif
                @error("custom_fields.{$field->id}")<div style="color:#a94442;font-size:12px;">{{ $message }}</div>@enderror
            </div>
            @endforeach
        </div>
        <div style="padding:10px 15px;border-top:1px solid #eee;text-align:right;"><button type="submit" class="btn btn-primary btn-sm">{{ __('common.actions.save') }}</button></div>
    </form>
</div>
@endif

@if($service->notes)
<div class="card">
    <div class="card-header"><strong><i class="fas fa-sticky-note" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.services.notes') }}</strong></div>
    <div class="card-body" style="font-size:13px;white-space:pre-wrap;color:#555;">{{ $service->notes }}</div>
</div>
@endif

<div class="card">
    <div class="card-header"><strong><i class="fas fa-puzzle-piece" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.addons.title') }}</strong></div>
    <div class="card-body">
        @if($service->addons->isNotEmpty())
        <table class="data-table" style="margin-bottom:16px;">
            <thead><tr>
                <th>{{ __('common.table.name') }}</th>
                <th>{{ __('common.table.amount') }}</th>
                <th>{{ __('common.table.billing_cycle') }}</th>
                <th>{{ __('client.services.next_due_date') }}</th>
                <th>{{ __('common.table.status') }}</th>
                <th>{{ __('admin.addons.fulfillment_status') }}</th>
                <th>{{ __('admin.addons.fulfillment_date') }}</th>
                <th>{{ __('admin.addons.fulfillment_last_error') }}</th>
                <th style="text-align:right;">{{ __('common.table.actions') }}</th>
            </tr></thead>
            <tbody>
            @foreach($service->addons as $addon)
            <tr>
                <td>{{ $addon->label() }}@if($addon->addon?->description)<br><small style="color:#777;">{{ \Illuminate\Support\Str::limit($addon->addon->description, 80) }}</small>@endif</td>
                <td>{{ number_format((float) $addon->amount, 2) }}</td>
                <td>{{ cycle_label($addon->billing_cycle) }}</td>
                <td>{{ $addon->next_due_date?->format(date_fmt()) ?? '-' }}</td>
                <td><span class="badge badge-{{ strtolower($addon->status) }}">{{ status_label($addon->status) }}</span></td>
                @php($fulfillmentStatus = $addon->fulfillment_status ?? \App\Enums\AddonExecutionStatus::NotConfigured)
                <td><span class="badge badge-pending">{{ __('admin.addons.execution_status_'.$fulfillmentStatus->value) }}</span></td>
                <td>{{ $addon->fulfilled_at?->format('Y-m-d H:i') ?? '-' }}</td>
                <td style="max-width:220px;word-break:break-word;font-size:12px;">{{ $addon->fulfillment_error ?: '-' }}</td>
                <td style="text-align:right;white-space:nowrap;">
                    @if($addon->latestExecution && auth('admin')->user()?->hasPermission('manage_products'))
                    <a class="btn btn-default btn-xs" href="{{ route('admin.config.addons.executions.show', $addon->latestExecution) }}">{{ __('admin.addons.fulfillment_history') }}</a>
                    @endif
                    @unless($addon->isEnded())
                    <a class="btn btn-default btn-xs" href="{{ route('admin.services.addons.edit', [$service, $addon]) }}">{{ __('admin.addons.service_edit') }}</a>
                    @endunless

                    @if($addon->latestExecution && auth('admin')->user()?->hasPermission('manage_products') && in_array($addon->latestExecution->status->value, ['failed', 'retry', 'manual_required'], true))
                    <form method="POST" action="{{ route('admin.config.addons.executions.retry', $addon->latestExecution) }}" style="display:inline;">
                        @csrf
                        <button type="submit" class="btn btn-primary btn-xs">{{ __('admin.addons.fulfillment_retry') }}</button>
                    </form>
                    @endif

                    @if($addon->isDraft())
                    <form method="POST" action="{{ route('admin.services.addons.accept', [$service, $addon]) }}" style="display:inline;">
                        @csrf
                        <button type="submit" class="btn btn-success btn-xs">{{ __('admin.addons.service_accept') }}</button>
                    </form>
                    @endif

                    @if($addon->isActive())
                    <form method="POST" action="{{ route('admin.services.addons.suspend', [$service, $addon]) }}" style="display:inline;">
                        @csrf
                        <button type="submit" class="btn btn-warning btn-xs">{{ __('admin.addons.service_suspend') }}</button>
                    </form>
                    @elseif($addon->isSuspended())
                    <form method="POST" action="{{ route('admin.services.addons.resume', [$service, $addon]) }}" style="display:inline;">
                        @csrf
                        <button type="submit" class="btn btn-success btn-xs">{{ __('admin.addons.service_resume') }}</button>
                    </form>
                    @endif

                    @if(in_array(strtolower($addon->status), ['active', 'pending'], true))
                    <form method="POST" action="{{ route('admin.services.addons.cancel', [$service, $addon]) }}" style="display:inline;">
                        @csrf
                        <button type="submit" class="btn btn-danger btn-xs">{{ __('client.services.addon_cancel') }}</button>
                    </form>
                    @endif

                    @if($addon->hasBlockingInvoiceLines())
                    <button type="button" class="btn btn-default btn-xs" disabled title="{{ __('admin.addons.service_has_invoices') }}">{{ __('admin.addons.service_delete') }}</button>
                    @else
                    <form method="POST" action="{{ route('admin.services.addons.destroy', [$service, $addon]) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js($addon->hasInvoiceLines() ? __('admin.addons.service_delete_with_invoice_confirm') : __('admin.addons.service_delete_confirm')))">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-danger btn-xs">{{ __('admin.addons.service_delete') }}</button>
                    </form>
                    @endif
                </td>
            </tr>
            @endforeach
            </tbody>
        </table>
        @endif

        @if($canAddAddons)
            @if(($availableAddons ?? collect())->isNotEmpty())
            <form method="POST" action="{{ route('admin.services.addons.store', $service) }}" style="display:flex;gap:8px;align-items:center;">
                @csrf
                <select name="addon_id" class="form-control" style="max-width:480px;">
                    @foreach($availableAddons as $available)
                        @php($quote = $addonQuotes[$available->id] ?? null)
                        <option value="{{ $available->id }}" @disabled(! ($quote['available'] ?? false))>
                            {{ $available->name }}@if($available->description) — {{ \Illuminate\Support\Str::limit($available->description, 60) }}@endif
                            @if($quote && $quote['available'])
                                @if($quote['prorated'])
                                    — {{ __('admin.addons.first_payment_short', [
                                        'first' => money_fmt($quote['first_amount']),
                                        'days' => $quote['remaining_days'],
                                        'cycle_days' => $quote['cycle_days'],
                                        'full' => money_fmt($quote['full_amount']),
                                        'cycle' => cycle_label($quote['cycle']),
                                    ]) }}
                                @else
                                    — {{ money_fmt($quote['full_amount']) }}/{{ cycle_label($quote['cycle']) }}
                                @endif
                            @else
                                — {{ __('admin.addons.service_period_unpaid') }}
                            @endif
                        </option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-primary btn-sm">{{ __('client.services.addon_order') }}</button>
            </form>
            <p style="color:#777;margin:10px 0 0;">{{ __('admin.addons.service_add_hint') }}</p>
            <p style="color:#777;margin:4px 0 0;">{{ __('admin.addons.service_add_proration_hint', ['cycle' => cycle_label($service->billing_cycle ?: 'Monthly')]) }}</p>
            @else
                <p style="color:#999;margin:0;">{{ __('admin.addons.no_addons') }}</p>
            @endif
        @else
            <p style="color:#999;margin:0;">{{ __('admin.addons.service_only_active') }}</p>
        @endif
    </div>
</div>

@push('scripts')
<script>
(function () {
    function randomInt(max) {
        if (window.crypto && window.crypto.getRandomValues) {
            var buffer = new Uint32Array(1);
            window.crypto.getRandomValues(buffer);
            return buffer[0] % max;
        }
        return Math.floor(Math.random() * max);
    }

    window.serviceGeneratePassword = function () {
        var input = document.getElementById('service-password');
        if (!input) { return; }
        var sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%^&*_-+=?'];
        var all = sets.join('');
        var chars = sets.map(function (set) { return set[randomInt(set.length)]; });
        while (chars.length < 16) { chars.push(all[randomInt(all.length)]); }
        for (var i = chars.length - 1; i > 0; i--) {
            var j = randomInt(i + 1);
            var tmp = chars[i]; chars[i] = chars[j]; chars[j] = tmp;
        }
        input.value = chars.join('');
        input.type = 'text';
        var eye = document.getElementById('service-password-eye');
        if (eye) { eye.className = 'fas fa-eye-slash'; }
        input.focus();
    };

    window.serviceTogglePassword = function () {
        var input = document.getElementById('service-password');
        var eye = document.getElementById('service-password-eye');
        if (!input) { return; }
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        if (eye) { eye.className = show ? 'fas fa-eye-slash' : 'fas fa-eye'; }
    };

    window.serviceCopyPassword = function (button) {
        var input = document.getElementById('service-password');
        if (!input || input.value === '') { return; }
        var icon = button ? button.querySelector('i') : null;
        var previous = icon ? icon.className : '';
        var done = function () {
            if (!icon) { return; }
            icon.className = 'fas fa-check';
            window.setTimeout(function () { icon.className = previous; }, 1200);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(input.value).then(done).catch(function () {
                input.select();
                try { document.execCommand('copy'); done(); } catch (e) {}
            });
            return;
        }
        input.select();
        try { document.execCommand('copy'); done(); } catch (e) {}
    };
})();
</script>
@endpush

@endsection
