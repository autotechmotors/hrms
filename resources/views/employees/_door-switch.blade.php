@php
    $isDoor = $isDoor ?? false;
    $invert = $invert ?? false;
    $activeTitle = $checked ? ($titleOn ?? $title ?? '') : ($titleOff ?? $title ?? '');
@endphp
@if($canBlock)
    <label class="el-block-switch {{ $isDoor ? 'is-door' : '' }}" title="{{ $activeTitle }}">
        <input
            type="checkbox"
            class="el-door-toggle"
            data-url="{{ $url }}"
            data-field="{{ $field }}"
            data-invert="{{ $invert ? '1' : '0' }}"
            data-on="{{ $on }}"
            data-off="{{ $off }}"
            data-title-on="{{ $titleOn ?? '' }}"
            data-title-off="{{ $titleOff ?? '' }}"
            @checked($checked)
            @disabled($blocked ?? false)
        >
        <span class="el-switch-ui" aria-hidden="true"></span>
        <span class="el-block-label">{{ $checked ? $on : $off }}</span>
    </label>
@else
    <span class="b {{ $isDoor ? ($checked ? 'ok' : 'er') : ($checked ? 'er' : 'ok') }}">{{ $checked ? $on : $off }}</span>
@endif
