<?php

namespace App\Services\Operations;

use App\Models\AttendanceDay;
use App\Models\AttendanceRule;
use App\Models\Employee;
use App\Models\EmployeeHoliday;
use App\Models\EmployeeSalary;
use App\Models\GatePass;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Models\ShiftRoster;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class PayDayMath
{
    public function __construct(private readonly WorkHourResolver $hours) {}

    /**
     * Batch-compute lightweight attendance summaries for piece-based employees in constant queries.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array{present: int, absent: float, leave: float, attended_minutes: int}>
     */
    public function pieceAttendanceSummaries(Collection $employees, CarbonInterface $from, CarbonInterface $to): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        $employeeIds = $employees->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $companyIds = $employees->pluck('company_id')->unique()->filter()->map(fn ($id) => (int) $id)->values()->all();

        $employees->loadMissing(['workHour', 'department.workHour', 'shiftSpans']);

        $attendanceByEmployee = AttendanceDay::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', '>=', $start)
            ->whereDate('work_date', '<=', $end)
            ->get(['employee_id', 'work_date', 'punch_in', 'punch_out', 'minutes_worked'])
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (AttendanceDay $day) => $day->work_date->toDateString()));

        $leavesByEmployee = LeaveRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'approved')
            ->whereDate('starts_on', '<=', $end)
            ->whereDate('ends_on', '>=', $start)
            ->with('leaveType:id,is_paid')
            ->get(['id', 'employee_id', 'leave_type_id', 'starts_on', 'ends_on'])
            ->groupBy('employee_id');

        $publicByCompany = Holiday::query()
            ->whereIn('company_id', $companyIds)
            ->whereIn('kind', ['public', 'cutoff'])
            ->whereDate('holiday_date', '>=', $start)
            ->whereDate('holiday_date', '<=', $end)
            ->get(['company_id', 'holiday_date', 'kind'])
            ->groupBy('company_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (Holiday $holiday) => $holiday->holiday_date->toDateString()));

        $ownByEmployee = EmployeeHoliday::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('holiday_date', '>=', $start)
            ->whereDate('holiday_date', '<=', $end)
            ->get(['employee_id', 'holiday_date'])
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (EmployeeHoliday $holiday) => $holiday->holiday_date->toDateString()));

        $openOfficeDates = GatePass::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('work_type', GatePass::WORK_OFFICE)
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->whereNotNull('out_at')
            ->whereNull('in_at')
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $end)
            ->get(['employee_id', 'date'])
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (GatePass $pass) => $pass->date->toDateString()));

        $dates = [];
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            $dates[] = ['date' => $cursor->toDateString(), 'carbon' => $cursor->copy()];
            $cursor->addDay();
        }

        $summaries = [];
        foreach ($employees as $employee) {
            $empId = (int) $employee->id;
            $companyId = (int) $employee->company_id;
            $joinDate = $employee->joining_date?->toDateString();
            $attendance = $attendanceByEmployee->get($empId) ?? collect();
            $leaves = $leavesByEmployee->get($empId) ?? collect();
            $publicHolidays = $publicByCompany->get($companyId) ?? collect();
            $ownHolidays = $ownByEmployee->get($empId) ?? collect();
            $openOffice = $openOfficeDates->get($empId) ?? collect();

            $present = 0;
            $absent = 0.0;
            $leaveDays = 0.0;
            $attendedMinutes = 0;

            foreach ($dates as $entry) {
                $key = $entry['date'];
                $day = $attendance->get($key);
                if ($joinDate !== null && $key < $joinDate) {
                    continue;
                }

                $attendedMinutes += (int) ($day->minutes_worked ?? 0);
                $companyHoliday = $publicHolidays->get($key);
                $ownHoliday = $ownHolidays->get($key);
                if ($ownHoliday || ($companyHoliday && $companyHoliday->kind !== 'cutoff')) {
                    continue;
                }
                if ($companyHoliday && $companyHoliday->kind === 'cutoff') {
                    $absent += 1.0;

                    continue;
                }
                if ($this->sundayOff($employee, $entry['carbon'])) {
                    continue;
                }

                $leave = $this->leaveOn($leaves, $entry['carbon']);
                if ($leave) {
                    $leaveDays += 1.0;
                    if (! $leave->leaveType?->is_paid) {
                        $absent += 1.0;
                    }

                    continue;
                }

                $hasIn = $day !== null && $day->punch_in !== null && $day->punch_in !== '';
                $hasOut = $day !== null && $day->punch_out !== null && $day->punch_out !== '';
                if ($hasIn && ($hasOut || $openOffice->has($key))) {
                    $present++;
                } else {
                    $absent += 1.0;
                }
            }

            $summaries[$empId] = [
                'present' => $present,
                'absent' => $absent,
                'leave' => $leaveDays,
                'attended_minutes' => $attendedMinutes,
            ];
        }

        return $summaries;
    }

    /**
     * Day pay and cutoff for one range. A full calendar month with no cutoff pays the monthly salary exactly.
     *
     * @return array{
     *     earned: float,
     *     cutoff: float,
     *     monthly: float,
     *     day_pay: float,
     *     hours_per_day: float,
     *     cuts: list<array{date: string, window: string, in: ?string, out: ?string, minutes: int, rupees: float, reason: string}>,
     *     days: array<string, array<string, mixed>>,
     *     attended_minutes: int,
     *     late_minutes: int,
     *     early_minutes: int,
     *     break_minutes: int,
     *     absence_days: float,
     *     paid_leave_days: float,
     *     unpaid_leave_days: float,
     *     paid_fraction: float,
     *     lop_fraction: float,
     *     overtime_minutes: int,
     *     overtime_pay: float,
     *     overtime: list<array{date: string, end: string, out: string, hours: string, rupees: float}>
     * }
     */
    public function range(Employee $employee, CarbonInterface $from, CarbonInterface $to, bool $attendanceOnly = false): array
    {
        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        $employee->loadMissing(['workHour', 'department.workHour']);

        $attendance = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $start)
            ->whereDate('work_date', '<=', $end)
            ->get()
            ->keyBy(fn (AttendanceDay $day) => $day->work_date->toDateString());

        $leaves = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereDate('starts_on', '<=', $end)
            ->whereDate('ends_on', '>=', $start)
            ->with('leaveType')
            ->get();

        $publicHolidays = Holiday::query()
            ->where('company_id', $employee->company_id)
            ->whereIn('kind', ['public', 'cutoff'])
            ->whereDate('holiday_date', '>=', $start)
            ->whereDate('holiday_date', '<=', $end)
            ->get()
            ->keyBy(fn (Holiday $holiday) => $holiday->holiday_date->toDateString());

        $ownHolidays = EmployeeHoliday::query()
            ->where('employee_id', $employee->id)
            ->whereDate('holiday_date', '>=', $start)
            ->whereDate('holiday_date', '<=', $end)
            ->get()
            ->keyBy(fn (EmployeeHoliday $holiday) => $holiday->holiday_date->toDateString());

        $gatePasses = GatePass::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $end)
            ->orderBy('out_time')
            ->get()
            ->groupBy(fn (GatePass $pass) => $pass->date->toDateString());

        $rosters = ShiftRoster::query()
            ->where('employee_id', $employee->id)
            ->where('is_off', false)
            ->whereDate('work_date', '>=', $start)
            ->whereDate('work_date', '<=', $end)
            ->with('shift')
            ->get()
            ->keyBy(fn (ShiftRoster $roster) => $roster->work_date->toDateString());

        $grace = (int) AttendanceRule::query()->firstOrCreate(
            ['company_id' => $employee->company_id],
            ['grace_minutes' => 0, 'mark_absent_without_punch' => true],
        )->grace_minutes;

        $salaries = EmployeeSalary::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('effective_from')
            ->get();

        $days = [];
        $cuts = [];
        $sumNet = 0.0;
        $sumCutoff = 0.0;
        $attended = 0;
        $late = 0;
        $early = 0;
        $break = 0;
        $absence = 0.0;
        $paidLeave = 0.0;
        $unpaidLeave = 0.0;
        $paidFraction = 0.0;
        $lopFraction = 0.0;
        $overtimeMinutes = 0;
        $overtimePay = 0.0;
        $overtime = [];
        $counted = 0;
        $monthlyUsed = null;
        $sameSalary = true;

        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            $key = $cursor->toDateString();
            $monthly = $this->monthlyOn($salaries, $cursor);
            if ($monthlyUsed === null) {
                $monthlyUsed = $monthly;
            } elseif (abs($monthlyUsed - $monthly) > 0.001) {
                $sameSalary = false;
            }

            // Day order: before pay-start → BJ; else no salary on date → NS; else holiday/leave/Sunday/attendance.
            // Pay-start is the earlier of joining date and the first salary effective_from, so a salary
            // started on 01 Oct is counted from that day even if joining was stored later by mistake.
            $payableFrom = $this->payableFrom($employee, $salaries);
            $beforeJoin = $payableFrom !== null && $key < $payableFrom;
            $leave = $this->leaveOn($leaves, $cursor);
            $companyHoliday = $publicHolidays->get($key);
            $ownHoliday = $ownHolidays->get($key);
            $kind = 'working';
            if ($beforeJoin) {
                $kind = 'before_join';
            } elseif ($ownHoliday || ($companyHoliday && $companyHoliday->kind !== 'cutoff')) {
                $kind = 'holiday';
            } elseif ($companyHoliday && $companyHoliday->kind === 'cutoff') {
                $kind = 'holiday_cutoff';
            } elseif ($leave) {
                $kind = $leave->leaveType?->is_paid ? 'paid_leave' : 'unpaid_leave';
            }

            $cell = $this->day($employee, $cursor, $monthly, $grace, $attendance->get($key), $kind, $rosters->get($key)?->shift, $attendanceOnly);
            if ($kind === 'before_join') {
                $cell['grid']['holiday'] = 'Before pay start'.($payableFrom ? ' · '.$payableFrom : '');
            } elseif ($companyHoliday && $kind === 'holiday_cutoff') {
                $cell['grid']['holiday'] = 'Company holiday · '.$companyHoliday->name.' · cutoff';
            } elseif ($companyHoliday) {
                $cell['grid']['holiday'] = 'Company holiday · '.$companyHoliday->name;
            } else {
                $cell['grid']['holiday'] = $ownHoliday ? 'Paid day · '.($ownHoliday->name ?: 'Personal') : '';
            }
            $cell['grid']['leave'] = $leave
                ? 'Leave · '.($leave->leaveType?->name ?: 'Leave').($leave->leaveType && ! $leave->leaveType->is_paid ? ' · cutoff' : ' · no cutoff')
                : '';
            $cell['grid']['gate'] = $this->gateNotes($employee, $cursor, $gatePasses->get($key) ?? collect(), $kind);
            if ($kind === 'working' && ! $this->sundayOff($employee, $cursor)) {
                $slice = $this->overtimeOn($employee, $cursor, $attendance->get($key), $gatePasses->get($key) ?? collect());
                if ($slice['minutes'] > 0) {
                    $window = $this->hours->windowFor($employee, $cursor, $rosters->get($key)?->shift);
                    $standardHours = max(1, (int) $window['standard_minutes']) / 60;
                    $hourRate = $cell['day_pay'] / $standardHours;
                    $rupees = round(($slice['minutes'] / 60) * $hourRate, 2);
                    $cell['grid']['ot'] = $this->hourText($slice['minutes']);
                    $overtimeMinutes += $slice['minutes'];
                    $overtimePay += $rupees;
                    $overtime[] = [
                        'date' => $key,
                        'end' => $slice['end'],
                        'out' => $slice['out'],
                        'hours' => $this->hourText($slice['minutes']),
                        'rupees' => $rupees,
                    ];
                }
            }
            if ($companyHoliday) {
                foreach ($cell['cuts'] as $index => $cut) {
                    if (($cut['reason'] ?? '') === 'paid holiday') {
                        $cell['cuts'][$index]['detail'] = $companyHoliday->name;
                    }
                }
            }
            $days[$key] = $cell['grid'];
            foreach ($cell['cuts'] as $cut) {
                $cuts[] = $cut;
            }
            $sumNet += $cell['net'];
            $sumCutoff += $cell['cutoff'];
            $attended += $cell['grid']['attended'];
            $late += $cell['grid']['late'];
            $early += $cell['grid']['early'];
            $break += $cell['grid']['break'];
            $absence += $cell['grid']['absence'];
            $paidLeave += $cell['grid']['paid_leave'];
            $unpaidLeave += $cell['grid']['unpaid_leave'];
            if ($kind !== 'before_join' && $cell['day_pay'] > 0) {
                $counted++;
                $paidFraction += $cell['net'] / $cell['day_pay'];
                $lopFraction += $cell['cutoff'] / $cell['day_pay'];
            }
            $cursor->addDay();
        }

        $monthDays = $start->daysInMonth;
        $fullMonth = $start->day === 1 && $end->isSameDay($start->copy()->endOfMonth());
        $monthly = $this->monthlyOn($salaries, $end);
        if ($fullMonth && $sameSalary && $counted === $monthDays && $sumCutoff < 0.0000001) {
            $earned = round($monthly, 2);
        } else {
            $earned = round($sumNet, 2);
        }

        $dayPay = $monthDays > 0 ? $monthly / $monthDays : 0.0;

        return [
            'earned' => $earned,
            'cutoff' => round($sumCutoff, 2),
            'monthly' => $monthly,
            'day_pay' => round($dayPay, 4),
            'hours_per_day' => (float) ($this->hours->forEmployee($employee) ?? 0),
            'cuts' => $cuts,
            'days' => $days,
            'attended_minutes' => $attended,
            'late_minutes' => $late,
            'early_minutes' => $early,
            'break_minutes' => $break,
            'absence_days' => $absence,
            'paid_leave_days' => $paidLeave,
            'unpaid_leave_days' => $unpaidLeave,
            'paid_fraction' => round($paidFraction, 2),
            'lop_fraction' => round($lopFraction, 2),
            'overtime_minutes' => $overtimeMinutes,
            'overtime_pay' => round($overtimePay, 2),
            'overtime' => $overtime,
        ];
    }

    /**
     * @return array{day_pay: float, net: float, cutoff: float, cuts: list<array{date: string, window: string, in: ?string, out: ?string, minutes: int, rupees: float, reason: string}>, grid: array<string, mixed>}
     */
    public function day(Employee $employee, CarbonInterface $date, float $monthly, int $grace, ?AttendanceDay $attendance, string $kind, ?Shift $shift = null, bool $attendanceOnly = false): array
    {
        $day = Carbon::parse($date)->startOfDay();
        $days = $day->daysInMonth;
        $dayPay = $days > 0 ? $monthly / $days : 0.0;
        $window = $this->hours->windowFor($employee, $day, $shift);
        $in = $this->hours->clock($attendance?->punch_in, '');
        $out = $this->hours->clock($attendance?->punch_out, '');
        $in = $in === '00:00' && ($attendance?->punch_in === null || $attendance?->punch_in === '') ? null : ($attendance?->punch_in ? $in : null);
        $out = $out === '00:00' && ($attendance?->punch_out === null || $attendance?->punch_out === '') ? null : ($attendance?->punch_out ? $out : null);

        $grid = [
            'date' => $day->toDateString(),
            'in' => $in,
            'out' => $out,
            'late' => 0,
            'ot' => 0,
            'early' => 0,
            'break' => (int) ($attendance->minutes_away ?? 0),
            'attended' => (int) ($attendance->minutes_worked ?? 0),
            'paid' => 0,
            'pay' => 0.0,
            'status' => '—',
            'absence' => 0.0,
            'paid_leave' => 0.0,
            'unpaid_leave' => 0.0,
            'window' => $window['label'],
        ];

        if ($kind === 'before_join') {
            $grid['status'] = 'BJ';
            $grid['holiday'] = 'Before joining date';

            return ['day_pay' => $dayPay, 'net' => 0.0, 'cutoff' => 0.0, 'cuts' => [], 'grid' => $grid];
        }

        if ($monthly <= 0 && ! $attendanceOnly) {
            $grid['status'] = 'NS';
            $grid['holiday'] = 'No salary amount on this date';

            return ['day_pay' => $dayPay, 'net' => 0.0, 'cutoff' => 0.0, 'cuts' => [], 'grid' => $grid];
        }

        if ($kind === 'holiday') {
            $grid['status'] = 'H';
            $grid['pay'] = $dayPay;

            return [
                'day_pay' => $dayPay,
                'net' => $dayPay,
                'cutoff' => 0.0,
                'cuts' => [[
                    'date' => $day->toDateString(),
                    'window' => $window['label'],
                    'in' => $in,
                    'out' => $out,
                    'minutes' => 0,
                    'rupees' => 0.0,
                    'reason' => 'paid holiday',
                ]],
                'grid' => $grid,
            ];
        }

        if ($kind === 'holiday_cutoff') {
            $grid['status'] = 'H';
            $grid['absence'] = 1;

            return [
                'day_pay' => $dayPay,
                'net' => 0.0,
                'cutoff' => $dayPay,
                'cuts' => [$this->cut($day, $window['label'], $in, $out, 0, $dayPay, 'holiday cutoff')],
                'grid' => $grid,
            ];
        }

        if ($this->sundayOff($employee, $day)) {
            $grid['status'] = 'N';
            $grid['window'] = 'Sunday off';
            $grid['pay'] = $dayPay;

            return ['day_pay' => $dayPay, 'net' => $dayPay, 'cutoff' => 0.0, 'cuts' => [], 'grid' => $grid];
        }

        if ($kind === 'paid_leave') {
            $grid['status'] = 'L';
            $grid['paid_leave'] = 1;
            $grid['pay'] = $dayPay;

            return ['day_pay' => $dayPay, 'net' => $dayPay, 'cutoff' => 0.0, 'cuts' => [], 'grid' => $grid];
        }

        if ($kind === 'unpaid_leave') {
            $grid['status'] = 'UL';
            $grid['unpaid_leave'] = 1;
            $grid['absence'] = 1;

            return [
                'day_pay' => $dayPay,
                'net' => 0.0,
                'cutoff' => $dayPay,
                'cuts' => [$this->cut($day, $window['label'], $in, $out, 0, $dayPay, 'absent')],
                'grid' => $grid,
            ];
        }

        $departure = $in !== null ? $this->openOfficeDeparture($employee, $day) : null;
        $coverOpenOffice = false;
        if ($departure !== null) {
            $startMinutes = (int) $this->hours->minutes($window['start']);
            $finishMinutes = (int) $this->hours->minutes($window['end']);
            $overnightWindow = (bool) ($window['overnight'] ?? false);
            $leftAt = $this->place((int) $this->hours->minutes($departure->format('H:i:s')), $startMinutes, $finishMinutes, $overnightWindow);
            $outAtNow = $out !== null
                ? $this->place((int) $this->hours->minutes($out), $startMinutes, $finishMinutes, $overnightWindow)
                : null;
            if ($outAtNow === null || $outAtNow <= $leftAt) {
                $out = $window['end'];
                $coverOpenOffice = true;
            }
        }

        if ($in === null || $out === null) {
            $grid['status'] = 'A';
            $grid['absence'] = 1;

            return [
                'day_pay' => $dayPay,
                'net' => 0.0,
                'cutoff' => $dayPay,
                'cuts' => [$this->cut($day, $window['label'], $in, $out, 0, $dayPay, 'absent')],
                'grid' => $grid,
            ];
        }

        $inMinutes = (int) $this->hours->minutes($in);
        $outMinutes = (int) $this->hours->minutes($out);
        $start = (int) $this->hours->minutes($window['start']);
        $finish = (int) $this->hours->minutes($window['end']);
        $overnight = (bool) ($window['overnight'] ?? false);
        $inAt = $this->place($inMinutes, $start, $finish, $overnight);
        $outAt = $this->place($outMinutes, $start, $finish, $overnight);
        $endAt = $overnight ? $finish + 1440 : $finish;
        $late = max(0, $inAt - $start - max(0, $grace));
        $early = (! $overnight && $outMinutes < $inMinutes) ? 0 : max(0, $endAt - $outAt);
        $clocks = $this->hours->breakClocks($employee, $day);
        if ($early > 0 && $clocks['start'] && $clocks['end']) {
            $outClock = Carbon::parse($day->toDateString().' '.$out, 'Asia/Kolkata');
            $endClock = Carbon::parse($day->toDateString().' '.$window['end'], 'Asia/Kolkata');
            $startClock = Carbon::parse($day->toDateString().' '.$window['start'], 'Asia/Kolkata');
            if ($window['overnight'] && $endClock->lessThanOrEqualTo($startClock)) {
                $endClock->addDay();
            }
            if ($window['overnight'] && $outClock->lessThan($startClock)) {
                $outClock->addDay();
            }
            if ($outClock->lt($endClock)) {
                $early = min($early, $this->hours->minutesOutsideBreak($outClock, $endClock, $clocks['start'], $clocks['end']));
            }
        }
        if ($coverOpenOffice) {
            $early = 0;
        }
        if ($early > 0 && $this->leftWithNoCutoff($employee, $day)) {
            $early = 0; // Personal pass left open and the parent chose "No cutoff".
        }
        $personal = max(0, (int) ($attendance->minutes_personal ?? 0));
        $early += $personal;

        $grid['late'] = $late;
        $grid['early'] = $early;
        $grid['status'] = 'P';

        $standard = max(1, (int) $window['standard_minutes']);
        $rate = $dayPay / $standard;
        $cuts = [];
        $raw = 0.0;
        if ($late > 0) {
            $amount = $late * $rate;
            $raw += $amount;
            $cuts[] = $this->cut($day, $window['label'], $in, $out, $late, $amount, 'late');
        }
        if ($early > 0) {
            $amount = $early * $rate;
            $raw += $amount;
            $cuts[] = $this->cut($day, $window['label'], $in, $out, $early, $amount, 'left early');
        }

        $cutoff = min($dayPay, $raw);
        if ($raw > $dayPay && $cuts !== []) {
            $this->cap($cuts, $dayPay);
            $cutoff = $dayPay;
        }

        $grid['pay'] = $dayPay - $cutoff;

        return [
            'day_pay' => $dayPay,
            'net' => $dayPay - $cutoff,
            'cutoff' => $cutoff,
            'cuts' => $cuts,
            'grid' => $grid,
        ];
    }

    /**
     * @param  Collection<int, GatePass>  $passes
     * @return array{minutes: int, end: string, out: string}
     */
    public function overtimeOn(Employee $employee, CarbonInterface $date, ?AttendanceDay $attendance, Collection $passes): array
    {
        $empty = ['minutes' => 0, 'end' => '', 'out' => ''];
        $in = $attendance?->punch_in;
        $out = $attendance?->punch_out;
        if ($in === null || $in === '' || $out === null || $out === '') {
            return $empty;
        }

        $day = Carbon::parse($date)->timezone('Asia/Kolkata')->startOfDay();
        $inAt = Carbon::parse($day->toDateString().' '.$in, 'Asia/Kolkata');
        $outAt = Carbon::parse($day->toDateString().' '.$out, 'Asia/Kolkata');
        if ($outAt->lessThanOrEqualTo($inAt)) {
            $outAt->addDay();
        }
        $finish = $this->hours->fullShiftEnd($employee, $day);
        if ($outAt->lessThanOrEqualTo($finish)) {
            return $empty;
        }

        $minutes = (int) round($finish->diffInMinutes($outAt, true));
        foreach ($passes as $pass) {
            if (! $pass->isOfficeWork() || $pass->out_at === null) {
                continue;
            }
            $from = $pass->out_at->copy()->timezone('Asia/Kolkata');
            $to = $pass->in_at ? $pass->in_at->copy()->timezone('Asia/Kolkata') : $outAt->copy();
            if ($to->lessThanOrEqualTo($from)) {
                continue;
            }
            $minutes -= $this->overlapMinutes($from, $to, $finish, $outAt);
        }

        return [
            'minutes' => max(0, $minutes),
            'end' => $finish->format('d M Y h:i A'),
            'out' => $outAt->format('d M Y h:i A'),
        ];
    }

    public function overtimeLabel(Employee $employee, CarbonInterface $date, ?AttendanceDay $attendance, Collection $passes): ?string
    {
        if ($this->sundayOff($employee, Carbon::parse($date)->startOfDay())) {
            return null;
        }
        $slice = $this->overtimeOn($employee, $date, $attendance, $passes);

        return $slice['minutes'] > 0 ? $this->hourText($slice['minutes']) : null;
    }

    private function overlapMinutes(Carbon $from, Carbon $to, Carbon $start, Carbon $end): int
    {
        $left = $from->greaterThan($start) ? $from->copy() : $start->copy();
        $right = $to->lessThan($end) ? $to->copy() : $end->copy();
        if ($right->lessThanOrEqualTo($left)) {
            return 0;
        }

        return (int) round($left->diffInMinutes($right, true));
    }

    private function hourText(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $hours > 0 ? sprintf('%dh %02dm', $hours, $rest) : sprintf('%dm', $rest);
    }

    private function openOfficeDeparture(Employee $employee, CarbonInterface $day): ?Carbon
    {
        $pass = GatePass::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $day->toDateString())
            ->where('work_type', GatePass::WORK_OFFICE)
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->whereNotNull('out_at')
            ->whereNull('in_at')
            ->orderByDesc('id')
            ->first();

        return $pass?->out_at?->copy()->timezone('Asia/Kolkata');
    }

    private function leftWithNoCutoff(Employee $employee, CarbonInterface $day): bool
    {
        return GatePass::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $day->toDateString())
            ->where('work_type', GatePass::WORK_PERSONAL)
            ->where('no_cutoff', true)
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->whereNotNull('out_at')
            ->whereNull('in_at')
            ->exists();
    }

    private function place(int $clock, int $start, int $finish, bool $overnight): int
    {
        if (! $overnight) {
            return $clock;
        }

        if ($clock >= $start || $clock <= $finish) {
            return $clock >= $start ? $clock : $clock + 1440;
        }

        $afterMorning = $clock - $finish;
        $beforeEvening = $start - $clock;

        return $afterMorning < $beforeEvening ? $clock + 1440 : $clock;
    }

    private function sundayOff(Employee $employee, CarbonInterface $day): bool
    {
        if ((int) Carbon::parse($day)->dayOfWeek !== Carbon::SUNDAY) {
            return false;
        }

        return ! $this->hours->worksSunday($employee, $day);
    }

    /**
     * @param  Collection<int, GatePass>  $passes
     */
    private function gateNotes(Employee $employee, CarbonInterface $day, Collection $passes, string $kind): string
    {
        if ($passes->isEmpty()) {
            return '';
        }

        $bill = $kind === 'working' && ! $this->sundayOff($employee, $day);
        $window = $this->hours->windowFor($employee, $day);
        $clocks = $this->hours->breakClocks($employee, $day);
        $start = Carbon::parse($day->toDateString().' '.$window['start'], 'Asia/Kolkata');
        $finish = Carbon::parse($day->toDateString().' '.$window['end'], 'Asia/Kolkata');
        if (($window['overnight'] ?? false) && $finish->lessThanOrEqualTo($start)) {
            $finish->addDay();
        }

        return $passes->map(function (GatePass $pass) use ($bill, $clocks, $finish): string {
            $left = $pass->out_at?->copy()->timezone('Asia/Kolkata');
            $back = $pass->in_at?->copy()->timezone('Asia/Kolkata');
            $out = $left?->format('H:i') ?? '—';
            $in = $back?->format('H:i') ?? 'still out';
            $minutes = 0;
            if ($bill && $pass->cutsWorkingHours() && $left) {
                $until = $back && $back->greaterThan($left) ? $back : $finish;
                if ($until->greaterThan($left)) {
                    $minutes = $this->hours->minutesOutsideBreak($left, $until, $clocks['start'], $clocks['end']);
                }
            }
            $cut = $minutes > 0 ? $minutes.' min' : ($pass->skipsCutoff() ? 'no cutoff (parent)' : 'no cutoff');

            return $pass->work_type_label.' · '.$out.'–'.$in.' · '.$cut;
        })->implode(' · ');
    }

    /**
     * @param  Collection<int, EmployeeSalary>  $salaries
     */
    /**
     * @param  Collection<int, EmployeeSalary>  $salaries
     */
    private function payableFrom(Employee $employee, Collection $salaries): ?string
    {
        $joinOn = $employee->joining_date?->toDateString();
        $salaryStart = $salaries
            ->sortBy(fn (EmployeeSalary $salary) => $salary->effective_from->toDateString())
            ->first()
            ?->effective_from
            ?->toDateString();

        if ($joinOn && $salaryStart) {
            return $joinOn <= $salaryStart ? $joinOn : $salaryStart;
        }

        return $joinOn ?? $salaryStart;
    }

    /**
     * @param  Collection<int, EmployeeSalary>  $salaries
     */
    private function monthlyOn(Collection $salaries, CarbonInterface $on): float
    {
        $day = Carbon::parse($on)->toDateString();
        $row = $salaries->first(fn (EmployeeSalary $salary) => $salary->effective_from->toDateString() <= $day);

        return $row ? (float) $row->gross_monthly : 0.0;
    }

    /**
     * @param  Collection<int, LeaveRequest>  $leaves
     */
    private function leaveOn(Collection $leaves, CarbonInterface $day): ?LeaveRequest
    {
        $on = Carbon::parse($day)->startOfDay();

        return $leaves->first(function (LeaveRequest $leave) use ($on) {
            return $on->betweenIncluded($leave->starts_on->copy()->startOfDay(), $leave->ends_on->copy()->startOfDay());
        });
    }

    /**
     * @return array{date: string, window: string, in: ?string, out: ?string, minutes: int, rupees: float, reason: string}
     */
    private function cut(CarbonInterface $day, string $window, ?string $in, ?string $out, int $minutes, float $rupees, string $reason): array
    {
        return [
            'date' => $day->toDateString(),
            'window' => $window,
            'in' => $in,
            'out' => $out,
            'minutes' => $minutes,
            'rupees' => round($rupees, 2),
            'reason' => $reason,
        ];
    }

    /**
     * @param  list<array{rupees: float}>  $cuts
     */
    private function cap(array &$cuts, float $dayPay): void
    {
        $left = round($dayPay, 2);
        $last = count($cuts) - 1;
        foreach ($cuts as $index => &$cut) {
            if ($index === $last) {
                $cut['rupees'] = max(0, $left);
                break;
            }
            $cut['rupees'] = min($cut['rupees'], $left);
            $left = round($left - $cut['rupees'], 2);
        }
    }
}
