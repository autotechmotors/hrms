# Advances and deductions

Create sends a **pending** request to the accountant. The accountant **approves** it, or **rejects** it with a required reason. Only an **approved** (`active`) advance is recovered from salary. Create, edit, close, delete, approve, and reject stay on the page.

The form has a title and an amount of at least 1. There is no EMI field and no date field. The given date is today, stored as `starts_on`. The list shows the outstanding balance, **Requested by** (creator name, employee/user ID, and created date/time), **Approved / Decided by** (approver name, employee/user ID, and decided date/time), and the person’s salary. Hours based shows the monthly salary. Piece based shows the latest pending or approved sheet net when one exists. If the advance is more than that salary, the row says the extra is more than salary. Approve asks for confirmation with the salary and the advance amount. Reject still needs a reason of at least 3 characters. Month-wise recovery, edit, carry-forward, and history: `docs/advances/RECOVERY.md`. Person records: `docs/advances/RECORDS.md`.

Close sets status `closed` on an approved advance and does not deduct. Close is refused while a pending salary sheet still plans a recovery. For HR/Payroll users, Edit changes title and amount on a pending advance only, and Delete removes a pending, rejected, or closed advance; a recovered advance cannot be edited or deleted. **Super Admin** (`isSuperAdmin()`) can edit (including title, amount, remaining balance, and date) or delete advances across every status in both Advances and Advance Records, automatically logging audit events and recalculating affected pending salary sheet lines. Open, close, approve, and reject check that the person is already `visibleTo` the signed-in user.

## Status

| Status | Meaning |
|---|---|
| `pending` | Waiting for the accountant |
| `active` | Approved; outstanding until recovered |
| `rejected` | Rejected; `decision_note` holds the reason |
| `closed` | Closed after approval; not deducted |
| `completed` | Balance reached zero after an approved recovery |

## Permissions

- View: `advances.view`, `advances.manage`, `advances.decide`, or `salary.manage`
- Create: `advances.manage` or `payroll.process`, or a linked parent/employee login creating for themself or a person under them. The select stays on `assignableEmployeeIds`.
- Edit (pending), close (approved), delete: `advances.manage` or `payroll.process`
- Edit a pending sheet deduction: `salary.manage` or `advances.manage`
- Approve / reject: `advances.decide` (Accounts; Super Admin and HR Admin have it too)

## Code

- `app/Http/Controllers/Operations/AdvanceController.php`
- `app/Notifications/AdvanceNotice.php`
- Routes: `advances.index`, `advances.records`, `advances.records.show`, `advances.store`, `advances.update`, `advances.destroy`, `advances.close`, `advances.approve`, `advances.reject`
- Create, approve, and reject also notify the employee’s own login. That notice opens `advances.records.show` for that person.
- Salary recovery uses `status = active` and `AdvanceRecoveryService`

## Menu

Grants: `docs/roles/NAV-PERMISSIONS.md`.

## Visual

Chrome only. Amounts stay on solid surfaces. Under 700px, rows scroll inside `.tw` or stack without dropping the amount or the decision actions.
