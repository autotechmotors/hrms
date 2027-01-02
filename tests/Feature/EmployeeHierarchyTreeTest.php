<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class EmployeeHierarchyTreeTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
    }

    public function test_mobile_directory_is_active_only_and_pages_cards_without_management_actions(): void
    {
        $org = $this->makeCompany('MOB');
        $admin = $this->makeUser('super-admin', $org['company']);
        $role = Role::where('slug', 'manager')->firstOrFail();
        $blocked = $this->makeEmployee($org, 'BLOCK01');
        $blocked->forceFill(['is_blocked' => true, 'role_id' => $role->id])->save();
        $disabled = $this->makeUser('employee', $org['company']);
        $disabled->update(['is_active' => false]);
        $this->makeEmployee($org, 'DISABLED')->update(['user_id' => $disabled->id]);
        $exit = $org['status']->replicate()->fill(['code' => 'EXIT', 'name' => 'Exited', 'is_exit' => true]);
        $exit->save();
        $this->makeEmployee($org, 'EXITED')->update(['employment_status_id' => $exit->id]);
        foreach (range(1, 13) as $n) {
            $person = $this->makeEmployee($org, sprintf('EMP%02d', $n));
            $person->forceFill(['role_id' => $role->id, 'phone' => '9876543210', 'generated_password' => 'DemoSecret'])->save();
        }
        $filters = ['department_id' => $org['department']->id, 'role_id' => $role->id, 'blocked' => '1', 'per_page' => 'all'];
        $this->actingAsScoped($admin)->withHeader('User-Agent', 'iPhone Mobile');
        $page = $this->get(route('employees.index', $filters))->assertOk();
        $page->assertSee('directory-mobile')->assertSee('data-last="2"', false)
            ->assertSee('EMP01')->assertSee('9876543210')->assertSee('****ret')
            ->assertSee('rel="next"', false)->assertDontSee('EMP13')->assertDontSee('BLOCK01')
            ->assertDontSee('id="elExportBtn"', false)->assertDontSee('id="refreshDeviceParity"', false)
            ->assertDontSee('class="el-block-toggle"', false);
        $this->get(route('employees.index', $filters + ['partial' => 1, 'page' => 2]))
            ->assertOk()->assertSee('EMP13')->assertDontSee('EMP01')->assertDontSee('BLOCK01');
        $this->getJson(route('employees.sidebar-tree'))->assertOk()->assertJsonPath('can_see_blocked', false)
            ->assertJsonPath('total_employees', 13)->assertJsonMissingPath('groups.inactive');
        $this->actingAsScoped($this->makeUser('manager', $org['company']))
            ->get(route('employees.index', ['partial' => 1, 'mobile_list' => 1]))
            ->assertOk()->assertSee('EMP01')->assertDontSee('DemoSecret')->assertDontSee('****ret');
    }

    public function test_directory_restricts_inactive_rows_even_with_explicit_filters(): void
    {
        $org = $this->makeCompany('DIR');
        $this->makeEmployee($org, 'BLOCK02')->forceFill(['is_blocked' => true])->save();
        $owner = Role::create(['name' => 'Owner', 'slug' => 'owner', 'is_active' => true]);
        $owner->permissions()->sync(Role::where('slug', 'director')->firstOrFail()->permissions->modelKeys());
        foreach (['hr-admin', 'director', 'manager', 'head', 'owner', 'super-admin'] as $slug) {
            $allowed = in_array($slug, ['head', 'owner', 'super-admin'], true);
            $this->actingAsScoped($this->makeUser($slug, $org['company']))
                ->getJson(route('employees.sidebar-tree'))->assertOk()->assertJsonPath('can_see_blocked', $allowed);
            $page = $this->get(route('employees.index', ['blocked' => '1', 'partial' => 1]))->assertOk();
            $allowed ? $page->assertSee('BLOCK02') : $page->assertDontSee('BLOCK02');
            $this->get(route('employees.index', ['mobile_list' => 1, 'partial' => 1, 'blocked' => 1]))
                ->assertOk()->assertDontSee('BLOCK02');
        }
    }

    public function test_sidebar_tree_only_includes_departments_with_assigned_roles(): void
    {
        $org = $this->makeCompany('AUT');
        $deptB = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Bonding',
            'code' => 'BND',
            'is_active' => true,
        ]);
        $deptEmptyRoles = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Cutting',
            'code' => 'CUT',
            'is_active' => true,
        ]);

        $directorRole = Role::query()->where('slug', 'director')->firstOrFail();
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();

        Role::where('slug', 'head')->update(['name' => 'Team Head']);
        Role::where('slug', 'hr-admin')->update(['name' => 'Head']);
        $hr = $this->makeUser('hr-admin', $org['company']);

        $dir = $this->makeEmployee($org, 'ATDIR1');
        $dir->forceFill(['role_id' => $directorRole->id, 'department_id' => $org['department']->id])->save();

        $mgr1 = $this->makeEmployee($org, 'ATMGR1', $dir->id);
        $mgr1->forceFill(['role_id' => $managerRole->id, 'department_id' => $org['department']->id])->save();

        $mgr2 = $this->makeEmployee($org, 'ATMGR2', $dir->id);
        $mgr2->forceFill(['role_id' => $managerRole->id, 'department_id' => $deptB->id])->save();

        // Employee with NO role set in Cutting dept -> Cutting must NOT appear in sidebar tree.
        $noRole = $this->makeEmployee($org, 'ATNOR1');
        $noRole->forceFill(['role_id' => null, 'department_id' => $deptEmptyRoles->id])->save();

        $payload = $this->actingAsScoped($hr)
            ->getJson(route('employees.sidebar-tree'))
            ->assertOk()
            ->json();

        $deptNames = collect($payload['departments'])->pluck('department_name')->all();
        $this->assertSame(['Bonding', 'Dept'], $deptNames);
        $this->assertSame(4, $payload['total_employees']);
        $this->assertSame(route('employees.index'), $payload['all_employees_url']);

        $deptNode = collect($payload['departments'])->firstWhere('department_name', 'Dept');
        $this->assertSame(2, $deptNode['total']);
        $this->assertSame(['Director', 'Manager'], collect($deptNode['roles'])->pluck('role_name')->all());
        $this->assertTrue($payload['can_see_blocked']);
        $this->assertSame(4, $payload['groups']['all']['total']);
        $this->assertSame(4, $payload['groups']['active']['total']);
        $this->assertSame(0, $payload['groups']['inactive']['total']);
        $this->assertSame(['Director', 'Manager'], collect($payload['groups']['all']['roles'])->pluck('role_name')->all());

        $blocked = $this->makeEmployee($org, 'ATBLK1');
        $blocked->forceFill(['role_id' => $managerRole->id, 'department_id' => $org['department']->id, 'is_blocked' => true])->save();

        $blockedPayload = $this->actingAsScoped($hr)
            ->getJson(route('employees.sidebar-tree'))
            ->assertOk()
            ->json();
        $this->assertSame(5, $blockedPayload['groups']['all']['total']);
        $this->assertSame(4, $blockedPayload['groups']['active']['total']);
        $this->assertSame(1, $blockedPayload['groups']['inactive']['total']);

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['blocked' => 1, 'partial' => 1]))
            ->assertOk()
            ->assertSee('data-copy="Employee ID: ATBLK1"', false)
            ->assertDontSee('data-copy="Employee ID: ATMGR1"', false);

        $this->actingAsScoped($hr)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('id="navEmpTreeToggle" aria-expanded="false"', false);

        $manager = $this->makeUser('manager', $org['company']);
        $managerTree = $this->actingAsScoped($manager)
            ->getJson(route('employees.sidebar-tree'))
            ->assertOk()
            ->json();
        $this->assertFalse($managerTree['can_see_blocked']);
        $this->assertArrayNotHasKey('inactive', $managerTree['groups']);
        $this->assertSame(4, $managerTree['groups']['all']['total']);

        // Filtering employees.index by department_id and role_id returns only ATMGR2 (total = 1),
        // while ATDIR1 only appears inside ATMGR2's Parent column, not as an employee row.
        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['department_id' => $deptB->id, 'role_id' => $managerRole->id, 'partial' => 1]))
            ->assertOk()
            ->assertSee('data-total="1"', false)
            ->assertSee('data-copy="Employee ID: ATMGR2"', false)
            ->assertSee('ATDIR1')
            ->assertDontSee('data-copy="Employee ID: ATDIR1"', false)
            ->assertDontSee('data-copy="Employee ID: ATMGR1"', false)
            ->assertDontSee('data-copy="Employee ID: ATNOR1"', false);
    }

    public function test_employee_list_renders_parent_column_without_image_and_assigned_tree_popup(): void
    {
        $org = $this->makeCompany('AUT');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $directorRole = Role::query()->where('slug', 'director')->firstOrFail();
        $headRole = Role::query()->where('slug', 'head')->firstOrFail();
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();
        $empRole = Role::query()->where('slug', 'employee')->firstOrFail();

        $director = Employee::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'role_id' => $directorRole->id,
            'employee_code' => 'DIR01',
            'first_name' => 'Raj',
            'last_name' => 'Director',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ]);

        $head = Employee::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'role_id' => $headRole->id,
            'reporting_manager_id' => $director->id,
            'employee_code' => 'HED01',
            'first_name' => 'Amit',
            'last_name' => 'Head',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ]);

        $manager = Employee::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'role_id' => $managerRole->id,
            'reporting_manager_id' => $head->id,
            'employee_code' => 'MGR01',
            'first_name' => 'Neha',
            'last_name' => 'Manager',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ]);

        $worker = Employee::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'role_id' => $empRole->id,
            'reporting_manager_id' => $manager->id,
            'employee_code' => 'WRK01',
            'first_name' => 'Karan',
            'last_name' => 'Worker',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ]);

        $outsider = Employee::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'employee_code' => 'SOLO1',
            'first_name' => 'Solo',
            'last_name' => 'Person',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ]);

        $html = $this->actingAsScoped($hr)
            ->get(route('employees.index', ['partial' => 1]))
            ->assertOk()
            ->assertSee('<th>Parent</th>', false)
            ->assertSee('Assigned')
            ->assertSee('class="el-parent-cell"', false)
            ->assertSee('data-assigned-url="'.route('employees.assigned', $director).'"', false)
            ->assertSee('>3</button>', false) // Director has Head + Manager + Worker (3 total descendants)
            ->assertSee('>2</button>', false) // Head has Manager + Worker (2 total descendants)
            ->assertSee('>1</button>', false); // Manager has Worker (1 total descendant)

        // Clicking Assigned count on Director returns nested tree of Head -> Manager -> Worker only (never Solo).
        $team = $this->actingAsScoped($hr)
            ->getJson(route('employees.assigned', $director))
            ->assertOk()
            ->json();

        $this->assertSame(1, $team['direct_count']);
        $this->assertSame(3, $team['total_count']);
        $this->assertSame('HED01', $team['tree'][0]['employee_code'] ?? null);
        $this->assertSame('MGR01', $team['tree'][0]['children'][0]['employee_code'] ?? null);
        $this->assertSame('WRK01', $team['tree'][0]['children'][0]['children'][0]['employee_code'] ?? null);

        $serialized = json_encode($team);
        $this->assertIsString($serialized);
        $this->assertStringNotContainsString('SOLO1', $serialized);
    }
}
