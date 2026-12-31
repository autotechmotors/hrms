# Gate pass go-live

Values and checks for starting gate passes. The rules themselves are in `docs/attendance/GATE-PASS.md`.

## Settings

| Screen | Field | Value |
|---|---|---|
| Settings | Pause OUT lock | Off |
| Settings | Minutes before out | 10 |
| Gate Pass → Rules | Allow self apply | On |
| Gate Pass → Rules | Require parent approval | On |
| Gate Pass → Rules | Prevent duplicate active pass | On |
| Gate Pass → Rules | Max duration (minutes) | 360 |
| Gate Pass → Rules | Default duration (minutes) | 60 |

While Pause OUT lock is On, anyone can go out without a pass. Super Admin can turn it off for every employee or for one employee ID. See `docs/employees/OUT-LOCK-PAUSE.md`.

## Devices

| Door | Machine role |
|---|---|
| Entry | IN machine |
| Exit | OUT machine |

Do not set the everyday exit door to Gate OUT (pass only). That role removes the person from the terminal when the pass ends. A terminal at an exit set to "Attendance, either door" is never locked.

## People

- Each person who requests needs a login and `gate_passes.create`.
- Each approver needs a login. A parent in the reporting tree, Super Admin, or HR Admin can decide.

## Server

- Cron runs `php artisan schedule:run` every minute. `gatepass:expire` closes a pass whose time is over. `faces:sync` opens OUT for an approved pass from Minutes before out before its out time, and at shift end minus those same minutes.
- After deploy: `php artisan migrate --force`, then `php artisan optimize:clear`.
- Once after deploy, during working hours: Employees → select all → open OUT. This clears people left closed by the earlier read-back fault. People closed on purpose must be closed again.

## Check with one person

1. IN on the entry machine. The exit machine refuses them.
2. Request a pass. The parent approves it. At Out time minus Minutes before out the exit machine accepts them. A 12:10 pass with 10 minutes opens at 12:00.
3. OUT on the exit machine, then IN on the entry machine. The attendance day shows the pass out and in.
4. At shift end minus 10 minutes the exit machine accepts them without a pass.
