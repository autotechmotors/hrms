<?php

namespace App\Services\Operations;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendanceSession;
use App\Models\Device;
use App\Models\Employee;
use App\Models\GatePass;
use App\Services\Devices\DeviceSync;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place that turns punches into IN to OUT sessions.
 *
 * Rules:
 * - Every IN starts a session. The whole session counts on the calendar date of that IN.
 * - The OUT date never decides the attendance date. Nothing is split at midnight.
 * - While a session is active, another IN is a duplicate and is ignored.
 * - A missing OUT stays open (pending). An OUT is never invented.
 * - Several sessions on one date are added together.
 *
 * A session is an array: in (Carbon), out (?Carbon), minutes (int), source (string).
 */
class AttendanceSessions
{
    /** A session longer than this cannot be one visit. The next IN then starts a new session. */
    public const MAX_SESSION_HOURS = 24;

    /** IN/both face within this many seconds after OUT is a door bounce, not a new visit. */
    public const BOUNCE_AFTER_OUT_SECONDS = 300;

    private const ZONE = 'Asia/Kolkata';

    public function __construct(private readonly WorkHourResolver $hours) {}

    /**
     * Punches of one visit (taps within SAME_VISIT_SECONDS) become one cluster.
     * A visit stays on one device. An IN door and an OUT door a few seconds apart are two visits.
     *
     * @param  Collection<int, AttendancePunch>  $punches
     * @return Collection<int, array{start: Carbon, end: Carbon, punches: list<AttendancePunch>}>
     */
    public static function clusters(Collection $punches): Collection
    {
        $clusters = [];
        foreach ($punches as $punch) {
            $at = $punch->punched_at->copy()->timezone(self::ZONE);
            $last = count($clusters) - 1;
            $previous = $last >= 0 ? $clusters[$last]['punches'][0] : null;
            $sameVisit = $previous instanceof AttendancePunch
                && ($at->getTimestamp() - $clusters[$last]['end']->getTimestamp()) < DeviceSync::SAME_VISIT_SECONDS
                && (int) ($previous->gate_pass_id ?? 0) === (int) ($punch->gate_pass_id ?? 0)
                && (int) ($previous->device_id ?? 0) === (int) ($punch->device_id ?? 0)
                && $previous->direction === $punch->direction;
            if ($sameVisit) {
                $clusters[$last]['punches'][] = $punch;
                $clusters[$last]['end'] = $at;

                continue;
            }
            $clusters[] = ['start' => $at->copy(), 'end' => $at->copy(), 'punches' => [$punch]];
        }

        return collect($clusters);
    }

    /**
     * Pair the punches around one IN date and store the sessions that start on that date.
     * Safe to run again: it replaces the device sessions of that date and nothing else.
     *
     * @return Collection<int, array{in: Carbon, out: ?Carbon, minutes: int, source: string}>
     */
    public function rebuild(Employee $employee, CarbonInterface $date): Collection
    {
        $day = Carbon::parse($date)->timezone(self::ZONE)->startOfDay();
        $found = $this->pair($employee, $day);
        $found['sessions'] = $this->closeEarlyLeaveOuting($employee, $day, $found['sessions']);

        DB::transaction(function () use ($employee, $day, $found): void {
            AttendanceSession::query()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', $day->toDateString())
                ->where('source', 'device')
                ->delete();
            foreach ($found['sessions'] as $session) {
                AttendanceSession::query()->updateOrCreate(
                    ['employee_id' => $employee->id, 'in_at' => $session['in']],
                    [
                        'work_date' => $day->toDateString(),
                        'out_at' => $session['out'],
                        'minutes' => $session['minutes'],
                        'source' => 'device',
                        'in_punch_id' => $session['in_punch_id'],
                        'out_punch_id' => $session['out_punch_id'],
                    ],
                );
            }
            foreach ($found['directions'] as $id => $direction) {
                AttendancePunch::query()->whereKey($id)->where('direction', '!=', $direction)->update(['direction' => $direction]);
            }
        });

        return collect($found['sessions'])->map(fn (array $session) => [
            'in' => $session['in'],
            'out' => $session['out'],
            'minutes' => $session['minutes'],
            'source' => 'device',
        ])->sortBy(fn (array $session) => $session['in']->getTimestamp())->values();
    }

