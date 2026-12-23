@extends("admin.layouts.app")
@section("title", $pageTitle ?? __("admin.modules.type_server"))
@section("content")

@php
    $rows = $groups['server'] ?? collect();
@endphp

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <div>
        <h1 style="margin:0;"><i class="fas {{ $pageIcon ?? 'fa-server' }}"></i> {{ $pageTitle ?? __('admin.modules.type_server') }}</h1>
        <p style="font-size:13px;color:var(--pn-muted);margin:4px 0 0;">{{ $pageDescription ?? __('admin.modules.server_description') }}</p>
    </div>
    <a href="{{ route('admin.config.servers') }}" class="btn btn-default btn-sm">{{ __('admin.modules.configure') }}</a>
</div>

@if($rows->isEmpty())
<div class="card"><div class="card-body" style="text-align:center;padding:48px;">
    <p style="color:var(--pn-muted);margin:0;">{{ __('admin.modules.none') }}</p>
</div></div>
@else
{{-- The modules in use first, the rest below. --}}
@php
    $sections = array_filter([
        __('common.status.active') => $rows->filter(fn ($row) => $row->active),
        __('common.status.inactive') => $rows->reject(fn ($row) => $row->active),
    ], fn ($section) => $section->isNotEmpty());
@endphp
@foreach($sections as $heading => $section)
<h2 class="modules-section" style="font-size:15px;font-weight:600;margin:{{ $loop->first ? '0' : '24px' }} 0 10px;">{{ $heading }} <span style="color:var(--pn-muted);font-weight:400;">({{ $section->count() }})</span></h2>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:15px;align-items:start;">
    @foreach($section as $row)
    <details class="card gw-card" style="overflow:hidden;" data-module="server/{{ $row->key }}">
        <summary style="cursor:pointer;display:flex;align-items:center;gap:10px;padding:12px 16px;list-style:none;">
            <span class="gw-chevron" style="display:inline-block;transition:transform .2s;color:#999;">&#9656;</span>
            <span style="flex:1;font-weight:600;min-width:0;">
                {{ $row->label }}
                <span style="font-family:monospace;font-size:11px;color:var(--pn-muted);font-weight:400;">{{ $row->key }}</span>
            </span>
            <span class="badge {{ $row->active ? 'badge-active' : 'badge-cancelled' }}">{{ $row->active ? __('common.status.active') : __('common.status.inactive') }}</span>
        </summary>
        <div style="padding:0 16px 16px;border-top:1px solid #e5e7eb;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:12px 0;">
                <span class="badge {{ $row->third_party ? 'badge-pending' : 'badge-draft' }}">{{ $row->third_party ? __('admin.modules.source_third_party') : __('admin.modules.source_core') }}</span>
                <span style="font-size:12px;color:var(--pn-muted);">{{ __('admin.modules.col_usage') }}: <b>{{ $row->in_use }}</b></span>
            </div>

            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <form method="POST" action="{{ route('admin.config.modules.toggle', ['server', $row->key]) }}" style="display:inline;">
                    @csrf
                    <input type="hidden" name="active" value="{{ $row->active ? '0' : '1' }}">
                    @if($row->active)
                        <button type="submit" class="btn btn-default btn-sm" @if($row->in_use > 0) disabled title="{{ __('admin.modules.in_use_cannot_disable', ['count' => $row->in_use]) }}" @endif>{{ __('admin.modules.switch_off') }}</button>
                    @else
                        <button type="submit" class="btn btn-primary btn-sm">{{ __('admin.modules.switch_on') }}</button>
                    @endif
                </form>
                <a href="{{ route('admin.config.servers') }}" class="btn btn-default btn-sm">{{ __('admin.modules.configure') }}</a>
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
