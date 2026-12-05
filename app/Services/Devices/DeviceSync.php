<?php

namespace App\Services\Devices;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendancePunchSkip;
use App\Models\AttendanceRule;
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
    public function receive(Device $device, array $data, string $seq, ?string $image): array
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

        $saved = $this->importEventFile($device, $data, $seq, true, $image);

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
    private function importEventFile(Device $device, array $data, string $seq, bool $knownOnly = false, ?string $image = null): int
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
            if (AttendancePunchSkip::query()->where('external_key', $key)->exists()) {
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
                $this->applyDay($employee, $at->copy()->startOfDay());
                if (! $knownOnly) {
                    app(PunchForward::class)->send($device, $event, $seq, $image);
                }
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
        $clusters = [];
        foreach ($punches as $punch) {
            $at = $punch->punched_at->copy()->timezone('Asia/Kolkata');
            $last = count($clusters) - 1;
            $previous = $last >= 0 ? $clusters[$last]['punches'][0] : null;
            $sameVisit = $previous instanceof AttendancePunch
                && ($at->getTimestamp() - $clusters[$last]['end']->getTimestamp()) < self::SAME_VISIT_SECONDS
                && (int) ($previous->gate_pass_id ?? 0) === (int) ($punch->gate_pass_id ?? 0)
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

    private function applyDay($employee, Carbon $date): void
    {
        $start = $date->copy()->timezone('Asia/Kolkata')->startOfDay();
        $kept = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $start->toDateString())
            ->first();
        if ($kept?->source === 'manual') {
            $this->calculator->recalculate($employee, $date);
            $this->syncFace($employee);

            return;
        }
        $span = $this->hours->attendanceSpan($employee, $start);
        $punches = AttendancePunch::query()
            ->with('device:id,punch_role')
            ->select(['id', 'employee_id', 'device_id', 'punched_at', 'direction', 'gate_pass_id'])
            ->where('employee_id', $employee->id)
            ->whereNull('gate_pass_id')
            ->where('punched_at', '>=', $span['from'])
            ->where('punched_at', '<', $span['to'])
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get();
        $previous = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $start->copy()->subDay()->toDateString())
            ->first();
        if ($previous?->punch_out) {
            $window = $this->hours->windowFor($employee, $start);
            $opens = $start->copy()->setTimeFromTimeString($this->hours->clock($window['start'], '09:00').':00');
            $needle = Carbon::parse($previous->punch_out)->format('H:i');
            $punches = $punches->reject(function (AttendancePunch $punch) use ($opens, $needle): bool {
                $at = $punch->punched_at->copy()->timezone('Asia/Kolkata');

                return $at->lt($opens) && $at->format('H:i') === $needle;
            })->values();
        }
        $clusters = $this->clusters($punches);
        $access = app(GatePassAccess::class);
        $in = null;
        $out = null;
        $waitingForOut = false;

        foreach ($clusters as $cluster) {
            $at = $cluster['start'];
            $punches = collect($cluster['punches']);
            $roles = $punches->map(fn (AttendancePunch $punch) => $punch->device?->punch_role);
            $onlyIn = $roles->isNotEmpty() && $roles->every(fn ($role) => $role === Device::ROLE_IN);
            $onlyOut = $roles->isNotEmpty() && $roles->every(fn ($role) => $role === Device::ROLE_OUT);
            if ($onlyIn) {
                foreach ($punches as $punch) {
                    if ($punch->direction !== 'in') {
                        $punch->update(['direction' => 'in']);
                    }
                }
                if ($in === null) {
                    $in = $at;
                }
                $waitingForOut = true;

                continue;
            }
            if ($onlyOut) {
                if ($waitingForOut) {
                    foreach ($punches as $punch) {
                        if ($punch->direction !== 'out') {
                            $punch->update(['direction' => 'out']);
                        }
                    }
                    $out = $at;
                    $waitingForOut = false;
                }

                continue;
            }
            $asOut = $waitingForOut && $access->inShiftOutWindow($employee, $at, $start);
            foreach ($punches as $punch) {
                $direction = $asOut ? 'out' : 'in';
                if ($punch->direction !== $direction) {
                    $punch->update(['direction' => $direction]);
                }
            }
            if ($asOut) {
                $out = $at;
                $waitingForOut = false;

                continue;
            }
            if ($in === null) {
                $in = $at;
            }
            $waitingForOut = true;
        }
        if ($out === null && $in !== null) {
            $next = $start->copy()->addDay();
            $nextWindow = $this->hours->windowFor($employee, $next);
            $nextStart = $next->copy()->setTimeFromTimeString($this->hours->clock($nextWindow['start'], '09:00').':00');
            if ($nextStart->greaterThan($span['to'])) {
                $candidate = AttendancePunch::query()
                    ->with('device:id,punch_role')
                    ->where('employee_id', $employee->id)
                    ->whereNull('gate_pass_id')
                    ->where('punched_at', '>=', $span['to'])
                    ->where('punched_at', '<', $nextStart)
                    ->orderBy('punched_at')
                    ->orderBy('id')
                    ->first();
                if ($candidate && $candidate->device?->punch_role !== Device::ROLE_IN && $access->inShiftOutWindow($employee, $candidate->punched_at->copy()->timezone('Asia/Kolkata'), $start)) {
                    $out = $candidate->punched_at->copy()->timezone('Asia/Kolkata');
                    if ($candidate->direction !== 'out') {
                        $candidate->update(['direction' => 'out']);
                    }
                }
            }
        }
        $day = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $start->toDateString())
            ->first() ?? new AttendanceDay([
                'employee_id' => $employee->id,
                'work_date' => $start->toDateString(),
            ]);
        $day->fill([
            'punch_in' => $in?->format('H:i:s'),
            'punch_out' => $out?->format('H:i:s'),
            'source' => 'device',
            'status' => $day->status ?: 'absent',
        ])->save();
        $this->calculator->recalculate($employee, $date);
        $this->syncFace($employee);
    }

    private function syncFace($employee): void
    {
        if (! app()->runningInConsole()) {
            return;
        }

        try {
            app(FaceAccess::class)->sync($employee);
        } catch (\Throwable) {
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
}
