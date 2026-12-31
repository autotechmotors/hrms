<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\CompanySetting;
use App\Models\DepartmentWorkHour;
use App\Models\Employee;
use App\Models\EmployeeWorkHour;
use App\Models\GatePass;
use App\Services\Devices\FaceAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class OutShiftChangeTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    private array $org;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->org = $this->makeCompany('SHF');
        DepartmentWorkHour::query()->create([
            'department_id' => $this->org['department']->id,
            'hours_per_day' => 9.5,
            'weekday_start' => '08:30:00',
            'weekday_end' => '18:00:00',
            'night_weekday_start' => '21:00:00',
            'night_weekday_end' => '06:00:00',
        ]);
        $this->employee = $this->makeEmployee($this->org, 'S1');
        EmployeeWorkHour::query()->create([
            'employee_id' => $this->employee->id,
            'uses_department' => false,
            'shift_kind' => 'day',
            'hours_per_day' => 9.5,
            'weekday_start' => '08:30:00',
            'weekday_end' => '18:00:00',
            'night_weekday_start' => '21:00:00',
            'night_weekday_end' => '06:00:00',
        ]);
        CompanySetting::forCompany($this->org['company']->id)->update(['out_inactive_minutes' => 10]);
        AttendanceDay::query()->create([
            'employee_id' => $this->employee->id,
            'work_date' => '2026-12-28',
            'punch_in' => '08:30:00',
            'status' => 'present',
            'source' => 'device',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $this->employee->id,
            'punched_at' => Carbon::parse('2026-12-28 08:30:00', 'Asia/Kolkata'),
            'direction' => 'in',
            'external_key' => 'shift-in',
        ]);
        $this->employee->update(['out_door_closed' => true]);
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:15:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_shortening_the_shift_opens_out_at_the_new_buffer_without_a_pass(): void
    {
        $faces = app(FaceAccess::class);
        $this->assertFalse($faces->allowsFace($this->employee, now()));

        $this->saveOwnHours('12:20');

        $this->assertFalse($faces->allowsFace($this->employee->fresh(), Carbon::parse('2026-12-28 12:09:00', 'Asia/Kolkata')));
        $this->assertTrue($faces->allowsFace($this->employee->fresh(), Carbon::parse('2026-12-28 12:10:00', 'Asia/Kolkata')));
        $this->assertTrue($faces->allowsFace($this->employee->fresh(), now()));
        $this->assertSame(0, GatePass::query()->where('employee_id', $this->employee->id)->count());
    }

    public function test_moving_the_end_later_closes_the_old_window(): void
    {
        $this->saveOwnHours('12:20');
        $faces = app(FaceAccess::class);
        $this->assertTrue($faces->allowsFace($this->employee->fresh(), now()));

        $this->saveOwnHours('13:00');

        $this->assertFalse($faces->allowsFace($this->employee->fresh(), now()));
        $this->assertTrue($faces->allowsFace($this->employee->fresh(), Carbon::parse('2026-12-28 12:50:00', 'Asia/Kolkata')));
    }

    public function test_switching_today_to_night_drops_the_day_end_window(): void
    {
        $this->saveOwnHours('12:20');
        $this->assertTrue(app(FaceAccess::class)->allowsFace($this->employee->fresh(), now()));

        $user = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($user)
            ->postJson(route('employees.shifts.update', $this->employee), [
                'year' => 2026,
                'month' => 12,
                'continuous' => 'night',
            ])
            ->assertOk();

        $this->assertFalse(app(FaceAccess::class)->allowsFace($this->employee->fresh(), now()));
        $this->assertTrue(app(FaceAccess::class)->allowsFace($this->employee->fresh(), Carbon::parse('2026-12-29 05:50:00', 'Asia/Kolkata')));
    }

    public function test_department_hours_move_only_people_who_use_them(): void
    {
        $own = $this->employee;
        $deptPerson = $this->makeEmployee($this->org, 'S2');
        AttendanceDay::query()->create([
            'employee_id' => $deptPerson->id,
            'work_date' => '2026-12-28',
            'punch_in' => '08:30:00',
            'status' => 'present',
            'source' => 'device',
        ]);
        $user = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.departments.store', $this->org['department']), $this->clocks('12:20'))
            ->assertOk();

        $faces = app(FaceAccess::class);
        $this->assertTrue($faces->allowsFace($deptPerson->fresh(), now()));
        $this->assertFalse($faces->allowsFace($own->fresh(), now()));
    }

    public function test_an_approved_pass_and_a_hand_close_still_win_after_a_shift_change(): void
    {
        $this->saveOwnHours('18:00');
        GatePass::query()->create([
            'company_id' => $this->org['company']->id,
            'number' => 'GP-SHIFT',
            'employee_id' => $this->employee->id,
            'date' => '2026-12-28',
            'out_time' => '12:10:00',
            'duration_minutes' => 60,
            'work_type' => 'personal',
            'reason' => 'Bank',
            'status' => GatePass::STATUS_APPROVED,
            'expires_at' => '2026-12-28 13:10:00',
        ]);
        $faces = app(FaceAccess::class);
        $this->assertTrue($faces->allowsFace($this->employee->fresh(), now()));

        $this->employee->update(['out_door_forced' => true]);
        $this->assertFalse($faces->allowsFace($this->employee->fresh(), now()));
    }

    private function saveOwnHours(string $end): void
    {
        $user = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.employees.hours', $this->employee), $this->clocks($end) + [
                'mode' => 'own',
                'shift_kind' => 'day',
            ])
            ->assertOk();
    }

    /**
     * @return array<string, string>
     */
    private function clocks(string $end): array
    {
        return [
            'weekday_start' => '08:30',
            'weekday_end' => $end,
            'sunday_start' => '08:00',
            'sunday_end' => '13:00',
            'night_weekday_start' => '21:00',
            'night_weekday_end' => '06:00',
        ];
    }
}
