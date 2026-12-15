@extends('admin.layouts.app')
@section('title', $domain->domain)
@section('content')
@php
    $domainStatusKey = strtolower((string) $domain->status);
    $badgeClass = match($domainStatusKey) { 'active'=>'badge-active', 'pending'=>'badge-pending', 'expired'=>'badge-overdue', 'grace'=>'badge-pending', 'redemption'=>'badge-overdue', default=>'badge-cancelled' };
    $domainStatusIcon = ['active'=>'fa-check-circle','pending'=>'fa-hourglass-half','grace'=>'fa-clock','redemption'=>'fa-exclamation-triangle','expired'=>'fa-times-circle','cancelled'=>'fa-ban','transferred_away'=>'fa-exchange-alt'][$domainStatusKey] ?? 'fa-circle';
@endphp
<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <div>
        <h1 style="font-family:monospace;font-size:22px;display:flex;align-items:center;gap:8px;"><i class="fas fa-globe" style="color:#337ab7;font-size:18px;" aria-hidden="true"></i>{{ $domain->domain }}</h1>
        <div style="font-size:13px;color:#777;margin-top:3px;">
            {{ ucfirst($domain->type) }} &mdash; {{ __('admin.domains.registrar') }}: {{ ucfirst($domain->registrar ?? 'N/A') }}
            @if($domain->client) &mdash; <a href="{{ route('admin.clients.show', $domain->client_id) }}" style="color:#337ab7;">{{ $domain->client->full_name }}</a>@endif
        </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;">
        <a href="{{ $domain->client_id ? route('admin.clients.show', ['client' => $domain->client_id, 'tab' => 'domains']) : route('admin.domains.index') }}" class="btn btn-default btn-sm"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('admin.domains.back') }}</a>
    </div>
</div>

@if(session('epp_code'))
<div class="card" style="margin-bottom:15px;border-left:4px solid #f0ad4e;">
    <div class="card-header"><strong>{{ __('admin.domains.epp_code') }}</strong></div>
    <div class="card-body">
        <div style="font-family:monospace;font-size:16px;font-weight:700;background:#f5f5f5;padding:8px 12px;border:1px solid #e0e0e0;border-radius:4px;display:inline-block;">{{ session('epp_code') }}</div>
    </div>
</div>
@endif

