<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $salaryView = DB::table('permissions')->where('slug', 'salary.view')->value('id');
        $advanceView = DB::table('permissions')->where('slug', 'advances.view')->value('id');
        if (! $salaryView || ! $advanceView) {
            return;
        }

        $roles = DB::table('roles')->whereIn('slug', ['employee', 'manager', 'head', 'director'])->pluck('id', 'slug');

        foreach ($roles as $slug => $roleId) {
            DB::table('role_permissions')->updateOrInsert(
                ['role_id' => $roleId, 'permission_id' => $advanceView],
            );
            if ($slug === 'employee') {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'permission_id' => $salaryView],
                );
            }
        }
    }

    public function down(): void
    {
        $salaryView = DB::table('permissions')->where('slug', 'salary.view')->value('id');
        $advanceView = DB::table('permissions')->where('slug', 'advances.view')->value('id');
        $roles = DB::table('roles')->whereIn('slug', ['employee', 'manager', 'head', 'director'])->pluck('id');
        if ($advanceView) {
            DB::table('role_permissions')->whereIn('role_id', $roles)->where('permission_id', $advanceView)->delete();
        }
        $employee = DB::table('roles')->where('slug', 'employee')->value('id');
        if ($salaryView && $employee) {
            DB::table('role_permissions')->where('role_id', $employee)->where('permission_id', $salaryView)->delete();
        }
    }
};
