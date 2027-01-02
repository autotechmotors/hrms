<?php

namespace App\Support;

use App\Models\User;

class Navigation
{
    /**
     * @return array<string, list<array{label: string, route: string, active: list<string>, icon: string, any: list<string>, page: string}>>
     */
    public static function groups(): array
    {
        return [
            'Overview' => [
                self::link('Dashboard', 'dashboard', ['dashboard'], 'dash', ['dashboard.view'], 'dashboard'),
            ],
            'People' => [
                self::link('Employees', 'employees.index', [
                    'employees.index',
                    'employees.create',
                    'employees.show',
                    'employees.edit',
                    'employees.export',
                    'employees.import',
                    'employees.import.*',
                    'employees.shifts.*',
                ], 'users', ['employees.view'], 'employees'),
                self::link('Org Chart', 'employees.org-chart', ['employees.org-chart'], 'building', ['org_chart.view'], 'org chart'),
                self::link('Attendance', 'attendance.index', ['attendance.*'], 'clock', ['attendance.view'], 'attendance'),
                self::link('Leave Management', 'leave.index', ['leave.*'], 'minus', ['leave.view'], 'leave management'),
                self::link('Gate Pass', 'gate-passes.index', ['gate-passes.*'], 'clock', ['gate_passes.view'], 'gate pass'),
                self::link('Holidays', 'holidays.index', ['holidays.*'], 'sun', ['holidays.view'], 'holidays'),
                self::link('Employee Notes', 'notes.index', ['notes.*'], 'mail', [
                    'employee_notes.view',
                    'employee_notes.create',
                    'employee_notes.edit',
                    'employee_notes.delete',
                    'employee_notes.readers',
                    'employee_notes.manage',
                ], 'employee notes'),
            ],
            'Payroll' => [
                self::link('Hours & pay', 'hours-pay.index', ['hours-pay.*'], 'clock', ['salary.manage', 'salary.decide'], 'hours & pay'),
                self::link('Salary sheets', 'salary-sheets.index', ['salary-sheets.*'], 'wallet', ['salary.view', 'salary.draft', 'salary.decide', 'salary.manage'], 'salary sheets'),
                self::link('Salary slips', 'salary-slips.index', ['salary-slips.*'], 'file', ['salary_slips.view', 'salary_slips.export', 'salary.manage', 'salary.decide'], 'salary slips'),
                self::link('Advances & Deductions', 'advances.index', ['advances.index', 'advances.store', 'advances.update', 'advances.destroy', 'advances.close', 'advances.approve', 'advances.bulk-approve', 'advances.reject', 'advances.payouts.preview', 'advances.payouts.store', 'advances.payouts.excel'], 'minus', ['advances.view', 'advances.manage', 'advances.decide'], 'advances & deductions'),
                self::link('Advance records', 'advances.records', ['advances.records', 'advances.records.show'], 'wallet', ['advances.view', 'advances.manage', 'advances.decide'], 'advance records'),
            ],
            'Operations' => [
                self::link('Devices', 'devices.index', ['devices.*'], 'cpu', ['devices.view', 'devices.manage'], 'devices'),
                self::link('Reports & Analytics', 'reports.index', ['reports.*'], 'chart', ['reports.view'], 'reports & analytics'),
                self::link('Bank Transfers', 'bank.index', ['bank.*'], 'bank', ['bank.view', 'bank_accounts.view', 'bank_accounts.manage', 'payments.release'], 'bank transfers'),
            ],
            'Administration' => [
                self::link('Settings', 'settings.edit', ['settings.*'], 'set', ['settings.manage'], 'settings'),
                self::link('Roles & Permissions', 'roles.index', ['roles.*'], 'shield', ['roles.view'], 'roles & permissions'),
                self::link('Departments', 'departments.index', ['departments.*'], 'building', ['departments.view'], 'departments'),
                self::link('Categories', 'employee-types.index', ['employee-types.*'], 'users', ['employee_types.view'], 'categories'),
                self::link('Statuses', 'employment-statuses.index', ['employment-statuses.*'], 'set', ['employment_statuses.view'], 'statuses'),
                self::link('Work calendars', 'work-calendars.index', ['work-calendars.*'], 'cal', ['work_calendars.view'], 'work calendars'),
                self::link('Custom fields', 'custom-fields.index', ['custom-fields.*'], 'set', ['custom_fields.view'], 'custom fields'),
                self::link('Audit Logs', 'audit-logs.index', ['audit-logs.*'], 'log', ['audit_logs.view'], 'audit logs'),
            ],
        ];
    }

    /**
     * @return array<string, list<array{label: string, route: string, active: list<string>, icon: string, any: list<string>, page: string}>>
     */
    public static function visible(User $user): array
    {
        $groups = [];
        foreach (self::groups() as $label => $links) {
            $shown = array_values(array_filter($links, fn (array $link): bool => $user->hasAnyPermission($link['any'])));
            if ($shown !== []) {
                $groups[$label] = $shown;
            }
        }

        return $groups;
    }

    /** Split the permitted links once, preserving section order in More. */
    public static function phoneBar(User $user): array
    {
        $primary = array_fill_keys(['dashboard', 'employees.index', 'gate-passes.index', 'attendance.index'], null);
        $more = [];
        foreach (self::visible($user) as $section => $links) {
            foreach ($links as $link) {
                $route = $link['route'];
                if (array_key_exists($route, $primary)) {
                    $primary[$route] = $link;
                } else {
                    $more[$section][] = $link;
                }
            }
        }

        return [
            'primary' => array_filter($primary),
            'more' => $more,
        ];
    }

    /**
     * @param  list<string>  $active
     * @param  list<string>  $any
     * @return array{label: string, route: string, active: list<string>, icon: string, any: list<string>, page: string}
     */
    private static function link(string $label, string $route, array $active, string $icon, array $any, string $page): array
    {
        return compact('label', 'route', 'active', 'icon', 'any', 'page');
    }
}
