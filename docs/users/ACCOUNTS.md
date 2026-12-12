# User accounts

There is no Users item in the menu. `/users` redirects to Employees. Every employee gets an ID login and password automatically (or a custom `employee_code` / `login_password` set on create or edit via `EmployeeLoginService`). A staff role can also sign in with their email or employee ID; an employee without a staff role still gets a personal employee-ID login for self-service access.

Settings (`POST settings/generate-passwords`, `#stGenPasswordsBtn` in `/settings`) provides a one-click action to auto-generate logins and passwords for any employees missing a `user_id` or `generated_password` without modifying employees who already have passwords.

Company and department scope still decide which employees that login can see. Do not put data scope on the role alone. Only a Super Admin can assign or remove the Super Admin role.

## Code

- `app/Services/Employees/EmployeeService.php` creates or updates the login and custom credentials
- `app/Services/Employees/EmployeeLoginService.php` provisions ID logins and passwords (`ensure`)
- `app/Http/Controllers/Admin/SettingController.php` generates missing passwords in bulk (`generateMissingPasswords`)
- `app/Services/AccessScope.php`
- `routes/web.php` redirects `users` and `users/{any}` to `/employees`

## Menu

Map: `docs/roles/NAV-PERMISSIONS.md`. Do not add a second user screen.

## Visual

The user form may use liquid-glass chrome. Scope checkboxes and role assignment stay in the same request fields.
