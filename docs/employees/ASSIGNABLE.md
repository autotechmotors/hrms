# Assignable employees

View lists use `Employee::visibleTo` / `UsesWorkspace::activeEmployees()`: the login’s reporting tree (self and everyone under them), or the company for Super Admin and HR Admin.

Create forms and employee select boxes for “on behalf of” actions use a second list:

- `AccessScope::assignableEmployeeIds($user, $companyWide)`
- `UsesWorkspace::assignableEmployees($companyWide)`

| Actor | Select box |
|---|---|
| Super Admin / HR Admin | Same as visible (company) |
| Module elevated (`leave.decide`, `gate_passes.manage`, …) | Same as visible |
| Parent / any linked person | Themself plus people under them at every level |
| No one under them | Only their own name |

Leave and gate pass lists stay on the view scope so a parent still sees team requests. Add leave / add gate pass only offers the assignable set, and the server rejects any other `employee_id`.

Code: `app/Services/AccessScope.php`, `app/Http/Controllers/Operations/Concerns/UsesWorkspace.php`.
