# Salary slips

Department-wise and employee-wise **Single Month Payslip** and **Multi Month Salary Certificate ("To Whom It May Concern")**, rendered directly onto the AutoTech company letterhead without duplicating company header or footer details.

Open **Payroll → Salary slips** (`salary-slips.index`).

## Formats

1. **Single Month Payslip** (`mode=single`)
   - Shows `Payslip for the Month of MMM-YYYY`, `Employee Pay Summary` (Employee Name, Designation, Date of Joining, Pay Period, Pay Date, PF A/C Number, UAN Number), `Employee Net Pay` (Net ₹, Paid Days, LOP Days, Department), `EARNINGS` (`Basic Salary`, `Allowances`, `Other Benefits`, `Gross Earnings`), `DEDUCTIONS` (`PF`, `TDS`, `Other Deduction`, `Total Deductions`), `REIMBURSEMENTS` & `Bank` / `Cash` payment split, `NETPAY` summary, and Indian Rupees in words (`Total Net Payable - ... Rupees Only`).
2. **Multi Month Certificate** (`mode=multi`)
   - Renders `Date: DD/MM/YYYY`, `To Whom It May Concern`, certification paragraph with salutation (`Mr.`/`Ms.`), full name, designation/post, working tenure/duration, `-: Last Twelve Month Salary Details:-` (or selected month range), the 5-column table (`Sr. No.`, `Month`, `Cheque/Cash`, `Pay Date`, `Amount`), and `Your Faithfully`.

## Letterhead & No Duplicate Details

- `public/assets/images/autotech-letterhead.png` provides the US-Letter AutoTech letterhead (top logo + watermark + Surat address/phone/email/website footer).
- While **Company Letterhead** is ON (default), slip bodies start inside the safe margin (`46mm` top, `15mm` left/right, `37mm` bottom) and do not repeat the company name, logo, address, phone, email, or website.
- Unchecking the toggle switches to plain-paper mode and prints the company header once.

## Data Sources & Scope

- Uses `SalarySlipBuilder`: prefers **Approved** `SalarySheetLine` (with `PaymentBatch` date and `EmployeeBankAccount` `TRANSFER` / `CASH` detection), falls back to **Pending** sheets or effective `EmployeeSalary` monthly master amount according to **Salary Source** (`auto`, `approved_only`, `sheets_only`).
- HR / Payroll / Super Admin pick departments or employees within `visibleTo($user)` scope, adjust details inline on single-person previews without altering saved payroll sheets, and export bulk **PDF (Letterhead)**, **Excel (.xlsx)**, or **Word (.docx)** via POST form download (`HRMS-LIVE-UI.md`).
- Self-service `Employee` logins with `salary.view` see and download only their own slips (`PayAccess::selfSalary`). Managers, Directors, and Device Administrators remain excluded (`403`).

## Code

- Controller: `App\Http\Controllers\Operations\SalarySlipController`
- Builder & Exporter: `App\Services\Operations\SalarySlipBuilder`, `App\Services\Operations\SalarySlipExporter`
- Words helper: `App\Support\AmountInWords`
- Views: `resources/views/operations/salary-slips/*`
- Routes: `salary-slips.index`, `salary-slips.people`, `salary-slips.preview`, `salary-slips.pdf`, `salary-slips.excel`, `salary-slips.docx`
- Tests: `tests/Feature/SalarySlipTest.php`
