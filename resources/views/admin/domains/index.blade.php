@extends("admin.layouts.app")
@section("title", __("admin.domains.title"))
@section("content")

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <h1 style="display:flex;align-items:center;gap:8px;">
        <i class="fas fa-globe" style="color:#337ab7;" aria-hidden="true"></i>
        {{ __('admin.domains.title') }}
        <span class="badge badge-pending" style="font-size:12px;font-weight:600;">{{ $domains->total() }}</span>
    </h1>
    <a href="{{ route('admin.domains.searches') }}" class="btn btn-default btn-sm">
        <i class="fas fa-search" aria-hidden="true"></i> {{ __('admin.domain_searches.title') }}
    </a>
</div>

<!-- Filter Bar -->
<div class="card" style="margin-bottom:16px;">
    <div class="card-body" style="padding:12px 16px;">
        <form method="GET" action="{{ route("admin.domains.index") }}" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
            <div class="form-group" style="margin:0;flex:1;min-width:180px;">
                <label class="form-label">{{ __('common.actions.search') }}</label>
                <input type="text" name="search" value="{{ request("search") }}"
                    placeholder="{{ __('admin.domains.search_placeholder') }}" class="form-control">
            </div>
            <div class="form-group" style="margin:0;">
                <label class="form-label">{{ __('admin.domains.status_label') }}</label>
                <select name="status" class="form-control" style="width:auto;">
                    <option value="">{{ __('common.misc.all_statuses') }}</option>
                    @foreach($statuses as $s)
                    <option value="{{ $s }}" {{ request("status") == $s ? "selected" : "" }}>{{ status_label($s) }}</option>
                    @endforeach
                </select>
            </div>
            @if($registrars->count() > 0)
            <div class="form-group" style="margin:0;">
                <label class="form-label">{{ __('admin.domains.registrar_label') }}</label>
                <select name="registrar" class="form-control" style="width:auto;">
                    <option value="">{{ __('admin.domains.all_registrars') }}</option>
                    @foreach($registrars as $r)
                    <option value="{{ $r }}" {{ request("registrar") == $r ? "selected" : "" }}>{{ ucfirst($r) }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="form-group" style="margin:0;">
                <label class="form-label">{{ __('admin.domains.sort') }}</label>
                <select name="sort" class="form-control" style="width:auto;">
                    <option value="created_at" {{ request("sort","created_at") == "created_at" ? "selected" : "" }}>{{ __('admin.domains.sort_created') }}</option>
                    <option value="expiry_date" {{ request("sort") == "expiry_date" ? "selected" : "" }}>{{ __('admin.domains.sort_expiry') }}</option>
                    <option value="registration_date" {{ request("sort") == "registration_date" ? "selected" : "" }}>{{ __('admin.domains.sort_registration') }}</option>
                    <option value="domain" {{ request("sort") == "domain" ? "selected" : "" }}>{{ __('admin.domains.sort_domain') }}</option>
                </select>
            </div>
            <div class="form-group" style="margin:0;">
                <button type="submit" class="btn btn-default"><i class="fas fa-filter" aria-hidden="true"></i> {{ __('common.actions.filter') }}</button>
                @if(request()->hasAny(["search","status","registrar","sort"]))
                <a href="{{ route("admin.domains.index") }}" class="btn btn-default" style="margin-left:4px;"><i class="fas fa-undo" aria-hidden="true"></i> {{ __('common.actions.reset') }}</a>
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
                <th>{{ __('common.table.domain') }}</th>
                <th>{{ __('common.table.client') }}</th>
                <th>{{ __('common.table.registrar') }}</th>
                <th>{{ __('admin.domains.registered') }}</th>
                <th>{{ __('admin.domains.expires') }}</th>
                <th>{{ __('common.table.status') }}</th>
                <th>{{ __('common.table.actions') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($domains as $domain)
            @php
            $expirySoon = $domain->expiry_date && $domain->expiry_date->diffInDays(now()) <= 30 && $domain->expiry_date->isFuture();
            $expired = $domain->expiry_date && $domain->expiry_date->isPast();
            $statusKey = strtolower((string) ($domain->status ?? ""));
            $badgeClass = match($statusKey) {
                "active"  => "badge-active",
                "pending", "grace" => "badge-pending",
                "expired", "redemption" => "badge-terminated",
                default   => "badge-cancelled",
            };
            $statusIcon = [
                "active" => "fa-check-circle",
                "pending" => "fa-hourglass-half",
                "grace" => "fa-clock",
                "redemption" => "fa-exclamation-triangle",
                "expired" => "fa-times-circle",
                "cancelled" => "fa-ban",
                "transferred_away" => "fa-exchange-alt",
            ][$statusKey] ?? "fa-circle";
            @endphp
            <tr>
                <td style="font-family:monospace;font-size:13px;font-weight:500;">{{ $domain->domain }}</td>
                <td>
                    @if($domain->client)
                    <a href="{{ route("admin.clients.show", $domain->client_id) }}" style="color:#337ab7;text-decoration:none;">{{ $domain->client->full_name }}</a>
                    @else N/A @endif
                </td>
                <td style="color:#666;">{{ ucfirst($domain->registrar ?? "-") }}</td>
                <td style="color:#666;">{{ $domain->registration_date?->format(date_fmt()) ?? "-" }}</td>
                <td style="color:{{ $expired ? "#c43c35" : ($expirySoon ? "#d68100" : "#666") }};font-weight:{{ ($expired || $expirySoon) ? "600" : "400" }};">
                    {{ $domain->expiry_date?->format(date_fmt()) ?? "-" }}
                    @if($expirySoon) <small style="font-size:11px;">{{ __('admin.domains.expiry_soon') }}</small> @endif
                    @if($expired) <small style="font-size:11px;">{{ __('admin.domains.expiry_past') }}</small> @endif
                </td>
                <td><span class="badge {{ $badgeClass }}" style="display:inline-flex;align-items:center;gap:5px;"><i class="fas {{ $statusIcon }}" aria-hidden="true"></i>{{ status_label($domain->status ?? "") }}</span></td>
                <td style="white-space:nowrap;">
                    <div style="display:flex;gap:6px;align-items:center;">
                        <a href="{{ route("admin.domains.show", $domain) }}" class="btn btn-default btn-xs" title="{{ __('common.actions.view') }}"><i class="fas fa-eye" aria-hidden="true"></i> {{ __('common.actions.view') }}</a>
                        <form method="POST" action="{{ route('admin.domains.destroy', $domain) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('admin.domains.delete_confirm', ['domain' => $domain->domain])))">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-danger btn-xs" title="{{ __('admin.domains.delete') }}"><i class="fas fa-trash-alt" aria-hidden="true"></i> {{ __('admin.domains.delete') }}</button>
                        </form>
                    </div>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="7" style="text-align:center;padding:32px;color:#999;"><i class="fas fa-globe" style="font-size:22px;opacity:.35;display:block;margin-bottom:8px;" aria-hidden="true"></i>{{ __('admin.domains.no_domains') }}</td>
            </tr>
            @endforelse
        </tbody>
    </table>
    <div style="padding:10px 16px;border-top:1px solid #e5e7eb;">
        {{ $domains->withQueryString()->links() }}
    </div>
</div>

@endsection
