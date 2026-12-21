# Keep Out on the day and salary

Problem this note freezes: the punch log shows an Out, but the day tile and the salary sheet show no Out (or Absent), so pay cuts a full day.

## Root causes that must not return

1. **Empty Calculate lock** — Calculate (or a mass recalculate) created an empty day as `source=manual`. Later device punches could not update that day. Fix: empty days are `device`. An empty `manual` with no clocks and no edit flags still accepts punches.
2. **Door bounce after OUT** — After a real OUT, a face on the IN / `both` door within five minutes same day opened a second open session. Day Out follows the last session, so Out went blank. Fix: that bounce does not open a session.
3. **Post-shift ghost** — A reopen at or after shift end, with no OUT, stayed open after the next morning’s entry and blanked Out. Fix: that ghost is dropped when the next day’s entry already exists. Overnight OT with no next-day entry yet stays open. Mid-shift return still inside stays pending.
4. **`both` door treated like no-role** — Plant IN doors are often `punch_role=both`. They open like IN and use the attendance-span stale edge so the next morning is not swallowed by yesterday’s open session.

## Pairing keys (plant-wide)

- OUT door closes. IN / `both` opens. No-role uses the out window.
- Same-day bounce within 5 minutes after OUT → ignore for a new session.
- Post-shift reopen + next-day entry already in the punch window → do not keep an open ghost.
- Salary and the register read `AttendanceDay` / sessions, not the raw punch list alone. The person page In comes from an entry scan only. An OUT-only day stays Absent. The Out time of that OUT scan may show on the person page, and it does not invent an In.

## Heal

Opening Attendance and Settings rebuild run `healStuckDays` / `rebuildDay` for everyone in scope, not one person. Pending salary sheets recount on open. Approved sheets stay frozen until generate again.

## Example (ATS018 · 3 Dec 2026)

Punches: In 08:38, Out 18:16. After heal: Present, In 08:38, Out 18:16, one closed session. Salary must show that day Present once the pending sheet is opened or regenerated.

## Code

- `App\Services\Operations\AttendanceSessions`
- `App\Services\Devices\DeviceSync`
- Tests: `tests/Feature/AttendanceSessionsTest.php` (bounce, empty manual, post-shift ghost, heal many people)

See also: `docs/attendance/SESSIONS.md`, `docs/attendance/AUTO-CALCULATE.md`, `docs/salary/SHEETS.md`.
