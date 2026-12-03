@php
    $name = (string) ($node['name'] ?? '');
    $initials = strtoupper(collect(preg_split('/\s+/', trim($name)) ?: [])->map(fn ($part) => mb_substr($part, 0, 1))->filter()->take(2)->join('')) ?: '?';
    $hue = abs(crc32($name)) % 360;
    $tone = abs(crc32((string) ($node['department_id'] ?? $node['department'] ?? '0'))) % 6;
@endphp
<a class="oc-card" href="{{ $node['url'] }}" data-tone="{{ $tone }}" title="{{ $name }} · {{ $node['role'] }}">
    @if(!empty($node['photo']))
        <img class="oc-av oc-av-img" src="{{ $node['photo'] }}" alt="" loading="lazy" style="--h:{{ $hue }}">
    @else
        <span class="oc-av" style="--h:{{ $hue }}" aria-hidden="true">{{ $initials }}</span>
    @endif
    <span class="oc-meta">
        <strong>{{ $name }}</strong>
        <em>{{ $node['role'] }}</em>
        <small>{{ $node['department'] }}</small>
    </span>
</a>
