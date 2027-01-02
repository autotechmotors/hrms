<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\AccessScope;

class PayAccess
{
    /**
     * Self-service grants for every staff role at the bottom of the reporting tree
     * (Employee, Worker, Helper, or any other leaf role).
     */
    public const STAFF_SELF_SERVICE = [
        'profile.view', 'profile.edit',
        'employees.view',
        'documents.view', 'documents.create',
        'employee_bank.view', 'employee_bank.create', 'employee_bank.edit',
        'salary.view', 'salary_slips.view', 'salary_slips.export',
        'advances.view',
    ];

    /** Grants that let a parent role look after the people under it. */
    public const PARENT_SERVICE = [
        'profile.view', 'profile.edit',
        'documents.view', 'documents.create',
        'employee_bank.view', 'employee_bank.create', 'employee_bank.edit',
        'advances.view',
    ];

    private const OFFICE_ROLES = ['super-admin', 'hr-admin', 'payroll-admin', 'accounts', 'device-administrator'];

    /** A role that sits under a parent and has no people below it. */
    public static function isStaffRole(Role $role): bool
    {
        if ($role->slug === 'employee') {
            return true;
        }

        return ! in_array($role->slug, self::OFFICE_ROLES, true)
            && ! in_array($role->slug, ['manager', 'head', 'director'], true)
            && (bool) $role->has_parent
            && ! $role->has_child;
    }

    public static function isParentRole(Role $role): bool
    {
        return ! in_array($role->slug, self::OFFICE_ROLES, true)
            && (bool) $role->has_child
            && ! $role->requires_mfa;
    }

    public static function staffLogin(User $user): bool
    {
        $user->loadMissing('roles');

        return $user->roles->isNotEmpty()
            && $user->roles->every(fn (Role $role) => self::isStaffRole($role));
    }

    public static function companySalary(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasRole('hr-admin')
            || $user->hasAnyPermission(['salary.draft', 'salary.manage', 'salary.decide']);
    }

    public static function canEditSalaryDraft(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasRole('hr-admin')
            || $user->hasAnyPermission(['salary.draft', 'salary.manage', 'salary.decide']);
    }

    public static function canDecideSalary(User $user): bool
    {
        return $user->hasPermission('salary.decide');
    }

    /**
     * Owner, HR Admin, Director, Head, Accounts, and unscoped Payroll Admin view every company department on Salary sheets.
     * Subordinate parent logins (e.g. Manager) see only their own reporting-tree departments/employees.
     */
    public static function canSeeAllSalaryDepartments(User $user): bool
    {
        if (self::selfSalary($user)) {
            return false;
        }

        $user->loadMissing('roles');
        if ($user->isSuperAdmin() || $user->roles->pluck('slug')->intersect(['hr-admin', 'director', 'head', 'accounts'])->isNotEmpty()) {
            return true;
        }

        return $user->hasRole('payroll-admin') && $user->scopes()->doesntExist();
    }

    /**
     * @return list<int>|null Null means all company employees are allowed; array restricts to those employee IDs.
     */
    public static function allowedSalaryEmployeeIds(User $user, int $companyId): ?array
    {
        if (self::canSeeAllSalaryDepartments($user)) {
            return null;
        }

        return Employee::query()
            ->visibleTo($user)
            ->where('company_id', $companyId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public static function selfSalary(User $user): bool
    {
        return $user->hasAnyPermission(['salary.view', 'salary_slips.view', 'salary_slips.export'])
            && ! self::companySalary($user);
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

    public static function canViewEmployeeCredentials(User $user): bool
    {
        return self::canEditEmployeeCredentials($user);
    }

    public static function canApplyAdvance(User $user): bool
    {
        if ($user->hasPermission('advances.manage') || $user->hasPermission('salary.manage')) {
            return true;
        }

        if (self::staffLogin($user)) {
            return false;
        }

        return $user->hasAnyPermission(['advances.view', 'advances.decide'])
            && self::ownEmployeeId($user) !== null;
    }

    public static function canKeepFiles(User $user, Employee $employee): bool
    {
        return self::canAddDocuments($user, $employee);
    }

    public static function canKeepBank(User $user, Employee $employee): bool
    {
        return self::canAddBank($user, $employee) || self::canEditBank($user, $employee);
    }

    public static function canViewRent(User $user, Employee $employee): bool
    {
        return $user->hasAnyPermission(['employee_rent.view', 'employee_rent.edit', 'salary.manage'])
            && app(AccessScope::class)->canAccessEmployee($user, $employee);
    }

    public static function canEditRent(User $user, Employee $employee): bool
    {
        if (! $user->hasAnyPermission(['employee_rent.edit', 'salary.manage'])) {
            return false;
        }
        if (! app(AccessScope::class)->canAccessEmployee($user, $employee)) {
            return false;
        }
        if ($user->isSuperAdmin() || $user->hasRole('hr-admin') || $user->hasPermission('salary.manage')) {
            return true;
        }

        // Subordinate/parent roles with employee_rent.edit manage rent strictly for reports under them.
        $user->loadMissing('employee');
        $self = $user->employee;
        if (! $self) {
            return true;
        }

        return $self->manages($employee);
    }

    public static function canEditAnyRent(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasRole('hr-admin')
            || $user->hasAnyPermission(['employee_rent.edit', 'salary.manage']);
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