<div class="card" style="margin-bottom:15px;">
    <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
        <strong><i class="fas fa-cogs" style="color:#337ab7;margin-right:7px;" aria-hidden="true"></i>{{ __('admin.domains.actions') }}</strong>
        <span class="{{ $badgeClass }}" style="display:inline-flex;align-items:center;gap:5px;"><i class="fas {{ $domainStatusIcon }}" aria-hidden="true"></i>{{ status_label($domain->status) }}</span>
    </div>
    <div class="card-body" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <form method="POST" action="{{ route('admin.domains.renew', $domain) }}" style="display:flex;gap:4px;align-items:center;" onsubmit="return pnConfirm(event, @js(__('admin.domains.confirm_renew')))">
            @csrf
            <button type="submit" class="btn btn-success btn-sm" title="{{ __('admin.domains.renew') }}"><i class="fas fa-calendar-plus" aria-hidden="true"></i> {{ __('admin.domains.renew') }}</button>
            <input type="number" name="years" value="1" min="1" max="10" class="form-control" style="width:70px;font-size:13px;padding:2px 6px;">
        </form>
        @if($domain->awaitsRegistration())
        {{-- A paid domain the registrar has not registered or transferred yet: try again once the cause is put right. --}}
        @if($domain->isTransfer())
        <form method="POST" action="{{ route('admin.domains.register', $domain) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('admin.domains.confirm_transfer_retry')))">
            @csrf
            <button type="submit" class="btn btn-warning btn-sm" title="{{ __('admin.domains.transfer_retry') }}"><i class="fas fa-globe" aria-hidden="true"></i> {{ __('admin.domains.transfer_retry') }}</button>
        </form>
        @else
        <form method="POST" action="{{ route('admin.domains.register', $domain) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('admin.domains.confirm_register_retry')))">
            @csrf
            <button type="submit" class="btn btn-warning btn-sm" title="{{ __('admin.domains.register_retry') }}"><i class="fas fa-globe" aria-hidden="true"></i> {{ __('admin.domains.register_retry') }}</button>
        </form>
        @endif
        @endif
        <form method="POST" action="{{ route('admin.domains.sync', $domain) }}" style="display:inline;">
            @csrf
            <button type="submit" class="btn btn-primary btn-sm" title="{{ __('admin.domains.sync') }}"><i class="fas fa-sync-alt" aria-hidden="true"></i> {{ __('admin.domains.sync') }}</button>
        </form>
        @if($canToggleLock)
        <form method="POST" action="{{ route('admin.domains.lock', $domain) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('admin.domains.confirm_lock')))">
            @csrf
            <button type="submit" class="btn btn-{{ $locked ? 'warning' : 'default' }} btn-sm">
                <i class="fas {{ $locked ? 'fa-lock-open' : 'fa-lock' }}" aria-hidden="true"></i>
                {{ $locked ? __('admin.domains.unlock') : __('admin.domains.lock') }}
            </button>
        </form>
        @endif
        <form method="POST" action="{{ route('admin.domains.autorenew', $domain) }}" style="display:inline;">
            @csrf
            <button type="submit" class="btn btn-default btn-sm"><i class="fas fa-redo" aria-hidden="true"></i> {{ $domain->auto_renew ? __('admin.domains.autorenew_disable') : __('admin.domains.autorenew_enable') }}</button>
        </form>
        <a href="{{ route('admin.domains.epp', $domain) }}" class="btn btn-default btn-sm"><i class="fas fa-key" aria-hidden="true"></i> {{ __('admin.domains.get_epp_code') }}</a>
        @if($canTogglePrivacy)
        <form method="POST" action="{{ route('admin.domains.privacy', $domain) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('admin.domains.confirm_privacy')))">
            @csrf
            <button type="submit" class="btn btn-default btn-sm"><i class="fas fa-user-shield" aria-hidden="true"></i> {{ $domain->id_protection ? __('admin.domains.privacy_disable') : __('admin.domains.privacy_enable') }}</button>
        </form>
        @endif
        @if($canEditContacts)
        <a href="{{ route('admin.domains.contacts', $domain) }}" class="btn btn-default btn-sm"><i class="fas fa-address-book" aria-hidden="true"></i> {{ __('client.domains.contacts_title') }}</a>
        @endif
        @if($canManageGlue)
        <a href="{{ route('admin.domains.glue', $domain) }}" class="btn btn-default btn-sm"><i class="fas fa-network-wired" aria-hidden="true"></i> {{ __('client.domains.glue_title') }}</a>
        @endif
        <span style="width:1px;height:32px;background:#e1e4e8;display:inline-block;margin:0 4px;" aria-hidden="true"></span>
        <form method="POST" action="{{ route('admin.domains.destroy', $domain) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('admin.domains.delete_confirm', ['domain' => $domain->domain])))">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-danger btn-sm" title="{{ __('admin.domains.delete') }}"><i class="fas fa-trash-alt" aria-hidden="true"></i> {{ __('admin.domains.delete') }}</button>
        </form>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;margin-bottom:15px;">
    <div class="panel">
        <div class="panel-heading panel-primary">{{ __('admin.domains.registration') }}</div>
        <div class="panel-body">
            <table style="width:100%;font-size:13px;border-collapse:collapse;">
                <tr><td style="padding:5px 0;color:#777;width:45%;">{{ __('admin.domains.registrar') }}</td><td style="padding:5px 0;">
                    <form method="POST" action="{{ route('admin.domains.registrar', $domain) }}" style="display:flex;gap:6px;align-items:center;">
                        @csrf
                        <select name="registrar" class="form-control" style="max-width:220px;font-size:13px;padding:3px 6px;">
                            @foreach($registrarOptions as $registrarValue => $registrarLabel)
                            <option value="{{ $registrarValue }}" {{ strtolower((string) $domain->registrar) === strtolower((string) $registrarValue) ? 'selected' : '' }}>{{ $registrarLabel }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-primary btn-xs">{{ __('admin.domains.save') }}</button>
                    </form>
                </td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.domains.registration_date') }}</td><td style="padding:5px 0;">{{ $domain->registration_date?->format(date_fmt()) ?? '-' }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.domains.expiry_date') }}</td><td style="padding:5px 0;{{ $domain->expiry_date?->isPast() ? 'color:#d9534f;font-weight:600;' : '' }}">{{ $domain->expiry_date?->format(date_fmt()) ?? '-' }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.domains.next_due_date') }}</td><td style="padding:5px 0;">{{ $domain->next_due_date?->format(date_fmt()) ?? '-' }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.domains.last_sync') }}</td><td style="padding:5px 0;">
                    @if($domain->last_sync_at)
                        {{ $domain->last_sync_at->format(datetime_fmt()) }}
                        @if($domain->last_sync_status === 'ok')
                        <span style="color:#2e7d32;font-weight:600;margin-left:6px;">{{ __('admin.domains.last_sync_ok') }}</span>
                        @else
                        <span style="color:#c62828;font-weight:600;margin-left:6px;">{{ __('admin.domains.last_sync_error') }}</span>
                        @endif
                    @else
                        -
                    @endif
                </td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.domains.period') }}</td><td style="padding:5px 0;">{{ __('admin.domains.period_years', ['count' => $domain->registration_period]) }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.domains.type') }}</td><td style="padding:5px 0;">{{ $domain->type }}</td></tr>
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.domains.registrar_lock') }}</td><td style="padding:5px 0;">{{ $locked === null ? '-' : ($locked ? __('admin.domains.enabled') : __('admin.domains.disabled')) }}</td></tr>
                @if($domain->order_id)
                <tr><td style="padding:5px 0;color:#777;">{{ __('admin.domains.order') }}</td><td style="padding:5px 0;"><a href="{{ route('admin.orders.show', $domain->order_id) }}" style="color:#337ab7;">#{{ $domain->order_id }}</a></td></tr>
                @endif
            </table>
        </div>
    </div>
    <div class="panel">
        <div class="panel-heading panel-primary">{{ __('admin.domains.billing') }}</div>
        <div class="panel-body">
            <form method="POST" action="{{ route('admin.domains.billing', $domain) }}">
                @csrf
                <table style="width:100%;font-size:13px;border-collapse:collapse;">
                    <tr>
                        <td style="padding:5px 0;color:#777;width:45%;">{{ __('admin.domains.first_payment') }}</td>
                        <td style="padding:5px 0;"><input type="number" step="0.01" min="0" name="first_payment_amount" value="{{ old('first_payment_amount', $domain->first_payment_amount) }}" class="form-control" style="max-width:160px;font-size:13px;padding:3px 6px;"></td>
                    </tr>
                    <tr>
                        <td style="padding:5px 0;color:#777;">{{ __('admin.domains.recurring_amount') }}</td>
                        <td style="padding:5px 0;"><input type="number" step="0.01" min="0" name="recurring_amount" value="{{ old('recurring_amount', $domain->recurring_amount) }}" class="form-control" style="max-width:160px;font-size:13px;padding:3px 6px;"></td>
                    </tr>
                    <tr>
                        <td style="padding:5px 0;color:#777;">{{ __('admin.domains.next_due_date') }}</td>
                        <td style="padding:5px 0;"><input type="date" name="next_due_date" value="{{ old('next_due_date', $domain->next_due_date?->toDateString()) }}" class="form-control" style="max-width:160px;font-size:13px;padding:3px 6px;"></td>
                    </tr>
                    <tr>
                        <td style="padding:5px 0;color:#777;">{{ __('admin.domains.client_payment_method') }}</td>
                        <td style="padding:5px 0;">
                            {{ $domain->client?->default_payment_method ? payment_method_label((string) $domain->client->default_payment_method) : '-' }}
                            @if($domain->client)
                            <a href="{{ route('admin.clients.show', $domain->client_id) }}" style="color:#337ab7;font-size:12px;margin-left:6px;">&rarr;</a>
                            @endif
                        </td>
                    </tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.domains.premium') }}</td><td style="padding:5px 0;">{{ $domain->is_premium ? 'Yes' : 'No' }}</td></tr>
                </table>
                <button type="submit" class="btn btn-primary btn-sm" style="margin-top:8px;">{{ __('admin.domains.save') }}</button>
            </form>
        </div>
    </div>
