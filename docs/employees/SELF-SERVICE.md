# Employee self-service

An Employee login keeps their own attendance, leave, and gate pass. They also open **Salary sheets** for their own generated lines only, and **Advance records** for their own advances. They do not open Hours & pay, generate a sheet, or see another person’s net.

They can add their own bank account and documents on their profile. A parent can add bank details and documents for a person under them. That does not give profile edit. Delete of a document stays `employees.edit`.

A parent with `advances.view` can send a pending advance for themself or a person under them. The accountant still approves or rejects it.

## Code

- Salary view scope: `app/Support/PayAccess.php`
- Bank and documents: `EmployeeBankAccountRequest`, `EmployeeDocumentRequest`
- Advance create: `AdvanceController::store`
