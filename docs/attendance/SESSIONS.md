# Attendance sessions (IN-date rule)

Every IN punch starts a session. The whole session counts on the calendar date of that IN.
The OUT date never decides the attendance date. Nothing is split at 12:00 AM.

| Case | Result |
|---|---|
| 1 Dec 09:00–18:00 and 1 Dec 20:00 → 2 Dec 07:00 | 1 Dec = 9h + 11h = 20h. 2 Dec = 0 |
| 1 Dec 09:00 → 2 Dec 07:00 | 1 Dec = 22h |
| Two normal days | 9h each on its own date |
| 08–12, 13–17, 20:00 → next day 06:00 | 1 Dec = 4h + 4h + 10h = 18h |

## Where it lives

- Table `attendance_sessions` (`employee_id`, `work_date` = IN date, `in_at`, `out_at`, `minutes`, `source` device or manual, punch ids). Unique on `employee_id + in_at`.
- `App\Services\Operations\AttendanceSessions` is the one place that pairs punches.
  `rebuild()` (device), `replaceManual()` (HR), `forDay()` and `forRange()` (readers).
- `DeviceSync::applyDay` calls `rebuild()` inside a transaction. It is safe to run again.
- `AttendanceCalculator` and `PayDayMath` read the sessions. `AttendanceDay.punch_in` is the first IN. `punch_out` is the last session's OUT, or empty while that session is open.

## Pairing rules

- Punches of the window D−2 … D+2 are ordered by time. Gate pass punches (`gate_pass_id`) are left out. A return pass stays inside the session, so that let-out does not become the day’s Out. An approved early-leave machine let-out with no return closes the open session of that date, and `punch_out` is that let-out. If they come back the same day, the session stays open until a later ordinary Out.
- Same-visit collapse is per device. An IN door scan and an OUT door scan a few seconds apart stay two punches. The IN door is always In. The OUT door is always Out.
- An IN with no active session opens one. A second IN while one is active is a duplicate and is ignored.
- An OUT closes the active session. An OUT with nothing active is an orphan and is ignored.
- Device role decides IN or OUT. A device with no role uses the shift-end window. A `both` door is an entry door: it opens sessions like IN and never closes one by role alone.
- A session older than 24 hours cannot be closed. The next IN starts a new one.
- A forgotten OUT never swallows the next shift: an IN or `both` punch after the end of the shift span, or a no-role punch after the next shift start, opens a new session.
- A same-day face on the IN/`both` door within five minutes after that day's OUT is a door bounce. It does not open a second open session that would hide the real Out. An overnight out then morning in may open immediately.
- A same-day reopen at or after the shift end is dropped when the next day's entry already exists. That stops a late face from blanking Out on salary. Overnight OT with no next-day entry yet stays open. A mid-shift return that is still open stays pending.
- A missing OUT stays open (pending). No OUT is ever invented. Open sessions add no minutes.
- An empty Calculate day must not be stored as `manual`. Only HR typed clocks lock the day. An empty `manual` absent with no edit flags still accepts later device punches.

## Overtime

Time before the shift starts, and time after the shift end, is overtime. An early morning IN that continues into the shift still pays those minutes before the start. A whole session that ends before the start is overtime too. It stays on the IN date. A night session after a day shift is all overtime on the day it started. Office gate pass time is taken out. Sunday and holiday rules are unchanged, and overtime still needs the same pay rules as before.

## Cuts

With two or more sessions: late is first IN against the window start, early is the last core session OUT against the window end, and time away between sessions inside the window (outside the break) is a cut shown as "away between sessions". A night session after the window is never a gap.

## Manual fix

HR edits on the day page or the punch form replace the device sessions of that date with one manual session. A manual out earlier than the in means the next day. A later punch never overwrites a manual day that has typed clocks. An empty Calculate absent (no in, no out, no edit flags) still accepts device punches when they arrive.

## Old data

Days with no session rows use one session built from the saved `punch_in` and `punch_out`. No backfill is needed. Saved rows that disagree with a hand-edited day row are ignored.

## Screens

- Attendance day page: tiles (in, out, gate pass, worked, overtime) and a "Sessions and gate passes" table.
- Salary sheet day grid: Sessions, Day pay, Cutoff ₹, Cutoff reason, OT ₹, OT reason, Net ₹. The old cutoff and overtime tables are commented out in the view, not removed. Saved sheets from before this change show empty cells for the new rows.

## Rebuild old dates (Settings)

Opening Attendance or switching the date auto-calculates that day for every visible person (punches rebuild; no-punch people get absent / off / holiday / leave). Full open also heals stuck rows over the last 90 days: empty Calculate manuals that still have punches, punch days with no session, and a same-day open ghost after a closed OUT. Settings still has a card "Rebuild from saved punches" for a From and To range. Pick From and To, press Rebuild sessions. The page calls `settings.rebuild-sessions` once per date, oldest first, and shows progress. Each call rebuilds that date (and the open day before when needed) for every employee who has a punch on it.

- No punch is deleted. Hand-typed clocks stay. Empty Calculate absents unlock and take device punches. Running it twice gives the same rows.
- Punches at the same second keep the order they were saved in (lower id first). An OUT saved before an IN closes, then the IN reopens.
- Needs `settings.manage`. Up to 400 days at a time.
- Code: `DeviceSync::healStuckDays()` and `DeviceSync::rebuildDay()`.

## Deploy

Run `php artisan migrate` (creates `attendance_sessions`).

Tests: `tests/Feature/AttendanceSessionsTest.php`, `tests/Feature/AttendancePageLoadTest.php`.

Key notes: `docs/attendance/AUTO-CALCULATE.md`, `docs/attendance/KEEP-OUT.md`.
