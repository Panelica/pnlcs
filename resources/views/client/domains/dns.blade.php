@extends('client.layouts.app')
@section('title', __('client.domains.dns_title').' - '.$domain->domain)
@section('content')
<div class="pn-page-header">
    <div>
        <h1>{{ __('client.domains.dns_title') }}</h1>
        <p class="text-muted text-sm">{{ $domain->domain }}</p>
    </div>
    <a href="{{ route('client.domains.show', $domain) }}" class="btn btn-default">{{ __('common.actions.back') }}</a>
</div>

<div class="pn-card" style="margin-bottom:16px;">
    <div class="pn-card-body" style="display:flex;gap:16px;align-items:center;flex-wrap:wrap;">
        <div style="flex:1;min-width:240px;">
            <p class="text-sm" style="margin:0 0 4px;">{{ __('client.domains.dns_ns_hint') }}</p>
            @if($domain->nameserverList() !== [])
            <p class="text-muted text-sm" style="margin:0;">{{ __('client.domains.dns_ns_current') }} <span style="font-family:monospace;">{{ implode(', ', $domain->nameserverList()) }}</span></p>
            @endif
        </div>
        <form method="POST" action="{{ route('client.domains.dns.nameservers', $domain) }}" onsubmit="return pnConfirm(event, @js(__('client.domains.dns_ns_confirm')))">
            @csrf
            <button type="submit" class="btn btn-default">{{ __('client.domains.dns_ns_switch') }}</button>
        </form>
    </div>
</div>

<div class="pn-card" style="margin-bottom:16px;">
    <div class="pn-card-header">{{ __('client.domains.dns_add') }}</div>
    <div class="pn-card-body">
        <form method="POST" action="{{ route('client.domains.dns.store', $domain) }}">
            @csrf
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;">
                <div class="form-group">
                    <label class="form-label" for="d-type">{{ __('client.domains.dns_type') }}</label>
                    <select id="d-type" name="type" class="form-control" required>
                        @foreach($types as $t)
                        <option value="{{ $t }}" @selected(old('type') === $t)>{{ $t }}</option>
                        @endforeach
                    </select>
                    @error('type')<div class="text-sm" style="color:var(--danger);margin-top:4px;">{{ $message }}</div>@enderror
                </div>
                <div class="form-group">
                    <label class="form-label" for="d-name">{{ __('client.domains.dns_name') }}</label>
                    <div style="display:flex;align-items:center;gap:4px;">
                        <input id="d-name" name="name" class="form-control" value="{{ old('name') }}" maxlength="255" placeholder="@">
                        <span class="text-muted text-sm">.{{ $domain->domain }}</span>
                    </div>
                    @error('name')<div class="text-sm" style="color:var(--danger);margin-top:4px;">{{ $message }}</div>@enderror
                </div>
                <div class="form-group" style="grid-column:span 2;">
                    <label class="form-label" for="d-content">{{ __('client.domains.dns_content') }}</label>
                    <input id="d-content" name="content" class="form-control" value="{{ old('content') }}" required maxlength="1024">
                    @error('content')<div class="text-sm" style="color:var(--danger);margin-top:4px;">{{ $message }}</div>@enderror
                </div>
                <div class="form-group">
                    <label class="form-label" for="d-priority">{{ __('client.domains.dns_priority') }}</label>
                    <input id="d-priority" name="priority" type="number" min="0" max="65535" class="form-control" value="{{ old('priority') }}">
                    @error('priority')<div class="text-sm" style="color:var(--danger);margin-top:4px;">{{ $message }}</div>@enderror
                </div>
                <div class="form-group">
                    <label class="form-label" for="d-ttl">{{ __('client.domains.dns_ttl') }}</label>
                    <input id="d-ttl" name="ttl" type="number" min="60" max="86400" class="form-control" value="{{ old('ttl', 3600) }}" required>
                    @error('ttl')<div class="text-sm" style="color:var(--danger);margin-top:4px;">{{ $message }}</div>@enderror
                </div>
            </div>
            <p class="text-muted text-sm">{{ __('client.domains.dns_add_hint') }}</p>
            <button type="submit" class="btn btn-primary">{{ __('common.actions.add') }}</button>
        </form>
    </div>
</div>

<div class="pn-card">
    <div class="pn-card-body">
        @if($records === null)
        <p class="text-sm" style="color:var(--warning);margin:0;">{{ __('client.domains.dns_unreadable') }}</p>
        @elseif($records === [])
        <p class="text-muted text-sm" style="margin:0;">{{ __('client.domains.dns_none') }}</p>
        @else
        <table class="pn-table">
            <thead><tr>
                <th>{{ __('client.domains.dns_type') }}</th>
                <th>{{ __('client.domains.dns_name') }}</th>
                <th>{{ __('client.domains.dns_content') }}</th>
                <th>{{ __('client.domains.dns_priority') }}</th>
                <th>{{ __('client.domains.dns_ttl') }}</th>
                <th></th>
            </tr></thead>
            <tbody>
            @foreach($records as $r)
            <tr>
                <td>{{ $r['type'] }}</td>
                <td style="font-family:monospace;">{{ $r['name'] }}</td>
                @if($r['editable'])
                <td colspan="3">
                    <form id="dns-edit-{{ $loop->index }}" method="POST" action="{{ route('client.domains.dns.update', $domain) }}" style="display:flex;gap:8px;align-items:center;">
                        @csrf @method('PUT')
                        <input type="hidden" name="record_id" value="{{ $r['id'] }}">
                        <input type="hidden" name="type" value="{{ $r['type'] }}">
                        <input name="content" class="form-control" style="flex:1;min-width:160px;font-family:monospace;font-size:12px;" value="{{ $r['content'] }}" required maxlength="1024" aria-label="{{ __('client.domains.dns_content') }}">
                        @if($r['priority'] !== null)
                        <input name="priority" type="number" min="0" max="65535" class="form-control" style="width:80px;" value="{{ $r['priority'] }}" required aria-label="{{ __('client.domains.dns_priority') }}">
                        @endif
                        <input name="ttl" type="number" min="60" max="86400" class="form-control" style="width:90px;" value="{{ max(60, $r['ttl']) }}" required aria-label="{{ __('client.domains.dns_ttl') }}">
                    </form>
                </td>
                <td style="text-align:right;white-space:nowrap;">
                    <button type="submit" form="dns-edit-{{ $loop->index }}" class="btn btn-default btn-xs">{{ __('common.actions.save') }}</button>
                    <form method="POST" action="{{ route('client.domains.dns.destroy', $domain) }}" onsubmit="return pnConfirm(event, @js(__('client.domains.dns_confirm_delete')))" style="display:inline;">
                        @csrf @method('DELETE')
                        <input type="hidden" name="record_id" value="{{ $r['id'] }}">
                        <button type="submit" class="btn btn-outline btn-xs">{{ __('common.actions.delete') }}</button>
                    </form>
                </td>
                @else
                <td style="font-family:monospace;font-size:12px;">{{ $r['content'] }}</td>
                <td>{{ $r['priority'] }}</td>
                <td>{{ $r['ttl'] }}</td>
                <td></td>
                @endif
            </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
</div>
@endsection
