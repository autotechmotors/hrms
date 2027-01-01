<?php

namespace App\Services\Operations;

use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\EmployeeHoliday;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\ShiftRoster;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Evaluates the configurable Holiday Sandwich Rule across contiguous holiday and
 * weekly-off blocks, consistently for both attendance calculation and payroll math.
 *
 * When enabled: if an employee is absent (unexcused) on the nearest working day
 * immediately preceding a holiday/off block AND absent on the nearest working day
 * immediately following that block, every closed holiday/off day inside the block
 * is treated as an unpaid cutoff. Approved leave, actual worked punches, joining
 * boundaries, and untracked external dates prevent false positives.
 */
class HolidaySandwichEvaluator
{
    public const MAX_SCAN_DAYS = 14;

    public const REMARK = 'Holiday sandwich cutoff';

    public function __construct(
        private readonly WorkCalendarResolver $calendar,
        private readonly WorkHourResolver $hours,
        private readonly HolidayResolver $holidays,
    ) {}

    /**
     * Determine if `$date` falls in a closed holiday/off block sandwiched by two absent working days.
     *
     * @param  array{
     *     holiday_sandwich_enabled: bool,
     *     mark_absent_without_punch: bool,
     *     eval_from: ?string,
     *     eval_to: ?string,
     *     payable_from: ?string,
     *     attendance: Collection<string, AttendanceDay>,
     *     leaves: Collection<int, LeaveRequest>,
     *     public_holidays: Collection<string, Holiday>,
     *     own_holidays: Collection<string, EmployeeHoliday>,
     *     rosters: Collection<string, ShiftRoster>,
     * }  $context
     */
    public function isSandwiched(Employee $employee, CarbonInterface $date, array $context): bool
    {
        if (! ($context['holiday_sandwich_enabled'] ?? true)) {
            return false;
        }

        $day = Carbon::parse($date)->startOfDay();
        $key = $day->toDateString();

        $payableFrom = $context['payable_from'] ?? null;
        if ($payableFrom !== null && $key < $payableFrom) {
            return false;
        }

        if ($this->leaveOn($context['leaves'], $day) !== null) {
            return false;
        }

        /** @var AttendanceDay|null $selfAtt */
        $selfAtt = $context['attendance']->get($key);
        if ($selfAtt && filled($selfAtt->punch_in)) {
            return false;
        }

        /** @var Holiday|null $companyHoliday */
        $companyHoliday = $this->holidays->match($employee, $day, $context['public_holidays']->get($key));
        if ($companyHoliday && $companyHoliday->kind === 'cutoff') {
            return false;
        }

        if (! $this->isClosedHolidayOrOff($employee, $day, $context)) {
            return false;
        }

        return $this->adjacentWorkingDayIsAbsent($employee, $day, -1, $context)
            && $this->adjacentWorkingDayIsAbsent($employee, $day, 1, $context);
    }

    /**
     * Whether `$day` is a holiday or off day (company public holiday, personal holiday,
     * Sunday off, rostered off, or non-working calendar weekday).
     *
     * @param  array<string, mixed>  $context
     */
    public function isClosedHolidayOrOff(Employee $employee, CarbonInterface $date, array $context): bool
    {
        $day = Carbon::parse($date)->startOfDay();
        $key = $day->toDateString();

        /** @var Holiday|null $companyHoliday */
        $companyHoliday = $this->holidays->match($employee, $day, $context['public_holidays']->get($key));
        if ($companyHoliday && $companyHoliday->closesTheCompany() && ! $companyHoliday->isHalfDay()) {
            return true;
        }

        /** @var EmployeeHoliday|null $ownHoliday */
        $ownHoliday = $context['own_holidays']->get($key);
        if ($ownHoliday !== null) {
            return true;
        }

        /** @var ShiftRoster|null $roster */
        $roster = $context['rosters']->get($key);
        if ($roster?->is_off) {
            return true;
        }

        if ((int) $day->dayOfWeek === Carbon::SUNDAY && ! $this->hours->worksSunday($employee, $day)) {
            return true;
        }

        if (! $roster && ! $this->calendar->isWorkingDay((int) $employee->company_id, $day)) {
            return true;
        }

        return false;
    }

