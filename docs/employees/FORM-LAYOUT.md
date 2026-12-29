# Employee form layout

The create and edit employee page shows one section at a time.

- Desktop: a sticky panel on the right holds the photo and the section menu.
- 1100px and under: the photo sits on top and the sections become a swipeable tab strip.
- Sections: Identity, Contact & address, Placement, Employment terms, Working hours & salary, Bank account, Custom fields. Pay, bank, and custom fields appear only when the edit rules allow them.
- Working hours & salary has three views: Working hours, Day and night, Salary. Each view keeps its own save button and endpoint.
- Movement reason and effective date sit on Placement.
- Hidden sections still submit with `#employeeForm`, and the photo input is linked to that form.
- A missing required field or a server error opens the section that holds it.
- The open section is kept in the URL hash, such as `#placement` or `#pay-salary`.

Code: `resources/views/employees/form.blade.php` and `.ef-studio` in `public/assets/css/app.css`.
