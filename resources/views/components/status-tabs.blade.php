@props(['items' => [], 'active' => '', 'route' => '', 'query' => []])

{{-- One status filter, everywhere the same: the underline tabs the ticket,
     service, order and invoice lists each copy-pasted, and the client and
     domain lists answered with a dropdown instead. Lists whose filter needs
     more than a status (search, group, registrar, sort) keep their form for
     the rest and show these tabs for the status. The slot carries whatever
     a page appends at the right edge, like the tickets' guests-only pill. --}}
<div data-status-tabs style="margin-bottom:16px;border-bottom:1px solid #ddd;display:flex;gap:0;flex-wrap:wrap;">
    @foreach($items as $value => $label)
    @php($isActive = (string) $value === (string) $active)
    <a href="{{ route($route, array_merge(array_filter($query, fn ($v) => $v !== '' && $v !== null), ['status' => $value])) }}"
       style="display:inline-block;padding:8px 16px;font-size:13px;text-decoration:none;color:{{ $isActive ? '#1a4d80' : '#666' }};font-weight:{{ $isActive ? '700' : '400' }};border-bottom:{{ $isActive ? '3px solid #1a4d80' : '3px solid transparent' }};margin-bottom:-1px;">
        {{ $label }}
    </a>
    @endforeach
    {{ $slot }}
</div>
