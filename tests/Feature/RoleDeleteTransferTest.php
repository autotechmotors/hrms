<?php

namespace Tests\Feature;

use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class RoleDeleteTransferTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_deleting_a_role_moves_people_to_employee(): void
    {
        $org = $this->makeCompany('RDL');
        $admin = $this->makeUser('super-admin', $org['company']);
        $custom = Role::query()->create([
            'name' => 'Temp Lead',
            'slug' => 'temp-lead',
            'is_system' => false,
            'requires_mfa' => false,
            'has_parent' => true,
            'has_child' => false,
            'is_active' => true,
        ]);
        $employee = $this->makeEmployee($org, 'RDL1');
        $employee->update(['role_id' => $custom->id]);
        $login = $this->makeUser('employee', $org['company']);
        $login->roles()->sync([$custom->id]);
        $employee->update(['user_id' => $login->id]);

        $this->actingAsScoped($admin)
            ->get(route('roles.index'))
            ->assertOk()
            ->assertSee('aria-label="Edit"', false)
            ->assertSee('aria-label="Delete"', false);

        $this->actingAsScoped($admin)
            ->delete(route('roles.destroy', $custom))
            ->assertRedirect()
            ->assertSessionHas('success');

        $fallback = Role::query()->where('slug', 'employee')->firstOrFail();
        $this->assertDatabaseMissing('roles', ['id' => $custom->id]);
        $this->assertSame($fallback->id, (int) $employee->fresh()->role_id);
        $this->assertTrue($login->fresh()->roles()->where('roles.id', $fallback->id)->exists());
        $this->assertFalse($login->fresh()->roles()->where('roles.id', $custom->id)->exists());
    }

    public function test_employee_and_super_admin_roles_cannot_be_deleted(): void
    {
        $admin = $this->makeUser('super-admin');
        $employeeRole = Role::query()->where('slug', 'employee')->firstOrFail();
        $super = Role::query()->where('slug', 'super-admin')->firstOrFail();

        $this->actingAsScoped($admin)
            ->delete(route('roles.destroy', $employeeRole))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->actingAsScoped($admin)
            ->delete(route('roles.destroy', $super))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('roles', ['id' => $employeeRole->id, 'slug' => 'employee']);
        $this->assertDatabaseHas('roles', ['id' => $super->id, 'slug' => 'super-admin']);
    }

    public function test_roles_index_shows_delete_on_every_role_card(): void
    {
        $admin = $this->makeUser('super-admin');
        $roles = Role::query()->count();

        $html = $this->actingAsScoped($admin)
            ->get(route('roles.index'))
            ->assertOk()
            ->getContent();

        $this->assertSame($roles, substr_count($html, 'aria-label="Delete"'));
    }
}
