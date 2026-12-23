@extends("admin.layouts.app")
@section("title", __("admin.addon_modules.title"))
@section("content")

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <div>
        <h1 style="margin:0;"><i class="fas fa-puzzle-piece"></i> {{ __('admin.addon_modules.title') }}</h1>
        <p style="font-size:13px;color:var(--pn-muted);margin:4px 0 0;">{{ __('admin.addon_modules.description') }}</p>
    </div>
</div>

@if($addons->isEmpty())
<div class="card"><div class="card-body" style="text-align:center;padding:48px;">
    <p style="color:var(--pn-muted);">{{ __('admin.addon_modules.no_modules') }}</p>
</div></div>
@else
{{-- The add-ons in use first, the rest below. --}}
@php
    $sections = array_filter([
        __('common.status.active') => $addons->filter(fn ($addon, $name) => $statuses[$name] ?? false),
        __('common.status.inactive') => $addons->reject(fn ($addon, $name) => $statuses[$name] ?? false),
    ], fn ($section) => $section->isNotEmpty());
@endphp
@foreach($sections as $heading => $section)
<h2 class="modules-section" style="font-size:15px;font-weight:600;margin:{{ $loop->first ? '0' : '24px' }} 0 10px;">{{ $heading }} <span style="color:var(--pn-muted);font-weight:400;">({{ $section->count() }})</span></h2>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:15px;align-items:start;">
    @foreach($section as $name => $addon)
    <details class="card gw-card" style="overflow:hidden;">
        <summary style="cursor:pointer;display:flex;align-items:center;gap:10px;padding:12px 16px;list-style:none;">
            <span class="gw-chevron" style="display:inline-block;transition:transform .2s;color:#999;">&#9656;</span>
            <span style="flex:1;font-weight:600;min-width:0;">
                {{ $addon->getDisplayName() }}
                <span style="font-size:11px;color:var(--pn-muted);font-weight:400;">v{{ $addon->getVersion() }}</span>
            </span>
            <span class="badge {{ ($statuses[$name] ?? false) ? 'badge-active' : 'badge-cancelled' }}">
                {{ ($statuses[$name] ?? false) ? __('common.status.active') : __('common.status.inactive') }}
            </span>
        </summary>
        <div style="padding:0 16px 16px;border-top:1px solid #e5e7eb;">
            <p style="font-size:13px;color:var(--pn-muted);margin:12px 0;">{{ $addon->getDescription() }}</p>
            @if(isset($pending[$name]))
            <div class="alert alert-warning" style="font-size:12px;margin:0 0 12px;">{{ __('admin.addon_modules.upgrade_pending', ['from' => $pending[$name]['from'], 'to' => $pending[$name]['to']]) }} <code>php artisan pnlcs:addons-upgrade</code></div>
            @endif
            <div style="font-size:12px;margin-bottom:12px;">
                <span>{{ __('admin.addon_modules.author') }}: <b>{{ $addon->getAuthor() }}</b></span>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <form method="POST" action="{{ route('admin.config.addons.modules.toggle', $name) }}" style="display:inline;">
                    @csrf
                    @if($statuses[$name] ?? false)
                        <button type="submit" class="btn btn-sm" style="background:#c43c35;color:#fff;">{{ __('admin.addon_modules.deactivate') }}</button>
                        <a href="{{ route('admin.config.addons.modules.show', $name) }}" class="btn btn-sm btn-primary">{{ __('admin.addon_modules.open') }}</a>
                    @else
                        <button type="submit" class="btn btn-sm" style="background:#46a546;color:#fff;">{{ __('admin.addon_modules.activate') }}</button>
                    @endif
                </form>
            </div>
        </div>
    </details>
    @endforeach
</div>
@endforeach
@endif

<style>
    .gw-card summary::-webkit-details-marker { display: none; }
    .gw-card[open] .gw-chevron { transform: rotate(90deg); }
</style>
@endsection
