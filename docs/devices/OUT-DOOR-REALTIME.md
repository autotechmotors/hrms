# Real-time OUT door

OUT authorization is one calculation: latest shift, the department Minutes before out (company value when the department is blank), approved gate pass, Pause OUT lock, block, and a hand-closed OUT switch. `app/Services/GatePass/OutDoorAuthorizationService.php` owns that write. A missed OUT from an earlier day still counts as inside, so today’s empty row does not open the door by mistake.

A Gate Pass save, approve, reject, cancel, delete, or pending edit writes the door after the database commit. Approve writes SetUp for that person at once. It does not rewrite the person on the terminal. A stored IN, including the live Hikvision push, writes that person’s OUT lock in the same save. A shift, hours, roster, or Pause OUT lock save does the same for the affected people only. All-employees Pause OUT lock writes those people in small groups. An employee IN or OUT switch, including OUT Open and OUT Close for many people, writes the terminal in that same request. The Hikvision SetUp stays per employee. The door itself is not held open for everyone. A later shift save still leaves OUT open while an approved pass covers that moment.

The write runs in the same request after the database commit. This path does not wait for cron, a Laravel queue worker, or a cached event list. A failed terminal write is logged and `faces:sync` tries again the next minute. A newer change raises that employee’s revision so an older write cannot leave the previous state. Reliability of that backup is `docs/devices/OUT-DOOR-SYNC.md`.

`faces:sync` also reads the OUT block list. If HRMS allows that person out, the hand-close switch is off, and the shift window itself would still keep them locked, a leftover terminal block is rewritten. The saved switch alone is not treated as proof that the terminal changed. A block made while the shift window already allows exit stays a hand close.

Pause OUT lock keeps its current meaning: On lets people out after IN, except a hand close. Off restores the shift window and an approved pass for the chosen scope.

Timing of the minute window stays in `docs/devices/OUT-ENABLE-TIMING.md`. Pass workflow stays in `docs/attendance/GATE-PASS.md`.