</div>

{{-- Move to another client account. --}}
<details class="card" style="margin-bottom:15px;" @if($errors->has('client')) open @endif>
    <summary class="card-header" style="cursor:pointer;"><strong>{{ __('admin.domains.move_title') }}</strong></summary>
    <div class="card-body">
        <p style="font-size:12px;color:#777;margin-top:0;">{{ __('admin.domains.move_hint') }}</p>
        <form method="POST" action="{{ route('admin.domains.move', $domain) }}" style="display:flex;gap:6px;align-items:flex-start;" onsubmit="return pnConfirm(event, @js(__('admin.domains.move_confirm')))">
            @csrf
            <div>
                <input type="text" name="client" value="{{ old('client') }}" required class="form-control input-sm" style="width:260px;" aria-label="{{ __('admin.domains.move_client') }}" placeholder="{{ __('admin.domains.move_client') }}">
                @error('client')<div style="color:#a94442;font-size:12px;margin-top:4px;">{{ $message }}</div>@enderror
            </div>
            <button type="submit" class="btn btn-default btn-sm">{{ __('admin.domains.move_button') }}</button>
        </form>
    </div>
</details>

<div class="card" style="margin-bottom:15px;">
    <div class="card-header"><strong>{{ __('admin.domains.nameservers') }}</strong></div>
    <div class="card-body">
        @php $ns = is_array($domain->nameservers) ? $domain->nameservers : (json_decode($domain->nameservers ?? '[]', true) ?? []); @endphp
        <form method="POST" action="{{ route('admin.domains.nameservers', $domain) }}">
            @csrf
            @for($i = 1; $i <= 5; $i++)
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:5px;">
                <span style="font-size:12px;color:#777;width:34px;">NS{{ $i }}</span>
                <input type="text" name="ns[]" value="{{ $ns[$i-1] ?? '' }}" class="form-control" style="max-width:340px;font-family:monospace;font-size:13px;" placeholder="ns{{ $i }}.{{ $domain->domain }}">
            </div>
            @endfor
            <button type="submit" class="btn btn-primary btn-sm" style="margin-top:8px;">{{ __('admin.domains.update_nameservers') }}</button>
        </form>
    </div>
