# Categories (employee types)

Employment categories are standalone company records: permanent, contract, trainee, and similar. Employees store `employee_type_id` directly. Categories do not hang off designations. A category that an employee still uses cannot be deleted.

The nav item is Categories (`employee-types.*`).

## Code

- `app/Http/Controllers/Organization/EmployeeTypeController.php`
- Route resource: `employee-types` except show
- Permissions: `employee_types.view`, `employee_types.create`, `employee_types.edit`, `employee_types.delete`

## Leave unchanged

Designations were removed. Do not add them back. Employee profile placement keeps reading `employee_type_id`: `docs/employees/PROFILE.md`.

Menu visibility for this item already uses `employee_types.view`. Keep that. Role map: `docs/roles/NAV-PERMISSIONS.md`.
