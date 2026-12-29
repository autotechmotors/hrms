# Advance recovery

An approved advance keeps its own outstanding balance. Each salary month plans a recovery against that balance. The planned amount can be edited on a pending sheet. Approving the sheet posts the recovery. The rest carries forward. A completed advance stays on the employee Advance history.

Outstanding balance lives on `advances.balance`. Planned rows live on `advance_recoveries`, unique per advance and salary sheet. Posted recoveries reduce the balance. Do not keep a second outstanding total.

## Month plan

Generate looks at every approved advance whose given date is on or before the sheet end, and whose outstanding amount is still open. The default deduction is the outstanding amount, limited to what that person can pay this month (earned plus overtime, or the piece amount). Two advances recover one after the other. A planned recovery on another pending sheet is reserved, so the same rupees are not planned twice.

On the sheet, each advance shows opening balance, default deduction, this month’s deduction, and the amount left. `salary.manage` or `advances.manage` may edit the deduction while the sheet is pending. The amount cannot be negative or higher than the outstanding balance. A reduction or a zero skip needs a reason. Save asks for confirmation, then updates the person’s net on the page.

The default never takes more than payable salary. An authorized user may raise the deduction up to the outstanding balance. If that makes net pay negative, the sheet shows the negative amount and a review warning. Approve then needs that review. Bank payout and Payout Excel skip a zero or negative net.

Approving or closing an advance updates that person's pending sheets straight away.

## Approval

Approving a sheet posts planned recoveries, writes the audit event, and completes an advance whose balance reaches zero. Reject or delete cancels planned recoveries and leaves the balance unchanged. An approved or paid sheet cannot change the deduction. Close is blocked while a pending sheet still plans a recovery above zero.

## History

The employee profile shows totals and each advance in one horizontal table: received, recovered, remaining, status, who created and approved it, and each posted recovery under that advance. A recovery edit still lists the old amount, new amount, reason, and time. Salary slips print the recovery as its own **Advance** deduction.

## Code

- `app/Services/Operations/AdvanceRecoveryService.php`
- `app/Services/Operations/SalarySheetBuilder.php`
- Route: `salary-sheets.line.advance`
- Tables: `advance_recoveries`, `advance_recovery_events`
