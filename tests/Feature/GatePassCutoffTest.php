<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\DepartmentWorkHour;
use App\Models\Employee;
use App\Models\GatePass;
use App\Services\Operations\AttendanceCalculator;
use App\Services\Operations\GatePassCutoff;
use App\Services\Operations\PayDayMath;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class GatePassCutoffTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_preview_splits_a_pass_that_starts_before_the_break(): void
    {
        [$employee] = $this->person(true);
        $pass = $this->pass($employee, '12:30:00', 60);

        $preview = app(GatePassCutoff::class)->preview($pass);

        $this->assertSame('partly_in_break', $preview['case']);
        $this->assertSame(60, $preview['total']);
        $this->assertSame(30, $preview['free']);
        $this->assertSame(30, $preview['cut']);
        $this->assertSame('01:00 PM', $preview['break_start']);
        $this->assertStringContainsString('30 min is inside break', $preview['note']);
        $this->assertStringContainsString('30 min is outside break and is cut', $preview['note']);
    }

    public function test_preview_covers_inside_outside_and_no_break_cases(): void
    {
        [$employee] = $this->person(true);
        $service = app(GatePassCutoff::class);

        $inside = $service->preview($this->pass($employee, '13:00:00', 60));
        $this->assertSame('inside_break', $inside['case']);
        $this->assertSame(0, $inside['cut']);

        $outside = $service->preview($this->pass($employee, '11:00:00', 60));
        $this->assertSame('outside_break', $outside['case']);
        $this->assertSame(60, $outside['cut']);

        [$noBreak] = $this->person(false, 'NBK');
        $plain = $service->preview($this->pass($noBreak, '13:00:00', 60));
        $this->assertSame('no_break', $plain['case']);
        $this->assertSame(60, $plain['cut']);

        $office = $service->preview($this->pass($employee, '11:00:00', 60, 'office'));
        $this->assertSame('office', $office['case']);
        $this->assertFalse($office['personal']);
    }

    public function test_preview_for_early_leave_counts_until_shift_end(): void
    {
        [$employee] = $this->person(true);
        $pass = $this->pass($employee, '16:00:00', 60);
        $pass->update(['is_early_leave' => true]);

        $preview = app(GatePassCutoff::class)->preview($pass->fresh('employee'));

        $this->assertTrue($preview['early']);
        $this->assertSame(120, $preview['total']);
        $this->assertSame(120, $preview['cut']);
    }

    public function test_preview_route_returns_the_note_for_the_parent(): void
    {
        [$employee, $org] = $this->person(true);
        $pass = $this->pass($employee, '12:30:00', 60);
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->getJson(route('gate-passes.cutoff.preview', $pass))
            ->assertOk()
            ->assertJsonPath('case', 'partly_in_break')
            ->assertJsonPath('cut', 30);
    }

    public function test_approving_without_the_box_cuts_and_with_the_box_keeps_hours(): void
    {
        [$employee, $org] = $this->person(true);
        $hr = $this->makeUser('hr-admin', $org['company']);

        $cut = $this->pass($employee, '11:00:00', 60);
        $this->actingAsScoped($hr)->post(route('gate-passes.approve', $cut))->assertRedirect();
        $this->assertFalse($cut->fresh()->no_cutoff);
        $this->assertSame(GatePass::STATUS_APPROVED, $cut->fresh()->status);

        $keep = $this->pass($employee, '15:00:00', 60);
        $this->actingAsScoped($hr)->post(route('gate-passes.approve', $keep), ['no_cutoff' => '1'])->assertRedirect();
        $this->assertTrue($keep->fresh()->no_cutoff);

        $office = $this->pass($employee, '16:00:00', 60, 'office');
        $this->actingAsScoped($hr)->post(route('gate-passes.approve', $office), ['no_cutoff' => '1'])->assertRedirect();
        $this->assertFalse($office->fresh()->no_cutoff);
    }

    public function test_no_cutoff_keeps_the_minutes_outside_break(): void
    {
        [$employee] = $this->person(true);
        $this->attendance($employee, '09:00:00', '18:00:00');
        $pass = $this->approved($employee, '12:30:00', '13:30:00');

        $day = app(AttendanceCalculator::class)->recalculate($employee, Carbon::parse('2026-11-18', 'Asia/Kolkata'));
        $this->assertSame(30, $day->minutes_personal);
        $this->assertSame(30, $this->early($employee, $day));

        $pass->update(['no_cutoff' => true]);
        $day = app(AttendanceCalculator::class)->recalculate($employee, Carbon::parse('2026-11-18', 'Asia/Kolkata'));
        $this->assertSame(0, $day->minutes_personal);
        $this->assertSame(60, $day->minutes_away);
        $this->assertSame(0, $this->early($employee, $day));
        $this->assertSame(480, $day->minutes_worked);
    }

    public function test_early_leave_with_no_cutoff_is_not_half_day_and_not_cut(): void
    {
        [$employee] = $this->person(true);
        $this->attendance($employee, '09:00:00', null);
        $pass = $this->approved($employee, '15:00:00', null);
        $pass->update(['no_cutoff' => true, 'is_early_leave' => true]);

        $day = app(AttendanceCalculator::class)->recalculate($employee, Carbon::parse('2026-11-18', 'Asia/Kolkata'));

        $this->assertSame('present', $day->status);
        $this->assertSame('15:00:00', $day->punch_out);
        $this->assertSame(0, $this->early($employee, $day->fresh()));

        $pass->update(['no_cutoff' => false]);
        $day = app(AttendanceCalculator::class)->recalculate($employee, Carbon::parse('2026-11-18', 'Asia/Kolkata'));
        $this->assertSame('half_day', $day->status);
        $this->assertGreaterThan(0, $this->early($employee, $day->fresh()));
    }

    public function test_parent_can_change_the_choice_after_approval_and_hours_are_recalculated(): void
    {
        [$employee, $org] = $this->person(true);
        $hr = $this->makeUser('hr-admin', $org['company']);
        $this->attendance($employee, '09:00:00', '18:00:00');
        $pass = $this->approved($employee, '11:00:00', '12:00:00');
        app(AttendanceCalculator::class)->recalculate($employee, Carbon::parse('2026-11-18', 'Asia/Kolkata'));
        $this->assertSame(60, AttendanceDay::query()->where('employee_id', $employee->id)->value('minutes_personal'));

        $this->actingAsScoped($hr)->post(route('gate-passes.cutoff', $pass), ['no_cutoff' => '1'])->assertRedirect();

        $this->assertTrue($pass->fresh()->no_cutoff);
        $this->assertSame(0, AttendanceDay::query()->where('employee_id', $employee->id)->value('minutes_personal'));

        $this->actingAsScoped($hr)->post(route('gate-passes.cutoff', $pass), [])->assertRedirect();
        $this->assertFalse($pass->fresh()->no_cutoff);
        $this->assertSame(60, AttendanceDay::query()->where('employee_id', $employee->id)->value('minutes_personal'));
    }

    public function test_pending_pass_cannot_use_the_change_route(): void
    {
        [$employee, $org] = $this->person(true);
        $hr = $this->makeUser('hr-admin', $org['company']);
        $pass = $this->pass($employee, '11:00:00', 60);

        $this->actingAsScoped($hr)->post(route('gate-passes.cutoff', $pass), ['no_cutoff' => '1']);

        $this->assertFalse($pass->fresh()->no_cutoff);
    }

    /**
     * @return array{0: Employee, 1: array<string, mixed>}
     */
    private function person(bool $withBreak, string $code = 'CUT'): array
    {
        $org = $this->makeCompany($code);
        $employee = $this->makeEmployee($org, $code.'1');
        DepartmentWorkHour::query()->create(array_filter([
            'department_id' => $org['department']->id,
            'hours_per_day' => 9,
            'weekday_start' => '09:00:00',
            'weekday_end' => '18:00:00',
            'weekday_break_start' => $withBreak ? '13:00:00' : null,
            'weekday_break_end' => $withBreak ? '14:00:00' : null,
        ], fn ($value) => $value !== null));

        return [$employee->fresh(), $org];
    }

    private function pass(Employee $employee, string $out, int $minutes, string $work = 'personal'): GatePass
    {
        return GatePass::query()->create([
            'company_id' => $employee->company_id,
            'number' => 'GP-'.$work.'-'.$employee->id.'-'.str_replace(':', '', $out),
            'employee_id' => $employee->id,
            'date' => '2026-11-18',
            'out_time' => $out,
            'duration_minutes' => $minutes,
            'work_type' => $work,
            'reason' => 'Cutoff case',
            'status' => GatePass::STATUS_PENDING,
            'expires_at' => Carbon::parse('2026-11-18 '.$out, 'Asia/Kolkata')->addMinutes($minutes),
            'machine_status' => 'none',
        ])->load('employee');
    }

    private function approved(Employee $employee, string $out, ?string $in): GatePass
    {
        $pass = $this->pass($employee, $out, 60);
        $pass->update([
            'status' => GatePass::STATUS_APPROVED,
            'out_at' => Carbon::parse('2026-11-18 '.$out, 'Asia/Kolkata'),
            'in_at' => $in ? Carbon::parse('2026-11-18 '.$in, 'Asia/Kolkata') : null,
            'machine_status' => 'ready',
        ]);

        return $pass->fresh();
    }

    private function attendance(Employee $employee, string $in, ?string $out): AttendanceDay
    {
        return AttendanceDay::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-11-18',
            'punch_in' => $in,
            'punch_out' => $out,
            'status' => 'present',
            'source' => 'manual',
        ]);
    }

    private function early(Employee $employee, AttendanceDay $day): int
    {
        return (int) app(PayDayMath::class)->day($employee, Carbon::parse('2026-11-18'), 30000, 0, $day, 'working')['grid']['early'];
    }
}
