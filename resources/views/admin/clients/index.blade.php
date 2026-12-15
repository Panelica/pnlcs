@extends("admin.layouts.app")
@section("title", __("admin.clients.title"))
@section("content")

<div class="page-header">
    <h1>{{ __('admin.clients.title') }}</h1>
    <div style="display:flex;gap:8px;align-items:center;">
        <a href="{{ route("admin.clients.export", request()->only("search", "status", "group_id")) }}" class="btn btn-default btn-sm">
            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>{{ __('common.actions.export_csv') }}</a>
        <a href="{{ route("admin.clients.create") }}" class="btn btn-primary">
            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            {{ __('admin.clients.add_new') }}
        </a>
    </div>
</div>

<!-- Filter Bar -->
<div class="card" style="margin-bottom:16px;">
    <div class="card-body" style="padding:12px 16px;">
        <form method="GET" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
            <div class="form-group" style="margin:0;flex:1;min-width:200px;">
                <label class="form-label">{{ __('common.actions.search') }}</label>
                <input type="text" name="search" value="{{ request("search") }}"
                    placeholder="{{ __('common.placeholder.search_clients') }}"
                    class="form-control">
            </div>
            <div class="form-group" style="margin:0;">
                <label class="form-label">{{ __('admin.clients.status_label') }}</label>
                <select name="status" class="form-control" style="width:auto;">
                    <option value="">{{ __('common.misc.all_statuses') }}</option>
                    <option value="active" {{ request("status") == "active" ? "selected" : "" }}>{{ __('admin.clients.active') }}</option>
                    <option value="inactive" {{ request("status") == "inactive" ? "selected" : "" }}>{{ __('admin.clients.inactive') }}</option>
                    <option value="closed" {{ request("status") == "closed" ? "selected" : "" }}>{{ __('admin.clients.closed') }}</option>
                </select>
            </div>
            <div class="form-group" style="margin:0;">
                <label class="form-label">{{ __('admin.clients.group_label') }}</label>
                <select name="group_id" class="form-control" style="width:auto;">
                    <option value="">{{ __('common.misc.all_groups') }}</option>
                    @foreach($groups as $group)
                    <option value="{{ $group->id }}" {{ request("group_id") == $group->id ? "selected" : "" }}>{{ $group->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group" style="margin:0;">
                <button type="submit" class="btn btn-default">{{ __('common.actions.filter') }}</button>
                @if(request()->hasAny(["search","status","group_id"]))
                <a href="{{ route("admin.clients.index") }}" class="btn btn-default" style="margin-left:4px;">{{ __('common.actions.reset') }}</a>
                @endif
            </div>
        </form>
    </div>
</div>

<!-- Table -->
<div class="card">
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('common.table.id') }}</th>
                <x-sort-heading :sorting="$sorting" column="name" :label="__('common.table.name')" />
                <th>{{ __('common.table.email') }}</th>
                <x-sort-heading :sorting="$sorting" column="company" :label="__('common.table.company')" />
                <th>{{ __('admin.clients.tab_domains') }}</th>
                <x-sort-heading :sorting="$sorting" column="status" :label="__('common.table.status')" />
                <x-sort-heading :sorting="$sorting" column="created" :label="__('common.table.created')" />
                <th>{{ __('common.table.actions') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($clients as $client)
            @php
            $statusVal = is_object($client->status) ? $client->status->value : $client->status;
            $badgeClass = match(strtolower($statusVal)) {
                "active"   => "badge-active",
                "inactive" => "badge-cancelled",
                "closed"   => "badge-terminated",
                default    => "badge-cancelled",
            };
            @endphp
            <tr>
                <td style="color:#666;font-family:monospace;font-size:12px;">{{ $client->id }}</td>
                <td><a href="{{ route("admin.clients.show", $client) }}" style="color:#337ab7;text-decoration:none;font-weight:500;">{{ $client->full_name }}</a></td>
                <td>{{ $client->email }}</td>
                <td>{{ $client->company_name ?? "-" }}</td>
                <td style="font-size:12px;color:#555;max-width:240px;">
                    @php($knownDomains = $client->knownDomains())
                    @if($knownDomains->isNotEmpty())
                        @foreach($knownDomains->take(2) as $knownDomain)
                            <div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:240px;">{{ $knownDomain }}</div>
                        @endforeach
                        @if($knownDomains->count() > 2)
                            <span style="color:#888;" title="{{ $knownDomains->implode(', ') }}">+{{ $knownDomains->count() - 2 }}</span>
                        @endif
                    @else
                        -
                    @endif
                </td>
                <td><span class="badge {{ $badgeClass }}">{{ status_label($statusVal) }}</span></td>
                <td style="color:#666;">{{ $client->created_at->format(date_fmt()) }}</td>
                <td>
                    <a href="{{ route("admin.clients.show", $client) }}" class="btn btn-default btn-xs">{{ __('common.actions.view') }}</a>
                    <a href="{{ route("admin.clients.edit", $client) }}" class="btn btn-default btn-xs">{{ __('common.actions.edit') }}</a>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="7" style="text-align:center;padding:32px;color:#999;">{{ __('admin.clients.no_clients') }}</td>
            </tr>
            @endforelse
        </tbody>
    </table>
    <div style="padding:10px 16px;border-top:1px solid #e5e7eb;">
        {{ $clients->withQueryString()->links() }}
    </div>
</div>

@endsection
