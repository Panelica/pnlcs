{{-- A sidebar section for each addon menu entry that asked for one (`sidebar`),
     shown only while one of that entry's pages is open: the entry is the
     heading and its children are the links. Addresses are compared by path. --}}
@php
    $addonPath = fn (string $url): string => rtrim((string) strtok($url, '?#'), '/');
    $addonHere = $addonPath(request()->url());
    $addonWithin = fn (string $url): bool => $addonPath($url) !== ''
        && ($addonHere === $addonPath($url) || str_starts_with($addonHere, $addonPath($url).'/'));
    $addonSections = collect($adminMenuItems ?? [])->flatten(1)->filter(
        fn (array $item): bool => ($item['sidebar'] ?? false)
            && collect($item['children'])->pluck('url')->push($item['url'])->contains($addonWithin)
    );
@endphp
@foreach($addonSections as $item)
@php
    // The open page's link: the longest child address it lies under. A child
    // that repeats the entry's own address is its home, open only on that page.
    $addonHome = $addonPath($item['url']);
    $addonActive = collect($item['children'])->pluck('url')
        ->filter(fn (string $url): bool => $addonPath($url) === $addonHome ? $addonHere === $addonHome : $addonWithin($url))
        ->sortByDesc(fn (string $url): int => strlen($addonPath($url)))
        ->first();
@endphp
<div class="sidebar-header"><i class="fas {{ $item['icon'] }}"></i> {{ $item['label'] }}</div>
<ul class="menu">
@forelse($item['children'] as $child)
    <li><a href="{{ $child['url'] }}"@if($child['url'] === $addonActive) class="active"@endif>{{ $child['label'] }}@isset($child['badge']) <span class="sb-badge{{ isset($child['badge_style']) ? ' sb-badge-'.$child['badge_style'] : '' }}">{{ $child['badge'] }}</span>@endisset</a></li>
@empty
    <li><a href="{{ $item['url'] }}" class="active">{{ $item['label'] }}</a></li>
@endforelse
</ul>
@endforeach
