@extends("admin.layouts.app")
@section("title", __("admin.products.title"))
@section("content")

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <h1>{{ __('admin.services.title') }}</h1>
    <form method="GET" action="{{ route('admin.services.index') }}" style="display:flex;gap:6px;">
        @if(request('status'))<input type="hidden" name="status" value="{{ request('status') }}">@endif
        <input type="search" name="q" value="{{ request('q') }}" class="form-control" style="width:280px;" placeholder="{{ __('admin.services.search_placeholder') }}" aria-label="{{ __('admin.services.search_placeholder') }}">
        <button type="submit" class="btn btn-default btn-sm">{{ __('common.actions.search') }}</button>
    </form>
</div>

@php
    $adminTabs = ['' => __('common.form.all')] + collect(['active', 'suspended', 'terminated', 'pending', 'cancelled'])->mapWithKeys(fn ($v) => [$v => status_label($v)])->all();
    $adminQuery = ['q' => request('q')];
@endphp

<!-- Status Filter Tabs -->
<x-status-tabs :items="$adminTabs" :active="request('status', '')" :route="'admin.services.index'" :query="$adminQuery">
</x-status-tabs>

<!-- Table -->
<div class="card">
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('common.table.id') }}</th>
                <x-sort-heading :sorting="$sorting" column="product" :label="__('common.table.product')" />
                <x-sort-heading :sorting="$sorting" column="client" :label="__('common.table.client')" />
                <th>{{ __('common.table.domain') }}</th>
                <th>{{ __('common.table.billing_cycle') }}</th>
                <x-sort-heading :sorting="$sorting" column="amount" :label="__('common.table.amount')" style="text-align:right;" />
                <x-sort-heading :sorting="$sorting" column="next_due" :label="__('admin.services.next_due')" />
                <x-sort-heading :sorting="$sorting" column="status" :label="__('common.table.status')" />
                <th>{{ __('common.table.actions') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($services as $service)
            @php
            $badgeClass = match(strtolower($service->status ?? "")) {
                "active"     => "badge-active",
                "pending"    => "badge-pending",
                "suspended"  => "badge-suspended",
                "terminated" => "badge-terminated",
                "cancelled"  => "badge-cancelled",
                default      => "badge-cancelled",
            };
            @endphp
            <tr>
                <td style="color:#666;font-family:monospace;font-size:12px;">{{ $service->id }}</td>
                <td style="font-weight:500;">{{ $service->product?->name ?? "N/A" }}</td>
                <td>
                    @if($service->client)
                    <a href="{{ route("admin.clients.show", $service->client_id) }}" style="color:#337ab7;text-decoration:none;">{{ $service->client->full_name }}</a>
                    @else N/A @endif
                </td>
                <td style="font-family:monospace;font-size:12px;color:#666;">{{ $service->domain ?? "-" }}@if($service->primaryIp())<div>{{ $service->primaryIp() }}</div>@endif</td>
                <td style="color:#666;">{{ ucfirst($service->billing_cycle ?? "-") }}</td>
                <td style="text-align:right;font-weight:500;">{{ money_fmt($service->amount) }}</td>
                <td style="color:#666;">{{ $service->next_due_date?->format(date_fmt()) ?? "-" }}</td>
                <td><span class="badge {{ $badgeClass }}">{{ status_label($service->status ?? "") }}</span></td>
                <td>
                    <a href="{{ route("admin.services.show", $service) }}" class="btn btn-default btn-xs">{{ __('common.actions.view') }}</a>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="9" style="text-align:center;padding:32px;color:#999;">{{ __('admin.services.no_services') }}</td>
            </tr>
            @endforelse
        </tbody>
    </table>
    <div style="padding:10px 16px;border-top:1px solid #e5e7eb;">
        {{ $services->withQueryString()->links() }}
    </div>
</div>

@endsection
