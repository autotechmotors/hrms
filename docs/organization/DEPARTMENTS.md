# Departments

Department create, edit, and delete stay company-scoped. A department that employees, or another record, still use cannot be deleted. Employee placement still stores `department_id` (plus `department_manually_assigned` to protect explicit manual overrides). Manager visibility still uses department scope plus the reporting tree.

## Department Settings & Employee ID Auto-Assignment

- **Button & Screen:** The Departments list exposes a **Department Settings** button linking to `/departments/settings` (`DepartmentSettingsController`).
- **Dynamic Departments:** Admins can create new departments, edit names/codes, activate/deactivate departments, and select a fallback `default_department_id` (e.g., `General`) on `company_settings`.
- **Database-Driven Mapping Rules:** `department_assignment_rules` maps normalized uppercase Employee ID prefixes and patterns (such as `AT` / `AUT` + `7D`, `O`, `B`, `L`, `S`, `X`, `CAD`, `GEN`, or future formats) to active departments. Longer/more specific patterns win before shorter prefixes.
- **Automatic Workflows:** `DepartmentAssignmentService` resolves departments during Employee Create, Employee ID updates (`employees.check-code` live form Select2 auto-fill + `EmployeeService`), Excel imports (`EmployeeImporter` when `department_code` is blank), and biometric terminal pulls (`DevicePeople`). Bulk department assignment was removed from the `/employees` list so placement follows Employee ID rules cleanly.
- **Safe Bulk Sync:** `/departments/settings` provides a **Scan & Preview** and confirmed **Apply Sync** tool (`DB::transaction`, `EmploymentEvent` audit logs) that skips manually overridden employees unless explicitly confirmed, and highlights unmatched Employee IDs / prefix gaps.

## Code

- `app/Http/Controllers/Organization/DepartmentController.php`
- `app/Http/Controllers/Organization/DepartmentSettingsController.php`
- `app/Services/Employees/DepartmentAssignmentService.php`
- `app/Models/DepartmentAssignmentRule.php`
- Routes: `departments` resource + `departments/settings*` (`departments.view`, `departments.create`, `departments.edit`)

## Leave unchanged

Branch and location modules were removed. Do not add them back on the department screen.

Menu visibility for this item already uses `departments.view`. Keep that. Role map: `docs/roles/NAV-PERMISSIONS.md`.
