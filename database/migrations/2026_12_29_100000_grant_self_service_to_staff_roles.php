<?php

use App\Models\Permission;
use App\Models\Role;
use App\Support\PayAccess;
use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        foreach (PermissionCatalog::all() as $permission) {
            Permission::query()->updateOrCreate(['slug' => $permission['slug']], $permission);
        }

        $ids = Permission::query()->pluck('id', 'slug');
        $office = ['employees.edit', 'salary.manage', 'salary.decide', 'roles.view', 'settings.manage', 'devices.manage', 'bank_accounts.manage', 'payments.release'];

        foreach (Role::query()->with('permissions')->get() as $role) {
            $held = $role->permissions->pluck('slug')->all();

            // Device Administrator never had bank or document access before the granular split.
            if ($role->slug === 'device-administrator') {
                $role->permissions()->detach($ids->only(['employee_bank.view', 'documents.view'])->values()->all());

                continue;
            }

            if (array_intersect($held, $office) !== [] && ! in_array($role->slug, ['manager', 'head'], true)) {
                continue;
            }

            $grant = match (true) {
                PayAccess::isStaffRole($role) => PayAccess::STAFF_SELF_SERVICE,
                PayAccess::isParentRole($role) => PayAccess::PARENT_SERVICE,
                default => [],
            };

            $attach = $ids->only($grant)->values()->all();
            if ($attach !== []) {
                $role->permissions()->syncWithoutDetaching($attach);
            }
        }
    }

    public function down(): void
    {
        // Additive grants stay on rollback.
    }
};
