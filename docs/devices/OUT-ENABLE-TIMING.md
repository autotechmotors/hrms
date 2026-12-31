# OUT enable timing

Settings **Minutes before out** (`company_settings.out_inactive_minutes`) is the company fallback. Hours & pay can save a department value on `department_work_hours.out_inactive_minutes`. Blank uses the company value. The employee’s assigned department is the one that counts.

OUT opens at:

- shift end minus that department buffer, using that person’s own day or night window
- an approved gate pass out time minus those same minutes

If the pass is saved when the out time is already here, already past, or inside the buffer, OUT opens on that save. A later out time opens at out time minus the buffer. The pass still ends at `expires_at`.

A 19:30 shift with 10 minutes opens at 19:20. A 12:10 pass with 10 minutes opens at 12:00. Night 21:00–06:00 with 10 minutes opens at 05:50. The pass still expires at its own end time.

The window is read from the latest saved shift each time. Saving hours, a day or night month, a department clock, or a roster writes that person’s OUT at once. A change from 18:00 to 12:20 moves the open time to 12:10 and drops the old 17:50 open. No Gate Pass is needed for the new shift window. A later save replaces the earlier window. There is no queued job for the old end time.

`faces:sync` runs every minute. It writes people whose saved OUT switch, last terminal read, or failed retry no longer matches that rule, or whose approved pass is inside the window and still closed. A successful Hikvision SetUp is stored only after the terminal answers. A failed write is logged and tried again the next minute. The mutex name is stable across Windows and Linux, and `withoutOverlapping(5)` drops a stuck run after five minutes so the next minute can continue. Cache clear is not the recovery. See `docs/devices/OUT-DOOR-SYNC.md`.

A server runs `php artisan schedule:run` every minute. The office PC can run `php artisan schedule:work`. Times are compared in Asia/Kolkata.

Door labels stay in `docs/devices/IN-OUT-MACHINES.md`. Pass pay stays in `docs/attendance/GATE-PASS.md`.
