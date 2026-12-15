@extends('admin.layouts.app')
@section('title', __('admin.module_platform.title'))
@section('content')

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <div>
        <h1 style="margin:0;"><i class="fas fa-cubes"></i> {{ __('admin.module_platform.title') }}</h1>
        <p style="font-size:13px;color:var(--pn-muted);margin:4px 0 0;">{{ __('admin.module_platform.subtitle') }}</p>
    </div>
    <a href="{{ route('admin.config.server-modules') }}" class="btn btn-default btn-sm">{{ __('admin.modules.title') }}</a>
</div>

<div class="card">
    <div class="card-body" style="font-size:13px;">
        {{ __('admin.module_platform.summary', ['platform' => $platform, 'total' => $total]) }}
    </div>
</div>

@forelse($grouped as $type => $rows)
<div class="card" style="margin-top:15px;">
    <div class="card-header"><strong>{{ __('admin.modules.type_'.$type) }}</strong></div>
    <div class="card-body" style="padding:0;overflow-x:auto;">
        <table class="data-table" style="margin:0;">
            <thead>
                <tr>
                    <th>{{ __('admin.module_platform.col_module') }}</th>
                    <th>{{ __('admin.module_platform.col_source') }}</th>
                    <th>{{ __('admin.module_platform.col_config') }}</th>
                    <th>{{ __('admin.module_platform.col_fields') }}</th>
                    <th>{{ __('admin.module_platform.col_declares') }}</th>
                    <th>{{ __('admin.module_platform.col_capabilities') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $row)
                <tr data-module="{{ $row['type'] }}/{{ $row['name'] }}">
                    <td>
                        <strong>{{ $row['name'] }}</strong>
                        @if($row['product_card'])
                        <span class="badge badge-pending" style="margin-inline-start:6px;">{{ __('admin.module_platform.product_card') }}</span>
                        @endif
                    </td>
                    <td>
                        <span class="badge {{ $row['source'] === 'manifest' ? 'badge-pending' : 'badge-draft' }}">
                            {{ $row['source'] === 'manifest' ? __('admin.module_platform.manifest') : __('admin.modules.source_core') }}
                        </span>
                    </td>
                    <td>
                        @if($row['error'])
                        <span class="badge badge-cancelled">{{ __('admin.module_platform.error') }}</span>
                        @else
                        <span class="badge {{ $row['platform'] ? 'badge-active' : 'badge-cancelled' }}">
                            {{ $row['platform'] ? __('admin.module_platform.platform') : __('admin.module_platform.legacy') }}
                        </span>
                        @endif
                    </td>
                    <td style="font-variant-numeric:tabular-nums;white-space:nowrap;">
                        @foreach($row['fields'] as $scope => $count)
                        {{ __('admin.module_platform.scope_'.$scope) }}: {{ $count }}@if(! $loop->last) &middot; @endif
                        @endforeach
                    </td>
                    <td data-declares="{{ implode(',', $row['declares']) }}">
                        @forelse($row['declares'] as $part)
                        {{ __('admin.module_platform.declares_'.$part) }}@if(! $loop->last) &middot; @endif
                        @empty
                        —
                        @endforelse
                    </td>
                    <td>{{ $row['capabilities'] === [] ? '—' : implode(', ', $row['capabilities']) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@empty
<div class="card" style="margin-top:15px;">
    <div class="card-body" style="text-align:center;padding:40px;color:var(--pn-muted);">{{ __('admin.module_platform.empty') }}</div>
</div>
@endforelse

@endsection
