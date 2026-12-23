<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\Devices\FaceAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class EmployeeBlockTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    /** @return array{0: array, 1: array<string, User>, 2: array<string, Employee>} */
    private function line(): array
    {
        $org = $this->makeCompany('BLK');
        $users = ['hr' => $this->makeUser('hr-admin', $org['company'])];
        $people = [];
        $parent = null;
        foreach (['director', 'head', 'manager', 'employee'] as $slug) {
            $person = $this->makeEmployee($org, strtoupper(substr($slug, 0, 3)).'1', $parent);
            $users[$slug] = $this->makeUser($slug, $org['company']);
            $person->update(['user_id' => $users[$slug]->id, 'role_id' => Role::query()->where('slug', $slug)->value('id')]);
            $people[$slug] = $person;
            $parent = $person->id;
        }
        $people['under'] = $this->makeEmployee($org, 'UND1', $people['employee']->id);

        return [$org, $users, $people];
    }

    private function block(User $actor, Employee $person, bool $blocked = true)
    {
        return $this->actingAsScoped($actor)->patchJson(
            route('employees.blocked', $person),
            ['is_blocked' => $blocked ? 1 : 0],
            ['X-Requested-With' => 'XMLHttpRequest']
        );
    }

    public function test_blocking_closes_in_out_and_login_and_unblocking_opens_them(): void
    {
        [, $users, $people] = $this->line();
        $worker = $people['employee'];

        $this->block($users['hr'], $worker)->assertOk()
            ->assertJson(['is_blocked' => true, 'in_suspended' => true, 'out_door_closed' => true]);
        $worker->refresh();
        $this->assertTrue($worker->out_door_forced);
        $this->assertFalse($users['employee']->fresh()->hasStaffLogin());
        $this->assertFalse(app(FaceAccess::class)->allowsFace($worker, now(), true));

        $this->actingAsScoped($users['employee']->fresh())->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAsScoped($users['hr'])
            ->patchJson(route('employees.suspended', $worker), ['in_suspended' => 0])
            ->assertStatus(422);
        $this->actingAsScoped($users['hr'])
            ->patchJson(route('employees.out-door', $worker), ['out_door_closed' => 0])
            ->assertStatus(422);
        $this->assertTrue($worker->fresh()->in_suspended);

        $this->block($users['hr'], $worker, false)->assertOk()
            ->assertJson(['is_blocked' => false, 'in_suspended' => false, 'out_door_closed' => false]);
        $this->assertTrue($users['employee']->fresh()->hasStaffLogin());
    }

    public function test_blocked_people_show_down_to_head_and_no_lower(): void
    {
        [, $users, $people] = $this->line();
        $worker = $people['employee'];
        $this->block($users['hr'], $worker)->assertOk();

        foreach (['hr', 'director', 'head'] as $role) {
            $this->assertContains($worker->id, Employee::query()->visibleTo($users[$role]->fresh())->pluck('id')->all(), $role);
        }

        $visible = Employee::query()->visibleTo($users['manager']->fresh())->pluck('id')->all();
        $this->assertNotContains($worker->id, $visible);
        // The people under a blocked person stay with their parent line.
        $this->assertContains($people['under']->id, $visible);

        $this->actingAsScoped($users['manager']->fresh())
            ->get(route('employees.index'))
            ->assertOk()
            ->assertDontSee('data-employee-row="'.$worker->id.'"', false)
            ->assertDontSee($worker->employee_code)
            ->assertSee('data-employee-row="'.$people['under']->id.'"', false);
        $this->actingAsScoped($users['manager']->fresh())
            ->get('/employees/'.$worker->id)
            ->assertNotFound();
        $this->actingAsScoped($users['head']->fresh())
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('data-employee-row="'.$worker->id.'"', false);
    }

    public function test_someone_blocked_earlier_is_closed_by_the_minute_task(): void
    {
        [, , $people] = $this->line();
        $worker = $people['employee'];
        $worker->update(['is_blocked' => true]);

        app(FaceAccess::class)->syncOpen();

        $worker->refresh();
        $this->assertTrue($worker->in_suspended);
        $this->assertTrue($worker->out_door_closed);
        $this->assertFalse($people['manager']->fresh()->in_suspended);
    }

    public function test_nobody_blocks_their_own_login(): void
    {
        [$org, $users] = $this->line();
        $own = $this->makeEmployee($org, 'OWN1');
        $own->update(['user_id' => $users['hr']->id]);

        $this->block($users['hr']->fresh(), $own)->assertStatus(422);
        $this->assertFalse($own->fresh()->is_blocked);
    }
}
