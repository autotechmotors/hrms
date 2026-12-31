<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('department_work_hours', 'out_inactive_minutes')) {
            Schema::table('department_work_hours', function (Blueprint $table): void {
                $table->unsignedSmallInteger('out_inactive_minutes')->nullable()->after('hours_per_day');
            });
        }

        $indexes = collect(Schema::getIndexes('gate_passes'))->pluck('name');
        if (! $indexes->contains('gate_passes_employee_active')) {
            Schema::table('gate_passes', function (Blueprint $table): void {
                $table->index(['employee_id', 'status', 'expires_at'], 'gate_passes_employee_active');
            });
        }

        $permissions = [
            ['slug' => 'gate_passes.edit', 'name' => 'Gate Pass — Edit', 'group' => 'gate_passes'],
            ['slug' => 'gate_passes.approve', 'name' => 'Gate Pass — Approve', 'group' => 'gate_passes'],
            ['slug' => 'gate_passes.reject', 'name' => 'Gate Pass — Reject', 'group' => 'gate_passes'],
            ['slug' => 'gate_passes.cancel', 'name' => 'Gate Pass — Cancel', 'group' => 'gate_passes'],
            ['slug' => 'gate_passes.delete', 'name' => 'Gate Pass — Delete', 'group' => 'gate_passes'],
        ];
        foreach ($permissions as $permission) {
            Permission::query()->updateOrCreate(['slug' => $permission['slug']], $permission);
        }

        $ids = Permission::query()->whereIn('slug', array_column($permissions, 'slug'))->pluck('id');
        $decide = Permission::query()->where('slug', 'gate_passes.decide')->value('id');
        foreach (Role::query()->with('permissions')->get() as $role) {
            if ($role->slug === 'super-admin') {
                $role->permissions()->syncWithoutDetaching($ids);
                continue;
            }
            if ($role->slug === 'hr-admin') {
                $grant = Permission::query()->whereIn('slug', ['gate_passes.approve', 'gate_passes.reject'])->pluck('id');
                $role->permissions()->syncWithoutDetaching($grant);
                continue;
            }
            if ($decide && $role->permissions->contains('id', $decide)) {
                $grant = Permission::query()->whereIn('slug', ['gate_passes.approve', 'gate_passes.reject'])->pluck('id');
                $role->permissions()->syncWithoutDetaching($grant);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('department_work_hours', 'out_inactive_minutes')) {
            Schema::table('department_work_hours', function (Blueprint $table): void {
                $table->dropColumn('out_inactive_minutes');
            });
        }
        $indexes = collect(Schema::getIndexes('gate_passes'))->pluck('name');
        if ($indexes->contains('gate_passes_employee_active')) {
            Schema::table('gate_passes', function (Blueprint $table): void {
                $table->dropIndex('gate_passes_employee_active');
            });
        }
    }
};
