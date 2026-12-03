# Organization chart

People → Org Chart. Route `employees.org-chart`. Permission `employees.view` (same as Employees). Scope is `Employee::visibleTo` — never a bypass.

## What it shows

A reporting tree from `reporting_manager_id`. Roots are people whose parent is missing or outside the visible set. Each card shows photograph (or initials), full name, role, and department. Under a root, direct reports group into department bands, then stack as a tree under each head.

## UI

Dot-grid stage, glass person cards, department colour bands, pan and zoom controls. Department filter refreshes the canvas with `partial=1` and stays on the page. Cards link to the employee profile.

## Do not

- Show blocked or exit-status people.
- Invent a second hierarchy next to reporting manager.
- Cache chart HTML in the PWA.
