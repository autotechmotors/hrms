# Auto-suspend without in / out

Settings stores the company rule. Off suspends nobody. On turns IN Off (`in_suspended = true`) after the saved number of calendar dates including today with no IN or OUT, and that person is blocked on the IN face terminal.

The employee form has its own day count. A blank count uses the company number. The count starts on the joining date when there is no punch. A punch day, including a manual M day, is not an empty day. On 2 January a five-day window includes 29 December through 2 January. Either an IN or an OUT anywhere in this window prevents suspension. Super Admin and HR Admin stay open on the IN device.

Turning IN back On from Employees (`in_suspended = false`) starts that person's count at that moment. In and out from before that time do not count. The scheduled jobs leave that person open until the saved number of full days pass with no later in and no later out. The day the switch was turned On is not an empty day. The minute read of the IN block list does not turn IN back Off during that wait, and it keeps the person allowed on the IN terminal.

This does not use the Blocked switch. Blocked closes IN, OUT, and the login together and is described in `docs/employees/BLOCKED.md`. For everyone else, IN and OUT are separate switches on the employee list where **On (checked / green) = Open & working** and **Off (unchecked / red) = Suspended or Closed (not working)**.

- **IN switch (`in_suspended`)**: On (`in_suspended = false`) opens the IN terminal; Off (`in_suspended = true`) suspends that person on the IN terminal. The change is UserInfo/SetUp, so the face and the fingerprint stay. Turn IN On from Employees to reopen; a later punch does not clear it by itself. Each minute the IN and OUT block lists are read back, and the switches update to match.
- **OUT switch (`out_door_closed` / `out_door_forced`)**: On (`out_door_closed = false`) opens OUT / returns the person to the normal shift & gate-pass OUT rule; Off (`out_door_closed = true`, manually forced) keeps that person blocked on the OUT terminal even when a gate pass or the minutes-before-out window would open it. When the shift window opens, OUT flips back On automatically unless someone closed it (turned it Off) by hand. The same SetUp call is used. One person or a bulk IN / OUT change writes the terminal in that same request, then the saved switch is the state the terminal accepted. The employee list reads those switches again every few seconds so a later minute write stays visible. See `docs/attendance/GATE-PASS.md` and `docs/devices/IN-OUT-MACHINES.md`.

Settings can pause that OUT lock. Super Admin owns that switch. See `docs/employees/OUT-LOCK-PAUSE.md`.

Saving with the rule on suspends everyone already over their own limit. `employees:block-inactive` does the same once each day, the first time the scheduler is awake. It does not suspend again until the next date.

The office PC runs this through `php artisan schedule:work`. A server runs `php artisan schedule:run` every minute.
