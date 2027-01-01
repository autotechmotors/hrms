<?php

namespace App\Services\Operations;

use App\Models\Employee;
use App\Models\GatePass;
use App\Models\Holiday;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Resolves company/scoped holidays (by department, role, individual employee, shift kind)
 * and computes consistent Half-Day Holiday working vs paid-holiday intervals & Overtime slices.
 */
class HolidayResolver
{
    public const ZONE = 'Asia/Kolkata';

    public function __construct(
        private readonly ShiftSchedule $shifts,
        private readonly WorkHourResolver $hours,
    ) {}

    /**
     * Midpoint `H:i` between two `HH:MM` clocks (handles overnight spans such as 20:00 -> 07:00).
     */
    public static function halfEnd(string $start, string $end): string
    {
        $toMin = static function (string $clock): int {
            $parts = explode(':', $clock);

            return ((int) ($parts[0] ?? 0) * 60) + (int) ($parts[1] ?? 0);
        };
        $sMin = $toMin($start);
        $eMin = $toMin($end);
        if ($eMin <= $sMin) {
            $eMin += 1440;
        }
        $mid = ($sMin + intdiv($eMin - $sMin, 2)) % 1440;

        return sprintf('%02d:%02d', intdiv($mid, 60), $mid % 60);
    }

    /**
     * Determine which holiday on `$date` applies to `$employee` (if any).
     * More specific targets (individual employee -> role -> department -> shift) win ties cleanly.
     *
     * @param  Collection<int, Holiday>|Holiday|null  $candidates
     */
    public function match(Employee $employee, CarbonInterface $date, Collection|Holiday|null $candidates): ?Holiday
    {
        if ($candidates === null) {
            return null;
        }
        if ($candidates instanceof Holiday) {
            return $this->matchesEmployee($employee, $date, $candidates) ? $candidates : null;
        }
        if ($candidates->isEmpty()) {
            return null;
        }

        $matched = [];
        foreach ($candidates as $holiday) {
            if ($this->matchesEmployee($employee, $date, $holiday)) {
                $matched[] = [$this->specificityScore($holiday), (int) $holiday->id, $holiday];
            }
        }
        if ($matched === []) {
            return null;
        }

        usort($matched, static function (array $a, array $b): int {
            if ($a[0] !== $b[0]) {
                return $b[0] <=> $a[0];
            }

            return $b[1] <=> $a[1];
        });

        return $matched[0][2];
    }

    public function matchesEmployee(Employee $employee, CarbonInterface $date, Holiday $holiday): bool
    {
        if ((int) $holiday->company_id !== (int) $employee->company_id) {
            return false;
        }

        $empIds = $this->intList($holiday->employee_ids);
        if ($empIds !== [] && ! in_array((int) $employee->id, $empIds, true)) {
            return false;
        }

        $deptIds = $this->intList($holiday->department_ids);
        if ($deptIds !== [] && ! in_array((int) $employee->department_id, $deptIds, true)) {
            return false;
        }

        $roleIds = $this->intList($holiday->role_ids);
        if ($roleIds !== []) {
            $employee->loadMissing('user.roles');
            $empRoles = [];
            if ($employee->role_id) {
                $empRoles[] = (int) $employee->role_id;
            }
            foreach ($employee->user?->roles ?? [] as $role) {
                $empRoles[] = (int) $role->id;
            }
            if ($empRoles === [] || array_intersect($empRoles, $roleIds) === []) {
                return false;
            }
        }

        $shiftKind = (string) ($holiday->shift_kind ?: 'all');
        if ($shiftKind === 'day' && $this->shifts->kindOn($employee, $date) !== 'day') {
            return false;
        }
        if ($shiftKind === 'night' && $this->shifts->kindOn($employee, $date) !== 'night') {
            return false;
        }

        return true;
    }

