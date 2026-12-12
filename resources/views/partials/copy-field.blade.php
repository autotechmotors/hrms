@php
    $label = $label ?? null;
    $value = (string) ($value ?? '');
    $display = array_key_exists('display', get_defined_vars()) ? (string) ($display ?? '') : $value;
    $compact = ! empty($compact);
    $aria = $aria ?? $label ?? 'value';
@endphp
<span class="copy-field {{ $compact ? 'is-compact' : '' }}">
    @if($label)
        <span class="copy-field-label">{{ $label }}</span>
    @endif
    <span class="copy-field-box">
        <code class="copy-field-value">{{ $value !== '' ? $display : '—' }}</code>
        @if($value !== '')
            @include('partials.copy-btn', ['value' => $value, 'aria' => 'Copy '.$aria])
        @endif
    </span>
</span>
