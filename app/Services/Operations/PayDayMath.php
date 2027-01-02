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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class PayDayMath
{
    public function __construct(
        private readonly WorkHourResolver $hours,
        private readonly AttendanceSessions $sessions,
        private readonly HolidaySandwichEvaluator $sandwich,
        private readonly WorkCalendarResolver $calendar,
        private readonly HolidayResolver $holidays,
    ) {}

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

        EloquentCollection::make($employees->all())->loadMissing(['workHour', 'department.workHour', 'shiftSpans', 'user.roles']);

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
            ->get()
            ->groupBy('company_id')
            ->map(fn (Collection $rows) => $rows->groupBy(fn (Holiday $holiday) => $holiday->holiday_date->toDateString()));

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
                $companyHoliday = $this->holidays->match($employee, $entry['carbon'], $publicHolidays->get($key));
                $ownHoliday = $ownHolidays->get($key);
                if ($ownHoliday || ($companyHoliday && $companyHoliday->kind !== 'cutoff' && ! $companyHoliday->isHalfDay())) {
                    continue;
                }
                if ($companyHoliday && $companyHoliday->kind === 'cutoff' && ! $companyHoliday->isHalfDay()) {
                    $absent += 1.0;

                    continue;
                }
                if ($companyHoliday && $companyHoliday->isHalfDay()) {
                    $hasIn = $day !== null && $day->punch_in !== null && $day->punch_in !== '';
                    $hasOut = $day !== null && $day->punch_out !== null && $day->punch_out !== '';
                    $workedDay = $hasIn && ($hasOut || $openOffice->has($key));
                    if ($workedDay) {
                        $present++;
                    } elseif ($companyHoliday->kind === 'cutoff') {
                        $absent += 1.0;
                    } else {
                        $absent += 0.5;
                    }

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
    /**
     * Preload attendance, sessions, leaves, holidays, gate passes, shift rosters, attendance rules,
     * and salary histories for a batch of employees in constant queries (~9 SQL queries total).
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<string, mixed>
     */
    public function preloadBatch(Collection $employees, CarbonInterface $from, CarbonInterface $to): array
    {
        if ($employees->isEmpty()) {
            return [
                'attendance' => collect(),
                'sessions' => collect(),
                'leaves' => collect(),
                'public_holidays' => collect(),
                'own_holidays' => collect(),
                'gate_passes' => collect(),
                'rosters' => collect(),
                'grace' => collect(),
                'salaries' => collect(),
            ];
        }

        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        $scanStart = $start->copy()->subDays(HolidaySandwichEvaluator::MAX_SCAN_DAYS);
        $scanEnd = $end->copy()->addDays(HolidaySandwichEvaluator::MAX_SCAN_DAYS);
        $employeeIds = $employees->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $companyIds = $employees->pluck('company_id')->unique()->filter()->map(fn ($id) => (int) $id)->values()->all();

        EloquentCollection::make($employees->all())->loadMissing(['workHour', 'department.workHour', 'shiftSpans', 'user.roles']);

        $attendanceByEmployee = AttendanceDay::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', '>=', $scanStart)
            ->whereDate('work_date', '<=', $scanEnd)
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (AttendanceDay $day) => $day->work_date->toDateString()));

        $rangeAttendanceByEmployee = $attendanceByEmployee->map(
            fn (Collection $days) => $days->filter(
                fn (AttendanceDay $day, string $dateKey) => $dateKey >= $start->toDateString() && $dateKey <= $end->toDateString()
            )
        );
        $sessionsByEmployee = $this->sessions->forBatchRange($employees, $start, $end, $rangeAttendanceByEmployee);

        $leavesByEmployee = LeaveRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'approved')
            ->whereDate('starts_on', '<=', $scanEnd)
            ->whereDate('ends_on', '>=', $scanStart)
            ->with('leaveType')
            ->get()
            ->groupBy('employee_id');

        $publicByCompany = Holiday::query()
            ->whereIn('company_id', $companyIds)
            ->whereIn('kind', ['public', 'cutoff'])
            ->whereDate('holiday_date', '>=', $scanStart)
            ->whereDate('holiday_date', '<=', $scanEnd)
            ->get()
            ->groupBy('company_id')
            ->map(fn (Collection $rows) => $rows->groupBy(fn (Holiday $holiday) => $holiday->holiday_date->toDateString()));

        $ownByEmployee = EmployeeHoliday::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('holiday_date', '>=', $scanStart)
            ->whereDate('holiday_date', '<=', $scanEnd)
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (EmployeeHoliday $holiday) => $holiday->holiday_date->toDateString()));

        $gatePassesByEmployee = GatePass::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $end)
            ->orderBy('out_time')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->groupBy(fn (GatePass $pass) => $pass->date->toDateString()));

        $allRostersByEmployee = ShiftRoster::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', '>=', $scanStart)
            ->whereDate('work_date', '<=', $scanEnd)
            ->with('shift')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (ShiftRoster $roster) => $roster->work_date->toDateString()));

        $rostersByEmployee = $allRostersByEmployee->map(
            fn (Collection $rows) => $rows->filter(fn (ShiftRoster $roster) => ! $roster->is_off)
        );

        $rulesByCompany = AttendanceRule::query()
            ->whereIn('company_id', $companyIds)
            ->get()
            ->keyBy('company_id');
        foreach ($companyIds as $cid) {
            if (! $rulesByCompany->has($cid)) {
                $rulesByCompany->put($cid, AttendanceRule::forCompany((int) $cid));
            }
        }
        $graceByCompany = $rulesByCompany->map(fn (AttendanceRule $rule) => (int) $rule->grace_minutes);

        $salariesByEmployee = EmployeeSalary::query()
            ->whereIn('employee_id', $employeeIds)
            ->orderByDesc('effective_from')
            ->get()
            ->groupBy('employee_id');

        return [
            'attendance' => $attendanceByEmployee,
            'sessions' => $sessionsByEmployee,
            'leaves' => $leavesByEmployee,
            'public_holidays' => $publicByCompany,
            'own_holidays' => $ownByEmployee,
            'gate_passes' => $gatePassesByEmployee,
            'rosters' => $rostersByEmployee,
            'all_rosters' => $allRostersByEmployee,
            'rules' => $rulesByCompany,
            'grace' => $graceByCompany,
            'salaries' => $salariesByEmployee,
        ];
    }

    /**
     * Compute range() payloads for a collection of employees without per-employee queries.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array<string, mixed>>
     */
    public function rangesBatch(Collection $employees, CarbonInterface $from, CarbonInterface $to): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $preloaded = $this->preloadBatch($employees, $from, $to);
        $results = [];

        foreach ($employees as $employee) {
            $results[(int) $employee->id] = $this->range(
                $employee,
                $from,
                $to,
                $employee->isPieceSalary(),
                $preloaded,
            );
        }

        return $results;
    }

    public function range(Employee $employee, CarbonInterface $from, CarbonInterface $to, bool $attendanceOnly = false, ?array $preloaded = null): array
    {
        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        $employee->loadMissing(['workHour', 'department.workHour', 'shiftSpans', 'user.roles']);

        if ($preloaded !== null) {
            $empId = (int) $employee->id;
            $companyId = (int) $employee->company_id;
            $attendance = $preloaded['attendance']->get($empId) ?? collect();
            $sessionsByDay = $preloaded['sessions']->get($empId) ?? collect();
            $leaves = $preloaded['leaves']->get($empId) ?? collect();
            $publicHolidays = $preloaded['public_holidays']->get($companyId) ?? collect();
            $ownHolidays = $preloaded['own_holidays']->get($empId) ?? collect();
            $gatePasses = $preloaded['gate_passes']->get($empId) ?? collect();
            $rosters = $preloaded['rosters']->get($empId) ?? collect();
            $allRosters = $preloaded['all_rosters']->get($empId) ?? $rosters;
            $rule = $preloaded['rules']->get($companyId);
            $grace = (int) ($preloaded['grace']->get($companyId) ?? ($rule?->grace_minutes ?? 0));
            $salaries = $preloaded['salaries']->get($empId) ?? collect();
        } else {
            $scanStart = $start->copy()->subDays(HolidaySandwichEvaluator::MAX_SCAN_DAYS);
            $scanEnd = $end->copy()->addDays(HolidaySandwichEvaluator::MAX_SCAN_DAYS);
            $attendance = AttendanceDay::query()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', '>=', $scanStart)
                ->whereDate('work_date', '<=', $scanEnd)
                ->get()
                ->keyBy(fn (AttendanceDay $day) => $day->work_date->toDateString());
            $rangeAttendance = $attendance->filter(
                fn (AttendanceDay $day, string $dateKey) => $dateKey >= $start->toDateString() && $dateKey <= $end->toDateString()
            );
            $sessionsByDay = $this->sessions->forRange($employee, $start, $end, $rangeAttendance);

            $leaves = LeaveRequest::query()
                ->where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->whereDate('starts_on', '<=', $scanEnd)
                ->whereDate('ends_on', '>=', $scanStart)
                ->with('leaveType')
                ->get();

            $publicHolidays = Holiday::query()
                ->where('company_id', $employee->company_id)
                ->whereIn('kind', ['public', 'cutoff'])
                ->whereDate('holiday_date', '>=', $scanStart)
                ->whereDate('holiday_date', '<=', $scanEnd)
                ->get()
                ->groupBy(fn (Holiday $holiday) => $holiday->holiday_date->toDateString());

            $ownHolidays = EmployeeHoliday::query()
                ->where('employee_id', $employee->id)
                ->whereDate('holiday_date', '>=', $scanStart)
                ->whereDate('holiday_date', '<=', $scanEnd)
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

            $allRosters = ShiftRoster::query()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', '>=', $scanStart)
                ->whereDate('work_date', '<=', $scanEnd)
                ->with('shift')
                ->get()
                ->keyBy(fn (ShiftRoster $roster) => $roster->work_date->toDateString());
            $rosters = $allRosters->filter(fn (ShiftRoster $roster) => ! $roster->is_off);

            $rule = AttendanceRule::forCompany((int) $employee->company_id);
            $grace = (int) $rule->grace_minutes;

            $salaries = EmployeeSalary::query()
                ->where('employee_id', $employee->id)
                ->orderByDesc('effective_from')
                ->get();
        }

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

        $payableFrom = $this->payableFrom($employee, $salaries);
        $sandwichContext = [
            'holiday_sandwich_enabled' => (bool) ($rule?->holiday_sandwich_enabled ?? true),
            'mark_absent_without_punch' => (bool) ($rule?->mark_absent_without_punch ?? true),
            'eval_from' => $start->toDateString(),
            'eval_to' => $end->toDateString(),
            'payable_from' => $payableFrom,
            'attendance' => $attendance,
            'leaves' => $leaves,
            'public_holidays' => $publicHolidays,
            'own_holidays' => $ownHolidays,
            'rosters' => $allRosters,
        ];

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
            $beforeJoin = $payableFrom !== null && $key < $payableFrom;
            $leave = $this->leaveOn($leaves, $cursor);
            $companyHoliday = $this->holidays->match($employee, $cursor, $publicHolidays->get($key));
            $ownHoliday = $ownHolidays->get($key);
            $rosterRow = $allRosters->get($key);
            $isOffDay = $this->sundayOff($employee, $cursor)
                || (bool) $rosterRow?->is_off
                || (! $rosterRow && ! $this->calendar->isWorkingDay((int) $employee->company_id, $cursor));

            $daySessions = $sessionsByDay->get($key, collect());

            $kind = 'working';
            if ($beforeJoin || ($cursor->isSunday() && $employee->joining_date?->gt($cursor) && $daySessions->isEmpty())) {
                $kind = 'before_join';
            } elseif ($ownHoliday || ($companyHoliday && $companyHoliday->kind !== 'cutoff')) {
                if ($companyHoliday && $companyHoliday->isHalfDay() && ! $ownHoliday) {
                    $kind = 'half_day_holiday';
                } else {
                    $kind = $this->sandwich->isSandwiched($employee, $cursor, $sandwichContext)
                        ? 'holiday_sandwich'
                        : 'holiday';
                }
            } elseif ($companyHoliday && $companyHoliday->kind === 'cutoff') {
                $kind = $companyHoliday->isHalfDay() ? 'half_day_holiday_cutoff' : 'holiday_cutoff';
            } elseif ($leave) {
                $kind = $leave->leaveType?->is_paid ? 'paid_leave' : 'unpaid_leave';
            } elseif ($isOffDay && $this->sandwich->isSandwiched($employee, $cursor, $sandwichContext)) {
                $kind = 'weekly_off_sandwich';
            }

            // Only an otherwise paid Sunday can lose its pay under the Monday return rule.
            if ($cursor->isSunday() && ! $leave && $daySessions->isEmpty()
                && ($kind === 'holiday' || ($kind === 'working' && $this->sundayOff($employee, $cursor)))
                && $this->returnsAfterAbsentWeek($cursor, $attendance, $leaves)) {
                $kind = 'sunday_return_cutoff';
            }

            $dayPasses = $gatePasses->get($key) ?? collect();
            $cell = $this->day($employee, $cursor, $monthly, $grace, $attendance->get($key), $kind, $rosters->get($key)?->shift, $attendanceOnly, $daySessions, $dayPasses, $companyHoliday);
            if ($kind === 'before_join') {
                $cell['grid']['holiday'] = $beforeJoin ? 'Before pay start · '.$payableFrom : 'Before joining date';
            } elseif ($kind === 'sunday_return_cutoff') {
                $cell['grid']['holiday'] = $companyHoliday
                    ? 'Sunday unpaid · '.$companyHoliday->name.' · No attendance Mon–Sat, returned Monday'
                    : 'Sunday unpaid · No attendance Mon–Sat, returned Monday';
            } elseif ($kind === 'holiday_sandwich') {
                $label = $companyHoliday ? $companyHoliday->name : ($ownHoliday?->name ?: 'Personal');
                $cell['grid']['holiday'] = 'Holiday sandwich · '.$label.' · unpaid cutoff';
            } elseif ($kind === 'weekly_off_sandwich') {
                $cell['grid']['holiday'] = 'Weekly off sandwich · unpaid cutoff';
            } elseif ($companyHoliday && $kind === 'half_day_holiday_cutoff') {
                $cell['grid']['holiday'] = 'Half-day cutoff · '.$companyHoliday->name.' ('.$companyHoliday->timeWindowLabel().')';
            } elseif ($companyHoliday && $kind === 'half_day_holiday') {
                $cell['grid']['holiday'] = 'Half-day holiday · '.$companyHoliday->name.' ('.$companyHoliday->timeWindowLabel().')';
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
            $isPaidHolidayOrSundayOff = $kind === 'holiday' || ($kind === 'working' && $this->sundayOff($employee, $cursor));
            if (in_array($kind, ['working', 'holiday', 'half_day_holiday'], true)) {
                $effectiveWindow = $cell['effective_window'] ?? $this->effectiveWindow($employee, $cursor, $rosters->get($key)?->shift, $daySessions, $kind);
                $slice = $kind === 'half_day_holiday' && $companyHoliday
                    ? $this->halfDayHolidayOvertimeOn($employee, $cursor, $companyHoliday, $rosters->get($key)?->shift, $attendance->get($key), $dayPasses, $daySessions)
                    : $this->overtimeOn($employee, $cursor, $attendance->get($key), $gatePasses->get($key) ?? collect(), $daySessions, $isPaidHolidayOrSundayOff, $effectiveWindow);
                if ($slice['minutes'] > 0) {
                    $standardHoursDec = \App\Support\PayrollMath::decDiv((string) max(1, (int) $effectiveWindow['standard_minutes']), '60');
                    $dayPayForOtDec = $cell['day_pay_dec'] ?? \App\Support\PayrollMath::decStr($cell['day_pay']);
                    $hourRateDec = \App\Support\PayrollMath::decDiv($dayPayForOtDec, $standardHoursDec);
                    $rupeesDec = \App\Support\PayrollMath::decMul(\App\Support\PayrollMath::decDiv((string) $slice['minutes'], '60'), $hourRateDec);
                    $rupees = \App\Support\PayrollMath::roundHalfUp($rupeesDec, 2);
                    $cell['grid']['ot'] = $this->hourText($slice['minutes']);
                    $cell['grid']['ot_rupees'] = $rupees;
                    $cell['grid']['ot_note'] = $this->extraNote($daySessions, $slice['sessions']);
                    $cell['grid']['ot_minutes'] = (int) $slice['minutes'];
                    $cell['grid']['ot_items'] = $this->extraItems($daySessions, $slice['sessions']);
                    $overtimeMinutes += $slice['minutes'];
                    $overtimePayDec = \App\Support\PayrollMath::decAdd($overtimePayDec ?? '0', $rupeesDec);
                    $overtime[] = [
                        'date' => $key,
                        'end' => $slice['end'],
                        'out' => $slice['out'],
                        'hours' => $this->hourText($slice['minutes']),
                        'rupees' => $rupees,
                    ];
                }
            }
            $cell['grid']['day_pay'] = \App\Support\PayrollMath::roundHalfUp($cell['day_pay_dec'] ?? $cell['day_pay'], 2);
            $cell['grid']['cut_rupees'] = \App\Support\PayrollMath::roundHalfUp($cell['cutoff_dec'] ?? $cell['cutoff'], 2);
            $cell['grid']['cut_note'] = $this->cutNote($cell['cuts']);
            $cell['grid']['cut_items'] = $this->cutItems($cell['cuts']);
            $cell['grid']['cut_minutes'] = (int) collect($cell['grid']['cut_items'])->sum('minutes');
            $cell['grid']['ot_minutes'] = $cell['grid']['ot_minutes'] ?? 0;
            $cell['grid']['ot_items'] = $cell['grid']['ot_items'] ?? [];
            [$cell['grid']['day_min'], $cell['grid']['night_min']] = $this->sessions->dayNightMinutes($daySessions);
            $cell['grid']['ot_rupees'] = $cell['grid']['ot_rupees'] ?? 0.0;
            $cell['grid']['ot_note'] = $cell['grid']['ot_note'] ?? '';
            $cell['grid']['net'] = \App\Support\PayrollMath::roundHalfUp($cell['net_dec'] ?? $cell['net'], 2);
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
            $sumNetDec = \App\Support\PayrollMath::decAdd($sumNetDec ?? '0', $cell['net_dec'] ?? $cell['net']);
            $sumCutoffDec = \App\Support\PayrollMath::decAdd($sumCutoffDec ?? '0', $cell['cutoff_dec'] ?? $cell['cutoff']);
            $attended += $cell['grid']['attended'];
            $late += $cell['grid']['late'];
            $early += $cell['grid']['early'];
            $break += $cell['grid']['break'];
            $absence += $cell['grid']['absence'];
            $paidLeave += $cell['grid']['paid_leave'];
            $unpaidLeave += $cell['grid']['unpaid_leave'];
            if ($kind !== 'before_join' && $cell['day_pay'] > 0) {
                $counted++;
                $paidFractionDec = \App\Support\PayrollMath::decAdd(
                    $paidFractionDec ?? '0',
                    \App\Support\PayrollMath::decDiv($cell['net_dec'] ?? $cell['net'], $cell['day_pay_dec'] ?? $cell['day_pay'])
                );
                $lopFractionDec = \App\Support\PayrollMath::decAdd(
                    $lopFractionDec ?? '0',
                    \App\Support\PayrollMath::decDiv($cell['cutoff_dec'] ?? $cell['cutoff'], $cell['day_pay_dec'] ?? $cell['day_pay'])
                );
            }
            $cursor->addDay();
        }

        $monthDays = $start->daysInMonth;
        $fullMonth = $start->day === 1 && $end->isSameDay($start->copy()->endOfMonth());
        $monthly = $this->monthlyOn($salaries, $end);
        $sumCutoffVal = (float) ($sumCutoffDec ?? '0');
        if ($fullMonth && $sameSalary && $counted === $monthDays && $sumCutoffVal < 0.0000001) {
            $earned = \App\Support\PayrollMath::roundHalfUp($monthly, 2);
        } else {
            $earned = \App\Support\PayrollMath::roundHalfUp($sumNetDec ?? '0', 2);
        }

        $dayPay = $monthDays > 0 ? (float) \App\Support\PayrollMath::decDiv((string) $monthly, (string) $monthDays) : 0.0;

        return [
            'earned' => $earned,
            'cutoff' => \App\Support\PayrollMath::roundHalfUp($sumCutoffDec ?? '0', 2),
            'monthly' => $monthly,
            'day_pay' => \App\Support\PayrollMath::roundHalfUp($dayPay, 4),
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
            'paid_fraction' => \App\Support\PayrollMath::roundHalfUp($paidFractionDec ?? '0', 2),
            'lop_fraction' => \App\Support\PayrollMath::roundHalfUp($lopFractionDec ?? '0', 2),
            'overtime_minutes' => $overtimeMinutes,
            'overtime_pay' => \App\Support\PayrollMath::roundHalfUp($overtimePayDec ?? '0', 2),
            'overtime' => $overtime,
        ];
    }

    /**
     * @return array{day_pay: float, net: float, cutoff: float, cuts: list<array{date: string, window: string, in: ?string, out: ?string, minutes: int, rupees: float, reason: string}>, grid: array<string, mixed>}
     */
    public function day(Employee $employee, CarbonInterface $date, float $monthly, int $grace, ?AttendanceDay $attendance, string $kind, ?Shift $shift = null, bool $attendanceOnly = false, ?Collection $sessions = null, ?Collection $dayGatePasses = null, ?Holiday $companyHoliday = null): array
    {
        $day = Carbon::parse($date)->startOfDay();
        $days = $day->daysInMonth;
        $dayPayDec = $days > 0 ? \App\Support\PayrollMath::decDiv((string) $monthly, (string) $days) : \App\Support\PayrollMath::decStr(0);
        $dayPay = (float) $dayPayDec;
        $sessions ??= $this->sessions->forDay($employee, $day, $attendance);
        $window = $this->effectiveWindow($employee, $day, $shift, $sessions, $kind);
        $in = $this->hours->clock($attendance?->punch_in, '');
        $out = $this->hours->clock($attendance?->punch_out, '');
        $in = $in === '00:00' && ($attendance?->punch_in === null || $attendance?->punch_in === '') ? null : ($attendance?->punch_in ? $in : null);
        $out = $out === '00:00' && ($attendance?->punch_out === null || $attendance?->punch_out === '') ? null : ($attendance?->punch_out ? $out : null);

        $grid = [
            'date' => $day->toDateString(),
            'in' => $in,
            'out' => $out,
            'in_manual' => (bool) $attendance?->inIsManual(),
            'out_manual' => (bool) $attendance?->outIsManual(),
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

            return ['day_pay' => $dayPay, 'day_pay_dec' => $dayPayDec, 'net' => 0.0, 'net_dec' => '0', 'cutoff' => 0.0, 'cutoff_dec' => '0', 'effective_window' => $window, 'cuts' => [], 'grid' => $grid];
        }

        if ($monthly <= 0 && ! $attendanceOnly) {
            $grid['status'] = 'NS';
            $grid['holiday'] = 'No salary amount on this date';

            return ['day_pay' => $dayPay, 'day_pay_dec' => $dayPayDec, 'net' => 0.0, 'net_dec' => '0', 'cutoff' => 0.0, 'cutoff_dec' => '0', 'effective_window' => $window, 'cuts' => [], 'grid' => $grid];
        }

        if ($kind === 'holiday') {
            $grid['status'] = 'H';
            $grid['pay'] = $dayPay;
            $sessions ??= $this->sessions->forDay($employee, $day, $attendance);
            if ($sessions->isNotEmpty()) {
                $grid['session_items'] = $this->sessionItems($sessions);
                $grid['sessions'] = $this->sessionLines($sessions);
                if ($grid['attended'] <= 0) {
                    $grid['attended'] = max(0, $this->sessions->grossMinutes($sessions) - (int) ($attendance?->minutes_personal ?? 0));
                }
            }

            return [
                'day_pay' => $dayPay,
                'day_pay_dec' => $dayPayDec,
                'net' => $dayPay,
                'net_dec' => $dayPayDec,
                'cutoff' => 0.0,
                'cutoff_dec' => '0',
                'effective_window' => $window,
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

        if (in_array($kind, ['half_day_holiday', 'half_day_holiday_cutoff'], true)) {
            $sessions ??= $this->sessions->forDay($employee, $day, $attendance);
            if ($sessions->isNotEmpty()) {
                $grid['session_items'] = $this->sessionItems($sessions);
                $grid['sessions'] = $this->sessionLines($sessions);
                if ($grid['attended'] <= 0) {
                    $grid['attended'] = max(0, $this->sessions->grossMinutes($sessions) - (int) ($attendance?->minutes_personal ?? 0));
                }
            }

            $shiftStart = Carbon::parse($day->toDateString().' '.$window['start'], 'Asia/Kolkata');
            $shiftEnd = Carbon::parse($day->toDateString().' '.$window['end'], 'Asia/Kolkata');
            if ($shiftEnd->lessThanOrEqualTo($shiftStart)) {
                $shiftEnd->addDay();
            }
            $clocks = $this->hours->breakClocks($employee, $day);
            $netShiftMinutes = max(1, $this->hours->minutesOutsideBreak($shiftStart, $shiftEnd, $clocks['start'], $clocks['end']));
            $win = $companyHoliday ? $this->holidays->holidayWindow($companyHoliday, $day, $shiftStart) : null;
            if ($win === null) {
                $halfEnd = $shiftStart->copy()->addMinutes(intdiv((int) round($shiftStart->diffInMinutes($shiftEnd, true)), 2));
                $win = ['start' => $shiftStart->copy(), 'end' => $halfEnd];
            }
            $split = $this->holidays->halfDaySplit($shiftStart, $shiftEnd, $win['start'], $win['end']);
            $netWorkMinutes = 0;
            foreach ($split['work_segments'] as $seg) {
                $netWorkMinutes += $this->hours->minutesOutsideBreak($seg['start'], $seg['end'], $clocks['start'], $clocks['end']);
            }
            $netWorkMinutes = min($netShiftMinutes, max(0, $netWorkMinutes));
            $netHolidayMinutes = max(0, $netShiftMinutes - $netWorkMinutes);

            $effectiveSessions = $sessions;
            if ($in !== null) {
                $departure = $this->openOfficeDeparture($employee, $day, $dayGatePasses);
                if ($departure !== null) {
                    $effectiveSessions = $sessions->map(function (array $s) use ($shiftEnd): array {
                        if ($s['out'] === null) {
                            $s['out'] = $shiftEnd->copy();
                        }

                        return $s;
                    });
                }
            }

            $missedWork = $this->holidays->missedWorkMinutes($employee, $day, $split['work_segments'], $effectiveSessions, $grace);
            $personal = max(0, (int) ($attendance?->minutes_personal ?? 0));
            $missedWork = min($netWorkMinutes, $missedWork + $personal);
            if ($missedWork > 0 && $this->leftWithNoCutoff($employee, $day, $dayGatePasses)) {
                $missedWork = 0;
            }

            $rateDec = \App\Support\PayrollMath::decDiv($dayPayDec, (string) $netShiftMinutes);
            $cuts = [];
            $workCutoffDec = '0';
            if ($missedWork > 0) {
                $workShareDec = \App\Support\PayrollMath::decMul($dayPayDec, \App\Support\PayrollMath::decDiv((string) $netWorkMinutes, (string) $netShiftMinutes));
                $rawWorkCutDec = \App\Support\PayrollMath::decMul((string) $missedWork, $rateDec);
                $workCutoffDec = bccomp($rawWorkCutDec, $workShareDec, 10) > 0 ? $workShareDec : $rawWorkCutDec;
                $cuts[] = $this->cut($day, $window['label'], $in, $out, $missedWork, (float) $workCutoffDec, 'half-day holiday work cutoff');
            }

            $holidayCutoffDec = '0';
            if ($kind === 'half_day_holiday_cutoff' && $netHolidayMinutes > 0) {
                $holidayCutoffDec = \App\Support\PayrollMath::decMul($dayPayDec, \App\Support\PayrollMath::decDiv((string) $netHolidayMinutes, (string) $netShiftMinutes));
                $cuts[] = $this->cut($day, $window['label'], $in, $out, $netHolidayMinutes, (float) $holidayCutoffDec, 'half-day holiday cutoff');
            }

            $rawTotalDec = \App\Support\PayrollMath::decAdd($workCutoffDec, $holidayCutoffDec);
            $cappedToDay = bccomp($rawTotalDec, $dayPayDec, 10) > 0;
            $totalCutoffDec = $cappedToDay ? $dayPayDec : $rawTotalDec;
            if ($cuts !== [] && $cappedToDay) {
                $this->cap($cuts, $dayPayDec);
            }
            $netHalfDec = \App\Support\PayrollMath::decSub($dayPayDec, $totalCutoffDec);
            if (bccomp($netHalfDec, '0', 10) < 0) {
                $netHalfDec = '0';
            }

            $hasClosedSession = $effectiveSessions->contains(fn (array $s) => $s['out'] !== null);
            $grid['late'] = $missedWork;
            $grid['status'] = ($hasClosedSession && $missedWork < $netWorkMinutes) ? 'P' : 'HD';
            $grid['absence'] = $dayPay > 0 ? \App\Support\PayrollMath::roundHalfUp(\App\Support\PayrollMath::decDiv($totalCutoffDec, $dayPayDec), 2) : 0.0;
            $grid['pay'] = \App\Support\PayrollMath::roundHalfUp($netHalfDec, 2);

            return [
                'day_pay' => $dayPay,
                'day_pay_dec' => $dayPayDec,
                'net' => (float) $netHalfDec,
                'net_dec' => $netHalfDec,
                'cutoff' => (float) $totalCutoffDec,
                'cutoff_dec' => $totalCutoffDec,
                'effective_window' => $window,
                'cuts' => $cuts,
                'grid' => $grid,
            ];
        }

        if ($kind === 'holiday_cutoff' || $kind === 'holiday_sandwich') {
            $grid['status'] = 'H';
            $grid['absence'] = 1;
            $reason = $kind === 'holiday_sandwich' ? 'holiday sandwich cutoff' : 'holiday cutoff';

            return [
                'day_pay' => $dayPay,
                'day_pay_dec' => $dayPayDec,
                'net' => 0.0,
                'net_dec' => '0',
                'cutoff' => $dayPay,
                'cutoff_dec' => $dayPayDec,
                'effective_window' => $window,
                'cuts' => [$this->cut($day, $window['label'], $in, $out, 0, $dayPay, $reason)],
                'grid' => $grid,
            ];
        }

        if ($kind === 'weekly_off_sandwich' || $kind === 'sunday_return_cutoff') {
            $grid['status'] = $this->sundayOff($employee, $day) ? 'N' : 'H';
            $grid['window'] = $this->sundayOff($employee, $day) ? 'Sunday off' : 'Weekly off';
            $grid['absence'] = 1;
            $reason = $kind === 'sunday_return_cutoff' ? 'No attendance Mon–Sat, returned Monday' : 'weekly off sandwich cutoff';

            return [
                'day_pay' => $dayPay,
                'day_pay_dec' => $dayPayDec,
                'net' => 0.0,
                'net_dec' => '0',
                'cutoff' => $dayPay,
                'cutoff_dec' => $dayPayDec,
                'effective_window' => $window,
                'cuts' => [$this->cut($day, $grid['window'], $in, $out, 0, $dayPay, $reason)],
                'grid' => $grid,
            ];
        }

        if ($this->sundayOff($employee, $day)) {
            $grid['status'] = 'N';
            $grid['window'] = 'Sunday off';
            $grid['pay'] = $dayPay;
            $sessions ??= $this->sessions->forDay($employee, $day, $attendance);
            if ($sessions->isNotEmpty()) {
                $grid['session_items'] = $this->sessionItems($sessions);
                $grid['sessions'] = $this->sessionLines($sessions);
                if ($grid['attended'] <= 0) {
                    $grid['attended'] = max(0, $this->sessions->grossMinutes($sessions) - (int) ($attendance?->minutes_personal ?? 0));
                }
            }

            return ['day_pay' => $dayPay, 'day_pay_dec' => $dayPayDec, 'net' => $dayPay, 'net_dec' => $dayPayDec, 'cutoff' => 0.0, 'cutoff_dec' => '0', 'effective_window' => $window, 'cuts' => [], 'grid' => $grid];
        }

        if ($kind === 'paid_leave') {
            $grid['status'] = 'L';
            $grid['paid_leave'] = 1;
            $grid['pay'] = $dayPay;

            return ['day_pay' => $dayPay, 'day_pay_dec' => $dayPayDec, 'net' => $dayPay, 'net_dec' => $dayPayDec, 'cutoff' => 0.0, 'cutoff_dec' => '0', 'effective_window' => $window, 'cuts' => [], 'grid' => $grid];
        }

        if ($kind === 'unpaid_leave') {
            $grid['status'] = 'UL';
            $grid['unpaid_leave'] = 1;
            $grid['absence'] = 1;

            return [
                'day_pay' => $dayPay,
                'day_pay_dec' => $dayPayDec,
                'net' => 0.0,
                'net_dec' => '0',
                'cutoff' => $dayPay,
                'cutoff_dec' => $dayPayDec,
                'effective_window' => $window,
                'cuts' => [$this->cut($day, $window['label'], $in, $out, 0, $dayPay, 'absent')],
                'grid' => $grid,
            ];
        }

        $sessions ??= $this->sessions->forDay($employee, $day, $attendance);
        $multi = $sessions->count() >= 2 && $sessions->contains(fn (array $session) => $session['out'] !== null);
        $grid['session_items'] = $this->sessionItems($sessions);
        $grid['sessions'] = $this->sessionLines($sessions);
        $gap = 0;
        $coverOpenOffice = false;
        if ($multi) {
            // Several sessions: late, early and the gaps between sessions come from real timestamps.
            [$late, $early, $gap] = $this->multiSessionCuts($employee, $day, $window, $sessions, $grace);
            $in = $sessions->first()['in']->format('H:i');
            $last = $sessions->last();
            $out = $last['out'] ? $last['out']->format('H:i') : $out;
        } else {
            $departure = $in !== null ? $this->openOfficeDeparture($employee, $day, $dayGatePasses) : null;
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
                    'day_pay_dec' => $dayPayDec,
                    'net' => 0.0,
                    'net_dec' => '0',
                    'cutoff' => $dayPay,
                    'cutoff_dec' => $dayPayDec,
                    'effective_window' => $window,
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
            if ($early > 0 && $this->leftWithNoCutoff($employee, $day, $dayGatePasses)) {
                $early = 0; // Personal pass left open and the parent chose "No cutoff".
            }
        }
        if ($multi && $early > 0 && $this->leftWithNoCutoff($employee, $day, $dayGatePasses)) {
            $early = 0;
        }
        $personal = max(0, (int) ($attendance->minutes_personal ?? 0));
        $early += $personal;

        $grid['late'] = $late;
        $grid['early'] = $early;
        $grid['status'] = 'P';

        $standard = max(1, (int) $window['standard_minutes']);
        $rateDec = \App\Support\PayrollMath::decDiv($dayPayDec, (string) $standard);
        $cuts = [];
        $rawDec = '0';
        if ($late > 0) {
            $amountDec = \App\Support\PayrollMath::decMul((string) $late, $rateDec);
            $rawDec = \App\Support\PayrollMath::decAdd($rawDec, $amountDec);
            $cuts[] = $this->cut($day, $window['label'], $in, $out, $late, (float) $amountDec, 'late');
        }
        if ($early > 0) {
            $amountDec = \App\Support\PayrollMath::decMul((string) $early, $rateDec);
            $rawDec = \App\Support\PayrollMath::decAdd($rawDec, $amountDec);
            $cuts[] = $this->cut($day, $window['label'], $in, $out, $early, (float) $amountDec, 'left early');
        }
        if ($gap > 0) {
            $amountDec = \App\Support\PayrollMath::decMul((string) $gap, $rateDec);
            $rawDec = \App\Support\PayrollMath::decAdd($rawDec, $amountDec);
            $cuts[] = $this->cut($day, $window['label'], $in, $out, $gap, (float) $amountDec, 'away between sessions');
        }
        $grid['gap'] = $gap;

        $capped = $cuts !== [] && bccomp($rawDec, $dayPayDec, 10) > 0;
        $cutoffDec = $capped ? $dayPayDec : $rawDec;
        if ($capped) {
            $this->cap($cuts, $dayPayDec);
        }

        $netDec = \App\Support\PayrollMath::decSub($dayPayDec, $cutoffDec);
        if (bccomp($netDec, '0', 10) < 0) {
            $netDec = '0';
        }
        $cutoff = (float) $cutoffDec;
        $net = (float) $netDec;
        $grid['pay'] = $net;

        return [
            'day_pay' => $dayPay,
            'day_pay_dec' => $dayPayDec,
            'net' => $net,
            'net_dec' => $netDec,
            'cutoff' => $cutoff,
            'cutoff_dec' => $cutoffDec,
            'effective_window' => $window,
            'cuts' => $cuts,
            'grid' => $grid,
        ];
    }

    /**
     * Extra time for a Half-Day Public Holiday: time worked inside the Paid Holiday window
     * plus regular early/late overtime outside the full shift.
     *
     * @param  Collection<int, GatePass>  $passes
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>|null  $sessions
     * @return array{minutes: int, end: string, out: string, sessions: list<array{index: int, minutes: int}>}
     */
    public function halfDayHolidayOvertimeOn(
        Employee $employee,
        CarbonInterface $date,
        Holiday $holiday,
        ?Shift $shift,
        ?AttendanceDay $attendance,
        Collection $passes,
        ?Collection $sessions = null,
    ): array {
        $empty = ['minutes' => 0, 'end' => '', 'out' => '', 'sessions' => []];
        $day = Carbon::parse($date)->timezone('Asia/Kolkata')->startOfDay();
        $sessions ??= $this->sessions->forDay($employee, $day, $attendance);
        $window = $this->hours->windowFor($employee, $day, $shift);
        $shiftStart = Carbon::parse($day->toDateString().' '.$window['start'], 'Asia/Kolkata');
        $shiftEnd = Carbon::parse($day->toDateString().' '.$window['end'], 'Asia/Kolkata');
        if ($shiftEnd->lessThanOrEqualTo($shiftStart)) {
            $shiftEnd->addDay();
        }

        $rows = $this->holidays->halfDayOvertimeBySession($employee, $day, $holiday, $shiftStart, $shiftEnd, $sessions, $passes);
        if ($rows === []) {
            return $empty;
        }

        $closed = $sessions->filter(fn (array $session) => $session['out'] !== null);
        $lastOut = $closed->last()['out'];

        return [
            'minutes' => (int) collect($rows)->sum('minutes'),
            'end' => 'Half-day holiday · '.$holiday->timeWindowLabel(),
            'out' => $lastOut->format('d M Y h:i A'),
            'sessions' => $rows,
        ];
    }

    /**
     * Resolve effective shift window for a date, automatically using the department's or employee's
     * configured Night window when a Day-profile employee has <=15m day overlap and >=4h night overlap
     * with no explicit ShiftRoster override.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     * @return array{start: string, end: string, label: string, standard_minutes: int, overnight: bool}
     */
    private function effectiveWindow(Employee $employee, CarbonInterface $day, ?Shift $shift, Collection $sessions, string $kind): array
    {
        $window = $this->hours->windowFor($employee, $day, $shift);
        if ($kind !== 'working' || $shift !== null || ($window['overnight'] ?? false) || $this->sundayOff($employee, $day) || $sessions->isEmpty()) {
            return $window;
        }

        $nightWindow = $this->hours->configuredNightWindow($employee);
        if (! $nightWindow) {
            return $window;
        }

        $dayDate = Carbon::parse($day)->timezone('Asia/Kolkata')->toDateString();
        $dayStart = Carbon::parse($dayDate.' '.$window['start'], 'Asia/Kolkata');
        $dayEnd = Carbon::parse($dayDate.' '.$window['end'], 'Asia/Kolkata');
        if ($dayEnd->lessThanOrEqualTo($dayStart)) {
            $dayEnd->addDay();
        }
        $nightStart = Carbon::parse($dayDate.' '.$nightWindow['start'], 'Asia/Kolkata');
        $nightEnd = Carbon::parse($dayDate.' '.$nightWindow['end'], 'Asia/Kolkata');
        if ($nightEnd->lessThanOrEqualTo($nightStart)) {
            $nightEnd->addDay();
        }

        $dayOverlap = 0;
        $nightOverlap = 0;
        foreach ($sessions as $session) {
            $sIn = $session['in'];
            $sOut = $session['out'] ?? null;
            if (! $sIn instanceof Carbon || ! $sOut instanceof Carbon || $sOut->lessThanOrEqualTo($sIn)) {
                continue;
            }
            $dFrom = $sIn->greaterThan($dayStart) ? $sIn : $dayStart;
            $dTo = $sOut->lessThan($dayEnd) ? $sOut : $dayEnd;
            if ($dTo->greaterThan($dFrom)) {
                $dayOverlap += (int) round($dFrom->diffInMinutes($dTo, true));
            }
            $nFrom = $sIn->greaterThan($nightStart) ? $sIn : $nightStart;
            $nTo = $sOut->lessThan($nightEnd) ? $sOut : $nightEnd;
            if ($nTo->greaterThan($nFrom)) {
                $nightOverlap += (int) round($nFrom->diffInMinutes($nTo, true));
            }
        }

        return ($dayOverlap <= 15 && $nightOverlap >= 240) ? $nightWindow : $window;
    }

    /**
     * Extra time of one IN date: the time after the shift end, and any whole session before the shift starts.
     * Every session counts on the date of its IN. A night session after a day shift is all extra.
     *
     * @param  Collection<int, GatePass>  $passes
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>|null  $sessions
     * @param  array{start: string, end: string, label: string, standard_minutes: int, overnight: bool}|null  $window
     * @return array{minutes: int, end: string, out: string, sessions: list<array{index: int, minutes: int}>}
     */
    public function overtimeOn(Employee $employee, CarbonInterface $date, ?AttendanceDay $attendance, Collection $passes, ?Collection $sessions = null, bool $paidOffDay = false, ?array $window = null): array
    {
        $empty = ['minutes' => 0, 'end' => '', 'out' => '', 'sessions' => []];
        $day = Carbon::parse($date)->timezone('Asia/Kolkata')->startOfDay();
        $sessions ??= $this->sessions->forDay($employee, $day, $attendance);
        $resolvedWindow = $window ?? $this->hours->windowFor($employee, $day);
        $rows = $paidOffDay
            ? $this->sessions->offDayExtraBySession($employee, $day, $sessions, $passes)
            : $this->sessions->extraBySession($employee, $day, $sessions, $passes, $window);
        if ($rows === []) {
            return $empty;
        }

        $closed = $sessions->filter(fn (array $session) => $session['out'] !== null);
        if ($closed->isEmpty()) {
            return $empty;
        }
        $lastOut = $closed->last()['out'];
        $endStamp = Carbon::parse($day->toDateString().' '.$resolvedWindow['end'], 'Asia/Kolkata');
        $startStamp = Carbon::parse($day->toDateString().' '.$resolvedWindow['start'], 'Asia/Kolkata');
        if ($endStamp->lessThanOrEqualTo($startStamp)) {
            $endStamp->addDay();
        }

        return [
            'minutes' => (int) collect($rows)->sum('minutes'),
            'end' => $paidOffDay
                ? ($closed->first()['in']->format('d M Y h:i A').' · '.($this->sundayOff($employee, $day) ? 'Sunday off' : 'Holiday'))
                : ($window !== null ? $endStamp->format('d M Y h:i A') : $this->hours->fullShiftEnd($employee, $day)->format('d M Y h:i A')),
            'out' => $lastOut->format('d M Y h:i A'),
            'sessions' => $rows,
        ];
    }

    /**
     * Compact minute lines for the salary grid. Times live in session_items for the info card.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     * @return list<string>
     */
    public function sessionLines(Collection $sessions): array
    {
        return array_map(fn (array $item): string => $item['minutes_label'], $this->sessionItems($sessions));
    }

    /**
     * One row per session for the Sessions info card (times + minutes).
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     * @return list<array{label: string, minutes: int, minutes_label: string}>
     */
    public function sessionItems(Collection $sessions): array
    {
        return $sessions->values()->map(function (array $session, int $index): array {
            $in = $session['in'];
            if ($session['out'] === null) {
                return [
                    'label' => 'Session '.($index + 1).' · '.$in->format('h:i A').' – still in',
                    'minutes' => 0,
                    'minutes_label' => 'open',
                ];
            }
            $out = $session['out'];
            $mark = $out->toDateString() !== $in->toDateString() ? ' (+1)' : '';
            $minutes = (int) $session['minutes'];

            return [
                'label' => 'Session '.($index + 1).' · '.$in->format('h:i A').' – '.$out->format('h:i A').$mark,
                'minutes' => $minutes,
                'minutes_label' => $minutes.' m',
            ];
        })->all();
    }

    /**
     * Late, early and the gaps between sessions for a date with more than one session.
     *
     * @param  array{start: string, end: string}  $window
     * @param  Collection<int, array{in: Carbon, out: ?Carbon}>  $sessions
     * @return array{0: int, 1: int, 2: int}
     */
    private function multiSessionCuts(Employee $employee, Carbon $day, array $window, Collection $sessions, int $grace): array
    {
        $start = Carbon::parse($day->toDateString().' '.$window['start'], 'Asia/Kolkata');
        $end = Carbon::parse($day->toDateString().' '.$window['end'], 'Asia/Kolkata');
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }
        $clocks = $this->hours->breakClocks($employee, $day);

        $first = $sessions->first();
        $late = $first['in']->greaterThan($start)
            ? max(0, (int) round($start->diffInMinutes($first['in'], true)) - max(0, $grace))
            : 0;

        $core = $sessions->filter(fn (array $session) => $session['in']->lessThan($end))->values();
        $lastCore = $core->last();
        $early = 0;
        if ($lastCore && $lastCore['out'] !== null && $lastCore['out']->lessThan($end)) {
            $early = $this->hours->minutesOutsideBreak($lastCore['out'], $end, $clocks['start'], $clocks['end']);
        }

        $gap = 0;
        $list = $sessions->values();
        for ($i = 0; $i < $list->count() - 1; $i++) {
            $left = $list[$i];
            $right = $list[$i + 1];
            if ($left['out'] === null || ! $right['in']->lessThan($end)) {
                continue;
            }
            $from = $left['out']->greaterThan($start) ? $left['out'] : $start;
            $to = $right['in']->lessThan($end) ? $right['in'] : $end;
            if ($to->greaterThan($from)) {
                $gap += $this->hours->minutesOutsideBreak($from, $to, $clocks['start'], $clocks['end']);
            }
        }

        return [$late, $early, $gap];
    }

    public function overtimeLabel(Employee $employee, CarbonInterface $date, ?AttendanceDay $attendance, Collection $passes, ?Collection $sessions = null): ?string
    {
        $day = Carbon::parse($date)->startOfDay();
        $companyHoliday = Holiday::query()
            ->where('company_id', (int) $employee->company_id)
            ->whereDate('holiday_date', $day->toDateString())
            ->where('kind', '!=', 'cutoff')
            ->exists();
        $paidOffDay = $companyHoliday || $this->sundayOff($employee, $day);
        $slice = $this->overtimeOn($employee, $date, $attendance, $passes, $sessions, $paidOffDay);

        return $slice['minutes'] > 0 ? $this->hourText($slice['minutes']) : null;
    }

    /**
     * Which sessions carry the extra time, for the salary grid.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon}>  $sessions
     * @param  list<array{index: int, minutes: int}>  $rows
     */
    private function extraNote(Collection $sessions, array $rows): string
    {
        $list = $sessions->values();

        return collect($rows)->map(function (array $row) use ($list): string {
            $session = $list[$row['index']] ?? null;
            $clock = $session ? $session['in']->format('h:i A').' – '.($session['out']?->format('h:i A') ?? '…') : '';

            return 'Session '.($row['index'] + 1).' '.$clock.' · '.(int) $row['minutes'].' m extra';
        })->implode('; ');
    }

    /**
     * One row per session that carries extra time, for the hover card.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon}>  $sessions
     * @param  list<array{index: int, minutes: int}>  $rows
     * @return list<array{label: string, minutes: int}>
     */
    private function extraItems(Collection $sessions, array $rows): array
    {
        $list = $sessions->values();

        return collect($rows)->map(function (array $row) use ($list): array {
            $session = $list[$row['index']] ?? null;
            $clock = $session ? $session['in']->format('h:i A').' – '.($session['out']?->format('h:i A') ?? '…') : '';

            return ['label' => 'Session '.($row['index'] + 1).' · '.$clock, 'minutes' => (int) $row['minutes']];
        })->values()->all();
    }

    /**
     * One row per cut of the day, for the hover card.
     *
     * @param  list<array{minutes: int, rupees: float, reason: string}>  $cuts
     * @return list<array{reason: string, minutes: int, full_day: bool}>
     */
    private function cutItems(array $cuts): array
    {
        return collect($cuts)
            ->filter(fn (array $cut) => (float) $cut['rupees'] > 0)
            ->map(fn (array $cut): array => [
                'reason' => ucfirst((string) $cut['reason']).(! empty($cut['detail']) ? ' · '.$cut['detail'] : ''),
                'minutes' => (int) $cut['minutes'],
                'full_day' => (int) $cut['minutes'] === 0,
            ])->values()->all();
    }

    /**
     * Plain words for what was cut that day.
     *
     * @param  list<array{minutes: int, rupees: float, reason: string}>  $cuts
     */
    private function cutNote(array $cuts): string
    {
        return collect($cuts)
            ->filter(fn (array $cut) => (float) $cut['rupees'] > 0)
            ->map(function (array $cut): string {
                $reason = ucfirst((string) $cut['reason']);
                $minutes = (int) $cut['minutes'];

                return $minutes > 0 ? $reason.' · '.$minutes.' min' : $reason.' · full day';
            })
            ->implode('; ');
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

    private function openOfficeDeparture(Employee $employee, CarbonInterface $day, ?Collection $dayGatePasses = null): ?Carbon
    {
        if ($dayGatePasses !== null) {
            $pass = $dayGatePasses
                ->filter(fn (GatePass $pass): bool => $pass->work_type === GatePass::WORK_OFFICE
                    && in_array($pass->status, [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED], true)
                    && $pass->out_at !== null
                    && $pass->in_at === null)
                ->sortByDesc('id')
                ->first();

            return $pass?->out_at?->copy()->timezone('Asia/Kolkata');
        }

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

    private function leftWithNoCutoff(Employee $employee, CarbonInterface $day, ?Collection $dayGatePasses = null): bool
    {
        if ($dayGatePasses !== null) {
            return $dayGatePasses->contains(fn (GatePass $pass): bool => $pass->work_type === GatePass::WORK_PERSONAL
                && (bool) $pass->no_cutoff
                && in_array($pass->status, [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED], true)
                && $pass->out_at !== null
                && $pass->in_at === null);
        }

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

    /** The preloaded attendance window includes both sides of the selected sheet. */
    private function returnsAfterAbsentWeek(Carbon $sunday, Collection $attendance, Collection $leaves): bool
    {
        // Sunday itself and the six preceding days (Mon–Sat) must all be unworked without paid leave,
        // and the employee resumes attendance on Monday (+1).
        for ($offset = 1; $offset >= -6; $offset--) {
            $day = $sunday->copy()->addDays($offset);
            $row = $attendance->get($day->toDateString());
            $worked = $row && (filled($row->punch_in) || filled($row->punch_out) || $row->minutes_worked > 0);
            if ($offset === 1) {
                if (! $worked) {
                    return false;
                }
                continue;
            }
            if ($worked) {
                return false;
            }
            $leave = $this->leaveOn($leaves, $day);
            if ($leave && $leave->leaveType?->is_paid) {
                return false;
            }
        }

        return true;
    }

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
            'rupees' => \App\Support\PayrollMath::roundHalfUp($rupees, 2),
            'reason' => $reason,
        ];
    }

    /**
     * @param  list<array{rupees: float}>  $cuts
     */
    private function cap(array &$cuts, float|string $dayPay): void
    {
        $left = \App\Support\PayrollMath::roundHalfUp($dayPay, 2);
        $last = count($cuts) - 1;
        foreach ($cuts as $index => &$cut) {
            if ($index === $last) {
                $cut['rupees'] = max(0.0, \App\Support\PayrollMath::roundHalfUp($left, 2));
                break;
            }
            $cut['rupees'] = min($cut['rupees'], $left);
            $left = \App\Support\PayrollMath::roundHalfUp(\App\Support\PayrollMath::decSub($left, $cut['rupees']), 2);
        }
    }
}
