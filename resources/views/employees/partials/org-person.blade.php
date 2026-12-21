@php
    $name = (string) ($node['name'] ?? '');
    $initials = strtoupper(collect(preg_split('/\s+/', trim($name)) ?: [])->map(fn ($part) => mb_substr($part, 0, 1))->filter()->take(2)->join('')) ?: '?';
    $hue = abs(crc32($name)) % 360;
    $tone = abs(crc32((string) ($node['department_id'] ?? $node['department'] ?? '0'))) % 6;
    $reports = (int) ($node['reports'] ?? 0);
    $compact = (bool) ($compact ?? false);
@endphp
<a class="oc-card{{ $compact ? ' is-compact' : '' }}" href="{{ $node['url'] }}" data-tone="{{ $tone }}" data-name="{{ $name }}" data-code="{{ $node['code'] ?? '' }}" title="{{ $name }} · {{ $node['role'] }}">
    @if(!empty($node['photo']))
        <img class="oc-av oc-av-img" src="{{ $node['photo'] }}" alt="" loading="lazy" style="--h:{{ $hue }}">
    @else
        <span class="oc-av" style="--h:{{ $hue }}" aria-hidden="true">{{ $initials }}</span>
    @endif
    <span class="oc-meta">
        <strong>{{ $name }}</strong>
        <em>{{ $node['role'] }}</em>
        <small>{{ $node['code'] ?? '' }} · {{ $node['department'] }}</small>
    </span>
    @if($reports > 0)
        <span class="oc-badge" title="{{ trans_choice(':count direct report|:count direct reports', $reports, ['count' => $reports]) }}">{{ $reports }}</span>
    @endif
</a>
