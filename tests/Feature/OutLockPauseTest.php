<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\CompanySetting;
use App\Services\Devices\FaceAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class OutLockPauseTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    public function test_super_admin_sees_pause_out_lock_and_hr_admin_does_not(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('OL1');
        $admin = $this->makeUser('super-admin', $org['company']);
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($admin)
            ->get(route('settings.edit'))
            ->assertOk()
            ->assertSee('Pause OUT lock')
            ->assertSee('id="stOutLockModal"', false);

        $this->actingAsScoped($hr)
            ->get(route('settings.edit'))
            ->assertOk()
            ->assertDontSee('Pause OUT lock')
            ->assertDontSee('id="stOutLockModal"', false);

        $this->actingAsScoped($hr)
            ->postJson(route('settings.out-lock.update'), [
                'paused' => 0,
                'scope' => 'all',
            ])
            ->assertForbidden();
    }

    public function test_turning_the_pause_off_for_one_employee_leaves_everyone_else_paused(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('OL2');
        $admin = $this->makeUser('super-admin', $org['company']);
        $keep = $this->makeEmployee($org, 'KEEP1');
        $other = $this->makeEmployee($org, 'OPEN1');
        CompanySetting::forCompany($org['company']->id)->update([
            'out_inactive_minutes' => 10,
            'out_lock_paused' => true,
        ]);
        foreach ([$keep, $other] as $person) {
            AttendanceDay::query()->create([
                'employee_id' => $person->id,
                'work_date' => '2026-11-18',
                'punch_in' => '10:30:00',
                'status' => 'present',
                'source' => 'device',
            ]);
        }

        $this->actingAsScoped($admin)
            ->postJson(route('settings.out-lock.update'), [
                'paused' => 0,
                'scope' => 'one',
                'employee_id' => $keep->id,
            ])
            ->assertOk()
            ->assertJsonPath('paused', true)
            ->assertJsonPath('enforced.0.code', 'KEEP1');

        $duringShift = Carbon::parse('2026-11-18 10:39:00', 'Asia/Kolkata');
        $faces = app(FaceAccess::class);
        $this->assertTrue(CompanySetting::forCompany($org['company']->id)->fresh()->out_lock_paused);
        $this->assertTrue($keep->fresh()->out_lock_enforced);
        $this->assertFalse($other->fresh()->out_lock_enforced);
        $this->assertFalse($faces->allowsFace($keep->fresh(), $duringShift));
        $this->assertTrue($faces->allowsFace($other->fresh(), $duringShift));
    }

    public function test_turning_the_pause_off_for_all_employees_restores_the_lock_for_everyone(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('OL3');
        $admin = $this->makeUser('super-admin', $org['company']);
        $first = $this->makeEmployee($org, 'ALL1');
        $second = $this->makeEmployee($org, 'ALL2');
        CompanySetting::forCompany($org['company']->id)->update([
            'out_inactive_minutes' => 10,
            'out_lock_paused' => true,
        ]);
        $first->update(['out_lock_enforced' => true]);
        foreach ([$first, $second] as $person) {
            AttendanceDay::query()->create([
                'employee_id' => $person->id,
                'work_date' => '2026-11-18',
                'punch_in' => '10:30:00',
                'status' => 'present',
                'source' => 'device',
            ]);
        }

        $this->actingAsScoped($admin)
            ->postJson(route('settings.out-lock.update'), [
                'paused' => 0,
                'scope' => 'all',
            ])
            ->assertOk()
            ->assertJsonPath('paused', false)
            ->assertJsonPath('enforced', []);

        $duringShift = Carbon::parse('2026-11-18 10:39:00', 'Asia/Kolkata');
        $faces = app(FaceAccess::class);
        $this->assertFalse($faces->allowsFace($first->fresh(), $duringShift));
        $this->assertFalse($faces->allowsFace($second->fresh(), $duringShift));
        $this->assertFalse($first->fresh()->out_lock_enforced);
    }

    public function test_pausing_all_employees_can_return_the_door_ids_before_the_writes(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('OL5');
        $admin = $this->makeUser('super-admin', $org['company']);
        $inside = $this->makeEmployee($org, 'DEF1');
        AttendanceDay::query()->create([
            'employee_id' => $inside->id,
            'work_date' => '2026-11-18',
            'punch_in' => '10:30:00',
            'status' => 'present',
            'source' => 'device',
        ]);

        $saved = $this->actingAsScoped($admin)
            ->postJson(route('settings.out-lock.update'), [
                'paused' => 1,
                'scope' => 'all',
                'defer' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('paused', true);
        $this->assertContains($inside->id, $saved->json('ids'));

        $this->actingAsScoped($admin)
            ->postJson(route('settings.out-lock.update'), [
                'ids' => [$inside->id],
            ])
            ->assertOk()
            ->assertJsonPath('written', 1);
    }

    public function test_super_admin_can_find_an_employee_by_id_for_the_out_lock_popup(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('OL4');
        $admin = $this->makeUser('super-admin', $org['company']);
        $this->makeEmployee($org, 'FIND9');

        $this->actingAsScoped($admin)
            ->getJson(route('settings.out-lock.employees', ['q' => 'FIND9']))
            ->assertOk()
            ->assertJsonFragment(['text' => 'FIND9 — Test FIND9']);
    }
}