    /**
     * @return array{sessions: list<array<string, mixed>>, directions: array<int, string>}
     */
    protected function pair(Employee $employee, Carbon $day): array
    {
        $punches = AttendancePunch::query()
            ->with('device:id,punch_role')
            ->select(['id', 'employee_id', 'device_id', 'punched_at', 'direction', 'gate_pass_id'])
            ->where('employee_id', $employee->id)
            ->whereNull('gate_pass_id')
            ->where('punched_at', '>=', $day->copy()->subDays(2))
            ->where('punched_at', '<', $day->copy()->addDays(2))
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get();

        // The door decides the side. A later pairing must not turn an OUT scan into an IN.
        foreach ($punches as $punch) {
            $door = match ($punch->device?->punch_role) {
                Device::ROLE_IN => 'in',
                Device::ROLE_OUT => 'out',
                default => null,
            };
            if ($door !== null) {
                $punch->direction = $door;
            }
        }

        $access = app(GatePassAccess::class);
        $date = $day->toDateString();
        $sessions = [];
        $directions = [];
        $active = null;

        // A punch only changes direction when it sits on this date or belongs to a session of this date.
        $note = function (array $punches, string $direction, bool $relevant) use (&$directions): void {
            if (! $relevant) {
                return;
            }
            foreach ($punches as $punch) {
                $directions[$punch->id] = $direction;
            }
        };

        $lastClosedIndex = null;
        $lastClosedOut = null;
        $lastClosedInDate = null;

        foreach (self::clusters($punches) as $cluster) {
            $at = $cluster['start'];
            $group = collect($cluster['punches']);
            $roles = $group->map(fn (AttendancePunch $punch) => $punch->device?->punch_role);
            $onlyIn = $roles->isNotEmpty() && $roles->every(fn ($role) => $role === Device::ROLE_IN);
            $onlyOut = $roles->isNotEmpty() && $roles->every(fn ($role) => $role === Device::ROLE_OUT);
            // Plant IN doors are often role "both". Same stale edge as IN so a next-day entry is not swallowed.
            $onlyBoth = $roles->isNotEmpty() && $roles->every(fn ($role) => $role === Device::ROLE_BOTH);
            $entryDoor = $onlyIn || $onlyBoth;
            $isExplicitOut = $onlyOut || ($roles->every(fn ($role) => $role === null) && $group->every(fn (AttendancePunch $punch) => $punch->direction === 'out'));
            $onDate = $at->toDateString() === $date;

            $stale = false;
            if ($active !== null) {
                $stale = $at->greaterThanOrEqualTo($this->staleAt($employee, $active['in'], $entryDoor, $onlyOut));
            }

            if ($entryDoor) {
                $isOut = false;
            } elseif ($onlyOut) {
                $isOut = $active !== null && ! $stale;
            } else {
                $isOut = $active !== null && ! $stale
                    && $access->inShiftOutWindow($employee, $at, $active['in']->copy()->startOfDay());
            }

            if ($isOut) {
                $session = $this->close($active, $at, $cluster['punches']);
                $sessions[] = $session;
                $lastClosedIndex = count($sessions) - 1;
                $note($active['punches'], 'in', $active['in']->toDateString() === $date);
                $note($cluster['punches'], 'out', $at->toDateString() === $date || $session['date'] === $date);
                $lastClosedInDate = $session['date'];
                $active = null;
                $lastClosedOut = $at->copy();

                continue;
            }

            if ($onlyOut || ($active === null && $isExplicitOut)) {
                if ($active === null && $lastClosedIndex !== null && $this->shouldExtendClosedSession($employee, $sessions[$lastClosedIndex], $at)) {
                    $sessions[$lastClosedIndex] = $this->extendClosed($sessions[$lastClosedIndex], $at, $cluster['punches']);
                    $note($cluster['punches'], 'out', $at->toDateString() === $date || $sessions[$lastClosedIndex]['date'] === $date);
                    $lastClosedOut = $at->copy();
                    $lastClosedInDate = $sessions[$lastClosedIndex]['date'];

                    continue;
                }

                // An OUT with no active or extendable session is an orphan. It starts nothing.
                $note($cluster['punches'], 'out', $onDate);

                continue;
            }

            if ($active !== null && ! $stale) {
                // Already inside: a second IN is a duplicate and never opens a new session.
                $note($cluster['punches'], 'in', $onDate);

                continue;
            }

            // Bounce shortly after OUT must not open a ghost visit:
            // - on the same IN date for any door, OR
            // - on a "both" terminal within 5 minutes of an overnight morning OUT.
            if ($lastClosedOut !== null
                && ($lastClosedInDate === $at->toDateString() || ($onlyBoth && $lastClosedOut->toDateString() === $at->toDateString()))
                && ($at->getTimestamp() - $lastClosedOut->getTimestamp()) < self::BOUNCE_AFTER_OUT_SECONDS) {
                continue;
            }

            if ($active !== null) {
                $this->emitOpenOrDropGhost(
                    $sessions,
                    $note,
                    $employee,
                    $active,
                    $lastClosedOut,
                    $lastClosedInDate,
                    $punches,
                    $date,
                );
            }
            $active = ['in' => $at->copy(), 'punches' => $cluster['punches'], 'in_punch_id' => $cluster['punches'][0]->id];
            $lastClosedIndex = null;
            $lastClosedOut = null;
            $lastClosedInDate = null;
        }

        if ($active !== null) {
            $this->emitOpenOrDropGhost(
                $sessions,
                $note,
                $employee,
                $active,
                $lastClosedOut,
                $lastClosedInDate,
                $punches,
                $date,
            );
        }

        $mine = array_values(array_filter($sessions, fn (array $session) => $session['date'] === $date));

        foreach ($punches as $punch) {
            $door = match ($punch->device?->punch_role) {
                Device::ROLE_IN => 'in',
                Device::ROLE_OUT => 'out',
                default => null,
            };
            if ($door !== null) {
                $directions[$punch->id] = $door;
            }
        }

        return ['sessions' => $mine, 'directions' => $directions];
    }

