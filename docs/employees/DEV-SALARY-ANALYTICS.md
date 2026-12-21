# Dev salary analytics

Keywords: `devmode`, employees list, salary column, salary sort, salary range, analytics cards.

The employees list can unlock a hidden **Salary info** column with `?devmode=1` and the six-character code (`config('app.employees_dev_code')`). Unlock is session-only; a full page load, tab blur, or hide locks it again.

While unlocked (partial ajax only):

- Toolbar shows **Salary sort** (highest / lowest first) and **Min ₹ / Max ₹** range filters.
- Header shows an **Analytics** button. Clicking it opens three cards for the **current filtered set** (not only the page):
  - **Total salary** — sum of current monthly gross for hours-based people with salary set
  - **With salary set** — count of those people
  - **Avg salary** — total ÷ count (per employee / month)
- Cards refresh on every list partial reload when filters, search, or pagination change.
- Server ignores `salary_sort`, `salary_min`, and `salary_max` unless the unlock session flag is on. Scope still uses `visibleTo`.

Routes stay the same: `employees.index` with `partial=1`, plus `employees.dev-mode.unlock` / `employees.dev-mode.lock`.
