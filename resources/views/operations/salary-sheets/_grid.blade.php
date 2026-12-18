{{-- Day grid of one person. Check-In and Check-Out can be edited with a double click while the sheet is pending. --}}
@php
    $canEdit = ($canEditPunch ?? false) && $sheet->isPending();
    $clock = function ($value): ?string {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        return preg_match('/^\d{1,2}:\d{2}/', $text) ? \Carbon\Carbon::createFromFormat('H:i', substr($text, 0, 5))->format('h:i A') : $text;
    };
    $dashed = ['holiday', 'leave', 'gate'];
@endphp
<div class="tw sg-grid-wrap" @if($canEdit) data-punch-url="{{ route('salary-sheets.line.punch', [$sheet, $line]) }}" @endif>
    <table class="sg-grid">
        <thead>
        <tr>
            <th></th>
            @foreach($dates as $date)
                @php
                    $head = $line->days[$date] ?? [];
                    $dayMin = (int) ($head['day_min'] ?? 0);
                    $nightMin = (int) ($head['night_min'] ?? 0);
                @endphp
                <th>
                    <span class="sg-dh">
                        <span class="sg-dd">{{ \Carbon\Carbon::parse($date)->format('d') }}<small>{{ \Carbon\Carbon::parse($date)->format('D') }}</small></span>
                        @if($dayMin > 0 || $nightMin > 0)
                            <span class="sg-frac" title="{{ __('Day over night') }}"><span>{{ $dayMin > 0 ? __('Day') : '-' }}</span><span>{{ $nightMin > 0 ? __('Night') : '-' }}</span></span>
                        @endif
                    </span>
                </th>
            @endforeach
        </tr>
        </thead>
        <tbody>
        @foreach(['in' => 'Check-In', 'out' => 'Check-Out', 'late' => 'Late', 'ot' => 'OT', 'early' => 'Early Leave', 'break' => 'Break', 'attended' => 'Attended', 'status' => 'Status', 'holiday' => 'Company holiday', 'leave' => 'Leave', 'gate' => 'Gate pass'] as $key => $label)
            <tr @class(['is-status' => $key === 'status'])>
                <th>{{ $label }}</th>
                @foreach($dates as $date)
                    @php
                        $cell = $line->days[$date] ?? [];
                        $value = $cell[$key] ?? null;
                        $blank = $value === null || $value === '' || ($value === 0 && in_array($key, $dashed, true));
                        $editable = $canEdit && in_array($key, ['in', 'out'], true) && ($cell['status'] ?? '') !== 'BJ';
                        if ($key === 'ot' && isset($cell['ot_minutes']) && (int) $cell['ot_minutes'] > 0) {
                            $show = (int) $cell['ot_minutes'].' m';
                        } elseif ($key === 'in' || $key === 'out') {
                            $show = $clock($value);
                        } elseif ($key === 'attended' && is_numeric($value)) {
                            $show = (int) $value.' m';
                        } else {
                            $show = $value;
                        }
                    @endphp
                    <td class="sg-day {{ $key }} @if($editable) sg-edit @endif"
                        @if($editable) data-date="{{ $date }}" data-field="{{ $key }}" data-time="{{ $blank ? '' : substr((string) $value, 0, 5) }}" title="{{ __('Double-click to edit') }}" @endif
                    >{{ $blank || $show === null || $show === '' ? '—' : $show }}@if(! $blank && in_array($key, ['in', 'out'], true) && ! empty($cell[$key.'_manual'])) <span class="sg-man" title="{{ __('Edited by hand') }}">M</span>@endif</td>
                @endforeach
            </tr>
        @endforeach
        @include('operations.salary-sheets._session-rows', ['days' => $line->days, 'dates' => $dates, 'money' => ! $isPiece])
        </tbody>
    </table>
</div>
