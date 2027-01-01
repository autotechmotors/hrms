# OUT door sync reliability

OUT authorization is written in the same request that changes it. The minute job is the backup. Clearing Laravel caches is not the repair.

## Root cause this note freezes

`faces:sync` used a schedule mutex whose name depended on the operating system path and whose cache prefix followed `APP_NAME`. A second host writing the same database could leave a lock the other host could not see, and an old `withoutOverlapping()` default kept that lock for 24 hours. While the lock stayed, the minute job skipped. `php artisan optimize:clear` deleted the lock, so the door started working again until the next stuck run.

A second fault hid a failed write. `FaceAccess` stored the last intended OUT state in cache for two days and skipped the Hikvision SetUp when that cache already matched. The saved `out_door_closed` switch was then updated, so the next minute job also skipped the person. The terminal could stay closed while HRMS thought it was open. Clearing the cache forced the next write.

## Real-time write

`OutDoorAuthorizationService` calls `SyncOutDoorAuthorization` directly after the database commit. It does not wait for cron, login, page refresh, or a queue worker. Gate Pass create, approve, reject, cancel, delete, and pending edit, shift and hours saves, department assignment, Minutes before out, and Pause OUT lock all use that one path.

The Hikvision write stays per employee with `UserInfo/SetUp`. IN suspend is unchanged.

## Scheduler backup

`routes/console.php` names each mutex without a directory separator and keeps `withoutOverlapping(5)` for the minute jobs. `employees:block-inactive` expires after 20 minutes, not 24 hours. `onOneServer()` keeps two hosts from running the same command together when they share `CACHE_PREFIX`.

`faces:sync` takes its own cache lock `out-door-faces-sync-run` for 180 seconds, so a second scheduler cannot send the same door write. It retries rows in `out_door_sync_failures`, writes people whose rule, switch, or last terminal read disagree, then reads the block lists. Blocked people are held closed after those due OUT writes. A user-search page may take up to 25 seconds. A failed or incomplete search is not copied onto the employee switches. A terminal timeout is tried once more at once, then again the next minute. The command stops at 180 seconds so a hung read cannot hold the mutex all day. Cache clear is not the recovery.

Every host that shares this database must use the same `CACHE_PREFIX`. The office PC runs `php artisan schedule:work` through `scripts/hrms-local-service.bat`, with `C:\xampp\php\php.exe`.

## Logs

`storage/logs/out-door-YYYY-MM-DD.log` records timestamp, employee id, device id, gate pass id, authorization status, trigger (`realtime` or `scheduler`), previous and new access, device response, failure reason, and retry status.

A missed open is Laravel when the rule itself stays closed. It is the scheduler when `faces:sync` does not finish. It is Hikvision when the log shows a device failure or timeout.

## Code

- `app/Services/GatePass/OutDoorAuthorizationService.php`
- `app/Listeners/SyncOutDoorAuthorization.php`
- `app/Services/Devices/FaceAccess.php`
- `app/Services/Devices/OutDoorLog.php`
- `routes/console.php`
- Tests: `tests/Feature/OutDoorSyncReliabilityTest.php`

Timing stays in `docs/devices/OUT-ENABLE-TIMING.md`. Immediate saves stay in `docs/devices/OUT-DOOR-REALTIME.md`.