    /**
     * Build a standalone context for single-day / attendance-register checks (expanding ±14 days).
     *
     * @return array<string, mixed>
     */
    public function buildWindowContext(
        Employee $employee,
        CarbonInterface $center,
        bool $sandwichEnabled,
        bool $markAbsentWithoutPunch,
    ): array {
        $from = Carbon::parse($center)->startOfDay()->subDays(self::MAX_SCAN_DAYS);
        $to = Carbon::parse($center)->startOfDay()->addDays(self::MAX_SCAN_DAYS);

        $salaries = $employee->salaries()->orderByDesc('effective_from')->get();
        $joining = $employee->joining_date?->toDateString();
        $firstSalary = $salaries->last()?->effective_from?->toDateString();
        $payableFrom = ($joining && $firstSalary)
            ? min($joining, $firstSalary)
            : ($joining ?: $firstSalary);

        return [
            'holiday_sandwich_enabled' => $sandwichEnabled,
            'mark_absent_without_punch' => $markAbsentWithoutPunch,
            'eval_from' => null,
            'eval_to' => null,
            'payable_from' => $payableFrom,
            'attendance' => AttendanceDay::query()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', '>=', $from)
                ->whereDate('work_date', '<=', $to)
                ->get()
                ->keyBy(fn (AttendanceDay $d) => $d->work_date->toDateString()),
            'leaves' => LeaveRequest::query()
                ->where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->whereDate('starts_on', '<=', $to)
                ->whereDate('ends_on', '>=', $from)
                ->with('leaveType')
                ->get(),
            'public_holidays' => Holiday::query()
                ->where('company_id', $employee->company_id)
                ->whereIn('kind', ['public', 'cutoff'])
                ->whereDate('holiday_date', '>=', $from)
                ->whereDate('holiday_date', '<=', $to)
                ->get()
                ->groupBy(fn (Holiday $h) => $h->holiday_date->toDateString()),
            'own_holidays' => EmployeeHoliday::query()
                ->where('employee_id', $employee->id)
                ->whereDate('holiday_date', '>=', $from)
                ->whereDate('holiday_date', '<=', $to)
                ->get()
                ->keyBy(fn (EmployeeHoliday $h) => $h->holiday_date->toDateString()),
            'rosters' => ShiftRoster::query()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', '>=', $from)
                ->whereDate('work_date', '<=', $to)
                ->with('shift')
                ->get()
                ->keyBy(fn (ShiftRoster $r) => $r->work_date->toDateString()),
        ];
    }

    /**
     * Walk backward (`-1`) or forward (`+1`) past contiguous closed holiday/off days to find
     * the nearest working day and test if the employee had an unexcused absence on that day.
     *
     * @param  array<string, mixed>  $context
     */
    private function adjacentWorkingDayIsAbsent(Employee $employee, Carbon $origin, int $step, array $context): bool
    {
        $payableFrom = $context['payable_from'] ?? null;
        $evalFrom = $context['eval_from'] ?? null;
        $evalTo = $context['eval_to'] ?? null;
        $markAbsentWithoutPunch = (bool) ($context['mark_absent_without_punch'] ?? true);

        for ($offset = 1; $offset <= self::MAX_SCAN_DAYS; $offset++) {
            $cursor = $origin->copy()->addDays($step * $offset);
            $key = $cursor->toDateString();

            if ($payableFrom !== null && $key < $payableFrom) {
                return false;
            }

            if ($this->leaveOn($context['leaves'], $cursor) !== null) {
                return false;
            }

            /** @var AttendanceDay|null $att */
            $att = $context['attendance']->get($key);
            if ($att && filled($att->punch_in)) {
                return false;
            }

            /** @var Holiday|null $pub */
            $pub = $this->holidays->match($employee, $cursor, $context['public_holidays']->get($key));
            if ($pub && $pub->kind === 'cutoff') {
                // Cutoff holiday already counts as unpaid absence if needed, keep scanning or treat as off block boundary.
                continue;
            }

            if ($this->isClosedHolidayOrOff($employee, $cursor, $context)) {
                continue;
            }

            // Reached the nearest working day. Determine if employee is Absent here.
            if ($att !== null) {
                return $att->status === 'absent';
            }

            if ($markAbsentWithoutPunch && $evalFrom !== null && $evalTo !== null && $key >= $evalFrom && $key <= $evalTo) {
                return true;
            }

            return false;
        }

        return false;
    }

    private function leaveOn(Collection $leaves, CarbonInterface $day): ?LeaveRequest
    {
        $key = $day->toDateString();

        return $leaves->first(function (LeaveRequest $leave) use ($key): bool {
            return $leave->starts_on->toDateString() <= $key
                && $leave->ends_on->toDateString() >= $key;
        });
    }
}
