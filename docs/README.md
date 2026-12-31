# Docs

Brand assets, system prompts, and module notes each have one place. One topic per file. A new note gets a new file. It does not get appended to a file that already exists.

| Kind | Path | File name |
|---|---|---|
| Brand assets | `docs/brand/` | `app-icon.png` only |
| System prompts | `docs/prompts/` | `HRMS-<TOPIC>.md` |
| Module notes | `docs/<module>/<TOPIC>.md` | Upper kebab, one topic |

Start at `docs/prompts/HRMS-SYSTEM.md`. Then open only the module file for the screen you are changing.

## System prompts

| File | Topic |
|---|---|
| `docs/prompts/HRMS-SYSTEM.md` | How to use these notes |
| `docs/prompts/HRMS-FREEZE.md` | Behaviour that must keep working |
| `docs/prompts/HRMS-BRAND.md` | App icon and colour tokens |
| `docs/prompts/HRMS-LIQUID-GLASS.md` | iPhone liquid-glass chrome and breakpoints |
| `docs/prompts/HRMS-PWA.md` | Installable app shell |
| `docs/prompts/HRMS-ORIENTATION.md` | Phone portrait keeps the mobile UI; landscape uses the desktop shell |
| `docs/prompts/HRMS-WORK-ORDER.md` | Order of work and done check |
| `docs/prompts/HRMS-LIVE-UI.md` | Ajax, jQuery, and Livewire without a full page load |
| `docs/prompts/HRMS-PAY-DAYS.md` | Per person clocks, Sunday, day or night, and gate-pass cutoff |
| `docs/prompts/HRMS-OUT-OVERTIME.md` | Gate pass column, OUT face window, and overtime after shift end |
| `docs/prompts/HRMS-LOCALE.md` | English, Hindi, and Gujarati for static words |
| `docs/prompts/HRMS-ERRORS.md` | Error pages for every HTTP code |
| `docs/prompts/HRMS-DATE-PICKER.md` | Seven-column Flatpickr calendar |

## Module notes

