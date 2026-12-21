# Sync missing punches

The minute pull (`hikvision:pull`) only reads scans after its cursor. A scan that the machine still shows can be missing in HRMS. Rebuild sessions only uses punches already saved. Devices **Sync people** copies people and faces, not punches.

Settings → **Sync missing from machines** is the punch backfill.

## Use

1. Open Settings. Needs `settings.manage`.
2. Pick From and To (at most 62 days).
3. Press **Sync missing punches**. The page stays. Each date runs oldest first and shows progress.

For that date the server reads IN and OUT terminals, saves every Thank you that is not already stored, then rebuilds sessions for every person who has a punch that day. Existing punches stay. Hand-typed days keep their clocks. Running the same date again stores nothing new. The backfill stores the time and the person. It does not download every face photo again.

## What it does not do

- Does not move the minute-pull cursor.
- Does not invent an OUT.
- Does not delete a punch.
- Does not replace Devices **Sync people** or Settings **Rebuild sessions**.

If the page says some machine pages were left, run the same date again.

## Example

ATS018 on 15 Dec 2026: machine OUT had 19:23:41 and 19:23:45. HRMS had the 08:22 IN and no OUT. After this sync the OUT rows land and the day closes.

## Code

- Route `settings.sync-missing-punches`
- `HikvisionAttendance::pullDay()`
- `HikvisionEvents::faceScans()` reads up to 200 pages for a day backfill
- The minute pull keeps its own cursor. A truncated page must not jump that cursor to now.

Tests: `tests/Feature/MissingPunchSyncTest.php`.