</div>

<div class="panel" style="margin-bottom:15px;">
    <div class="panel-heading panel-primary">{{ __('admin.domains.features') }}</div>
    <div class="panel-body" style="display:flex;gap:15px;flex-wrap:wrap;">
        @foreach(['dns_management'=>__('admin.domains.dns_management'),'email_forwarding'=>__('admin.domains.email_forwarding'),'id_protection'=>__('admin.domains.id_protection')] as $field=>$label)
        <div style="display:flex;align-items:center;justify-content:space-between;padding:8px 12px;background:#f9f9f9;border:1px solid #e0e0e0;border-radius:4px;min-width:180px;">
            <span style="font-size:13px;font-weight:600;">{{ $label }}</span>
            <span class="{{ $domain->$field ? 'badge-active' : 'badge-cancelled' }}" style="margin-left:10px;">{{ $domain->$field ? 'Enabled' : 'Disabled' }}</span>
        </div>
        @endforeach
    </div>
</div>

{{-- Staff notes. The panel only showed a note that was already there (one
     brought over by the WHMCS import); nothing could write or change it. --}}
<div class="panel">
    <div class="panel-heading panel-primary">{{ __('admin.domains.notes') }}</div>
    <div class="panel-body">
        <form method="POST" action="{{ route('admin.domains.notes', $domain) }}">
            @csrf
            <textarea name="notes" rows="3" class="form-control" maxlength="20000" aria-label="{{ __('admin.domains.notes') }}">{{ old('notes', $domain->notes) }}</textarea>
            @error('notes')<div style="color:#b91c1c;font-size:12px;margin-top:4px;">{{ $message }}</div>@enderror
            <div style="font-size:12px;color:#777;margin-top:4px;">{{ __('admin.domains.notes_hint') }}</div>
            <button type="submit" class="btn btn-primary btn-sm" style="margin-top:8px;">{{ __('admin.domains.notes_save') }}</button>
        </form>
    </div>
</div>

@endsection
