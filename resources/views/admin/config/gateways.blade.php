@extends('admin.layouts.app')
@section('title', __('admin.gateways.title'))
@section('content')

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <h1><i class="fas fa-credit-card"></i> {{ __('admin.gateways.title') }}</h1>
</div>

<p style="color:#666;font-size:13px;margin-bottom:15px;">{{ __('admin.gateways.description') }}</p>

{{-- Each gateway asks for the settings its own module reads. The list used to
     be written out here by hand, with field names that did not match, so
     PayPal was asked for an email address it never reads and Authorize.net for
     an api_login it does not know. --}}
{{-- The gateways in use first, the rest below. --}}
@php
    $sections = array_filter([
        __('common.status.active') => $gateways->filter(fn ($gw) => $gw->active),
        __('common.status.inactive') => $gateways->reject(fn ($gw) => $gw->active),
    ], fn ($section) => $section->isNotEmpty());
@endphp
@foreach($sections as $heading => $section)
<h2 class="modules-section" style="font-size:15px;font-weight:600;margin:{{ $loop->first ? '0' : '24px' }} 0 10px;">{{ $heading }} <span style="color:var(--pn-muted);font-weight:400;">({{ $section->count() }})</span></h2>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:15px;align-items:start;">
@foreach($section as $gw)
    <details class="card gw-card" style="overflow:hidden;">
        <summary style="cursor:pointer;display:flex;align-items:center;gap:10px;padding:12px 16px;list-style:none;">
            <span class="gw-chevron" style="display:inline-block;transition:transform .2s;color:#999;">&#9656;</span>
            <span style="flex:1;font-weight:600;">{{ $gw->label }}</span>
            @if($gw->active && $gw->missing)
            <span class="badge badge-pending" title="{{ __('admin.gateways.missing_settings', ['fields' => implode(', ', $gw->missing)]) }}">{{ __('admin.gateways.not_offered') }}</span>
            @else
            <span class="badge {{ $gw->active ? 'badge-active' : 'badge-cancelled' }}">{{ $gw->active ? __('common.status.active') : __('common.status.inactive') }}</span>
            @endif
        </summary>
        <div style="padding:0 16px 16px;border-top:1px solid #e5e7eb;">
            @if($gw->active && $gw->missing)
            {{-- Ticked active, yet left out of checkout and the invoice page
                 until its keys are in: said here rather than discovered by a
                 customer who cannot find the gateway. --}}
            <div class="alert alert-warning" style="margin:12px 0 0;font-size:12.5px;">{{ __('admin.gateways.missing_settings', ['fields' => implode(', ', $gw->missing)]) }}</div>
            @endif
            <form method="POST" action="{{ route('admin.config.gateways.settings.update', $gw->name) }}">
                @csrf
                <div class="form-group">
                    <label style="font-size:13px;display:flex;align-items:center;gap:6px;cursor:pointer;">
                        <input type="checkbox" name="active" value="1" {{ $gw->active ? 'checked' : '' }}> {{ __('admin.gateways.enable_gateway') }}
                    </label>
                </div>

                {{-- What the customer sees, independent of the module's key.
                     Left empty the translated name is used, which is what an
                     installation that never touches this keeps. --}}
                <div class="form-group">
                    <label style="font-size:13px;">{{ __('admin.gateways.display_name') }}</label>
                    <input type="text" name="settings[display_name]" maxlength="{{ PNLCS_MAX_GATEWAY_DISPLAY_NAME }}"
                           value="{{ $gw->values['display_name'] ?? '' }}"
                           placeholder="{{ $gw->default_label }}" class="form-control">
                    <p style="font-size:12px;color:#888;margin:6px 0 0;">{{ __('admin.gateways.display_name_hint') }}</p>
                </div>

                {{-- The fee the customer pays for using this gateway (#522).
                     Empty is no fee. --}}
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                    <div class="form-group">
                        <label style="font-size:13px;">{{ __('admin.gateways.payment_fee_fixed') }}</label>
                        <input type="number" step="0.01" min="0" name="settings[payment_fee_fixed]" value="{{ $gw->values['payment_fee_fixed'] ?? '' }}" class="form-control">
                    </div>
                    <div class="form-group">
                        <label style="font-size:13px;">{{ __('admin.gateways.payment_fee_percent') }}</label>
                        <input type="number" step="0.01" min="0" max="100" name="settings[payment_fee_percent]" value="{{ $gw->values['payment_fee_percent'] ?? '' }}" class="form-control">
                    </div>
                </div>
                <label style="font-size:13px;display:flex;align-items:center;gap:6px;">
                    <input type="hidden" name="settings[payment_fee_refund]" value="0">
                    <input type="checkbox" name="settings[payment_fee_refund]" value="1" @checked(($gw->values['payment_fee_refund'] ?? '0') === '1')>
                    {{ __('admin.gateways.payment_fee_refund') }}
                </label>
                <p style="font-size:12px;color:#888;margin:6px 0 12px;">{{ __('admin.gateways.payment_fee_hint') }}</p>

                @forelse($gw->fields as $field)
                    @php
                        $key = $field['name'];
                        $value = $gw->values[$key] ?? ($field['default'] ?? '');
                        $type = $field['type'] ?? 'text';
                    @endphp
                    <div class="form-group">
                        <label class="form-label">{{ $field['label'] ?? ucfirst(str_replace('_', ' ', $key)) }}</label>
                        @if(in_array($type, ['password', 'secret'], true))
                            {{-- A stored secret never travels back to the browser. It used to be
                                 printed into value=, which put the live key in the page source of
                                 every visit. The field now ships empty and a blank submission means
                                 "keep what is saved" - the same contract the general settings screen
                                 already uses for SMTPPassword. --}}
                            <input type="password" name="settings[{{ $key }}]" value="" class="form-control" autocomplete="new-password" placeholder="{{ (string) $value !== '' ? __('admin.settings.smtp_password_keep') : '' }}">
                        @elseif($type === 'textarea')
                            <textarea name="settings[{{ $key }}]" rows="3" class="form-control">{{ $value }}</textarea>
                        @elseif(in_array($type, ['yesno', 'bool', 'boolean'], true))
                            <select name="settings[{{ $key }}]" class="form-control">
                                <option value="0" {{ (string) $value === '0' ? 'selected' : '' }}>{{ __('common.no') }}</option>
                                <option value="1" {{ (string) $value === '1' ? 'selected' : '' }}>{{ __('common.yes') }}</option>
                            </select>
                        @elseif($type === 'select')
                            <select name="settings[{{ $key }}]" class="form-control">
                                @foreach(($field['options'] ?? []) as $optValue => $optLabel)
                                <option value="{{ $optValue }}" {{ (string) $value === (string) $optValue ? 'selected' : '' }}>{{ $optLabel }}</option>
                                @endforeach
                            </select>
                        @else
                            <input type="text" name="settings[{{ $key }}]" value="{{ $value }}" class="form-control">
                        @endif
                        @if(! empty($field['description']))
                        <small style="display:block;color:#666;margin-top:4px;">{{ $field['description'] }}</small>
                        @endif
                    </div>
                @empty
                    <div class="form-group">
                        <label class="form-label">{{ __('admin.registrars.config_json') }}</label>
                        <textarea name="settings_json" rows="4" class="form-control" placeholder='{"key":"value"}'></textarea>
                    </div>
                @endforelse

                <button type="submit" class="btn btn-primary btn-sm" style="margin-top:8px;">{{ __('admin.gateways.save_settings') }}</button>
            </form>

            @if($gw->vaults_cards)
                {{-- This gateway can keep a customer's card, which is the only
                     thing automatic payment can charge. The switch for it lives
                     on the general settings screen, so the operator configuring
                     Stripe would otherwise have no way of knowing it exists. --}}
                <div style="margin-top:12px;padding-top:12px;border-top:1px solid #e5e7eb;font-size:12px;color:#666;">
                    <span class="badge {{ $autoChargeOn ? 'badge-active' : 'badge-cancelled' }}">
                        {{ $autoChargeOn ? __('common.status.active') : __('common.status.inactive') }}
                    </span>
                    {{ __('admin.gateways.auto_charge_note') }}
                    <a href="{{ route('admin.settings.general') }}#auto-charge">{{ __('admin.gateways.auto_charge_link') }}</a>
                </div>
            @endif
        </div>
    </details>
@endforeach
</div>
@endforeach

<style>
    .gw-card summary::-webkit-details-marker { display: none; }
    .gw-card[open] .gw-chevron { transform: rotate(90deg); }
</style>
@endsection
