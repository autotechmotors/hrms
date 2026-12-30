# Advance records

**Payroll → Advance records** lists each person who has an advance. Cards show pending count, approved count, amount taken, recovered, remaining, and the latest request's creator (`Name`, employee/user ID, timestamp) and approver (`Name`, employee/user ID, timestamp). Month cards show how much advance was given in each salary month.

**Detail** opens one person: salary, how many times an advance was taken, recovered, remaining, each month’s posted deduction, and every request with created user/ID/timestamp, approved user/ID/timestamp, status, and reject reason (plus Edit and Delete actions for Super Admin across all statuses).

An Employee login sees only their own record. Manager, Head, and Director see people already `visibleTo` them. Payroll and Accounts keep company scope. The employee also sees the same history on their profile when they open their own row.

The employee login is notified when a parent or payroll creates their advance, and again when it is approved or rejected. The notice opens this record. The bell toast and Notifications history both show it.

## Code

- `app/Http/Controllers/Operations/AdvanceRecordController.php`
- Routes: `advances.records`, `advances.records.show`
- Recovery math stays in `docs/advances/RECOVERY.md`

## Menu

`advances.view`, `advances.manage`, or `advances.decide`. Grants: `docs/roles/NAV-PERMISSIONS.md`.
