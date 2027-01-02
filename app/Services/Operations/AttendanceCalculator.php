<?php

namespace App\Services\Operations;

use App\Models\AttendanceDay;
use App\Models\AttendanceRule;
use App\Models\Employee;
use App\Models\EmployeeHoliday;
use App\Models\GatePass;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\ShiftRoster;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AttendanceCalculator
{
    public function __construct(
        private readonly WorkCalendarResolver $calendar,
        private readonly WorkHourResolver $hours,
        private readonly AttendanceSessions $sessions,
        private readonly HolidaySandwichEvaluator $sandwich,
        private readonly HolidayResolver $holidays,
    ) {}

    public function recalculate(Employee $employee, Carbon $date, bool $propagateSandwich = true): AttendanceDay
    {
        $rule = AttendanceRule::forCompany((int) $employee->company_id);
        $day = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $date->toDateString())
            ->first() ?? new AttendanceDay([
                'employee_id' => $employee->id,
                'work_date' => $date->toDateString(),
            ]);
        $wasExisting = $day->exists;
        $previousStatus = $day->status;
        $previousHasIn = filled($day->punch_in);
        $roster = ShiftRoster::query()->where('employee_id', $employee->id)->whereDate('work_date', $date)->first();
        $holidayCandidates = Holiday::query()
            ->where('company_id', $employee->company_id)
            ->whereDate('holiday_date', $date)
            ->get();
        $holiday = $this->holidays->match($employee, $date, $holidayCandidates);
        $employeeHoliday = EmployeeHoliday::query()->where('employee_id', $employee->id)->whereDate('holiday_date', $date)->exists();
        $leave = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->first();

        $passes = GatePass::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $date->toDateString())
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->get();

        $in = $day->punch_in ? Carbon::parse($date->toDateString().' '.$day->punch_in) : null;
        $out = $day->punch_out ? Carbon::parse($date->toDateString().' '.$day->punch_out) : null;
        $open = $passes->first(fn (GatePass $pass) => $pass->isOpenOuting());
        $officeStillOut = (bool) ($open && ! $open->isEarlyLeave() && $open->isOfficeWork() && $open->out_at);
        $passStillOpen = $open
            && ! $open->isEarlyLeave()
            && $open->isApproved()
            && $open->expires_at
            && $open->expires_at->greaterThan(now());
        if ($in && ! $out && $open?->out_at && ! $officeStillOut && ! $passStillOpen) {
            $out = $open->out_at->copy()->timezone('Asia/Kolkata');
        }
        if ($in && $out && ($out->lessThan($in) || ($day->source === 'manual' && $out->equalTo($in)))) {
            $out = $out->copy()->addDay();
        }
        $leftAt = ($officeStillOut && $open?->out_at)
            ? $open->out_at->copy()->timezone('Asia/Kolkata')
            : null;
        $backAfterOffice = $leftAt && $out && $out->greaterThan($leftAt);
        $coverOpenOffice = $officeStillOut && $in && ! $backAfterOffice;
        $measureOut = $coverOpenOffice ? $this->shiftEnd($employee, $date) : $out;
        $gross = ($in && $measureOut && $measureOut->greaterThan($in)) ? (int) round($in->diffInMinutes($measureOut, true)) : 0;

        $clocks = $this->hours->breakClocks($employee, $date);
        $away = 0;
        $office = 0;
        $personal = 0;
        foreach ($passes as $pass) {
            if (! $pass->out_at || ! $pass->in_at) {
                continue;
            }
            $left = $pass->out_at->copy()->timezone('Asia/Kolkata');
            $back = $pass->in_at->copy()->timezone('Asia/Kolkata');
            if ($back->lessThanOrEqualTo($left)) {
                continue;
            }
            $span = (int) round($left->diffInMinutes($back, true));
            $away += $span;
            if ($pass->isOfficeWork()) {
                $office += $span;

                continue;
            }
            if ($pass->no_cutoff) {
                continue; // Parent chose "No cutoff": these minutes stay working time.
            }
            $personal += $this->hours->minutesOutsideBreak($left, $back, $clocks['start'], $clocks['end']);
        }
        if ($coverOpenOffice && $open?->out_at && $measureOut && $measureOut->greaterThan($open->out_at)) {
            $left = $open->out_at->copy()->timezone('Asia/Kolkata');
            $span = (int) round($left->diffInMinutes($measureOut, true));
            $away += $span;
            $office += $this->hours->minutesOutsideBreak($left, $measureOut, $clocks['start'], $clocks['end']);
        }
        // Several sessions on one date: add the closed sessions. Each belongs to the date of its IN.
        $sessions = $this->sessions->forDay($employee, $date, $day->exists ? $day : null);
        $hasMultiClosed = $sessions->count() >= 2 && $sessions->contains(fn (array $session) => $session['out'] !== null);
        if ($hasMultiClosed) {
            $gross = $this->sessions->grossMinutes($sessions);
            // Gaps between separate closed sessions already exclude away time; do not subtract $personal twice.
            $minutes = max(0, $gross);
        } else {
            $closedTotal = $this->sessions->grossMinutes($sessions);
            if (! $coverOpenOffice && $closedTotal > 0 && $sessions->count() === 1) {
                $gross = max($gross, $closedTotal);
            }
            // Break stays working time (09:00–18:00 with a 13:00–14:00 break = 9h attended).
            // Break only frees a personal gate pass that sits inside it; it never comes off the count.
            $minutes = max(0, $gross - $personal);
        }

        $status = 'absent';
        $remarks = $day->remarks === HolidaySandwichEvaluator::REMARK ? null : $day->remarks;

        if ($holiday && $holiday->closesTheCompany() && $holiday->isHalfDay()) {
            $status = $in ? 'present' : 'half_day';
        } elseif (($holiday && $holiday->closesTheCompany()) || $employeeHoliday) {
            $status = 'holiday';
        } elseif ($leave) {
            $status = 'on_leave';
        } elseif ($this->sundayOff($employee, $date)) {
            $status = $in ? 'present' : 'weekly_off';
        } elseif ($roster?->is_off || (! $roster && ! $this->calendar->isWorkingDay((int) $employee->company_id, $date))) {
            $status = $in ? 'present' : 'weekly_off';
        } elseif ($this->isHalfDayEarlyLeave($passes, $date, $in)) {
            $status = 'half_day';
        } elseif ($in) {
            $status = 'present';
        } elseif (! $rule->mark_absent_without_punch && ! $in) {
            $status = 'unmarked';
        }

        if (in_array($status, ['holiday', 'weekly_off'], true) && (bool) ($rule->holiday_sandwich_enabled ?? true)) {
            $context = $this->sandwich->buildWindowContext(
                $employee,
                $date,
                true,
                (bool) $rule->mark_absent_without_punch,
            );
            if ($this->sandwich->isSandwiched($employee, $date, $context)) {
                $status = 'absent';
                $remarks = HolidaySandwichEvaluator::REMARK;
            }
        }

        $storedOut = $day->punch_out;
        $day->fill([
            'shift_id' => $roster?->shift_id,
            'status' => $status,
            'minutes_worked' => $minutes,
            'minutes_away' => $away,
            'minutes_personal' => $personal,
            'minutes_office' => $office,
            // Calculate / sync must not invent "manual". Only HR edit paths set manual.
            // An empty Calculate row used to become manual and then block later device punches.
            'source' => $day->source ?: 'device',
            'punch_out' => $coverOpenOffice ? null : ($storedOut ?: $out?->format('H:i:s')),
            'remarks' => $remarks,
        ])->save();

        $sandwichImpacted = ! $wasExisting
            || $previousStatus !== $status
            || $previousHasIn !== filled($day->punch_in);

        if ($propagateSandwich && $sandwichImpacted) {
            $this->propagateAdjacentHolidays($employee, $date);
        }

        return $day;
    }

    private function propagateAdjacentHolidays(Employee $employee, Carbon $date): void
    {
        $from = $date->copy()->subDays(HolidaySandwichEvaluator::MAX_SCAN_DAYS)->startOfDay();
        $to = $date->copy()->addDays(HolidaySandwichEvaluator::MAX_SCAN_DAYS)->startOfDay();
        $existing = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $from)
            ->whereDate('work_date', '<=', $to)
            ->where('work_date', '!=', $date->toDateString())
            ->where(function ($query): void {
                $query->whereIn('status', ['holiday', 'weekly_off'])
                    ->orWhere('remarks', HolidaySandwichEvaluator::REMARK);
            })
            ->orderBy('work_date')
            ->get();

        foreach ($existing as $neighbor) {
            $neighborDate = $neighbor->work_date->copy();
            $this->recalculate($employee, $neighborDate, false);
        }
    }

    private function shiftEnd(Employee $employee, Carbon $date): Carbon
    {
        $window = $this->hours->windowFor($employee, $date);
        $start = Carbon::parse($date->toDateString().' '.$window['start'], 'Asia/Kolkata');
        $end = Carbon::parse($date->toDateString().' '.$window['end'], 'Asia/Kolkata');
        if (($window['overnight'] ?? false) && $end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return $end;
    }

    private function sundayOff(Employee $employee, Carbon $date): bool
    {
        if ((int) $date->dayOfWeek !== Carbon::SUNDAY) {
            return false;
        }

        return ! $this->hours->worksSunday($employee, $date);
    }

    /**
     * @param  Collection<int, GatePass>  $passes
     */
    private function isHalfDayEarlyLeave($passes, Carbon $date, ?Carbon $in): bool
    {
        if (! $in) {
            return false;
        }

        return $passes->contains(function (GatePass $pass) {
            if (! $pass->isOpenOuting() || $pass->isOfficeWork() || $pass->no_cutoff) {
                return false;
            }

            return $pass->isEarlyLeave()
                || $pass->status === GatePass::STATUS_EXPIRED
                || ($pass->expires_at !== null && $pass->expires_at->lte(now()));
        });
    }
}
