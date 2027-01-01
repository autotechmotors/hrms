# Bank transfers

Company bank accounts, transfer batches, and batch export stay. Employee payout accounts stay on the employee profile. Company accounts live only on `/bank`. Do not add a second company-account screen.

## Company account

Required: label, account holder, bank name, account number (6–30 characters). Optional: IFSC, branch, GST number. IFSC and GST may be empty. A filled GST must match the Indian GSTIN shape and is stored uppercase without spaces. IFSC is stored uppercase. The full account number is encrypted. The screen shows only the last four digits.

Add company account is a top-bar button. It opens a Bootstrap modal. Validation errors reopen that modal. Saving uses a normal HTTP POST. Do not wrap account create or Excel download in ajax. Deleting an unused company account runs via AJAX (`DELETE bank/accounts/{account}`) with confirmation; accounts linked to existing payment files cannot be deleted until those payment files are deleted first.

Only one company account is primary. Saving a new account as primary clears the mark on every other account for that company. The first account becomes primary even when Primary is left unchecked. Opening `/bank` or deleting a primary account collapses or promotes primary rows down to one.

## Bulk payment file

A new file needs one or more approved salary sheets (`salary_sheet_ids[]`, searchable multi-select), a company bank account, and a schedule date. Pending sheets do not appear. Changing sheet selection refreshes live Ready (`Kotak` / `Other`), Missing bank, and Review counts via `GET bank/preview` without reloading `/bank`. After approve, **Prepare bank file** on a sheet still opens `/bank` with that sheet pre-selected.

When multiple sheets are combined in one batch, employee payouts sum across selected sheets by `employee_id`. People with no active account stay off the Ready export. Zero or negative combined net stays off the batch for payroll review. The batch starts as draft. Download marks it exported. Payment files can be deleted row-wise via AJAX (`DELETE bank/batches/{batch}`) with confirmation. HRMS does not send money. Upload the Excel at the bank.

The pay-from account must be the real company debit account. A Sample Bank / `SBIN0001234` row cannot prepare a file. HRMS does not invent that account; save it on this page.

Each payment file row offers Kotak bank upload exports with the compulsory Autotech Motors Kadodra / Surat letterhead in `A1`:
- **Kotak to Kotak** (`?format=kotak`, `dd-mm-yy_KOTAK_TO_KOTAK.xlsx`): filters beneficiaries whose IFSC starts with `KKBK`, or who have a Kotak bank name and no IFSC (`BENEFICIARY BRANCH IFSC` is then blank), includes the full `TO, / BRANCH MANAGER / KOTAK MAHINDRA BANK, KADODRA / SURAT` bank request header in `A1:K1`, and outputs the 11-column Portrait A4 template (`SR NO`, `AMOUNT`, `TXN DATE`, `SENDING CUSTOMER AC NO`, `BENEFICIARY BRANCH IFSC`, `BENEFICIARY AC TYPE`, `BENEFICIARY AC NO`, `BENEFICIARY NAME`, `SENDER ADDRESS`, `PAYMENT DETAIL 1`, `PAYMENT DETAIL 2`) with yellow Arial Narrow 11pt header bar and `=SUM(...)` footer.
- **Kotak to Other** (`?format=other`, `dd-mm-yy_KOTAK_TO_OTHER.xlsx`): filters beneficiaries whose IFSC does not start with `KKBK`, includes the Autotech Motors factory address & phone header block in `A1:J1`, and outputs the 10-column Portrait A4 template including `BENEFICIARY BRANCH IFSC` in column `E`.
- **Standard** (default / `?format=standard`): two-tab `Ready` + `Missing bank` workbook preserved for API/backwards compatibility. Net Salary is rounded up to a whole rupee, and account numbers / IFSCs stay text-formatted so leading zeros remain intact.

## Code

- `app/Http/Controllers/Operations/BankController.php`
- `app/Services/Operations/KotakBankExporter.php`
- `app/Http/Controllers/Employees/EmployeeBankAccountController.php`
- Routes: `bank.index`, `bank.preview`, `bank.accounts.store`, `bank.accounts.destroy`, `bank.batches.store`, `bank.batches.destroy`, `bank.export`
- Employee account route: `employees.bank-accounts.store`
- Columns `account_holder`, `branch_name`, `gst_number` on `company_bank_accounts`; JSON `salary_sheet_ids` on `payment_batches`

## Permissions

Page view: `bank.view`, `bank_accounts.view`, `bank_accounts.manage`, or `payments.release`. Create account, prepare file, and download need `bank_accounts.manage` or `payments.release`. Accounts keeps bank and payments. Accounts does not gain attendance edit. Map: `docs/roles/NAV-PERMISSIONS.md`.

## Visual

The `/bank` screen has a KPI strip, prepare form, company account cards, and payment files. How-to steps sit behind an **i** next to the title (hover or click). Account numbers and amounts stay on solid surfaces. Primary account cards use a red inset edge. Under 700px, batch tables scroll inside `.tw`. Empty states point to the next action. Account create and Excel download stay normal HTTP (not ajax).
