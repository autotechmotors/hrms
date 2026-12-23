<?php

namespace App\Services\Employees;

use App\Models\DeviceUser;
use App\Models\Employee;
use App\Services\Devices\FaceAccess;

class EmployeeBlocker
{
    public function __construct(private readonly FaceAccess $faces) {}

    /**
     * IN, OUT, and every terminal close with the block. The login is refused
     * from is_blocked itself (User::hasStaffLogin and the mfa middleware).
     *
     * @return int terminals that did not answer; faces:sync tries them again
     */
    public function block(Employee $employee): int
    {
        $employee->update(['is_blocked' => true]);
        DeviceUser::query()->where('employee_id', $employee->id)->update(['is_blocked' => true]);
        $this->faces->forgetDoorState($employee);

        return $this->faces->holdBlocked($employee);
    }

    /**
     * IN opens and its idle-day count starts again. OUT goes back to the shift rule.
     *
     * @return int terminals that did not answer
     */
    public function unblock(Employee $employee): int
    {
        $employee->update([
            'is_blocked' => false,
            'in_suspended' => false,
            'in_opened_at' => now(),
            'out_door_closed' => false,
            'out_door_forced' => false,
        ]);
        DeviceUser::query()->where('employee_id', $employee->id)->update(['is_blocked' => false]);
        $this->faces->forgetDoorState($employee);

        return $this->faces->release($employee);
    }
}
