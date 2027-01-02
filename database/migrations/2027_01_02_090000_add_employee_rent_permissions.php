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

            $existing = $role->permissions->pluck('slug')->all();
            $grant = [];

            if ($role->slug === 'hr-admin' || in_array('salary.manage', $existing, true)) {
                $grant[] = 'employee_rent.view';
                $grant[] = 'employee_rent.edit';
            }

            if (in_array($role->slug, ['manager', 'head', 'director'], true)) {
                $grant[] = 'employee_rent.view';
                $grant[] = 'employee_rent.edit';
            }

            if (in_array('salary.view', $existing, true)) {
                $grant[] = 'employee_rent.view';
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