    /**
     * Build Carbon [start, end] window for `$holiday` anchored to `$date` (supporting overnight Night windows).
     *
     * @return array{start: Carbon, end: Carbon}|null
     */
    public function holidayWindow(Holiday $holiday, CarbonInterface $date, ?Carbon $shiftStart = null): ?array
    {
        if (! $holiday->start_time || ! $holiday->end_time) {
            return null;
        }

        $day = Carbon::parse($date, self::ZONE)->startOfDay();
        $startClock = $this->clock($holiday->start_time);
        $endClock = $this->clock($holiday->end_time);

        $hStart = Carbon::parse($day->toDateString().' '.$startClock.':00', self::ZONE);
        $hEnd = Carbon::parse($day->toDateString().' '.$endClock.':00', self::ZONE);

        $isNightScope = ($holiday->shift_kind ?: 'all') === 'night'
            || ($shiftStart !== null && (int) $shiftStart->hour >= 14);
        if ($isNightScope && (int) $hStart->hour < 12) {
            $hStart->addDay();
            $hEnd->addDay();
        }
        if ($hEnd->lessThanOrEqualTo($hStart)) {
            $hEnd->addDay();
        }

        return ['start' => $hStart, 'end' => $hEnd];
    }

    /**
     * Split a regular shift window `[shiftStart, shiftEnd]` against `[holidayStart, holidayEnd]`, returning
     * remaining non-holiday work segment(s), expected work minutes, and paid holiday overlap minutes.
     *
     * @return array{
     *     work_segments: list<array{start: Carbon, end: Carbon}>,
     *     work_minutes: int,
     *     holiday_minutes: int
     * }
     */
    public function halfDaySplit(Carbon $shiftStart, Carbon $shiftEnd, Carbon $holidayStart, Carbon $holidayEnd): array
    {
        $segments = [];
        $shiftTotal = max(1, (int) round($shiftStart->diffInMinutes($shiftEnd, true)));

        if ($holidayEnd->lessThanOrEqualTo($shiftStart) || $holidayStart->greaterThanOrEqualTo($shiftEnd)) {
            $segments[] = ['start' => $shiftStart->copy(), 'end' => $shiftEnd->copy()];
        } else {
            if ($holidayStart->greaterThan($shiftStart)) {
                $segments[] = [
                    'start' => $shiftStart->copy(),
                    'end' => ($holidayStart->lessThan($shiftEnd) ? $holidayStart : $shiftEnd)->copy(),
                ];
            }
            if ($holidayEnd->lessThan($shiftEnd)) {
                $segments[] = [
                    'start' => ($holidayEnd->greaterThan($shiftStart) ? $holidayEnd : $shiftStart)->copy(),
                    'end' => $shiftEnd->copy(),
                ];
            }
        }

        $workMinutes = 0;
        foreach ($segments as $seg) {
            if ($seg['end']->greaterThan($seg['start'])) {
                $workMinutes += (int) round($seg['start']->diffInMinutes($seg['end'], true));
            }
        }
        $workMinutes = min($shiftTotal, max(0, $workMinutes));

        return [
            'work_segments' => $segments,
            'work_minutes' => $workMinutes,
            'holiday_minutes' => max(0, $shiftTotal - $workMinutes),
        ];
    }

