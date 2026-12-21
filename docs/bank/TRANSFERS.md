# Bank transfers

Company bank accounts, transfer batches, and batch export stay. Employee payout accounts stay on the employee profile. Company accounts live only on `/bank`. Do not add a second company-account screen.

## Company account

Required: label, account holder, bank name, account number (6–30 characters), IFSC. Optional: branch, GST number. GST may be empty. A filled GST must match the Indian GSTIN shape and is stored uppercase without spaces. IFSC is stored uppercase. The full account number is encrypted. The screen shows only the last four digits.

Add company account is a top-bar button. It opens a Bootstrap modal. Validation errors reopen that modal. Saving uses a normal HTTP POST. Do not wrap account create or CSV download in ajax.

Only one company account is primary. Saving a new account as primary clears the mark on every other account for that company. The first account becomes primary even when Primary is left unchecked. Opening `/bank` also collapses any extra primary rows down to one.

## Bulk payment file

A new file needs an approved salary sheet, a company bank account, and a schedule date. Pending sheets do not appear. After approve, **Prepare bank file** on that sheet opens `/bank` with the sheet already picked. Each Ready line is that person’s sheet net, from the company debit account into that person’s active payout account. People with no active account stay off the Ready sheet. A zero or negative net stays off the file for payroll review. The batch starts as draft. Download marks it exported. HRMS does not send money. Upload the Excel at the bank.

The pay-from account must be the real company debit account. A Sample Bank / `SBIN0001234` row cannot prepare a file. HRMS does not invent that account; save it on this page.

Download is an `.xlsx` with two sheets. **Ready** columns: Debit Account Number, Debit IFSC, Employee Code, Name, Account Holder Name, IFSC Code, Account Number, Net Salary. **Missing bank** columns: Employee Code, Name, Net Salary, Missing. Net Salary is rounded up to a whole rupee, same as the salary sheet grid. Account number and IFSC are stored as text so leading zeros stay. The batch total is the Ready net only.

## Code

- `app/Http/Controllers/Operations/BankController.php`
- `app/Http/Controllers/Employees/EmployeeBankAccountController.php`
- Routes: `bank.index`, `bank.accounts.store`, `bank.batches.store`, `bank.export`
- Employee account route: `employees.bank-accounts.store`
- Columns `account_holder`, `branch_name`, `gst_number` on `company_bank_accounts`

## Permissions

Page view: `bank.view`, `bank_accounts.view`, `bank_accounts.manage`, or `payments.release`. Create account, prepare file, and download need `bank_accounts.manage` or `payments.release`. Accounts keeps bank and payments. Accounts does not gain attendance edit. Map: `docs/roles/NAV-PERMISSIONS.md`.

## Visual

The `/bank` screen has a KPI strip, prepare form, company account cards, and payment files. How-to steps sit behind an **i** next to the title (hover or click). Account numbers and amounts stay on solid surfaces. Primary account cards use a red inset edge. Under 700px, batch tables scroll inside `.tw`. Empty states point to the next action. Account create and Excel download stay normal HTTP (not ajax).
