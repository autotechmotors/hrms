# Employee notes

Hierarchy-aware team notes and important instructions with downward targeting and automatic upward notifications.

Open **People → Employee Notes** (`notes.index`).

## Hierarchy & notification flow

- **Who can compose (`EmployeeNoteService::canCompose`)**:
  - Super Admin / company-wide HR Admin / root Director send to active company staff.
  - Any parent (Head, Manager, or supervisor role) with child employees assigned below them sends notes only within their reporting subtree (`managedEmployeeIds()`).
  - Leaf employees without subordinates cannot compose notes (`403`) and only view received notes in their Inbox and Notifications.
- **Strict downward validation (`EmployeeNoteService::send`)**:
  - `All My Team` targets all active employees under the sender.
  - `Department`, `Role`, and `Specific Employees` pickers list only departments, roles, and people present in the sender's downward tree. Submitting any ID outside that tree is rejected (`422`).
- **Automatic upward oversight (`resolveOversightUsers`)**:
  - When a Manager sends a note, targeted subordinates receive the note + notification, and upper Heads, Director, and Owner / Super Admin (`ancestorChain()` + company Owners/Directors) automatically receive it as `Upper Lead Oversight` (`recipient_kind=oversight`) plus a bell notification.
  - When a Head sends a note, upper leads and Owner / Super Admin automatically receive oversight copy + notification.
  - Sibling branches outside the sender's tree never see the note.

## Code

- Controller: `App\Http\Controllers\Employees\EmployeeNoteController`
- Service & Notice: `App\Services\Employees\EmployeeNoteService`, `App\Notifications\EmployeeNoteNotice`
- Models: `App\Models\EmployeeNote`, `App\Models\EmployeeNoteRecipient`
- Migration: `database/migrations/2026_12_25_140000_create_employee_notes_tables.php`
- Permission: `employee_notes.view` (`PermissionCatalog`, `RoleAndPermissionSeeder`)
- Views: `resources/views/employees/notes/*`
- Routes: `notes.index`, `notes.store`, `notes.read`, `notes.acknowledge`, `notes.pin`, `notes.readers`, `notes.destroy`
- Tests: `tests/Feature/EmployeeNoteTest.php`
