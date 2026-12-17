@extends("admin.layouts.app")
@section("title", $addon->getDisplayName())
@section("content")

<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;">
    <div>
        <h4 style="margin:0;">{{ $addon->getDisplayName() }}</h4>
        <p style="font-size:13px;color:var(--pn-muted);margin:4px 0 0;">{{ $addon->getDescription() }}</p>
    </div>
    <div style="display:flex;gap:8px;align-items:center;">
        <span style="font-size:12px;color:var(--pn-muted);">{{ __('admin.appearance.theme_by', ['version' => $addon->getVersion(), 'author' => $addon->getAuthor()]) }}</span>
        <a href="{{ route('admin.config.addons.modules') }}" class="btn btn-sm btn-outline">{{ __('admin.nav.back') }}</a>
    </div>
</div>

<div class="card">
    <div class="card-body" style="padding:16px;">
        {!! $output !!}
    </div>
</div>

@if(!empty($config))
<div class="card" style="margin-top:16px;">
    <div class="card-header"><span style="font-weight:600;">{{ __('admin.addon_modules.settings') }}</span></div>
    <div class="card-body">
        <form method="POST" action="{{ route('admin.config.addons.modules.settings', $name) }}">
            @csrf
            @php($currentGroup = null)
            @foreach($config as $field)
                @php($key = $field['name'])
                @php($type = $field['type'] ?? 'text')
                @php($group = $field['group'] ?? null)
                @if($group !== $currentGroup)
                    @if($currentGroup !== null)
                        </div></details>
                    @endif
                    @if($group !== null)
                        <details style="margin:16px 0;border:1px solid var(--border);border-radius:6px;">
                            <summary style="cursor:pointer;padding:10px 14px;font-weight:600;">{{ $group }}</summary>
                            <div style="padding:4px 14px 14px;">
                    @endif
                    @php($currentGroup = $group)
                @endif
                <div class="mb-3">
                    <label class="form-label">{{ $field['label'] }}</label>
                    @if($type === 'checkbox')
                        <div class="form-check">
                            <input type="hidden" name="{{ $key }}" value="0">
                            <input type="checkbox" name="{{ $key }}" value="1" class="form-check-input"
                                {{ ($settings[$key] ?? $field['default'] ?? '0') == '1' ? 'checked' : '' }}>
                        </div>
                    @elseif($type === 'textarea' && ! empty($field['secret']))
                        {{-- A secret is never sent back to the browser; empty keeps the stored one. --}}
                        <textarea name="{{ $key }}" class="form-control" rows="3" autocomplete="off"
                            placeholder="{{ ($settings[$key] ?? '') ? __('admin.addon_modules.key_is_set') : '' }}"></textarea>
                    @elseif($type === 'textarea')
                        <textarea name="{{ $key }}" class="form-control" rows="3">{{ $settings[$key] ?? $field['default'] ?? '' }}</textarea>
                    @elseif($type === 'password')
                        <input type="password" name="{{ $key }}" class="form-control" autocomplete="new-password"
                            placeholder="{{ ($settings[$key] ?? '') ? __('admin.addon_modules.key_is_set') : '' }}">
                    @elseif($type === 'select')
                        <select name="{{ $key }}" class="form-control">
                            @foreach($field['options'] ?? [] as $optValue => $optLabel)
                                <option value="{{ $optValue }}" {{ ($settings[$key] ?? $field['default'] ?? '') == $optValue ? 'selected' : '' }}>{{ $optLabel }}</option>
                            @endforeach
                        </select>
                    @else
                        <input type="text" name="{{ $key }}" class="form-control" value="{{ $settings[$key] ?? $field['default'] ?? '' }}">
                    @endif
                    @if(!empty($field['hint']))
                        <div style="font-size:12px;color:var(--pn-muted);margin-top:4px;">{{ $field['hint'] }}</div>
                    @endif
                </div>
            @endforeach
            @if($currentGroup !== null)
                </div></details>
            @endif
            <button type="submit" class="btn btn-primary">{{ __('common.actions.save_changes') }}</button>
        </form>
    </div>
</div>
@endif

@php($changelog = method_exists($addon, 'changelog') ? $addon->changelog() : [])
@if(!empty($changelog))
<div class="card" style="margin-top:16px;">
    <div class="card-header"><span style="font-weight:600;">{{ __('admin.addon_modules.changelog') }}</span></div>
    <div class="card-body" style="padding:16px;">
        @foreach($changelog as $entry)
        <div style="margin-bottom:16px;">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;">
                <strong style="font-size:14px;">v{{ $entry['version'] ?? '' }}</strong>
                @if(!empty($entry['date']))<span style="font-size:12px;color:var(--pn-muted);">{{ $entry['date'] }}</span>@endif
            </div>
            @if(!empty($entry['changes']))
            <ul style="margin:0 0 0 20px;padding:0;font-size:13px;color:var(--pn-muted);">
                @foreach($entry['changes'] as $change)
                <li style="margin:2px 0;">{{ $change }}</li>
                @endforeach
            </ul>
            @endif
        </div>
        @endforeach
    </div>
</div>
@endif

@endsection
