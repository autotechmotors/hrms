@extends('layouts.app')
@section('title', __('Attendance list'))
@section('content')
    @php
        $deptTitle = $departmentLabel ?? ($department?->name ?? __('All Departments'));
        $deptParams = $departmentValues ?? ($department ? [$department->id] : []);
        $query = [
            'starts_on' => $starts->toDateString(),
            'ends_on' => $ends->toDateString(),
            'department_ids' => $deptParams,
            'employee_ids' => $rows->map(fn ($row) => $row['employee']->id)->all(),
        ];
    @endphp
    <div class="ph">
        <div>
            <x-back :href="route('salary-sheets.index', ['department_ids' => $deptParams, 'starts_on' => $starts->toDateString(), 'ends_on' => $ends->toDateString()])" :label="__('Salary sheets')" />
            <div class="sg-title">
                <h1>{{ __('Attendance list') }}</h1>
                @include('operations.salary-sheets._help', ['id' => 'sgAttHelp', 'wide' => true])
            </div>
            <p>{{ $deptTitle }} · {{ $starts->format('d M Y') }} – {{ $ends->format('d M Y') }} · {{ $rows->count() }} {{ $rows->count() === 1 ? 'person' : 'people' }} · no salary amounts</p>
        </div>
        <div class="sg-ops">
            <a class="btn" href="{{ route('salary-sheets.attendance.excel', $query) }}">Excel</a>
            <a class="btn pr" href="{{ route('salary-sheets.attendance.pdf', $query) }}">PDF</a>
        </div>
    </div>

    @foreach($rows as $row)
        @php $person = $row['employee']; @endphp
        <article class="card sg-person-card">
            <header class="sg-person-head">
                <div class="sg-person-title">
                    <div class="sg-person-name">
                        <h3>{{ $person->full_name }}</h3>
                    </div>
                    <p>
                        {{ $person->employee_code }}
                        · {{ $person->department?->name }}
                        · {{ $person->employeeType?->name ?: 'No category' }}
                        · {{ $person->isPieceSalary() ? 'Piece based' : ($person->isHoursSalary() ? 'Hours based' : 'No salary type') }}
                    </p>
                </div>
            </header>

            <div class="sg-facts">
                <span><small>Present</small><b>{{ $row['present_days'] }}</b></span>
                <span><small>Absent</small><b>{{ $row['absent_days'] }}</b></span>
                <span><small>Paid leave</small><b>{{ number_format($row['paid_leave_days'], 1) }}</b></span>
                <span><small>Unpaid leave</small><b>{{ number_format($row['unpaid_leave_days'], 1) }}</b></span>
                <span><small>Attended</small><b>{{ number_format($row['attended_minutes'] / 60, 2) }} h</b></span>
                <span><small>Late</small><b>{{ (int) $row['late_minutes'] }} m</b></span>
                <span><small>Early leave</small><b>{{ (int) $row['early_minutes'] }} m</b></span>
                <span><small>Break</small><b>{{ (int) $row['break_minutes'] }} m</b></span>
                <span><small>OT</small><b>{{ (int) ($row['ot_minutes'] ?? 0) }} m</b></span>
            </div>

            <div class="tw sg-grid-wrap">
                <table class="sg-grid">
                    <thead>
                    <tr>
                        <th></th>
                        @foreach($dates as $date)
                            <th>{{ \Carbon\Carbon::parse($date)->format('d') }}<small>{{ \Carbon\Carbon::parse($date)->format('D') }}</small></th>
                        @endforeach
                    </tr>
                    </thead>
                    <tbody>
                    @foreach(['in' => 'Check-In', 'out' => 'Check-Out', 'late' => 'Late', 'ot' => 'OT', 'early' => 'Early Leave', 'break' => 'Break', 'attended' => 'Attended', 'status' => 'Status', 'holiday' => 'Company holiday', 'leave' => 'Leave', 'gate' => 'Gate pass'] as $key => $label)
                        <tr @class(['is-status' => $key === 'status'])>
                            <th>{{ $label }}</th>
                            @foreach($dates as $date)
                                @php $cell = $row['days'][$date] ?? []; $value = $cell[$key] ?? null; @endphp
                                <td class="sg-day {{ $key }}">{{ $value === null || $value === '' || $value === 0 && in_array($key, ['holiday', 'leave', 'gate'], true) ? '—' : $value }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                    @include('operations.salary-sheets._session-rows', ['days' => $row['days'], 'dates' => $dates, 'money' => false])
                    </tbody>
                </table>
            </div>
        </article>
    @endforeach
@endsection
