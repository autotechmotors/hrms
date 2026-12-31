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
                $hrGrants = collect([
                    'employee_notes.view',
                    'employee_notes.create',
                    'employee_notes.edit',
                    'employee_notes.delete',
                    'employee_notes.readers',
                    'employee_notes.manage',
                ])->map(fn (string $slug) => $idsBySlug->get($slug))->filter()->values()->all();

                if ($hrGrants !== []) {
                    $role->permissions()->syncWithoutDetaching($hrGrants);
                }
                continue;
            }

            $existing = $role->permissions->pluck('slug')->all();
            $grant = [];

            if (in_array('employee_notes.create', $existing, true)) {
                $grant[] = 'employee_notes.edit';
                $grant[] = 'employee_notes.readers';
                if (in_array($role->slug, ['manager', 'head', 'director'], true)) {
                    $grant[] = 'employee_notes.delete';
                }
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
