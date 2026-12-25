<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\User;

class PayAccess
{
    public static function companySalary(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasRole('hr-admin')
            || $user->hasAnyPermission(['salary.manage', 'salary.decide']);
    }

    public static function selfSalary(User $user): bool
    {
        return $user->hasPermission('salary.view') && ! self::companySalary($user);
    }

    public static function ownEmployeeId(User $user): ?int
    {
        $user->loadMissing('employee');

        return $user->employee?->id ? (int) $user->employee->id : null;
    }

    public static function canKeepFiles(User $user, Employee $employee): bool
    {
        if ($user->hasPermission('employees.edit') || $user->hasPermission('bank_accounts.manage')) {
            return app(\App\Services\AccessScope::class)->canAccessEmployee($user, $employee);
        }

        return self::isSelfOrParent($user, $employee);
    }

    public static function canKeepBank(User $user, Employee $employee): bool
    {
        return self::canKeepFiles($user, $employee);
    }

    public static function isSelfOrParent(User $user, Employee $employee): bool
    {
        $user->loadMissing('employee');
        $self = $user->employee;
        if (! $self) {
            return false;
        }
        if ((int) $self->id === (int) $employee->id) {
            return true;
        }

        return $self->manages($employee);
    }
}
