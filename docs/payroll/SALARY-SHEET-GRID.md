# Salary sheet day grid

Screen: `salary-sheets/{id}`. One grid per person, one column per date.

## Header
Under each date a small fraction shows the words **Day** over **Night**, never minutes. A session is night when its IN is from 18:00 to 04:59, otherwise day. A part with no session shows `-`, so a night-only date shows `-` over `Night`. Both stay on the IN date.

## Rows
- Check-In and Check-Out show AM / PM. Attended shows minutes (`535 m`). OT and Sessions show minutes, never hours. OT includes minutes before the shift start and minutes after the shift end.
- Cutoff ₹ shows `−₹9`, with an **i** button. Hover or click it for the reason and minutes.
- OT ₹ shows `+₹1,601`, with an **i** button for the session and extra minutes.
- Net ₹ = Day pay − Cutoff + OT.
- Every rupee in this grid is rounded **up** to a whole rupee (50.1 shows 51). Net is the sum of the rounded parts, so the row adds up on screen.
- The person fact cards use the same titles and the same whole-rupee round-up (`Monthly Salary`, `Hours / Per day`, `Per Day pay`, `Total Salary cutoff`, `Total Overtime pay`, `Total Attended`, …).
- Excel and PDF use the same day grid (sessions, day pay, cutoff, OT, net) and a 3-column Pay summary (Item · Hours · Amount). The old cutoff and overtime detail tables are removed from Excel and PDF. Shared helper: `App\Support\SalarySheetMoney`.

## Sessions row
The cell shows only minutes (`540 m`, or one line per session). Hover or click the **i** icon for the in–out times. That keeps date columns narrow.

## Edit a time
On a pending sheet, a user with `attendance.edit` double-clicks a Check-In or Check-Out cell. A small popup opens with hour, minute and AM/PM, then Save or Cancel. Save asks "Are you sure … Yes / No". The page does not reload: only that person's card and the sheet totals are replaced.

- Route `salary-sheets.line.punch` (POST). Pending sheets only. The date must be inside the sheet.
- Check-In changes the first session's IN. Check-Out changes the last session's OUT, and moves to the next day when it is not after the IN. Middle sessions stay.
- A time typed by hand shows `M` after it in the grid. Only the edited time gets it (`attendance_days.in_edited` / `out_edited`). A day edited on the attendance page marks both times. Run `php artisan migrate` for these two columns.
- The day is saved as a manual correction (`attendance_sessions.source = manual`). No punch is deleted.
- Then the day is recalculated and the person's line is counted again.
- Refused: a check-in at or after the check-out, a check-out with no check-in, a date outside the sheet, a decided sheet.

Related: `docs/attendance/SESSIONS.md`. Tests: `tests/Feature/AttendanceSessionsTest.php`.
