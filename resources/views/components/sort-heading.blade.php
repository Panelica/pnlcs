{{-- A column heading that sorts its list (App\Support\ListSorting). --}}
@props(['sorting', 'column', 'label'])
<th {{ $attributes->merge(['aria-sort' => $sorting->ariaSort($column)]) }}>
    <a href="{{ $sorting->url($column) }}" title="{{ __('admin.sorting.sort_by', ['column' => $label]) }}" style="color:inherit;text-decoration:none;white-space:nowrap;">{{ $label }}{{ $sorting->mark($column) }}</a>
</th>
