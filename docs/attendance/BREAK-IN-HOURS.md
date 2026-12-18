# Break stays in working hours

A scheduled break (for example 13:00–14:00 inside a 09:00–18:00 shift) does **not** come off attended time.

| Window | Break | Attended |
|---|---|---|
| 09:00–18:00 | 13:00–14:00 | 9 hours |
| 08:00–19:00 | 13:00–14:00 | 11 hours |

`hours_per_day` and `standard_minutes` were already the outer window length (9). `AttendanceCalculator` now keeps the same rule for `minutes_worked`: gross punch time minus personal gate-pass minutes only.

## What break is still for

- A personal gate pass that sits fully inside the break cuts nothing.
- Minutes of that pass outside the break are a salary cutoff.
- Early leave that overlaps the break still uses `minutesOutsideBreak` so the free break slice is not cut twice.

## Where it shows

Attendance day/list, salary sheet attended totals, Excel and PDF Pay summary, and dashboard pulse all read `minutes_worked` / `attended_minutes`. Pending salary sheets refresh from live attendance on open. Rebuild sessions on Settings also recalculates days.

Related: `docs/salary/HOURS-AND-PAY.md`.
