# Auto Calculate

The attendance day must fill itself. Do not leave the plant on **Not calculated** until someone presses Calculate.

## When it runs

| Trigger | What happens |
|---|---|
| Device punch lands | `DeviceSync` rebuilds that day (and the open day before when needed), then recalculates |
| Open Attendance (full page) | Auto-calculates the open date for every visible person, then heals stuck sessions for the last 90 days |
| Switch date (ajax `partial=1`) | Auto-calculates that date for every visible person |
| Open one person’s attendance | Fills every date of that month for that person, from the joining date through today. An absent day with no punch is listed. A date that already has its row is left alone. |
| Calculate button | Force recount for the open date, on the same page (ajax + toast). No layout reload |

## What “calculate” means for one date

1. People with punches: rebuild sessions from devices, write `punch_in` / `punch_out`, status, worked minutes.
2. People still without a day row: mark absent, weekly off, holiday, or leave from the same calculator rules.
3. Empty Calculate rows are stored as `device`, never as `manual`. Only HR typed clocks lock a day.

## Stuck heal (full open + Settings)

`DeviceSync::healStuckDays()` rebuilds:

- Empty `manual` absents that still have punches (no typed clocks, no edit flags)
- Punch days that have an IN and no session row
- Same-day open ghost after a closed OUT (when pairing rules drop it)
- A punch on the IN door stored as Out, or a punch on the OUT door stored as In

Settings → Rebuild from saved punches still runs date by date for a chosen range.

## Code

- `AttendanceController::ensureOpenDate()`
- `DeviceSync::rebuildDay()`, `DeviceSync::healStuckDays()`
- `AttendanceCalculator` — source defaults to `device`, not `manual`
- Calculate route: `attendance.recalculate` (JSON when ajax)

## Do not

- Invent OUT times.
- Overwrite hand-typed M days that have clocks or edit flags.
- Recalculate every filter keystroke beyond filling missing rows for the open date.
- Cache day HTML in the PWA.

See also: `docs/attendance/REGISTER.md`, `docs/attendance/SESSIONS.md`, `docs/attendance/KEEP-OUT.md`.
