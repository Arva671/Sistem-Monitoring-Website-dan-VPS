@props(['variant' => 'total', 'empty' => false])

@php
    $series = [
        'total' => '0,26 11,26 21,19 32,22 43,13 53,16 65,7 77,9 92,3',
        'online' => '0,29 11,24 22,27 33,14 45,18 56,9 67,13 78,6 92,5',
        'problem' => '0,26 12,26 23,25 33,12 44,20 55,18 67,20 79,9 92,10',
        'vps' => '0,28 11,26 23,26 34,24 46,24 58,15 69,18 80,11 92,11',
        'flat' => '0,31 15,31 30,31 46,31 61,31 76,31 92,31',
    ];
    $points = $empty ? $series['flat'] : ($series[$variant] ?? $series['total']);
    $segments = explode(' ', $points);
    $pathPoints = collect($segments)
        ->map(fn ($pt, $idx) => ($idx === 0 ? 'M' : 'L') . $pt)
        ->implode(' ');
@endphp

<svg class="sparkline" aria-hidden="true" width="85" height="38" viewBox="0 0 92 38" fill="none">
    <path d="{{ $pathPoints }} L92,38 L0,38Z" fill="currentColor" opacity=".09"></path>
    <polyline points="{{ $points }}" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" opacity=".72"></polyline>
</svg>
