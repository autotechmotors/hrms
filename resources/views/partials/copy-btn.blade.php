@php
    $text = $text ?? null;
    $aria = $aria ?? ($text ?? 'Copy');
    $class = $class ?? '';
    $toast = $toast ?? null;
@endphp
<button
    type="button"
    class="copy-btn {{ $text ? 'has-label' : '' }} {{ $class }}"
    data-copy="{{ $value }}"
    @if($toast) data-copy-toast="{{ $toast }}" @endif
    aria-label="{{ $aria }}"
    title="{{ $aria }}"
>
    <svg class="copy-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <rect x="8" y="8" width="12" height="12" rx="2"/>
        <path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/>
    </svg>
    <svg class="copied-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M5 12.5l5 5L20 7"/>
    </svg>
    @if($text)
        <span class="copy-btn-text">{{ $text }}</span>
    @endif
</button>
