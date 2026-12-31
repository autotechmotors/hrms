<?php

namespace App\Services\GatePass;

use App\Events\OutDoorAuthorizationRequested;
use App\Listeners\SyncOutDoorAuthorization;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Services\Devices\FaceAccess;
use App\Services\Operations\GatePassAccess;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class OutDoorAuthorizationService
{
    public function __construct(
        private readonly FaceAccess $faces,
        private readonly GatePassAccess $passes,
    ) {}

    public function allows(Employee $employee, ?Carbon $at = null): bool
    {
        return $this->faces->allowsFace($employee, ($at ?? now())->copy()->timezone('Asia/Kolkata'));
    }

    public function opensAtForShift(Employee $employee, ?Carbon $at = null): ?Carbon
    {
        $at = ($at ?? now())->copy()->timezone('Asia/Kolkata');
        $workDate = app(\App\Services\Operations\WorkHourResolver::class)->workDateFor($employee, $at);
        $window = app(\App\Services\Operations\WorkHourResolver::class)->windowFor($employee, $workDate);
        $start = Carbon::parse($workDate->toDateString().' '.$window['start'], 'Asia/Kolkata');
        $end = Carbon::parse($workDate->toDateString().' '.$window['end'], 'Asia/Kolkata');
        if (($window['overnight'] ?? false) && $end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return $end->subMinutes($this->passes->leadMinutesFor($employee));
    }

    public function syncEmployee(Employee|int $employee, bool $force = false, string $trigger = 'realtime'): void
    {
        $id = $employee instanceof Employee ? (int) $employee->id : (int) $employee;
        $this->syncEmployees([$id], $force, $trigger);
    }

    /**
     * @param  iterable<int, int|Employee>  $employees
     */
    public function syncEmployees(iterable $employees, bool $force = false, string $trigger = 'realtime'): void
    {
        $ids = [];
        foreach ($employees as $employee) {
            $ids[] = $employee instanceof Employee ? (int) $employee->id : (int) $employee;
        }
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return;
        }

        // Call the writer directly. A stale event cache must not drop the door update.
        $dispatch = fn () => app(SyncOutDoorAuthorization::class)->handle(
            new OutDoorAuthorizationRequested($ids, $force, $trigger)
        );

        // Tests wrap each case in a transaction. afterCommit would hide the write
        // until the case ends, so the same request still syncs immediately there.
        if (! app()->runningUnitTests() && DB::transactionLevel() > 0) {
            DB::afterCommit($dispatch);

            return;
        }

        $dispatch();
    }

    public function syncDepartment(int $departmentId): void
    {
        $ids = Employee::query()
            ->where('department_id', $departmentId)
            ->where('is_blocked', false)
            ->where(function ($query): void {
                $query->whereDoesntHave('workHour')
                    ->orWhereHas('workHour', fn ($hours) => $hours->where('uses_department', true));
            })
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $this->syncEmployees($ids);
    }

    /**
     * People whose OUT switch can change when Pause OUT lock is turned on or off.
     *
     * @return list<int>
     */
    public function pauseAffectedIds(int $companyId): array
    {
        $open = AttendanceDay::query()
            ->whereNotNull('punch_in')
            ->where('punch_in', '!=', '')
            ->whereNull('punch_out')
            ->pluck('employee_id');

        return Employee::query()
            ->where('company_id', $companyId)
            ->where('is_blocked', false)
            ->where(function ($query) use ($open): void {
                $query->whereIn('id', $open)
                    ->orWhere('out_door_closed', true)
                    ->orWhere('out_lock_enforced', true);
            })
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }
}
