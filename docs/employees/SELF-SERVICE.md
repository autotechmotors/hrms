# Employee self-service

An Employee login keeps their own attendance, leave, gate pass, salary sheets (own generated lines only), salary slips, and advance records. They do not open Hours & pay, generate a sheet, or see another person’s net.

## Mobile & desktop profile (`/profile`)

Employees open **My profile** (from the phone **More** card, top-bar avatar, or **My Profile** on their employee view) to view their identity, locked credentials (`Employee ID`, `Profile image`, `Password`), work summary, personal contact details, bank details, and documents in a responsive layout:

- **Profile View / Edit**: Gated by `profile.view` and `profile.edit`. Only safe contact & address fields (`email`, `phone`, `alternate_phone`, `address`, `city`, `state`, `postal_code`) can be saved when `profile.edit` is ticked; `Employee ID`, `photo`, and `password` are strictly locked and never changed here.
- **Documents**: Gated by `documents.view` (view/download only), `documents.create` (upload new file), and `documents.delete`. Uploaded documents cannot be edited.
- **Bank Details**: Gated by `employee_bank.view` (view details), `employee_bank.create` (add when empty), and `employee_bank.edit` (replace active account while preserving history). Unchecking those permissions in **Roles → Edit** immediately hides and blocks those actions (`403`).

## Code

- Self profile: `app/Http/Controllers/AccountController.php`, `resources/views/account/profile.blade.php`
- Permission helpers: `app/Support/PayAccess.php`
- Bank and documents: `EmployeeBankAccountController`, `EmployeeDocumentController`
- Salary view scope: `app/Support/PayAccess.php`
