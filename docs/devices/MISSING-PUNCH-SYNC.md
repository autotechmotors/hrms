# Sync missing punches

The minute pull (`hikvision:pull`) only reads scans after its cursor. A scan that the machine still shows can be missing in HRMS. Rebuild sessions only uses punches already saved. Devices **Sync people** copies people and faces, not punches.

Settings → **Sync missing from machines** is the punch backfill.

## Use

1. Open Settings. Needs `settings.manage`.
2. Pick From and To (at most 62 days).
3. Press **Sync missing punches**. The page stays. Each date runs oldest first and shows progress.

For that date the server reads each Hikvision device at its own address (processing `IN` before `OUT`), saves every face entry that is not already stored (including deleted dates previously recorded in `attendance_punch_skips`), then rebuilds sessions and attendance days once per person who punched that day. A second device that reused the IN register id does not replace the IN door. This date sync does not require `Authenticated via Face`. If the machine has a face row for that person, including `Person Not Assigned with Permission` or `Face Anti-Spoofing Detection Failed`, the row is stored. If the machine has no face row, nothing is invented. The live push and the minute pull still store only a Thank you and honor deleted punch skips. Existing punches stay. Hand-typed days keep their clocks. Running the same date again stores nothing new. The backfill stores the time and the person. It does not download every face photo again. Errors report the failing terminal host and exact reason (login refusal vs connection/HTTP failure); SDK port `8000` is ignored in favor of HTTP ISAPI (`80` or the configured published port `18080`/`18081`). All public WAN IPs saved in **Settings → Terminal public IPs (Multi-WAN)** are automatically tried in turn with active-IP caching, and partial syncs succeed cleanly if at least one attendance terminal responds (`succeeded > 0`).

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
