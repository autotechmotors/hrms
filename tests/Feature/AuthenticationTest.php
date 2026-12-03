<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_user_without_employee_or_role_cannot_sign_in(): void
    {
        $user = User::factory()->create([
            'email' => 'norole@hrms.test',
            'password' => 'password',
            'is_active' => true,
        ]);

        $this->post('/login', [
            'employee_id' => 'norole@hrms.test',
            'password' => 'password',
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertGuest();
        $this->assertFalse($user->fresh()->hasStaffLogin());
    }

    public function test_employee_id_and_generated_password_sign_in(): void
    {
        $org = $this->makeCompany('AUTH1');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $roleId = \App\Models\Role::query()->where('slug', 'manager')->value('id');

        $this->actingAsScoped($hr)
            ->post(route('employees.store'), [
                'department_id' => $org['department']->id,
                'employee_type_id' => $org['type']->id,
                'employment_status_id' => $org['status']->id,
                'first_name' => 'Kiran',
                'last_name' => 'Shah',
                'joining_date' => '2026-04-01',
                'salary_type' => 'hours',
                'role_id' => $roleId,
                'reporting_manager_id' => $this->makeEmployee($org, 'BOSS1')->id,
            ])
            ->assertRedirect();

        $employee = Employee::query()->where('first_name', 'Kiran')->where('last_name', 'Shah')->firstOrFail();
        $this->assertNotNull($employee->generated_password);
        $this->assertNotNull($employee->user);

        $this->post('/logout');

        $this->post('/login', [
            'employee_id' => $employee->employee_code,
            'password' => $employee->generated_password,
        ])->assertRedirect();

        $this->assertAuthenticatedAs($employee->user);
    }

    public function test_plain_saved_password_is_accepted_once_and_stored_as_bcrypt(): void
    {
        $org = $this->makeCompany('AUTH2');
        $employee = $this->makeEmployee($org, 'PLAIN1');
        $user = $this->makeUser('hr-admin', $org['company']);
        $employee->update(['user_id' => $user->id, 'role_id' => $user->roles()->value('id')]);
        DB::table('users')->where('id', $user->id)->update(['password' => 'PlainPass1']);

        $this->post('/login', [
            'employee_id' => 'PLAIN1',
            'password' => 'PlainPass1',
        ])->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $stored = (string) $user->fresh()->password;
        $this->assertNotSame('PlainPass1', $stored);
        $this->assertTrue(Hash::check('PlainPass1', $stored));
    }

    public function test_login_rejects_unknown_credentials(): void
    {
        $this->post('/login', [
            'employee_id' => 'MISSING',
            'password' => 'WrongPass1',
        ])->assertRedirect()->assertSessionHas('error');
    }

    public function test_login_is_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', [
                'employee_id' => 'LIMIT1',
                'password' => 'WrongPass1',
            ])->assertStatus(302);
        }

        $this->post('/login', [
            'employee_id' => 'LIMIT1',
            'password' => 'WrongPass1',
        ])->assertStatus(429);
    }

    public function test_privileged_user_must_confirm_an_authenticator(): void
    {
        $org = $this->makeCompany('AUTH3');
        $employee = $this->makeEmployee($org, 'ADMIN1');
        $user = User::factory()->create([
            'email' => 'admin@example.test',
            'password' => 'Admin@12345',
            'is_active' => true,
        ]);
        $user->roles()->attach(\App\Models\Role::query()->where('slug', 'super-admin')->value('id'));
        $employee->update([
            'user_id' => $user->id,
            'role_id' => \App\Models\Role::query()->where('slug', 'super-admin')->value('id'),
        ]);

        $this->post('/login', [
            'employee_id' => 'ADMIN1',
            'password' => 'Admin@12345',
        ])->assertRedirect(route('two-factor.setup'));

        $this->get(route('two-factor.setup'))->assertOk();
        $user->refresh();

        $code = (new Google2FA())->getCurrentOtp($user->two_factor_secret);

        $this->post(route('two-factor.setup'), ['code' => $code])
            ->assertRedirect(route('two-factor.recovery'));

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_email_still_works_for_accounts_without_an_employee(): void
    {
        $user = User::factory()->create([
            'email' => 'lonely@hrms.test',
            'password' => 'Admin@12345',
            'is_active' => true,
        ]);
        $user->roles()->attach(\App\Models\Role::query()->where('slug', 'hr-admin')->value('id'));

        $this->post('/login', [
            'employee_id' => 'lonely@hrms.test',
            'password' => 'Admin@12345',
        ])->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }
}
