<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
