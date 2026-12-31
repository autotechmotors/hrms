<?php

namespace App\Services\Devices;

use App\Models\AttendanceDay;
use App\Models\CompanySetting;
use App\Models\Device;
use App\Models\Employee;
use App\Models\GatePass;
use App\Services\Employees\InactivePunchBlocker;
use App\Services\Operations\GatePassAccess;
use App\Services\Operations\WorkHourResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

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
    public function refreshShiftDoor(Employee $employee): void
    {
        $fresh = Employee::query()->with(['workHour', 'department.workHour'])->find($employee->id);
        if (! $fresh || $fresh->is_blocked) {
            return;
        }

        $allow = $this->allowsFace($fresh, now()->timezone('Asia/Kolkata'));
        if ((bool) $fresh->out_door_closed === ! $allow) {
            $this->sync($fresh);

            return;
        }

        $this->syncNow($fresh);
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

    public function syncNow(Employee $employee, ?Carbon $at = null): void
    {
        $this->forgetDoorState($employee);
        $this->sync($employee, $at);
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
                $this->syncNow($person);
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

    public function sync(Employee $employee, ?Carbon $at = null): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $lock = Cache::lock('out-door-sync.'.$employee->id, 40);
        $lock->block(15, function () use ($employee, $at): void {
            $this->writeOut($employee, $at);
        });
    }

    private function writeOut(Employee $employee, ?Carbon $at = null, bool $retried = false): void
    {
        $revision = (int) Cache::get('out-door-rev.'.$employee->id, 0);
        $employee = $employee->fresh(['workHour', 'department.workHour']) ?? $employee;
        $allow = $this->allowsFace($employee, $at ?? now()->timezone('Asia/Kolkata'));
        $devices = $this->gateTerminals((int) $employee->company_id);
        $failed = null;

        foreach ($devices as $device) {
            $key = 'face-pic.'.$device->id.'.'.$employee->id;
            $next = $allow ? '1' : '0';
            if (Cache::get($key) === $next) {
                continue;
            }
            try {
                $this->push->faceAccess($employee, $device, $allow);
                Cache::put($key, $next, now()->addDays(2));
                Log::info('OUT access updated', [
                    'employee_id' => $employee->id,
                    'employee_code' => $employee->employee_code,
                    'device_id' => $device->id,
                    'enabled' => $allow,
                ]);
            } catch (\Throwable $exception) {
                Log::warning('OUT access failed', [
                    'employee_id' => $employee->id,
                    'employee_code' => $employee->employee_code,
                    'device_id' => $device->id,
                    'enabled' => $allow,
                    'error' => $exception->getMessage(),
                ]);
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
            $this->writeOut($employee, $at, true);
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
            Cache::put($key, $next, now()->addDays(2));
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
            } catch (\Throwable) {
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
        $failed = 0;
        foreach ($this->allTerminals((int) $employee->company_id) as $device) {
            try {
                $this->setOnTerminal($employee, $device, in_array($device->id, $gates, true) ? $shift : true);
            } catch (\Throwable) {
                $failed++;
            }
        }
        if (! $shift) {
            $employee->update(['out_door_closed' => true]);
        }

        return $failed;
    }

    public function forgetDoorState(Employee $employee): void
    {
        foreach ($this->allTerminals((int) $employee->company_id) as $device) {
            foreach (['face-block.', 'face-in.', 'face-pic.'] as $prefix) {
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
        // Also closes anyone who was blocked before block and doors were joined.
        Employee::query()->where('is_blocked', true)->orderBy('id')->each(function (Employee $employee): void {
            $this->holdBlocked($employee);
        });
        $now = now()->timezone('Asia/Kolkata');
        $ids = $this->doorSyncIds($now);
        $count = 0;
        $failed = 0;
        // One person the terminal refuses must not leave everyone after them locked.
        // Several in a row means the terminal is not answering, so wait for the next run.
        $syncOne = function (Employee $employee, bool $force = false) use (&$count, &$failed): bool {
            try {
                if ($force) {
                    $this->syncNow($employee);
                } else {
                    $this->sync($employee);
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
            Employee::query()->whereIn('id', $ids)->where('is_blocked', false)->orderBy('id')->each($syncOne);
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
                if ((bool) $pass->employee->out_door_closed === ! $allow) {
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
                if ((bool) $employee->out_door_closed === ! $allow) {
                    return;
                }
                $ids->push((int) $employee->id);
            });

        return $ids->unique()->filter()->values();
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
        Employee::query()
            ->where('company_id', $companyId)
            ->where('is_blocked', false)
            ->orderBy('id')
            ->each(function (Employee $employee) use ($types, $door, $held, &$changed): void {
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
                // Pause OUT lock, or any other allow that is not the shift window itself,
                // can leave the terminal blocked while HRMS already shows OUT open.
                // Rewrite that person. A block made while the shift window allows exit stays a hand close.
                if ($blocked
                    && ! $employee->out_door_forced
                    && $this->allowsFace($employee, $at)
                    && ! $this->scheduleAllows($employee, $at)) {
                    $this->outRewriteIds[] = (int) $employee->id;

                    return;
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

        return $changed;
    }

    /**
     * @return array<string, string>|null
     */
    private function readTypes(Device $device): ?array
    {
        try {
            return $this->events->userTypes(
                $device->terminalHost(),
                $device->terminalUsername(),
                $device->terminalPassword(),
            );
        } catch (\Throwable) {
            return null;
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
            Cache::put($prefix.$device->id.'.'.$id, $type === 'blackList' ? '0' : '1', now()->addDays(2));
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
}
