<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\CompanySetting;
use App\Models\DepartmentWorkHour;
use App\Models\Employee;
use App\Models\GatePass;
use App\Models\GatePassSetting;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Devices\FaceAccess;
use App\Services\Operations\GatePassAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class GatePassCompleteTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    private array $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->org = $this->makeCompany('GPC');
        DepartmentWorkHour::query()->create([
            'department_id' => $this->org['department']->id,
            'hours_per_day' => 9.5,
            'weekday_start' => '08:30:00',
            'weekday_end' => '18:00:00',
            'night_weekday_start' => '21:00:00',
            'night_weekday_end' => '06:00:00',
        ]);
        CompanySetting::forCompany($this->org['company']->id)->update(['out_inactive_minutes' => 10]);
        GatePassSetting::forCompany($this->org['company']->id)->update([
            'allow_self_apply' => true,
            'require_parent_approval' => true,
            'prevent_duplicate_active' => false,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-28 14:27:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_out_time_equal_to_now_opens_at_once(): void
    {
        $employee = $this->inside('EQ1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        Carbon::setTestNow(Carbon::parse('2026-12-28 14:33:00', 'Asia/Kolkata'));

        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->payload($employee->id, '14:33'))
            ->assertOk();

        $this->assertTrue($this->allows($employee->fresh()));
    }

    public function test_out_time_already_passed_opens_at_once(): void
    {
        $employee = $this->inside('PA1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        Carbon::setTestNow(Carbon::parse('2026-12-28 14:33:00', 'Asia/Kolkata'));

        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->payload($employee->id, '14:30'))
            ->assertOk();

        $this->assertTrue($this->allows($employee->fresh()));
        $this->assertTrue(app(GatePassAccess::class)->shouldActivateNow(GatePass::query()->first()));
    }

    public function test_pass_inside_the_buffer_opens_at_once(): void
    {
        $employee = $this->inside('BF1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);

        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->payload($employee->id, '14:33'))
            ->assertOk();

        $this->assertTrue($this->allows($employee->fresh()));
    }

    public function test_future_pass_waits_until_out_time_minus_buffer(): void
    {
        $employee = $this->inside('FU1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);

        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->payload($employee->id, '16:00'))
            ->assertOk();

        $pass = GatePass::query()->first();
        $this->assertFalse($this->allows($employee->fresh()));
        $this->assertSame('15:50', app(GatePassAccess::class)->opensAt($pass)->format('H:i'));
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee->fresh(), Carbon::parse('2026-12-28 15:50:00', 'Asia/Kolkata')));
        $this->assertFalse(app(FaceAccess::class)->allowsFace($employee->fresh(), Carbon::parse('2026-12-28 15:49:00', 'Asia/Kolkata')));
    }

    public function test_department_buffer_beats_the_company_fallback(): void
    {
        DepartmentWorkHour::query()->where('department_id', $this->org['department']->id)->update(['out_inactive_minutes' => 15]);
        $employee = $this->inside('DB1');
        $this->assertFalse(app(FaceAccess::class)->allowsFace($employee, Carbon::parse('2026-12-28 17:44:00', 'Asia/Kolkata')));
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee, Carbon::parse('2026-12-28 17:45:00', 'Asia/Kolkata')));
        $this->assertSame(15, app(GatePassAccess::class)->leadMinutesFor($employee->fresh(['department.workHour'])));
    }

    public function test_blank_department_buffer_uses_company_minutes(): void
    {
        $employee = $this->inside('FB1');
        $this->assertSame(10, app(GatePassAccess::class)->leadMinutesFor($employee));
        $this->assertFalse(app(FaceAccess::class)->allowsFace($employee, Carbon::parse('2026-12-28 17:49:00', 'Asia/Kolkata')));
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee, Carbon::parse('2026-12-28 17:50:00', 'Asia/Kolkata')));
    }

    public function test_active_pass_blocks_a_second_even_when_the_old_setting_is_off(): void
    {
        $employee = $this->inside('DU1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($hr)->postJson(route('gate-passes.store'), $this->payload($employee->id, '16:00'))->assertOk();

        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->payload($employee->id, '16:30'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('date');
    }

    public function test_pending_pass_blocks_a_second_request(): void
    {
        $employee = $this->inside('DU2');
        $user = $this->login($employee);
        $this->actingAsScoped($user)->postJson(route('gate-passes.store'), $this->payload($employee->id, '16:00'))->assertOk();

        $this->actingAsScoped($user)
            ->postJson(route('gate-passes.store'), $this->payload($employee->id, '16:30'))
            ->assertStatus(422)
            ->assertJsonPath('errors.date.0', 'You already have an active or pending Gate Pass. Please wait until it is completed, cancelled or rejected.');
    }

    public function test_a_new_pass_is_allowed_after_reject(): void
    {
        $employee = $this->inside('RJ1');
        $user = $this->login($employee);
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($user)->postJson(route('gate-passes.store'), $this->payload($employee->id, '16:00'))->assertOk();
        $pass = GatePass::query()->first();
        $this->actingAsScoped($hr)->postJson(route('gate-passes.reject', $pass), ['decision_note' => 'Not today'])->assertOk();

        $this->actingAsScoped($user)->postJson(route('gate-passes.store'), $this->payload($employee->id, '16:30'))->assertOk();
        $this->assertSame(2, GatePass::query()->where('employee_id', $employee->id)->count());
    }

    public function test_reject_keeps_the_shift_window_when_that_window_is_open(): void
    {
        $employee = $this->inside('SH1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        Carbon::setTestNow(Carbon::parse('2026-12-28 17:55:00', 'Asia/Kolkata'));
        $this->actingAsScoped($hr)->postJson(route('gate-passes.store'), $this->payload($employee->id, '17:55'))->assertOk();
        $this->assertTrue($this->allows($employee->fresh()));

        $pass = GatePass::query()->first();
        $admin = $this->makeUser('super-admin', $this->org['company']);
        $this->actingAsScoped($admin)->postJson(route('gate-passes.cancel', $pass), ['decision_note' => 'Stay'])->assertOk();
        $this->assertTrue($this->allows($employee->fresh()));
    }

    public function test_an_open_day_from_earlier_keeps_the_person_inside(): void
    {
        $employee = $this->makeEmployee($this->org, 'OLD1');
        AttendanceDay::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-12-26',
            'punch_in' => '08:30:00',
            'status' => 'present',
            'source' => 'device',
        ]);
        $employee->update(['out_door_closed' => true, 'out_lock_enforced' => true]);

        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee->fresh(), Carbon::parse('2026-12-28 14:27:00', 'Asia/Kolkata')));
        Carbon::setTestNow(Carbon::parse('2026-12-26 11:00:00', 'Asia/Kolkata'));
        $this->assertFalse(app(FaceAccess::class)->allowsFace($employee->fresh(), Carbon::parse('2026-12-26 11:00:00', 'Asia/Kolkata')));
    }

    public function test_approve_and_reject_permissions_are_independent(): void
    {
        $employee = $this->inside('PM1');
        $staff = $this->login($employee);
        $this->actingAsScoped($staff)->postJson(route('gate-passes.store'), $this->payload($employee->id, '16:00'))->assertOk();
        $pass = GatePass::query()->first();

        $viewer = $this->makeUser('employee', $this->org['company']);
        $role = Role::query()->where('slug', 'employee')->first();
        $approve = Permission::query()->where('slug', 'gate_passes.approve')->first();
        $role->permissions()->syncWithoutDetaching([$approve->id]);
        $viewer = $viewer->fresh(['roles.permissions', 'scopes']);

        $this->actingAsScoped($viewer)->postJson(route('gate-passes.reject', $pass), ['decision_note' => 'No'])->assertStatus(422);
        $this->actingAsScoped($viewer)->postJson(route('gate-passes.approve', $pass))->assertOk();
        $this->assertSame(GatePass::STATUS_APPROVED, $pass->fresh()->status);
    }

    public function test_saving_department_buffer_updates_that_department(): void
    {
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($hr)
            ->postJson(route('hours-pay.departments.store', $this->org['department']), [
                'weekday_start' => '08:30',
                'weekday_end' => '18:00',
                'sunday_start' => '08:00',
                'sunday_end' => '13:00',
                'night_weekday_start' => '21:00',
                'night_weekday_end' => '06:00',
                'out_inactive_minutes' => 5,
            ])
            ->assertOk();

        $this->assertSame(5, (int) DepartmentWorkHour::query()->where('department_id', $this->org['department']->id)->value('out_inactive_minutes'));
    }

    private function inside(string $code): Employee
    {
        $employee = $this->makeEmployee($this->org, $code);
        AttendanceDay::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-12-28',
            'punch_in' => '08:30:00',
            'status' => 'present',
            'source' => 'device',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'punched_at' => Carbon::parse('2026-12-28 08:30:00', 'Asia/Kolkata'),
            'direction' => 'in',
            'external_key' => 'gpc-'.$code,
        ]);
        $employee->update(['out_door_closed' => true]);

        return $employee;
    }

    private function login(Employee $employee)
    {
        $user = $this->makeUser('employee', $this->org['company']);
        $employee->update(['user_id' => $user->id]);

        return $user->fresh(['employee', 'roles']);
    }

    private function allows(Employee $employee): bool
    {
        return app(FaceAccess::class)->allowsFace($employee, now()->timezone('Asia/Kolkata'));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(int $employeeId, string $out): array
    {
        return [
            'employee_id' => $employeeId,
            'date' => '2026-12-28',
            'out_time' => $out,
            'leave_type' => 'return',
            'duration_time' => '01:00',
            'work_type' => 'personal',
            'reason' => 'Bank work nearby',
        ];
    }
}
