<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\User;
use App\Services\AccessScope;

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

    public static function canViewDocuments(User $user, Employee $employee): bool
    {
        return $user->hasAnyPermission(['documents.view', 'employees.edit'])
            && app(AccessScope::class)->canAccessEmployee($user, $employee);
    }

    public static function canAddDocuments(User $user, Employee $employee): bool
    {
        if (! $user->hasPermission('documents.create')) {
            return false;
        }
        if (! app(AccessScope::class)->canAccessEmployee($user, $employee)) {
            return false;
        }

        return $user->hasPermission('employees.edit') || self::isSelfOrParent($user, $employee);
    }

    public static function canDeleteDocuments(User $user, Employee $employee): bool
    {
        return $user->hasPermission('documents.delete')
            && app(AccessScope::class)->canAccessEmployee($user, $employee);
    }

    public static function canViewBank(User $user, Employee $employee): bool
    {
        return $user->hasAnyPermission(['employee_bank.view', 'bank_accounts.view', 'bank_accounts.manage'])
            && app(AccessScope::class)->canAccessEmployee($user, $employee);
    }

    public static function canAddBank(User $user, Employee $employee): bool
    {
        if (! $user->hasAnyPermission(['employee_bank.create', 'bank_accounts.manage'])) {
            return false;
        }
        if (! app(AccessScope::class)->canAccessEmployee($user, $employee)) {
            return false;
        }

        return $user->hasPermission('bank_accounts.manage')
            || $user->hasPermission('employees.edit')
            || self::isSelfOrParent($user, $employee);
    }

    public static function canEditBank(User $user, Employee $employee): bool
    {
        if (! $user->hasAnyPermission(['employee_bank.edit', 'bank_accounts.manage'])) {
            return false;
        }
        if (! app(AccessScope::class)->canAccessEmployee($user, $employee)) {
            return false;
        }

        return $user->hasPermission('bank_accounts.manage')
            || $user->hasPermission('employees.edit')
            || self::isSelfOrParent($user, $employee);
    }

    public static function canEditEmployeeCredentials(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasRole('hr-admin')
            || $user->hasPermission('employees.credentials');
    }

    public static function canKeepFiles(User $user, Employee $employee): bool
    {
        return self::canAddDocuments($user, $employee);
    }

    public static function canKeepBank(User $user, Employee $employee): bool
    {
        return self::canAddBank($user, $employee) || self::canEditBank($user, $employee);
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
