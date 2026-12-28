<?php

namespace Tests\Feature;

use App\Models\EmployeeDocument;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class RolePermissionModulesTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_role_form_lists_nav_modules_without_retired_extras(): void
    {
        $admin = $this->makeUser('super-admin');

        $html = $this->actingAsScoped($admin)
            ->get(route('roles.create'))
            ->assertOk()
            ->assertSee('Employees')
            ->assertSee('Org Chart')
            ->assertSee('Attendance')
            ->assertSee('Leave Management')
            ->assertSee('Gate Pass')
            ->assertSee('Hours & pay / Salary sheets')
            ->assertSee('Advances & Deductions')
            ->assertSee('Categories')
            ->assertSee('Statuses')
            ->assertDontSee('name="slug"', false)
            ->assertDontSee('Employee Documents')
            ->assertDontSee('Employee Exits')
            ->assertDontSee('Employee types')
            ->assertDontSee('Users —')
            ->getContent();

        $this->assertStringContainsString('name="permissions[]"', $html);
        $this->assertTrue(Permission::query()->where('slug', 'org_chart.view')->exists());
        $this->assertFalse(Permission::query()->where('slug', 'employees.export')->exists());
        $this->assertFalse(Permission::query()->where('slug', 'payroll.process')->exists());
    }

    public function test_catalog_matches_seeded_permission_slugs(): void
    {
        $expected = collect(PermissionCatalog::all())->pluck('slug')->sort()->values()->all();
        $actual = Permission::query()->pluck('slug')->sort()->values()->all();

        $this->assertSame($expected, $actual);
    }

    public function test_manager_keeps_org_chart_and_attendance_without_admin_modules(): void
    {
        $manager = Role::query()->where('slug', 'manager')->firstOrFail();
        $slugs = $manager->permissions()->pluck('slug')->all();

        $this->assertContains('org_chart.view', $slugs);
        $this->assertContains('attendance.view', $slugs);
        $this->assertContains('employees.view', $slugs);
        $this->assertNotContains('roles.view', $slugs);
        $this->assertNotContains('salary.manage', $slugs);
        $this->assertNotContains('devices.manage', $slugs);
    }

    public function test_role_edit_lists_new_profile_documents_bank_slips_and_notes_modules(): void
    {
        $admin = $this->makeUser('super-admin');
        $employeeRole = Role::query()->where('slug', 'employee')->firstOrFail();

        $this->actingAsScoped($admin)
            ->get(route('roles.edit', $employeeRole))
            ->assertOk()
            ->assertSee('My Profile & Self-Service')
            ->assertSee('Documents')
            ->assertSee('Employee Bank Details')
            ->assertSee('Salary Slips')
            ->assertSee('Employee Notes')
            ->assertSee('Edit ID, Photo &amp; Password', false)
            ->assertSee('Filter modules or permissions');
    }

    public function test_self_profile_view_and_edit_locks_employee_id_photo_and_password(): void
    {
        $org = $this->makeCompany('PRF');
        $emp = $this->makeEmployee($org, 'PRF001');
        $role = Role::query()->where('slug', 'employee')->firstOrFail();
        $user = $this->makeUser('employee', $org['company']);
        $emp->update(['user_id' => $user->id, 'role_id' => $role->id]);
        $originalPasswordHash = $user->password;

        $this->actingAsScoped($user->fresh())
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('PRF001')
            ->assertSee('Photo locked')
            ->assertSee('Managed by HR')
            ->assertDontSee('name="password"', false)
            ->assertDontSee('name="photograph"', false)
            ->assertDontSee('name="employee_code"', false);

        $this->actingAsScoped($user->fresh())
            ->put(route('profile.update'), [
                'email' => 'prf001@example.test',
                'phone' => '9876543210',
                'address' => 'Plot 12, Surat',
                'employee_code' => 'HACK999',
                'password' => 'newpass123',
            ])
            ->assertRedirect(route('profile.edit'));

        $emp->refresh();
        $user->refresh();
        $this->assertSame('PRF001', $emp->employee_code);
        $this->assertSame('9876543210', $emp->phone);
        $this->assertSame('Plot 12, Surat', $emp->address);
        $this->assertSame($originalPasswordHash, $user->password);

        // Removing profile.edit switches /profile to read-only and blocks PUT /profile.
        $permEditId = Permission::query()->where('slug', 'profile.edit')->value('id');
        $role->permissions()->detach($permEditId);

        $this->actingAsScoped($user->fresh())
            ->get(route('more'))
            ->assertOk()
            ->assertSee('View profile')
            ->assertSee('PRF001');

        $this->actingAsScoped($user->fresh())
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('View only')
            ->assertDontSee('Save details');

        $this->actingAsScoped($user->fresh())
            ->put(route('profile.update'), ['phone' => '9999999999'])
            ->assertForbidden();
    }

    public function test_documents_and_employee_bank_permissions_enforce_view_add_and_edit_separately(): void
    {
        $org = $this->makeCompany('DOCB');
        $emp = $this->makeEmployee($org, 'DB001');
        $viewOnlyRole = Role::query()->create([
            'name' => 'View Only Staff',
            'slug' => 'view-only-staff',
            'is_system' => false,
            'requires_mfa' => false,
            'has_parent' => false,
            'has_child' => false,
            'is_active' => true,
        ]);
        $viewOnlyRole->permissions()->sync(
            Permission::query()->whereIn('slug', [
                'dashboard.view',
                'profile.view',
                'employees.view',
                'documents.view',
                'employee_bank.view',
            ])->pluck('id')
        );

        $user = User::factory()->create();
        $user->roles()->sync([$viewOnlyRole->id]);
        $emp->update(['user_id' => $user->id, 'role_id' => $viewOnlyRole->id]);

        $doc = EmployeeDocument::query()->create([
            'employee_id' => $emp->id,
            'title' => 'Aadhaar',
            'file_path' => 'employee-documents/'.$emp->id.'/aadhaar.pdf',
            'original_name' => 'aadhaar.pdf',
            'mime' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $user->id,
        ]);

        // View only: cannot add document, cannot delete document, cannot add bank
        $this->actingAsScoped($user->fresh())
            ->post(route('employees.documents.store', $emp), [
                'title' => 'PAN',
                'document' => UploadedFile::fake()->create('pan.pdf', 10, 'application/pdf'),
            ])
            ->assertForbidden();

        $this->actingAsScoped($user->fresh())
            ->delete(route('employees.documents.destroy', [$emp, $doc]))
            ->assertForbidden();

        $this->actingAsScoped($user->fresh())
            ->post(route('employees.bank-accounts.store', $emp), [
                'beneficiary_name' => 'DB User',
                'bank_name' => 'Kotak Mahindra Bank',
                'account_number' => '4549145666',
                'ifsc' => 'KKBK0000841',
                'effective_from' => '2026-12-01',
            ])
            ->assertForbidden();

        // Grant bank add (without bank edit): first bank save succeeds; overwriting existing active bank is 403
        $bankAddPerm = Permission::query()->where('slug', 'employee_bank.create')->value('id');
        $viewOnlyRole->permissions()->attach($bankAddPerm);

        $this->actingAsScoped($user->fresh())
            ->post(route('employees.bank-accounts.store', $emp), [
                'beneficiary_name' => 'DB User',
                'bank_name' => 'Kotak Mahindra Bank',
                'account_number' => '4549145666',
                'ifsc' => 'KKBK0000841',
                'effective_from' => '2026-12-01',
            ])
            ->assertRedirect();

        $this->actingAsScoped($user->fresh())
            ->post(route('employees.bank-accounts.store', $emp), [
                'beneficiary_name' => 'DB User',
                'bank_name' => 'State Bank of India',
                'account_number' => '35619956679',
                'ifsc' => 'SBIN0002106',
                'effective_from' => '2026-12-10',
            ])
            ->assertForbidden();

        // Grant bank edit: replacing active bank succeeds
        $bankEditPerm = Permission::query()->where('slug', 'employee_bank.edit')->value('id');
        $viewOnlyRole->permissions()->attach($bankEditPerm);

        $this->actingAsScoped($user->fresh())
            ->post(route('employees.bank-accounts.store', $emp), [
                'beneficiary_name' => 'DB User',
                'bank_name' => 'State Bank of India',
                'account_number' => '35619956679',
                'ifsc' => 'SBIN0002106',
                'effective_from' => '2026-12-10',
            ])
            ->assertRedirect();
    }

    public function test_employee_edit_without_credentials_permission_keeps_id_photo_and_password_locked(): void
    {
        $org = $this->makeCompany('CRD');
        $target = $this->makeEmployee($org, 'CRD001');
        $editorRole = Role::query()->create([
            'name' => 'Roster Editor',
            'slug' => 'roster-editor',
            'is_system' => false,
            'requires_mfa' => false,
            'has_parent' => false,
            'has_child' => false,
            'is_active' => true,
        ]);
        $editorRole->permissions()->sync(
            Permission::query()->whereIn('slug', [
                'employees.view',
                'employees.edit',
            ])->pluck('id')
        );
        $editor = User::factory()->create();
        $editor->roles()->sync([$editorRole->id]);
        $editor->scopes()->create(['scope_type' => 'company', 'scope_id' => $org['company']->id]);

        $this->actingAsScoped($editor->fresh())
            ->get(route('employees.edit', $target))
            ->assertOk()
            ->assertSee('Locked — ID cannot be changed')
            ->assertSee('Photograph is view-only');

        $this->actingAsScoped($editor->fresh())
            ->put(route('employees.update', $target), [
                'employee_code' => 'OVERWRITE99',
                'department_id' => $target->department_id,
                'employee_type_id' => $target->employee_type_id,
                'employment_status_id' => $target->employment_status_id,
                'first_name' => 'Updated',
                'last_name' => 'Person',
                'joining_date' => '2026-01-01',
                'salary_type' => 'hours',
            ])
            ->assertRedirect();

        $target->refresh();
        $this->assertSame('CRD001', $target->employee_code);
        $this->assertSame('Updated', $target->first_name);
    }
}
