<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\CompanySetting;
use App\Models\Role;
use App\Services\Devices\FaceAccess;
use App\Services\Employees\InactivePunchBlocker;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class InactivePunchBlockTest extends TestCase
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

    public function test_only_super_admin_and_hr_admin_can_open_settings(): void
    {
        $org = $this->makeCompany('ST1');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $admin = $this->makeUser('super-admin', $org['company']);
        $manager = $this->makeUser('manager', $org['company']);

        $this->actingAsScoped($hr)->get(route('settings.edit'))->assertOk()->assertSee('Auto-block without in / out');
        $this->actingAsScoped($admin)->get(route('settings.edit'))->assertOk();
        $this->actingAsScoped($manager)->get(route('settings.edit'))->assertForbidden();

        $this->actingAsScoped($manager)
            ->get(route('more'))
            ->assertOk()
            ->assertDontSee('Settings', false);
    }

    public function test_idle_employee_is_blocked_but_admin_is_not(): void
    {
        $org = $this->makeCompany('ST2');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $worker = $this->makeEmployee($org, 'WK1');
        $worker->update([
            'role_id' => Role::query()->where('slug', 'manager')->value('id'),
            'joining_date' => now()->subDays(20)->toDateString(),
        ]);
        $protected = $this->makeEmployee($org, 'ADM1');
        $protected->update([
            'role_id' => Role::query()->where('slug', 'hr-admin')->value('id'),
            'user_id' => $hr->id,
            'joining_date' => now()->subDays(20)->toDateString(),
        ]);
        $fresh = $this->makeEmployee($org, 'NEW1');
        $fresh->update(['joining_date' => now()->toDateString()]);

        AttendancePunch::query()->create([
            'employee_id' => $fresh->id,
            'punched_at' => now()->subHours(2),
            'direction' => 'in',
            'external_key' => 'st2-fresh',
        ]);

        $this->actingAsScoped($hr)
            ->put(route('settings.update'), [
                'block_inactive_enabled' => '1',
                'block_inactive_days' => 3,
                'out_inactive_minutes' => 10,
            ])
            ->assertRedirect(route('settings.edit'));

        $this->assertTrue($worker->fresh()->in_suspended);
        $this->assertFalse($worker->fresh()->is_blocked);
        $this->assertFalse($protected->fresh()->in_suspended);
        $this->assertFalse($fresh->fresh()->in_suspended);
    }

    public function test_recent_in_out_keeps_employee_active(): void
    {
        $org = $this->makeCompany('ST3');
        $employee = $this->makeEmployee($org, 'WK2');
        $employee->update(['joining_date' => now()->subDays(30)->toDateString()]);
        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'punched_at' => now()->subDay(),
            'direction' => 'out',
            'external_key' => 'st3-out',
        ]);

        CompanySetting::forCompany($org['company']->id)->update([
            'block_inactive_enabled' => true,
            'block_inactive_days' => 3,
        ]);

        $this->assertSame(0, app(InactivePunchBlocker::class)->apply($org['company']->id));
        $this->assertFalse($employee->fresh()->in_suspended);
    }

    public function test_two_calendar_days_include_today(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:15:00', 'Asia/Kolkata'));
        Cache::flush();

        $org = $this->makeCompany('ST4');
        CompanySetting::forCompany($org['company']->id)->update([
            'block_inactive_enabled' => true,
            'block_inactive_days' => 2,
        ]);

        $twoDays = $this->makeEmployee($org, 'OLD');
        $twoDays->update(['joining_date' => '2026-01-01']);
        AttendancePunch::query()->create([
            'employee_id' => $twoDays->id,
            'punched_at' => '2026-11-15 18:00:00',
            'direction' => 'out',
            'external_key' => 'st4-old',
        ]);

        $oneDay = $this->makeEmployee($org, 'MID');
        $oneDay->update(['joining_date' => '2026-01-01']);
        AttendancePunch::query()->create([
            'employee_id' => $oneDay->id,
            'punched_at' => '2026-11-17 09:00:00',
            'direction' => 'in',
            'external_key' => 'st4-mid',
        ]);

        $joined = $this->makeEmployee($org, 'JOIN');
        $joined->update(['joining_date' => '2026-11-16']);

        $joinedYesterday = $this->makeEmployee($org, 'NEW2');
        $joinedYesterday->update(['joining_date' => '2026-11-17']);

        $manual = $this->makeEmployee($org, 'MAN');
        $manual->update(['joining_date' => '2026-01-01']);
        AttendanceDay::query()->create([
            'employee_id' => $manual->id,
            'work_date' => '2026-11-17',
            'punch_in' => '09:00:00',
            'punch_out' => '18:00:00',
            'status' => 'present',
            'source' => 'manual',
        ]);

        $this->artisan('employees:block-inactive')->assertSuccessful();

        $this->assertTrue($twoDays->fresh()->in_suspended);
        $this->assertFalse($twoDays->fresh()->is_blocked);
        $this->assertFalse($oneDay->fresh()->in_suspended);
        $this->assertTrue($joined->fresh()->in_suspended);
        $this->assertFalse($joinedYesterday->fresh()->in_suspended);
        $this->assertFalse($manual->fresh()->in_suspended);

        $this->artisan('employees:block-inactive')
            ->expectsOutputToContain('Already checked today.')
            ->assertSuccessful();

        Carbon::setTestNow();
    }

    public function test_five_calendar_dates_across_new_year_protect_either_direction_and_never_change_out(): void
    {
        Carbon::setTestNow('2027-01-02 12:00:00');
        Cache::flush();
        $org = $this->makeCompany('JAN');
        CompanySetting::forCompany($org['company']->id)->update([
            'block_inactive_enabled' => true,
            'block_inactive_days' => 5,
        ]);

        $people = [];
        foreach (['in', 'out'] as $direction) {
            $active = $this->makeEmployee($org, 'A'.$direction);
            $active->update(['joining_date' => '2026-01-01', 'out_door_closed' => false]);
            AttendancePunch::query()->create([
                'employee_id' => $active->id,
                'punched_at' => '2026-12-29 00:00:00',
                'direction' => $direction,
                'external_key' => 'jan-'.$direction,
            ]);
            $people[] = $active;
        }

        $manual = $this->makeEmployee($org, 'MOUT');
        $manual->update(['joining_date' => '2026-01-01', 'out_door_closed' => false]);
        AttendanceDay::query()->create([
            'employee_id' => $manual->id,
            'work_date' => '2027-01-02',
            'punch_out' => '09:00:00',
            'status' => 'present',
            'source' => 'manual',
        ]);
        $people[] = $manual;
        $idle = $this->makeEmployee($org, 'IDLE');
        $idle->update(['joining_date' => '2026-01-01', 'out_door_closed' => false]);
        AttendancePunch::query()->create([
            'employee_id' => $idle->id,
            'punched_at' => '2026-12-28 23:59:59',
            'direction' => 'out',
            'external_key' => 'jan-old',
        ]);

        $this->artisan('employees:block-inactive')->assertSuccessful();
        foreach ($people as $person) {
            $this->assertFalse($person->refresh()->in_suspended);
            $this->assertFalse($person->out_door_closed);
        }
        $this->assertTrue($idle->refresh()->in_suspended);
        $this->assertFalse($idle->out_door_closed);
        $this->assertFalse($idle->is_blocked);
    }

    public function test_reopen_or_out_received_during_device_sync_prevents_stale_suspension(): void
    {
        $org = $this->makeCompany('RACE');
        CompanySetting::forCompany($org['company']->id)->update([
            'block_inactive_enabled' => true,
            'block_inactive_days' => 5,
        ]);
        $people = [];
        foreach (['A', 'B', 'C'] as $code) {
            $people[$code] = $this->makeEmployee($org, $code);
            $people[$code]->update(['first_name' => $code, 'joining_date' => today()->subDays(10)]);
        }

        $this->mock(FaceAccess::class, function ($mock) use ($people): void {
            $mock->shouldReceive('syncIn')->once()->andReturnUsing(function () use ($people): void {
                $people['B']->update(['in_opened_at' => now()]);
                AttendancePunch::query()->create([
                    'employee_id' => $people['C']->id,
                    'punched_at' => now(),
                    'direction' => 'out',
                    'external_key' => 'during-sync',
                ]);
            });
        });

        $this->assertSame(1, app(InactivePunchBlocker::class)->apply($org['company']->id));
        $this->assertTrue($people['A']->refresh()->in_suspended);
        $this->assertFalse($people['B']->refresh()->in_suspended);
        $this->assertNotNull($people['B']->in_opened_at);
        $this->assertFalse($people['C']->refresh()->in_suspended);
    }

    public function test_command_blocks_nobody_when_the_rule_is_off(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 11:00:00', 'Asia/Kolkata'));
        Cache::flush();

        $org = $this->makeCompany('ST5');
        CompanySetting::forCompany($org['company']->id)->update([
            'block_inactive_enabled' => false,
            'block_inactive_days' => 2,
        ]);
        $worker = $this->makeEmployee($org, 'OFF1');
        $worker->update(['joining_date' => '2026-01-01']);

        $this->artisan('employees:block-inactive')->assertSuccessful();
        $this->assertFalse($worker->fresh()->in_suspended);

        Carbon::setTestNow();
    }

    public function test_an_employee_day_count_overrides_the_company_count(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:15:00', 'Asia/Kolkata'));
        Cache::flush();

        $org = $this->makeCompany('ST6');
        CompanySetting::forCompany($org['company']->id)->update([
            'block_inactive_enabled' => true,
            'block_inactive_days' => 10,
        ]);

        $own = $this->makeEmployee($org, 'OWN');
        $own->update([
            'joining_date' => '2026-01-01',
            'block_inactive_days' => 2,
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $own->id,
            'punched_at' => '2026-11-15 18:00:00',
            'direction' => 'out',
            'external_key' => 'st6-own',
        ]);

        $company = $this->makeEmployee($org, 'CO');
        $company->update(['joining_date' => '2026-01-01']);
        AttendancePunch::query()->create([
            'employee_id' => $company->id,
            'punched_at' => '2026-11-15 18:00:00',
            'direction' => 'out',
            'external_key' => 'st6-co',
        ]);

        $this->artisan('employees:block-inactive')->assertSuccessful();

        $this->assertTrue($own->fresh()->in_suspended);
        $this->assertFalse($own->fresh()->is_blocked);
        $this->assertFalse($company->fresh()->in_suspended);

        Carbon::setTestNow();
    }

    public function test_suspend_and_out_door_switches_do_not_use_the_blocked_flag(): void
    {
        $org = $this->makeCompany('ST7');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $worker = $this->makeEmployee($org, 'SW1');

        // Default open employee renders IN & OUT toggles CHECKED (On = working) with data-invert="1".
        $openPage = $this->actingAsScoped($hr)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('IN Door (On = Open, Off = Suspended)', false)
            ->assertSee('OUT Door (On = Open, Off = Closed)', false)
            ->assertSee('IN Open')
            ->assertSee('OUT Open');
        $htmlOpen = $openPage->getContent();
        $this->assertMatchesRegularExpression('/data-field="in_suspended"[^>]*data-invert="1"[^>]*checked/i', $htmlOpen);
        $this->assertMatchesRegularExpression('/data-field="out_door_closed"[^>]*data-invert="1"[^>]*checked/i', $htmlOpen);

        $this->actingAsScoped($hr)
            ->patchJson(route('employees.suspended', $worker), ['in_suspended' => 1])
            ->assertOk()
            ->assertJson(['in_suspended' => true]);

        $this->actingAsScoped($hr)
            ->patchJson(route('employees.out-door', $worker), ['out_door_closed' => 1])
            ->assertOk()
            ->assertJson(['out_door_closed' => true]);

        // Suspended / closed employee renders IN & OUT toggles UNCHECKED (Off = not working).
        $closedPage = $this->actingAsScoped($hr)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('IN Suspended')
            ->assertSee('OUT Closed');
        $htmlClosed = $closedPage->getContent();
        $this->assertDoesNotMatchRegularExpression('/data-field="in_suspended"[^>]*checked/i', $htmlClosed);
        $this->assertDoesNotMatchRegularExpression('/data-field="out_door_closed"[^>]*checked/i', $htmlClosed);

        $worker->refresh();
        $this->assertTrue($worker->in_suspended);
        $this->assertTrue($worker->out_door_closed);
        $this->assertFalse($worker->is_blocked);

        $worker->update(['out_door_forced' => true]);
        $this->assertFalse(app(FaceAccess::class)->allowsFace($worker->fresh(), now()));

        $worker->update(['out_door_forced' => false]);
        $this->assertTrue(app(FaceAccess::class)->allowsFace($worker->fresh(), now()));

        // Read-only viewer sees green "b ok" badges when open and red "b er" badges when closed/suspended.
        $viewer = $this->makeUser('employee', $org['company']);
        $worker->update(['user_id' => $viewer->id, 'in_suspended' => false, 'out_door_closed' => false]);
        $this->actingAsScoped($viewer)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('<span class="b ok">IN Open</span>', false)
            ->assertSee('<span class="b ok">OUT Open</span>', false);

        $worker->update(['in_suspended' => true, 'out_door_closed' => true]);
        $this->actingAsScoped($viewer)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('<span class="b er">IN Suspended</span>', false)
            ->assertSee('<span class="b er">OUT Closed</span>', false);
    }

    public function test_door_block_lists_turn_the_matching_switches_on(): void
    {
        $org = $this->makeCompany('ST8');
        $blocked = $this->makeEmployee($org, 'BLK1');
        $open = $this->makeEmployee($org, 'OPN1');

        $changed = app(FaceAccess::class)->matchSwitches((int) $org['company']->id, [
            'BLK1' => 'blackList',
            'OPN1' => 'normal',
        ], 'in');

        $this->assertSame(1, $changed);
        $this->assertTrue($blocked->fresh()->in_suspended);
        $this->assertFalse($open->fresh()->in_suspended);

        app(FaceAccess::class)->matchSwitches((int) $org['company']->id, [
            'BLK1' => 'blackList',
            'OPN1' => 'normal',
        ], 'out');

        $this->assertTrue($blocked->fresh()->out_door_closed);
        $this->assertTrue($blocked->fresh()->out_door_forced);
        $this->assertFalse($open->fresh()->out_door_closed);
    }

    public function test_door_switches_can_be_changed_for_many_people_at_once(): void
    {
        $org = $this->makeCompany('ST9');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $first = $this->makeEmployee($org, 'BK1');
        $second = $this->makeEmployee($org, 'BK2');

        $this->actingAsScoped($hr)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('OUT Close')
            ->assertSee('Everyone in this filter');

        $this->actingAsScoped($hr)
            ->postJson(route('employees.doors'), [
                'field' => 'out_door_closed',
                'value' => 1,
                'ids' => [$first->id, $second->id],
            ])
            ->assertOk()
            ->assertJsonPath('updated', 2);

        $this->assertTrue($first->fresh()->out_door_closed);
        $this->assertTrue($first->fresh()->out_door_forced);
        $this->assertTrue($second->fresh()->out_door_closed);
        $this->assertFalse($first->fresh()->is_blocked);

        $this->actingAsScoped($hr)
            ->postJson(route('employees.doors'), [
                'preview' => 1,
                'field' => 'in_suspended',
                'value' => 1,
                'q' => 'BK1',
            ])
            ->assertOk()
            ->assertJsonPath('ids', [$first->id]);
    }

    public function test_bulk_out_open_writes_the_terminal_in_the_same_request(): void
    {
        $org = $this->makeCompany('ST9B');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $person = $this->makeEmployee($org, 'BK9');
        $person->update(['out_door_closed' => true, 'out_door_forced' => true]);

        $this->mock(FaceAccess::class, function ($mock) use ($person): void {
            $mock->shouldReceive('forgetDoorState')->once();
            $mock->shouldReceive('syncNow')->once()->withArgs(
                fn ($employee, $at = null, $trigger = null) => (int) $employee->id === (int) $person->id && $trigger === 'realtime'
            );
            $mock->shouldReceive('syncIn')->never();
            $mock->shouldReceive('queueDoor')->never();
        });

        $this->actingAsScoped($hr)
            ->postJson(route('employees.doors'), [
                'field' => 'out_door_closed',
                'value' => 0,
                'ids' => [$person->id],
            ])
            ->assertOk()
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('rows.0.out_door_closed', false);

        $this->assertFalse($person->fresh()->out_door_closed);
        $this->assertFalse($person->fresh()->out_door_forced);
    }

    public function test_a_list_can_show_more_than_twelve_rows_or_every_row(): void
    {
        $org = $this->makeCompany('ST11');
        $hr = $this->makeUser('hr-admin', $org['company']);
        foreach (range(1, 13) as $number) {
            $this->makeEmployee($org, 'PG'.str_pad((string) $number, 2, '0', STR_PAD_LEFT));
        }

        $this->actingAsScoped($hr)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('Per page')
            ->assertSee('value="96"', false)
            ->assertSee('PG01')
            ->assertDontSee('PG13');

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['per_page' => 'all']))
            ->assertOk()
            ->assertSee('PG01')
            ->assertSee('PG13');

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['per_page' => '7']))
            ->assertOk()
            ->assertSee('PG01')
            ->assertDontSee('PG13');
    }

    public function test_turning_suspend_off_counts_empty_days_from_that_moment(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-04 09:55:00', 'Asia/Kolkata'));
        Cache::flush();

        $org = $this->makeCompany('ST12');
        $hr = $this->makeUser('hr-admin', $org['company']);
        CompanySetting::forCompany($org['company']->id)->update([
            'block_inactive_enabled' => true,
            'block_inactive_days' => 7,
        ]);

        $opened = $this->makeEmployee($org, 'OPN7');
        $opened->update([
            'joining_date' => '2026-01-01',
            'in_suspended' => true,
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $opened->id,
            'punched_at' => '2026-11-01 09:00:00',
            'direction' => 'in',
            'external_key' => 'st12-old',
        ]);

        $punched = $this->makeEmployee($org, 'NEW7');
        $punched->update([
            'joining_date' => '2026-01-01',
            'in_suspended' => true,
        ]);
        AttendancePunch::query()->create([
            'employee_id' => $punched->id,
            'punched_at' => '2026-11-01 09:00:00',
            'direction' => 'in',
            'external_key' => 'st12-new-old',
        ]);

        $this->actingAsScoped($hr)
            ->patchJson(route('employees.suspended', $opened), ['in_suspended' => 0])
            ->assertOk()
            ->assertJson(['in_suspended' => false]);

        $this->actingAsScoped($hr)
            ->postJson(route('employees.doors'), [
                'field' => 'in_suspended',
                'value' => 0,
                'ids' => [$punched->id],
            ])
            ->assertOk();

        $opened->refresh();
        $punched->refresh();
        $this->assertFalse($opened->in_suspended);
        $this->assertNotNull($opened->in_opened_at);
        $this->assertNotNull($punched->in_opened_at);
        $this->assertSame(0, app(InactivePunchBlocker::class)->idleDays($opened));

        $opened->update(['in_suspended' => true]);
        app(FaceAccess::class)->matchSwitches((int) $org['company']->id, [
            'OPN7' => 'blackList',
            'NEW7' => 'blackList',
        ], 'in');
        $this->assertFalse($opened->fresh()->in_suspended);
        $this->assertFalse($punched->fresh()->in_suspended);
        $this->assertNotNull($opened->fresh()->in_opened_at);

        $this->assertSame(0, app(InactivePunchBlocker::class)->apply($org['company']->id));
        $this->assertFalse($opened->fresh()->in_suspended);
        $this->assertFalse($punched->fresh()->in_suspended);

        AttendancePunch::query()->create([
            'employee_id' => $punched->id,
            'punched_at' => '2026-12-08 09:00:00',
            'direction' => 'in',
            'external_key' => 'st12-later',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'Asia/Kolkata'));
        $opened->update(['in_suspended' => true]);
        app(FaceAccess::class)->matchSwitches((int) $org['company']->id, [
            'OPN7' => 'blackList',
        ], 'in');
        $this->assertFalse($opened->fresh()->in_suspended);
        $this->assertSame(0, app(InactivePunchBlocker::class)->apply($org['company']->id));
        $this->assertFalse($opened->fresh()->in_suspended);

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'Asia/Kolkata'));
        $this->assertSame(1, app(InactivePunchBlocker::class)->apply($org['company']->id));
        $this->assertTrue($opened->fresh()->in_suspended);
        $this->assertNull($opened->fresh()->in_opened_at);
        $this->assertFalse($punched->fresh()->in_suspended);

        app(FaceAccess::class)->matchSwitches((int) $org['company']->id, [
            'OPN7' => 'blackList',
            'NEW7' => 'blackList',
        ], 'in');
        $this->assertTrue($opened->fresh()->in_suspended);
        $this->assertFalse($punched->fresh()->in_suspended);

        Carbon::setTestNow();
    }
}
