@extends("admin.layouts.app")

@section("title", __("admin.ssl_module_configuration"))

@section("content")
<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <h1 style="margin:0;"><i class="fas fa-lock"></i> {{ __('admin.ssl_modules.title') }}</h1>
    <a href="{{ route('admin.config.servers') }}" class="btn btn-default btn-sm">{{ __('common.actions.back') }}</a>
</div>

{{-- The SSL modules in use first, the rest below. --}}
@php
    $sections = array_filter([
        __('common.status.active') => collect($modules)->filter(fn ($module, $name) => $active[$name] ?? false),
        __('common.status.inactive') => collect($modules)->reject(fn ($module, $name) => $active[$name] ?? false),
    ], fn ($section) => $section->isNotEmpty());
@endphp
@foreach($sections as $heading => $section)
<h2 class="modules-section" style="font-size:15px;font-weight:600;margin:{{ $loop->first ? '0' : '24px' }} 0 10px;">{{ $heading }} <span style="color:var(--pn-muted);font-weight:400;">({{ $section->count() }})</span></h2>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:15px;align-items:start;">
@foreach($section as $name => $module)
<details class="card gw-card" style="overflow:hidden;">
    <summary style="cursor:pointer;display:flex;align-items:center;gap:10px;padding:12px 16px;list-style:none;">
        <span class="gw-chevron" style="display:inline-block;transition:transform .2s;color:#999;">&#9656;</span>
        <span style="flex:1;font-weight:600;">{{ ucfirst($name) }}</span>
        <span class="badge {{ ($active[$name] ?? false) ? 'badge-active' : 'badge-suspended' }}">{{ ($active[$name] ?? false) ? __('common.status.active') : __('common.status.inactive') }}</span>
    </summary>
    <div style="padding:0 16px 16px;border-top:1px solid #e5e7eb;">
        <form method="POST" action="{{ route('admin.config.sslModules.toggle', $name) }}" style="margin:12px 0;">
            @csrf
            <input type="hidden" name="active" value="{{ ($active[$name] ?? false) ? '0' : '1' }}">
            @if($active[$name] ?? false)
                <button type="submit" class="btn btn-default btn-sm" @if(($usage[$name] ?? 0) > 0) disabled title="{{ __('admin.modules.in_use_cannot_disable', ['count' => $usage[$name] ?? 0]) }}" @endif>{{ __('admin.modules.switch_off') }}</button>
            @else
                <button type="submit" class="btn btn-primary btn-sm">{{ __('admin.modules.switch_on') }}</button>
            @endif
        </form>

        <form method="POST" action="{{ route('admin.config.testSslConnection', $name) }}" style="margin:12px 0;">
            @csrf
            <button type="submit" class="btn btn-default btn-sm">{{ __('common.actions.test_connection') }}</button>
        </form>

        <form method="POST" action="{{ route('admin.config.updateSslModuleSettings', $name) }}">
            @csrf
            @foreach(($fields[$name] ?? []) as $field)
                @php
                    $key = $field['name'];
                    $type = $field['type'] ?? 'text';
                    $value = $settings[$name][$key] ?? ($field['default'] ?? '');
                @endphp
                <div class="form-group">
                    <label class="form-label">{{ $field['label'] ?? ucfirst(str_replace('_', ' ', $key)) }}</label>
                    @if(in_array($type, ['checkbox', 'bool', 'boolean'], true))
                        <div class="form-check">
                            <input type="hidden" name="settings[{{ $key }}]" value="0">
                            <input type="checkbox" name="settings[{{ $key }}]" class="form-check-input" value="1"
                                {{ (string) $value === '1' ? 'checked' : '' }}>
                            <label class="form-check-label">{{ __('common.status.enabled') }}</label>
                        </div>
                    @elseif(in_array($type, ['password', 'secret'], true))
                        {{-- Never echoed back: blank keeps the stored password. --}}
                        <input type="password" name="settings[{{ $key }}]" class="form-control" value="" autocomplete="new-password"
                            placeholder="{{ (string) ($settings[$name][$key] ?? '') !== '' ? __('admin.settings.smtp_password_keep') : '' }}"
                            {{ !empty($field['required']) && (string) ($settings[$name][$key] ?? '') === '' ? 'required' : '' }}>
                    @elseif($type === 'textarea')
                        <textarea name="settings[{{ $key }}]" rows="3" class="form-control" {{ !empty($field['required']) ? 'required' : '' }}>{{ $value }}</textarea>
                    @elseif($type === 'select')
                        <select name="settings[{{ $key }}]" class="form-control" {{ !empty($field['required']) ? 'required' : '' }}>
                            @foreach(($field['options'] ?? []) as $optValue => $optLabel)
                                <option value="{{ $optValue }}" {{ (string) $value === (string) $optValue ? 'selected' : '' }}>{{ $optLabel }}</option>
                            @endforeach
                        </select>
                    @else
                        <input type="text" name="settings[{{ $key }}]" class="form-control"
                            value="{{ $value }}"
                            {{ !empty($field['required']) ? 'required' : '' }}>
                    @endif
                    @if(! empty($field['description']))
                        <small style="display:block;color:#666;margin-top:4px;">{{ $field['description'] }}</small>
                    @endif
                </div>
            @endforeach
            <button type="submit" class="btn btn-primary btn-sm">{{ __('admin.ssl_modules.save_settings') }}</button>
        </form>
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
