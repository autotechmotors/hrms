# Staff roles

The self-service login is any role at the bottom of the reporting tree, whatever it is called: Employee, Worker, Helper, or another name.

## Who counts

- **Staff role**: the `employee` role, or a role with `It has parent` on and `It has child` off. `PayAccess::isStaffRole()`.
- **Parent role**: a role with `It has child` on and no MFA. `PayAccess::isParentRole()`.
- Super Admin, HR Admin, Payroll Admin, Accounts and Device Administrator are office roles and never count as either.

## Grants

| Role | Permissions |
|---|---|
| Staff | `profile.view`, `profile.edit`, `employees.view`, `documents.view`, `documents.create`, `employee_bank.view`, `employee_bank.create`, `employee_bank.edit`, `salary.view`, `salary_slips.view`, `salary_slips.export`, `advances.view` |
| Parent | `profile.view`, `profile.edit`, `documents.view`, `documents.create`, `employee_bank.view`, `employee_bank.create`, `employee_bank.edit`, `advances.view` |

The migration `2026_12_29_100000_grant_self_service_to_staff_roles` applies these once. It skips roles that already hold office permissions and removes `employee_bank.view` and `documents.view` from Device Administrator. After that, **Roles → Edit** decides. Tick the same permissions when you create a new staff role.

## Scope

Staff and parents stay on the reporting tree. Salary sheets and salary slips show only the signed-in person's own pay. Advance records and advance history show a staff login only their own advances.