    /**
     * Compute missed (late + early + gap) minutes strictly within the non-holiday working segments
     * `[shiftStart, shiftEnd] \ [holidayStart, holidayEnd]`, honoring break exemption and grace cleanly.
     *
     * @param  list<array{start: Carbon, end: Carbon}>  $workSegments
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     */
    public function missedWorkMinutes(
        Employee $employee,
        CarbonInterface $date,
        array $workSegments,
        Collection $sessions,
        int $grace,
    ): int {
        if ($workSegments === []) {
            return 0;
        }

        $day = Carbon::parse($date, self::ZONE)->startOfDay();
        $clocks = $this->hours->breakClocks($employee, $day);
        $closed = $sessions
            ->filter(fn (array $s) => $s['out'] !== null && $s['out']->greaterThan($s['in']))
            ->sortBy(fn (array $s) => $s['in']->getTimestamp())
            ->values();

        if ($closed->isEmpty()) {
            $missed = 0;
            foreach ($workSegments as $seg) {
                $missed += $this->hours->minutesOutsideBreak($seg['start'], $seg['end'], $clocks['start'], $clocks['end']);
            }

            return $missed;
        }

        $missed = 0;
        foreach ($workSegments as $idx => $seg) {
            $segStart = $seg['start'];
            $segEnd = $seg['end'];
            $cursor = $segStart->copy();

            foreach ($closed as $s) {
                if ($s['out']->lessThanOrEqualTo($segStart) || $s['in']->greaterThanOrEqualTo($segEnd)) {
                    continue;
                }
                $in = $s['in']->greaterThan($segStart) ? $s['in'] : $segStart;
                $out = $s['out']->lessThan($segEnd) ? $s['out'] : $segEnd;

                if ($in->greaterThan($cursor)) {
                    $gap = $this->hours->minutesOutsideBreak($cursor, $in, $clocks['start'], $clocks['end']);
                    if ($idx === 0 && $cursor->equalTo($segStart) && $gap > 0) {
                        $gap = max(0, $gap - max(0, $grace));
                    }
                    $missed += $gap;
                }
                if ($out->greaterThan($cursor)) {
                    $cursor = $out->copy();
                }
            }

            if ($cursor->lessThan($segEnd)) {
                $missed += $this->hours->minutesOutsideBreak($cursor, $segEnd, $clocks['start'], $clocks['end']);
            }
        }

        return max(0, $missed);
    }

    /**
     * Compute overtime slices per session for a Half-Day Public Holiday:
     * counts worked time inside the Paid Holiday window `[holidayStart, holidayEnd]` PLUS
     * early/late outside the full regular shift, merged cleanly without double-counting any overlap.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     * @param  Collection<int, GatePass>  $passes
     * @return list<array{index: int, minutes: int}>
     */
    public function halfDayOvertimeBySession(
        Employee $employee,
        CarbonInterface $date,
        Holiday $holiday,
        Carbon $shiftStart,
        Carbon $fullShiftEnd,
        Collection $sessions,
        Collection $passes,
    ): array {
        $win = $this->holidayWindow($holiday, $date, $shiftStart);
        $day = Carbon::parse($date, self::ZONE)->startOfDay();
        $clocks = $this->hours->breakClocks($employee, $day);

        // Build non-overlapping OT intervals: early (< shiftStart), paid holiday [hStart, hEnd], late (> fullShiftEnd).
        $rawIntervals = [
            [$day->copy()->subDays(1), $shiftStart->copy()],
            [$fullShiftEnd->copy(), $day->copy()->addDays(2)],
        ];
        if ($win !== null && $holiday->kind !== 'cutoff') {
            $rawIntervals[] = [$win['start']->copy(), $win['end']->copy()];
        }
        $merged = $this->mergeIntervals($rawIntervals);

        $rows = [];
        foreach ($sessions->values() as $index => $session) {
            if ($session['out'] === null || ! $session['out']->greaterThan($session['in'])) {
                continue;
            }
            $in = $session['in'];
            $out = $session['out'];
            $otMinutes = 0;

            foreach ($merged as [$ivStart, $ivEnd]) {
                $from = $in->greaterThan($ivStart) ? $in : $ivStart;
                $to = $out->lessThan($ivEnd) ? $out : $ivEnd;
                if (! $to->greaterThan($from)) {
                    continue;
                }
                $slice = (int) round($from->diffInMinutes($to, true));
                foreach ($passes as $pass) {
                    if ($pass->isOfficeWork() || $pass->no_cutoff || ! $pass->out_at || ! $pass->in_at) {
                        continue;
                    }
                    $pLeft = $pass->out_at->copy()->timezone(self::ZONE);
                    $pBack = $pass->in_at->copy()->timezone(self::ZONE);
                    if (! $pBack->greaterThan($pLeft)) {
                        continue;
                    }
                    $oFrom = $pLeft->greaterThan($from) ? $pLeft : $from;
                    $oTo = $pBack->lessThan($to) ? $pBack : $to;
                    if ($oTo->greaterThan($oFrom)) {
                        $slice -= $this->hours->minutesOutsideBreak($oFrom, $oTo, $clocks['start'], $clocks['end']);
                    }
                }
                $otMinutes += max(0, $slice);
            }

            if ($otMinutes > 0) {
                $rows[] = ['index' => $index, 'minutes' => $otMinutes];
            }
        }

        return $rows;
    }

