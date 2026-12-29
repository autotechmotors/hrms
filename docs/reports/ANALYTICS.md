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

## Dashboard Scope & Primary Liquid Glass Live Analytics

- `app/Http/Controllers/DashboardController.php` + `resources/views/dashboard/_panel.blade.php` + `resources/views/dashboard.blade.php` power the home dashboard via AJAX (`partial=1`) and live 5-second incremental polling (`partial=1&since=<dashStamp>` returning `{ unchanged: true }` when fingerprints match, or fresh HTML when active attendance, leave, gate-pass, or active employee records change).
- **Active Users Only**: All dashboard headcounts, `Assign Employees` counts, department filter options, attendance totals, leave/gate-pass summaries, **Employees by department**, and **Workforce by Role** strictly filter to active employees (`is_blocked = false`, non-exit active `employmentStatus`, and active linked `user.is_active = true`). Exited, blocked, and deactivated accounts stay out of live metrics.
- **Role-Based Scope & Switcher**:
  - Users linked to an Employee record with zero active assigned subordinates (`activeManagedIds` empty) only see their own personal **Self** metrics — the `Self` / `Assign Employees` buttons next to the date filter stay hidden.
  - Users with active assigned subordinates (`activeManagedIds` non-empty, or linked HR/Super Admins with active company staff) see the **`Self` | `Assign Employees`** switcher beside the date filter and default to **`Assign Employees`** (covering strictly their active reporting tree for non-admins, or company-wide visible active scope for HR/Super Admin).
- **Only 4 KPI Cards (`Present`, `Absent`, `Leave`, `Gate Pass`)**: Both Self and Team/Org views render strictly these four KPI cards in pure numeric `present / total` counts (no `%` labels, and no `Total employees`, `Blocked`, `Range Rate`, `Worked Time`, or `Shift` cards). Before counting today, every active person in scope without a row gets today calculated.
- **Primary Liquid Glass Cards**: Styled with Autotech primary color (`--ac: #E10613`) and frosted glass (`.dp-frost-card`, `.dp-live-pill`), featuring **Attendance mix** (partitioned donut chart with no `half_day` double-counting and `present / total` center ratio), **Leave & Gate Pass Analysis**, and—when not in Self View—**Employees by department** (`present / total` progress bars, clickable to filter by department) and **Workforce by Role** (`present / total` progress bars). Removed legacy panels (`dp-chart-card`, `Day and night & Source`, `My Daily Attendance Log`, `Seven-day numbers` / `.da-days`, `Employees in Scope`, and `Recent activity`) stay absent across all roles and views.

## Visual

Cards use primary-tinted frosted liquid glass (`.dp-frost-card`) with dark-theme and reduced-transparency fallbacks, responsive across desktop, tablet, and phone viewports (`docs/prompts/HRMS-LIQUID-GLASS.md`).
