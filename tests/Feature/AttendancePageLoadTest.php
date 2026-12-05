<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Services\Devices\DeviceSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class AttendancePageLoadTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_attendance_search_page_stays_on_the_same_register(): void
    {
        $org = $this->makeCompany('ATQ');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'HRD1');
        $employee->update(['first_name' => 'Hardik', 'last_name' => 'Patel']);

        $this->actingAsScoped($hr)
            ->get(route('attendance.index', [
                'date' => '2026-12-05',
                'q' => 'hardik',
                'department_id' => '',
                'status' => '',
            ]))
            ->assertOk()
            ->assertSee('Hardik')
            ->assertSee('Attendance');
    }

    public function test_opening_attendance_does_not_recalculate_a_day_that_is_already_current(): void
    {
        $org = $this->makeCompany('ATF');
        $employee = $this->makeEmployee($org, 'ATF1');
        $punchDate = now()->subDay()->startOfDay();
        $previous = $punchDate->copy()->subDay()->toDateString();

        $punch = AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'punched_at' => $punchDate->copy()->setTime(9, 5),
            'direction' => 'in',
            'external_key' => 'test|'.$employee->id.'|fresh',
        ]);
        DB::table('attendance_punches')->where('id', $punch->id)->update(['updated_at' => now()->subHour()]);

        foreach ([$previous, $punchDate->toDateString()] as $date) {
            $day = AttendanceDay::query()->create([
                'employee_id' => $employee->id,
                'work_date' => $date,
                'status' => 'present',
                'minutes_worked' => 7,
                'source' => 'device',
            ]);
            DB::table('attendance_days')->where('id', $day->id)->update(['updated_at' => now()]);
        }

        Cache::flush();
        app(DeviceSync::class)->pullPunches();

        $kept = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $punchDate->toDateString())
            ->first();
        $this->assertSame(7, (int) $kept->minutes_worked);

        Cache::flush();
        DB::table('attendance_punches')->where('id', $punch->id)->update(['updated_at' => now()->addMinute()]);
        app(DeviceSync::class)->pullPunches();

        $rebuilt = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $punchDate->toDateString())
            ->first();
        $this->assertNotSame(7, (int) $rebuilt->minutes_worked);
    }
};
