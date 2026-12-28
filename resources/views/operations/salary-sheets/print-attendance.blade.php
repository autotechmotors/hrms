@php $deptTitle = $departmentLabel ?? ($department?->name ?? 'All Departments'); @endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Attendance · {{ $deptTitle }}</title>
    <style>
        @page { margin: 7mm; size: A3 landscape; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: DejaVu Sans, sans-serif;
            font-size: 7.2px;
            color: #1c161a;
            line-height: 1.25;
        }
        .brand {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }
        .brand td { border: none; padding: 0; vertical-align: middle; }
        .brand-mark { width: 6px; background: #E10613; }
        .brand-main {
            padding: 6px 10px 6px 12px;
            background: #f7f4f5;
            border: 1px solid #ece8ea;
            border-left: none;
        }
        .brand-main h1 {
            margin: 0;
            font-size: 13px;
            letter-spacing: -.2px;
            color: #1c161a;
        }
        .brand-main p {
            margin: 2px 0 0;
            color: #6b6570;
            font-size: 7.5px;
        }
        .brand-tag {
            width: 140px;
            text-align: right;
            padding: 6px 12px;
            background: #1c161a;
            color: #fff;
            border: 1px solid #1c161a;
        }
        .brand-tag small {
            display: block;
            font-size: 6.5px;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: rgba(255,255,255,.72);
        }
        .brand-tag b {
            display: block;
            margin-top: 2px;
            font-size: 11px;
        }
        .kpis {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
            table-layout: fixed;
        }
        .kpis td {
            border: 1px solid #ece8ea;
            background: #fff;
            padding: 4px 6px;
            text-align: left;
            vertical-align: top;
        }
        .kpis small {
            display: block;
            color: #6b6570;
            font-size: 6px;
            font-weight: 700;
            letter-spacing: .05em;
            text-transform: uppercase;
        }
        .kpis b {
            display: block;
            margin-top: 1px;
            font-size: 8px;
            color: #1c161a;
        }
        .section {
            margin: 0 0 5px;
            font-size: 7.5px;
            font-weight: 700;
            letter-spacing: .06em;
            text-transform: uppercase;
            color: #E10613;
        }
        .grid {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            margin-bottom: 6px;
        }
        .grid th, .grid td {
            border: 1px solid #ece8ea;
            padding: 1px 1px;
            text-align: center;
            font-size: 6.2px;
            white-space: nowrap;
            overflow: hidden;
        }
        .grid thead th {
            background: #E10613;
            color: #fff;
            font-weight: 700;
            padding: 2px 1px;
        }
        .grid tbody th {
            text-align: left;
            padding-left: 4px;
            background: #faf8f9;
            font-weight: 700;
            width: 58px;
        }
        .notes {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 4px;
            table-layout: fixed;
        }
        .notes th {
            background: #E10613;
            color: #fff;
            font-size: 6px;
            letter-spacing: .04em;
            text-transform: uppercase;
            padding: 2px 3px;
            text-align: center;
        }
        .notes th.left, .notes td.left { text-align: left; }
        .notes td {
            border: 1px solid #ece8ea;
            padding: 1px 3px;
            font-size: 6px;
            text-align: center;
        }
        .foot {
            margin-top: 4px;
            color: #8a848a;
            font-size: 6px;
        }
        .person + .person { page-break-before: always; }
        .roster {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 8px;
        }
        .roster th, .roster td {
            border: 1px solid #ece8ea;
            padding: 3px 4px;
            font-size: 7px;
            text-align: center;
        }
        .roster th { background: #E10613; color: #fff; }
        .roster .left { text-align: left; }
    </style>
</head>
<body>
@php
    $hours = fn (int $minutes): string => number_format($minutes / 60, 2);
    $dash = function ($value): string {
        $text = trim((string) ($value ?? ''));
        return $text === '' || $text === '0' ? '—' : $text;
    };
    $single = $rows->count() === 1;
@endphp

@if(! $single)
    <table class="brand">
        <tr>
            <td class="brand-mark"></td>
            <td class="brand-main">
                <h1>Attendance list · {{ $deptTitle }}</h1>
                <p>{{ $starts->format('d M Y') }} to {{ $ends->format('d M Y') }} · {{ $rows->count() }} people · no salary amounts</p>
            </td>
            <td class="brand-tag">
                <small>Export</small>
                <b>Attendance only</b>
            </td>
        </tr>
    </table>
    <table class="roster">
        <thead>
        <tr>
            <th class="left">Code</th>
            <th class="left">Name</th>
            <th>Type</th>
            <th>Present</th>
            <th>Absent</th>
            <th>Paid leave</th>
            <th>Unpaid leave</th>
            <th>Attended</th>
            <th>Late</th>
            <th>Early</th>
            <th>OT</th>
        </tr>
        </thead>
        <tbody>
        @foreach($rows as $row)
            @php $person = $row['employee']; @endphp
            <tr>
                <td class="left">{{ $person->employee_code }}</td>
                <td class="left">{{ $person->full_name }}</td>
                <td>{{ $person->isPieceSalary() ? 'Piece' : ($person->isHoursSalary() ? 'Hours' : '—') }}</td>
                <td>{{ (int) $row['present_days'] }}</td>
                <td>{{ (int) $row['absent_days'] }}</td>
                <td>{{ number_format((float) $row['paid_leave_days'], 1) }}</td>
                <td>{{ number_format((float) $row['unpaid_leave_days'], 1) }}</td>
                <td>{{ $hours((int) $row['attended_minutes']) }} h</td>
                <td>{{ (int) $row['late_minutes'] }} m</td>
                <td>{{ (int) $row['early_minutes'] }} m</td>
                <td>{{ (int) ($row['ot_minutes'] ?? 0) }} m</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif

@foreach($rows as $row)
    @php $person = $row['employee']; @endphp
    <div class="person">
        <table class="brand">
            <tr>
                <td class="brand-mark"></td>
                <td class="brand-main">
                    <h1>{{ $person->full_name }}</h1>
                    <p>
                        {{ $person->employee_code }}
                        · {{ $person->department?->name ?: $deptTitle }}
                        · {{ $person->employeeType?->name ?: 'No category' }}
                        · {{ $person->isPieceSalary() ? 'Piece based' : ($person->isHoursSalary() ? 'Hours based' : 'No salary type') }}
                        · {{ $starts->format('d M Y') }} – {{ $ends->format('d M Y') }}
                    </p>
                </td>
                <td class="brand-tag">
                    <small>Attendance</small>
                    <b>No salary</b>
                </td>
            </tr>
        </table>

        <table class="kpis">
            <tr>
                <td><small>Present</small><b>{{ (int) $row['present_days'] }}</b></td>
                <td><small>Absent</small><b>{{ (int) $row['absent_days'] }}</b></td>
                <td><small>Paid leave</small><b>{{ number_format((float) $row['paid_leave_days'], 1) }}</b></td>
                <td><small>Unpaid leave</small><b>{{ number_format((float) $row['unpaid_leave_days'], 1) }}</b></td>
                <td><small>Attended</small><b>{{ $hours((int) $row['attended_minutes']) }} h</b></td>
                <td><small>Late</small><b>{{ (int) $row['late_minutes'] }} m</b></td>
                <td><small>Early leave</small><b>{{ (int) $row['early_minutes'] }} m</b></td>
                <td><small>Break</small><b>{{ (int) $row['break_minutes'] }} m</b></td>
                <td><small>OT</small><b>{{ (int) ($row['ot_minutes'] ?? 0) }} m</b></td>
            </tr>
        </table>

        <div class="section">Day register</div>
        <table class="grid">
            <thead>
            <tr>
                <th></th>
                @foreach($dates as $date)
                    @php $day = \Carbon\Carbon::parse($date); @endphp
                    <th>{{ $day->format('d') }}<br>{{ $day->format('D') }}</th>
                @endforeach
            </tr>
            </thead>
            <tbody>
            @foreach(['in' => 'Check-In', 'out' => 'Check-Out', 'late' => 'Late', 'ot' => 'OT', 'early' => 'Early Leave', 'break' => 'Break', 'attended' => 'Attended', 'status' => 'Status', 'holiday' => 'Holiday', 'leave' => 'Leave', 'gate' => 'Gate pass'] as $key => $label)
                <tr>
                    <th>{{ $label }}</th>
                    @foreach($dates as $date)
                        @php
                            $cell = $row['days'][$date] ?? [];
                            $value = $cell[$key] ?? null;
                            $empty = $value === null || $value === '' || ($value === 0 && in_array($key, ['holiday', 'leave', 'gate'], true));
                        @endphp
                        <td>{{ $empty ? '—' : $value }}</td>
                    @endforeach
                </tr>
            @endforeach
            </tbody>
        </table>

        <div class="section">Day notes</div>
        <table class="notes">
            <thead>
            <tr>
                <th class="left">Date</th>
                <th>Status</th>
                <th>In</th>
                <th>Out</th>
                <th>Late</th>
                <th>Early</th>
                <th>OT</th>
                <th>Break</th>
                <th>Attended</th>
                <th class="left">Holiday</th>
                <th class="left">Leave</th>
                <th class="left">Gate pass</th>
            </tr>
            </thead>
            <tbody>
            @foreach($dates as $date)
                @php $cell = $row['days'][$date] ?? []; @endphp
                <tr>
                    <td class="left">{{ \Carbon\Carbon::parse($date)->format('d M Y') }}</td>
                    <td>{{ $cell['status'] ?? '—' }}</td>
                    <td>{{ $dash($cell['in'] ?? null) }}</td>
                    <td>{{ $dash($cell['out'] ?? null) }}</td>
                    <td>{{ (int) ($cell['late'] ?? 0) }}</td>
                    <td>{{ (int) ($cell['early'] ?? 0) }}</td>
                    <td>{{ $dash($cell['ot'] ?? 0) === '—' ? 0 : ($cell['ot'] ?? 0) }}</td>
                    <td>{{ (int) ($cell['break'] ?? 0) }}</td>
                    <td>{{ (int) ($cell['attended'] ?? 0) }}</td>
                    <td class="left">{{ $dash($cell['holiday'] ?? null) }}</td>
                    <td class="left">{{ $dash($cell['leave'] ?? null) }}</td>
                    <td class="left">{{ $dash($cell['gate'] ?? null) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>

        <p class="foot">Attendance only · gate pass, early leave, late, OT, leave and holiday shown · no salary amounts.</p>
    </div>
@endforeach
</body>
</html>
