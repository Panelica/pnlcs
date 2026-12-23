@props(['route', 'items', 'active' => '', 'query' => []])

{{-- The status filter of the admin lists. "items" maps a status to its label,
     '' standing for all of them; "query" holds the other filters of the list a
     tab keeps. The sort needs no place in it: ListSorting remembers that. The
     slot is for what a page adds at the right edge. --}}
<div data-status-tabs style="margin-bottom:16px;border-bottom:1px solid #ddd;display:flex;gap:0;flex-wrap:wrap;">
    @foreach ($items as $value => $label)
    @php
        $isActive = is_scalar($active ?? '') && (string) $value === (string) $active;
    @endphp
    <a href="{{ route($route, array_filter(['status' => $value] + $query, 'filled')) }}"
       style="display:inline-block;padding:8px 16px;font-size:13px;text-decoration:none;color:{{ $isActive ? '#1a4d80' : '#666' }};font-weight:{{ $isActive ? '700' : '400' }};border-bottom:{{ $isActive ? '3px solid #1a4d80' : '3px solid transparent' }};margin-bottom:-1px;">
        {{ $label }}
    </a>
    @endforeach
    {{ $slot }}
</div>