| Module folder | File | Topic |
|---|---|---|
| `auth` | `SIGN-IN.md` | Login, logout, authenticator |
| `auth` | `PASSWORD-RESET.md` | Forgot password email and new password |
| `roles` | `NAV-PERMISSIONS.md` | Which role sees which module |
| `roles` | `PERMISSION-MODULES.md` | Role form modules: view / create / edit / delete |
| `roles` | `STAFF-ROLES.md` | Self-service for every staff role, such as Worker |
| `employees` | `PROFILE.md` | Employee profile fields and the attendance card |
| `employees` | `FORM-LAYOUT.md` | Single-view employee form with a bank and documents sidebar |
| `employees` | `SALARY-TYPE-FILTER.md` | Salary and Piece filter on the Employees list |
| `employees` | `SELF-SERVICE.md` | Employee login: own salary, advances, bank, and documents |
| `employees` | `PARENT-ROLE.md` | Role on the employee form, and who appears as Parent |
| `employees` | `ASSIGNABLE.md` | View scope vs create select: self plus people under you |
| `employees` | `ORG-CHART.md` | Reporting tree under People, with photo, role, and department |
| `employees` | `AUTO-BLOCK.md` | IN / OUT switches (On = Open, Off = Suspended or Closed) and auto-suspend after idle days |
| `employees` | `OUT-LOCK-PAUSE.md` | Super Admin Pause OUT lock: all employees, or one employee ID |
| `employees` | `BLOCKED.md` | What the Blocked switch closes, and who can still see blocked people |
| `employees` | `DEV-SALARY-ANALYTICS.md` | Dev-mode salary column, sort/range filters, and filtered analytics cards |
| `employees` | `NOTES.md` | Hierarchy employee notes: downward delivery and Head/Owner notifications |
| `attendance` | `REGISTER.md` | Past and current day, phone, worked hours |
| `attendance` | `TEST-PUNCH.md` | Super Admin Punch IN and Punch OUT from one employee's attendance |
| `attendance` | `GATE-PASS.md` | Gate pass request, approval, and office-work hours |
| `attendance` | `GATE-PASS-CUTOFF.md` | Approve box: cut or keep working hours for a personal pass, break note |
| `attendance` | `GATE-PASS-GO-LIVE.md` | Gate pass start-up: on/off values, device roles, server and first checks |
| `attendance` | `SESSIONS.md` | IN-date sessions: pairing rules, cross-midnight, overtime, gap cut, manual fix, day and salary views |
| `attendance` | `AUTO-CALCULATE.md` | Open date and punches auto-fill the day; Calculate is force recount only |
| `attendance` | `KEEP-OUT.md` | Out on the punch log must stay on the day and salary sheet |
| `attendance` | `DOOR-CLOCKS.md` | In from the entry door, Out from the OUT door, duplicate OUT Thank you |
| `attendance` | `BREAK-IN-HOURS.md` | Scheduled break stays in attended hours; free zone for personal gate pass only |
| `shifts` | `ROSTERS.md` | Shifts and rosters |
| `shifts` | `SCHEDULE.md` | Day and night by date for one person |
| `leave` | `REQUESTS.md` | Leave types and decisions |
| `leave` | `SCREEN.md` | Leave screen files and small-screen layout |
| `holidays` | `CALENDAR.md` | Holiday calendar |
| `payroll` | `RUNS.md` | Payroll run screen removed; salary sheets own the pay |
| `payroll` | `SALARY-SHEET-GRID.md` | Day grid: day/night header, AM/PM, rupee info cards, round-up, double-click time edit |
| `salary` | `STRUCTURES.md` | Salary Structures screen removed; amount is on Hours & pay |
| `salary` | `HOURS-AND-PAY.md` | Department hours, a person’s own hours, and monthly salary |
| `salary` | `SHEETS.md` | Generate a salary sheet for a department, people, and date range |
| `salary` | `SLIPS.md` | Single-month payslips and multi-month certificates on AutoTech letterhead |
| `salary` | `PAY-WORKFLOW.md` | Screen path: Hours & pay → attendance → sheet → approve → bank |
| `advances` | `DEDUCTIONS.md` | Advances and deductions |
| `advances` | `RECOVERY.md` | Month-wise advance recovery, edit, and history |
| `advances` | `RECORDS.md` | Advance records by person, month deductions, and employee history |
| `devices` | `TERMINALS.md` | Device hub (Hikvision) |
| `devices` | `IN-OUT-MACHINES.md` | IN and OUT door wiring, which scans count, and what must not change |
| `devices` | `OUT-ENABLE-TIMING.md` | When OUT opens from Minutes before out, for the shift end and a gate pass |
| `devices` | `OUT-DOOR-REALTIME.md` | Immediate OUT rewrite after a pass, shift, or Pause OUT lock save |
| `devices` | `OUT-DOOR-SYNC.md` | Why OUT sync stopped, and how the minute job recovers without clearing cache |
| `devices` | `DEPARTMENT-OUT-BUFFER.md` | Department Minutes before out, with the company value as fallback |
| `devices` | `MISSING-PUNCH-SYNC.md` | Settings sync: machine scans missing in HRMS, date range |
| `reports` | `ANALYTICS.md` | Reports |
| `bank` | `TRANSFERS.md` | Bank accounts and transfer batches |
| `bank` | `EMPLOYEE-ACCOUNTS.md` | How an employee bank account is saved and shown |
| `users` | `ACCOUNTS.md` | Logins are created from the employee |
| `roles` | `SEPARATION.md` | Permission plus AccessScope; what must not leak |
| `organization` | `DEPARTMENTS.md` | Departments |
| `organization` | `EMPLOYEE-TYPES.md` | Categories (employment types) |
| `organization` | `STATUSES.md` | Employment statuses |
<!-- | `organization` | `FINANCIAL-YEARS.md` | Financial years | -->
| `organization` | `WORK-CALENDARS.md` | Work calendars |
| `organization` | `CUSTOM-FIELDS.md` | Custom fields |
<!-- | `organization` | `BRANDING.md` | Company branding screen | -->
| `organization` | `AUDIT-LOGS.md` | Read-only audit log |

Allowed module folders: `employees`, `attendance`, `shifts`, `leave`, `holidays`, `payroll`, `salary`, `advances`, `devices`, `reports`, `bank`, `users`, `roles`, `organization`, `auth`.

A new product module gets a new folder in that list, one `<TOPIC>.md` inside it, and a new row in this index. Cursor rule: `.cursor/rules/hrms-liquid-glass.mdc`.
