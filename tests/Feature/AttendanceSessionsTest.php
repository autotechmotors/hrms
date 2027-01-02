<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendanceRule;
use App\Models\AttendanceSession;
use App\Models\DepartmentWorkHour;
use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\GatePass;
use App\Models\SalaryHead;
use App\Models\SalaryStructure;
use App\Models\SalaryStructureLine;
use App\Services\Devices\DeviceSync;
use App\Services\Operations\AttendanceCalculator;
use App\Services\Operations\AttendanceSessions;
use App\Services\Operations\GatePassAccess;
use App\Services\Operations\PayDayMath;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

/**
 * Every IN starts a session. The whole session counts on the date of that IN.
 * The OUT date never decides the attendance date, and nothing is split at midnight.
 * Dec 2026: the 1st is a Tuesday, the 6th is a Sunday.
 */
class AttendanceSessionsTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    private array $org;

    private Device $in;

    private Device $out;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->org = $this->makeCompany('SES');
        $this->in = Device::query()->create(['company_id' => $this->org['company']->id, 'name' => 'IN', 'register_id' => 'SES-IN', 'punch_role' => 'in', 'status' => 'online']);
        $this->out = Device::query()->create(['company_id' => $this->org['company']->id, 'name' => 'OUT', 'register_id' => 'SES-OUT', 'punch_role' => 'out', 'status' => 'online']);
        AttendanceRule::query()->create(['company_id' => $this->org['company']->id, 'grace_minutes' => 0, 'mark_absent_without_punch' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_scenario_a_day_session_plus_night_session_count_on_the_in_date(): void
    {
        $employee = $this->makeEmployee($this->org, 'A1');
        $this->feed($employee, [
            ['2026-12-01 09:00', 'in'], ['2026-12-01 18:00', 'out'],
            ['2026-12-01 20:00', 'in'], ['2026-12-02 07:00', 'out'],
        ]);

        $this->assertSame(540 + 660, $this->minutesOn($employee, '2026-12-01'));
        $this->assertSame(2, $this->sessionsOn($employee, '2026-12-01')->count());
        $this->assertSame(0, $this->minutesOn($employee, '2026-12-02'));
        $this->assertSame(0, $this->sessionsOn($employee, '2026-12-02')->count());

        $day = $this->day($employee, '2026-12-01');
        $this->assertSame(1200, (int) $day->minutes_worked);
        $this->assertSame('09:00:00', $day->punch_in);
        $this->assertSame('07:00:00', $day->punch_out);
        $this->assertSame(0, (int) ($this->day($employee, '2026-12-02')?->minutes_worked ?? 0));
    }

    public function test_scenario_b_a_continuous_overnight_session_stays_on_the_in_date(): void
    {
        $employee = $this->makeEmployee($this->org, 'B1');
        $this->feed($employee, [['2026-12-01 09:00', 'in'], ['2026-12-02 07:00', 'out']]);

        $this->assertSame(22 * 60, $this->minutesOn($employee, '2026-12-01'));
        $this->assertSame(1320, (int) $this->day($employee, '2026-12-01')->minutes_worked);
        $this->assertSame(0, $this->minutesOn($employee, '2026-12-02'));
    }

    public function test_scenario_c_two_normal_days_keep_their_own_nine_hours(): void
    {
        $employee = $this->makeEmployee($this->org, 'C1');
        $this->feed($employee, [
            ['2026-12-01 09:00', 'in'], ['2026-12-01 18:00', 'out'],
            ['2026-12-02 09:00', 'in'], ['2026-12-02 18:00', 'out'],
        ]);

        $this->assertSame(540, $this->minutesOn($employee, '2026-12-01'));
        $this->assertSame(540, $this->minutesOn($employee, '2026-12-02'));
        $this->assertSame(540, (int) $this->day($employee, '2026-12-01')->minutes_worked);
        $this->assertSame(540, (int) $this->day($employee, '2026-12-02')->minutes_worked);
    }

    public function test_scenario_d_three_sessions_on_one_date_add_up_to_eighteen_hours(): void
    {
        $employee = $this->makeEmployee($this->org, 'D1');
        $this->feed($employee, [
            ['2026-12-01 08:00', 'in'], ['2026-12-01 12:00', 'out'],
            ['2026-12-01 13:00', 'in'], ['2026-12-01 17:00', 'out'],
            ['2026-12-01 20:00', 'in'], ['2026-12-02 06:00', 'out'],
        ]);

        $this->assertSame([240, 240, 600], $this->sessionsOn($employee, '2026-12-01')->pluck('minutes')->map(fn ($m) => (int) $m)->all());
        $this->assertSame(1080, $this->minutesOn($employee, '2026-12-01'));
        $this->assertSame(1080, (int) $this->day($employee, '2026-12-01')->minutes_worked);
        $this->assertSame(0, $this->minutesOn($employee, '2026-12-02'));
    }

    public function test_same_day_in_and_out_is_one_session(): void
    {
        $employee = $this->makeEmployee($this->org, 'S1');
        $this->feed($employee, [['2026-12-03 09:10', 'in'], ['2026-12-03 17:40', 'out']]);

        $sessions = $this->sessionsOn($employee, '2026-12-03');
        $this->assertCount(1, $sessions);
        $this->assertSame(510, (int) $sessions->first()->minutes);
        $this->assertSame('2026-12-03', $sessions->first()->out_at->timezone('Asia/Kolkata')->toDateString());
    }

    public function test_out_on_the_next_date_never_moves_hours_to_that_date(): void
    {
        $employee = $this->makeEmployee($this->org, 'N1');
        $this->feed($employee, [['2026-12-03 22:00', 'in'], ['2026-12-04 05:30', 'out']]);

        $this->assertSame(450, $this->minutesOn($employee, '2026-12-03'));
        $this->assertSame(0, $this->minutesOn($employee, '2026-12-04'));
        $this->assertNull(AttendanceSession::query()->where('employee_id', $employee->id)->whereDate('work_date', '2026-12-04')->first());
    }

    public function test_consecutive_overnight_sessions_each_stay_on_their_own_in_date(): void
    {
        $employee = $this->makeEmployee($this->org, 'N2');
        $this->feed($employee, [
            ['2026-12-01 20:00', 'in'], ['2026-12-02 06:00', 'out'],
            ['2026-12-02 20:00', 'in'], ['2026-12-03 06:00', 'out'],
            ['2026-12-03 20:00', 'in'], ['2026-12-04 06:00', 'out'],
        ]);

        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
            $this->assertSame(600, $this->minutesOn($employee, $date), $date);
            $this->assertCount(1, $this->sessionsOn($employee, $date), $date);
        }
        $this->assertSame(0, $this->minutesOn($employee, '2026-12-04'));
    }

    public function test_a_missing_out_stays_open_and_no_out_is_invented(): void
    {
        $employee = $this->makeEmployee($this->org, 'M1');
        $this->feed($employee, [['2026-12-03 09:00', 'in']]);

        $session = $this->sessionsOn($employee, '2026-12-03')->first();
        $this->assertNotNull($session);
        $this->assertNull($session->out_at);
        $this->assertTrue($session->isOpen());
        $this->assertSame(0, (int) $session->minutes);
        $this->assertNull($this->day($employee, '2026-12-03')->punch_out);
        $this->assertSame(0, (int) $this->day($employee, '2026-12-03')->minutes_worked);
    }

    public function test_a_forgotten_out_does_not_swallow_the_next_morning_in(): void
    {
        $employee = $this->makeEmployee($this->org, 'M2');
        $this->feed($employee, [
            ['2026-12-03 09:00', 'in'],
            ['2026-12-04 09:00', 'in'], ['2026-12-04 18:00', 'out'],
        ]);

        $first = $this->sessionsOn($employee, '2026-12-03')->first();
        $this->assertNull($first->out_at, 'the 3rd stays pending');
        $this->assertSame(540, $this->minutesOn($employee, '2026-12-04'));
    }

    public function test_a_duplicate_in_never_opens_a_second_session(): void
    {
        $employee = $this->makeEmployee($this->org, 'DI1');
        $this->feed($employee, [['2026-12-03 09:00', 'in'], ['2026-12-03 11:30', 'in'], ['2026-12-03 18:00', 'out']]);

        $sessions = $this->sessionsOn($employee, '2026-12-03');
        $this->assertCount(1, $sessions);
        $this->assertSame(540, (int) $sessions->first()->minutes);
    }

    public function test_a_later_out_without_intervening_in_extends_session_to_last_out(): void
    {
        $employee = $this->makeEmployee($this->org, 'DO1');
        $this->feed($employee, [['2026-12-03 09:00', 'in'], ['2026-12-03 18:00', 'out'], ['2026-12-03 18:40', 'out']]);

        $sessions = $this->sessionsOn($employee, '2026-12-03');
        $this->assertCount(1, $sessions);
        $this->assertSame(580, (int) $sessions->first()->minutes);
        $this->assertSame('18:40:00', $this->day($employee, '2026-12-03')->punch_out);
        $this->assertSame(580, (int) $this->day($employee, '2026-12-03')->minutes_worked);
    }

    public function test_a_both_door_bounce_after_out_does_not_hide_the_real_out(): void
    {
        $employee = $this->makeEmployee($this->org, 'BOUNCE1');
        $both = Device::query()->create([
            'company_id' => $this->org['company']->id,
            'name' => 'BOTH',
            'register_id' => 'SES-BOTH',
            'punch_role' => Device::ROLE_BOTH,
            'status' => 'online',
        ]);

        $this->feedOn($employee, $both, $this->out, [
            ['2026-12-02 08:23', 'in'],
            ['2026-12-02 19:24:25', 'out'],
            ['2026-12-02 19:26:36', 'in'],
            ['2026-12-03 08:38', 'in'],
            ['2026-12-03 18:16', 'out'],
        ]);

        $day2 = $this->sessionsOn($employee, '2026-12-02');
        $this->assertCount(1, $day2);
        $this->assertSame(661, (int) $day2->first()->minutes);
        $this->assertSame('19:24:25', $this->day($employee, '2026-12-02')->punch_out);

        $day3 = $this->sessionsOn($employee, '2026-12-03');
        $this->assertCount(1, $day3);
        $this->assertSame(578, (int) $day3->first()->minutes);
        $this->assertSame('08:38:00', $this->day($employee, '2026-12-03')->punch_in);
        $this->assertSame('18:16:00', $this->day($employee, '2026-12-03')->punch_out);
        $this->assertSame('present', $this->day($employee, '2026-12-03')->status);
    }

    public function test_an_empty_manual_absent_still_takes_later_device_punches(): void
    {
        $employee = $this->makeEmployee($this->org, 'LOCK1');
        AttendanceDay::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-12-03',
            'punch_in' => null,
            'punch_out' => null,
            'status' => 'absent',
            'source' => 'manual',
            'in_edited' => false,
            'out_edited' => false,
            'minutes_worked' => 0,
        ]);

        $this->feed($employee, [['2026-12-03 08:38', 'in'], ['2026-12-03 18:16', 'out']]);

        $day = $this->day($employee, '2026-12-03');
        $this->assertSame('device', $day->source);
        $this->assertSame('08:38:00', $day->punch_in);
        $this->assertSame('18:16:00', $day->punch_out);
        $this->assertSame('present', $day->status);
        $this->assertSame(578, $this->minutesOn($employee, '2026-12-03'));
    }

    public function test_a_post_shift_reopen_is_dropped_once_the_next_day_entry_exists(): void
    {
        $employee = $this->makeEmployee($this->org, 'GHOST1');
        $this->feed($employee, [
            ['2026-12-02 09:00', 'in'],
            ['2026-12-02 18:00', 'out'],
            ['2026-12-02 19:30', 'in'],
            ['2026-12-03 09:00', 'in'],
            ['2026-12-03 18:00', 'out'],
        ]);

        $sessions = $this->sessionsOn($employee, '2026-12-02');
        $this->assertCount(1, $sessions);
        $this->assertSame(540, (int) $sessions->first()->minutes);
        $this->assertSame('18:00:00', $this->day($employee, '2026-12-02')->punch_out);
        $this->assertSame(540, $this->minutesOn($employee, '2026-12-03'));
    }

    public function test_heal_stuck_days_fixes_empty_manuals_for_many_people(): void
    {
        $one = $this->makeEmployee($this->org, 'HEAL1');
        $two = $this->makeEmployee($this->org, 'HEAL2');
        foreach ([$one, $two] as $employee) {
            AttendancePunch::query()->create([
                'employee_id' => $employee->id,
                'device_id' => $this->in->id,
                'punched_at' => Carbon::parse('2026-11-15 08:40', 'Asia/Kolkata'),
                'direction' => 'in',
                'external_key' => 'heal-in|'.$employee->id,
            ]);
            AttendancePunch::query()->create([
                'employee_id' => $employee->id,
                'device_id' => $this->out->id,
                'punched_at' => Carbon::parse('2026-11-15 18:10', 'Asia/Kolkata'),
                'direction' => 'out',
                'external_key' => 'heal-out|'.$employee->id,
            ]);
            AttendanceDay::query()->create([
                'employee_id' => $employee->id,
                'work_date' => '2026-11-15',
                'punch_in' => null,
                'punch_out' => null,
                'status' => 'absent',
                'source' => 'manual',
                'in_edited' => false,
                'out_edited' => false,
                'minutes_worked' => 0,
            ]);
        }

        $done = app(DeviceSync::class)->healStuckDays(
            [$one->id, $two->id],
            Carbon::parse('2026-11-01', 'Asia/Kolkata'),
            Carbon::parse('2026-11-30', 'Asia/Kolkata'),
        );

        $this->assertSame(2, $done);
        foreach ([$one, $two] as $employee) {
            $day = $this->day($employee, '2026-11-15');
            $this->assertSame('device', $day->source);
            $this->assertSame('present', $day->status);
            $this->assertSame('08:40:00', $day->punch_in);
            $this->assertSame('18:10:00', $day->punch_out);
            $this->assertSame(570, $this->minutesOn($employee, '2026-11-15'));
        }
    }

    public function test_an_out_before_any_in_is_an_orphan(): void
    {
        $employee = $this->makeEmployee($this->org, 'INV1');
        $this->feed($employee, [['2026-12-03 08:00', 'out'], ['2026-12-03 09:00', 'in'], ['2026-12-03 18:00', 'out']]);

        $sessions = $this->sessionsOn($employee, '2026-12-03');
        $this->assertCount(1, $sessions);
        $this->assertSame(540, (int) $sessions->first()->minutes);
    }

    public function test_rebuilding_again_gives_the_same_rows(): void
    {
        $employee = $this->makeEmployee($this->org, 'ID1');
        $this->feed($employee, [['2026-12-01 09:00', 'in'], ['2026-12-01 18:00', 'out'], ['2026-12-01 20:00', 'in'], ['2026-12-02 07:00', 'out']]);
        $service = app(AttendanceSessions::class);
        $before = $this->sessionsOn($employee, '2026-12-01')->map(fn ($row) => [$row->in_at->toIso8601String(), $row->out_at?->toIso8601String(), $row->minutes])->all();

        $service->rebuild($employee, Carbon::parse('2026-12-01'));
        $service->rebuild($employee, Carbon::parse('2026-12-01'));

        $after = $this->sessionsOn($employee, '2026-12-01')->map(fn ($row) => [$row->in_at->toIso8601String(), $row->out_at?->toIso8601String(), $row->minutes])->all();
        $this->assertSame($before, $after);
        $this->assertSame(2, AttendanceSession::query()->where('employee_id', $employee->id)->count());
    }

    public function test_a_late_out_punch_completes_a_session_that_was_open(): void
    {
        $employee = $this->makeEmployee($this->org, 'LATE1');
        $this->feed($employee, [['2026-12-03 20:00', 'in']]);
        $this->assertTrue($this->sessionsOn($employee, '2026-12-03')->first()->isOpen());

        $this->feed($employee, [['2026-12-04 06:00', 'out']]);

        $this->assertSame(600, $this->minutesOn($employee, '2026-12-03'));
        $this->assertSame(600, (int) $this->day($employee, '2026-12-03')->minutes_worked);
        $this->assertSame(0, $this->minutesOn($employee, '2026-12-04'));
    }

    public function test_a_manual_correction_replaces_the_device_sessions_of_that_date(): void
    {
        $employee = $this->makeEmployee($this->org, 'MAN1');
        $this->feed($employee, [['2026-12-01 09:00', 'in'], ['2026-12-01 12:00', 'out'], ['2026-12-01 13:00', 'in'], ['2026-12-01 18:00', 'out']]);
        $this->assertCount(2, $this->sessionsOn($employee, '2026-12-01'));

        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($hr)
            ->post(route('attendance.day.update', $employee), ['work_date' => '2026-12-01', 'punch_in' => '10:00', 'punch_out' => '17:00'])
            ->assertRedirect();

        $sessions = $this->sessionsOn($employee, '2026-12-01');
        $this->assertCount(1, $sessions);
        $this->assertSame('manual', $sessions->first()->source);
        $this->assertSame(420, (int) $sessions->first()->minutes);
        $this->assertSame(420, (int) $this->day($employee, '2026-12-01')->minutes_worked);

        // A later punch never overwrites the manual day.
        $this->feed($employee, [['2026-12-01 19:00', 'in']]);
        $this->assertSame('manual', $this->day($employee, '2026-12-01')->source);
        $this->assertSame(420, (int) $this->day($employee, '2026-12-01')->minutes_worked);
    }

    public function test_a_manual_overnight_entry_ends_on_the_next_date_and_counts_on_the_in_date(): void
    {
        $employee = $this->makeEmployee($this->org, 'MAN2');
        app(AttendanceSessions::class)->replaceManual($employee, Carbon::parse('2026-12-01'), '20:00', '06:00');

        $session = $this->sessionsOn($employee, '2026-12-01')->first();
        $this->assertSame(600, (int) $session->minutes);
        $this->assertSame('2026-12-02', $session->out_at->timezone('Asia/Kolkata')->toDateString());
        $this->assertSame(0, $this->minutesOn($employee, '2026-12-02'));
    }

    public function test_the_hours_of_a_correction_follow_when_a_past_day_is_rebuilt(): void
    {
        $employee = $this->makeEmployee($this->org, 'REC1');
        $this->feed($employee, [['2026-12-01 09:00', 'in'], ['2026-12-01 18:00', 'out']]);
        // An older OUT turns up late (device was offline) and is inserted after the fact.
        AttendancePunch::query()->create([
            'employee_id' => $employee->id, 'device_id' => $this->in->id,
            'punched_at' => Carbon::parse('2026-12-01 20:00', 'Asia/Kolkata'), 'direction' => 'in', 'external_key' => 'late-in',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id, 'device_id' => $this->out->id,
            'punched_at' => Carbon::parse('2026-12-02 07:00', 'Asia/Kolkata'), 'direction' => 'out', 'external_key' => 'late-out',
        ]);
        // The sync rebuilds every date that got a punch.
        $this->apply($employee, '2026-12-01');
        $this->apply($employee, '2026-12-02');

        $this->assertSame(1200, $this->minutesOn($employee, '2026-12-01'));
        $this->assertSame(1200, (int) $this->day($employee, '2026-12-01')->minutes_worked);
    }

    public function test_the_salary_sheet_grid_lists_sessions_and_pays_the_night_session_as_overtime_on_the_in_date(): void
    {
        $employee = $this->makeEmployee($this->org, 'PAY1');
        $this->pay($employee, 27000);
        $this->feed($employee, [
            ['2026-12-01 09:00', 'in'], ['2026-12-01 18:00', 'out'],
            ['2026-12-01 20:00', 'in'], ['2026-12-02 07:00', 'out'],
            ['2026-12-02 09:00', 'in'], ['2026-12-02 18:00', 'out'],
        ]);

        $range = app(PayDayMath::class)->range($employee, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-02'));
        $first = $range['days']['2026-12-01'];
        $second = $range['days']['2026-12-02'];

        $this->assertCount(2, $first['sessions']);
        $this->assertCount(1, $second['sessions']);
        $this->assertSame('11h 00m', $first['ot']);
        $this->assertGreaterThan(0, $first['ot_rupees']);
        $this->assertNotSame('', $first['ot_note']);
        $this->assertEquals(0, $second['ot_rupees']);
        $this->assertSame(660, $range['overtime_minutes']);
        $this->assertEquals(0, $first['cut_rupees']);
        $this->assertEquals(0, $second['cut_rupees']);
        $this->assertEqualsWithDelta($first['day_pay'], $first['net'], 0.01);
    }

    public function test_a_gap_between_sessions_inside_the_shift_is_a_cut_but_a_night_session_is_not(): void
    {
        $employee = $this->makeEmployee($this->org, 'GAP1');
        $this->pay($employee, 27000);
        $this->feed($employee, [
            ['2026-12-01 09:00', 'in'], ['2026-12-01 12:00', 'out'],
            ['2026-12-01 14:00', 'in'], ['2026-12-01 18:00', 'out'],
        ]);

        $cell = app(PayDayMath::class)->range($employee, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-01'))['days']['2026-12-01'];

        $this->assertGreaterThan(0, $cell['cut_rupees']);
        $this->assertStringContainsString('between sessions', $cell['cut_note']);
        $this->assertSame(120, (int) $cell['gap']);
    }

    public function test_an_out_only_day_does_not_show_the_out_time_as_in(): void
    {
        $employee = $this->makeEmployee($this->org, 'OUTONLY');
        $this->feed($employee, [
            ['2026-12-04 19:28:15', 'out'],
            ['2026-12-04 19:28:16', 'out'],
        ]);
        $hr = $this->makeUser('hr-admin', $this->org['company']);

        $day = collect($this->actingAsScoped($hr)
            ->getJson(route('attendance.employee.feed', ['employee' => $employee, 'date' => '2026-12-04']))
            ->assertOk()
            ->json('days'))
            ->firstWhere('date', '2026-12-04');

        $this->assertNull($day['in']);
        $this->assertSame('07:28 PM', $day['out']);
        $this->assertSame('Absent', $day['status']);
        $this->assertNull($day['worked']);
        $this->assertSame('absent', $this->day($employee, '2026-12-04')?->status);
        $this->assertNull($this->day($employee, '2026-12-04')?->punch_in);
    }

    public function test_an_out_door_scan_closes_even_when_an_entry_scan_is_seconds_earlier(): void
    {
        $employee = $this->makeEmployee($this->org, 'MIX1');
        $both = Device::query()->create([
            'company_id' => $this->org['company']->id,
            'name' => 'BOTH',
            'register_id' => 'SES-BOTH-MIX',
            'punch_role' => Device::ROLE_BOTH,
            'status' => 'online',
        ]);

        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $both->id,
            'punched_at' => Carbon::parse('2026-12-03 04:45:02', 'Asia/Kolkata'),
            'direction' => 'in',
            'external_key' => 'mix|in|1',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $both->id,
            'punched_at' => Carbon::parse('2026-12-03 08:58:28', 'Asia/Kolkata'),
            'direction' => 'in',
            'external_key' => 'mix|in|2',
        ]);
        // Old pairing could relabel the OUT door as in and merge it with the entry.
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->out->id,
            'punched_at' => Carbon::parse('2026-12-03 08:59:16', 'Asia/Kolkata'),
            'direction' => 'in',
            'external_key' => 'mix|out|1',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->out->id,
            'punched_at' => Carbon::parse('2026-12-03 08:59:17', 'Asia/Kolkata'),
            'direction' => 'in',
            'external_key' => 'mix|out|2',
        ]);

        $this->apply($employee, '2026-12-03');

        $session = $this->sessionsOn($employee, '2026-12-03')->first();
        $this->assertNotNull($session);
        $this->assertSame('08:59:16', $session->out_at->timezone('Asia/Kolkata')->format('H:i:s'));
        $this->assertSame('08:59:16', $this->day($employee, '2026-12-03')->punch_out);
        $this->assertSame(
            ['out', 'out'],
            AttendancePunch::query()->where('employee_id', $employee->id)->where('device_id', $this->out->id)->orderBy('id')->pluck('direction')->all()
        );
    }

    public function test_the_attendance_page_shows_every_session(): void
    {
        $employee = $this->makeEmployee($this->org, 'PAGE1');
        $this->feed($employee, [
            ['2026-12-01 09:00', 'in'], ['2026-12-01 18:00', 'out'],
            ['2026-12-01 20:00', 'in'], ['2026-12-02 07:00', 'out'],
        ]);
        $hr = $this->makeUser('hr-admin', $this->org['company']);

        $this->actingAsScoped($hr)
            ->get(route('attendance.show', ['employee' => $employee, 'date' => '2026-12-01']))
            ->assertOk()
            ->assertSee('Sessions and gate passes')
            ->assertSee('Session 1')
            ->assertSee('Session 2');
    }

    public function test_the_calculator_reads_the_sessions_so_the_monthly_total_matches(): void
    {
        $employee = $this->makeEmployee($this->org, 'MON1');
        $this->feed($employee, [
            ['2026-12-01 09:00', 'in'], ['2026-12-01 18:00', 'out'],
            ['2026-12-01 20:00', 'in'], ['2026-12-02 07:00', 'out'],
            ['2026-12-03 09:00', 'in'], ['2026-12-03 18:00', 'out'],
        ]);
        app(AttendanceCalculator::class)->recalculate($employee, Carbon::parse('2026-12-01'));

        $total = (int) AttendanceDay::query()->where('employee_id', $employee->id)->whereBetween('work_date', ['2026-12-01', '2026-12-31'])->sum('minutes_worked');
        $sessions = (int) AttendanceSession::query()->where('employee_id', $employee->id)->whereBetween('work_date', ['2026-12-01', '2026-12-31'])->sum('minutes');
        $this->assertSame($sessions, $total);
        $this->assertSame(1200 + 540, $total);
    }

    public function test_the_settings_button_builds_sessions_for_entries_that_were_already_saved(): void
    {
        $employee = $this->makeEmployee($this->org, 'LIVE1');
        $this->pay($employee, 27000);
        $rows = [
            ['2026-12-10 08:03', 'in'], ['2026-12-10 18:38', 'out'], ['2026-12-10 19:56', 'in'],
            ['2026-12-11 07:55', 'out'], ['2026-12-11 07:55', 'in'], ['2026-12-11 19:28', 'out'],
        ];
        // Old live data: punches and day rows exist, no session rows.
        foreach ($rows as [$at, $role]) {
            AttendancePunch::query()->create([
                'employee_id' => $employee->id, 'device_id' => ($role === 'in' ? $this->in : $this->out)->id,
                'punched_at' => Carbon::parse($at, 'Asia/Kolkata'), 'direction' => $role, 'external_key' => 'live|'.(++$this->seq),
            ]);
        }
        AttendanceDay::query()->create(['employee_id' => $employee->id, 'work_date' => '2026-12-10', 'punch_in' => '08:03:00', 'punch_out' => '18:38:00', 'status' => 'present', 'source' => 'device', 'minutes_worked' => 575]);
        $this->assertSame(0, AttendanceSession::query()->count());

        $admin = $this->makeUser('super-admin', $this->org['company']);
        foreach (['2026-12-10', '2026-12-11'] as $date) {
            $this->actingAsScoped($admin)
                ->postJson(route('settings.rebuild-sessions'), ['date' => $date])
                ->assertOk()
                ->assertJson(['date' => $date, 'employees' => 1]);
        }

        $tenth = $this->sessionsOn($employee, '2026-12-10');
        $this->assertSame([635, 719], $tenth->pluck('minutes')->map(fn ($m) => (int) $m)->all());
        $this->assertSame('2026-12-11', $tenth->last()->out_at->timezone('Asia/Kolkata')->toDateString());
        $this->assertSame(693, $this->minutesOn($employee, '2026-12-11'));
        $this->assertSame(6, AttendancePunch::query()->where('employee_id', $employee->id)->count(), 'no punch is removed');

        $range = app(PayDayMath::class)->range($employee, Carbon::parse('2026-12-10'), Carbon::parse('2026-12-11'));
        $this->assertGreaterThan(0, $range['days']['2026-12-10']['ot_rupees']);
        $this->assertCount(2, $range['days']['2026-12-10']['sessions']);
        $this->assertCount(1, $range['days']['2026-12-11']['sessions']);

        // Running the button again changes nothing.
        $this->actingAsScoped($admin)->postJson(route('settings.rebuild-sessions'), ['date' => '2026-12-10'])->assertOk();
        $this->assertSame(2, $this->sessionsOn($employee, '2026-12-10')->count());

        $this->actingAsScoped($this->makeUser('manager', $this->org['company']))
            ->postJson(route('settings.rebuild-sessions'), ['date' => '2026-12-10'])
            ->assertForbidden();
    }

    public function test_the_salary_sheet_grid_edits_check_in_and_check_out_and_counts_the_line_again(): void
    {
        $employee = $this->makeEmployee($this->org, 'EDT1');
        $this->pay($employee, 27000);
        $this->feed($employee, [['2026-12-01 09:00', 'in'], ['2026-12-01 18:00', 'out']]);
        $sheet = app(\App\Services\Operations\SalarySheetBuilder::class)->make(
            (int) $this->org['company']->id, (int) $this->org['department']->id, [$employee->id], '2026-12-01', '2026-12-03', null, 'Edit test',
        );
        $line = $sheet->lines()->first();
        $admin = $this->makeUser('super-admin', $this->org['company']);

        $page = $this->actingAsScoped($admin)->get(route('salary-sheets.show', $sheet))->assertOk();
        $page->assertSee('data-punch-url', false)->assertSee('sg-frac', false)->assertSee('09:00 AM', false)->assertSee('06:00 PM', false);
        $page->assertSee('540 m', false);

        // Check-Out 09:30 PM keeps the 09:00 AM check-in: 750 minutes, the part after 18:00 is overtime.
        $response = $this->actingAsScoped($admin)
            ->postJson(route('salary-sheets.line.punch', [$sheet, $line]), ['date' => '2026-12-01', 'field' => 'out', 'time' => '9:30 PM'])
            ->assertOk();
        $this->assertSame(750, $this->minutesOn($employee, '2026-12-01'));
        $this->assertSame('manual', $this->day($employee, '2026-12-01')->source);
        $this->assertSame(2, AttendancePunch::query()->where('employee_id', $employee->id)->count(), 'no punch is removed');
        $this->assertStringContainsString('09:30 PM', $response->json('html'));
        $this->assertStringContainsString('210 m', $response->json('html'), 'overtime minutes after 6 PM');
        $this->assertStringContainsString('class="sg-pos"', $response->json('html'));
        $this->assertArrayHasKey('net', $response->json('totals'));
        $this->assertSame(1, substr_count($response->json('html'), 'class="sg-man"'), 'only the edited Check-Out shows M');
        $this->assertStringContainsString('09:30 PM <span class="sg-man"', $response->json('html'));
        $this->assertStringContainsString('750 m', $response->json('html'));
        $this->assertStringContainsString('sgPunchModal', file_get_contents(resource_path('views/operations/salary-sheets/show.blade.php')));
        $this->assertStringContainsString('<span>Day</span><span>-</span>', str_replace(["\n", '  '], '', $response->json('html')));

        // Check-In 08:15 AM.
        $second = $this->actingAsScoped($admin)
            ->postJson(route('salary-sheets.line.punch', [$sheet, $line]), ['date' => '2026-12-01', 'field' => 'in', 'time' => '08:15 AM'])
            ->assertOk();
        $this->assertSame(795, $this->minutesOn($employee, '2026-12-01'));
        $this->assertSame(2, substr_count($second->json('html'), 'class="sg-man"'), 'both edited times show M');
        $this->assertTrue($this->day($employee, '2026-12-01')->in_edited);
        $this->assertTrue($this->day($employee, '2026-12-01')->out_edited);
        $this->assertStringContainsString('255 m', $second->json('html'), '45 m before 09:00 plus 210 m after 18:00');

        // Check-In after the check-out is refused.
        $this->actingAsScoped($admin)
            ->postJson(route('salary-sheets.line.punch', [$sheet, $line]), ['date' => '2026-12-01', 'field' => 'in', 'time' => '11:00 PM'])
            ->assertStatus(422);
        // A day with no check-in cannot get a check-out first.
        $this->actingAsScoped($admin)
            ->postJson(route('salary-sheets.line.punch', [$sheet, $line]), ['date' => '2026-12-02', 'field' => 'out', 'time' => '06:00 PM'])
            ->assertStatus(422);
        // A date outside the sheet is refused.
        $this->actingAsScoped($admin)
            ->postJson(route('salary-sheets.line.punch', [$sheet, $line]), ['date' => '2026-12-09', 'field' => 'in', 'time' => '09:00 AM'])
            ->assertStatus(422);
        // A check-in on an empty day opens a session.
        $this->actingAsScoped($admin)
            ->postJson(route('salary-sheets.line.punch', [$sheet, $line]), ['date' => '2026-12-02', 'field' => 'in', 'time' => '09:00 AM'])
            ->assertOk();
        $this->assertTrue($this->sessionsOn($employee, '2026-12-02')->first()->isOpen());

        // A decided sheet cannot be edited.
        $sheet->update(['status' => 'approved']);
        $this->actingAsScoped($admin)
            ->postJson(route('salary-sheets.line.punch', [$sheet, $line]), ['date' => '2026-12-01', 'field' => 'out', 'time' => '06:00 PM'])
            ->assertStatus(422);
    }

    public function test_salary_sheet_money_rounds_half_up_and_builds_three_column_summary(): void
    {
        $this->assertSame(50, \App\Support\SalarySheetMoney::up(50.1));
        $this->assertSame(68, \App\Support\SalarySheetMoney::up(68.10));
        $this->assertSame(968, \App\Support\SalarySheetMoney::up(967.74));
        $this->assertSame('₹1,600', \App\Support\SalarySheetMoney::rupees(1600.36));
        $this->assertSame(35, \App\Support\SalarySheetMoney::round(35.1));
        $this->assertSame(35, \App\Support\SalarySheetMoney::round(35.4));
        $this->assertSame(36, \App\Support\SalarySheetMoney::round(35.5));
        $this->assertSame(36, \App\Support\SalarySheetMoney::round(35.9));
        $this->assertSame(36, \App\Support\SalarySheetMoney::round(36.1));
        $this->assertSame(37, \App\Support\SalarySheetMoney::round(36.5));
        $this->assertSame(37, \App\Support\SalarySheetMoney::round(36.9));

        $employee = $this->makeEmployee($this->org, 'RND1');
        $this->pay($employee, 30000);
        $this->feed($employee, [['2026-12-01 09:00', 'in'], ['2026-12-01 18:00', 'out']]);
        $sheet = app(\App\Services\Operations\SalarySheetBuilder::class)->make(
            (int) $this->org['company']->id, (int) $this->org['department']->id, [$employee->id], '2026-12-01', '2026-12-03', null, 'Round test',
        );
        $line = $sheet->lines()->first();
        $rows = collect(\App\Support\SalarySheetMoney::summaryRows($line, false));
        $monthly = $rows->first(fn ($r) => $r[0] === 'Monthly Salary');
        $this->assertSame([null, 30000], [$monthly[1], $monthly[2]]);
        $attended = $rows->first(fn ($r) => $r[0] === 'Total Attended');
        $this->assertNotNull($attended[1]);
        $this->assertNull($attended[2]);
        $this->assertTrue($rows->contains(fn ($r) => $r[0] === 'Per Day pay'));
        $this->assertTrue($rows->contains(fn ($r) => $r[0] === 'Total Salary cutoff'));
        $labels = collect(\App\Support\SalarySheetMoney::moneyGridRows($line->days ?? [], ['2026-12-01'], true))->pluck('label');
        $this->assertTrue($labels->contains('Sessions (in – out)'));
        $this->assertTrue($labels->contains('Net ₹'));
    }

    public function test_an_early_leave_out_closes_the_session_and_fills_the_day_out(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 16:00:00', 'Asia/Kolkata'));
        $this->hours();
        $employee = $this->makeEmployee($this->org, 'EL1');
        $this->clock($employee, '2026-12-08 09:00:00', 'in');
        $pass = $this->pass($employee, true);
        $out = $this->clock($employee, '2026-12-08 15:10:00', 'out');

        $this->assertSame($pass->id, $out->gate_pass_id);
        $this->assertSame('15:10:00', $pass->fresh()->out_at->timezone('Asia/Kolkata')->format('H:i:s'));
        $session = $this->sessionsOn($employee, '2026-12-08')->first();
        $this->assertNotNull($session?->out_at);
        $this->assertSame('15:10:00', $session->out_at->timezone('Asia/Kolkata')->format('H:i:s'));
        $this->assertSame($out->id, $session->out_punch_id);
        $day = $this->day($employee, '2026-12-08');
        $this->assertSame('09:00:00', $day->punch_in);
        $this->assertSame('15:10:00', $day->punch_out);
        $this->assertSame('half_day', $day->status);

        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($hr)
            ->get(route('attendance.index', ['date' => '2026-12-08', 'status' => 'missing_out', 'partial' => 1]))
            ->assertOk()
            ->assertDontSee('EL1');
        Carbon::setTestNow();
    }

    public function test_a_return_pass_out_does_not_fill_the_day_out(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 16:00:00', 'Asia/Kolkata'));
        $this->hours();
        $employee = $this->makeEmployee($this->org, 'RT1');
        $this->clock($employee, '2026-12-08 09:00:00', 'in');
        $pass = $this->pass($employee, false);
        $out = $this->clock($employee, '2026-12-08 15:10:00', 'out');

        $this->assertSame($pass->id, $out->gate_pass_id);
        $session = $this->sessionsOn($employee, '2026-12-08')->first();
        $this->assertNull($session?->out_at);
        $this->assertNull($this->day($employee, '2026-12-08')?->punch_out);

        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $feed = collect($this->actingAsScoped($hr)
            ->getJson(route('attendance.employee.feed', ['employee' => $employee, 'month' => '2026-12']))
            ->assertOk()
            ->json('days'))->firstWhere('date', '2026-12-08');
        $this->assertNull($feed['out']);
        Carbon::setTestNow();
    }

    public function test_an_early_leave_return_keeps_the_later_shift_out(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:10:00', 'Asia/Kolkata'));
        $this->hours();
        $employee = $this->makeEmployee($this->org, 'EL2');
        $this->clock($employee, '2026-12-08 09:00:00', 'in');
        $pass = $this->pass($employee, true);
        $this->clock($employee, '2026-12-08 15:10:00', 'out');
        $this->clock($employee, '2026-12-08 15:40:00', 'in');
        $this->clock($employee, '2026-12-08 18:00:00', 'out');

        $this->assertNotNull($pass->fresh()->in_at);
        $session = $this->sessionsOn($employee, '2026-12-08')->last();
        $this->assertSame('18:00:00', $session?->out_at?->timezone('Asia/Kolkata')->format('H:i:s'));
        $this->assertSame('18:00:00', $this->day($employee, '2026-12-08')?->punch_out);
        Carbon::setTestNow();
    }

    public function test_shift_end_out_after_a_returned_gate_pass_stays_shift_out_and_keeps_pass_closed(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 20:00:00', 'Asia/Kolkata'));
        $this->hours();
        $employee = $this->makeEmployee($this->org, 'GP259');
        $this->clock($employee, '2026-12-08 08:39:00', 'in');
        $pass = GatePass::query()->create([
            'company_id' => $this->org['company']->id,
            'number' => 'GP-259',
            'employee_id' => $employee->id,
            'date' => '2026-12-08',
            'out_time' => '12:55:00',
            'duration_minutes' => 480,
            'is_early_leave' => false,
            'work_type' => 'personal',
            'reason' => 'Personal errand',
            'status' => GatePass::STATUS_APPROVED,
            'expires_at' => '2026-12-08 20:55:00',
        ]);
        $this->clock($employee, '2026-12-08 12:59:00', 'out');
        $this->clock($employee, '2026-12-08 13:52:00', 'in');
        $this->clock($employee, '2026-12-08 13:52:05', 'in');
        $finalOut = $this->clock($employee, '2026-12-08 19:52:00', 'out');

        $pass->refresh();
        $this->assertNotNull($pass->in_at);
        $this->assertSame('13:52:00', $pass->in_at->timezone('Asia/Kolkata')->format('H:i:s'));
        $this->assertNull($finalOut->gate_pass_id);
        $this->assertSame('19:52:00', $this->day($employee, '2026-12-08')?->punch_out);

        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($hr)
            ->get(route('attendance.index', ['date' => '2026-12-08']))
            ->assertOk()
            ->assertSee('07:52 PM');

        $this->actingAsScoped($hr)
            ->getJson(route('attendance.feed', ['date' => '2026-12-08']))
            ->assertOk()
            ->assertJsonPath('rows.'.$employee->id.'.out', '07:52 PM');

        $dayFeed = collect($this->actingAsScoped($hr)
            ->getJson(route('attendance.employee.feed', ['employee' => $employee, 'month' => '2026-12']))
            ->assertOk()
            ->json('days'))->firstWhere('date', '2026-12-08');
        $this->assertSame('07:52 PM', $dayFeed['out']);
        Carbon::setTestNow();
    }

    public function test_attendance_views_show_the_last_out_punch_even_when_stamped_with_a_gate_pass(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'Asia/Kolkata'));
        $this->hours();
        $employee = $this->makeEmployee($this->org, 'HIST259');
        $pass = $this->pass($employee, true, '2026-12-08 12:59:00');
        $pass->update(['out_time' => '12:55:00']);

        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->in->id,
            'punched_at' => '2026-12-08 08:39:00',
            'direction' => 'in',
            'external_key' => 'hist|'.$employee->id.'|1',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->out->id,
            'gate_pass_id' => $pass->id,
            'punched_at' => '2026-12-08 12:59:00',
            'direction' => 'out',
            'external_key' => 'hist|'.$employee->id.'|2',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->in->id,
            'gate_pass_id' => $pass->id,
            'punched_at' => '2026-12-08 13:52:00',
            'direction' => 'in',
            'external_key' => 'hist|'.$employee->id.'|3',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->in->id,
            'punched_at' => '2026-12-08 13:52:05',
            'direction' => 'in',
            'external_key' => 'hist|'.$employee->id.'|4',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->out->id,
            'gate_pass_id' => $pass->id,
            'punched_at' => '2026-12-08 19:52:00',
            'direction' => 'out',
            'external_key' => 'hist|'.$employee->id.'|5',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-12-08',
            'punch_in' => '08:39:00',
            'punch_out' => '12:59:00',
            'minutes_worked' => 260,
            'status' => 'present',
            'source' => 'device',
        ]);

        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($hr)
            ->get(route('attendance.index', ['date' => '2026-12-08']))
            ->assertOk()
            ->assertSee('07:52 PM')
            ->assertDontSee('12:59 PM');

        $this->actingAsScoped($hr)
            ->getJson(route('attendance.feed', ['date' => '2026-12-08']))
            ->assertOk()
            ->assertJsonPath('rows.'.$employee->id.'.out', '07:52 PM')
            ->assertJsonPath('rows.'.$employee->id.'.out_input', '19:52');

        $dayFeed = collect($this->actingAsScoped($hr)
            ->getJson(route('attendance.employee.feed', ['employee' => $employee, 'month' => '2026-12']))
            ->assertOk()
            ->json('days'))->firstWhere('date', '2026-12-08');
        $this->assertSame('07:52 PM', $dayFeed['out']);
        $this->assertSame('19:52', $dayFeed['out_input']);
        Carbon::setTestNow();
    }

    public function test_night_shift_does_not_show_yesterdays_morning_exit_as_todays_out(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 22:00:00', 'Asia/Kolkata'));
        $this->hours();
        $employee = $this->makeEmployee($this->org, 'NITE1');
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->out->id,
            'punched_at' => '2026-12-08 06:00:00',
            'direction' => 'out',
            'external_key' => 'nite|'.$employee->id.'|prev-out',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->in->id,
            'punched_at' => '2026-12-08 21:00:00',
            'direction' => 'in',
            'external_key' => 'nite|'.$employee->id.'|in',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-12-08',
            'punch_in' => '21:00:00',
            'punch_out' => null,
            'status' => 'present',
            'source' => 'device',
        ]);

        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($hr)
            ->getJson(route('attendance.feed', ['date' => '2026-12-08']))
            ->assertOk()
            ->assertJsonPath('rows.'.$employee->id.'.out', '—');
        Carbon::setTestNow();
    }

    public function test_opening_attendance_closes_an_old_early_leave_session(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 17:00:00', 'Asia/Kolkata'));
        $this->hours();
        $employee = $this->makeEmployee($this->org, 'EL3');
        $employee->update(['first_name' => 'EarlyOut']);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->in->id,
            'punched_at' => '2026-12-08 09:00:00',
            'direction' => 'in',
            'external_key' => 'early|'.$employee->id.'|in',
        ]);
        $pass = $this->pass($employee, true, '2026-12-08 15:10:00');
        $out = AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->out->id,
            'gate_pass_id' => $pass->id,
            'punched_at' => '2026-12-08 15:10:00',
            'direction' => 'out',
            'external_key' => 'early|'.$employee->id.'|out',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-12-08',
            'punch_in' => '09:00:00',
            'punch_out' => '15:10:00',
            'status' => 'half_day',
            'source' => 'device',
        ]);
        AttendanceSession::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-12-08',
            'in_at' => '2026-12-08 09:00:00',
            'minutes' => 0,
            'source' => 'device',
        ]);

        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($hr)
            ->get(route('attendance.index', ['date' => '2026-12-08']))
            ->assertOk()
            ->assertSee('EarlyOut');

        $session = $this->sessionsOn($employee, '2026-12-08')->first();
        $this->assertSame('15:10:00', $session?->out_at?->timezone('Asia/Kolkata')->format('H:i:s'));
        $this->assertSame($out->id, $session->out_punch_id);
        $this->assertSame('15:10:00', $this->day($employee, '2026-12-08')?->punch_out);
        Carbon::setTestNow();
    }

    public function test_the_grid_header_splits_day_and_night_minutes(): void
    {
        $employee = $this->makeEmployee($this->org, 'DN1');
        $this->feed($employee, [
            ['2026-12-01 09:00', 'in'], ['2026-12-01 11:00', 'out'],
            ['2026-12-01 20:00', 'in'], ['2026-12-01 21:30', 'out'],
            ['2026-12-02 20:00', 'in'], ['2026-12-02 22:00', 'out'],
        ]);
        [$day, $night] = app(AttendanceSessions::class)->dayNightMinutes(app(AttendanceSessions::class)->forDay($employee, Carbon::parse('2026-12-01')));
        $this->assertSame([120, 90], [$day, $night]);
        [$day, $night] = app(AttendanceSessions::class)->dayNightMinutes(app(AttendanceSessions::class)->forDay($employee, Carbon::parse('2026-12-02')));
        $this->assertSame([0, 120], [$day, $night]);
    }

    public function test_early_leave_and_multi_session_worked_hours_stay_in_sync_across_views(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 20:00:00', 'Asia/Kolkata'));
        $this->hours();
        $employee = $this->makeEmployee($this->org, 'EL259');
        $hr = $this->makeUser('hr-admin', $this->org['company']);

        // Scenario 1: Early-leave personal gate pass (no_cutoff=true) with IN 08:39 and pass OUT 12:59.
        // Even before day->punch_out is synced on AttendanceDay, Last Out MUST show 12:59 PM and Worked = 4h 20m.
        $pass = GatePass::query()->create([
            'company_id' => $this->org['company']->id,
            'number' => 'GP-EL259',
            'employee_id' => $employee->id,
            'date' => '2026-12-31',
            'out_time' => '12:55:00',
            'duration_minutes' => 300,
            'is_early_leave' => true,
            'no_cutoff' => true,
            'work_type' => 'personal',
            'reason' => 'Home',
            'status' => GatePass::STATUS_APPROVED,
            'expires_at' => '2026-12-31 18:00:00',
            'out_at' => '2026-12-31 12:59:00',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->in->id,
            'punched_at' => '2026-12-31 08:39:00',
            'direction' => 'in',
            'external_key' => 'el259|in',
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $this->out->id,
            'gate_pass_id' => $pass->id,
            'punched_at' => '2026-12-31 12:59:00',
            'direction' => 'out',
            'external_key' => 'el259|out',
        ]);

        $dayFeed = collect($this->actingAsScoped($hr)
            ->getJson(route('attendance.employee.feed', ['employee' => $employee, 'month' => '2026-12']))
            ->assertOk()
            ->json('days'))->firstWhere('date', '2026-12-31');

        $this->assertSame('12:59 PM', $dayFeed['out']);
        $this->assertSame('4h 20m', $dayFeed['worked']);

        $this->actingAsScoped($hr)
            ->get(route('attendance.show', ['employee' => $employee, 'date' => '2026-12-31']))
            ->assertOk()
            ->assertSee('12:59 PM')
            ->assertSee('4h 20m')
            ->assertSee('No cutoff');

        // Scenario 2: Employee with two closed sessions (08:39-12:59 = 4h 20m and 13:52-19:52 = 6h 00m) shows 10h 20m total.
        $multiEmp = $this->makeEmployee($this->org, 'MLT259');
        $this->feed($multiEmp, [
            ['2026-12-30 08:39', 'in'], ['2026-12-30 12:59', 'out'],
            ['2026-12-30 13:52', 'in'], ['2026-12-30 19:52', 'out'],
        ]);
        $multiFeed = collect($this->actingAsScoped($hr)
            ->getJson(route('attendance.employee.feed', ['employee' => $multiEmp, 'month' => '2026-12']))
            ->assertOk()
            ->json('days'))->firstWhere('date', '2026-12-30');

        $this->assertSame('07:52 PM', $multiFeed['out']);
        $this->assertSame('10h 20m', $multiFeed['worked']);
        Carbon::setTestNow();
    }

    public function test_consecutive_outs_across_a_shift_take_the_last_out_across_day_views_and_payroll(): void
    {
        $employee = $this->makeEmployee($this->org, 'LO222');
        $this->pay($employee, 27000);
        DepartmentWorkHour::query()->updateOrCreate(
            ['department_id' => $this->org['department']->id],
            ['hours_per_day' => 11, 'weekday_start' => '08:30:00', 'weekday_end' => '19:30:00'],
        );

        $this->feed($employee, [
            ['2026-12-07 08:23:55', 'in'],
            ['2026-12-07 10:30:37', 'out'],
            ['2026-12-07 12:47:53', 'out'],
            ['2026-12-07 19:27:26', 'out'],
            ['2026-12-07 19:29:48', 'out'],
            ['2026-12-07 19:29:50', 'out'],
        ]);

        $sessions = $this->sessionsOn($employee, '2026-12-07');
        $this->assertCount(1, $sessions);
        $this->assertSame('19:29:48', $sessions->first()->out_at->timezone('Asia/Kolkata')->format('H:i:s'));
        $this->assertSame(666, (int) $sessions->first()->minutes);

        $day = $this->day($employee, '2026-12-07');
        $this->assertSame('08:23:55', $day->punch_in);
        $this->assertSame('19:29:48', $day->punch_out);
        $this->assertSame(666, (int) $day->minutes_worked);

        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $dayFeed = collect($this->actingAsScoped($hr)
            ->getJson(route('attendance.employee.feed', ['employee' => $employee, 'month' => '2026-12']))
            ->assertOk()
            ->json('days'))->firstWhere('date', '2026-12-07');

        $this->assertSame('08:23 AM', $dayFeed['in']);
        $this->assertSame('07:29 PM', $dayFeed['out']);
        $this->assertSame('11h 06m', $dayFeed['worked']);

        $this->actingAsScoped($hr)
            ->get(route('attendance.show', ['employee' => $employee, 'date' => '2026-12-07']))
            ->assertOk()
            ->assertSee('07:29 PM')
            ->assertSee('11h 06m')
            ->assertDontSee('2h 07m');

        $payCell = app(PayDayMath::class)->range($employee, Carbon::parse('2026-12-07'), Carbon::parse('2026-12-07'));
        $this->assertSame(666, (int) $payCell['attended_minutes']);
    }

    public function test_same_second_out_bounce_and_next_morning_orphan_out_behave_safely(): void
    {
        // Same-second IN + OUT with no later OUT stays 0 minutes (never +1440m).
        $eqEmp = $this->makeEmployee($this->org, 'EQ01');
        $this->feed($eqEmp, [
            ['2026-12-04 08:19:23', 'in'],
            ['2026-12-04 08:19:23', 'out'],
        ]);
        $this->assertSame(0, (int) $this->day($eqEmp, '2026-12-04')->minutes_worked);

        // Same-second OUT bounce followed by genuine evening OUT takes evening OUT.
        $this->feed($eqEmp, [
            ['2026-12-05 08:19:23', 'in'],
            ['2026-12-05 08:19:23', 'out'],
            ['2026-12-05 19:29:56', 'out'],
        ]);
        $this->assertSame('19:29:56', $this->day($eqEmp, '2026-12-05')->punch_out);
        $this->assertSame(671, (int) $this->day($eqEmp, '2026-12-05')->minutes_worked);

        // Morning shift closed on Day 1 must NOT swallow an orphan OUT the next morning.
        $morningEmp = $this->makeEmployee($this->org, 'MOR01');
        $this->feed($morningEmp, [
            ['2026-12-05 08:16:00', 'in'],
            ['2026-12-05 19:31:00', 'out'],
            ['2026-12-06 08:15:00', 'out'],
        ]);
        $this->assertSame('19:31:00', $this->day($morningEmp, '2026-12-05')->punch_out);
        $this->assertSame(675, (int) $this->day($morningEmp, '2026-12-05')->minutes_worked);

        // Evening/night entry with a same-evening bounce continues to the next morning's real exit.
        $nightEmp = $this->makeEmployee($this->org, 'NGT01');
        $this->feed($nightEmp, [
            ['2026-12-21 19:32:53', 'in'],
            ['2026-12-21 19:32:56', 'out'],
            ['2026-12-22 08:48:38', 'out'],
        ]);
        $this->assertSame('08:48:38', $this->day($nightEmp, '2026-12-21')->punch_out);
        $this->assertSame(796, (int) $this->day($nightEmp, '2026-12-21')->minutes_worked);
    }

    public function test_settings_rebuild_date_range_fixes_last_out_and_worked_time_and_fills_missing_days(): void
    {
        $broken = $this->makeEmployee($this->org, 'FIX222');
        $missing = $this->makeEmployee($this->org, 'MISS01');
        $manual = $this->makeEmployee($this->org, 'MAN02');

        foreach ([
            ['2026-12-07 08:23:55', 'in'],
            ['2026-12-07 10:30:37', 'out'],
            ['2026-12-07 12:47:53', 'out'],
            ['2026-12-07 19:29:48', 'out'],
        ] as [$at, $dir]) {
            AttendancePunch::query()->create([
                'employee_id' => $broken->id,
                'device_id' => ($dir === 'in' ? $this->in : $this->out)->id,
                'punched_at' => Carbon::parse($at, 'Asia/Kolkata'),
                'direction' => $dir,
                'external_key' => 'fix|'.$broken->id.'|'.(++$this->seq),
            ]);
        }
        AttendanceDay::query()->create([
            'employee_id' => $broken->id,
            'work_date' => '2026-12-07',
            'punch_in' => '08:23:55',
            'punch_out' => '10:30:37',
            'minutes_worked' => 127,
            'status' => 'present',
            'source' => 'device',
        ]);
        AttendanceSession::query()->create([
            'employee_id' => $broken->id,
            'work_date' => '2026-12-07',
            'in_at' => Carbon::parse('2026-12-07 08:23:55', 'Asia/Kolkata'),
            'out_at' => Carbon::parse('2026-12-07 10:30:37', 'Asia/Kolkata'),
            'minutes' => 127,
            'source' => 'device',
        ]);

        AttendanceDay::query()->create([
            'employee_id' => $manual->id,
            'work_date' => '2026-12-07',
            'punch_in' => '09:00:00',
            'punch_out' => '17:00:00',
            'minutes_worked' => 480,
            'status' => 'present',
            'source' => 'manual',
            'in_edited' => true,
            'out_edited' => true,
        ]);

        $admin = $this->makeUser('super-admin', $this->org['company']);
        $this->actingAsScoped($admin)
            ->postJson(route('settings.rebuild-sessions'), [
                'date' => '2026-12-07',
                'fill_missing' => 1,
            ])
            ->assertOk()
            ->assertJson([
                'date' => '2026-12-07',
                'employees' => 2,
                'filled' => 1,
                'fixed' => 1,
            ]);

        $fixedDay = $this->day($broken, '2026-12-07');
        $this->assertSame('19:29:48', $fixedDay->punch_out);
        $this->assertSame(666, (int) $fixedDay->minutes_worked);
        $this->assertSame(1, $this->sessionsOn($broken, '2026-12-07')->count());
        $this->assertSame('19:29:48', $this->sessionsOn($broken, '2026-12-07')->first()->out_at->timezone('Asia/Kolkata')->format('H:i:s'));

        $this->assertNotNull($this->day($missing, '2026-12-07'));
        $this->assertSame('17:00:00', $this->day($manual, '2026-12-07')->punch_out);
    }

    /** Punch like the device does: one punch at a time, rebuilding the day each time. */
    private function feed(Employee $employee, array $punches): void
    {
        $this->feedOn($employee, $this->in, $this->out, $punches);
    }

    /** @param  list<array{0: string, 1: string}>  $punches */
    private function feedOn(Employee $employee, Device $inDoor, Device $outDoor, array $punches): void
    {
        foreach ($punches as [$at, $role]) {
            $time = Carbon::parse($at, 'Asia/Kolkata');
            AttendancePunch::query()->create([
                'employee_id' => $employee->id,
                'device_id' => ($role === 'in' ? $inDoor : $outDoor)->id,
                'punched_at' => $time,
                'direction' => $role,
                'external_key' => 'ses|'.$employee->id.'|'.(++$this->seq),
            ]);
            $method = new \ReflectionMethod(DeviceSync::class, 'applyPunchDay');
            $method->invoke(app(DeviceSync::class), $employee, $time->copy()->startOfDay());
        }
    }

    private function apply(Employee $employee, string $date): void
    {
        $method = new \ReflectionMethod(DeviceSync::class, 'applyPunchDay');
        $method->invoke(app(DeviceSync::class), $employee, Carbon::parse($date, 'Asia/Kolkata')->startOfDay());
    }

    private function sessionsOn(Employee $employee, string $date)
    {
        return AttendanceSession::query()->where('employee_id', $employee->id)->whereDate('work_date', $date)->orderBy('in_at')->get();
    }

    private function minutesOn(Employee $employee, string $date): int
    {
        return (int) $this->sessionsOn($employee, $date)->sum('minutes');
    }

    private function day(Employee $employee, string $date): ?AttendanceDay
    {
        return AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('work_date', $date)->first();
    }

    private function hours(): void
    {
        DepartmentWorkHour::query()->firstOrCreate(
            ['department_id' => $this->org['department']->id],
            ['hours_per_day' => 9, 'weekday_start' => '09:00:00', 'weekday_end' => '18:00:00'],
        );
    }

    private function pass(Employee $employee, bool $early, ?string $outAt = null): GatePass
    {
        return GatePass::query()->create([
            'company_id' => $this->org['company']->id,
            'number' => 'GP-'.$employee->employee_code,
            'employee_id' => $employee->id,
            'date' => '2026-12-08',
            'out_time' => '15:00:00',
            'duration_minutes' => 180,
            'is_early_leave' => $early,
            'work_type' => 'personal',
            'reason' => 'Home',
            'status' => GatePass::STATUS_APPROVED,
            'expires_at' => '2026-12-08 18:00:00',
            'out_at' => $outAt,
        ]);
    }

    private function clock(Employee $employee, string $at, string $role): AttendancePunch
    {
        $time = Carbon::parse($at, 'Asia/Kolkata');
        $device = $role === 'in' ? $this->in : $this->out;
        $punch = AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $device->id,
            'punched_at' => $time,
            'direction' => $role,
            'external_key' => 'gate|'.$employee->id.'|'.(++$this->seq),
        ]);
        app(GatePassAccess::class)->attachPunch($employee, $punch->fresh(), $device);
        $method = new \ReflectionMethod(DeviceSync::class, 'applyPunchDay');
        $method->invoke(app(DeviceSync::class), $employee, $time->copy()->startOfDay());

        return $punch->fresh();
    }

    private function pay(Employee $employee, float $amount): void
    {
        $head = SalaryHead::query()->firstOrCreate(['company_id' => $this->org['company']->id, 'code' => 'BASIC'], [
            'name' => 'Basic', 'category' => 'earning', 'method' => 'percent_gross', 'value' => 100, 'is_active' => true,
        ]);
        $structure = SalaryStructure::query()->firstOrCreate(['company_id' => $this->org['company']->id, 'code' => 'MON'], [
            'name' => 'Monthly', 'is_active' => true,
        ]);
        SalaryStructureLine::query()->firstOrCreate(['salary_structure_id' => $structure->id, 'salary_head_id' => $head->id], ['value' => 100]);
        EmployeeSalary::query()->create([
            'employee_id' => $employee->id,
            'salary_structure_id' => $structure->id,
            'gross_monthly' => $amount,
            'effective_from' => '2026-01-01',
        ]);
    }
}
