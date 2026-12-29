 
  # Employee profile

Keep the current employee record working: identity, email, phone, department, employment category, status, manager, joining, probation, notice, photograph, custom fields, movement history, documents, bank accounts, device credentials, block, exit, import, and export. Access Credentials asks which face terminal to use, then sends the face, finger, card, or password only to that machine. Sync face & finger is on the employee detail and on each row of the employee list. The list bulk bar can run it for the selected people, or for everyone in the current filter, one person at a time, without leaving the page. It copies whatever face and fingerprints exist onto both the IN and OUT terminals (and this record), same on both doors, including overwrite. The payout account on this profile is the person’s account for salary. Company bank accounts stay on `/bank`: `docs/bank/TRANSFERS.md`.

Super Admin and HR Admin can edit, update, and delete a profile. Anyone else can open only their own row and the people assigned under them, and cannot edit those profiles. The person themself, and a parent of that person, may add bank details and documents. See `docs/employees/SELF-SERVICE.md`.

Deleting a person removes their related rows across the system: attendance, punches, credentials, documents and files, bank accounts, exits, employment events, leave, gate passes, advances, salaries, hours, shift spans, holidays, salary-sheet lines, payroll items, payment lines, device links, photograph, and their staff login (roles, scopes, notifications). People who reported to them keep their rows with an empty parent. The last active Super Admin cannot be deleted. Device faces are dropped after the database commit (`EmployeeRemover`).

Do not add a second employee screen. Fill the holes on the existing Identity, Contact, and Placement cards. The profile also shows Advance history when the login can view advances or salary. That history stays after a recovery is completed. The history sits in the wide column, with the totals and one horizontal table of every advance and its posted recoveries. See `docs/advances/RECOVERY.md`.

A saved bank account whose bank name is blank still shows the bank named by the IFSC. Import does the same when the sheet has the account and IFSC and the bank cell is empty. An account with no IFSC is not saved.

## Fields on the form

These are on the employee form and are saved with the employee.

- `alternate_phone`
- `confirmation_date`
- `address`, `city`, `state`, `postal_code`
- `salary_type` — `hours` (Hours based) or `piece` (Piece based). Required on create and edit. Piece based people stay on attendance only and are not put on salary sheets. Hours based people need a monthly amount on Hours & pay before generate.
- `employee_code` and `login_password` — Editable in Identity on both create and edit (`employees/check-code` checks uniqueness and returns `department_match` live via jQuery AJAX without page reload, auto-filling the `Department` Select2 field on create whenever not manually overridden; clearing the ID or resetting Department re-enables auto-fill). Leaving them blank on create auto-generates them; leaving `login_password` blank on edit keeps the existing password. Changing `employee_code` also updates device terminal links and drops the old ID from active terminals before pushing the updated code.
- Bank account — beneficiary, bank, account number, IFSC, branch, effective from. Optional on create and edit (fields stay blank when unset with no minimum-length or cross-field required blockers so create/edit saves cleanly without bank details). Saving a changed account keeps the previous row as history and defaults empty beneficiary/effective date when omitted. Also editable from the profile when `employees.edit` or `bank_accounts.manage` is allowed.

## List & Search

- Employee list search (`Employee::scopeSearch`) splits multi-word queries by spaces so full name combinations (`first_name`, `middle_name`, `last_name`), `employee_code`, `email`, and phone/alternate phone match consistently across Employees and related modules.
- In the Employees list (`employees/_list.blade.php`), each row displays the employee's department, shift (`Day`/`Night`), and mobile number (`phone`) directly underneath the name in the Employee column, stacked **Status** + pay type (`Fixed` for hours-based / `Piece` for piece-based) without adding horizontal table scroll, full `employee_code`, and masked `generated_password` (`****xyz` via `Employee::maskCredential`) with full-value copy buttons (`partials/copy-field.blade.php`).
- **Sidebar employee tree (`employees.sidebar-tree`)**: The Employees row starts closed. Opening it lazy-loads Active (not blocked), Inactive (blocked), and All Employees. Inactive is listed only when the login may see blocked people (`docs/employees/BLOCKED.md`). Each of those opens the departments, and each department opens the roles that belong to it, with counts. People without a role stay out of those groups and still count in the status total. A click filters `/employees` with `blocked`, `department_id`, and `role_id` via AJAX, or navigates when the current screen is not the employee list.
- **Parent & Assigned Tree Popup**: The Employees list includes a compact **Parent** column (parent full name + Employee ID without avatar, `-` when unset) and an **Assigned** count column showing total direct + indirect subordinates (`EmployeeController::assignedTeam`, `GET employees/{employee}/assigned`). Clicking a count loads an interactive nested parent-child tree modal via jQuery AJAX with role/department summary chips and live filtering.
- **IN / OUT Door Toggles (`_door-switch.blade.php`)**: On the Employees list, the **IN** and **OUT** columns use positive polarity switches where **On (checked / green)** means the door is Open and working (`in_suspended = false`, `out_door_closed = false`) and **Off (unchecked / red)** means Suspended or Closed (`in_suspended = true`, `out_door_closed = true`). See `docs/employees/AUTO-BLOCK.md`.
- **Bulk Role, Parent & Conditional Assign Person (`employees.bulk-assign`, `employees.bulk-assign.options`)**: Users with `employees.edit` can tick selected rows, **This page**, or **Everyone in this filter** and open **Assign Role / Parent / Person** above the list (bulk Department selection is removed since departments auto-assign from Employee ID). Searchable Select2 controls let them bulk-update Role (synced via `EmployeeLoginService` to `user.roles` & `UserScope`, or cleared) and Parent / Reporting Manager (shown when keeping existing role or choosing a `has_parent` role). When the selected role (or checked row under `Keep existing role`) has `Child` (`has_child`) enabled, an **Assign Person** multi-select appears (lazy-loaded via `GET /employees/bulk-assign`) so HR can assign multiple subordinates under that single parent employee with `EmploymentEvent` transfer logs, cycle guards, and company checks — all via jQuery AJAX without page reload while refreshing the table, dropdown options, and sidebar tree.

