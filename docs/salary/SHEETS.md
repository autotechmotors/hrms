# Salary sheets

Generate pay for one department, multiple selected departments, or **All Departments** at once, for the people you tick, and for a date range of up to 31 days. Generate uses `salary.manage` or `payroll.process`. The people must belong to the selected department(s) and be people the user can already see. Approve and reject use `salary.decide`. Reject needs a reason of at least 3 characters. A sheet that is already decided cannot be decided again.

Screen path and blockers: `docs/salary/PAY-WORKFLOW.md`. Advance month edit: `docs/advances/RECOVERY.md`. Out blank on a day: `docs/attendance/KEEP-OUT.md`.

Open **Payroll → Salary sheets**.

1. Set salary type on the employee profile (`hours` or `piece`). Set the day’s hours and monthly salary under **Hours & pay** for hours-based people. Piece-based people show their date-range attendance in the sheet picker and take direct salary per employee right inside the Pay column of the generate table.
2. The Date range picker opens on this month. Use it to choose the start and end dates (up to 31 days), select one, multiple, or **All Departments** (`Select all` / `Clear` shortcuts or inside the searchable Department multi-select), and check the people to include (both Hours-based and Piece-based people across the selected department(s) can be included together on one sheet). Hours-based people with a monthly amount start ticked. Piece-based people start unticked until a salary ₹ is entered. Hours people with no monthly amount stay unticked; **Salary not set** opens that person on Hours & pay. After the dates and department(s) are set, **Import Excel** on the left of the people search fills piece net salary from a sheet with `Employee ID` and `Net Salary`. The import stays on the page. It writes only piece-based people in the selected department(s). Other departments, hours-based people, unknown IDs, and amounts that are not above zero are skipped and named in the toast. Sample: `salary-sheets.piece-template`. Import: `salary-sheets.piece-import`.
3. Generate. Hours-based selected people require a monthly amount greater than zero, and checked Piece-based people require a positive salary amount (`Salary ₹`); otherwise generate stops with a clear validation message asking to add salary first. If a pending or approved sheet already covers any of those people on overlapping dates, generate warns and waits for Generate anyway. Use **Attendance list** when you only need the attendance report without payroll amounts.
4. Opening a pending sheet recounts it from live attendance, joining, and salary. The accountant approves it, or rejects it with a reason. Super Admin and HR Admin can take the same decision. Open the sheet for the day grid, summary, and full Excel/PDF downloads (including piece work counts and date-range attendance). An Employee login with `salary.view` and without `salary.manage` or `salary.decide` opens the same Salary sheets screen as a view of their own lines only. They do not generate, approve, or download the full sheet. Hours & pay stays closed to that login.
The first page of the full download (the Excel `Summary` tab and the PDF's first table) lists everyone with only `Code`, `Name`, `Bank`, `IFSC Code`, `Account No.`, `Acc. Holder Name`, `Net Salary`, and a net total. Bank details come from the person's active bank account and stay blank when there is none. The per-person tabs and pages after it are unchanged. The PDF starts them on a new page.

5. **Approved Payout Excel**: once a sheet is approved (single employee or group), the **Payout Excel** button appears on Requests rows and the sheet detail header to download a clean 6-column bank transfer Excel (`Employee Code`, `Name`, `IFSC Code`, `Account Holder Name`, `Account Number`, `Net Salary`) with no cutoff or extra columns. A zero or negative net stays off that file. **Prepare bank file** on the same approved sheet opens Bank with that sheet already picked.

## Decision

A new sheet is Pending. Approve accepts the pay. Reject does not save unless a reason is written. The reason stays on the request and in the notification. A decided request cannot be decided again. Generate a new sheet if the pay should be sent once more.

## Net pay change

After generate, open the sheet. Each person has their own counted net (earned + overtime pay − advances − other deductions). Change net is person-wise only, never for the whole bulk at once. A new net and a reason of at least 3 characters are required. The counted net, overtime pay, advances, and cuts stay visible. The final net on the sheet, Excel, and PDF is the changed amount, with the reason. Only a pending sheet can change. `salary.manage` or `payroll.process` may change it.

## Counting

Day pay is the monthly salary divided by the real number of days in that month. A 30-day month divides by 30. A 31-day month divides by 31. February divides by 28, or 29 in a leap year. Sundays and holidays stay in that length.

Completing the Sunday window pays the same day amount as completing the Monday to Saturday window. Minutes before the window start are overtime. Time inside the shift is not overtime. Factory time is not overtime.

Cutoff uses the clock window from Hours & pay, not a second salary column. Late minutes are the clock in minus the window start, minus `attendance_rules.grace_minutes`. Grace does not apply to an early out. Early minutes are the window end minus the clock out, and a slice inside that date’s break is not early. The minute rate is the day pay divided by that person’s Monday–Saturday window of the same kind. A day 08:00–19:00 is 660 minutes. A day 09:00–18:00 is 540. A night date uses that person’s night Monday–Saturday length. Sunday uses that same length, not the Sunday window. Completing Sunday 08:00–13:00 pays the same day amount as completing Monday 08:00–19:00. A 30-minute late in on that Sunday cuts day pay × 30 / 660. No in and no out on a Sunday that is on cuts the whole day and shows absent. The cut is never more than that day’s pay.

Overtime is a separate line. It does not change late, early, or a personal cutoff. Minutes before that date’s window start are overtime, including an early morning IN that continues into the shift. If the out face is after that date’s window end, every minute from that end until the out is overtime. In at 10:00 on 24 Nov and out at 07:00 on 25 Nov, with the weekday ending at 18:00, is 60 late minutes and overtime from 24 Nov 18:00 through 25 Nov 07:00. In at 08:48 with a 09:00 start pays 12 overtime minutes on top of the day. Sunday on uses the Sunday window end (for example after 13:00 when Sunday is 08:00–13:00): completing 08:00–13:00 pays the full day; out at 15:00 adds overtime from 13:00 to 15:00. The hour rate still uses the Monday–Saturday length, not the short Sunday window. A 09:00–18:00 person is 9 hours. If one hour is 100, nine extra hours are 900. A 30-day month divides by 30. A 31-day month divides by 31. Overtime pay is the extra hours times that hour rate. The sheet, the Excel file, and the PDF list each day with the shift end, the out time, the extra hours, the rupees, and the total. A saved sheet picks this up only when it is generated again.

- A day before the joining date pays nothing and shows status `BJ`. A person with no monthly salary yet on that date pays nothing and shows status `NS`. Attendance in/out can still show on those days. Hours & pay defaults the salary start date to the joining date.
- Sunday off, when that date’s shift does not work Sunday, pays the full day and shows N. No punch is required.
- Office work that is still outside counts the clock end as the out, so those minutes are not early leave. Personal minutes outside the break are added to early leave.
- No punch on a working day cuts the whole day and is shown as absent.
- A public holiday, a person’s own paid day, and approved leave with no cutoff pay the full day with no cutoff. The day grid names a company holiday with the reason that was saved.
- A cutoff holiday pays nothing for that day, for every role. The day grid says `Company holiday · {name} · cutoff`.
- Approved leave with salary cutoff pays nothing for those days. The day grid says which leave it was.
- A granted gate pass shows on that day even when the cut is zero: type, out, in, and “no cutoff” or the minutes cut. The sheet, the Excel file, and the PDF use that same text. Pending and rejected passes are not shown.
- Each cut is listed with the date, window, in, out, minutes, rupees, and the reason: late, left early, absent, paid holiday, or holiday cutoff.
- An approved advance stays outstanding after its given date. The sheet plans a recovery for each open advance, defaulting to what this month can pay. A pending sheet can change that amount. The rest carries to the next sheet. Approving posts the recovery. Closing an advance leaves it off later sheets. A completed or closed advance is not deducted again. Details: `docs/advances/RECOVERY.md`.
- Advances are the only extra deduction. They come off the earned pay, not off a salary structure. Net pay stays negative when a reviewed deduction is higher than payable salary.

See `docs/prompts/HRMS-PAY-DAYS.md`.

Pending sheets recount when opened. Approved sheets stay frozen if attendance is edited later, or if a pay rule such as early overtime changes. Opening an approved sheet that no longer matches the live count shows **Needs regenerate**. Generate a new sheet to pick up new punches, leave, advances, or rule changes.

Approving a sheet posts the planned advance recoveries. There is no separate payroll run.

## Demo

`PlantTreeSeeder` keeps one Plant department and 24 people: Director, two Heads, four Managers, and the people under those managers. September, October, and 1–20 November have attendance. The cases cover day, night, a month that changes shift, late, early leave, a missing out, absence, paid leave, cutoff leave, a personal gate pass, factory work, a company cutoff day, and advances. September is approved, so that advance is completed. October and November stay pending.
