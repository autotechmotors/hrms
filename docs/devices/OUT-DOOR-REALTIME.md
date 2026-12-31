# Real-time OUT door

OUT authorization is one calculation: latest shift, Minutes before out, approved gate pass, Pause OUT lock, block, and a hand-closed OUT switch. `app/Services/GatePass/OutDoorAuthorizationService.php` owns that write.

A Gate Pass save, approve, reject, cancel, delete, or pending edit writes the door after the database commit. A shift, hours, roster, or Pause OUT lock save does the same for the affected people only. The Hikvision SetUp stays per employee. The door itself is not held open for everyone.

The listener runs in the same request. This path does not wait for a Laravel queue worker. A failed terminal write is logged and `faces:sync` tries again the next minute. A newer change raises that employee’s revision so an older write cannot leave the previous state.

Pause OUT lock keeps its current meaning: On lets people out after IN, except a hand close. Off restores the shift window and an approved pass for the chosen scope.

Timing of the minute window stays in `docs/devices/OUT-ENABLE-TIMING.md`. Pass workflow stays in `docs/attendance/GATE-PASS.md`.
