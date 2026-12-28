<?php

use App\Models\Permission;
use App\Models\Role;
use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        foreach (PermissionCatalog::all() as $permission) {
            Permission::query()->updateOrCreate(['slug' => $permission['slug']], $permission);
        }

        $idsBySlug = Permission::query()->pluck('id', 'slug');
        if ($idsBySlug->isEmpty()) {
            return;
        }

        foreach (Role::query()->with('permissions')->get() as $role) {
            if ($role->slug === 'super-admin') {
                continue;
            }

            if ($role->slug === 'hr-admin') {
                $role->permissions()->syncWithoutDetaching($idsBySlug->values()->all());
                continue;
            }

            $existing = $role->permissions->pluck('slug')->all();
            $grant = [];

            if ($existing !== []) {
                $grant[] = 'profile.view';
            }
            if (in_array('employees.view', $existing, true)) {
                $grant[] = 'documents.view';
                $grant[] = 'employee_bank.view';
            }
            if (in_array('employees.edit', $existing, true)) {
                $grant[] = 'profile.edit';
                $grant[] = 'employees.credentials';
                $grant[] = 'employees.biometrics';
                $grant[] = 'employees.exits';
                $grant[] = 'employees.import_export';
                $grant[] = 'documents.create';
                $grant[] = 'documents.delete';
                $grant[] = 'employee_bank.create';
                $grant[] = 'employee_bank.edit';
            }
            if (in_array('employees.create', $existing, true)) {
                $grant[] = 'employees.import_export';
            }
            if (in_array($role->slug, ['employee', 'manager', 'head', 'director'], true)) {
                $grant = array_merge($grant, [
                    'profile.edit',
                    'documents.view',
                    'documents.create',
                    'employee_bank.view',
                    'employee_bank.create',
                    'employee_bank.edit',
                ]);
                if ($role->slug !== 'employee' && in_array('employee_notes.view', $existing, true)) {
                    $grant[] = 'employee_notes.create';
                }
            }
            if (in_array('salary.view', $existing, true) || in_array('salary.manage', $existing, true) || in_array('salary.decide', $existing, true)) {
                $grant[] = 'salary_slips.view';
                $grant[] = 'salary_slips.export';
            }
            if (in_array('leave.view', $existing, true)) {
                $grant[] = 'leave.create';
            }
            if (in_array('attendance.edit', $existing, true)) {
                $grant[] = 'attendance.recalculate';
            }
            if (in_array('departments.edit', $existing, true)) {
                $grant[] = 'departments.settings';
            }
            if (in_array('devices.manage', $existing, true)) {
                $grant[] = 'employees.biometrics';
            }

            $attachIds = collect($grant)
                ->unique()
                ->map(fn (string $slug) => $idsBySlug->get($slug))
                ->filter()
                ->values()
                ->all();

            if ($attachIds !== []) {
                $role->permissions()->syncWithoutDetaching($attachIds);
            }
        }
    }

    public function down(): void
    {
        // Additive permissions stay safe on rollback.
    }
};
