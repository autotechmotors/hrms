<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Services\AuditLogger;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;

class RoleAndPermissionSeeder extends Seeder
{
    public function run(): void
    {
        AuditLogger::withoutAuditing(function (): void {
            foreach (PermissionCatalog::all() as $permission) {
                Permission::query()->updateOrCreate(['slug' => $permission['slug']], $permission);
            }

            $retired = collect(PermissionCatalog::replacements())->keys()->all();
            if ($retired !== []) {
                $ids = Permission::query()->whereIn('slug', $retired)->pluck('id');
                if ($ids->isNotEmpty()) {
                    \Illuminate\Support\Facades\DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
                    Permission::query()->whereIn('id', $ids)->delete();
                }
            }

            Permission::query()
                ->whereNotIn('slug', collect(PermissionCatalog::all())->pluck('slug'))
                ->each(function (Permission $permission): void {
                    \Illuminate\Support\Facades\DB::table('role_permissions')->where('permission_id', $permission->id)->delete();
                    $permission->delete();
                });

            $all = Permission::query()->pluck('id', 'slug');

            $this->role('Super Admin', 'super-admin', true, true, $all->values()->all(), false, true);
            $this->role('HR Admin', 'hr-admin', true, false, $all->except([
                'gate_passes.edit',
                'gate_passes.cancel',
                'gate_passes.delete',
            ])->values()->all(), false, true);
            $this->role('Payroll Admin', 'payroll-admin', true, true, $all->only([
                'dashboard.view', 'profile.view', 'employees.view', 'org_chart.view', 'employee_notes.view',
                'documents.view', 'employee_bank.view', 'employee_rent.view', 'employee_rent.edit',
                'bank_accounts.view', 'bank.view',
                'salary.view', 'salary.draft', 'salary.manage', 'salary_slips.view', 'salary_slips.export',
                'advances.view', 'advances.manage', 'holidays.view',
            ])->values()->all());
            $this->role('Accounts', 'accounts', true, true, $all->only([
                'dashboard.view', 'profile.view', 'employees.view', 'org_chart.view', 'employee_notes.view',
                'documents.view', 'employee_bank.view', 'employee_rent.view', 'employee_rent.edit',
                'bank.view', 'bank_accounts.view', 'bank_accounts.manage', 'payments.release',
                'salary.view', 'salary.draft', 'salary.manage', 'salary.decide', 'salary_slips.view', 'salary_slips.export',
                'advances.view', 'advances.manage', 'advances.decide', 'holidays.view',
            ])->values()->all());
            $this->role('Manager', 'manager', true, false, $all->only([
                'dashboard.view', 'profile.view', 'profile.edit',
                'employees.view', 'documents.view', 'documents.create',
                'employee_bank.view', 'employee_bank.create', 'employee_bank.edit',
                'employee_rent.view', 'employee_rent.edit',
                'org_chart.view', 'employee_notes.view', 'employee_notes.create', 'employee_notes.edit', 'employee_notes.delete', 'employee_notes.readers',
                'attendance.view', 'leave.view', 'leave.create', 'holidays.view',
                'gate_passes.view', 'gate_passes.create',
                'salary.draft', 'advances.view',
            ])->values()->all(), true, true);
            $this->role('Head', 'head', true, false, $all->only([
                'dashboard.view', 'profile.view', 'profile.edit',
                'employees.view', 'documents.view', 'documents.create',
                'employee_bank.view', 'employee_bank.create', 'employee_bank.edit',
                'employee_rent.view', 'employee_rent.edit',
                'org_chart.view', 'employee_notes.view', 'employee_notes.create', 'employee_notes.edit', 'employee_notes.delete', 'employee_notes.readers',
                'attendance.view', 'leave.view', 'leave.create', 'holidays.view',
                'gate_passes.view', 'gate_passes.create',
                'salary.draft', 'advances.view',
            ])->values()->all(), true, true);
            $this->role('Director', 'director', true, false, $all->only([
                'dashboard.view', 'profile.view', 'profile.edit',
                'employees.view', 'documents.view', 'documents.create',
                'employee_bank.view', 'employee_bank.create', 'employee_bank.edit',
                'employee_rent.view', 'employee_rent.edit',
                'org_chart.view', 'employee_notes.view', 'employee_notes.create', 'employee_notes.edit', 'employee_notes.delete', 'employee_notes.readers',
                'attendance.view', 'reports.view', 'leave.view', 'leave.create', 'holidays.view',
                'gate_passes.view', 'gate_passes.create',
                'salary.draft', 'advances.view',
            ])->values()->all(), false, true);
            $this->role('Device Administrator', 'device-administrator', true, false, $all->only([
                'dashboard.view', 'profile.view', 'devices.view', 'devices.manage',
                'employees.view', 'employees.biometrics', 'org_chart.view', 'employee_notes.view', 'holidays.view',
            ])->values()->all());
            $this->role('Employee', 'employee', true, false, $all->only([
                'dashboard.view', 'profile.view', 'profile.edit',
                'employees.view', 'documents.view', 'documents.create',
                'employee_bank.view', 'employee_bank.create', 'employee_bank.edit',
                'employee_rent.view',
                'org_chart.view', 'employee_notes.view', 'attendance.view',
                'leave.view', 'leave.create', 'holidays.view',
                'gate_passes.view', 'gate_passes.create',
                'salary.view', 'salary_slips.view', 'salary_slips.export', 'advances.view',
            ])->values()->all(), true, false);
        });
    }

    /**
     * @param  list<int>  $permissionIds
     */
    private function role(string $name, string $slug, bool $system, bool $mfa, array $permissionIds, bool $hasParent = false, bool $hasChild = false): void
    {
        $role = Role::query()->updateOrCreate(['slug' => $slug], [
            'name' => $name,
            'is_system' => $system,
            'requires_mfa' => $mfa,
            'has_parent' => $hasParent,
            'has_child' => $hasChild,
            'is_active' => true,
        ]);
        $role->permissions()->sync($permissionIds);
    }
}
