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
use App\Services\Operations\GatePassAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class OutEnableTimingTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set('Asia/Kolkata');
        parent::tearDown();
    }

    public function test_shift_end_1930_with_ten_minutes_opens_at_1920(): void
    {
        $employee = $this->dayPerson('19:30:00');
        $this->clockIn($employee, '2026-12-28', '09:00:00');
        $faces = app(FaceAccess::class);

        $this->assertFalse($faces->allowsFace($employee, Carbon::parse('2026-12-28 19:19:00', 'Asia/Kolkata')));
        $this->assertTrue($faces->allowsFace($employee, Carbon::parse('2026-12-28 19:20:00', 'Asia/Kolkata')));
        $this->assertTrue(app(GatePassAccess::class)->outAllowed($employee, Carbon::parse('2026-12-28 19:20:00', 'Asia/Kolkata')));
    }

    public function test_shift_end_1800_with_fifteen_minutes_opens_at_1745(): void
    {
        $employee = $this->dayPerson('18:00:00', 15);
        $this->clockIn($employee, '2026-12-28', '09:00:00');
        $faces = app(FaceAccess::class);

        $this->assertFalse($faces->allowsFace($employee, Carbon::parse('2026-12-28 17:44:00', 'Asia/Kolkata')));
        $this->assertTrue($faces->allowsFace($employee, Carbon::parse('2026-12-28 17:45:00', 'Asia/Kolkata')));
    }

    public function test_a_night_shift_opens_ten_minutes_before_the_morning_end(): void
    {
        $employee = $this->nightPerson();
        $this->clockIn($employee, '2026-12-28', '21:10:00');
        $faces = app(FaceAccess::class);

        $this->assertFalse($faces->allowsFace($employee, Carbon::parse('2026-12-29 05:49:00', 'Asia/Kolkata')));
        $this->assertTrue($faces->allowsFace($employee, Carbon::parse('2026-12-29 05:50:00', 'Asia/Kolkata')));
    }

    public function test_each_person_uses_their_own_shift_end(): void
    {
        $early = $this->dayPerson('18:00:00');
        $late = $this->dayPerson('19:30:00', 10, $early->company_id);
        EmployeeWorkHour::query()->create([
            'employee_id' => $late->id,
            'uses_department' => false,
            'shift_kind' => 'day',
            'weekday_start' => '09:00:00',
            'weekday_end' => '19:30:00',
        ]);
        $this->clockIn($early, '2026-12-28', '09:00:00');
        $this->clockIn($late, '2026-12-28', '09:00:00');
        $at = Carbon::parse('2026-12-28 17:50:00', 'Asia/Kolkata');
        $faces = app(FaceAccess::class);

        $this->assertTrue($faces->allowsFace($early, $at));
        $this->assertFalse($faces->allowsFace($late, $at));
    }

    public function test_a_gate_pass_at_1210_with_ten_minutes_opens_at_1200(): void
    {
        $employee = $this->dayPerson('18:00:00');
        $this->clockIn($employee, '2026-12-28', '09:00:00');
        $this->approvedPass($employee, '12:10:00', '2026-12-28 13:10:00');
        $faces = app(FaceAccess::class);
        $access = app(GatePassAccess::class);

        $this->assertFalse($faces->allowsFace($employee, Carbon::parse('2026-12-28 11:59:00', 'Asia/Kolkata')));
        $this->assertTrue($faces->allowsFace($employee, Carbon::parse('2026-12-28 12:00:00', 'Asia/Kolkata')));
        $this->assertNotNull($access->authorized($employee, Carbon::parse('2026-12-28 12:00:00', 'Asia/Kolkata')));
        $this->assertTrue($access->outAllowed($employee, Carbon::parse('2026-12-28 12:00:00', 'Asia/Kolkata')));
        $this->assertSame('12:00', $access->opensAt(GatePass::query()->first())->format('H:i'));
    }

    public function test_changing_minutes_before_out_moves_the_open_time(): void
    {
        $employee = $this->dayPerson('18:00:00', 10);
        $this->clockIn($employee, '2026-12-28', '09:00:00');
        $at = Carbon::parse('2026-12-28 17:40:00', 'Asia/Kolkata');
        $faces = app(FaceAccess::class);

        $this->assertFalse($faces->allowsFace($employee, $at));

        CompanySetting::forCompany($employee->company_id)->update(['out_inactive_minutes' => 20]);

        $this->assertTrue($faces->allowsFace($employee->fresh(), $at));
        $this->assertSame(20, app(GatePassAccess::class)->leadMinutes((int) $employee->company_id));
    }

    public function test_a_closed_switch_stays_on_the_minute_list_until_the_write_succeeds(): void
    {
        $employee = $this->dayPerson('18:00:00');
        $this->clockIn($employee, '2026-12-28', '09:00:00');
        $this->approvedPass($employee, '12:10:00', '2026-12-28 13:10:00');
        $employee->update(['out_door_closed' => true]);
        $at = Carbon::parse('2026-12-28 12:00:00', 'Asia/Kolkata');

        $this->assertTrue(app(FaceAccess::class)->doorSyncIds($at)->contains($employee->id));
    }

    public function test_a_second_minute_does_not_need_another_write_once_out_is_open(): void
    {
        $employee = $this->dayPerson('18:00:00');
        $this->clockIn($employee, '2026-12-28', '09:00:00');
        $this->approvedPass($employee, '12:10:00', '2026-12-28 13:10:00');
        $employee->update(['out_door_closed' => false]);
        $at = Carbon::parse('2026-12-28 12:00:00', 'Asia/Kolkata');
        $faces = app(FaceAccess::class);

        $this->assertTrue($faces->allowsFace($employee->fresh(), $at));
        $this->assertFalse($faces->doorSyncIds($at)->contains($employee->id));
    }

    public function test_a_person_with_no_saved_hours_uses_the_default_day_window(): void
    {
        $org = $this->makeCompany('NOS');
        $employee = $this->makeEmployee($org, 'NS1');
        CompanySetting::forCompany($employee->company_id)->update(['out_inactive_minutes' => 10]);
        $this->clockIn($employee, '2026-12-28', '09:00:00');
        $faces = app(FaceAccess::class);

        $this->assertFalse($faces->allowsFace($employee, Carbon::parse('2026-12-28 17:49:00', 'Asia/Kolkata')));
        $this->assertTrue($faces->allowsFace($employee, Carbon::parse('2026-12-28 17:50:00', 'Asia/Kolkata')));
    }

    public function test_pending_forced_and_blocked_rules_still_keep_out_closed(): void
    {
        $employee = $this->dayPerson('18:00:00');
        $this->clockIn($employee, '2026-12-28', '09:00:00');
        GatePass::query()->create([
            'company_id' => $employee->company_id,
            'number' => 'GP-PEND',
            'employee_id' => $employee->id,
            'date' => '2026-12-28',
            'out_time' => '12:10:00',
            'duration_minutes' => 60,
            'work_type' => 'personal',
            'reason' => 'Bank',
            'status' => GatePass::STATUS_PENDING,
            'expires_at' => '2026-12-28 13:10:00',
        ]);
        $at = Carbon::parse('2026-12-28 12:00:00', 'Asia/Kolkata');
        $faces = app(FaceAccess::class);

        $this->assertFalse($faces->allowsFace($employee, $at));

        $this->approvedPass($employee, '12:10:00', '2026-12-28 13:10:00');
        $employee->update(['out_door_forced' => true]);
        $this->assertFalse($faces->allowsFace($employee->fresh(), $at));

        $employee->update(['out_door_forced' => false, 'is_blocked' => true]);
        $this->assertFalse($faces->allowsFace($employee->fresh(), $at));
    }

    public function test_open_time_stays_on_india_time_when_the_server_clock_is_utc(): void
    {
        date_default_timezone_set('UTC');
        $employee = $this->dayPerson('19:30:00');
        $this->clockIn($employee, '2026-12-28', '09:00:00');
        $this->approvedPass($employee, '12:10:00', '2026-12-28 13:10:00');
        $faces = app(FaceAccess::class);

        $utcNoon = Carbon::parse('2026-12-28 06:30:00', 'UTC');
        $this->assertTrue($faces->allowsFace($employee, $utcNoon));
        $this->assertFalse($faces->allowsFace($employee, Carbon::parse('2026-12-28 06:29:00', 'UTC')));
        $this->assertTrue($faces->allowsFace($employee, Carbon::parse('2026-12-28 13:50:00', 'UTC')));
        $this->assertFalse($faces->allowsFace($employee, Carbon::parse('2026-12-28 13:49:00', 'UTC')));
    }

    public function test_the_minute_jobs_are_registered_every_minute(): void
    {
        Artisan::call('schedule:list');
        $listed = Artisan::output();

        $this->assertStringContainsString('faces:sync', $listed);
        $this->assertStringContainsString('gatepass:expire', $listed);
        $this->assertMatchesRegularExpression('/\*\s+\*\s+\*\s+\*\s+\*\s+php artisan faces:sync/', $listed);
    }

    private function dayPerson(string $end, int $minutes = 10, ?int $companyId = null): Employee
    {
        if ($companyId) {
            $company = \App\Models\Company::query()->findOrFail($companyId);
            $department = \App\Models\Department::query()->where('company_id', $companyId)->firstOrFail();
            $org = [
                'company' => $company,
                'department' => $department,
                'type' => \App\Models\EmployeeType::query()->where('company_id', $companyId)->firstOrFail(),
                'status' => \App\Models\EmploymentStatus::query()->where('company_id', $companyId)->firstOrFail(),
            ];
        } else {
            $org = $this->makeCompany('T'.substr(md5($end.$minutes.uniqid('', true)), 0, 6));
            DepartmentWorkHour::query()->create([
                'department_id' => $org['department']->id,
                'hours_per_day' => 9,
                'weekday_start' => '09:00:00',
                'weekday_end' => $end,
            ]);
            CompanySetting::forCompany($org['company']->id)->update(['out_inactive_minutes' => $minutes]);
        }

        return $this->makeEmployee($org, 'E'.Employee::query()->count());
    }

    private function nightPerson(): Employee
    {
        $org = $this->makeCompany('NGT');
        $employee = $this->makeEmployee($org, 'NT1');
        CompanySetting::forCompany($employee->company_id)->update(['out_inactive_minutes' => 10]);
        EmployeeWorkHour::query()->create([
            'employee_id' => $employee->id,
            'uses_department' => false,
            'shift_kind' => 'night',
            'weekday_start' => '09:00:00',
            'weekday_end' => '18:00:00',
            'night_weekday_start' => '21:00:00',
            'night_weekday_end' => '06:00:00',
        ]);

        return $employee;
    }

    private function clockIn(Employee $employee, string $date, string $in): void
    {
        AttendanceDay::query()->create([
            'employee_id' => $employee->id,
            'work_date' => $date,
            'punch_in' => $in,
            'status' => 'present',
            'source' => 'device',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'punched_at' => Carbon::parse($date.' '.$in, 'Asia/Kolkata'),
            'direction' => 'in',
            'external_key' => 'in-'.$employee->id.'-'.$date,
        ]);
    }

    private function approvedPass(Employee $employee, string $out, string $expires): GatePass
    {
        return GatePass::query()->create([
            'company_id' => $employee->company_id,
            'number' => 'GP-'.$employee->id.'-'.GatePass::query()->count(),
            'employee_id' => $employee->id,
            'date' => '2026-12-28',
            'out_time' => $out,
            'duration_minutes' => 60,
            'work_type' => 'personal',
            'reason' => 'Bank',
            'status' => GatePass::STATUS_APPROVED,
            'expires_at' => $expires,
        ]);
    }
}
