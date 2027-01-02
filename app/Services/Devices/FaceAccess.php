<?php

namespace App\Services\Devices;

use App\Models\AttendanceDay;
use App\Models\CompanySetting;
use App\Models\Device;
use App\Models\Employee;
use App\Models\GatePass;
use App\Models\OutDoorSyncFailure;
use App\Services\Employees\InactivePunchBlocker;
use App\Services\Operations\GatePassAccess;
use App\Services\Operations\WorkHourResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class FaceAccess
{
    /** @var list<int> */
    private array $outRewriteIds = [];

    public function __construct(
        private readonly WorkHourResolver $hours,
        private readonly GatePassAccess $passes,
        private readonly EmployeePush $push,
        private readonly HikvisionEvents $events,
    ) {}

    /**
     * After an IN, this person is a blocklist user on the out terminal until an
     * approved gate pass covers the moment or the saved minutes before the
     * shift end (and any time after that end). They are a normal user again then.
     */
    public function allowsFace(Employee $employee, Carbon $at, bool $ignorePause = false): bool
    {
        if ($employee->is_blocked || $employee->out_door_forced) {
            return false;
        }
        if (! $ignorePause && $this->outLockPaused($employee)) {
            return true;
        }

        $at = $at->copy()->timezone('Asia/Kolkata');
        $workDate = $this->hours->workDateFor($employee, $at);
        $day = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $workDate->toDateString())
            ->first();
        // A missed OUT leaves yesterday open. That person is still inside, so
        // today's empty row must not treat them as free to leave.
        if (! $day || $day->punch_in === null || $day->punch_in === '') {
            $open = AttendanceDay::query()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', '<=', $workDate->toDateString())
                ->whereNotNull('punch_in')
                ->where('punch_in', '!=', '')
                ->whereNull('punch_out')
                ->orderByDesc('work_date')
                ->first();
            if ($open) {
                $day = $open;
                $workDate = Carbon::parse($open->work_date)->timezone('Asia/Kolkata')->startOfDay();
            }
        }
        if (! $day || $day->punch_in === null || $day->punch_in === '' || $day->punch_out) {
            return true;
        }
        if ($this->passes->authorized($employee, $at)) {
            return true;
        }

        return $this->passes->inShiftOutWindow($employee, $at, $workDate);
    }

    /**
     * Re-read this person's latest shift and write OUT only when the saved switch
     * no longer matches. A later shift save replaces the earlier window; nothing
     * is queued for the old end time.
     */
    public function refreshShiftDoor(Employee $employee, string $trigger = 'realtime'): void
    {
        $fresh = Employee::query()->with(['workHour', 'department.workHour'])->find($employee->id);
        if (! $fresh || $fresh->is_blocked) {
            return;
        }

        $this->syncNow($fresh, null, $trigger);
    }

    public function refreshDepartmentShiftDoors(int $departmentId): void
    {
        Employee::query()
            ->where('department_id', $departmentId)
            ->where('is_blocked', false)
            ->where(function ($query): void {
                $query->whereDoesntHave('workHour')
                    ->orWhereHas('workHour', fn ($hours) => $hours->where('uses_department', true));
            })
            ->orderBy('id')
            ->each(fn (Employee $employee) => $this->refreshShiftDoor($employee));
    }

    public function syncNow(Employee $employee, ?Carbon $at = null, string $trigger = 'realtime'): void
    {
        $this->forgetDoorState($employee);
        $this->sync($employee, $at, $trigger);
    }

    /**
     * @param  iterable<int, Employee|int>  $employees
     */
    public function syncPeople(iterable $employees): int
    {
        $count = 0;
        $failed = 0;
        foreach ($employees as $employee) {
            $person = $employee instanceof Employee
                ? $employee
                : Employee::query()->find($employee);
            if (! $person || $person->is_blocked) {
                continue;
            }
            try {
                $this->syncNow($person, null, 'scheduler');
                $count++;
                $failed = 0;
            } catch (\Throwable $exception) {
                report($exception);
                $failed++;
                if ($failed >= 5) {
                    break;
                }
            }
        }

        return $count;
    }

    public function sync(Employee $employee, ?Carbon $at = null, string $trigger = 'scheduler'): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $lock = Cache::lock('out-door-sync.'.$employee->id, 40);
        $lock->block(15, function () use ($employee, $at, $trigger): void {
            $this->writeOut($employee, $at, false, $trigger);
        });
    }

    private function writeOut(Employee $employee, ?Carbon $at = null, bool $retried = false, string $trigger = 'scheduler'): void
    {
        $revision = (int) Cache::get('out-door-rev.'.$employee->id, 0);
        $employee = $employee->fresh(['workHour', 'department.workHour']) ?? $employee;
        $allow = $this->allowsFace($employee, $at ?? now()->timezone('Asia/Kolkata'));
        $devices = $this->gateTerminals((int) $employee->company_id);
        $failed = null;
        $previous = $employee->out_door_closed ? 'closed' : 'open';
        $nextStatus = $allow ? 'open' : 'closed';

        foreach ($devices as $device) {
            $key = 'face-pic.'.$device->id.'.'.$employee->id;
            $seen = 'face-pic-seen.'.$device->id.'.'.$employee->id;
            $next = $allow ? '1' : '0';
            $cached = Cache::get($key);
            $confirmed = Cache::get($seen);
            // Skip only when the last terminal read agrees. A stale write cache
            // must not hide a door that never changed.
            if ($cached === $next && $confirmed === $next && $trigger !== 'realtime') {
                continue;
            }
            try {
                $this->pushOnce($employee, $device, $allow);
                Cache::put($key, $next, now()->addMinutes(10));
                Cache::put($seen, $next, now()->addMinutes(10));
                $this->clearFailure((int) $employee->id, (int) $device->id);
                OutDoorLog::write('OUT access updated', [
                    'employee_id' => $employee->id,
                    'device_id' => $device->id,
                    'gate_pass_id' => OutDoorLog::currentPassId((int) $employee->id),
                    'authorization_status' => $nextStatus,
                    'trigger_source' => $trigger,
                    'previous_access' => $previous,
                    'new_access' => $nextStatus,
                    'device_response' => 'ok',
                    'retry_status' => $retried ? 'revision-retry' : 'none',
                ]);
            } catch (\Throwable $exception) {
                OutDoorLog::write('OUT access failed', [
                    'employee_id' => $employee->id,
                    'device_id' => $device->id,
                    'gate_pass_id' => OutDoorLog::currentPassId((int) $employee->id),
                    'authorization_status' => $previous,
                    'trigger_source' => $trigger,
                    'previous_access' => $previous,
                    'new_access' => $previous,
                    'device_response' => 'failed',
                    'failure_reason' => $exception->getMessage(),
                    'retry_status' => 'queued',
                ]);
                $this->storeFailure($employee, $device, $trigger, $previous, $nextStatus, $exception->getMessage());
                $failed = $exception;
            }
        }

        if ($failed) {
            throw $failed;
        }

        $closed = ! $allow;
        if ((bool) $employee->out_door_closed !== $closed) {
            $employee->update(['out_door_closed' => $closed]);
        }

        if (! $retried && (int) Cache::get('out-door-rev.'.$employee->id, 0) !== $revision) {
            $this->writeOut($employee, $at, true, $trigger);
        }
    }

    private function pushOnce(Employee $employee, Device $device, bool $allow): void
    {
        try {
            $this->push->faceAccess($employee, $device, $allow);
        } catch (\Throwable $exception) {
            OutDoorLog::write('OUT access retry', [
                'employee_id' => $employee->id,
                'device_id' => $device->id,
                'gate_pass_id' => OutDoorLog::currentPassId((int) $employee->id),
                'trigger_source' => 'retry',
                'failure_reason' => $exception->getMessage(),
                'retry_status' => 'immediate',
            ]);
            $this->push->faceAccess($employee, $device, $allow);
        }
    }

    /**
     * Suspend blocks this person on the IN terminal only. SetUp keeps the face and the finger.
     */
    public function syncIn(Employee $employee): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $allow = ! $employee->in_suspended && ! $employee->is_blocked;
        foreach ($this->inTerminals((int) $employee->company_id) as $device) {
            $key = 'face-in.'.$device->id.'.'.$employee->id;
            $next = $allow ? '1' : '0';
            if (Cache::get($key) === $next) {
                continue;
            }
            $this->push->faceAccess($employee, $device, $allow);
            Cache::put($key, $next, now()->addMinutes(10));
        }
    }

    /**
     * The OUT attendance terminal is blocked after IN, and while Out Door Closed is on.
     * A gate terminal follows the same out rule. Suspend uses the IN terminal instead.
     *
     * @return \Illuminate\Support\Collection<int, Device>
     */
    public function gateTerminals(int $companyId): \Illuminate\Support\Collection
    {
        return Device::query()
            ->where('company_id', $companyId)
            ->get()
            ->filter(fn (Device $device) => $device->isHikvision() && ($device->isGate() || $device->punch_role === Device::ROLE_OUT))
            ->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Device>
     */
    public function inTerminals(int $companyId): \Illuminate\Support\Collection
    {
        return Device::query()
            ->where('company_id', $companyId)
            ->get()
            ->filter(fn (Device $device) => $device->isHikvision() && $device->punch_role === Device::ROLE_IN)
            ->values();
    }

    /**
     * Hand the door change to the office link. The web request does not wait on the terminal.
     */
    public function queueDoor(Employee $employee, bool $inDoor, bool $blocked): void
    {
        $code = trim((string) $employee->employee_code);
        $name = trim((string) $employee->full_name);
        if ($code === '' || $name === '') {
            return;
        }

        $devices = $inDoor
            ? $this->inTerminals((int) $employee->company_id)
            : $this->gateTerminals((int) $employee->company_id);
        foreach ($devices as $device) {
            $this->queueAccess($employee, $device, ! $blocked);
        }
    }

    /**
     * A blocked person stays IN suspended, OUT closed, and on the block list of
     * every terminal, including gate and in/out terminals.
     *
     * @return int terminals that did not answer
     */
    public function holdBlocked(Employee $employee): int
    {
        self::clearOutOpen($employee);
        $employee->fill(['in_suspended' => true, 'in_opened_at' => null, 'out_door_closed' => true, 'out_door_forced' => true]);
        if ($employee->isDirty()) {
            $employee->save();
        }

        $failed = 0;
        foreach ($this->allTerminals((int) $employee->company_id) as $device) {
            $key = 'face-block.'.$device->id.'.'.$employee->id;
            // A door that was read back as open again is closed again at once.
            $reopened = Cache::get('face-in.'.$device->id.'.'.$employee->id) === '1'
                || Cache::get('face-pic.'.$device->id.'.'.$employee->id) === '1';
            if (Cache::has($key) && ! $reopened) {
                continue;
            }
            try {
                $this->setOnTerminal($employee, $device, false);
                Cache::put($key, '0', now()->addHours(6));
                Cache::forget('face-in.'.$device->id.'.'.$employee->id);
                Cache::forget('face-pic.'.$device->id.'.'.$employee->id);
            } catch (\Throwable $exception) {
                OutDoorLog::write('Blocked employee hold failed', [
                    'employee_id' => $employee->id,
                    'device_id' => $device->id,
                    'trigger_source' => 'scheduler',
                    'failure_reason' => $exception->getMessage(),
                    'retry_status' => 'next-minute',
                ]);
                $failed++;
            }
        }

        return $failed;
    }

    /**
     * Put an unblocked person back. OUT and gate terminals follow the shift rule.
     *
     * @return int terminals that did not answer
     */
    public function release(Employee $employee): int
    {
        $shift = $this->allowsFace($employee, now()->timezone('Asia/Kolkata'));
        $gates = $this->gateTerminals((int) $employee->company_id)->pluck('id')->all();
        $this->forgetDoorState($employee);
        if ($shift) {
            self::holdOutOpen($employee);
        } else {
            self::clearOutOpen($employee);
        }

        $failed = 0;
        foreach ($this->allTerminals((int) $employee->company_id) as $device) {
            $isGate = in_array($device->id, $gates, true);
            $enable = $isGate ? $shift : true;
            try {
                $this->setOnTerminal($employee, $device, $enable);
                if ($isGate) {
                    $this->clearFailure((int) $employee->id, (int) $device->id);
                }
            } catch (\Throwable $exception) {
                if ($isGate) {
                    $this->storeFailure($employee, $device, 'unblock', 'closed', $shift ? 'open' : 'closed', $exception->getMessage());
                }
                $failed++;
            }
        }
        if (! $shift) {
            $employee->update(['out_door_closed' => true]);
        }

        return $failed;
    }

    public static function holdOutOpen(Employee $employee): void
    {
        $companyId = (int) $employee->company_id;
        if ($companyId < 1 || ! $employee->id) {
            return;
        }

        $map = self::outOpenedIds($companyId);
        $map[(int) $employee->id] = now()->addMinutes(15)->timestamp;
        Cache::put('face-out-opened.'.$companyId, $map, now()->addMinutes(20));
    }

    public static function clearOutOpen(Employee $employee): void
    {
        $companyId = (int) $employee->company_id;
        if ($companyId < 1 || ! $employee->id) {
            return;
        }

        self::forgetOutOpenedIds($companyId, [(int) $employee->id]);
    }

    public function forgetDoorState(Employee $employee): void
    {
        foreach ($this->allTerminals((int) $employee->company_id) as $device) {
            foreach (['face-block.', 'face-in.', 'face-pic.', 'face-pic-seen.'] as $prefix) {
                Cache::forget($prefix.$device->id.'.'.$employee->id);
            }
        }
    }

    /**
     * @return \Illuminate\Support\Collection<int, Device>
     */
    private function allTerminals(int $companyId): \Illuminate\Support\Collection
    {
        return Device::query()
            ->where('company_id', $companyId)
            ->get()
            ->filter(fn (Device $device) => $device->isHikvision())
            ->values();
    }

    /** Direct when this server reaches the terminal, else left for the office link without waiting. */
    private function setOnTerminal(Employee $employee, Device $device, bool $enabled): void
    {
        if (app(HikvisionEnroll::class)->reachable($device)) {
            $this->push->faceAccess($employee, $device, $enabled);

            return;
        }
        $this->queueAccess($employee, $device, $enabled);
    }

    private function queueAccess(Employee $employee, Device $device, bool $enabled): void
    {
        $code = trim((string) $employee->employee_code);
        $name = trim((string) $employee->full_name);
        if ($code === '' || $name === '') {
            return;
        }

        app(HikvisionJobs::class)->push([
            'kind' => 'face-access',
            'employee_id' => $employee->id,
            'register_id' => $device->register_id,
            // Two terminals can share a register id; the address tells them apart.
            'host' => $device->terminalHost(),
            'code' => $code,
            'name' => $name,
            'enabled' => $enabled,
        ]);
    }

    public function syncOpen(): int
    {
        $now = now()->timezone('Asia/Kolkata');
        $retryIds = $this->retryIds();
        $ids = $this->doorSyncIds($now)->merge($retryIds)->unique()->values();
        $count = 0;
        $failed = 0;
        // One person the terminal refuses must not leave everyone after them locked.
        // Several in a row means the terminal is not answering, so wait for the next run.
        $syncOne = function (Employee $employee, bool $force = false) use (&$count, &$failed): bool {
            try {
                if ($force) {
                    $this->syncNow($employee, null, 'scheduler');
                } else {
                    $this->sync($employee, null, 'scheduler');
                }
                $count++;
                $failed = 0;
            } catch (\Throwable $exception) {
                report($exception);
                $failed++;
            }

            return $failed < 5;
        };
        // Open or close the due OUT people before the slow block-list read.
        if ($ids->isNotEmpty()) {
            Employee::query()->whereIn('id', $ids)->where('is_blocked', false)->orderBy('id')->each(
                fn (Employee $employee) => $syncOne($employee, true)
            );
        }

        $this->outRewriteIds = [];
        $this->reflectDevices();
        if ($this->outRewriteIds !== []) {
            Employee::query()
                ->whereIn('id', array_values(array_unique($this->outRewriteIds)))
                ->where('is_blocked', false)
                ->orderBy('id')
                ->each(fn (Employee $employee) => $syncOne($employee, true));
        }

        // Blocked people stay closed, after the due OUT writes for people still inside.
        Employee::query()->where('is_blocked', true)->orderBy('id')->each(function (Employee $employee): void {
            $this->holdBlocked($employee);
        });

        $heldIds = app(InactivePunchBlocker::class)->heldOpenIds(
            Employee::query()->whereNotNull('in_opened_at')->get()
        );
        if ($heldIds !== []) {
            Employee::query()->whereIn('id', $heldIds)->orderBy('id')->each(function (Employee $employee): void {
                if ($employee->in_suspended) {
                    $employee->update(['in_suspended' => false]);
                }
                $this->syncIn($employee);
            });
        }

        Employee::query()
            ->where('is_blocked', false)
            ->where('in_suspended', true)
            ->when($heldIds !== [], fn ($query) => $query->whereNotIn('id', $heldIds))
            ->orderBy('id')
            ->each(function (Employee $employee): void {
                $this->syncIn($employee);
            });

        return $count;
    }

    /**
     * People whose OUT door may need a write this minute:
     * a valid approved pass inside its Minutes-before-out window, a saved switch
     * that no longer matches the shift window or Pause OUT lock, or a lock
     * Super Admin turned back on.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    public function doorSyncIds(?Carbon $at = null): \Illuminate\Support\Collection
    {
        $at = ($at ?? now())->copy()->timezone('Asia/Kolkata');
        $ids = collect();

        GatePass::query()
            ->with('employee')
            ->where('status', GatePass::STATUS_APPROVED)
            ->where('expires_at', '>', $at)
            ->where('date', '>=', $at->copy()->subDay()->toDateString())
            ->orderBy('id')
            ->each(function (GatePass $pass) use ($at, $ids): void {
                if (! $pass->employee || ! $this->passes->authorized($pass->employee, $at)) {
                    return;
                }
                $allow = $this->allowsFace($pass->employee, $at);
                if (! $this->needsDoorWrite($pass->employee, $allow)) {
                    return;
                }
                $ids->push((int) $pass->employee_id);
            });

        $openDayIds = AttendanceDay::query()
            ->whereNotNull('punch_in')
            ->where('punch_in', '!=', '')
            ->whereNull('punch_out')
            ->pluck('employee_id');

        Employee::query()
            ->where('is_blocked', false)
            ->where(function ($query) use ($openDayIds): void {
                $query->whereIn('id', $openDayIds)
                    ->orWhere('out_door_closed', true)
                    ->orWhere('out_lock_enforced', true);
            })
            ->orderBy('id')
            ->each(function (Employee $employee) use ($at, $ids): void {
                $allow = $this->allowsFace($employee, $at);
                if (! $this->needsDoorWrite($employee, $allow)) {
                    return;
                }
                $ids->push((int) $employee->id);
            });

        return $ids->unique()->filter()->values();
    }

    public function needsDoorWrite(Employee $employee, bool $allow): bool
    {
        if ((bool) $employee->out_door_closed !== ! $allow) {
            return true;
        }

        $want = $allow ? '1' : '0';
        foreach ($this->gateTerminals((int) $employee->company_id) as $device) {
            $seen = Cache::get('face-pic-seen.'.$device->id.'.'.$employee->id);
            $cached = Cache::get('face-pic.'.$device->id.'.'.$employee->id);
            if ($seen !== null && (string) $seen !== $want) {
                return true;
            }
            if ($cached !== null && (string) $cached !== $want) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return \Illuminate\Support\Collection<int, int>
     */
    public function retryIds(): \Illuminate\Support\Collection
    {
        if (! Schema::hasTable('out_door_sync_failures')) {
            return collect();
        }

        return OutDoorSyncFailure::query()
            ->where(function ($query): void {
                $query->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now());
            })
            ->orderBy('id')
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    /**
     * Copy each door's block list onto the employee switches.
     * A person blocked on OUT while the shift would allow them stays closed.
     */
    public function reflectDevices(): int
    {
        if (app()->runningUnitTests()) {
            return 0;
        }

        $changed = 0;
        $companyIds = Device::query()->pluck('company_id')->unique()->filter();
        foreach ($companyIds as $companyId) {
            foreach ($this->inTerminals((int) $companyId) as $device) {
                $types = $this->readTypes($device);
                if ($types === null) {
                    continue;
                }
                $changed += $this->matchSwitches((int) $companyId, $types, 'in');
                $this->rememberDoor($device, $types, 'in');
            }
            foreach ($this->gateTerminals((int) $companyId) as $device) {
                if ($device->punch_role !== Device::ROLE_OUT) {
                    continue;
                }
                $types = $this->readTypes($device);
                if ($types === null) {
                    continue;
                }
                $changed += $this->matchSwitches((int) $companyId, $types, 'out');
                $this->rememberDoor($device, $types, 'out');
            }
        }

        return $changed;
    }

    /**
     * @param  array<string, string>  $types
     */
    public function matchSwitches(int $companyId, array $types, string $door): int
    {
        $changed = 0;
        $held = $door === 'in'
            ? array_flip(app(InactivePunchBlocker::class)->heldOpenIds(
                Employee::query()->where('company_id', $companyId)->whereNotNull('in_opened_at')->get()
            ))
            : [];
        $companyPaused = $door === 'out'
            && (bool) CompanySetting::query()->where('company_id', $companyId)->value('out_lock_paused');
        $heldOut = $door === 'out' ? self::outOpenedIds($companyId) : [];
        $pendingOpen = $door === 'out' && Schema::hasTable('out_door_sync_failures')
            ? array_flip(
                OutDoorSyncFailure::query()
                    ->where('desired_status', 'open')
                    ->pluck('employee_id')
                    ->map(fn ($id) => (int) $id)
                    ->all()
            )
            : [];
        $confirmedOpenIds = [];

        Employee::query()
            ->where('company_id', $companyId)
            ->where('is_blocked', false)
            ->orderBy('id')
            ->each(function (Employee $employee) use ($types, $door, $held, $companyPaused, $heldOut, $pendingOpen, &$confirmedOpenIds, &$changed): void {
                $code = trim((string) $employee->employee_code);
                if ($code === '' || ! array_key_exists($code, $types)) {
                    return;
                }
                $blocked = $types[$code] === 'blackList';
                if ($door === 'in') {
                    if (isset($held[$employee->id])) {
                        if ($employee->in_suspended) {
                            $employee->update(['in_suspended' => false]);
                            $changed++;
                        }

                        return;
                    }
                    if ((bool) $employee->in_suspended === $blocked) {
                        return;
                    }
                    $employee->update(['in_suspended' => $blocked]);
                    $changed++;

                    return;
                }

                // A block HRMS already holds is its own shift lock (or a saved hand close), not a new hand block.
                // Reading it back must not force it, or the out window and a gate pass could never open it.
                if ($blocked && $employee->out_door_closed) {
                    return;
                }

                $at = now()->timezone('Asia/Kolkata');
                $pausedForPerson = $companyPaused && ! (bool) $employee->out_lock_enforced;
                $openExpected = isset($heldOut[$employee->id]) || isset($pendingOpen[$employee->id]);

                // Pause OUT lock, a recent unblock/open still waiting to reach the terminal, or any
                // allow outside the shift window must rewrite the terminal rather than locking HRMS.
                // A block made on the terminal while open under the regular shift window stays closed.
                if ($blocked
                    && ! $employee->out_door_forced
                    && $this->allowsFace($employee, $at)
                    && ($pausedForPerson || $openExpected || ! $this->scheduleAllows($employee, $at))) {
                    $this->outRewriteIds[] = (int) $employee->id;

                    return;
                }

                if (! $blocked && isset($heldOut[$employee->id])) {
                    $confirmedOpenIds[] = (int) $employee->id;
                }

                $forced = $blocked && $this->scheduleAllows($employee, $at);
                $updates = [];
                if ((bool) $employee->out_door_forced !== $forced) {
                    $updates['out_door_forced'] = $forced;
                }
                if ((bool) $employee->out_door_closed !== $blocked) {
                    $updates['out_door_closed'] = $blocked;
                }
                if ($updates === []) {
                    return;
                }
                $employee->update($updates);
                $changed++;
            });

        if ($confirmedOpenIds !== []) {
            self::forgetOutOpenedIds($companyId, $confirmedOpenIds);
        }

        return $changed;
    }

    /**
     * @return array<int, int>
     */
    private static function outOpenedIds(int $companyId): array
    {
        $raw = Cache::get('face-out-opened.'.$companyId, []);
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $now = now()->timestamp;
        $active = [];
        foreach ($raw as $id => $expiresAt) {
            $employeeId = (int) $id;
            $expiry = (int) $expiresAt;
            if ($employeeId > 0 && $expiry > $now) {
                $active[$employeeId] = $expiry;
            }
        }

        return $active;
    }

    /**
     * @param  list<int>  $employeeIds
     */
    private static function forgetOutOpenedIds(int $companyId, array $employeeIds): void
    {
        $map = self::outOpenedIds($companyId);
        if ($map === []) {
            return;
        }

        foreach ($employeeIds as $id) {
            unset($map[(int) $id]);
        }

        if ($map === []) {
            Cache::forget('face-out-opened.'.$companyId);

            return;
        }

        Cache::put('face-out-opened.'.$companyId, $map, now()->addMinutes(20));
    }

    /**
     * @return array<string, string>|null
     */
    private function readTypes(Device $device): ?array
    {
        $lock = Cache::lock('out-door-device-read.'.$device->id, 90);
        if (! $lock->get()) {
            OutDoorLog::write('OUT block list read skipped', [
                'device_id' => $device->id,
                'trigger_source' => 'scheduler',
                'failure_reason' => 'Another OUT block-list read is still running.',
                'retry_status' => 'next-minute',
            ]);

            return null;
        }

        try {
            try {
                return $this->events->userTypes(
                    $device->terminalHost(),
                    $device->terminalUsername(),
                    $device->terminalPassword(),
                );
            } catch (\Throwable $first) {
                usleep(800000);
                try {
                    return $this->events->userTypes(
                        $device->terminalHost(),
                        $device->terminalUsername(),
                        $device->terminalPassword(),
                    );
                } catch (\Throwable $exception) {
                    OutDoorLog::write('OUT block list read failed', [
                        'device_id' => $device->id,
                        'trigger_source' => 'scheduler',
                        'device_response' => 'failed',
                        'failure_reason' => $exception->getMessage(),
                        'retry_status' => 'next-minute',
                    ]);

                    return null;
                }
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, string>  $types
     */
    private function rememberDoor(Device $device, array $types, string $door): void
    {
        $codes = Employee::query()
            ->where('company_id', $device->company_id)
            ->pluck('id', 'employee_code');
        foreach ($types as $code => $type) {
            $id = $codes[$code] ?? null;
            if (! $id) {
                continue;
            }
            $prefix = $door === 'in' ? 'face-in.' : 'face-pic.';
            $value = $type === 'blackList' ? '0' : '1';
            Cache::put($prefix.$device->id.'.'.$id, $value, now()->addMinutes(10));
            if ($door === 'out') {
                Cache::put('face-pic-seen.'.$device->id.'.'.$id, $value, now()->addMinutes(10));
            }
            Cache::put('faces.reflect-at', now()->timestamp, now()->addMinutes(10));
        }
    }

    private function scheduleAllows(Employee $employee, Carbon $at): bool
    {
        $forced = (bool) $employee->out_door_forced;
        if ($forced) {
            $employee->out_door_forced = false;
        }
        $allow = $this->allowsFace($employee, $at, true);
        if ($forced) {
            $employee->out_door_forced = true;
        }

        return $allow;
    }

    private function outLockPaused(Employee $employee): bool
    {
        $paused = (bool) CompanySetting::query()
            ->where('company_id', $employee->company_id)
            ->value('out_lock_paused');
        if (! $paused) {
            return false;
        }

        return ! (bool) $employee->out_lock_enforced;
    }

    private function storeFailure(Employee $employee, Device $device, string $trigger, string $previous, string $desired, string $reason): void
    {
        if (! Schema::hasTable('out_door_sync_failures')) {
            return;
        }

        $row = OutDoorSyncFailure::query()->firstOrNew([
            'employee_id' => $employee->id,
            'device_id' => $device->id,
        ]);
        $row->fill([
            'gate_pass_id' => OutDoorLog::currentPassId((int) $employee->id),
            'trigger_source' => $trigger,
            'previous_status' => $previous,
            'desired_status' => $desired,
            'attempts' => $row->exists ? ((int) $row->attempts + 1) : 1,
            'failure_reason' => $reason,
            'next_retry_at' => now()->addMinute(),
        ])->save();
    }

    private function clearFailure(int $employeeId, int $deviceId): void
    {
        if (! Schema::hasTable('out_door_sync_failures')) {
            return;
        }

        OutDoorSyncFailure::query()
            ->where('employee_id', $employeeId)
            ->where(function ($query) use ($deviceId): void {
                $query->where('device_id', $deviceId)->orWhereNull('device_id');
            })
            ->delete();
    }
}
