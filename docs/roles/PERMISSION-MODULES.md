# Role permission modules

Roles → Create / Edit shows one card per HRMS module, in menu order, with a live module/permission search bar and per-card Select All toggle. Tick View, Add/Create, Edit, Delete, Decide, or Manage for each module.

## Rules

- Menu items follow `docs/roles/NAV-PERMISSIONS.md`. No tick means that module stays out of the sidebar.
- Action buttons (Add, Edit, Delete, Import/Export, Sync Biometrics, Record Exits) render only when that action is allowed.
- Rows inside Employees, Attendance, Leave, and Gate Pass stay limited by `AccessScope` and the reporting tree.
- **My Profile & Self-Service** (`profile.view`, `profile.edit`) controls viewing and editing safe personal contact details on `/profile` (desktop & mobile **More**). **Employee ID, profile photo, and login password stay locked** on `/profile` and on `/employees/{id}/edit` unless the actor also holds `employees.credentials`.
- **Documents** (`documents.view`, `documents.create`, `documents.delete`) stays strictly view/download-only unless Add or Delete is ticked. Existing uploaded documents cannot be edited.
- **Employee Bank Details** (`employee_bank.view`, `employee_bank.create`, `employee_bank.edit`) controls viewing, adding (when no active account exists), and replacing active bank accounts on both `/profile` and `/employees/{id}`.
- **Salary Slips** (`salary_slips.view`, `salary_slips.export`), **Employee Notes** (`employee_notes.view`, `employee_notes.create`, `employee_notes.delete`), **Leave** (`leave.create`), **Attendance** (`attendance.recalculate`), and **Departments** (`departments.settings`) each expose dedicated toggles.

Gate Pass lists View, Create, Edit, Approve, Reject, Cancel, Delete, Decide, and Manage rules as separate ticks. Decide still grants approve and reject.

Catalog: `app/Support/PermissionCatalog.php`. Seeder: `database/seeders/RoleAndPermissionSeeder.php`. Migration: `database/migrations/2026_12_25_180000_add_granular_role_permissions.php`.
