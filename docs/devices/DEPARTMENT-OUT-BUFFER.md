# Department Minutes before out

Hours & pay saves `department_work_hours.out_inactive_minutes` for one department. A blank field keeps Settings **Minutes before out**.

The OUT calculation reads the employee’s assigned department first, then the company value. Saving the department writes OUT for people who use that department clock. A person with their own clocks still uses the department buffer.

Seat Cover ending 18:00 with 10 minutes opens at 17:50. A department with 15 minutes opens 15 minutes before its own end. Night uses the same buffer on the morning end.

Timing stays in `docs/devices/OUT-ENABLE-TIMING.md`. Immediate writes stay in `docs/devices/OUT-DOOR-REALTIME.md`.
