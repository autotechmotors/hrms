# Reports

The reports screen stays a read of data the user may already see. Do not add a report that ignores `AccessScope`.

## Counting

The month filter and the department filter stay on the page. Counts are for people in `visibleTo` who are not on an exit status, for that calendar month. Days before joining are skipped.

- Present is a working day that the pay math marks P.
- Absent is a working day the pay math marks absent. That cuts a full day of pay.
- A Sunday that this shift does not work is counted as a night-Sunday off, not as present and not as absent. It pays the day.
- Paid holidays are company public holidays and one person’s paid day. A cutoff holiday is not a paid holiday. It cuts that day. They are not leave.
- Approved leave is counted by type. Paid leave is separate from unpaid leave.
- Late and left-early minutes use that person’s day or night window for that date, then the Monday–Saturday minute rate.
- Salary cutoff is those minutes plus absent and unpaid leave, in rupees. The report uses one amount: the latest `employee_salaries.gross_monthly` whose start date is on or before the last day of the month, divided by the real days in the month. A salary sheet is different: each day uses the amount already effective on that day. See `docs/prompts/HRMS-PAY-DAYS.md`.
- The attention list is the 20 people with the highest cutoff who also have an absence, a late minute, or an early minute.
- There is no payroll run on this screen.

## Code

- `app/Http/Controllers/Operations/ReportController.php`
- Route: `reports.index`

## Menu

View uses `reports.view`. HR Admin and Director keep it inside their current scope. Manager does not gain it unless `docs/roles/NAV-PERMISSIONS.md` is changed first.

## Dashboard Scope & Multi-Chart Analytics

- `app/Http/Controllers/DashboardController.php` + `resources/views/dashboard/_panel.blade.php` power the home dashboard via AJAX (`partial=1`).
- **Role-Based Scope & Switcher**:
  - Users linked to an Employee record with zero assigned subordinates (`managedEmployeeIds` empty) only see their own personal **Self** metrics and **My Daily Attendance Log** — the `Self` / `Assign Employees` buttons next to the date filter stay hidden.
  - Users with assigned subordinates (`managedEmployeeIds` non-empty, or linked HR/Super Admins with company staff) see the **`Self` | `Assign Employees`** switcher beside the date filter and default to **`Assign Employees`** (covering strictly their assigned reporting tree for non-admins, or company-wide visible scope for HR/Super Admin).
- **Today cards**: Total employees is the active people in the current scope. A person on an exit status is not in that number, and a blocked person is not in that number either. Before the cards are counted, every active person in scope who has no row for today gets that day calculated. Present today is present, late, and half day. Absent today is the people marked absent. A blocked person is left out of Present today and Absent today. Super Admin, HR Admin, Director, and Head also see a Blocked card with how many blocked people are still employed in the current scope. That card is hidden from Manager and every other login that may not see blocked people (`docs/employees/BLOCKED.md`).
- **Analytics Panels**: Date filter presets (`Today`, `7 days`, `30 days`, `Month`, Flatpickr custom range) + optional Department filter drive live KPI cards, day-wise multi-mode SVG charts (`Wave Area` cubic splines, `Stem Lollipops`, `Intensity Grid` via `App\Support\DashboardCharts`), rounded-cap SVG radial ring Attendance Mix, diverging butterfly Leave & Gate Pass comparison, semicircle SVG Day/Night + Machine/Manual gauge, clickable circular Department score tiles, and Role lollipop lanes.

## Visual

Charts and tables sit on solid cards. Under 700px, tables scroll inside `.tw`. Chrome follows `docs/prompts/HRMS-LIQUID-GLASS.md`.
