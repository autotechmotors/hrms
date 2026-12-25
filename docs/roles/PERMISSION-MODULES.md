# Role permission modules

Roles → Create / Edit shows one card per HRMS module, in menu order. Tick View, Create, Edit, Delete, Decide, or Manage for that module only.

## Rules

- Menu items follow `docs/roles/NAV-PERMISSIONS.md`. No tick means that module stays out of the sidebar.
- Action buttons (Add, Edit, Delete, Import) render only when that action is allowed.
- Rows inside Employees, Attendance, Leave, and Gate Pass stay limited by `AccessScope` and the reporting tree. A manager login such as AUTO003 sees only their own row and everyone under them.
- Documents, exits, and bank fields on the employee profile use Employees Edit / View and Bank permissions. They are not separate role modules. The person and their parent may also add bank details and documents on that profile. `docs/employees/SELF-SERVICE.md`.
- Import uses Employees Create. Export uses Employees View.

Catalog: `app/Support/PermissionCatalog.php`. Seeder: `database/seeders/RoleAndPermissionSeeder.php`.
