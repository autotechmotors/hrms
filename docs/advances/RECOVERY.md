# Advance recovery

An approved advance keeps its own outstanding balance. Each salary month plans a recovery against that balance. The planned amount can be edited on a pending sheet. Approving the sheet posts the recovery. The rest carries forward. A completed advance stays on the employee Advance history.

Outstanding balance lives on `advances.balance`. Planned rows live on `advance_recoveries`, unique per advance and salary sheet. Posted recoveries reduce the balance. Do not keep a second outstanding total.

## Month plan

Generate and Salary Sheets live preview inspect every open active advance owed to the company (`status = 'active'` and `balance > 0`), regardless of advance `starts_on` date (so even a later-dated advance such as Dec 30 appears and defaults into full pending deduction on Dec 1–15). Completed/settled advances (`balance <= 0`) do not appear in open deductions. Two advances recover one after the other. A planned recovery on another pending sheet is reserved, so the same rupees are not planned twice.

Before confirming, Manager, Head, Accounts, HR Admin, and Super Admin (`salary.draft` / `salary.manage`) can edit live deductions in `/salary-sheets` and save a persistent draft (`POST /salary-sheets/draft`, `salary_sheet_drafts` + `salary_sheet_draft_events`) with confirmation and `i` audit logging. On pending sheets (`/salary-sheets/{sheet}`), `salary.draft`, `salary.manage`, `salary.decide`, or `advances.manage` may edit the deduction; a reduction or a zero skip needs a reason. Save asks for confirmation, then updates the person’s net on the page.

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
