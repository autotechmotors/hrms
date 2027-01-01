<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $sheet->title }}</title>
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
        .sheet { width: 100%; }
        .brand {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }
        .brand td { border: none; padding: 0; vertical-align: middle; }
        .brand-mark {
            width: 6px;
            background: #E10613;
        }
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
        .brand-net {
            width: 150px;
            text-align: right;
            padding: 6px 12px;
            background: #1c161a;
            color: #fff;
            border: 1px solid #1c161a;
        }
        .brand-net small {
            display: block;
            font-size: 6.5px;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: rgba(255,255,255,.72);
        }
        .brand-net b {
            display: block;
            margin-top: 2px;
            font-size: 14px;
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
        .grid .muted { color: #9a949a; }
        .panel .hours { text-align: right; width: 22%; color: #6b6570; }
        .panel .amount { text-align: right; width: 22%; font-weight: 700; }
        .grid .frac { display: block; font-size: 5.5px; line-height: 1.1; margin-top: 1px; }
        .grid .frac span { display: block; }
        .grid .frac span:first-child { border-bottom: 1px solid currentColor; }
        .grid .sessions { white-space: normal; text-align: left; font-size: 5.6px; line-height: 1.25; }
        .panel {
            width: 100%;
            border: 1px solid #ece8ea;
            border-collapse: collapse;
        }
        .panel th {
            background: #E10613;
            color: #fff;
            font-size: 6.5px;
            letter-spacing: .05em;
            text-transform: uppercase;
            padding: 3px 4px;
            text-align: left;
        }
        .panel td {
            border-top: 1px solid #f0ecee;
            padding: 2px 4px;
            font-size: 6.4px;
        }
        .panel .label { color: #6b6570; width: 58%; }
        .panel .value { text-align: right; font-weight: 700; }
        .cuts {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        .cuts th {
            background: #E10613;
            color: #fff;
            font-size: 6px;
            letter-spacing: .04em;
            text-transform: uppercase;
            padding: 2px 3px;
            text-align: center;
        }
        .cuts th.left, .cuts td.left { text-align: left; }
        .cuts td {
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
            padding: 3px 5px;
            font-size: 8px;
            text-align: center;
        }
        .roster th { background: #E10613; color: #fff; }
        .roster .left { text-align: left; }
        .roster .right { text-align: right; }
        .roster + .person { page-break-before: always; }
    </style>
</head>
<body>
@php
    $dates = [];
    $cursor = $sheet->starts_on->copy();
    while ($cursor->lte($sheet->ends_on)) {
        $dates[] = $cursor->toDateString();
        $cursor->addDay();
    }
    $single = $sheet->lines->count() === 1;
    $hours = fn (int $minutes): string => \App\Support\SalarySheetMoney::hours($minutes);
    $money = fn ($value): string => \App\Support\SalarySheetMoney::rupees($value);
@endphp

@if(! $single)
    <table class="brand">
        <tr>
            <td class="brand-mark"></td>
            <td class="brand-main">
                <h1>{{ $sheet->company?->name }} · {{ $sheet->title }}</h1>
                <p>{{ $sheet->starts_on->format('d M Y') }} to {{ $sheet->ends_on->format('d M Y') }} · {{ $sheet->lines->count() }} people</p>
            </td>
        </tr>
    </table>
    <table class="roster">
        <thead>
        <tr>
            <th class="left">Code</th>
            <th class="left">Name</th>
            <th class="left">Bank</th>
            <th class="left">IFSC Code</th>
            <th class="left">Account No.</th>
            <th class="left">Acc. Holder Name</th>
            <th class="right">Net Salary</th>
        </tr>
        </thead>
        <tbody>
        @foreach($sheet->lines as $line)
            @php
                $bank = $line->employee?->activeBankAccount;
            @endphp
            <tr>
                <td class="left">{{ $line->employee?->employee_code }}</td>
                <td class="left">{{ $line->employee?->full_name }}</td>
                <td class="left">{{ ($bank ? \App\Support\BankName::orFromIfsc($bank->bank_name, $bank->ifsc) : '') ?: '—' }}</td>
                <td class="left">{{ $bank?->ifsc ?: '—' }}</td>
                <td class="left">{{ $bank?->account_number ?: '—' }}</td>
                <td class="left">{{ $bank?->beneficiary_name ?: '—' }}</td>
                <td class="right">{{ $money($line->net) }}</td>
            </tr>
        @endforeach
        <tr>
            <th class="right" colspan="6">Total</th>
            <th class="right">{{ $money($sheet->lines->sum(fn ($line) => \App\Support\SalarySheetMoney::up($line->net))) }}</th>
        </tr>
        </tbody>
    </table>
@endif

@foreach($sheet->lines as $line)
    @php
        $person = $line->employee;
        $isPiece = ($line->breakdown['salary_type'] ?? null) === 'piece' || (bool) $person?->isPieceSalary();
        $days = is_array($line->days) ? $line->days : [];
        $summary = \App\Support\SalarySheetMoney::summaryRows($line, $isPiece);
        $moneyRows = \App\Support\SalarySheetMoney::moneyGridRows($days, $dates, ! $isPiece);
    @endphp
    <div class="person sheet">
        <table class="brand">
            <tr>
                <td class="brand-mark"></td>
                <td class="brand-main">
                    <h1>{{ $person?->full_name }}</h1>
                    <p>
                        {{ $person?->employee_code }}
                        · {{ $isPiece ? 'Piece based' : 'Hours based' }}
                        · {{ $person?->department?->name ?: '—' }}
                        · Joined {{ $person?->joining_date?->format('d M Y') ?: '—' }}
                        · {{ $sheet->company?->name }}
                        · {{ $sheet->title }}
                        · {{ $sheet->starts_on->format('d M Y') }} – {{ $sheet->ends_on->format('d M Y') }}
                    </p>
                </td>
                <td class="brand-net">
                    <small>Net pay</small>
                    <b>{{ $money($line->net) }}</b>
                </td>
            </tr>
        </table>

        <table class="kpis">
            <tr>
                @if($isPiece)
                    <td><small>Pay type</small><b>Piece based</b></td>
                    <td><small>Total Attended</small><b>{{ $hours((int) $line->attended_minutes) }}</b></td>
                    <td><small>Piece salary</small><b>{{ $money($line->earned) }}</b></td>
                    @if((float) $line->rent > 0)
                        <td><small>Monthly rent</small><b>+{{ $money($line->rent) }}</b></td>
                    @endif
                    <td><small>Advance</small><b>{{ $money($line->advance) }}</b></td>
                    <td><small>Counted net</small><b>{{ $money($line->breakdown['computed_net'] ?? $line->net) }}</b></td>
                @else
                    <td><small>Monthly Salary</small><b>{{ $money($line->monthly_salary) }}</b></td>
                    <td><small>Hours / Per day</small><b>{{ number_format((float) $line->hours_per_day, 2) }}</b></td>
                    <td><small>Per Day pay</small><b>{{ $money($line->hourly_rate) }}</b></td>
                    <td><small>Total Salary cutoff</small><b>{{ $money($line->breakdown['cutoff'] ?? 0) }}</b></td>
                    <td><small>Total Overtime pay</small><b>{{ $money($line->breakdown['overtime_pay'] ?? 0) }}</b></td>
                    <td><small>Total Attended</small><b>{{ $hours((int) $line->attended_minutes) }}</b></td>
                    <td><small>Earned</small><b>{{ $money($line->earned) }}</b></td>
                    @if((float) $line->rent > 0)
                        <td><small>Monthly rent</small><b>+{{ $money($line->rent) }}</b></td>
                    @endif
                    <td><small>Counted net</small><b>{{ $money($line->breakdown['computed_net'] ?? $line->net) }}</b></td>
                @endif
            </tr>
        </table>

        <div class="section">Day register</div>
        <table class="grid">
            <thead>
            <tr>
                <th></th>
                @foreach($dates as $date)
                    @php
                        $day = \Carbon\Carbon::parse($date);
                        $frac = \App\Support\SalarySheetMoney::dayNight($days[$date] ?? []);
                    @endphp
                    <th>
                        {{ $day->format('d') }}<br>{{ $day->format('D') }}
                        @if($frac)
                            <span class="frac"><span>{{ $frac[0] }}</span><span>{{ $frac[1] }}</span></span>
                        @endif
                    </th>
                @endforeach
            </tr>
            </thead>
            <tbody>
            @foreach(['in' => 'Check-In', 'out' => 'Check-Out', 'late' => 'Late', 'ot' => 'OT', 'early' => 'Early', 'break' => 'Break', 'attended' => 'Attended', 'status' => 'Status', 'holiday' => 'Holiday', 'leave' => 'Leave', 'gate' => 'Gate'] as $key => $label)
                <tr>
                    <th>{{ $label }}</th>
                    @foreach($dates as $date)
                        @php
                            $cell = $days[$date] ?? [];
                            $value = $cell[$key] ?? null;
                            if ($key === 'in' || $key === 'out') {
                                $show = \App\Support\SalarySheetMoney::clock($value);
                                if ($show !== '—' && ! empty($cell[$key.'_manual'])) {
                                    $show .= ' [m]';
                                }
                            } elseif ($key === 'ot' && (int) ($cell['ot_minutes'] ?? 0) > 0) {
                                $show = (int) $cell['ot_minutes'].' m';
                            } elseif ($key === 'attended' && is_numeric($value) && (int) $value > 0) {
                                $show = (int) $value.' m';
                            } else {
                                $show = $value;
                            }
                            $empty = $show === null || $show === '' || $show === 0 || $show === '0' || $show === '—';
                        @endphp
                        <td @class(['muted' => $empty])>{{ $empty ? '—' : $show }}</td>
                    @endforeach
                </tr>
            @endforeach
            @foreach($moneyRows as $row)
                <tr>
                    <th>{{ $row['label'] }}</th>
                    @foreach($row['cells'] as $value)
                        <td @class(['sessions' => $row['key'] === 'sessions', 'muted' => $value === '—'])>{{ $value === '—' ? '—' : nl2br(e($value)) }}</td>
                    @endforeach
                </tr>
            @endforeach
            </tbody>
        </table>

        <div class="section">Summary</div>
        <table class="panel">
            <thead>
            <tr>
                <th>Pay summary</th>
                <th style="text-align:right">Hours</th>
                <th style="text-align:right">Amount</th>
            </tr>
            </thead>
            <tbody>
            @foreach($summary as $row)
                <tr>
                    <td class="label">{{ $row[0] }}</td>
                    <td class="hours">{{ $row[1] ?? '—' }}</td>
                    <td class="amount">{{ $row[2] === null ? '—' : $money($row[2]) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>

        @php $adjust = $line->breakdown['net_adjustment'] ?? null; @endphp
        @if(is_array($adjust) && ($adjust['reason'] ?? '') !== '')
            <div class="section" style="margin-top:5px">Net pay change</div>
            <table class="panel">
                <tbody>
                <tr><td class="label">From counted</td><td class="amount">{{ $money($adjust['from'] ?? 0) }}</td></tr>
                <tr><td class="label">To net pay</td><td class="amount">{{ $money($adjust['to'] ?? $line->net) }}</td></tr>
                <tr><td class="label">Difference</td><td class="amount">{{ $money($adjust['delta'] ?? 0) }}</td></tr>
                <tr><td class="label">Reason</td><td class="amount">{{ $adjust['reason'] }}</td></tr>
                </tbody>
            </table>
        @endif

        <p class="foot">P present · A absent · L leave · UL unpaid leave · H holiday · N Sunday off. Values are frozen on the saved sheet. Rupees are rounded up.</p>
    </div>
@endforeach
</body>
</html>
