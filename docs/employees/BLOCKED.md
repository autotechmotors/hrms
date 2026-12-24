# Blocked employee

The Blocked switch on the employee list closes everything for that person at once. Code: `app/Services/Employees/EmployeeBlocker.php`.

## Block

- IN is suspended and OUT is closed. Both switches stay Off and cannot be turned On while the person is blocked.
- Every Hikvision terminal of the company puts them on its block list, including gate and in/out terminals. The face and fingerprint stay.
- Their login is refused, and a session already open ends on the next page.
- Face, finger, password, sync, and gate pass writes to terminals are skipped, so none of them can reopen the person.
- A terminal that does not answer is tried again by `faces:sync`, which also closes anyone blocked earlier.

Nobody can block their own login. Only a Super Admin can block a Super Admin.

## Unblock

IN opens and its idle-day count starts again (`docs/employees/AUTO-BLOCK.md`). OUT goes back to the shift and gate pass rule. The login works again. A manual IN or OUT suspend from before the block is not restored.

## Who sees blocked people

Super Admin, HR Admin, Director, and Head (`AccessScope::SEES_BLOCKED`). The login role or the role saved on the person counts. Every other login, including Manager, Employee, Payroll Admin, Accounts, and Device Administrator, does not see them in the employee list, profile, team counts, sidebar tree, or dashboard. People under a blocked person stay visible to the parents above. The sidebar tree shows Inactive only to the roles that may see blocked people.

On the dashboard, a blocked person is left out of Total employees, Present today, and Absent today for every login. The Blocked card, with that count, is shown only to the roles above.

Salary sheets already generated keep their lines.
