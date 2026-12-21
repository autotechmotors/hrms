# Organization chart

People → Org Chart. Route `employees.org-chart`. Permission `employees.view` (same as Employees). Scope is `Employee::visibleTo` — never a bypass.

## What it shows

A reporting diagram from `reporting_manager_id`. Roots are people whose parent is missing or outside the visible set. Each card shows photograph (or initials), full name, role, employee ID, department, and direct-report count. When a person’s reports sit in more than one department, those reports group into department bands. Managers stay on the tree. A team of more than six people with no further reports sits in a team board under that manager.

## UI

Dot-grid stage, glass person cards, department colour bands, connector lines, pan, zoom, and Fit. Find a person opens that branch. Expand teams and Collapse teams stay on the page. Department filter refreshes the canvas with `partial=1` and stays on the page. Cards link to the employee profile. Depths below the first three levels start collapsed so a large plant stays readable.

## Do not

- Show blocked or exit-status people.
- Invent a second hierarchy next to reporting manager.
- Cache chart HTML in the PWA.
