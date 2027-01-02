<?php

namespace App\Support;

class PermissionCatalog
{
    /**
     * Nav-ordered modules shown on Roles → Permissions.
     * Super Admin bypasses this list in code. HR Admin receives every slug from the seeder.
     *
     * @return list<array{key: string, label: string, description?: string, actions: list<array{slug: string, name: string}>}>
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
                'key' => 'profile',
                'label' => 'My Profile & Self-Service',
                'description' => 'Own profile view/edit on mobile & web. Employee ID, photo & password remain locked.',
                'actions' => [
                    ['slug' => 'profile.view', 'name' => 'View profile'],
                    ['slug' => 'profile.edit', 'name' => 'Edit personal details'],
                ],
            ],
            [
                'key' => 'employees',
                'label' => 'Employees',
                'actions' => [
                    ['slug' => 'employees.view', 'name' => 'View'],
                    ['slug' => 'employees.create', 'name' => 'Create'],
                    ['slug' => 'employees.edit', 'name' => 'Edit details'],
                    ['slug' => 'employees.delete', 'name' => 'Delete'],
                    ['slug' => 'employees.credentials', 'name' => 'Edit ID, Photo & Password'],
                    ['slug' => 'employees.biometrics', 'name' => 'Sync Biometrics & Doors'],
                    ['slug' => 'employees.exits', 'name' => 'Record Exits'],
                    ['slug' => 'employees.import_export', 'name' => 'Import & Export'],
                ],
            ],
            [
                'key' => 'documents',
                'label' => 'Documents',
                'description' => 'Uploaded files stay view-only (no inline edit). Delete requires Delete permission.',
                'actions' => [
                    ['slug' => 'documents.view', 'name' => 'View & Download'],
                    ['slug' => 'documents.create', 'name' => 'Add'],
                    ['slug' => 'documents.delete', 'name' => 'Delete'],
                ],
            ],
            [
                'key' => 'employee_bank',
                'label' => 'Employee Bank Details',
                'description' => 'Controls viewing, adding, and replacing active bank accounts on employee profiles.',
                'actions' => [
                    ['slug' => 'employee_bank.view', 'name' => 'View'],
                    ['slug' => 'employee_bank.create', 'name' => 'Add'],
                    ['slug' => 'employee_bank.edit', 'name' => 'Edit'],
                ],
            ],
            [
                'key' => 'employee_rent',
                'label' => 'Employee Rent',
                'description' => 'Controls viewing, adding, and editing monthly rent for employees under your scope (Employee Edit, Profile & Hours/Pay).',
                'actions' => [
                    ['slug' => 'employee_rent.view', 'name' => 'View'],
                    ['slug' => 'employee_rent.edit', 'name' => 'Add & Edit'],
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
                    ['slug' => 'attendance.recalculate', 'name' => 'Recalculate'],
                ],
            ],
            [
                'key' => 'leave',
                'label' => 'Leave Management',
                'actions' => [
                    ['slug' => 'leave.view', 'name' => 'View'],
                    ['slug' => 'leave.create', 'name' => 'Apply / Create'],
                    ['slug' => 'leave.decide', 'name' => 'Decide'],
                ],
            ],
            [
                'key' => 'gate_passes',
                'label' => 'Gate Pass',
                'actions' => [
                    ['slug' => 'gate_passes.view', 'name' => 'View'],
                    ['slug' => 'gate_passes.create', 'name' => 'Create'],
                    ['slug' => 'gate_passes.edit', 'name' => 'Edit'],
                    ['slug' => 'gate_passes.approve', 'name' => 'Approve'],
                    ['slug' => 'gate_passes.reject', 'name' => 'Reject'],
                    ['slug' => 'gate_passes.cancel', 'name' => 'Cancel'],
                    ['slug' => 'gate_passes.delete', 'name' => 'Delete'],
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
                'description' => 'Controls viewing notes, creating/sending notes, editing & pinning notes, deleting notes, inspecting readers, and managing all company notes.',
                'actions' => [
                    ['slug' => 'employee_notes.view', 'name' => 'View'],
                    ['slug' => 'employee_notes.create', 'name' => 'Create / Add'],
                    ['slug' => 'employee_notes.edit', 'name' => 'Edit & Pin'],
                    ['slug' => 'employee_notes.delete', 'name' => 'Delete'],
                    ['slug' => 'employee_notes.readers', 'name' => 'View Readers'],
                    ['slug' => 'employee_notes.manage', 'name' => 'Manage All'],
                ],
            ],
            [
                'key' => 'salary',
                'label' => 'Hours & pay / Salary sheets',
                'actions' => [
                    ['slug' => 'salary.view', 'name' => 'View'],
                    ['slug' => 'salary.draft', 'name' => 'Edit & Save Deductions / Piece Drafts'],
                    ['slug' => 'salary.manage', 'name' => 'Manage'],
                    ['slug' => 'salary.decide', 'name' => 'Decide (Confirm & Approve)'],
                ],
            ],
            [
                'key' => 'salary_slips',
                'label' => 'Salary Slips',
                'actions' => [
                    ['slug' => 'salary_slips.view', 'name' => 'View'],
                    ['slug' => 'salary_slips.export', 'name' => 'Download PDF / Excel / DOCX'],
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
                    ['slug' => 'bank_accounts.view', 'name' => 'View company accounts'],
                    ['slug' => 'bank_accounts.manage', 'name' => 'Manage company accounts'],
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
                    ['slug' => 'departments.settings', 'name' => 'Auto-assign & sync rules'],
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
            'employee_documents.view' => 'documents.view',
            'employee_documents.create' => 'documents.create',
            'employee_documents.delete' => 'documents.delete',
            'employee_exits.view' => 'employees.view',
            'employee_exits.create' => 'employees.exits',
            'employee_exits.edit' => 'employees.exits',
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
