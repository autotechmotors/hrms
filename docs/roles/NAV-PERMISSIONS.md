# Nav permissions

A screen shows only when both are true:

1. The role has that module's permission. Super Admin still bypasses in code.
2. Rows are limited by `AccessScope`. Super Admin and HR Admin see the company. Payroll Admin, Accounts, and Device Administrator keep their company or department scope. Every other login sees their own row and every person assigned under them, at every level. People under a manager are also visible to each parent above that manager. See `docs/employees/PARENT-ROLE.md`.

## Menu order

| Group | Modules | Note |
|---|---|---|
| Overview | Dashboard | `dashboard.view` |
| People | Employees, Org Chart, Attendance, Leave, Gate Pass, Holidays, Employee Notes | `docs/employees/PROFILE.md`, `docs/employees/ORG-CHART.md`, `docs/attendance/REGISTER.md`, `docs/attendance/GATE-PASS.md`, `docs/leave/REQUESTS.md`, `docs/holidays/CALENDAR.md`, `docs/employees/NOTES.md`. Shifts stay out of the menu. Org Chart uses `org_chart.view`. |
| Payroll | Hours & pay, Salary sheets, Salary slips, Advances | `docs/salary/HOURS-AND-PAY.md`, `docs/salary/SHEETS.md`, `docs/salary/SLIPS.md`, `docs/advances/DEDUCTIONS.md`. The Payroll run screen and Salary Structures screen are gone. |
| Operations | Devices, Reports, Bank | `docs/devices/TERMINALS.md`, `docs/reports/ANALYTICS.md`, `docs/bank/TRANSFERS.md` |
| Administration | Settings, Roles, Departments, Categories, Statuses, Work calendars, Custom fields, Audit logs | Settings: `docs/employees/AUTO-BLOCK.md`. The rest: `docs/organization/`. Logins are on the employee, not a Users screen. `docs/users/ACCOUNTS.md`. Financial years and Branding screens are removed. |

`app/Support/Navigation.php` shows each item only when that person has one of its permissions. A group is hidden when every item in it is hidden. Roles → Create/Edit lists only the modules below from `app/Support/PermissionCatalog.php`. Extra slugs (Users, Employee Documents, Employee Exits, Export/Import, Payroll run, Shifts) are removed. Create/Edit/Delete icons stay hidden when that action is not ticked.

- `dashboard.view`
- `employees.view`, `employees.create`, `employees.edit`, `employees.delete`
- `org_chart.view`
- `attendance.view`, `attendance.edit`
- `leave.view`, `leave.decide`
- `gate_passes.view`, `gate_passes.create`, `gate_passes.edit`, `gate_passes.approve`, `gate_passes.reject`, `gate_passes.cancel`, `gate_passes.delete`, `gate_passes.decide`, `gate_passes.manage`
- `holidays.view`, `holidays.manage`
- `employee_notes.view`
- `salary.view`, `salary.manage`, `salary.decide`
- `advances.view`, `advances.manage`, `advances.decide`
- `devices.view`, `devices.manage`
- `reports.view`
- `bank.view`, `bank_accounts.view`, `bank_accounts.manage`, `payments.release`
- `settings.manage`
- `roles.view`, `roles.create`, `roles.edit`, `roles.delete`
- `departments.*`, `employee_types.*` (Categories), `employment_statuses.*` (Statuses), `work_calendars.*`, `custom_fields.*`
- `audit_logs.view`

## Role result

| Role | Keeps | Does not gain |
|---|---|---|
| Super Admin | Full bypass | |
| HR Admin | Every permission except approved Gate Pass edit, cancel, and delete. Super Admin can tick those three on HR Admin later | Assigning or removing the Super Admin role |
| Payroll Admin | Hours & pay, salary sheets generate, advances create, bank view | Device admin, employee create, salary approve (Accounts does that) |
| Accounts | Bank, payments, salary-sheet approve or reject, and advance approve or reject | Attendance edit, generating a salary sheet, creating an advance, or changing net pay |
| Manager | Dashboard, own row and everyone below, attendance, leave view, holidays view, Gate Pass apply, advances view and create for people under them, advance records. Can approve or reject leave and gate passes below them through the reporting tree (not `leave.decide`). Can set Day and night dates for people under them (`docs/shifts/SCHEDULE.md`) | Hours & pay, salary sheets, advance approve, devices, reports, Administration, profile edit, holiday create, and delete of someone else’s leave |
| Director | Same people-tree view as Manager, plus reports and the same advance view | Payroll process, devices, Administration, profile edit, holiday create |
| Device Administrator | Devices and employee view, holiday view | Payroll, user admin, holiday create |
| Head | Same modules as Manager, for everyone below them | Payroll process, devices, Administration, profile edit, holiday create |
| Employee | Dashboard, their own row, people assigned under them, their attendance, leave view, holidays view, Gate Pass apply, own salary sheet lines, own salary slips, own advance records, and own bank and documents. A parent Employee may add bank and documents for people under them and may send an advance for them | Anyone outside that tree, Hours & pay, generating a salary sheet, seeing another person’s net, devices, administration, profile edit, holiday create, and deciding their own leave or pass |

The phone bar keeps More on every login. The other tabs and the rows inside More are the modules that login is allowed to open. Several roles on one person are added together.

See `docs/prompts/HRMS-LIQUID-GLASS.md`.