    /**
     * An approved early-leave let-out (or expired personal outing) with no return is that date's Out.
     * Return-pass punches stay inside the session while still active and do not close it.
     *
     * @param  list<array<string, mixed>>  $sessions
     * @return list<array<string, mixed>>
     */
    protected function closeEarlyLeaveOuting(Employee $employee, Carbon $day, array $sessions): array
    {
        if ($sessions === []) {
            return $sessions;
        }

        $lastIndex = array_key_last($sessions);
        $last = $sessions[$lastIndex];

        $pass = GatePass::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $day->toDateString())
            ->where(function ($query): void {
                $query->where(function ($early): void {
                    $early->where('is_early_leave', true)
                        ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED]);
                })->orWhere(function ($expired): void {
                    $expired->where('work_type', '!=', GatePass::WORK_OFFICE)
                        ->where('status', GatePass::STATUS_EXPIRED);
                });
            })
            ->whereNotNull('out_at')
            ->whereNull('in_at')
            ->orderByDesc('out_at')
            ->first();
        if (! $pass?->out_at) {
            return $sessions;
        }

        $out = $pass->out_at->copy()->timezone(self::ZONE);
        if ($out->lessThanOrEqualTo($last['in'])) {
            return $sessions;
        }

        if (($last['out'] ?? null) !== null && $out->lessThanOrEqualTo($last['out'])) {
            return $sessions;
        }

        if ($this->returnedAfter($employee, $out, $day)) {
            return $sessions;
        }

        $outPunch = AttendancePunch::query()
            ->where('employee_id', $employee->id)
            ->where('gate_pass_id', $pass->id)
            ->where('direction', 'out')
            ->orderBy('punched_at')
            ->orderBy('id')
            ->first();

        $last['out'] = $out;
        $last['minutes'] = max(0, (int) round($last['in']->diffInMinutes($out, true)));
        $last['out_punch_id'] = $outPunch?->id;
        $sessions[$lastIndex] = $last;

        return $sessions;
    }

    /** A later ordinary entry on this date means they came back, so the day stays open. */
    protected function returnedAfter(Employee $employee, Carbon $out, Carbon $day): bool
    {
        $later = AttendancePunch::query()
            ->with('device:id,punch_role')
            ->where('employee_id', $employee->id)
            ->whereNull('gate_pass_id')
            ->where('punched_at', '>', $out)
            ->where('punched_at', '<', $day->copy()->addDay())
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get();

        foreach ($later as $punch) {
            $role = $punch->device?->punch_role;
            if ($role === Device::ROLE_OUT) {
                continue;
            }
            if ($role === Device::ROLE_IN || $role === Device::ROLE_BOTH || $punch->direction === 'in') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $sessions
     * @param  callable(array, string, bool): void  $note
     * @param  array{in: Carbon, punches: list<AttendancePunch>, in_punch_id: int}  $active
     * @param  Collection<int, AttendancePunch>  $punches
     */
    protected function emitOpenOrDropGhost(
        array &$sessions,
        callable $note,
        Employee $employee,
        array $active,
        ?Carbon $lastClosedOut,
        ?string $lastClosedInDate,
        Collection $punches,
        string $date,
    ): void {
        $closedOut = $lastClosedOut;
        $closedInDate = $lastClosedInDate;
        if ($closedOut === null) {
            foreach (array_reverse($sessions) as $row) {
                if ($row['out'] !== null && $row['date'] === $active['in']->toDateString()) {
                    $closedOut = $row['out'];
                    $closedInDate = $row['date'];
                    break;
                }
            }
        }

        // Post-shift reopen that already has a next-day entry blanks Out on salary. Drop it.
        // Overnight OT with no next-day entry yet stays open until OUT arrives.
        if ($this->isPostShiftGhost($employee, $active['in'], $closedOut, $closedInDate, $punches)) {
            $note($active['punches'], 'in', $active['in']->toDateString() === $date);

            return;
        }
        $sessions[] = $this->open($active);
        $note($active['punches'], 'in', $active['in']->toDateString() === $date);
    }

    /**
     * Same-day reopen after OUT, at or after shift end, when the next calendar day already has an entry.
     *
     * @param  Collection<int, AttendancePunch>  $punches
     */
    protected function isPostShiftGhost(
        Employee $employee,
        Carbon $in,
        ?Carbon $lastClosedOut,
        ?string $lastClosedInDate,
        Collection $punches,
    ): bool {
        if ($lastClosedOut === null || $lastClosedInDate === null) {
            return false;
        }
        if ($lastClosedInDate !== $in->toDateString()) {
            return false;
        }
        if ($in->lessThanOrEqualTo($lastClosedOut)) {
            return false;
        }

        $finish = $this->hours->fullShiftEnd($employee, $in->copy()->startOfDay());
        if ($in->lessThan($finish)) {
            return false;
        }

        $inDay = $in->toDateString();

        return $punches->contains(function (AttendancePunch $punch) use ($in, $inDay): bool {
            if ($punch->gate_pass_id) {
                return false;
            }
            $at = $punch->punched_at->copy()->timezone(self::ZONE);
            if ($at->lessThanOrEqualTo($in) || $at->toDateString() <= $inDay) {
                return false;
            }
            $role = $punch->device?->punch_role;

            return $role !== Device::ROLE_OUT;
        });
    }

    /**
     * @param  array{in: Carbon, punches: list<AttendancePunch>, in_punch_id: int}  $active
     * @param  list<AttendancePunch>  $outPunches
     * @return array<string, mixed>
     */
    protected function close(array $active, Carbon $out, array $outPunches): array
    {
        return [
            'date' => $active['in']->toDateString(),
            'in' => $active['in'],
            'out' => $out->copy(),
            'minutes' => max(0, (int) round($active['in']->diffInMinutes($out, true))),
            'in_punch_id' => $active['in_punch_id'],
            'out_punch_id' => $outPunches[0]->id,
        ];
    }

    /**
     * Consecutive OUT clusters after a closed session (with no intervening IN) replace
     * the session's OUT with the later cluster when inside the same workday span or evening night shift.
     *
     * @param  array<string, mixed>  $closed
     */
    protected function shouldExtendClosedSession(Employee $employee, array $closed, Carbon $at): bool
    {
        $prevOut = $closed['out'] ?? null;
        $prevIn = $closed['in'] ?? null;
        if (! $prevOut instanceof Carbon || ! $prevIn instanceof Carbon) {
            return false;
        }
        if ($at->lessThanOrEqualTo($prevOut)) {
            return false;
        }
        if ($at->greaterThanOrEqualTo($prevIn->copy()->addHours(self::MAX_SESSION_HOURS))) {
            return false;
        }

        $prevWorkDate = $this->hours->workDateFor($employee, $prevIn)->toDateString();
        if ($this->hours->workDateFor($employee, $at)->toDateString() === $prevWorkDate) {
            return true;
        }

        return $prevIn->hour >= 17
            && $at->lessThan($prevIn->copy()->startOfDay()->addDay()->setTime(12, 0));
    }

    /**
     * @param  array<string, mixed>  $closed
     * @param  list<AttendancePunch>  $outPunches
     * @return array<string, mixed>
     */
    protected function extendClosed(array $closed, Carbon $out, array $outPunches): array
    {
        $closed['out'] = $out->copy();
        $closed['minutes'] = max(0, (int) round($closed['in']->diffInMinutes($out, true)));
        $closed['out_punch_id'] = $outPunches[0]->id;

        return $closed;
    }

    /**
     * @param  array{in: Carbon, punches: list<AttendancePunch>, in_punch_id: int}  $active
     * @return array<string, mixed>
     */
    protected function open(array $active): array
    {
        return [
            'date' => $active['in']->toDateString(),
            'in' => $active['in'],
            'out' => null,
            'minutes' => 0,
            'in_punch_id' => $active['in_punch_id'],
            'out_punch_id' => null,
        ];
    }

    /**
     * From this moment a punch can no longer close the active session, and an IN starts a new one.
     *
     * @param  bool  $entryDoor  IN or BOTH door — use the attendance span end (not next shift start).
     */
    protected function staleAt(Employee $employee, Carbon $in, bool $entryDoor, bool $onlyOut): Carbon
    {
        $cap = $in->copy()->addHours(self::MAX_SESSION_HOURS);
        if ($onlyOut) {
            return $cap;
        }

        $day = $in->copy()->startOfDay();
        if ($entryDoor) {
            $edge = $this->hours->attendanceSpan($employee, $day)['to'];
        } else {
            $next = $day->copy()->addDay();
            $window = $this->hours->windowFor($employee, $next);
            $edge = $next->copy()->setTimeFromTimeString($this->hours->clock($window['start'], '09:00').':00');
        }

        return $edge->lessThan($cap) ? $edge : $cap;
    }

    /**
     * Sessions that start on this date. Falls back to the saved in and out of the day
     * for days that never had session rows.
     *
     * @return Collection<int, array{in: Carbon, out: ?Carbon, minutes: int, source: string}>
     */
    public function forDay(Employee $employee, CarbonInterface $date, ?AttendanceDay $day = null): Collection
    {
        $key = Carbon::parse($date)->timezone(self::ZONE)->toDateString();
        $day ??= AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $key)
            ->first();
        $rows = AttendanceSession::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $key)
            ->orderBy('in_at')
            ->get();

        return $this->resolve($key, $day, $rows);
    }

    /**
     * One query for a whole range.
     *
     * @param  Collection<string, AttendanceDay>  $days  keyed by Y-m-d
     * @return Collection<string, Collection<int, array{in: Carbon, out: ?Carbon, minutes: int, source: string}>>
     */
    public function forRange(Employee $employee, CarbonInterface $from, CarbonInterface $to, Collection $days): Collection
    {
        $rows = AttendanceSession::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', Carbon::parse($from)->toDateString())
            ->whereDate('work_date', '<=', Carbon::parse($to)->toDateString())
            ->orderBy('in_at')
            ->get()
            ->groupBy(fn (AttendanceSession $row) => $row->work_date->toDateString());

        $out = collect();
        foreach ($days->keys()->merge($rows->keys())->unique() as $key) {
            $out->put((string) $key, $this->resolve((string) $key, $days->get($key), $rows->get($key, collect())));
        }

        return $out;
    }

    /**
     * Batch-load attendance sessions for an entire group of employees in a single query.
     *
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<int, Collection<string, AttendanceDay>>  $attendanceByEmployee
     * @return Collection<int, Collection<string, Collection<int, array{in: Carbon, out: ?Carbon, minutes: int, source: string}>>>
     */
    public function forBatchRange(Collection $employees, CarbonInterface $from, CarbonInterface $to, Collection $attendanceByEmployee): Collection
    {
        $employeeIds = $employees->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        if ($employeeIds === []) {
            return collect();
        }

        $rowsByEmployee = AttendanceSession::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', '>=', Carbon::parse($from)->toDateString())
            ->whereDate('work_date', '<=', Carbon::parse($to)->toDateString())
            ->orderBy('in_at')
            ->get()
            ->groupBy('employee_id');

        $out = collect();
        foreach ($employees as $employee) {
            $empId = (int) $employee->id;
            $rawDays = $attendanceByEmployee->get($empId);
            $days = $rawDays instanceof AttendanceDay
                ? collect([$rawDays->work_date->toDateString() => $rawDays])
                : ($rawDays ?? collect());
            $rows = ($rowsByEmployee->get($empId) ?? collect())
                ->groupBy(fn (AttendanceSession $row) => $row->work_date->toDateString());

            $empSessions = collect();
            foreach ($days->keys()->merge($rows->keys())->unique() as $key) {
                $empSessions->put((string) $key, $this->resolve((string) $key, $days->get($key), $rows->get($key, collect())));
            }
            $out->put($empId, $empSessions);
        }

        return $out;
    }

    /**
     * @param  Collection<int, AttendanceSession>  $rows
     * @return Collection<int, array{in: Carbon, out: ?Carbon, minutes: int, source: string}>
     */
    protected function resolve(string $key, ?AttendanceDay $day, Collection $rows): Collection
    {
        if ($rows->isNotEmpty() && $this->matches($rows, $day)) {
            return $rows->map(fn (AttendanceSession $row) => [
                'in' => $row->in_at->copy()->timezone(self::ZONE),
                'out' => $row->out_at?->copy()->timezone(self::ZONE),
                'minutes' => (int) $row->minutes,
                'source' => (string) $row->source,
            ])->values();
        }

        return $this->synthesize($key, $day);
    }

    /**
     * Saved rows are used only while they still agree with the day row.
     * A hand edit of punch_in or punch_out wins over stale rows.
     *
     * @param  Collection<int, AttendanceSession>  $rows
     */
    protected function matches(Collection $rows, ?AttendanceDay $day): bool
    {
        if ($day === null) {
            return true;
        }
        $first = $rows->first();
        $lastClosed = $rows->last();
        $in = $first->in_at->copy()->timezone(self::ZONE)->format('H:i:s');
        $out = $lastClosed->out_at?->copy()->timezone(self::ZONE)->format('H:i:s');

        return $this->clock($day->punch_in) === $in && $this->clock($day->punch_out) === $out;
    }

    protected function clock(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->format('H:i:s');
    }

    /**
     * @return Collection<int, array{in: Carbon, out: ?Carbon, minutes: int, source: string}>
     */
    protected function synthesize(string $key, ?AttendanceDay $day): Collection
    {
        if (! $day || $day->punch_in === null || $day->punch_in === '') {
            return collect();
        }

        $in = Carbon::parse($key.' '.$this->clock($day->punch_in), self::ZONE);
        $out = null;
        if ($day->punch_out !== null && $day->punch_out !== '') {
            $out = Carbon::parse($key.' '.$this->clock($day->punch_out), self::ZONE);
            if ($out->lessThan($in) || ($day->source === 'manual' && $out->equalTo($in))) {
                $out->addDay();
            }
        }

        return collect([[
            'in' => $in,
            'out' => $out,
            'minutes' => $out ? (int) round($in->diffInMinutes($out, true)) : 0,
            'source' => (string) ($day->source ?: 'manual'),
        ]]);
    }

    /**
     * HR correction: one session for that date. The OUT is the next day when it is not after the IN.
     */
    public function replaceManual(Employee $employee, CarbonInterface $date, ?string $in, ?string $out): void
    {
        $key = Carbon::parse($date)->timezone(self::ZONE)->toDateString();
        DB::transaction(function () use ($employee, $key, $in, $out): void {
            $this->clear($employee, Carbon::parse($key, self::ZONE));
            if (! $in) {
                return;
            }
            $inAt = Carbon::parse($key.' '.$in, self::ZONE);
            $outAt = $out ? Carbon::parse($key.' '.$out, self::ZONE) : null;
            if ($outAt && $outAt->lessThanOrEqualTo($inAt)) {
                $outAt->addDay();
            }
            AttendanceSession::query()->create([
                'employee_id' => $employee->id,
                'work_date' => $key,
                'in_at' => $inAt,
                'out_at' => $outAt,
                'minutes' => $outAt ? (int) round($inAt->diffInMinutes($outAt, true)) : 0,
                'source' => 'manual',
            ]);
        });
    }

    /**
     * HR changes the first IN or the last OUT of a date. Other sessions stay as they are,
     * and no punch is touched. The date's sessions become manual rows.
     *
     * @param  'in'|'out'  $field
     * @param  string  $time  H:i, 24 hour
     * @return Collection<int, array{in: Carbon, out: ?Carbon, minutes: int, source: string}>
     *
     * @throws \InvalidArgumentException when the new time cannot be used
     */
    public function editEdge(Employee $employee, CarbonInterface $date, string $field, string $time): Collection
    {
        $key = Carbon::parse($date)->timezone(self::ZONE)->toDateString();
        $list = $this->forDay($employee, Carbon::parse($key, self::ZONE))->values()->all();
        $at = Carbon::parse($key.' '.$time, self::ZONE);

        if ($field === 'in') {
            if ($list === []) {
                $list[] = ['in' => $at, 'out' => null, 'minutes' => 0, 'source' => 'manual'];
            } else {
                $first = $list[0];
                if ($first['out'] !== null && $at->greaterThanOrEqualTo($first['out'])) {
                    throw new \InvalidArgumentException('Check-in must be before check-out.');
                }
                $list[0]['in'] = $at;
            }
        } else {
            if ($list === []) {
                throw new \InvalidArgumentException('Add the check-in first.');
            }
            $last = count($list) - 1;
            if ($at->lessThanOrEqualTo($list[$last]['in'])) {
                $at->addDay();
            }
            $list[$last]['out'] = $at;
        }

        DB::transaction(function () use ($employee, $key, $list): void {
            $this->clear($employee, Carbon::parse($key, self::ZONE));
            foreach ($list as $row) {
                AttendanceSession::query()->create([
                    'employee_id' => $employee->id,
                    'work_date' => $key,
                    'in_at' => $row['in'],
                    'out_at' => $row['out'],
                    'minutes' => $row['out'] ? (int) round($row['in']->diffInMinutes($row['out'], true)) : 0,
                    'source' => 'manual',
                ]);
            }
        });

        return collect($list)->map(fn (array $row) => [
            'in' => $row['in'],
            'out' => $row['out'],
            'minutes' => $row['out'] ? (int) round($row['in']->diffInMinutes($row['out'], true)) : 0,
            'source' => 'manual',
        ])->values();
    }

    public function clear(Employee $employee, CarbonInterface $date): void
    {
        AttendanceSession::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', Carbon::parse($date)->toDateString())
            ->delete();
    }

    /**
     * Minutes of finished sessions, split by when the session started:
     * from 18:00 to 04:59 is night, the rest is day. Both stay on the IN date.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     * @return array{0: int, 1: int} day, night
     */
    public function dayNightMinutes(Collection $sessions): array
    {
        $day = 0;
        $night = 0;
        foreach ($sessions as $session) {
            if ($session['out'] === null) {
                continue;
            }
            $clock = $session['in']->format('H:i');
            if ($clock >= '18:00' || $clock < '05:00') {
                $night += (int) $session['minutes'];
            } else {
                $day += (int) $session['minutes'];
            }
        }

        return [$day, $night];
    }

    /**
     * What the day row stores: first IN, and the OUT of the last session while it is closed.
     * An open last session means the person is still inside, so punch_out stays empty.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon}>  $sessions
     * @return array{in: ?string, out: ?string}
     */
    public function dayClocks(Collection $sessions): array
    {
        $first = $sessions->first();
        $last = $sessions->last();

        return [
            'in' => $first ? $first['in']->format('H:i:s') : null,
            'out' => $last && $last['out'] ? $last['out']->format('H:i:s') : null,
        ];
    }

    /**
     * @param  Collection<int, array{minutes: int, out: ?Carbon}>  $sessions
     */
    public function grossMinutes(Collection $sessions): int
    {
        return (int) $sessions->filter(fn (array $session) => $session['out'] !== null)->sum('minutes');
    }

    /**
     * Break minutes that fall inside the closed sessions of one date.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon}>  $sessions
     */
    public function breakMinutes(Collection $sessions, ?string $breakStart, ?string $breakEnd): int
    {
        return (int) $sessions
            ->filter(fn (array $session) => $session['out'] !== null)
            ->sum(fn (array $session) => $this->hours->coveredBreakMinutes($session['in'], $session['out'], $breakStart, $breakEnd));
    }

    /**
     * Time worked beyond the shift: minutes before the shift starts, plus minutes after the shift end.
     * A whole session before the start, or an early IN that continues into the shift, both count.
     * Office gate passes keep the time they already count as working time.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     * @param  Collection<int, \App\Models\GatePass>  $passes
     * @param  array{start: string, end: string, label?: string, standard_minutes?: int, overnight?: bool}|null  $window
     * @return list<array{index: int, minutes: int}>  one row per session that has extra time
     */
    public function extraBySession(Employee $employee, CarbonInterface $date, Collection $sessions, Collection $passes, ?array $window = null): array
    {
        $day = Carbon::parse($date)->timezone(self::ZONE)->startOfDay();
        $resolvedWindow = $window ?? $this->hours->windowFor($employee, $day);
        $start = Carbon::parse($day->toDateString().' '.$resolvedWindow['start'], self::ZONE);
        if ($window !== null) {
            $finish = Carbon::parse($day->toDateString().' '.$resolvedWindow['end'], self::ZONE);
            if ($finish->lessThanOrEqualTo($start)) {
                $finish->addDay();
            }
        } else {
            $finish = $this->hours->fullShiftEnd($employee, $day);
        }

        $requiredShiftMinutes = max(0, (int) round($start->diffInMinutes($finish, true)));
        $clocks = $this->hours->breakClocks($employee, $day);
        $netWorkedMinutes = 0;
        $hasClosedSession = false;

        foreach ($sessions as $session) {
            if ($session['out'] === null) {
                continue;
            }
            $in = $session['in'];
            $out = $session['out'];
            if (! $in instanceof Carbon || ! $out instanceof Carbon || $out->lessThanOrEqualTo($in)) {
                continue;
            }
            $hasClosedSession = true;
            $sessionMinutes = max(0, (int) round($in->diffInMinutes($out, true)));
            foreach ($passes as $pass) {
                if ($pass->isOfficeWork() || $pass->no_cutoff || ! $pass->out_at || ! $pass->in_at) {
                    continue;
                }
                $left = $pass->out_at->copy()->timezone(self::ZONE);
                $back = $pass->in_at->copy()->timezone(self::ZONE);
                if ($back->lessThanOrEqualTo($left)) {
                    continue;
                }
                $from = $left->greaterThan($in) ? $left : $in;
                $to = $back->lessThan($out) ? $back : $out;
                if ($to->greaterThan($from)) {
                    $sessionMinutes -= $this->hours->minutesOutsideBreak($from, $to, $clocks['start'], $clocks['end']);
                }
            }
            $netWorkedMinutes += max(0, $sessionMinutes);
        }

        // No OT on missing-punch / zero-duration days, or when employee worked less than scheduled shift duration.
        if (! $hasClosedSession || $netWorkedMinutes <= 0 || ($requiredShiftMinutes > 0 && $netWorkedMinutes < $requiredShiftMinutes)) {
            return [];
        }

        $rows = [];
        foreach ($sessions as $index => $session) {
            if ($session['out'] === null) {
                continue;
            }
            $in = $session['in'];
            $out = $session['out'];
            if (! $in instanceof Carbon || ! $out instanceof Carbon || $out->lessThanOrEqualTo($in)) {
                continue;
            }
            $minutes = 0;

            if ($in->lessThan($start)) {
                $earlyEnd = $out->lessThan($start) ? $out->copy() : $start->copy();
                if ($earlyEnd->greaterThan($in)) {
                    $minutes += $this->extraSlice($in, $earlyEnd, $passes);
                }
            }

            if ($out->greaterThan($finish)) {
                $from = $in->greaterThan($finish) ? $in->copy() : $finish->copy();
                if ($out->greaterThan($from)) {
                    $minutes += $this->extraSlice($from, $out, $passes);
                }
            }

            if ($minutes > 0) {
                $rows[] = ['index' => $index, 'minutes' => $minutes];
            }
        }

        return $rows;
    }

    /**
     * All net worked minutes on a paid Company Holiday or Sunday Off count as Overtime.
     * Unpaid personal gate passes outside the break window reduce worked OT; office passes stay worked.
     *
     * @param  Collection<int, array{in: Carbon, out: ?Carbon, minutes: int}>  $sessions
     * @param  Collection<int, \App\Models\GatePass>  $passes
     * @return list<array{index: int, minutes: int}>
     */
    public function offDayExtraBySession(Employee $employee, CarbonInterface $date, Collection $sessions, Collection $passes): array
    {
        $day = Carbon::parse($date)->timezone(self::ZONE)->startOfDay();
        $clocks = $this->hours->breakClocks($employee, $day);
        $rows = [];

        foreach ($sessions as $index => $session) {
            if ($session['out'] === null) {
                continue;
            }
            $in = $session['in'];
            $out = $session['out'];
            $minutes = max(0, (int) round($in->diffInMinutes($out, true)));

            foreach ($passes as $pass) {
                if ($pass->isOfficeWork() || $pass->no_cutoff || ! $pass->out_at || ! $pass->in_at) {
                    continue;
                }
                $left = $pass->out_at->copy()->timezone(self::ZONE);
                $back = $pass->in_at->copy()->timezone(self::ZONE);
                if ($back->lessThanOrEqualTo($left)) {
                    continue;
                }
                $from = $left->greaterThan($in) ? $left : $in;
                $to = $back->lessThan($out) ? $back : $out;
                if ($to->greaterThan($from)) {
                    $minutes -= $this->hours->minutesOutsideBreak($from, $to, $clocks['start'], $clocks['end']);
                }
            }

            $minutes = max(0, $minutes);
            if ($minutes > 0) {
                $rows[] = ['index' => $index, 'minutes' => $minutes];
            }
        }

        return $rows;
    }

    /**
     * Minutes in [from, to], minus any office gate-pass overlap in that slice.
     *
     * @param  Collection<int, \App\Models\GatePass>  $passes
     */
    protected function extraSlice(Carbon $from, Carbon $to, Collection $passes): int
    {
        $minutes = (int) round($from->diffInMinutes($to, true));
        foreach ($passes as $pass) {
            if (! $pass->isOfficeWork() || $pass->out_at === null) {
                continue;
            }
            $left = $pass->out_at->copy()->timezone(self::ZONE);
            $back = $pass->in_at ? $pass->in_at->copy()->timezone(self::ZONE) : $to->copy();
            $minutes -= $this->overlap($left, $back, $from, $to);
        }

        return max(0, $minutes);
    }

    protected function overlap(Carbon $from, Carbon $to, Carbon $start, Carbon $end): int
    {
        $left = $from->greaterThan($start) ? $from : $start;
        $right = $to->lessThan($end) ? $to : $end;
        if ($right->lessThanOrEqualTo($left)) {
            return 0;
        }

        return (int) round($left->diffInMinutes($right, true));
    }
}
