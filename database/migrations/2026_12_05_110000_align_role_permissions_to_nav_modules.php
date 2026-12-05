<?php

use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        foreach (PermissionCatalog::all() as $permission) {
            $existing = DB::table('permissions')->where('slug', $permission['slug'])->first();
            if ($existing) {
                DB::table('permissions')->where('id', $existing->id)->update([
                    'group' => $permission['group'],
                    'name' => $permission['name'],
                    'updated_at' => $now,
                ]);

                continue;
            }

            DB::table('permissions')->insert([
                'group' => $permission['group'],
                'name' => $permission['name'],
                'slug' => $permission['slug'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $ids = DB::table('permissions')->pluck('id', 'slug');

        foreach (PermissionCatalog::replacements() as $from => $to) {
            $oldId = $ids[$from] ?? null;
            $newId = $ids[$to] ?? null;
            if (! $oldId || ! $newId) {
                continue;
            }

            $roleIds = DB::table('role_permissions')->where('permission_id', $oldId)->pluck('role_id');
            foreach ($roleIds as $roleId) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'permission_id' => $newId],
                    []
                );
            }
            DB::table('role_permissions')->where('permission_id', $oldId)->delete();
        }

        $employeeViewId = $ids['employees.view'] ?? null;
        $orgChartId = $ids['org_chart.view'] ?? null;
        if ($employeeViewId && $orgChartId) {
            $roleIds = DB::table('role_permissions')->where('permission_id', $employeeViewId)->pluck('role_id');
            foreach ($roleIds as $roleId) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'permission_id' => $orgChartId],
                    []
                );
            }
        }

        $deviceManageId = $ids['devices.manage'] ?? null;
        $deviceViewId = $ids['devices.view'] ?? null;
        if ($deviceManageId && $deviceViewId) {
            $roleIds = DB::table('role_permissions')->where('permission_id', $deviceManageId)->pluck('role_id');
            foreach ($roleIds as $roleId) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'permission_id' => $deviceViewId],
                    []
                );
            }
        }

        $keep = collect(PermissionCatalog::all())->pluck('slug')->all();
        $retired = DB::table('permissions')->whereNotIn('slug', $keep)->pluck('id');
        if ($retired->isNotEmpty()) {
            DB::table('role_permissions')->whereIn('permission_id', $retired)->delete();
            DB::table('permissions')->whereIn('id', $retired)->delete();
        }
    }

    public function down(): void
    {
        // Forward-only cleanup of retired permission slugs.
    }
};
