# Employee profile

Keep the current employee record working: identity, email, phone, department, employment category, status, manager, joining, probation, notice, photograph, custom fields, movement history, documents, bank accounts, device credentials, block, exit, import, and export. Access Credentials asks which face terminal to use, then sends the face, finger, card, or password only to that machine. Sync face & finger is on the employee detail and on each row of the employee list. The list bulk bar can run it for the selected people, or for everyone in the current filter, one person at a time, without leaving the page. It copies whatever face and fingerprints exist onto both the IN and OUT terminals (and this record), same on both doors, including overwrite. The payout account on this profile is the person’s account for salary. Company bank accounts stay on `/bank`: `docs/bank/TRANSFERS.md`.

Super Admin and HR Admin can edit, update, and delete a profile. Anyone else can open only their own row and the people assigned under them, and cannot edit those profiles.

Deleting a person removes their related rows across the system: attendance, punches, credentials, documents and files, bank accounts, exits, employment events, leave, gate passes, advances, salaries, hours, shift spans, holidays, salary-sheet lines, payroll items, payment lines, device links, photograph, and their staff login (roles, scopes, notifications). People who reported to them keep their rows with an empty parent. The last active Super Admin cannot be deleted. Device faces are dropped after the database commit (`EmployeeRemover`).

Do not add a second employee screen. Fill the holes on the existing Identity, Contact, and Placement cards.

## Fields on the form

These are on the employee form and are saved with the employee.

- `alternate_phone`
- `confirmation_date`
- `address`, `city`, `state`, `postal_code`
- `salary_type` — `hours` (Hours based) or `piece` (Piece based). Required on create and edit. Piece based people stay on attendance only and are not put on salary sheets. Hours based people need a monthly amount on Hours & pay before generate.
- `employee_code` and `login_password` — Editable in Identity on both create and edit (`employees/check-code` checks uniqueness live via jQuery AJAX without page reload). Leaving them blank on create auto-generates them; leaving `login_password` blank on edit keeps the existing password. Changing `employee_code` also updates device terminal links and drops the old ID from active terminals before pushing the updated code.
- Bank account — beneficiary, bank, account number, IFSC, branch, effective from. Optional on create and edit. Saving a changed account keeps the previous row as history. Also editable from the profile when `employees.edit` or `bank_accounts.manage` is allowed.

## List & Search

- Employee list search (`Employee::scopeSearch`) splits multi-word queries by spaces so full name combinations (`first_name`, `middle_name`, `last_name`), `employee_code`, `email`, and phone/alternate phone match consistently across Employees and related modules.
- In the Employees list (`employees/_list.blade.php`), `employee_code` displays in full while `generated_password` displays masked as `****xyz` (last 3 characters visible via `Employee::maskCredential`) and the Copy button copies the full unmasked credential (`partials/copy-field.blade.php`).
- **Sidebar Department → Role Tree (`employees.sidebar-tree`)**: Expanding Employees in the sidebar lazy-loads via AJAX departments that have employees with active assigned roles (`role_id IS NOT NULL`), grouped with the roles present inside each department and counts (employees/departments without a role are omitted), followed at the bottom by an **All Employees** node showing the full visible count and resetting to the unfiltered employee list. Clicking a department, role inside a department, or All Employees filters `/employees` via AJAX (or navigates when on another screen).
- **Parent & Assigned Tree Popup**: The Employees list includes a compact **Parent** column (parent full name + Employee ID without avatar, `-` when unset) and an **Assigned** count column showing total direct + indirect subordinates (`EmployeeController::assignedTeam`, `GET employees/{employee}/assigned`). Clicking a count loads an interactive nested parent-child tree modal via jQuery AJAX with role/department summary chips and live filtering.
- **IN / OUT Door Toggles (`_door-switch.blade.php`)**: On the Employees list, the **IN** and **OUT** columns use positive polarity switches where **On (checked / green)** means the door is Open and working (`in_suspended = false`, `out_door_closed = false`) and **Off (unchecked / red)** means Suspended or Closed (`in_suspended = true`, `out_door_closed = true`). See `docs/employees/AUTO-BLOCK.md`.

## Code

- `resources/views/employees/form.blade.php`
- `resources/views/employees/show.blade.php`
- `app/Models/Employee.php`
- `app/Http/Requests/EmployeeRequest.php`
- `app/Services/Employees/EmployeeService.php`
- `app/Services/Employees/EmployeeRemover.php`

Import and export column lists stay stable. Add a column only if a current import file would otherwise drop a value the form can now save. Do not rename existing columns.

## Attendance on the profile

One card on the employee profile, for that person only. Today first, then earlier days. Each row: in, out, worked hours, status. Link to the existing `attendance.show` route. Show it only with `attendance.view` and `AccessScope::canAccessEmployee`. Day rules: `docs/attendance/REGISTER.md`.

Who may open the employee list: `docs/roles/NAV-PERMISSIONS.md`.

The list has a Salary action beside View, Edit, and Delete when the person has `salary.view`. It opens that person’s Hours & pay page. Working times and Day and night are not on the employee profile or edit form. They stay on Hours & pay. Rules: `docs/shifts/SCHEDULE.md` and `docs/salary/HOURS-AND-PAY.md`.