    /**
     * Format clean human-readable scope summary for a Holiday (e.g. "All Departments · Worker · Day Shift").
     *
     * @param  array<int, string>  $deptMap
     * @param  array<int, string>  $roleMap
     * @param  array<int, string>  $empMap
     */
    public function scopeSummary(Holiday $holiday, array $deptMap = [], array $roleMap = [], array $empMap = []): string
    {
        $parts = [];
        $empIds = $this->intList($holiday->employee_ids);
        $deptIds = $this->intList($holiday->department_ids);
        $roleIds = $this->intList($holiday->role_ids);

        if ($empIds !== []) {
            $names = array_values(array_filter(array_map(fn ($id) => $empMap[$id] ?? ('Emp #'.$id), array_slice($empIds, 0, 2))));
            $extra = count($empIds) > 2 ? ' +'.(count($empIds) - 2) : '';
            $parts[] = implode(', ', $names).$extra;
        }
        if ($deptIds !== []) {
            $names = array_values(array_filter(array_map(fn ($id) => $deptMap[$id] ?? ('Dept #'.$id), array_slice($deptIds, 0, 2))));
            $extra = count($deptIds) > 2 ? ' +'.(count($deptIds) - 2) : '';
            $parts[] = implode(', ', $names).$extra;
        } elseif ($empIds === []) {
            $parts[] = 'All Depts';
        }
        if ($roleIds !== []) {
            $names = array_values(array_filter(array_map(fn ($id) => $roleMap[$id] ?? ('Role #'.$id), array_slice($roleIds, 0, 2))));
            $extra = count($roleIds) > 2 ? ' +'.(count($roleIds) - 2) : '';
            $parts[] = implode(', ', $names).$extra;
        }

        $parts[] = $holiday->shiftLabel();
        if ($holiday->isHalfDay()) {
            $win = $holiday->timeWindowLabel();
            $parts[] = $win !== '' ? 'Half Day ('.$win.')' : 'Half Day';
        }

        return implode(' · ', $parts);
    }

    /**
     * @param  mixed  $raw
     * @return list<int>
     */
    private function intList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $raw), fn (int $v) => $v > 0)));
    }

    private function specificityScore(Holiday $holiday): int
    {
        $score = 0;
        if ($this->intList($holiday->employee_ids) !== []) {
            $score += 8;
        }
        if ($this->intList($holiday->role_ids) !== []) {
            $score += 4;
        }
        if ($this->intList($holiday->department_ids) !== []) {
            $score += 2;
        }
        if (($holiday->shift_kind ?: 'all') !== 'all') {
            $score += 1;
        }

        return $score;
    }

    private function clock(mixed $raw): string
    {
        $str = trim((string) $raw);
        if (preg_match('/^(\d{2}:\d{2})/', $str, $m)) {
            return $m[1];
        }

        return '00:00';
    }

    /**
     * @param  list<array{0: Carbon, 1: Carbon}>  $intervals
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    private function mergeIntervals(array $intervals): array
    {
        $valid = array_values(array_filter($intervals, fn (array $iv) => $iv[1]->greaterThan($iv[0])));
        if ($valid === []) {
            return [];
        }

        usort($valid, fn (array $a, array $b) => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());
        $out = [$valid[0]];
        for ($i = 1, $n = count($valid); $i < $n; $i++) {
            $lastIdx = count($out) - 1;
            if (! $valid[$i][0]->greaterThan($out[$lastIdx][1])) {
                if ($valid[$i][1]->greaterThan($out[$lastIdx][1])) {
                    $out[$lastIdx][1] = $valid[$i][1];
                }
            } else {
                $out[] = $valid[$i];
            }
        }

        return $out;
    }
}
