# OUT enable timing

Settings **Minutes before out** (`company_settings.out_inactive_minutes`) is the only buffer. Do not add a second field.

OUT opens at:

- shift end minus those minutes, using that person’s own day or night window
- an approved gate pass out time minus those same minutes

A 19:30 shift with 10 minutes opens at 19:20. A 12:10 pass with 10 minutes opens at 12:00. Night 21:00–06:00 with 10 minutes opens at 05:50. The pass still expires at its own end time.

`faces:sync` runs every minute. It writes only people whose saved OUT switch no longer matches that rule, or whose approved pass is inside the window and still closed. A successful Hikvision SetUp is stored only after the terminal answers. A failed write is logged and tried again the next minute. `withoutOverlapping(5)` drops a stuck run after five minutes so the next minute can continue.

A server runs `php artisan schedule:run` every minute. The office PC can run `php artisan schedule:work`. Times are compared in Asia/Kolkata.

Door labels stay in `docs/devices/IN-OUT-MACHINES.md`. Pass pay stays in `docs/attendance/GATE-PASS.md`.
