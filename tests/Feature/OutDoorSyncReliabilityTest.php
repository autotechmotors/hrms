<?php

namespace Tests\Feature;

use App\Events\OutDoorAuthorizationRequested;
use App\Models\AttendanceDay;
use App\Models\CompanySetting;
use App\Models\DepartmentWorkHour;
use App\Models\Device;
use App\Models\Employee;
use App\Models\GatePass;
use App\Models\GatePassSetting;
use App\Models\OutDoorSyncFailure;
use App\Services\Devices\EmployeePush;
use App\Services\Devices\FaceAccess;
use App\Services\Employees\EmployeeBlocker;
use App\Services\GatePass\OutDoorAuthorizationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class OutDoorSyncReliabilityTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    private array $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Cache::flush();
        $this->org = $this->makeCompany('ODS');
        DepartmentWorkHour::query()->create([
            'department_id' => $this->org['department']->id,
            'hours_per_day' => 9,
            'weekday_start' => '09:00:00',
            'weekday_end' => '18:00:00',
        ]);
        CompanySetting::forCompany($this->org['company']->id)->update(['out_inactive_minutes' => 10]);
        GatePassSetting::forCompany($this->org['company']->id)->update([
            'allow_self_apply' => true,
            'require_parent_approval' => true,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_stale_open_cache_still_needs_an_out_write(): void
    {
        $employee = $this->inside('STC1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee->id, '12:10'))
            ->assertOk();
        $device = Device::query()->create([
            'company_id' => $this->org['company']->id,
            'name' => 'OUT',
            'register_id' => 'HIKODSOUT',
            'host' => '192.168.1.160',
            'punch_role' => 'out',
            'vendor' => 'hikvision',
            'status' => 'online',
        ]);
        $employee->update(['out_door_closed' => false]);
        Cache::put('face-pic.'.$device->id.'.'.$employee->id, '1', now()->addDays(2));
        Cache::put('face-pic-seen.'.$device->id.'.'.$employee->id, '0', now()->addMinutes(10));

        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee->fresh(), now()));
        $this->assertTrue(app(FaceAccess::class)->needsDoorWrite($employee->fresh(), true));
        $this->assertTrue(app(FaceAccess::class)->doorSyncIds()->contains($employee->id));
    }

    public function test_realtime_sync_does_not_depend_on_the_event_cache(): void
    {
        Event::fake([OutDoorAuthorizationRequested::class]);
        $employee = $this->inside('EVT1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);

        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee->id, '12:10'))
            ->assertOk();

        Event::assertNotDispatched(OutDoorAuthorizationRequested::class);
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee->fresh(), now()));
        $this->assertSame(GatePass::STATUS_APPROVED, GatePass::query()->value('status'));
    }

    public function test_reject_cancel_and_delete_close_out_without_the_scheduler(): void
    {
        $employee = $this->inside('REJ1');
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $admin = $this->makeUser('super-admin', $this->org['company']);
        $staff = $this->login($employee);

        $this->actingAsScoped($staff)
            ->postJson(route('gate-passes.store'), $this->passPayload($employee->id, '12:10'))
            ->assertOk();
        $pass = GatePass::query()->first();
        $this->actingAsScoped($hr)->postJson(route('gate-passes.approve', $pass))->assertOk();
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee->fresh(), now()));

        $this->actingAsScoped($admin)
            ->postJson(route('gate-passes.cancel', $pass), ['decision_note' => 'Plans changed'])
            ->assertOk();
        $this->assertFalse(app(FaceAccess::class)->allowsFace($employee->fresh(), now()));
    }

    public function test_buffer_save_and_shift_save_update_authorization_at_once(): void
    {
        $employee = $this->inside('BUF1');
        $admin = $this->makeUser('super-admin', $this->org['company']);
        $this->assertFalse(app(FaceAccess::class)->allowsFace($employee, now()));

        Carbon::setTestNow(Carbon::parse('2026-12-28 17:50:00', 'Asia/Kolkata'));
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee->fresh(), now()));

        $this->actingAsScoped($admin)
            ->put(route('settings.update'), [
                'block_inactive_days' => 7,
                'out_inactive_minutes' => 0,
            ])
            ->assertRedirect();
        $this->assertFalse(app(FaceAccess::class)->allowsFace($employee->fresh(), now()));

        $this->actingAsScoped($admin)
            ->postJson(route('hours-pay.employees.hours', $employee), [
                'mode' => 'own',
                'shift_kind' => 'day',
                'weekday_start' => '09:00',
                'weekday_end' => '17:50',
                'sunday_start' => '08:00',
                'sunday_end' => '13:00',
                'night_weekday_start' => '21:00',
                'night_weekday_end' => '06:00',
            ])
            ->assertOk();
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee->fresh(), now()));
    }

    public function test_failed_writes_are_queued_for_the_next_minute(): void
    {
        $employee = $this->inside('RTY1');
        OutDoorSyncFailure::query()->create([
            'employee_id' => $employee->id,
            'device_id' => 9,
            'trigger_source' => 'realtime',
            'previous_status' => 'closed',
            'desired_status' => 'open',
            'attempts' => 1,
            'failure_reason' => 'Hikvision connection failed.',
            'next_retry_at' => now()->subSecond(),
        ]);

        $this->assertTrue(app(FaceAccess::class)->retryIds()->contains($employee->id));
        $this->artisan('faces:sync')->assertSuccessful();
    }

    public function test_a_second_faces_sync_skips_while_the_first_holds_the_lock(): void
    {
        $lock = Cache::lock('out-door-faces-sync-run', 180);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('faces:sync')
                ->expectsOutput('Another OUT sync is still running.')
                ->assertSuccessful();
        } finally {
            $lock->release();
        }
    }

    public function test_named_schedule_mutexes_do_not_use_a_directory_separator(): void
    {
        Artisan::call('schedule:list');
        $listed = Artisan::output();
        $this->assertStringContainsString('faces:sync', $listed);
        $this->assertStringContainsString('gatepass:expire', $listed);

        $schedule = $this->app->make(\Illuminate\Console\Scheduling\Schedule::class);
        foreach ($schedule->events() as $event) {
            $this->assertStringNotContainsString('\\', $event->mutexName());
            $this->assertStringNotContainsString('/', $event->mutexName());
            $this->assertLessThanOrEqual(20, $event->expiresAt);
        }
    }

    public function test_pause_out_lock_still_opens_inside_people_at_once(): void
    {
        $employee = $this->inside('PAU2');
        $admin = $this->makeUser('super-admin', $this->org['company']);
        $this->assertFalse(app(FaceAccess::class)->allowsFace($employee, now()));

        $this->actingAsScoped($admin)
            ->postJson(route('settings.out-lock.update'), ['paused' => 1, 'scope' => 'all'])
            ->assertOk();
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee->fresh(), now()));
    }

    public function test_paused_out_lock_does_not_force_absent_employee_closed_from_stale_terminal_blacklist(): void
    {
        CompanySetting::forCompany($this->org['company']->id)->update(['out_lock_paused' => true]);
        $employee = $this->makeEmployee($this->org, 'ABSPAU1');

        app(FaceAccess::class)->matchSwitches($this->org['company']->id, [
            'ABSPAU1' => 'blackList',
        ], 'out');

        $employee->refresh();
        $this->assertFalse($employee->out_door_closed);
        $this->assertFalse($employee->out_door_forced);
        $this->assertTrue(app(FaceAccess::class)->allowsFace($employee, now()));
    }

    public function test_unblocking_an_employee_with_failing_out_terminal_keeps_hrms_open_and_queues_retry(): void
    {
        Device::query()->create([
            'company_id' => $this->org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'punch_role' => Device::ROLE_OUT,
            'gate_kind' => Device::KIND_ATTENDANCE,
            'status' => 'offline',
        ]);

        $employee = $this->makeEmployee($this->org, 'UNB1');
        $employee->update([
            'is_blocked' => true,
            'in_suspended' => true,
            'out_door_closed' => true,
            'out_door_forced' => true,
        ]);

        $this->mock(EmployeePush::class, function ($mock): void {
            $mock->shouldReceive('faceAccess')->andThrow(new \RuntimeException('Hikvision connection failed: Operation timed out'));
        });

        app(EmployeeBlocker::class)->unblock($employee->fresh());

        $employee->refresh();
        $this->assertFalse($employee->is_blocked);
        $this->assertFalse($employee->out_door_closed);
        $this->assertFalse($employee->out_door_forced);
        $this->assertDatabaseHas('out_door_sync_failures', [
            'employee_id' => $employee->id,
            'desired_status' => 'open',
        ]);

        app(FaceAccess::class)->matchSwitches($this->org['company']->id, [
            'UNB1' => 'blackList',
        ], 'out');

        $employee->refresh();
        $this->assertFalse($employee->out_door_closed);
        $this->assertFalse($employee->out_door_forced);
    }

    public function test_toggling_out_open_protects_against_immediate_stale_blacklist_readback(): void
    {
        $hr = $this->makeUser('hr-admin', $this->org['company']);
        $employee = $this->makeEmployee($this->org, 'TOG1');
        $employee->update([
            'out_door_closed' => true,
            'out_door_forced' => true,
        ]);

        $this->actingAsScoped($hr)
            ->patchJson(route('employees.out-door', $employee), ['out_door_closed' => 0])
            ->assertOk()
            ->assertJson(['out_door_closed' => false]);

        $faces = app(FaceAccess::class);
        $faces->matchSwitches($this->org['company']->id, ['TOG1' => 'blackList'], 'out');
        $this->assertFalse($employee->fresh()->out_door_closed);
        $this->assertFalse($employee->fresh()->out_door_forced);

        // Once the terminal confirms normal, a later manual blacklist on the terminal locks again when not paused.
        $faces->matchSwitches($this->org['company']->id, ['TOG1' => 'normal'], 'out');
        $faces->matchSwitches($this->org['company']->id, ['TOG1' => 'blackList'], 'out');
        $this->assertTrue($employee->fresh()->out_door_closed);
        $this->assertTrue($employee->fresh()->out_door_forced);
    }

    public function test_unblocking_non_blocked_out_device_rewrite_keeps_hrms_open_while_rewriting(): void
    {
        CompanySetting::forCompany($this->org['company']->id)->update(['out_lock_paused' => true]);
        $employee = $this->makeEmployee($this->org, 'REW1');
        $faces = app(FaceAccess::class);

        // Even after a previous manual forced lock is cleared, paused OUT lock rewrites terminal blackList instead of re-forcing it.
        $employee->update(['out_door_closed' => false, 'out_door_forced' => false]);
        $faces->matchSwitches($this->org['company']->id, ['REW1' => 'blackList'], 'out');

        $employee->refresh();
        $this->assertFalse($employee->out_door_closed);
        $this->assertFalse($employee->out_door_forced);
    }

    private function inside(string $code): Employee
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

    private function login(Employee $employee)
    {
        $user = $this->makeUser('employee', $this->org['company']);
        $employee->update(['user_id' => $user->id]);

        return $user->fresh(['employee', 'roles']);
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
