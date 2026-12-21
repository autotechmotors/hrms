# Pay workflow (screen path)

Master → punches → day close → salary sheet → approve → bank. Live UI and `visibleTo` stay. This note lists the screen behaviours that keep that path clean.

## Hours & pay

- Filter **No salary** for hours people (and people with no type) who have no monthly amount effective today.
- From salary generate, **Salary not set** opens that person on Hours & pay.

## Attendance

- Filter **Missing OUT** (IN and no OUT, or an open session).
- Opening the register or switching the date auto-calculates that day. See `docs/attendance/AUTO-CALCULATE.md`.
- Early morning IN before the window start pays overtime. See `docs/prompts/HRMS-OUT-OVERTIME.md` and `docs/attendance/SESSIONS.md`.
- Out on the punch log must land on the day and the sheet. See `docs/attendance/KEEP-OUT.md`.

## Salary sheets

- Generate date range defaults to this month.
- Hours people with a monthly amount start ticked. Piece people stay unticked until Salary ₹ is entered.
- Overlap with a pending or approved sheet for the same people and dates warns; Generate anyway continues.
- Pending sheets recount on open. Approved sheets stay frozen. If live pay no longer matches, show **Needs regenerate**.

## Advance recovery

Month-wise edit on the pending sheet, confirm, carry-forward, history on the employee profile. Bank skips zero or negative net. See `docs/advances/RECOVERY.md`.

## Bank

- After approve, **Prepare bank file** on the sheet opens Bank with that sheet picked.
- Download splits **Ready** and **Missing bank**.
- Sample Bank / sample IFSC cannot prepare a file. Save the real company debit account first.
- See `docs/bank/TRANSFERS.md`.

## Do not

- Redesign payroll math or invent a second attendance engine.
- Auto-tick piece people with empty pay.
- Let an approved sheet silently change when punches or OT rules change.
