@props([
    'title' => '',
    'subtitle' => '',
    'segments' => [],
    'centerValue' => '0',
    'centerLabel' => '',
    'ariaLabel' => '',
    'footerText' => '',
    'footerHref' => null,
    'footerLabel' => null,
])

@php
    use App\Support\MonitorFormat;

    $total = (int) collect($segments)->sum('count');
    $radius = 46;
    $circumference = 2 * pi() * $radius;
    $nonZero = collect($segments)->filter(fn ($s) => (int) $s['count'] > 0)->count();
    $gap = $nonZero > 1 ? 2.2 : 0;
    $cursor = 0.0;
@endphp

<article {{ $attributes->merge(['class' => 'panel donut-card']) }}>
    <header class="donut-card-head">
        <div>
            <h3>{{ $title }}</h3>
            @if($subtitle !== '')
                <p>{{ $subtitle }}</p>
            @endif
        </div>
    </header>

    <div class="donut-card-body">
        <div class="donut-visual">
            <svg viewBox="0 0 120 120" role="img" aria-label="{{ $ariaLabel }}">
                <circle cx="60" cy="60" r="{{ $radius }}" fill="none" stroke="#edf3f3" stroke-width="16"></circle>
                @if($total > 0)
                    @foreach($segments as $seg)
                        @if((int) $seg['count'] > 0)
                            @php
                                $len = ($seg['count'] / $total) * $circumference;
                                $dash = max(0.5, $len - $gap);
                                $offset = -$cursor;
                                $cursor += $len;
                                $pct = round(($seg['count'] / $total) * 100, 1);
                            @endphp
                            <circle
                                class="donut-seg"
                                cx="60"
                                cy="60"
                                r="{{ $radius }}"
                                fill="none"
                                stroke="{{ $seg['color'] }}"
                                stroke-width="16"
                                stroke-dasharray="{{ round($dash, 2) }} {{ round($circumference, 2) }}"
                                stroke-dashoffset="{{ round($offset, 2) }}"
                                transform="rotate(-90 60 60)"
                            >
                                <title>{{ $seg['label'] }}: {{ $seg['count'] }} ({{ MonitorFormat::percentageId($pct) }}%)</title>
                            </circle>
                        @endif
                    @endforeach
                @endif
            </svg>
            <div class="donut-center">
                <strong>{{ $centerValue }}</strong>
                <span>{{ $centerLabel }}</span>
            </div>
        </div>

        <div class="donut-legend">
            @foreach($segments as $seg)
                @php
                    $pct = $total > 0 ? round(($seg['count'] / $total) * 100, 1) : 0;
                @endphp
                <div class="donut-legend-row {{ (int) $seg['count'] === 0 ? 'is-zero' : '' }}">
                    <span class="donut-legend-label">
                        <span class="donut-legend-dot" style="background: {{ $seg['color'] }};"></span>
                        {{ $seg['label'] }}
                    </span>
                    <span class="donut-legend-val">
                        {{ $seg['count'] }}<small>({{ MonitorFormat::percentageId($pct) }}%)</small>
                    </span>
                </div>
            @endforeach
        </div>
    </div>

    @if($footerText !== '' || $footerHref)
        <footer class="donut-card-foot">
            <span>{{ $footerText }}</span>
            @if($footerHref)
                <a class="text-link" href="{{ $footerHref }}">
                    {{ $footerLabel }}
                    <svg aria-hidden="true" class="icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M4.5 12h14m-5-5 5 5-5 5"></path>
                    </svg>
                </a>
            @endif
        </footer>
    @endif
</article>
