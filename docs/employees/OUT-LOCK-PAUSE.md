# Pause OUT lock

Settings **Pause OUT lock** is Super Admin only. HR Admin can open Settings and does not see this switch.

On: after an IN, OUT stays open. People can go in and out. A person closed by hand stays closed.

Off: the popup asks **All employees** or **Only one employee**. Type an employee ID or name and select that person. The shift window and an approved gate pass apply again for the chosen scope. Every other employee stays paused.

The switch stays On while any person still has the lock. **Pause again** on that row returns that person to the pause. Turning the switch On pauses every employee.

Save writes the affected employees’ OUT machines at once, for all employees or for one employee ID. All-employees On or Off saves first, then writes the doors in small groups and shows how many are done and how many remain. One employee ID writes that person at once. The Employees list IN / OUT switches can still open or close one person at any time. `faces:sync` retries only when the saved switch still disagrees, including a valid gate pass inside Minutes before out before its out time. Door rules stay in `docs/devices/IN-OUT-MACHINES.md`. The IN / OUT switches stay in `docs/employees/AUTO-BLOCK.md`.

## Code

- `resources/views/admin/settings/index.blade.php`
- `app/Http/Controllers/Admin/SettingController.php` — `settings.out-lock.update`, `settings.out-lock.employees`
- `app/Services/Devices/OutLockPause.php`
- `app/Services/Devices/FaceAccess.php`
- `company_settings.out_lock_paused`, `employees.out_lock_enforced`
