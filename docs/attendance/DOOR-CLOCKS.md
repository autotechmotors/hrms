# Door clocks on the person record

The person attendance record takes In from an entry scan and Out from the OUT door. An OUT scan is never shown as In.

## What the machines mean

- IN door (`punch_role=in`, office `192.168.1.156`): a Thank you is In.
- OUT door (`punch_role=out`, office `192.168.1.160`): a Thank you is Out.
- A `both` door still opens a session like IN. It does not close the day. The OUT door closes it.
- `Person Not Assigned with Permission` and the other denials in `docs/devices/IN-OUT-MACHINES.md` are not punches. They are not stored.

## OUT door double rows

One Thank you on the OUT door often writes two or three minor 75 rows one second apart. That is the terminal, not a changed door setting. Each row is stored. The day clock and the person record collapse a same-visit burst (`DeviceSync::SAME_VISIT_SECONDS`, 120) and keep the first time. Pay uses that one Out.

## Person page

| Day | In | Out | Status |
|---|---|---|---|
| Entry Thank you, then OUT Thank you | first entry | OUT door, collapsed | Present |
| OUT Thank you and no entry | — | OUT door time | Absent |
| Entry denial only | — | — | Absent |

Worked hours stay empty until the day has both a stored In and a stored Out. Salary still reads the day row. An OUT with no In does not make the day Present.

## Example (ATS018 · 4 Dec 2026)

IN door that morning: Person Not Assigned with Permission. Not stored. OUT door 19:28:15 and 19:28:16 stored as Out. Record: In —, Out 07:28 PM, Absent.

3 Dec In 08:38 came from Face terminal 153 (`both`), not from the IN door. The IN door that evening was a denial. 5 Dec In 08:28 is the IN door.

## Code

- `DeviceSync::receive` sets direction from `punch_role`
- `AttendanceSessions::pair` keeps IN door = In and OUT door = Out, and clusters one device at a time
- `AttendanceController::monthPayload` In from an entry scan only
- Tests: `tests/Feature/AttendanceSessionsTest.php`
