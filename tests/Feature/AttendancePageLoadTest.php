<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendanceSession;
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

    public function test_attendance_date_navigation_and_partial_switch_preserve_search_filters(): void
    {
        $org = $this->makeCompany('ATD');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $target = $this->makeEmployee($org, 'AT0269');
        $target->update(['first_name' => 'Jitendra', 'last_name' => 'Chaturvedi']);
        $other = $this->makeEmployee($org, 'AT0999');
        $other->update(['first_name' => 'Ramesh', 'last_name' => 'Patel']);

        $this->actingAsScoped($hr)
            ->get(route('attendance.index', [
                'date' => '2026-12-10',
                'q' => 'Jitendra',
            ]))
            ->assertOk()
            ->assertSee('data-date-nav="prev"', false)
            ->assertSee('data-date="2026-12-09"', false)
            ->assertSee('data-date-nav="next"', false)
            ->assertSee('data-date="2026-12-11"', false)
            ->assertSee('q=Jitendra');

        // AJAX date change to 2026-12-09 with existing search q=Jitendra returns filtered rows + updated date metadata.
        $this->actingAsScoped($hr)
            ->get(route('attendance.index', [
                'date' => '2026-12-09',
                'q' => 'Jitendra Chaturvedi',
                'partial' => 1,
            ]))
            ->assertOk()
            ->assertSee('data-date="2026-12-09"', false)
            ->assertSee('data-prev="2026-12-08"', false)
            ->assertSee('data-next="2026-12-10"', false)
            ->assertSee('Jitendra Chaturvedi')
            ->assertDontSee('Ramesh Patel');
    }

    public function test_missing_out_filter_and_leftover_day_rebuilds_on_open(): void
    {
        $org = $this->makeCompany('MOU');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $open = $this->makeEmployee($org, 'OUT1');
        $open->update(['first_name' => 'OpenOut']);
        $closed = $this->makeEmployee($org, 'OUT2');
        $closed->update(['first_name' => 'ClosedOut']);
        $date = '2026-12-08';

        AttendancePunch::query()->create([
            'employee_id' => $open->id,
            'punched_at' => $date.' 09:05:00',
            'direction' => 'in',
            'external_key' => 'test|'.$open->id.'|in',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $open->id,
            'work_date' => $date,
            'punch_in' => '09:05:00',
            'status' => 'present',
            'source' => 'device',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $closed->id,
            'work_date' => $date,
            'punch_in' => '09:00:00',
            'punch_out' => '18:00:00',
            'status' => 'present',
            'source' => 'device',
        ]);
        AttendanceSession::query()->create([
            'employee_id' => $closed->id,
            'work_date' => $date,
            'in_at' => $date.' 09:00:00',
            'out_at' => $date.' 18:00:00',
            'minutes' => 540,
            'source' => 'device',
        ]);

        $this->actingAsScoped($hr)
            ->get(route('attendance.index', ['date' => $date]))
            ->assertOk()
            ->assertSee('Missing OUT');

        $this->assertTrue(
            AttendanceSession::query()->where('employee_id', $open->id)->whereDate('work_date', $date)->exists()
        );

        $this->actingAsScoped($hr)
            ->get(route('attendance.index', ['date' => $date, 'status' => 'missing_out', 'partial' => 1]))
            ->assertOk()
            ->assertSee('OpenOut')
            ->assertDontSee('ClosedOut');
    }

    public function test_opening_or_switching_date_auto_calculates_people_without_punches(): void
    {
        $org = $this->makeCompany('AUC');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $noPunch = $this->makeEmployee($org, 'AUC1');
        $noPunch->update(['first_name' => 'AutoCalc']);
        $date = '2026-12-12';

        $this->assertNull(
            AttendanceDay::query()->where('employee_id', $noPunch->id)->whereDate('work_date', $date)->first()
        );

        $this->actingAsScoped($hr)
            ->get(route('attendance.index', ['date' => $date, 'partial' => 1]))
            ->assertOk();

        $day = AttendanceDay::query()->where('employee_id', $noPunch->id)->whereDate('work_date', $date)->first();
        $this->assertNotNull($day);
        $this->assertContains($day->status, ['absent', 'weekly_off', 'holiday', 'on_leave', 'unmarked']);
        $this->assertSame('device', $day->source);

        $this->actingAsScoped($hr)
            ->post(route('attendance.recalculate'), ['work_date' => $date], ['HTTP_X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }
}
