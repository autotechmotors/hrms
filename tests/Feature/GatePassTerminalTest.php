<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\DepartmentWorkHour;
use App\Models\Device;
use App\Models\Employee;
use App\Models\GatePass;
use App\Services\Devices\FaceAccess;
use App\Services\Operations\GatePassAccess;
use App\Services\Operations\GatePassService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

/** What the minute task makes of the OUT terminal's block list. */
class GatePassTerminalTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    private array $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->org = $this->makeCompany('GPT');
        DepartmentWorkHour::query()->create([
            'department_id' => $this->org['department']->id,
            'hours_per_day' => 9,
            'weekday_start' => '09:00:00',
            'weekday_end' => '18:00:00',
        ]);
        // A Monday.
        Carbon::setTestNow(Carbon::parse('2026-12-28 11:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function insideAndLocked(string $code): Employee
    {
        $employee = $this->makeEmployee($this->org, $code);
        AttendanceDay::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-12-28',
            'punch_in' => '09:00:00',
            'status' => 'present',
            'source' => 'device',
        ]);
        $employee->update(['out_door_closed' => true]);

        return $employee;
    }

    private function readBack(Employee $employee, string $type): Employee
    {
        app(FaceAccess::class)->matchSwitches($this->org['company']->id, [$employee->employee_code => $type], 'out');

        return $employee->fresh();
    }

    public function test_the_evening_window_opens_someone_locked_since_morning(): void
    {
        $employee = $this->insideAndLocked('EVE1');
        Carbon::setTestNow(Carbon::parse('2026-12-28 17:55:00', 'Asia/Kolkata'));

        $employee = $this->readBack($employee, 'blackList');

        $this->assertFalse($employee->out_door_forced);
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee, now()));
    }

    public function test_an_approved_pass_still_opens_when_the_terminal_has_not_caught_up(): void
    {
        $employee = $this->insideAndLocked('GP1');
        GatePass::query()->create([
            'company_id' => $this->org['company']->id,
            'number' => 'GP-T-1',
            'employee_id' => $employee->id,
            'date' => '2026-12-28',
            'out_time' => '11:00:00',
            'duration_minutes' => 60,
            'work_type' => 'personal',
            'reason' => 'Bank',
            'status' => 'approved',
            'expires_at' => '2026-12-28 12:00:00',
        ]);

        $employee = $this->readBack($employee, 'blackList');

        $this->assertFalse($employee->out_door_forced);
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee, now()));
    }

    private function pass(Employee $employee, array $values): GatePass
    {
        return GatePass::query()->create($values + [
            'company_id' => $this->org['company']->id,
            'number' => 'GP-T-'.$employee->id.'-'.GatePass::query()->count(),
            'employee_id' => $employee->id,
            'date' => '2026-12-28',
            'out_time' => '13:00:00',
            'duration_minutes' => 60,
            'work_type' => 'personal',
            'reason' => 'Bank',
            'status' => 'approved',
            'expires_at' => '2026-12-28 14:00:00',
        ]);
    }

    private function inPunch(Employee $employee, string $at): AttendancePunch
    {
        $device = Device::query()->firstOrCreate(
            ['register_id' => 'IN-GPT'],
            ['company_id' => $this->org['company']->id, 'name' => 'IN door', 'punch_role' => Device::ROLE_IN, 'gate_kind' => Device::KIND_ATTENDANCE],
        );
        $punch = AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $device->id,
            'punched_at' => $at,
            'direction' => 'in',
            'external_key' => 'gpt|'.$employee->id.'|'.$at,
        ]);
        app(GatePassAccess::class)->attachPunch($employee, $punch->fresh(), $device);

        return $punch->fresh();
    }

    public function test_next_morning_in_is_not_the_return_from_yesterdays_early_leave(): void
    {
        $employee = $this->makeEmployee($this->org, 'OLD1');
        $pass = $this->pass($employee, [
            'is_early_leave' => true,
            'status' => 'expired',
            'out_at' => '2026-12-28 13:00:00',
        ]);

        $punch = $this->inPunch($employee, '2026-12-29 09:00:00');

        $this->assertNull($punch->gate_pass_id);
        $this->assertNull($pass->fresh()->in_at);
    }

    public function test_coming_back_the_same_day_still_closes_the_outing(): void
    {
        $employee = $this->makeEmployee($this->org, 'BACK1');
        $pass = $this->pass($employee, ['status' => 'expired', 'out_at' => '2026-12-28 13:00:00']);

        $punch = $this->inPunch($employee, '2026-12-28 16:30:00');

        $this->assertSame($pass->id, $punch->gate_pass_id);
        $this->assertNotNull($pass->fresh()->in_at);
    }

    public function test_yesterdays_undecided_request_does_not_block_a_new_one(): void
    {
        $employee = $this->makeEmployee($this->org, 'PEN1');
        $old = $this->pass($employee, ['status' => 'pending', 'date' => '2026-12-28']);
        Carbon::setTestNow(Carbon::parse('2026-12-28 23:00:00', 'Asia/Kolkata'));
        GatePass::expireStale();
        $this->assertSame('pending', $old->fresh()->status);

        Carbon::setTestNow(Carbon::parse('2026-12-29 09:30:00', 'Asia/Kolkata'));
        GatePass::expireStale();

        $old->refresh();
        $this->assertSame('rejected', $old->status);
        $this->assertStringContainsString('Closed automatically', $old->decision_note);
    }

    public function test_late_approval_says_out_stays_closed(): void
    {
        $admin = $this->makeUser('hr-admin', $this->org['company']);
        $employee = $this->makeEmployee($this->org, 'LATE1');
        $pending = $this->pass($employee, ['status' => 'pending', 'out_time' => '09:30:00', 'expires_at' => '2026-12-28 10:30:00']);

        $this->actingAsScoped($admin)
            ->post(route('gate-passes.approve', $pending))
            ->assertSessionHas('error')
            ->assertSessionMissing('success');
    }

    public function test_a_terminal_that_does_not_answer_does_not_stop_approval_or_expiry(): void
    {
        $this->mock(FaceAccess::class, function ($mock): void {
            $mock->shouldReceive('syncNow')->andThrow(new RuntimeException('The office link to the face terminal is not running.'));
            $mock->shouldReceive('refreshShiftDoor')->andThrow(new RuntimeException('The office link to the face terminal is not running.'));
            $mock->shouldReceive('sync')->andThrow(new RuntimeException('The office link to the face terminal is not running.'));
        });
        $admin = $this->makeUser('hr-admin', $this->org['company']);
        $employee = $this->makeEmployee($this->org, 'OFF1');
        $pending = $this->pass($employee, ['status' => 'pending', 'out_time' => '11:00:00', 'expires_at' => '2026-12-28 12:00:00']);

        app(GatePassService::class)->approve($pending, $admin);
        $this->assertSame('approved', $pending->fresh()->status);

        Carbon::setTestNow(Carbon::parse('2026-12-28 12:01:00', 'Asia/Kolkata'));
        $this->assertSame(1, GatePass::expireStale());
        $this->assertSame('expired', $pending->fresh()->status);
    }

    public function test_a_block_made_on_the_terminal_while_open_stays_closed(): void
    {
        $employee = $this->insideAndLocked('MAN1');
        $employee->update(['out_door_closed' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-28 17:55:00', 'Asia/Kolkata'));

        $employee = $this->readBack($employee, 'blackList');
        $this->assertTrue($employee->out_door_forced);
        $this->assertTrue($this->readBack($employee, 'blackList')->out_door_forced);

        $this->assertFalse($this->readBack($employee, 'normal')->out_door_forced);
    }
}
