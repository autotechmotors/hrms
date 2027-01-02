<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeHoliday;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\ShiftRoster;
use App\Models\WorkCalendar;
use App\Services\Operations\HolidayResolver;
use App\Services\Operations\ShiftSchedule;
use App\Services\Operations\WorkHourResolver;
use Carbon\Carbon;

class ProfileSchedule
{
    public function __construct(
        private WorkHourResolver $hours,
        private ShiftSchedule $shifts,
        private HolidayResolver $holidays,
    ) {}

    public function month(Employee $employee, Carbon $month): array
    {
        $employee->loadMissing(['workHour', 'department.workHour']);
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $range = [$start->toDateString(), $end];
        $rosters = ShiftRoster::query()->with('shift')->where('employee_id', $employee->id)
            ->whereBetween('work_date', $range)->get()->keyBy(fn ($row) => $row->work_date->toDateString());
        $leaves = LeaveRequest::query()->where('employee_id', $employee->id)->where('status', 'approved')
            ->where('starts_on', '<=', $end)->where('ends_on', '>=', $start->toDateString())->get();

        $calendars = WorkCalendar::query()->with('days')
            ->where('company_id', $employee->company_id)->where('is_active', true)
            ->where('effective_from', '<=', $end)->orderByDesc('effective_from')->get();

        $events = [];
        foreach (Holiday::query()->where('company_id', $employee->company_id)
            ->whereBetween('holiday_date', $range)->get() as $holiday) {
            if (! $this->holidays->matchesEmployee($employee, $holiday->holiday_date, $holiday)) {
                continue;
            }
            $events[$holiday->holiday_date->toDateString()][] = [
                'name' => $holiday->name,
                'detail' => implode(' · ', array_filter([$holiday->kindLabel(), $holiday->durationLabel(), $holiday->timeWindowLabel()])),
                'off' => $holiday->closesTheCompany() && ! $holiday->isHalfDay(),
            ];
        }
        foreach (EmployeeHoliday::query()->where('employee_id', $employee->id)
            ->whereBetween('holiday_date', $range)->get() as $holiday) {
            $events[$holiday->holiday_date->toDateString()][] = [
                'name' => $holiday->name ?: __('Personal holiday'), 'detail' => __('Employee holiday'), 'off' => true,
            ];
        }
        ksort($events);

        $weekdays = $sundays = [];
        $own = $employee->workHour;
        $source = $own && ! $own->uses_department ? $own : $employee->department?->workHour;
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $key = $date->toDateString();
            $roster = $rosters->get($key);
            $night = $this->shifts->kindOn($employee, $date) === 'night';
            $window = $this->hours->windowFor($employee, $date, $roster?->shift);
            $useRoster = $roster?->shift && ! $this->shifts->spanOn($employee, $date) && ! ($night && $date->isSunday());
            if ($useRoster) {
                $window['start'] = $roster->shift->starts_at;
                $window['end'] = $roster->shift->ends_at;
                $night = $window['overnight'] = $this->hours->crossesMidnight($window['start'], $window['end']);
            }
            $prefix = ($night ? 'night_' : '').($date->isSunday() ? 'sunday' : 'weekday');
            $configured = $source?->{$prefix.'_start'} && $source?->{$prefix.'_end'};
            $label = $night ? __('Night') : __('Day');
            $time = __('Not set');
            if ($configured || $useRoster) {
                $time = Carbon::parse($window['start'])->format('g:i A').' – '.Carbon::parse($window['end'])->format('g:i A');
                if ($window['overnight']) {
                    $time .= ' (+1)';
                }
            }
            if ($roster?->is_off) {
                $time = __('Roster off');
            }
            if ($date->isSunday()) {
                $leave = $leaves->first(fn ($leave) => $date->betweenIncluded($leave->starts_on, $leave->ends_on));
                $off = collect($events[$key] ?? [])->firstWhere('off', true);
                $reason = $off['name'] ?? ($leave ? __('Approved leave') : null);
                $calendar = $calendars->first(fn ($row) => $row->effective_from->lte($date)
                    && (! $row->effective_to || $row->effective_to->gte($date)));
                $calendarOff = ! $roster && $calendar?->days->firstWhere('weekday', 0)?->is_working === false;
                if (! $reason && ($calendarOff || ! $this->hours->worksSunday($employee, $date))) {
                    $reason = __('Weekly off');
                }
                $sundays[] = ['date' => $date->format('d M'), 'time' => $reason ?: $time, 'off' => $reason || $roster?->is_off];

                continue;
            }

            $index = count($weekdays) - 1;
            if ($index >= 0 && $weekdays[$index]['time'] === $time && $weekdays[$index]['label'] === $label) {
                $weekdays[$index]['end'] = $date->format('d M');
            } else {
                $weekdays[] = ['start' => $date->format('d M'), 'end' => $date->format('d M'), 'label' => $label, 'time' => $time];
            }
        }

        return compact('month', 'weekdays', 'sundays', 'events');
    }
}
