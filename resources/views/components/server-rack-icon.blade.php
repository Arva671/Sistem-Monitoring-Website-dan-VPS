@props(['size' => 18])

<svg aria-hidden="true" {{ $attributes->merge(['class' => 'icon']) }} width="{{ $size }}" height="{{ $size }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
    <rect x="3.5" y="4" width="17" height="7" rx="2"></rect>
    <rect x="3.5" y="13" width="17" height="7" rx="2"></rect>
    <path d="M7 7.5h.01M7 16.5h.01M11 7.5h5.5M11 16.5h5.5"></path>
</svg>
