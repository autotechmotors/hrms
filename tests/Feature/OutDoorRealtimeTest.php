<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\CompanySetting;
use App\Models\DepartmentWorkHour;
use App\Models\Employee;
use App\Models\EmployeeWorkHour;
use App\Models\GatePass;
use App\Models\GatePassSetting;
use App\Services\Devices\FaceAccess;
use App\Services\GatePass\OutDoorAuthorizationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class OutDoorRealtimeTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    private array $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->org = $this->makeCompany('RTM');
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
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-28 11:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_one_shift_change_updates_out_authorization_at_once(): void
    {
        $employee = $this->inside('ONE1');
        $this->assertFalse($this->allows($employee));

        $this->saveHours($employee, '12:20');
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:15:00', 'Asia/Kolkata'));

        $this->assertTrue($this->allows($employee->fresh()));
        $this->assertSame('12:10', app(OutDoorAuthorizationService::class)->opensAtForShift($employee->fresh())->format('H:i'));
    }

    public function test_two_shift_changes_keep_only_the_latest_window(): void
    {
        $first = $this->inside('MUL1');
        $second = $this->inside('MUL2');
        $this->saveHours($first, '12:20');
        $this->saveHours($second, '13:00');
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:15:00', 'Asia/Kolkata'));

        $this->assertTrue($this->allows($first->fresh()));
        $this->assertFalse($this->allows($second->fresh()));

        $this->saveHours($first, '13:00');
        $this->assertFalse($this->allows($first->fresh()));
    }

    public function test_saving_a_pending_pass_recalculates_and_keeps_out_closed(): void
    {
        $employee = $this->inside('PEN1');
        $user = $this->login($employee, 'employee');

        $this->actingAsScoped($user)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee->id, '12:10'))
            ->assertOk();

        $this->assertSame(GatePass::STATUS_PENDING, GatePass::query()->value('status'));
        $this->assertFalse($this->allows($employee->fresh()));
    }

    public function test_approve_reject_cancel_delete_and_edit_update_out_at_once(): void
    {
        $employee = $this->inside('LIF1');
        $staff = $this->login($employee, 'employee');
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $admin = $this->makeUser('super-admin', $this->org['company']);

        $this->actingAsScoped($staff)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee->id, '12:10'))
            ->assertOk();
        $pass = GatePass::query()->first();

        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'Asia/Kolkata'));
        $this->actingAsScoped($hr)->postJson(route('gate-passes.approve', $pass))->assertOk();
        $this->assertTrue($this->allows($employee->fresh()));

        $this->actingAsScoped($admin)
            ->postJson(route('gate-passes.cancel', $pass), ['decision_note' => 'Plans changed'])
            ->assertOk();
        $this->assertFalse($this->allows($employee->fresh()));

        $employee2 = $this->inside('LIF2');
        $staff2 = $this->login($employee2, 'employee');
        $this->actingAsScoped($staff2)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee2->id, '12:10'))
            ->assertOk();
        $pending = GatePass::query()->where('employee_id', $employee2->id)->first();
        $this->actingAsScoped($staff2)
            ->putJson(route('gate-passes.update', $pending), $this->passPayload($employee2->id, '14:00') + [
                'leave_type' => 'return',
                'duration_time' => '01:00',
            ])
            ->assertOk();
        $this->assertSame('14:00', substr((string) $pending->fresh()->out_time, 0, 5));
        $this->assertFalse($this->allows($employee2->fresh()));

        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.reject', $pending), ['decision_note' => 'Not today'])
            ->assertOk();
        $this->assertSame(GatePass::STATUS_REJECTED, $pending->fresh()->status);
        $this->assertFalse($this->allows($employee2->fresh()));

        $employee3 = $this->inside('LIF3');
        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee3->id, '12:10'))
            ->assertOk();
        $approved = GatePass::query()->where('employee_id', $employee3->id)->first();
        $this->assertTrue($this->allows($employee3->fresh()));
        $this->actingAsScoped($admin)->deleteJson(route('gate-passes.destroy', $approved))->assertOk();
        $this->assertFalse($this->allows($employee3->fresh()));
    }

    public function test_a_shift_change_keeps_out_open_while_a_pass_is_still_active(): void
    {
        $employee = $this->inside('SHP1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'Asia/Kolkata'));

        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee->id, '12:10'))
            ->assertOk();
        $this->assertTrue($this->allows($employee->fresh()));

        $this->saveHours($employee, '19:00');
        $this->assertTrue($this->allows($employee->fresh()));
        $this->assertNotNull(app(\App\Services\Operations\GatePassAccess::class)->authorized($employee->fresh(), now()->timezone('Asia/Kolkata')));
    }

    public function test_approving_at_1240_opens_a_1240_pass_inside_the_buffer(): void
    {
        $employee = $this->inside('BUF1');
        $staff = $this->login($employee, 'employee');
        $hr = $this->makeUser('hr-admin', $this->org['company']);

        $this->actingAsScoped($staff)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee->id, '12:40'))
            ->assertOk();
        $pass = GatePass::query()->first();
        $this->assertFalse($this->allows($employee->fresh()));

        Carbon::setTestNow(Carbon::parse('2026-12-28 12:40:00', 'Asia/Kolkata'));
        $this->actingAsScoped($hr)->postJson(route('gate-passes.approve', $pass))->assertOk();
        $this->assertTrue($this->allows($employee->fresh()));
        $this->assertSame('12:30', app(\App\Services\Operations\GatePassAccess::class)->opensAt($pass->fresh())->format('H:i'));
    }

    public function test_pause_out_lock_all_on_and_off_recalculates_inside_people(): void
    {
        $employee = $this->inside('PAU1');
        $admin = $this->makeUser('super-admin', $this->org['company']);
        $during = Carbon::parse('2026-12-28 11:00:00', 'Asia/Kolkata');

        $this->actingAsScoped($admin)
            ->postJson(route('settings.out-lock.update'), ['paused' => 1, 'scope' => 'all'])
            ->assertOk();
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee->fresh(), $during));

        $this->actingAsScoped($admin)
            ->postJson(route('settings.out-lock.update'), ['paused' => 0, 'scope' => 'all'])
            ->assertOk();
        $this->assertFalse(app(FaceAccess::class)->allowsFace($employee->fresh(), $during));
    }

    public function test_a_second_approved_window_does_not_revive_a_deleted_pass(): void
    {
        $employee = $this->inside('TWO1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $admin = $this->makeUser('super-admin', $this->org['company']);
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'Asia/Kolkata'));

        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee->id, '12:10'))
            ->assertOk();
        $first = GatePass::query()->first();
        $this->actingAsScoped($admin)->deleteJson(route('gate-passes.destroy', $first))->assertOk();

        GatePassSetting::forCompany($this->org['company']->id)->update(['prevent_duplicate_active' => false]);
        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee->id, '12:05'))
            ->assertOk();

        $this->assertTrue($this->allows($employee->fresh()));
        $this->assertSame(1, GatePass::query()->where('status', GatePass::STATUS_APPROVED)->count());
    }

    public function test_a_future_month_shift_does_not_change_todays_out_window(): void
    {
        $employee = $this->inside('FUT1');
        $user = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($user)
            ->postJson(route('employees.shifts.update', $employee), [
                'year' => 2027,
                'month' => 1,
                'continuous' => 'night',
            ])
            ->assertOk();

        $this->assertFalse($this->allows($employee->fresh()));
        $this->assertSame('17:50', app(OutDoorAuthorizationService::class)->opensAtForShift($employee->fresh())->format('H:i'));
    }

    public function test_night_shift_and_a_later_save_replace_the_old_end(): void
    {
        $employee = $this->inside('NIT1');
        EmployeeWorkHour::query()->updateOrCreate(
            ['employee_id' => $employee->id],
            [
                'uses_department' => false,
                'shift_kind' => 'night',
                'weekday_start' => '08:30:00',
                'weekday_end' => '18:00:00',
                'night_weekday_start' => '21:00:00',
                'night_weekday_end' => '06:00:00',
            ]
        );
        app(OutDoorAuthorizationService::class)->syncEmployee($employee);
        Carbon::setTestNow(Carbon::parse('2026-12-28 13:00:00', 'Asia/Kolkata'));
        $this->assertFalse($this->allows($employee->fresh()));
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee->fresh(), Carbon::parse('2026-12-29 05:50:00', 'Asia/Kolkata')));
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
            'external_key' => 'rt-'.$code,
        ]);
        $employee->update(['out_door_closed' => true]);

        return $employee;
    }

    private function login(Employee $employee, string $role)
    {
        $user = $this->makeUser($role, $this->org['company']);
        $employee->update(['user_id' => $user->id]);

        return $user->fresh(['employee', 'roles']);
    }

    private function saveHours(Employee $employee, string $end): void
    {
        $user = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.employees.hours', $employee), [
                'mode' => 'own',
                'shift_kind' => 'day',
                'weekday_start' => '08:30',
                'weekday_end' => $end,
                'sunday_start' => '08:00',
                'sunday_end' => '13:00',
                'night_weekday_start' => '21:00',
                'night_weekday_end' => '06:00',
            ])
            ->assertOk();
    }

    private function allows(Employee $employee): bool
    {
        return app(FaceAccess::class)->allowsFace($employee, now()->timezone('Asia/Kolkata'));
    }

    /**
     * @return array<string, mixed>
     */
    private function passPayload(int $employeeId, string $out): array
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
