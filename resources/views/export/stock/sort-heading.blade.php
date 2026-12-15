@php
    $ascending = $column.'_asc';
    $descending = $column.'_desc';
    $active = $currentSort === $ascending || $currentSort === $descending;
    $nextSort = $currentSort === $ascending ? $descending : $ascending;
    $direction = $currentSort === $ascending ? 'ascending' : 'descending';
    $icon = $active ? ($currentSort === $ascending ? 'bi-sort-up' : 'bi-sort-down') : 'bi-arrow-down-up';
    $sortUrl = route($sortRoute, array_filter(array_replace($sortParams, [$sortParam => $nextSort]), fn ($value) => filled($value)));
@endphp
<th scope="col" @if($active) aria-sort="{{ $direction }}" @endif>
    <a href="{{ $sortUrl }}"
       class="export-stock-sort-link{{ $active ? ' is-active' : '' }}" data-stock-sort="{{ $column }}">
        {{ $label }} <i class="bi {{ $icon }}" aria-hidden="true"></i>
        <span class="visually-hidden">{{ $nextSort === $ascending ? 'Urutkan naik' : 'Urutkan turun' }}</span>
    </a>
</th>
