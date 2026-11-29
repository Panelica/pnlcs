@extends('admin.layouts.app')
@section('title', __('admin.addons.executions'))
@section('content')
<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <div>
        <h1 style="margin:0;"><i class="fas fa-list-check"></i> {{ __('admin.addons.executions') }}</h1>
        <p style="margin:4px 0 0;font-size:13px;color:#777;">{{ __('admin.addons.executions_hint') }}</p>
    </div>
    <a href="{{ route('admin.config.addons') }}" class="btn btn-default btn-sm">&larr; {{ __('admin.addons.title') }}</a>
</div>

<div class="card" style="margin-bottom:15px;">
    <form method="GET" action="{{ route('admin.config.addons.executions') }}" style="padding:14px 16px;display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
        <div>
            <label class="form-label" style="font-size:12px;">{{ __('admin.addons.execution_status') }}</label>
            <select name="status" class="form-control">
                <option value="">{{ __('admin.addons.execution_all_statuses') }}</option>
                @foreach($statuses as $status)
                    <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ __('admin.addons.execution_status_'.$status->value) }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label" style="font-size:12px;">{{ __('admin.addons.execution_module') }}</label>
            <select name="module" class="form-control">
                <option value="">{{ __('admin.addons.execution_all_modules') }}</option>
                @foreach($modules as $module)
                    <option value="{{ $module }}" @selected(($filters['module'] ?? '') === $module)>{{ $module }}</option>
                @endforeach
            </select>
        </div>
        <div style="flex:1;min-width:220px;">
            <label class="form-label" style="font-size:12px;">{{ __('admin.addons.execution_search') }}</label>
            <input type="text" name="q" class="form-control" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('admin.addons.execution_search_placeholder') }}">
        </div>
        <button type="submit" class="btn btn-primary btn-sm">{{ __('common.actions.filter') }}</button>
    </form>
</div>

<div class="card">
    @if($executions->isEmpty())
        <div class="card-body" style="text-align:center;padding:40px;color:#999;">{{ __('admin.addons.execution_none') }}</div>
    @else
    <table class="data-table">
        <thead><tr>
            <th>{{ __('admin.addons.addon') }}</th>
            <th>{{ __('admin.addons.client') }}</th>
            <th>{{ __('admin.addons.service') }}</th>
            <th>{{ __('admin.addons.execution_action') }}</th>
            <th>{{ __('admin.addons.execution_status') }}</th>
            <th>{{ __('admin.addons.execution_module') }}</th>
            <th>{{ __('admin.addons.execution_parameter') }}</th>
            <th>{{ __('admin.addons.execution_attempts') }}</th>
            <th>{{ __('common.table.date') }}</th>
            <th style="text-align:right;">{{ __('common.table.actions') }}</th>
        </tr></thead>
        <tbody>
        @foreach($executions as $execution)
            @php($addon = $execution->serviceAddon?->addon)
            @php($client = $execution->client)
            @php($service = $execution->service)
            <tr>
                <td style="font-weight:600;">{{ $addon?->name ?? '-' }}</td>
                <td>{{ $client?->company_name ?: trim(($client?->first_name ?? '').' '.($client?->last_name ?? '')) ?: '-' }}</td>
                <td>{{ $service?->domain ?: ($service ? '#'.$service->id : '-') }}</td>
                <td>{{ __('admin.addons.execution_action_'.$execution->action->value) }}</td>
                <td><span class="badge {{ $execution->status->value === 'completed' ? 'badge-active' : ($execution->status->value === 'failed' ? 'badge-suspended' : 'badge-pending') }}">{{ __('admin.addons.execution_status_'.$execution->status->value) }}</span></td>
                <td>{{ $execution->module ?: '-' }}</td>
                <td>{{ $execution->parameter ?: '-' }}</td>
                <td>{{ $execution->attempts_count }}</td>
                <td>{{ $execution->created_at?->format('Y-m-d H:i') ?? '-' }}</td>
                <td style="text-align:right;white-space:nowrap;">
                    <a href="{{ route('admin.config.addons.executions.show', $execution) }}" class="btn btn-default btn-xs">{{ __('common.actions.details') }}</a>
                    @if(in_array($execution->status->value, ['failed', 'retry', 'manual_required'], true))
                    <form method="POST" action="{{ route('admin.config.addons.executions.retry', $execution) }}" style="display:inline;">
                        @csrf
                        <button type="submit" class="btn btn-primary btn-xs">{{ __('admin.addons.execution_retry') }}</button>
                    </form>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <div style="padding:10px 15px;">{{ $executions->withQueryString()->links() }}</div>
    @endif
</div>
@endsection
