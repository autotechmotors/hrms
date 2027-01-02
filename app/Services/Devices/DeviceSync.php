<?php

namespace App\Services\Devices;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendancePunchSkip;
use App\Models\AttendanceRule;
use App\Models\AttendanceSession;
use App\Models\DepartmentWorkHour;
use App\Models\Device;
use App\Models\DeviceTerminalUser;
use App\Models\DeviceUser;
use App\Models\Employee;
use App\Models\EmployeeHoliday;
use App\Models\EmployeeShiftSpan;
use App\Models\EmployeeWorkHour;
use App\Models\GatePass;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\ShiftRoster;
use App\Models\WorkCalendar;
use App\Services\Operations\AttendanceCalculator;
use App\Services\Operations\AttendanceSessions;
use App\Services\Operations\GatePassAccess;
use App\Services\Operations\WorkHourResolver;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DeviceSync
{
    /** Another face inside this window is the same visit, not a new clock in or clock out. */
    public const SAME_VISIT_SECONDS = 120;

    public function __construct(
        private readonly DevicePeople $people,
        private readonly AttendanceCalculator $calculator,
        private readonly WorkHourResolver $hours,
    ) {}

    public function run(Device $device): string
    {
        app(PunchForward::class)->flush();
        if (! $device->isHikvision()) {
            return $device->name.': skipped (Hikvision terminals only)';
        }

        $this->people->promoteMissingProfiles();
        $created = $this->linkPeople($device);

        return $device->name.': Hikvision people '.$created;
    }

    public function pullPunches(): int
    {
        app(PunchForward::class)->flush();
        try {
            if (! Cache::add('devices.pull-punches', 1, now()->addSeconds(8))) {
                return 0;
            }
        } catch (\Throwable) {
            // A cache miss must not block a punch import.
        }

        $since = now()->subDays(2)->startOfDay();
        $stamp = $this->recentWorkStamp($since);
        if ($stamp !== '' && Cache::get('devices.reapply-stamp') === $stamp) {
            return 0;
        }

        try {
            Cache::put('devices.pull-punches', 1, now()->addSeconds(45));
        } catch (\Throwable) {
            // The lock is only a guard. The repair still runs.
        }

        $this->reapplyRecent();

        try {
            Cache::put('devices.reapply-stamp', $this->recentWorkStamp($since), now()->addHours(12));
        } catch (\Throwable) {
            // The next page load repeats the repair if the stamp cannot be stored.
        }

        return 0;
    }

    private function linkPeople(Device $device): int
    {
        $created = 0;
        foreach ($device->terminalUsers()->whereNull('employee_id')->whereNull('dismissed_at')->get() as $person) {
            $employee = $this->people->ensure($device, $person->user_id, (string) $person->name);
            if (! $employee) {
                continue;
            }
            $person->update(['employee_id' => $employee->id]);
            DeviceUser::query()->updateOrCreate(
                ['device_id' => $device->id, 'employee_id' => $employee->id],
                ['is_blocked' => false],
            );
            if ($employee->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{saved: int, pending: bool}
     */
    public function receive(Device $device, array $data, string $seq, ?string $image, bool $ignoreSkips = false, bool $recalculate = true): array
    {
        $pending = false;
        foreach ($data['NotifyInfo']['Events'] ?? [] as $event) {
            if (! is_array($event)) {
                continue;
            }
            $row = $event['Data'] ?? null;
            if (! is_array($row)) {
                continue;
            }
            $userId = trim((string) ($row['UserID'] ?? ''));
            if ($userId === '') {
                continue;
            }
            if (! $this->linkExisting($device, $userId, (string) ($row['UserName'] ?? $userId))) {
                $pending = true;
            }
        }

        $saved = $this->importEventFile($device, $data, $seq, true, $image, $ignoreSkips, $recalculate);

        return ['saved' => $saved, 'pending' => $pending && $saved === 0];
    }

    private function linkExisting(Device $device, string $userId, string $name): bool
    {
        $dismissed = DeviceTerminalUser::query()
            ->where('device_id', $device->id)
            ->where('user_id', $userId)
            ->whereNotNull('dismissed_at')
            ->exists();
        if ($dismissed) {
            return true;
        }

        $person = DeviceTerminalUser::query()
            ->where('device_id', $device->id)
            ->where('user_id', $userId)
            ->whereNull('dismissed_at')
            ->first();
        if ($person?->employee_id) {
            return true;
        }

        $employee = Employee::query()
            ->where('company_id', $device->company_id)
            ->where('employee_code', $userId)
            ->first();
        if (! $employee) {
            return false;
        }

        if ($person) {
            $person->update(['employee_id' => $employee->id, 'name' => $name]);

            return true;
        }

        DeviceTerminalUser::query()->create([
            'device_id' => $device->id,
            'user_id' => $userId,
            'name' => $name,
            'employee_id' => $employee->id,
        ]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function importEventFile(Device $device, array $data, string $seq, bool $knownOnly = false, ?string $image = null, bool $ignoreSkips = false, bool $recalculate = true): int
    {
        if (! $device->recordsAttendance()) {
            return 0;
        }

        $saved = 0;
        foreach ($data['NotifyInfo']['Events'] as $event) {
            if (! is_array($event) || ($event['Code'] ?? '') !== 'AccessControl') {
                continue;
            }
            $row = $event['Data'] ?? null;
            if (! is_array($row) || (int) ($row['ErrorCode'] ?? 0) !== 0) {
                continue;
            }
            $userId = trim((string) ($row['UserID'] ?? ''));
            $utc = (int) ($row['RealUTC'] ?? $row['UTC'] ?? 0);
            if ($userId === '' || $utc <= 0) {
                continue;
            }
            if (($data['RegisterID'] ?? $device->register_id) !== $device->register_id && ($row['SN'] ?? '') !== $device->register_id) {
                continue;
            }

            if ($knownOnly) {
                $person = DeviceTerminalUser::query()
                    ->where('device_id', $device->id)
                    ->where('user_id', $userId)
                    ->whereNull('dismissed_at')
                    ->whereNotNull('employee_id')
                    ->first();
                if (! $person) {
                    continue;
                }
            } else {
                $person = DeviceTerminalUser::query()->firstOrCreate(
                    ['device_id' => $device->id, 'user_id' => $userId],
                    ['name' => $row['UserName'] ?? $userId],
                );
            }
            if ($person->dismissed_at) {
                continue;
            }
            $employee = $person->employee ?: ($knownOnly ? null : $this->people->ensure($device, $userId, (string) ($row['UserName'] ?? $person->name)));
            if (! $employee) {
                continue;
            }
            if (! $person->employee_id) {
                $person->update(['employee_id' => $employee->id, 'name' => $row['UserName'] ?? $person->name]);
            }

            $at = Carbon::createFromTimestampUTC($utc)->timezone('Asia/Kolkata');
            $direction = match ($device->punch_role) {
                Device::ROLE_IN => 'in',
                Device::ROLE_OUT => 'out',
                default => $this->direction((string) ($row['Type'] ?? 'Entry')),
            };
            $key = $device->register_id.'|'.$seq.'|'.$userId.'|'.$utc.'|'.$direction;
            if ($ignoreSkips) {
                AttendancePunchSkip::query()->where('external_key', $key)->delete();
            } elseif (AttendancePunchSkip::query()->where('external_key', $key)->exists()) {
                continue;
            }
            $punch = AttendancePunch::query()->firstOrCreate(
                ['external_key' => $key],
                [
                    'employee_id' => $employee->id,
                    'device_id' => $device->id,
                    'punched_at' => $at,
                    'direction' => $direction,
                    'image' => $this->storeSelfie($device) ? $image : null,
                ],
            );
            if ($punch->wasRecentlyCreated) {
                $access = app(GatePassAccess::class);
                $allowed = $access->attachPunch($employee, $punch, $device);
                if (! $allowed) {
                    $punch->delete();
                    DeviceLog::moment('gate denied '.$employee->employee_code, [
                        'device' => $device->register_id,
                        'employee_id' => $employee->id,
                        'at' => $at->toDateTimeString(),
                    ]);

                    continue;
                }
                $saved++;
                DeviceLog::moment($direction.' '.$employee->employee_code, [
                    'device' => $device->register_id,
                    'employee_id' => $employee->id,
                    'at' => $at->toDateTimeString(),
                    'seq' => $seq,
                ]);
                if ($recalculate) {
                    $this->applyPunchDay($employee, $at->copy()->startOfDay());
                }
                if (! $knownOnly) {
                    app(PunchForward::class)->send($device, $event, $seq, $image);
                }
            } else {
                // Live already stored this IN. The OUT lock still has to follow.
                $this->syncFace($employee);
            }
        }

        return $saved;
    }

    /**
     * @param  Collection<int, AttendancePunch>  $punches
     * @return Collection<int, AttendancePunch>
     */
    public function collapse(Collection $punches): Collection
    {
        return $this->clusters($punches)
            ->map(fn (array $cluster) => $cluster['punches'][0])
            ->values();
    }

    /**
     * @param  Collection<int, AttendancePunch>  $punches
     * @return Collection<int, array{start: Carbon, end: Carbon, punches: list<AttendancePunch>}>
     */
    private function clusters(Collection $punches): Collection
    {
        return AttendanceSessions::clusters($punches);
    }

    private function reapplyRecent(): void
    {
        $punches = AttendancePunch::query()
            ->select(['id', 'employee_id', 'punched_at', 'updated_at', 'direction'])
            ->where('punched_at', '>=', now()->subDays(2)->startOfDay())
            ->orderBy('punched_at')
            ->get();
        $groups = $punches->groupBy(fn (AttendancePunch $punch) => $punch->employee_id.'|'.$punch->punched_at->timezone('Asia/Kolkata')->toDateString());

        $keys = [];
        foreach ($groups as $key => $unused) {
            $keys[(string) $key] = true;
            [$employeeId, $date] = explode('|', (string) $key, 2);
            $previous = Carbon::parse($date, 'Asia/Kolkata')->subDay()->toDateString();
            $keys[$employeeId.'|'.$previous] = true;
        }

        $ordered = array_keys($keys);
        usort($ordered, function (string $left, string $right): int {
            return strcmp(substr($left, strpos($left, '|') + 1), substr($right, strpos($right, '|') + 1));
        });
        if ($ordered === []) {
            return;
        }

        $employeeIds = collect($ordered)
            ->map(fn (string $key) => (int) explode('|', $key, 2)[0])
            ->unique()
            ->values();
        $employees = Employee::query()->whereIn('id', $employeeIds)->get()->keyBy('id');
        $dates = collect($ordered)->map(fn (string $key) => explode('|', $key, 2)[1])->unique()->sort()->values();
        $days = AttendanceDay::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('work_date', '>=', $dates->first())
            ->where('work_date', '<', Carbon::parse((string) $dates->last(), 'Asia/Kolkata')->addDay()->toDateString())
            ->get()
            ->keyBy(fn (AttendanceDay $day) => $day->employee_id.'|'.$day->work_date->toDateString());
        $fresh = $this->freshness($employees, $punches, (string) $dates->first(), (string) $dates->last());

        $applied = [];
        foreach ($ordered as $key) {
            [$employeeId, $date] = explode('|', (string) $key, 2);
            $employee = $employees->get((int) $employeeId);
            if (! $employee) {
                continue;
            }
            $previous = Carbon::parse($date, 'Asia/Kolkata')->subDay()->toDateString();
            $forced = isset($applied[$employeeId.'|'.$previous]);
            if (! $forced && $this->dayIsCurrent($employee, $date, $days->get($key), $fresh)) {
                continue;
            }
            $this->applyDay($employee, Carbon::parse($date, 'Asia/Kolkata'));
            $applied[$key] = true;
        }
    }

    private function recentWorkStamp(CarbonInterface $since): string
    {
        $from = $since->toDateString();
        $punch = AttendancePunch::query()
            ->where('punched_at', '>=', $since)
            ->selectRaw('COUNT(*) as c, MAX(id) as i, MAX(updated_at) as m')
            ->first();
        $calendarDays = DB::table('work_calendar_days')->selectRaw('COUNT(*) as c, COALESCE(SUM(is_working), 0) as s')->first();

        return md5(implode('|', [
            $punch->c ?? 0,
            $punch->i ?? 0,
            $punch->m ?? '',
            GatePass::query()->where('date', '>=', $from)->max('updated_at'),
            LeaveRequest::query()->where('ends_on', '>=', $from)->max('updated_at'),
            Holiday::query()->where('holiday_date', '>=', $from)->max('updated_at'),
            EmployeeHoliday::query()->where('holiday_date', '>=', $from)->max('updated_at'),
            ShiftRoster::query()->where('work_date', '>=', $from)->max('updated_at'),
            AttendanceRule::query()->max('updated_at'),
            EmployeeWorkHour::query()->max('updated_at'),
            DepartmentWorkHour::query()->max('updated_at'),
            EmployeeShiftSpan::query()->max('updated_at'),
            WorkCalendar::query()->max('updated_at'),
            $calendarDays->c ?? 0,
            $calendarDays->s ?? 0,
        ]));
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<int, AttendancePunch>  $punches
     * @return array<string, mixed>
     */
    private function freshness(Collection $employees, Collection $punches, string $min, string $max): array
    {
        $ids = $employees->keys()->map(fn ($id) => (int) $id)->all();
        $companyIds = $employees->pluck('company_id')->filter()->unique()->values()->all();
        $departmentIds = $employees->pluck('department_id')->filter()->unique()->values()->all();
        $end = Carbon::parse($max, 'Asia/Kolkata')->addDay()->toDateString();
        $afterEnd = Carbon::parse($end, 'Asia/Kolkata')->addDay()->toDateString();

        $punchAt = [];
        foreach ($punches as $punch) {
            $key = $punch->employee_id.'|'.$punch->punched_at->timezone('Asia/Kolkata')->toDateString();
            $at = $punch->updated_at;
            if (! isset($punchAt[$key]) || ($at && $at->greaterThan($punchAt[$key]))) {
                $punchAt[$key] = $at;
            }
        }

        $byKey = function (Collection $rows, string $employeeColumn, string $dateColumn): array {
            $map = [];
            foreach ($rows as $row) {
                $when = $row->{$dateColumn};
                $date = $when instanceof CarbonInterface ? $when->toDateString() : (string) $when;
                $key = $row->{$employeeColumn}.'|'.$date;
                $at = $row->updated_at;
                if (! isset($map[$key]) || ($at && $at->greaterThan($map[$key]))) {
                    $map[$key] = $at;
                }
            }

            return $map;
        };

        return [
            'punch' => $punchAt,
            'pass' => $byKey(
                GatePass::query()->whereIn('employee_id', $ids)->where('date', '>=', $min)->where('date', '<', $afterEnd)->get(['employee_id', 'date', 'updated_at']),
                'employee_id',
                'date',
            ),
            'holiday' => $byKey(
                Holiday::query()->whereIn('company_id', $companyIds ?: [0])->where('holiday_date', '>=', $min)->where('holiday_date', '<', $end)->get(['company_id', 'holiday_date', 'updated_at']),
                'company_id',
                'holiday_date',
            ),
            'ownHoliday' => $byKey(
                EmployeeHoliday::query()->whereIn('employee_id', $ids)->where('holiday_date', '>=', $min)->where('holiday_date', '<', $end)->get(['employee_id', 'holiday_date', 'updated_at']),
                'employee_id',
                'holiday_date',
            ),
            'roster' => $byKey(
                ShiftRoster::query()->whereIn('employee_id', $ids)->where('work_date', '>=', $min)->where('work_date', '<', $end)->get(['employee_id', 'work_date', 'updated_at']),
                'employee_id',
                'work_date',
            ),
            'leave' => LeaveRequest::query()
                ->whereIn('employee_id', $ids)
                ->where('ends_on', '>=', $min)
                ->where('starts_on', '<=', $end)
                ->get(['employee_id', 'starts_on', 'ends_on', 'updated_at'])
                ->groupBy('employee_id'),
            'rule' => AttendanceRule::query()->whereIn('company_id', $companyIds ?: [0])->pluck('updated_at', 'company_id'),
            'hours' => EmployeeWorkHour::query()->whereIn('employee_id', $ids)->pluck('updated_at', 'employee_id'),
            'departmentHours' => DepartmentWorkHour::query()->whereIn('department_id', $departmentIds ?: [0])->pluck('updated_at', 'department_id'),
            'span' => EmployeeShiftSpan::query()->whereIn('employee_id', $ids)->selectRaw('employee_id, MAX(updated_at) as updated_at')->groupBy('employee_id')->pluck('updated_at', 'employee_id'),
            'calendar' => WorkCalendar::query()->whereIn('company_id', $companyIds ?: [0])->selectRaw('company_id, MAX(updated_at) as updated_at')->groupBy('company_id')->pluck('updated_at', 'company_id'),
        ];
    }

    /**
     * @param  array<string, mixed>  $fresh
     */
    private function dayIsCurrent(Employee $employee, string $date, ?AttendanceDay $day, array $fresh): bool
    {
        if (! $day?->updated_at) {
            return false;
        }

        $at = $day->updated_at;
        $next = Carbon::parse($date, 'Asia/Kolkata')->addDay()->toDateString();
        $checks = [
            $fresh['punch'][$employee->id.'|'.$date] ?? null,
            $fresh['punch'][$employee->id.'|'.$next] ?? null,
            $fresh['pass'][$employee->id.'|'.$date] ?? null,
            $fresh['pass'][$employee->id.'|'.$next] ?? null,
            $fresh['holiday'][$employee->company_id.'|'.$date] ?? null,
            $fresh['ownHoliday'][$employee->id.'|'.$date] ?? null,
            $fresh['roster'][$employee->id.'|'.$date] ?? null,
            $fresh['rule'][$employee->company_id] ?? null,
            $fresh['hours'][$employee->id] ?? null,
            $fresh['departmentHours'][$employee->department_id] ?? null,
            $fresh['span'][$employee->id] ?? null,
            $fresh['calendar'][$employee->company_id] ?? null,
        ];
        foreach ($checks as $candidate) {
            if ($this->newerThan($at, $candidate)) {
                return false;
            }
        }

        foreach ($fresh['leave']->get($employee->id, collect()) as $leave) {
            $start = $leave->starts_on instanceof CarbonInterface ? $leave->starts_on->toDateString() : (string) $leave->starts_on;
            $end = $leave->ends_on instanceof CarbonInterface ? $leave->ends_on->toDateString() : (string) $leave->ends_on;
            if ($date >= $start && $date <= $end && $this->newerThan($at, $leave->updated_at)) {
                return false;
            }
        }

        return true;
    }

    private function newerThan(CarbonInterface $dayAt, mixed $candidate): bool
    {
        if ($candidate === null || $candidate === '') {
            return false;
        }
        $at = $candidate instanceof CarbonInterface ? $candidate : Carbon::parse($candidate);

        return $at->greaterThan($dayAt);
    }

    public function rebuild(Employee $employee, Carbon $date): void
    {
        $this->applyDay($employee, $date);
    }

    /**
     * Rebuild the sessions of one date from the punches that already exist, then recalculate it.
     * Punches are never deleted. Hand-typed clocks stay. An empty Calculate absent unlocks.
     * If the day before is still open, that day is rebuilt first so a late OUT can close it.
     */
    public function rebuildDay(Employee $employee, Carbon $date, bool $syncTerminal = false): void
    {
        $this->applyPunchDay($employee, $date->copy()->timezone('Asia/Kolkata')->startOfDay(), $syncTerminal);
    }

    /**
     * Rebuild stuck attendance for many people: empty Calculate manuals with punches,
     * punch days with no session, and a same-day open ghost after a closed session.
     *
     * @param  Collection<int, int|string>|array<int, int|string>  $employeeIds
     * @return int number of employee-date rebuilds attempted
     */
    public function healStuckDays($employeeIds, CarbonInterface $from, CarbonInterface $to): int
    {
        $ids = collect($employeeIds)->map(fn ($id) => (int) $id)->unique()->filter()->values();
        if ($ids->isEmpty()) {
            return 0;
        }

        $fromDay = Carbon::parse($from)->timezone('Asia/Kolkata')->startOfDay();
        $toDay = Carbon::parse($to)->timezone('Asia/Kolkata')->startOfDay();
        if ($toDay->lessThan($fromDay)) {
            return 0;
        }

        $jobs = [];

        AttendanceDay::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', '>=', $fromDay->toDateString())
            ->whereDate('work_date', '<=', $toDay->toDateString())
            ->where('source', 'manual')
            ->where('in_edited', false)
            ->where('out_edited', false)
            ->where(function ($query): void {
                $query->whereNull('punch_in')->orWhere('punch_in', '');
            })
            ->where(function ($query): void {
                $query->whereNull('punch_out')->orWhere('punch_out', '');
            })
            ->get(['employee_id', 'work_date'])
            ->each(function (AttendanceDay $day) use (&$jobs): void {
                $start = $day->work_date->copy()->timezone('Asia/Kolkata')->startOfDay();
                $hasPunch = AttendancePunch::query()
                    ->where('employee_id', $day->employee_id)
                    ->whereNull('gate_pass_id')
                    ->where('punched_at', '>=', $start)
                    ->where('punched_at', '<', $start->copy()->addDay())
                    ->exists();
                if (! $hasPunch) {
                    return;
                }
                $key = $day->employee_id.'|'.$start->toDateString();
                $jobs[$key] = [(int) $day->employee_id, $start->toDateString()];
            });

        $punchDays = DB::table('attendance_punches')
            ->selectRaw('employee_id, DATE(punched_at) as work_date')
            ->whereIn('employee_id', $ids->all())
            ->whereNull('gate_pass_id')
            ->where('direction', 'in')
            ->where('punched_at', '>=', $fromDay->toDateTimeString())
            ->where('punched_at', '<', $toDay->copy()->addDay()->toDateTimeString())
            ->groupByRaw('employee_id, DATE(punched_at)')
            ->get();

        foreach ($punchDays as $row) {
            $date = (string) $row->work_date;
            $hasSession = AttendanceSession::query()
                ->where('employee_id', $row->employee_id)
                ->whereDate('work_date', $date)
                ->exists();
            if ($hasSession) {
                continue;
            }
            $key = $row->employee_id.'|'.$date;
            $jobs[$key] = [(int) $row->employee_id, $date];
        }

        $flipped = DB::table('attendance_punches as punches')
            ->join('devices', 'devices.id', '=', 'punches.device_id')
            ->whereIn('punches.employee_id', $ids->all())
            ->whereNull('punches.gate_pass_id')
            ->where('punches.punched_at', '>=', $fromDay->toDateTimeString())
            ->where('punches.punched_at', '<', $toDay->copy()->addDay()->toDateTimeString())
            ->where(function ($query): void {
                $query->where(function ($in): void {
                    $in->where('devices.punch_role', 'in')->where('punches.direction', '!=', 'in');
                })->orWhere(function ($out): void {
                    $out->where('devices.punch_role', 'out')->where('punches.direction', '!=', 'out');
                });
            })
            ->selectRaw('punches.employee_id, DATE(punches.punched_at) as work_date')
            ->groupByRaw('punches.employee_id, DATE(punches.punched_at)')
            ->get();

        foreach ($flipped as $row) {
            $date = (string) $row->work_date;
            $key = $row->employee_id.'|'.$date;
            $jobs[$key] = [(int) $row->employee_id, $date];
        }

        AttendanceSession::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', '>=', $fromDay->toDateString())
            ->whereDate('work_date', '<=', $toDay->toDateString())
            ->whereNull('out_at')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('attendance_sessions as closed')
                    ->whereColumn('closed.employee_id', 'attendance_sessions.employee_id')
                    ->whereColumn('closed.work_date', 'attendance_sessions.work_date')
                    ->whereNotNull('closed.out_at')
                    ->whereColumn('closed.in_at', '<', 'attendance_sessions.in_at');
            })
            ->get(['employee_id', 'work_date'])
            ->each(function (AttendanceSession $row) use (&$jobs): void {
                $key = $row->employee_id.'|'.$row->work_date->toDateString();
                $jobs[$key] = [(int) $row->employee_id, $row->work_date->toDateString()];
            });

        AttendanceSession::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', '>=', $fromDay->toDateString())
            ->whereDate('work_date', '<=', $toDay->toDateString())
            ->whereNull('out_at')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('gate_passes')
                    ->whereColumn('gate_passes.employee_id', 'attendance_sessions.employee_id')
                    ->whereColumn('gate_passes.date', 'attendance_sessions.work_date')
                    ->where('gate_passes.is_early_leave', true)
                    ->whereIn('gate_passes.status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
                    ->whereNotNull('gate_passes.out_at')
                    ->whereNull('gate_passes.in_at');
            })
            ->get(['employee_id', 'work_date'])
            ->each(function (AttendanceSession $row) use (&$jobs): void {
                $key = $row->employee_id.'|'.$row->work_date->toDateString();
                $jobs[$key] = [(int) $row->employee_id, $row->work_date->toDateString()];
            });

        $latestOutByDay = DB::table('attendance_punches')
            ->selectRaw("employee_id, DATE(punched_at) as work_date, MAX(CASE WHEN direction = 'out' THEN punched_at END) as max_out_at, MAX(CASE WHEN direction = 'in' THEN punched_at END) as max_in_at")
            ->whereIn('employee_id', $ids->all())
            ->whereNull('gate_pass_id')
            ->where('punched_at', '>=', $fromDay->toDateTimeString())
            ->where('punched_at', '<', $toDay->copy()->addDay()->toDateTimeString())
            ->groupByRaw('employee_id, DATE(punched_at)')
            ->get();

        if ($latestOutByDay->isNotEmpty()) {
            $deviceSessions = AttendanceSession::query()
                ->whereIn('employee_id', $ids)
                ->whereDate('work_date', '>=', $fromDay->toDateString())
                ->whereDate('work_date', '<=', $toDay->toDateString())
                ->where('source', 'device')
                ->whereNotNull('out_at')
                ->orderBy('in_at')
                ->get(['employee_id', 'work_date', 'out_at'])
                ->groupBy(fn (AttendanceSession $row) => $row->employee_id.'|'.$row->work_date->toDateString());

            foreach ($latestOutByDay as $row) {
                if (! $row->max_out_at) {
                    continue;
                }
                $key = $row->employee_id.'|'.$row->work_date;
                $daySessions = $deviceSessions->get($key);
                if (! $daySessions || $daySessions->isEmpty()) {
                    continue;
                }
                $lastSession = $daySessions->last();
                if (! $lastSession?->out_at) {
                    continue;
                }
                $lastOutTs = $lastSession->out_at->getTimestamp();
                $maxOutTs = Carbon::parse($row->max_out_at, 'Asia/Kolkata')->getTimestamp();
                if (($maxOutTs - $lastOutTs) < self::SAME_VISIT_SECONDS) {
                    continue;
                }
                if ($row->max_in_at && Carbon::parse($row->max_in_at, 'Asia/Kolkata')->getTimestamp() > $lastOutTs) {
                    continue;
                }
                $jobs[$key] = [(int) $row->employee_id, (string) $row->work_date];
            }
        }

        if ($jobs === []) {
            return 0;
        }

        $people = Employee::query()->whereIn('id', collect($jobs)->map(fn ($job) => $job[0])->unique()->all())->get()->keyBy('id');
        $done = 0;
        foreach ($jobs as [$employeeId, $workDate]) {
            $employee = $people->get($employeeId);
            if (! $employee) {
                continue;
            }
            try {
                $this->rebuildDay($employee, Carbon::parse($workDate, 'Asia/Kolkata')->startOfDay());
                $done++;
            } catch (\Throwable) {
                // Register still shows the punches already stored.
            }
        }

        return $done;
    }

    private function applyPunchDay(Employee $employee, Carbon $start, bool $syncTerminal = true): void
    {
        $before = $start->copy()->subDay();
        $open = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $before->toDateString())
            ->whereNotNull('punch_in')
            ->where(function ($query): void {
                $query->whereNull('punch_out')
                    ->orWhere('punch_in', '>=', '17:00:00');
            })
            ->exists();
        if ($open) {
            $this->applyDay($employee, $before, $syncTerminal);
        }
        $this->applyDay($employee, $start, $syncTerminal);
    }

    private function applyDay($employee, Carbon $date, bool $syncTerminal = true): void
    {
        $start = $date->copy()->timezone('Asia/Kolkata')->startOfDay();
        $kept = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $start->toDateString())
            ->first();
        // Hand-typed times stay. An empty Calculate "manual" absent must not block later punches.
        if ($kept?->source === 'manual' && $this->manualClocksLocked($kept)) {
            $this->calculator->recalculate($employee, $date);
            if ($syncTerminal) {
                $this->syncFace($employee);
            }

            return;
        }
        // Pair the punches into IN to OUT sessions. Each session counts on the date of its IN.
        $sessions = app(AttendanceSessions::class)->rebuild($employee, $start);
        $clocks = app(AttendanceSessions::class)->dayClocks($sessions);
        $day = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $start->toDateString())
            ->first() ?? new AttendanceDay([
                'employee_id' => $employee->id,
                'work_date' => $start->toDateString(),
            ]);
        $day->fill([
            'punch_in' => $clocks['in'],
            'punch_out' => $clocks['out'],
            'source' => 'device',
            'in_edited' => false,
            'out_edited' => false,
            'status' => $day->status ?: 'absent',
        ])->save();
        $this->calculator->recalculate($employee, $date);
        if ($syncTerminal) {
            $this->syncFace($employee);
        }
    }

    private function syncFace($employee): void
    {
        // Attendance page repair stays off the terminal. The live IN push and
        // the minute pull write OUT in that same punch save.
        if (! app()->runningInConsole()
            && ! request()->is('hikvision-events/*')
            && ! request()->is('device-events')) {
            return;
        }

        try {
            app(\App\Services\GatePass\OutDoorAuthorizationService::class)
                ->syncEmployee($employee, true, 'realtime');
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    private function storeSelfie(Device $device): bool
    {
        if (! $device->company_id) {
            return true;
        }

        $rule = AttendanceRule::query()->where('company_id', $device->company_id)->first();

        return $rule === null || $rule->store_selfie;
    }

    private function direction(string $type): string
    {
        return in_array(strtolower($type), ['exit', 'out'], true) ? 'out' : 'in';
    }

    /**
     * True when HR has typed clocks or marked an edit. Empty absent rows are not locked.
     */
    private function manualClocksLocked(AttendanceDay $day): bool
    {
        if ($day->in_edited || $day->out_edited) {
            return true;
        }

        $in = $day->punch_in;
        $out = $day->punch_out;

        return ($in !== null && $in !== '') || ($out !== null && $out !== '');
    }
}
