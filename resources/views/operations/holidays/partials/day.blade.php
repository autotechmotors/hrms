@php
    $dayList = isset($dayHolidays) && $dayHolidays->isNotEmpty()
        ? $dayHolidays
        : (isset($holiday) && $holiday ? collect([$holiday]) : collect());
    $primary = $dayList->first();
    $isToday = $date === $today;
    $classes = ['hc-day'];
    if ($isToday) {
        $classes[] = 'is-today';
    }
    if ($isOutside) {
        $classes[] = 'is-outside';
    }
    if ($primary) {
        $classes[] = 'has-holiday';
        $classes[] = 'kind-'.$primary->kind;
    }
    if ($canEdit) {
        $classes[] = 'is-clickable';
    }
    $dayNum = (int) substr($date, -2);
    $itemsPayload = $dayList->map(function ($h) use ($holidayResolver, $deptMap, $roleMap, $empMap, $canEdit) {
        return [
            'id' => $h->id,
            'name' => $h->name,
            'kind' => $h->kind,
            'kind_label' => $h->kindLabel(),
            'kind_help' => $h->kindHelp(),
            'duration' => $h->durationLabel(),
            'is_half' => $h->isHalfDay(),
            'shift' => $h->shiftLabel(),
            'window' => $h->timeWindowLabel(),
            'scope' => $holidayResolver->scopeSummary($h, $deptMap ?? [], $roleMap ?? [], $empMap ?? []),
            'delete' => $canEdit ? route('holidays.destroy', $h) : null,
        ];
    })->values()->all();
@endphp
@if($primary)
    <button
        type="button"
        class="{{ implode(' ', $classes) }}"
        title="{{ $primary->name }} ({{ $primary->kindLabel() }})"
        data-bs-toggle="modal"
        data-bs-target="#holidayViewModal"
        data-name="{{ $primary->name }}"
        data-kind="{{ $primary->kind }}"
        data-kind-label="{{ $primary->kindLabel() }}"
        data-kind-help="{{ $primary->kindHelp() }}"
        data-duration="{{ $primary->durationLabel() }}"
        data-shift="{{ $primary->shiftLabel() }}"
        data-window="{{ $primary->timeWindowLabel() }}"
        data-scope="{{ $itemsPayload[0]['scope'] ?? '' }}"
        data-items='@json($itemsPayload)'
        data-date="{{ $primary->holiday_date->format('D, d M Y') }}"
        data-iso="{{ $date }}"
        @if($canEdit) data-delete="{{ route('holidays.destroy', $primary) }}" @endif
    >
        <span class="hc-num">
            {{ $dayNum }}
            @if($dayList->count() > 1)
                <span class="hc-count-badge">{{ $dayList->count() }}</span>
            @endif
        </span>
        @unless($isOutside)
            <span class="hc-mark">
                {{ \Illuminate\Support\Str::limit($primary->name, 10) }}@if($dayList->count() > 1) +{{ $dayList->count() - 1 }}@elseif($primary->isHalfDay()) · ½@endif
            </span>
        @endunless
    </button>
@elseif($canEdit)
    <button
        type="button"
        class="{{ implode(' ', $classes) }}"
        title="Add holiday on {{ $date }}"
        data-bs-toggle="modal"
        data-bs-target="#holidayModal"
        data-date="{{ $date }}"
        data-iso="{{ $date }}"
    >
        <span class="hc-num">{{ $dayNum }}</span>
    </button>
@else
    <span class="{{ implode(' ', $classes) }}" data-iso="{{ $date }}"><span class="hc-num">{{ $dayNum }}</span></span>
@endif
