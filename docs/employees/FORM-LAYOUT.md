# Employee form layout

The create and edit employee page shows every section together in one view.

- Main column: Identity, Contact & address, Placement, Employment terms, Custom fields. Custom fields appear only when the company has them.
- Right sidebar: Bank account and Documents. 1200px and under, the sidebar moves below the main column.
- Working hours & salary sits full width below both columns when the edit rules allow it.
- Bank fields sit in the sidebar and submit with `#employeeForm`. Earlier accounts are listed under Previous accounts.
- Documents upload, preview, download, and delete in place through the existing document routes and permissions, so unsaved employee edits stay on the page.
- The photo and its upload sit inside Identity, and the photo input is linked to `#employeeForm`.
- Working hours & salary shows Salary, Working hours, and Day and night together. **Save changes** stores the edited cards with the employee in one transaction, through the same Hours & pay and shift actions and permissions. Cards left untouched are not written again.
- Movement reason and effective date sit on Placement.
- **Save changes** stays in the sticky bar at the bottom.
- A server error scrolls to the section that holds it. A URL hash such as `#placement` or `#pay` scrolls to that section.

Code: `resources/views/employees/form.blade.php`, `resources/views/employees/_form-documents.blade.php`, and `#employeeStudio` in `public/assets/css/app.css`.
