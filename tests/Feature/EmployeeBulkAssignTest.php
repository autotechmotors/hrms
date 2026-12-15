<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentEvent;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class EmployeeBulkAssignTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_employees_index_renders_role_parent_and_child_controls_without_bulk_department(): void
    {
        $org = $this->makeCompany('BULK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $emp = $this->makeEmployee($org, 'B001');

        $this->actingAsScoped($hr)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('Assign Role / Parent / Person')
            ->assertSee('id="bulkAssignRole"', false)
            ->assertSee('id="bulkAssignParent"', false)
            ->assertSee('id="bulkAssignChildren"', false)
            ->assertDontSee('id="bulkAssignDepartment"', false);

        $this->actingAsScoped($hr)
            ->getJson(route('employees.bulk-assign.options'))
            ->assertOk()
            ->assertJsonPath('parent_options.0.id', $emp->id)
            ->assertJsonPath('child_options.0.id', $emp->id);
    }

    public function test_bulk_assign_role_parent_and_assign_person_with_child_enabled_and_guards(): void
    {
        $org = $this->makeCompany('BLK');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $directorRole = Role::query()->where('slug', 'director')->firstOrFail();
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();
        $employeeRole = Role::query()->where('slug', 'employee')->firstOrFail();

        $director = $this->makeEmployee($org, 'BLK001');
        $director->update(['role_id' => $directorRole->id]);

        $managerCandidate = $this->makeEmployee($org, 'BLK002', $director->id);
        $subOne = $this->makeEmployee($org, 'BLK003', $director->id);
        $subTwo = $this->makeEmployee($org, 'BLK004', $director->id);

        // Assign Role (Manager, has_child=1) + Parent (Director) + Assign Person ([subOne, subTwo]) in one request.
        $this->actingAsScoped($hr)->postJson(route('employees.bulk-assign'), [
            'ids' => [$managerCandidate->id],
            'role_action' => 'set',
            'role_id' => $managerRole->id,
            'parent_action' => 'set',
            'reporting_manager_id' => $director->id,
            'child_ids' => [$subOne->id, $subTwo->id, $managerCandidate->id],
            'movement_reason' => 'Team restructure',
        ])->assertOk()
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('assigned', 2)
            ->assertJsonPath('skipped', 1); // Self-assignment skipped cleanly

        $managerCandidate->refresh();
        $this->assertSame($managerRole->id, $managerCandidate->role_id);
        $this->assertSame($director->id, $managerCandidate->reporting_manager_id);
        $this->assertTrue($managerCandidate->user->hasRole('manager'));
        $this->assertSame($managerCandidate->id, $subOne->fresh()->reporting_manager_id);
        $this->assertSame($managerCandidate->id, $subTwo->fresh()->reporting_manager_id);

        $this->assertDatabaseHas('employment_events', [
            'employee_id' => $subOne->id,
            'event_type' => 'transfer',
            'to_manager_id' => $managerCandidate->id,
            'reason' => 'Team restructure',
        ]);

        // Selecting a role with has_child=0 (Employee) rejects child_ids cleanly.
        $this->actingAsScoped($hr)->postJson(route('employees.bulk-assign'), [
            'ids' => [$subOne->id],
            'role_action' => 'set',
            'role_id' => $employeeRole->id,
            'parent_action' => 'keep',
            'child_ids' => [$subTwo->id],
        ])->assertStatus(422)
            ->assertJsonValidationErrors('child_ids');

        // Bulk updating multiple employees' Role + Parent succeeds without child_ids.
        $this->actingAsScoped($hr)->postJson(route('employees.bulk-assign'), [
            'ids' => [$subOne->id, $subTwo->id],
            'role_action' => 'set',
            'role_id' => $employeeRole->id,
            'parent_action' => 'set',
            'reporting_manager_id' => $managerCandidate->id,
        ])->assertOk()
            ->assertJsonPath('updated', 2)
            ->assertJsonPath('skipped', 0);

        $this->assertSame($employeeRole->id, $subOne->fresh()->role_id);
        $this->assertSame($employeeRole->id, $subTwo->fresh()->role_id);
        $this->assertSame(1, EmploymentEvent::query()->where('employee_id', $subTwo->id)->count());
    }

    public function test_bulk_assign_preview_resolves_filtered_ids_and_respects_clear_and_permissions(): void
    {
        $org = $this->makeCompany('FLT');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $otherDept = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Packing',
            'code' => 'PK',
            'is_active' => true,
        ]);
        $directorRole = Role::query()->where('slug', 'director')->firstOrFail();
        $employeeRole = Role::query()->where('slug', 'employee')->firstOrFail();

        $parent = $this->makeEmployee($org, 'FLT001');
        $parent->update(['role_id' => $directorRole->id]);

        $inDept = $this->makeEmployee($org, 'FLT002', $parent->id);
        $inDept->update(['role_id' => $directorRole->id]);

        $inOther = $this->makeEmployee($org, 'FLT003', $parent->id);
        $inOther->update(['department_id' => $otherDept->id]);

        // Preview with filter matches only Packing department.
        $this->actingAsScoped($hr)->postJson(route('employees.bulk-assign'), [
            'preview' => 1,
            'department_id' => $otherDept->id,
        ])->assertOk()
            ->assertExactJson(['ids' => [$inOther->id]]);

        // Assigning children requires exactly 1 selected parent row.
        $this->actingAsScoped($hr)->postJson(route('employees.bulk-assign'), [
            'ids' => [$parent->id, $inDept->id],
            'role_action' => 'keep',
            'parent_action' => 'keep',
            'child_ids' => [$inOther->id],
        ])->assertStatus(422)
            ->assertJsonValidationErrors('child_ids');

        // Clearing parent fails if role requires reporting manager.
        $this->actingAsScoped($hr)->postJson(route('employees.bulk-assign'), [
            'ids' => [$inOther->id],
            'role_action' => 'set',
            'role_id' => $employeeRole->id,
            'parent_action' => 'clear',
        ])->assertOk()
            ->assertJsonPath('updated', 0)
            ->assertJsonPath('skipped', 1);

        // Clearing parent + role together succeeds cleanly.
        $this->actingAsScoped($hr)->postJson(route('employees.bulk-assign'), [
            'ids' => [$inDept->id],
            'role_action' => 'clear',
            'parent_action' => 'clear',
        ])->assertOk()
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('skipped', 0);

        $inDept->refresh();
        $this->assertNull($inDept->role_id);
        $this->assertNull($inDept->reporting_manager_id);

        // User without employees.edit permission cannot call bulk-assign.
        $viewer = $this->makeUser('employee', $org['company']);
        $this->actingAsScoped($viewer)->postJson(route('employees.bulk-assign'), [
            'ids' => [$inOther->id],
            'role_action' => 'set',
            'role_id' => $directorRole->id,
            'parent_action' => 'keep',
        ])->assertForbidden();
    }
}
