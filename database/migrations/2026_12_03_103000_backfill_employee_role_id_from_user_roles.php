<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('employees')
            ->whereNull('role_id')
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->get(['id', 'user_id']);

        foreach ($rows as $row) {
            $roleId = DB::table('user_roles')
                ->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('user_roles.user_id', $row->user_id)
                ->where('roles.is_active', true)
                ->orderByDesc('roles.has_child')
                ->orderBy('roles.id')
                ->value('roles.id');

            if ($roleId) {
                DB::table('employees')->where('id', $row->id)->update(['role_id' => $roleId]);
            }
        }
    }

    public function down(): void
    {
        //
    }
};
