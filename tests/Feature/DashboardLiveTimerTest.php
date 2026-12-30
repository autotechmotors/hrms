<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\GatePass;
use App\Services\Operations\LiveWorkTimerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class DashboardLiveTimerTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_live_pill_counts_only_logged_in_employee_pauses_for_gate_pass_stops_on_out_and_resets_next_day(): void
    {
        $org = $this->makeCompany('TMR');
        $service = app(LiveWorkTimerService::class);

        $manager = $this->makeEmployee($org, 'MGR1');
        $managerUser = $this->makeUser('manager', $org['company']);
        $manager->forceFill(['user_id' => $managerUser->id])->save();

        $worker = $this->makeEmployee($org, 'WRK1', $manager->id);
        $workerUser = $this->makeUser('employee', $org['company']);
        $worker->forceFill(['user_id' => $workerUser->id])->save();

        // Day 1: 08:50 AM before check-in -> idle 00:00:00
        $day1 = '2026-12-30';
        Carbon::setTestNow(Carbon::parse($day1.' 08:50:00', 'Asia/Kolkata'));
        $idle = $service->forEmployee($worker);
        $this->assertSame('idle', $idle['state']);
        $this->assertFalse($idle['running']);
        $this->assertSame(0, $idle['worked_seconds']);
        $this->assertSame('00:00:00', $idle['formatted']);

        // Worker clocks IN at 09:00 AM; at 10:30 AM -> working, live 01:30:00 (5400s).
        $session = AttendanceSession::query()->create([
            'employee_id' => $worker->id,
            'work_date' => $day1,
            'in_at' => Carbon::parse($day1.' 09:00:00', 'Asia/Kolkata'),
            'out_at' => null,
            'minutes' => 0,
            'source' => 'device',
        ]);

        Carbon::setTestNow(Carbon::parse($day1.' 10:30:00', 'Asia/Kolkata'));
        $working = $service->forEmployee($worker);
        $this->assertSame('working', $working['state']);
        $this->assertTrue($working['running']);
        $this->assertSame(5400, $working['worked_seconds']);
        $this->assertSame('01:30:00', $working['formatted']);
        $this->assertSame('09:00 AM', $working['in_label']);

        // Dashboard renders worker's own timer, while manager (not checked in) sees ONLY manager's own 00:00:00 idle timer.
        $this->actingAsScoped($workerUser->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('id="dashLivePill"', false)
            ->assertSee('data-running="1"', false)
            ->assertSee('data-worked="5400"', false)
            ->assertSee('01:30:00');

        $this->actingAsScoped($managerUser->fresh())
            ->getJson(route('dashboard', ['partial' => 1, 'since' => 'stale']))
            ->assertOk()
            ->assertJsonPath('self_timer.employee_id', $manager->id)
            ->assertJsonPath('self_timer.state', 'idle')
            ->assertJsonPath('self_timer.running', false)
            ->assertJsonPath('self_timer.worked_seconds', 0);

        // Worker goes out on approved Gate Pass at 11:00 AM; checked at 11:25 AM -> paused cleanly at 02:00:00 (7200s).
        $pass = GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-TMR-1',
            'employee_id' => $worker->id,
            'created_by' => $workerUser->id,
            'date' => $day1,
            'out_time' => '11:00',
            'duration_minutes' => 30,
            'is_early_leave' => false,
            'work_type' => GatePass::WORK_PERSONAL,
            'no_cutoff' => false,
            'reason' => 'Personal errand',
            'status' => GatePass::STATUS_APPROVED,
            'decided_by' => $managerUser->id,
            'decided_at' => Carbon::parse($day1.' 10:50:00', 'Asia/Kolkata'),
            'expires_at' => Carbon::parse($day1.' 11:30:00', 'Asia/Kolkata'),
            'out_at' => Carbon::parse($day1.' 11:00:00', 'Asia/Kolkata'),
            'in_at' => null,
        ]);

        Carbon::setTestNow(Carbon::parse($day1.' 11:25:00', 'Asia/Kolkata'));
        $paused = $service->forEmployee($worker);
        $this->assertSame('gate_pass', $paused['state']);
        $this->assertFalse($paused['running']);
        $this->assertSame(7200, $paused['worked_seconds']);
        $this->assertSame('02:00:00', $paused['formatted']);
        $this->assertSame('11:00 AM', $paused['gate_pass_out_label']);

        // Worker returns at 11:30 AM -> counter resumes live; by 12:00 PM worked = 2h + 30m = 02:30:00 (9000s).
        $pass->update(['in_at' => Carbon::parse($day1.' 11:30:00', 'Asia/Kolkata')]);
        Carbon::setTestNow(Carbon::parse($day1.' 12:00:00', 'Asia/Kolkata'));
        $resumed = $service->forEmployee($worker);
        $this->assertSame('working', $resumed['state']);
        $this->assertTrue($resumed['running']);
        $this->assertSame(9000, $resumed['worked_seconds']);
        $this->assertSame('02:30:00', $resumed['formatted']);

        // Worker polls AJAX `since` endpoint and receives live self_timer state without touching other users.
        $this->actingAsScoped($workerUser->fresh())
            ->getJson(route('dashboard', ['partial' => 1, 'since' => 'stale']))
            ->assertOk()
            ->assertJsonPath('self_timer.employee_id', $worker->id)
            ->assertJsonPath('self_timer.state', 'working')
            ->assertJsonPath('self_timer.running', true)
            ->assertJsonPath('self_timer.worked_seconds', 9000)
            ->assertJsonPath('self_timer.formatted', '02:30:00');

        // Worker checks OUT at 06:00 PM -> stops cleanly at 08:30:00 (30600s).
        $session->update([
            'out_at' => Carbon::parse($day1.' 18:00:00', 'Asia/Kolkata'),
            'minutes' => 510,
        ]);
        Carbon::setTestNow(Carbon::parse($day1.' 18:30:00', 'Asia/Kolkata'));
        $done = $service->forEmployee($worker);
        $this->assertSame('checked_out', $done['state']);
        $this->assertFalse($done['running']);
        $this->assertSame(30600, $done['worked_seconds']);
        $this->assertSame('08:30:00', $done['formatted']);
        $this->assertSame('06:00 PM', $done['out_label']);

        // Next calendar day (08:45 AM before IN) -> restarts at 00:00:00, then restarts counting on fresh Check-In.
        $day2 = '2026-12-31';
        Carbon::setTestNow(Carbon::parse($day2.' 08:45:00', 'Asia/Kolkata'));
        $nextDayIdle = $service->forEmployee($worker);
        $this->assertSame('idle', $nextDayIdle['state']);
        $this->assertFalse($nextDayIdle['running']);
        $this->assertSame(0, $nextDayIdle['worked_seconds']);
        $this->assertSame('00:00:00', $nextDayIdle['formatted']);

        AttendanceSession::query()->create([
            'employee_id' => $worker->id,
            'work_date' => $day2,
            'in_at' => Carbon::parse($day2.' 09:00:00', 'Asia/Kolkata'),
            'out_at' => null,
            'minutes' => 0,
            'source' => 'device',
        ]);
        Carbon::setTestNow(Carbon::parse($day2.' 09:05:00', 'Asia/Kolkata'));
        $nextDayWorking = $service->forEmployee($worker);
        $this->assertSame('working', $nextDayWorking['state']);
        $this->assertTrue($nextDayWorking['running']);
        $this->assertSame(300, $nextDayWorking['worked_seconds']);
        $this->assertSame('00:05:00', $nextDayWorking['formatted']);
    }
}
