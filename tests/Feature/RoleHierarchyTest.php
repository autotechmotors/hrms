<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class RoleHierarchyTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_manager_role_is_seeded_with_parent_and_child_flags(): void
    {
        $manager = Role::query()->where('slug', 'manager')->firstOrFail();
        $hr = Role::query()->where('slug', 'hr-admin')->firstOrFail();

        $this->assertTrue($manager->has_parent);
        $this->assertTrue($manager->has_child);
        $this->assertTrue($manager->is_active);
        $this->assertFalse($hr->has_parent);
        $this->assertTrue($hr->has_child);
    }

    public function test_role_form_saves_hierarchy_flags(): void
    {
        $admin = $this->makeUser('super-admin');
        $role = Role::query()->where('slug', 'manager')->firstOrFail();

        $this->actingAsScoped($admin)
            ->get(route('roles.edit', $role))
            ->assertOk()
            ->assertSee('It has parent')
            ->assertSee('It has child')
            ->assertSee('employee form ma Parent select required');

        $this->actingAsScoped($admin)
            ->put(route('roles.update', $role), [
                'name' => 'Manager',
                'slug' => 'manager',
                'has_parent' => '1',
                'has_child' => '0',
                'is_active' => '1',
                'requires_mfa' => '0',
            ])
            ->assertRedirect(route('roles.index'));

        $role->refresh();
        $this->assertTrue($role->has_parent);
        $this->assertFalse($role->has_child);
    }

    public function test_has_child_role_makes_employee_a_supervisor(): void
    {
        $org = $this->makeCompany('RL1');
        $employee = $this->makeEmployee($org, 'MGR1');
        $user = $this->makeUser('manager', $org['company']);
        $employee->update(['user_id' => $user->id]);

        $this->assertTrue($employee->fresh()->canBeReportingManager());
        $this->assertTrue($employee->fresh()->isSupervisor());
        $this->assertTrue($employee->fresh()->needsReportingManager());
    }

    public function test_parent_list_includes_tree_parents_and_login_roles_without_role_id(): void
    {
        $org = $this->makeCompany('RLP');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $directorRole = Role::query()->where('slug', 'director')->firstOrFail();
        $headRole = Role::query()->where('slug', 'head')->firstOrFail();

        $vipul = $this->makeEmployee($org, 'VIP1');
        $vipulUser = $this->makeUser('director', $org['company']);
        $vipul->update(['user_id' => $vipulUser->id, 'role_id' => null]);

        $legacy = $this->makeEmployee($org, 'LEG1');
        $child = $this->makeEmployee($org, 'CHD1');
        $child->update(['reporting_manager_id' => $legacy->id]);

        $this->assertTrue($vipul->fresh()->canBeReportingManager());
        $this->assertTrue($legacy->fresh()->isParentCandidate());
        $this->assertFalse($legacy->fresh()->canBeReportingManager());

        $this->actingAsScoped($hr)
            ->get(route('employees.create'))
            ->assertOk()
            ->assertSee('VIP1')
            ->assertSee('LEG1');

        $target = $this->makeEmployee($org, 'HEAD1');
        $this->actingAsScoped($hr)
            ->get(route('employees.edit', $target))
            ->assertOk()
            ->assertSee('VIP1')
            ->assertSee('LEG1');

        $this->actingAsScoped($hr)
            ->put(route('employees.update', $target), [
                'department_id' => $org['department']->id,
                'employee_type_id' => $org['type']->id,
                'employment_status_id' => $org['status']->id,
                'first_name' => 'Test',
                'last_name' => 'HEAD1',
                'joining_date' => '2026-04-01',
                'salary_type' => 'hours',
                'role_id' => $headRole->id,
                'reporting_manager_id' => $legacy->id,
                'movement_reason' => 'Assign Head under legacy parent',
            ])
            ->assertRedirect();

        $this->assertSame($legacy->id, $target->fresh()->reporting_manager_id);
        $this->assertSame($headRole->id, $target->fresh()->role_id);
        $this->assertTrue($vipul->fresh()->canBeReportingManager());
        $this->assertNotNull($directorRole->id);
    }

    public function test_employee_with_parent_role_must_select_a_manager_from_child_roles(): void
    {
        $org = $this->makeCompany('RL2');
        $shop = $this->makeEmployee($org, 'SHOP');
        $lead = $this->makeEmployee($org, 'LEAD');
        $member = $this->makeEmployee($org, 'MEMB');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $leadUser = $this->makeUser('director', $org['company']);
        $memberUser = $this->makeUser('manager', $org['company']);
        $lead->update(['user_id' => $leadUser->id]);
        $member->update(['user_id' => $memberUser->id]);

        $this->actingAsScoped($hr)
            ->get(route('employees.edit', $member))
            ->assertOk()
            ->assertSee('LEAD')
            ->assertDontSee('SHOP')
            ->assertSee('role has a parent');

        $payload = [
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'first_name' => 'Test',
            'last_name' => 'MEMB',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ];

        $this->actingAsScoped($hr)
            ->put(route('employees.update', $member), $payload)
            ->assertSessionHasErrors('reporting_manager_id');

        $this->actingAsScoped($hr)
            ->put(route('employees.update', $member), $payload + [
                'reporting_manager_id' => $lead->id,
                'movement_reason' => 'Assign parent required by role',
            ])
            ->assertRedirect();

        $this->assertSame($lead->id, $member->fresh()->reporting_manager_id);
        $this->assertInstanceOf(Employee::class, $shop);
    }

    public function test_create_form_lists_roles_and_stores_the_chosen_role(): void
    {
        $org = $this->makeCompany('RL3');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $hrRole = Role::query()->where('slug', 'hr-admin')->firstOrFail();
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();

        $this->actingAsScoped($hr)
            ->get(route('employees.create'))
            ->assertOk()
            ->assertSee('name="role_id"', false)
            ->assertSee('HR Admin')
            ->assertSee('Manager')
            ->assertSee('can be a parent');

        $base = [
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'first_name' => 'Lead',
            'last_name' => 'Parent',
            'joining_date' => '2026-04-01',
            'role_id' => $hrRole->id,
            'salary_type' => 'hours',
        ];

        $this->actingAsScoped($hr)
            ->post(route('employees.store'), $base)
            ->assertRedirect();

        $lead = Employee::query()->where('employee_code', '!=', '')->where('first_name', 'Lead')->firstOrFail();
        $this->assertSame($hrRole->id, $lead->role_id);
        $this->assertTrue($lead->canBeReportingManager());

        $this->actingAsScoped($hr)
            ->post(route('employees.store'), [
                'department_id' => $org['department']->id,
                'employee_type_id' => $org['type']->id,
                'employment_status_id' => $org['status']->id,
                'first_name' => 'New',
                'last_name' => 'Manager',
                'joining_date' => '2026-04-02',
                'role_id' => $managerRole->id,
                'salary_type' => 'hours',
            ])
            ->assertSessionHasErrors('reporting_manager_id');

        $this->actingAsScoped($hr)
            ->post(route('employees.store'), [
                'department_id' => $org['department']->id,
                'employee_type_id' => $org['type']->id,
                'employment_status_id' => $org['status']->id,
                'first_name' => 'New',
                'last_name' => 'Manager',
                'joining_date' => '2026-04-02',
                'role_id' => $managerRole->id,
                'reporting_manager_id' => $lead->id,
                'salary_type' => 'hours',
            ])
            ->assertRedirect();

        $saved = Employee::query()->where('last_name', 'Manager')->firstOrFail();
        $this->assertSame($managerRole->id, $saved->role_id);
        $this->assertSame($lead->id, $saved->reporting_manager_id);

        $this->actingAsScoped($hr)
            ->get(route('employees.create'))
            ->assertSee('Lead Parent')
            ->assertSee('HR Admin');
    }

    public function test_users_module_is_removed_and_employee_role_creates_staff_login(): void
    {
        $org = $this->makeCompany('RL4');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();
        $lead = $this->makeEmployee($org, 'LEAD4');
        $lead->update(['role_id' => Role::query()->where('slug', 'hr-admin')->value('id')]);

        $this->actingAsScoped($hr)
            ->get('/users')
            ->assertRedirect('/employees');

        $this->actingAsScoped($hr)
            ->get(route('more'))
            ->assertOk()
            ->assertDontSee('User Management');

        $this->actingAsScoped($hr)
            ->post(route('employees.store'), [
                'department_id' => $org['department']->id,
                'employee_type_id' => $org['type']->id,
                'employment_status_id' => $org['status']->id,
                'first_name' => 'Kajal',
                'last_name' => 'Login',
                'email' => 'kajal.login@autotechmotors.com',
                'joining_date' => '2026-04-01',
                'role_id' => $managerRole->id,
                'reporting_manager_id' => $lead->id,
                'salary_type' => 'hours',
            ])
            ->assertRedirect();

        $saved = Employee::query()->where('email', 'kajal.login@autotechmotors.com')->firstOrFail();
        $this->assertSame($managerRole->id, $saved->role_id);
        $this->assertNotNull($saved->user);
        $this->assertTrue($saved->user->hasRole('manager'));
        $this->assertSame('kajal.login@autotechmotors.com', $saved->user->email);
        $this->assertNotEmpty($saved->generated_password);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($saved->generated_password, $saved->user->password));
    }

    public function test_parent_field_follows_selected_role_has_parent(): void
    {
        $org = $this->makeCompany('RLP');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $hrRole = Role::query()->where('slug', 'hr-admin')->firstOrFail();
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();
        $directorRole = Role::query()->where('slug', 'director')->firstOrFail();

        $create = $this->actingAsScoped($hr)
            ->get(route('employees.create'))
            ->assertOk()
            ->assertSee('data-parent-wrap', false)
            ->assertSee('data-has-parent="1"', false)
            ->assertSee('data-has-parent="0"', false)
            ->assertSee('data-search', false);

        $this->assertMatchesRegularExpression('/<div class="ef-parent" data-parent-wrap\s+hidden/', $create->getContent());

        $base = [
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'first_name' => 'Lead',
            'last_name' => 'NoParent',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ];

        $this->actingAsScoped($hr)
            ->post(route('employees.store'), $base + ['role_id' => $hrRole->id])
            ->assertRedirect();

        $lead = Employee::query()->where('first_name', 'Lead')->where('last_name', 'NoParent')->firstOrFail();
        $this->assertSame($hrRole->id, $lead->role_id);
        $this->assertNull($lead->reporting_manager_id);

        $this->actingAsScoped($hr)
            ->post(route('employees.store'), $base + [
                'first_name' => 'New',
                'last_name' => 'NeedsParent',
                'role_id' => $managerRole->id,
            ])
            ->assertSessionHasErrors('reporting_manager_id');

        $child = $this->makeEmployee($org, 'KID1');
        $child->update([
            'role_id' => $managerRole->id,
            'reporting_manager_id' => $lead->id,
        ]);

        $editManager = $this->actingAsScoped($hr)
            ->get(route('employees.edit', $child))
            ->assertOk();
        $this->assertDoesNotMatchRegularExpression('/<div class="ef-parent" data-parent-wrap\s+hidden/', $editManager->getContent());

        $this->actingAsScoped($hr)
            ->put(route('employees.update', $child), $base + [
                'first_name' => 'Test',
                'last_name' => 'KID1',
                'role_id' => $directorRole->id,
                'reporting_manager_id' => '',
                'movement_reason' => 'Director has no parent',
            ])
            ->assertRedirect();

        $child->refresh();
        $this->assertSame($directorRole->id, $child->role_id);
        $this->assertNull($child->reporting_manager_id);

        $editDirector = $this->actingAsScoped($hr)
            ->get(route('employees.edit', $child))
            ->assertOk();
        $this->assertMatchesRegularExpression('/<div class="ef-parent" data-parent-wrap\s+hidden/', $editDirector->getContent());
    }
}