## Import & Export (Round-Trip Upsert)

- **Unified Schema (`EmployeeImporter::HEADERS` & `EmployeeExporter`)**: Both Export and Sample Download use the same 29-column structure (`employee_id`, `first_name`, `middle_name`, `last_name`, `email`, `phone`, `alternate_phone`, `gender`, `date_of_birth`, `joining_date`, `address`, `city`, `state`, `postal_code`, `department_code`, `employee_type_code`, `employment_status_code`, `role`, `reporting_manager_id`, `salary_type` [`hours`/`piece`], `salary`, `starts_on`, `bank_holder_name`, `bank`, `account_number`, `ifsc`, `branch`, `effective_from`, `blood_group`), with header aliases (`employe_id`, `employee_code`, `department`, `employee_type`, `employment_status`, `role_name`, `bankholder_name`, `acccount_number`, `efective_from`, `salarytype-value`, etc.) supported automatically. Export and Sample output the full names in `department_code`, `employee_type_code`, `employment_status_code`, and `role` (resolved via `role_id` with fallback to user roles), and Import validates and resolves full names (with code/slug/id fallback).
- **Demo Sample Workbook (`/employees/import/template`)**: Generates a styled `.xlsx` containing 2 realistic demo rows (Hours-based with salary/bank/blood group + Piece-based) and a **Guide & Codes** sheet showing live active company departments, categories, statuses, and system roles by full name.
- **Same `employee_id` Updates Existing Record**: Re-importing a matching `employee_id` updates that employee in place (profile, address, placement, `blood_group` custom field, `EmployeeSalary`, and `EmployeeBankAccount`) without creating a duplicate employee or duplicating bank/salary history when unchanged. Blank optional cells preserve existing values on update. A row with account number and IFSC and a blank bank name still saves the account. The bank name comes from the IFSC. A long account number that Excel stored as a number is saved as the full digits.
- **Export Employee ID & Password (`employees.credentials.export`, `employees.credentials.export.preview`)**: From `/employees`, users with `employees.import_export` can open **Export ID & Password** popup, choose **All departments** or a searchable **Single department** (and Active / All employee status), preview matching employee + password counts live via jQuery AJAX, and download a styled `.xlsx` sheet containing strictly `Employee Name`, `Employee ID`, and plaintext `Password` (auto-generating any missing logins/passwords first when checked) strictly scoped by `visibleTo`.
- **jQuery / AJAX Import UI (`/employees/import`)**: Supports drag-and-drop upload (unlimited multi-row spreadsheets up to 10 MB), Smart Update & Format Guide (displaying departments, categories, statuses, roles, and allowed blood groups), AJAX `dry_run=1` preview, staged `prepare=1` + chunked `batch_token` execution with live progress bar/KPIs, lazy-loaded 25-row incremental preview/status rendering, and filtered `/employees` exports.

## Code

- `resources/views/employees/form.blade.php`
- `resources/views/employees/import.blade.php`
- `resources/views/employees/show.blade.php`
- `app/Models/Employee.php`
- `app/Http/Requests/EmployeeRequest.php`
- `app/Services/Employees/EmployeeService.php`
- `app/Services/Employees/EmployeeImporter.php`
- `app/Services/Employees/EmployeeExporter.php`
- `app/Services/Employees/EmployeeRemover.php`

## Attendance on the profile

One card on the employee profile, for that person only. Today first, then earlier days. Each row: in, out, worked hours, status. Link to the existing `attendance.show` route. Show it only with `attendance.view` and `AccessScope::canAccessEmployee`. Day rules: `docs/attendance/REGISTER.md`.

Who may open the employee list: `docs/roles/NAV-PERMISSIONS.md`.

The list has a Salary action beside View, Edit, and Delete when the person has `salary.view`. It opens that person’s Hours & pay page. Working times and Day and night are not on the employee profile or edit form. They stay on Hours & pay. Rules: `docs/shifts/SCHEDULE.md` and `docs/salary/HOURS-AND-PAY.md`.
