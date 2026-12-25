<?php

namespace App\Support;

class PermissionCatalog
{
    /**
     * Nav-ordered modules shown on Roles → Permissions.
     * Super Admin bypasses this list in code. HR Admin receives every slug from the seeder.
     *
     * @return list<array{key: string, label: string, actions: list<array{slug: string, name: string}>}>
     */
    public static function modules(): array
    {
        return [
            [
                'key' => 'dashboard',
                'label' => 'Dashboard',
                'actions' => [
                    ['slug' => 'dashboard.view', 'name' => 'View'],
                ],
            ],
            [
                'key' => 'employees',
                'label' => 'Employees',
                'actions' => [
                    ['slug' => 'employees.view', 'name' => 'View'],
                    ['slug' => 'employees.create', 'name' => 'Create'],
                    ['slug' => 'employees.edit', 'name' => 'Edit'],
                    ['slug' => 'employees.delete', 'name' => 'Delete'],
                ],
            ],
            [
                'key' => 'org_chart',
                'label' => 'Org Chart',
                'actions' => [
                    ['slug' => 'org_chart.view', 'name' => 'View'],
                ],
            ],
            [
                'key' => 'attendance',
                'label' => 'Attendance',
                'actions' => [
                    ['slug' => 'attendance.view', 'name' => 'View'],
                    ['slug' => 'attendance.edit', 'name' => 'Edit'],
                ],
            ],
            [
                'key' => 'leave',
                'label' => 'Leave Management',
                'actions' => [
                    ['slug' => 'leave.view', 'name' => 'View'],
                    ['slug' => 'leave.decide', 'name' => 'Decide'],
                ],
            ],
            [
                'key' => 'gate_passes',
                'label' => 'Gate Pass',
                'actions' => [
                    ['slug' => 'gate_passes.view', 'name' => 'View'],
                    ['slug' => 'gate_passes.create', 'name' => 'Create'],
                    ['slug' => 'gate_passes.decide', 'name' => 'Decide'],
                    ['slug' => 'gate_passes.manage', 'name' => 'Manage rules'],
                ],
            ],
            [
                'key' => 'holidays',
                'label' => 'Holidays',
                'actions' => [
                    ['slug' => 'holidays.view', 'name' => 'View'],
                    ['slug' => 'holidays.manage', 'name' => 'Manage'],
                ],
            ],
            [
                'key' => 'employee_notes',
                'label' => 'Employee Notes',
                'actions' => [
                    ['slug' => 'employee_notes.view', 'name' => 'View'],
                ],
            ],
            [
                'key' => 'salary',
                'label' => 'Hours & pay / Salary sheets',
                'actions' => [
                    ['slug' => 'salary.view', 'name' => 'View'],
                    ['slug' => 'salary.manage', 'name' => 'Manage'],
                    ['slug' => 'salary.decide', 'name' => 'Decide'],
                ],
            ],
            [
                'key' => 'advances',
                'label' => 'Advances & Deductions',
                'actions' => [
                    ['slug' => 'advances.view', 'name' => 'View'],
                    ['slug' => 'advances.manage', 'name' => 'Manage'],
                    ['slug' => 'advances.decide', 'name' => 'Decide'],
                ],
            ],
            [
                'key' => 'devices',
                'label' => 'Devices',
                'actions' => [
                    ['slug' => 'devices.view', 'name' => 'View'],
                    ['slug' => 'devices.manage', 'name' => 'Manage'],
                ],
            ],
            [
                'key' => 'reports',
                'label' => 'Reports & Analytics',
                'actions' => [
                    ['slug' => 'reports.view', 'name' => 'View'],
                ],
            ],
            [
                'key' => 'bank',
                'label' => 'Bank Transfers',
                'actions' => [
                    ['slug' => 'bank.view', 'name' => 'View transfers'],
                    ['slug' => 'bank_accounts.view', 'name' => 'View accounts'],
                    ['slug' => 'bank_accounts.manage', 'name' => 'Manage accounts'],
                    ['slug' => 'payments.release', 'name' => 'Release payments'],
                ],
            ],
            [
                'key' => 'settings',
                'label' => 'Settings',
                'actions' => [
                    ['slug' => 'settings.manage', 'name' => 'Manage'],
                ],
            ],
            [
                'key' => 'roles',
                'label' => 'Roles & Permissions',
                'actions' => [
                    ['slug' => 'roles.view', 'name' => 'View'],
                    ['slug' => 'roles.create', 'name' => 'Create'],
                    ['slug' => 'roles.edit', 'name' => 'Edit'],
                    ['slug' => 'roles.delete', 'name' => 'Delete'],
                ],
            ],
            [
                'key' => 'departments',
                'label' => 'Departments',
                'actions' => [
                    ['slug' => 'departments.view', 'name' => 'View'],
                    ['slug' => 'departments.create', 'name' => 'Create'],
                    ['slug' => 'departments.edit', 'name' => 'Edit'],
                    ['slug' => 'departments.delete', 'name' => 'Delete'],
                ],
            ],
            [
                'key' => 'employee_types',
                'label' => 'Categories',
                'actions' => [
                    ['slug' => 'employee_types.view', 'name' => 'View'],
                    ['slug' => 'employee_types.create', 'name' => 'Create'],
                    ['slug' => 'employee_types.edit', 'name' => 'Edit'],
                    ['slug' => 'employee_types.delete', 'name' => 'Delete'],
                ],
            ],
            [
                'key' => 'employment_statuses',
                'label' => 'Statuses',
                'actions' => [
                    ['slug' => 'employment_statuses.view', 'name' => 'View'],
                    ['slug' => 'employment_statuses.create', 'name' => 'Create'],
                    ['slug' => 'employment_statuses.edit', 'name' => 'Edit'],
                    ['slug' => 'employment_statuses.delete', 'name' => 'Delete'],
                ],
            ],
            [
                'key' => 'work_calendars',
                'label' => 'Work calendars',
                'actions' => [
                    ['slug' => 'work_calendars.view', 'name' => 'View'],
                    ['slug' => 'work_calendars.create', 'name' => 'Create'],
                    ['slug' => 'work_calendars.edit', 'name' => 'Edit'],
                    ['slug' => 'work_calendars.delete', 'name' => 'Delete'],
                ],
            ],
            [
                'key' => 'custom_fields',
                'label' => 'Custom fields',
                'actions' => [
                    ['slug' => 'custom_fields.view', 'name' => 'View'],
                    ['slug' => 'custom_fields.create', 'name' => 'Create'],
                    ['slug' => 'custom_fields.edit', 'name' => 'Edit'],
                    ['slug' => 'custom_fields.delete', 'name' => 'Delete'],
                ],
            ],
            [
                'key' => 'audit_logs',
                'label' => 'Audit logs',
                'actions' => [
                    ['slug' => 'audit_logs.view', 'name' => 'View'],
                ],
            ],
        ];
    }

