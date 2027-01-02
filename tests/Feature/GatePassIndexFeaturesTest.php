<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\GatePass;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class GatePassIndexFeaturesTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Carbon::setTestNow(Carbon::parse('2026-11-18 14:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_index_defaults_to_current_date_supports_date_range_and_kind_hour_filters(): void
    {
        $org = $this->makeCompany('GPF1');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $emp = $this->makeEmployee($org, 'GPF01');

        $todayPass = GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-TODAY-01',
            'employee_id' => $emp->id,
            'created_by' => $hr->id,
            'date' => '2026-11-18',
            'out_time' => '15:00:00',
            'duration_minutes' => 60,
            'is_early_leave' => false,
            'work_type' => GatePass::WORK_PERSONAL,
            'no_cutoff' => false,
            'reason' => 'Bank visit today',
            'status' => GatePass::STATUS_APPROVED,
            'decided_by' => $hr->id,
            'decided_at' => now(),
            'expires_at' => now()->copy()->addHours(2),
        ]);

        $yesterdayPass = GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-YEST-02',
            'employee_id' => $emp->id,
            'created_by' => $hr->id,
            'date' => '2026-11-17',
            'out_time' => '16:00:00',
            'duration_minutes' => 120,
            'is_early_leave' => true,
            'work_type' => GatePass::WORK_PERSONAL,
            'no_cutoff' => false,
            'reason' => 'Early yesterday',
            'status' => GatePass::STATUS_APPROVED,
            'decided_by' => $hr->id,
            'decided_at' => now()->subDay(),
            'expires_at' => now()->subDay()->setTime(23, 59),
        ]);

        // 1) Default visit shows ONLY current date passes (today), hiding yesterday's pass for speed.
        $this->actingAsScoped($hr)
            ->get(route('gate-passes.index'))
            ->assertOk()
            ->assertSee($todayPass->number)
            ->assertDontSee($yesterdayPass->number)
            ->assertSee('All gate passes')
            ->assertSee('My gate passes');

        // 2) Choosing two-day date range shows both passes.
        $this->actingAsScoped($hr)
            ->get(route('gate-passes.index', [
                'starts_on' => '2026-11-17',
                'ends_on' => '2026-11-18',
            ]))
            ->assertOk()
            ->assertSee($todayPass->number)
            ->assertSee($yesterdayPass->number);

        // 3) Filtering by Early Leave returns only yesterday's early pass; duration_filter=31-60 returns 60-min return pass.
        $this->actingAsScoped($hr)
            ->get(route('gate-passes.index', [
                'starts_on' => '2026-11-17',
                'ends_on' => '2026-11-18',
                'leave_kind' => 'early',
            ]))
            ->assertOk()
            ->assertSee($yesterdayPass->number)
            ->assertDontSee($todayPass->number);

        $this->actingAsScoped($hr)
            ->get(route('gate-passes.index', [
                'starts_on' => '2026-11-17',
                'ends_on' => '2026-11-18',
                'duration_filter' => '31-60',
            ]))
            ->assertOk()
            ->assertSee($todayPass->number)
            ->assertDontSee($yesterdayPass->number);
    }

    public function test_my_gate_passes_toggle_and_parent_child_only_scoping(): void
    {
        $org = $this->makeCompany('GPS');
        $head = $this->makeEmployee($org, 'HD01');
        $mgr1 = $this->makeEmployee($org, 'MG01', $head->id);
        $child1 = $this->makeEmployee($org, 'CH01', $mgr1->id);
        $mgr2 = $this->makeEmployee($org, 'MG02', $head->id);
        $child2 = $this->makeEmployee($org, 'CH02', $mgr2->id);

        $mgr1User = $this->makeUser('manager', $org['company']);
        $mgr1->update(['user_id' => $mgr1User->id]);
        $mgr1User = $mgr1User->fresh(['employee', 'roles']);

        $child1User = $this->makeUser('employee', $org['company']);
        $child1->update(['user_id' => $child1User->id]);

        $makePass = fn ($emp, string $num) => GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => $num,
            'employee_id' => $emp->id,
            'created_by' => $mgr1User->id,
            'date' => '2026-11-18',
            'out_time' => '15:00:00',
            'duration_minutes' => 60,
            'work_type' => GatePass::WORK_PERSONAL,
            'reason' => 'Scope check',
            'status' => GatePass::STATUS_APPROVED,
            'expires_at' => now()->copy()->addHours(2),
        ]);

        $pMgr1 = $makePass($mgr1, 'GP-MGR1');
        $pChild1 = $makePass($child1, 'GP-CHD1');
        $pChild2 = $makePass($child2, 'GP-CHD2');

        // 1) Parent (mgr1) sees ONLY self + direct child (child1), NEVER sibling's branch (child2).
        $this->actingAsScoped($mgr1User)
            ->get(route('gate-passes.index'))
            ->assertOk()
            ->assertSee($pMgr1->number)
            ->assertSee($pChild1->number)
            ->assertDontSee($pChild2->number);

        $this->actingAsScoped($mgr1User)
            ->get(route('gate-passes.show', $pChild2))
            ->assertNotFound();

        // 2) Create page for parent only allows self + child1, blocks child2.
        $this->actingAsScoped($mgr1User)
            ->get(route('gate-passes.create'))
            ->assertOk()
            ->assertSee($mgr1->employee_code)
            ->assertSee($child1->employee_code)
            ->assertDontSee($child2->employee_code);

        // 3) My gate passes filter shows strictly own pass (`scope=mine`), hiding child1.
        $this->actingAsScoped($mgr1User)
            ->get(route('gate-passes.index', ['scope' => 'mine']))
            ->assertOk()
            ->assertSee($pMgr1->number)
            ->assertDontSee($pChild1->number);

        // 4) Leaf employee sees only own pass (no "All gate passes" toggle).
        $this->actingAsScoped($child1User->fresh())
            ->get(route('gate-passes.index'))
            ->assertOk()
            ->assertSee($pChild1->number)
            ->assertDontSee($pMgr1->number)
            ->assertDontSee('All gate passes');
    }

    public function test_bulk_cutoff_and_no_cutoff_by_ids_and_filtered_select_all_and_mobile_append(): void
    {
        $org = $this->makeCompany('GPB');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $empA = $this->makeEmployee($org, 'BKA1');
        $empB = $this->makeEmployee($org, 'BKB1');

        AttendanceDay::query()->create([
            'employee_id' => $empA->id,
            'work_date' => '2026-11-18',
            'punch_in' => '09:00:00',
            'punch_out' => '18:00:00',
            'status' => 'present',
            'source' => 'manual',
        ]);

        $earlyPersonal = GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-EARLY-1',
            'employee_id' => $empA->id,
            'created_by' => $hr->id,
            'date' => '2026-11-18',
            'out_time' => '16:00:00',
            'duration_minutes' => 120,
            'is_early_leave' => true,
            'work_type' => GatePass::WORK_PERSONAL,
            'no_cutoff' => false,
            'reason' => 'Early personal leave',
            'status' => GatePass::STATUS_APPROVED,
            'decided_by' => $hr->id,
            'decided_at' => now(),
            'expires_at' => now()->copy()->endOfDay(),
            'out_at' => Carbon::parse('2026-11-18 16:00:00', 'Asia/Kolkata'),
            'in_at' => Carbon::parse('2026-11-18 17:00:00', 'Asia/Kolkata'),
        ]);

        $hourPersonal = GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-RET-2',
            'employee_id' => $empB->id,
            'created_by' => $hr->id,
            'date' => '2026-11-18',
            'out_time' => '11:00:00',
            'duration_minutes' => 60,
            'is_early_leave' => false,
            'work_type' => GatePass::WORK_PERSONAL,
            'no_cutoff' => false,
            'reason' => 'One hour errand',
            'status' => GatePass::STATUS_EXPIRED,
            'decided_by' => $hr->id,
            'decided_at' => now(),
            'expires_at' => now()->subHour(),
        ]);

        $officePass = GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-OFF-3',
            'employee_id' => $empA->id,
            'created_by' => $hr->id,
            'date' => '2026-11-18',
            'out_time' => '14:00:00',
            'duration_minutes' => 60,
            'is_early_leave' => false,
            'work_type' => GatePass::WORK_OFFICE,
            'no_cutoff' => false,
            'reason' => 'Client office meeting',
            'status' => GatePass::STATUS_APPROVED,
            'decided_by' => $hr->id,
            'decided_at' => now(),
            'expires_at' => now()->copy()->addHours(2),
        ]);

        // 1) Filtered Select All (leave_kind=early) marks ONLY earlyPersonal as No cutoff.
        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.bulk-cutoff'), [
                'no_cutoff' => 1,
                'select_all' => 1,
                'starts_on' => '2026-11-18',
                'ends_on' => '2026-11-18',
                'leave_kind' => 'early',
            ])
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $this->assertTrue((bool) $earlyPersonal->fresh()->no_cutoff);
        $this->assertFalse((bool) $hourPersonal->fresh()->no_cutoff);
        $this->assertSame(0, (int) AttendanceDay::query()->where('employee_id', $empA->id)->value('minutes_personal'));

        // 2) Explicit multi-ID bulk update sets both earlyPersonal and hourPersonal to Cutoff (0) and skips officePass.
        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.bulk-cutoff'), [
                'no_cutoff' => 0,
                'select_all' => 0,
                'ids' => [$earlyPersonal->id, $hourPersonal->id, $officePass->id],
            ])
            ->assertOk()
            ->assertJsonPath('updated', 2)
            ->assertJsonPath('skipped', 1);

        $this->assertFalse((bool) $earlyPersonal->fresh()->no_cutoff);
        $this->assertFalse((bool) $hourPersonal->fresh()->no_cutoff);

        // Use a supported page size to exercise a real second page.
        for ($i = 0; $i < 10; $i++) {
            $copy = $hourPersonal->replicate();
            $copy->number = 'GP-EXTRA-'.$i;
            $copy->save();
        }
        $params = ['per_page' => 12, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30'];
        $desktop = $this->actingAsScoped($hr)->get(route('gate-passes.index', $params));
        $desktop->assertOk()->assertSee('gp-pgn-desktop')->assertSee('rel="next"', false);
        $this->get(route('gate-passes.index', $params + ['partial' => 1]))
            ->assertOk()->assertDontSee('partial=1', false);

        $chunk = $this->getJson(route('gate-passes.index', $params + [
            'partial' => 1,
            'append' => 1,
            'page' => 2,
        ]))->assertOk()
            ->assertJsonPath('page', 2)
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('total', 13);
        $this->assertSame(1, substr_count($chunk->json('html'), 'data-gp-card='));
        $this->assertStringContainsString('GP-EARLY-1', $chunk->json('html'));
    }
}
