@extends('admin.layouts.app')
@section('title', __('admin.addons.execution_details'))
@section('content')
@php($status = $execution->status)
@php($addon = $execution->serviceAddon?->addon)
@php($client = $execution->client)
@php($service = $execution->service)
<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <div>
        <h1 style="margin:0;"><i class="fas fa-list-check"></i> {{ __('admin.addons.execution_details') }} #{{ $execution->id }}</h1>
        <p style="margin:4px 0 0;font-size:13px;color:#777;">{{ $addon?->name ?? '-' }} · {{ $execution->created_at?->format('Y-m-d H:i') ?? '-' }}</p>
    </div>
    <div style="display:flex;gap:8px;">
        <a href="{{ route('admin.config.addons.executions') }}" class="btn btn-default btn-sm">&larr; {{ __('admin.addons.executions') }}</a>
        @if(in_array($status->value, ['failed', 'retry', 'manual_required'], true))
        <form method="POST" action="{{ route('admin.config.addons.executions.retry', $execution) }}">
            @csrf
            <button type="submit" class="btn btn-primary btn-sm">{{ __('admin.addons.execution_retry') }}</button>
        </form>
        @endif
    </div>
</div>

<div class="card" style="margin-bottom:15px;">
    <div class="card-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px 24px;font-size:13px;">
        <div><strong>{{ __('admin.addons.execution_status') }}:</strong> {{ __('admin.addons.execution_status_'.$status->value) }}</div>
        <div><strong>{{ __('admin.addons.execution_action') }}:</strong> {{ __('admin.addons.execution_action_'.$execution->action->value) }}</div>
        <div><strong>{{ __('admin.addons.execution_module') }}:</strong> {{ $execution->module ?: '-' }}</div>
        <div><strong>{{ __('admin.addons.execution_operation') }}:</strong> {{ $execution->operation ?: '-' }}</div>
        <div><strong>{{ __('admin.addons.execution_parameter') }}:</strong> {{ $execution->parameter ?: '-' }}</div>
        <div><strong>{{ __('admin.addons.execution_value') }}:</strong> {{ $execution->value ?: '-' }} {{ $execution->unit }}</div>
        <div><strong>{{ __('admin.addons.client') }}:</strong> {{ $client?->company_name ?: trim(($client?->first_name ?? '').' '.($client?->last_name ?? '')) ?: '-' }}</div>
        <div><strong>{{ __('admin.addons.service') }}:</strong> {{ $service?->domain ?: ($service ? '#'.$service->id : '-') }}</div>
        <div><strong>{{ __('admin.addons.execution_attempts') }}:</strong> {{ $execution->attempts }} / {{ $execution->max_attempts }}</div>
        <div><strong>{{ __('admin.addons.execution_started') }}:</strong> {{ $execution->started_at?->format('Y-m-d H:i:s') ?? '-' }}</div>
        <div><strong>{{ __('admin.addons.execution_finished') }}:</strong> {{ $execution->finished_at?->format('Y-m-d H:i:s') ?? '-' }}</div>
        <div><strong>{{ __('admin.addons.execution_idempotency') }}:</strong> <code>{{ $execution->idempotency_key }}</code></div>
    </div>
    @if($execution->result_message)
    <div class="card-body" style="border-top:1px solid #eee;color:#555;">{{ $execution->result_message }}</div>
    @endif
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:15px;margin-bottom:15px;">
    <div class="card">
        <div class="card-header"><strong>{{ __('admin.addons.execution_request') }}</strong></div>
        <div class="card-body"><pre style="white-space:pre-wrap;word-break:break-word;font-size:12px;margin:0;">{{ json_encode($execution->request_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></div>
    </div>
    <div class="card">
        <div class="card-header"><strong>{{ __('admin.addons.execution_response') }}</strong></div>
        <div class="card-body"><pre style="white-space:pre-wrap;word-break:break-word;font-size:12px;margin:0;">{{ json_encode($execution->response_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></div>
    </div>
</div>

<div class="card">
    <div class="card-header"><strong>{{ __('admin.addons.execution_attempt_history') }}</strong></div>
    @if($execution->attemptHistory->isEmpty())
        <div class="card-body" style="color:#999;">{{ __('admin.addons.execution_no_attempts') }}</div>
    @else
    <table class="data-table">
        <thead><tr>
            <th>#</th>
            <th>{{ __('admin.addons.execution_status') }}</th>
            <th>{{ __('admin.addons.execution_started') }}</th>
            <th>{{ __('admin.addons.execution_finished') }}</th>
            <th>{{ __('admin.addons.execution_error') }}</th>
            <th>{{ __('admin.addons.execution_response') }}</th>
        </tr></thead>
        <tbody>
        @foreach($execution->attemptHistory as $attempt)
        <tr>
            <td>{{ $attempt->attempt_no }}</td>
            <td>{{ __('admin.addons.execution_status_'.$attempt->status->value) }}</td>
            <td>{{ $attempt->started_at?->format('Y-m-d H:i:s') ?? '-' }}</td>
            <td>{{ $attempt->finished_at?->format('Y-m-d H:i:s') ?? '-' }}</td>
            <td style="max-width:320px;word-break:break-word;">{{ $attempt->error ?: '-' }}</td>
            <td style="max-width:320px;">
                @if($attempt->response_payload)
                <details><summary>{{ __('common.actions.details') }}</summary><pre style="white-space:pre-wrap;word-break:break-word;font-size:11px;">{{ json_encode($attempt->response_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></details>
                @else
                -
                @endif
            </td>
        </tr>
        @endforeach
        </tbody>
    </table>
    @endif
</div>
@endsection
