# Salary type filter

The Employees list has a salary type filter.

- **Salary** shows hours-based employees (`salary_type=hours`).
- **Piece** shows piece-based employees (`salary_type=piece`).
- **All salary types** shows everyone, including people whose type is not set.

The filter runs in `EmployeeController::employeeListQuery`, so pagination, export, and bulk actions for everyone in the current filter follow it. It stays inside `visibleTo`.