    /**
     * @return list<array{group: string, name: string, slug: string}>
     */
    public static function all(): array
    {
        $permissions = [];
        foreach (self::modules() as $module) {
            foreach ($module['actions'] as $action) {
                $permissions[] = [
                    'group' => $module['key'],
                    'name' => $module['label'].' — '.$action['name'],
                    'slug' => $action['slug'],
                ];
            }
        }

        return $permissions;
    }

    /**
     * Old slugs → current slug. Used when cleaning the permissions table.
     *
     * @return array<string, string>
     */
    public static function replacements(): array
    {
        return [
            'employees.export' => 'employees.view',
            'employees.import' => 'employees.create',
            'employee_documents.view' => 'employees.view',
            'employee_documents.create' => 'employees.edit',
            'employee_documents.delete' => 'employees.edit',
            'employee_exits.view' => 'employees.view',
            'employee_exits.create' => 'employees.edit',
            'employee_exits.edit' => 'employees.edit',
            'employment_events.view' => 'employees.view',
            'employment_events.create' => 'employees.edit',
            'users.view' => 'employees.view',
            'users.create' => 'employees.create',
            'users.edit' => 'employees.edit',
            'users.delete' => 'employees.delete',
            'companies.view' => 'settings.manage',
            'companies.create' => 'settings.manage',
            'companies.edit' => 'settings.manage',
            'companies.delete' => 'settings.manage',
            'payroll.view' => 'salary.view',
            'payroll.process' => 'salary.manage',
            'payroll.approve' => 'salary.decide',
            'payroll.lock' => 'salary.manage',
            'payroll.reopen' => 'salary.manage',
            'shifts.view' => 'attendance.view',
            'shifts.manage' => 'attendance.edit',
        ];
    }
}
