<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class EmployeeLoginGenerateTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_generate_logins_covers_every_role_and_roleless_people(): void
    {
        $org = $this->makeCompany('LG1');
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();
        $hrRole = Role::query()->where('slug', 'hr-admin')->firstOrFail();
        $employeeRole = Role::query()->where('slug', 'employee')->firstOrFail();

        $boss = $this->makeEmployee($org, 'BOSS1');
        $boss->update(['role_id' => $hrRole->id, 'first_name' => 'Nisha', 'last_name' => 'Shah']);

        $manager = $this->makeEmployee($org, 'MGR01', $boss->id);
        $manager->update(['role_id' => $managerRole->id, 'first_name' => 'Priya', 'last_name' => 'Patel']);

        $worker = $this->makeEmployee($org, 'WRK01', $manager->id);
        $worker->update(['role_id' => $employeeRole->id, 'first_name' => 'Ravi', 'last_name' => 'Shah']);

        $orphan = $this->makeEmployee($org, 'ORPH1');
        $orphan->update(['role_id' => null, 'first_name' => 'Orphan', 'last_name' => 'Person']);

        $exit = Artisan::call('employees:generate-logins', ['--force' => true]);
        $this->assertSame(0, $exit);

        foreach ([$boss, $manager, $worker, $orphan] as $person) {
            $person->refresh();
            $this->assertNotNull($person->role_id, $person->employee_code);
            $this->assertNotEmpty($person->generated_password, $person->employee_code);
            $this->assertNotNull($person->user, $person->employee_code);
            $this->assertTrue(Hash::check($person->generated_password, $person->user->password), $person->employee_code);
        }

        $this->assertSame($employeeRole->id, $orphan->role_id);

        $this->post('/logout');
        $this->post('/login', [
            'employee_id' => $manager->employee_code,
            'password' => $manager->generated_password,
        ])->assertRedirect();
        $this->assertAuthenticatedAs($manager->user);
    }

    public function test_generate_logins_force_resets_existing_password(): void
    {
        $org = $this->makeCompany('LG2');
        $role = Role::query()->where('slug', 'employee')->firstOrFail();
        $person = $this->makeEmployee($org, 'RST01');
        $person->update(['role_id' => $role->id, 'first_name' => 'Kiran', 'last_name' => 'Shah']);

        Artisan::call('employees:generate-logins', ['--force' => true]);
        $first = $person->fresh()->generated_password;
        $this->assertNotEmpty($first);

        $person->update(['first_name' => 'Mehul']);
        Artisan::call('employees:generate-logins', ['--force' => true]);
        $second = $person->fresh()->generated_password;

        $this->assertNotSame($first, $second);
        $this->assertTrue(Hash::check($second, $person->fresh()->user->password));
    }
}
