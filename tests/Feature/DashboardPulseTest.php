<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\Department;
use App\Models\EmployeeWorkHour;
use App\Models\GatePass;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class DashboardPulseTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    public function test_super_admin_has_month_to_date_filters_without_a_personal_timer(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('ADMIN');
        $admin = $this->makeUser('super-admin', $org['company']);
        $this->makeEmployee($org, 'OWNER')->update(['user_id' => $admin->id]);
        $this->makeEmployee($org, 'COLLEAGUE');
        $this->travelTo(now()->setDate(2027, 1, 18));

        $this->actingAsScoped($admin->fresh())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('id="dashFrom" value="2027-01-01"', false)
            ->assertSee('id="dashTo" value="2027-01-18"', false)
            ->assertSee('id="dashFilters"', false)
            ->assertSee('id="dashFilterOpen"', false)
            ->assertDontSee('id="dashLivePill"', false)
            ->assertDontSee('data-dash-preset', false);

        $this->getJson(route('dashboard', ['partial' => 1, 'since' => 'stale']))
            ->assertOk()
            ->assertJsonPath('self_timer', null)
            ->assertDontSee('dashLivePill');
    }

    public function test_home_shows_today_and_the_current_month_for_people_in_scope(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('HOME');
        $person = $this->makeEmployee($org, 'ONE');
        $person->update(['is_blocked' => true]);
        EmployeeWorkHour::query()->create([
            'employee_id' => $person->id,
            'uses_department' => false,
            'shift_kind' => 'night',
            'hours_per_day' => 9,
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $person->id,
            'work_date' => today()->toDateString(),
            'status' => 'present',
            'source' => 'device',
        ]);

        $page = $this->actingAsScoped($this->makeUser('hr-admin', $org['company']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Today')
            ->assertDontSee('data-dash-preset', false)
            ->assertSee('id="dashLivePill"', false)
            ->assertSee('Present')
            ->assertSee('Absent')
            ->assertSee('Leave')
            ->assertSee('Gate Pass')
            ->assertSee('Attendance mix')
            ->assertSee('Leave &amp; Gate Pass Analysis', false)
            ->assertSee('Employees by department')
            ->assertSee('Workforce by Role')
            ->assertDontSee('dp-chart-card', false)
            ->assertDontSee('Day and night')
            ->assertDontSee('My Daily Attendance Log')
            ->assertDontSee('Seven-day numbers')
            ->assertDontSee('da-days', false)
            ->assertDontSee('Employees in Scope')
            ->assertDontSee('Recent activity')
            ->assertDontSee('Total employees')
            ->assertDontSee('Range Rate');

        $visibleText = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', strip_tags($page->getContent()));
        $this->assertSame(0, preg_match('/\d+\s*%/', (string) $visibleText));
    }

    public function test_employee_without_assigned_subordinates_sees_only_self_without_scope_buttons(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('SELF');
        $worker = $this->makeEmployee($org, 'WRK1');
        $other = $this->makeEmployee($org, 'OTH1');

        $workerUser = $this->makeUser('employee', $org['company']);
        $worker->forceFill(['user_id' => $workerUser->id])->save();

        AttendanceDay::query()->create([
            'employee_id' => $worker->id,
            'work_date' => today()->toDateString(),
            'status' => 'present',
            'minutes_worked' => 480,
            'source' => 'device',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $other->id,
            'work_date' => today()->toDateString(),
            'status' => 'absent',
            'source' => 'device',
        ]);

        // Even if URL tries ?scope=assigned, user with 0 assigned people sees ONLY Self with 4 KPI cards & no legacy charts.
        $page = $this->actingAsScoped($workerUser->fresh())
            ->get(route('dashboard', ['scope' => 'assigned']))
            ->assertOk()
            ->assertSee('Self View')
            ->assertSee('Present')
            ->assertSee('Absent')
            ->assertSee('Leave')
            ->assertSee('Gate Pass')
            ->assertSee('Attendance mix')
            ->assertSee('Leave &amp; Gate Pass Analysis', false)
            ->assertSee('1 <em class="dp-kpi-den">/ '.today()->day.'</em>', false)
            ->assertDontSee('id="dashScopeSwitch"', false)
            ->assertDontSee('Assign Employees')
            ->assertDontSee('dp-chart-card', false)
            ->assertDontSee('Day and night')
            ->assertDontSee('My Daily Attendance Log')
            ->assertDontSee('Seven-day numbers')
            ->assertDontSee('da-days', false)
            ->assertDontSee('Employees in Scope')
            ->assertDontSee('Recent activity');

        $this->assertSame(0, preg_match('/\d+\s*%/', strip_tags($page->getContent())));
    }

    public function test_manager_with_assigned_employees_defaults_to_assigned_and_toggles_to_self(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('TEAM');
        $secondDept = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Bonding',
            'code' => 'BND',
            'is_active' => true,
        ]);

        $managerRoleId = Role::query()->where('slug', 'manager')->value('id');
        $manager = $this->makeEmployee($org, 'MGR1');
        $sub1 = $this->makeEmployee($org, 'SUB1', $manager->id);
        $sub2 = $this->makeEmployee($org, 'SUB2', $sub1->id); // multi-level indirect subordinate
        $sub2->forceFill(['department_id' => $secondDept->id])->save();
        $outsider = $this->makeEmployee($org, 'OUT1');

        $manager->forceFill(['role_id' => $managerRoleId])->save();
        $managerUser = $this->makeUser('manager', $org['company']);
        $manager->forceFill(['user_id' => $managerUser->id])->save();

        $leaveType = LeaveType::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Casual Leave',
            'code' => 'CL',
            'is_paid' => true,
            'annual_days' => 12,
            'is_active' => true,
        ]);

        // Sub1 is present today, Sub2 has approved leave & gate pass today, Manager is absent today.
        AttendanceDay::query()->create([
            'employee_id' => $sub1->id,
            'work_date' => today()->toDateString(),
            'status' => 'present',
            'source' => 'device',
        ]);
        LeaveRequest::query()->create([
            'employee_id' => $sub2->id,
            'leave_type_id' => $leaveType->id,
            'starts_on' => today()->toDateString(),
            'ends_on' => today()->toDateString(),
            'days' => 1,
            'reason' => 'Personal',
            'status' => 'approved',
        ]);
        GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-900',
            'employee_id' => $sub2->id,
            'created_by' => $managerUser->id,
            'date' => today()->toDateString(),
            'out_time' => '11:00',
            'duration_minutes' => 60,
            'work_type' => GatePass::WORK_PERSONAL,
            'reason' => 'Bank visit',
            'status' => GatePass::STATUS_APPROVED,
            'expires_at' => now()->addHours(2),
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $manager->id,
            'work_date' => today()->toDateString(),
            'status' => 'absent',
            'source' => 'device',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $outsider->id,
            'work_date' => today()->toDateString(),
            'status' => 'present',
            'source' => 'device',
        ]);

        // Default view = Assign Employees (2 subordinates: SUB1 + SUB2, NOT MGR1 or OUT1).
        $teamPage = $this->actingAsScoped($managerUser->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('id="dashScopeSwitch"', false)
            ->assertSee('Assign Employees (2)')
            ->assertSee('data-scope="assigned"', false)
            ->assertSee('1 <em class="dp-kpi-den">/ 2</em>', false)
            ->assertSee('Employees by department')
            ->assertSee('Bonding')
            ->assertSee('0/1')
            ->assertSee('1/1')
            ->assertSee('Workforce by Role')
            ->assertDontSee('OUT1')
            ->assertDontSee('dp-chart-card', false)
            ->assertDontSee('Employees in Scope')
            ->assertDontSee('Recent activity');
        $this->getJson(route('dashboard', [
            'partial' => 1,
            'since' => 'stale',
            'department_id' => $secondDept->id,
        ]))->assertOk()
            ->assertSee('Bonding')
            ->assertDontSee('OUT1');
        $this->assertSame(0, preg_match('/\d+\s*%/', strip_tags($teamPage->getContent())));

        // AJAX partial switch to Self shows strictly Manager's personal 4-card + mix/leave-gp view without legacy sections.
        $selfPage = $this->actingAsScoped($managerUser->fresh())
            ->get(route('dashboard', ['scope' => 'self', 'partial' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('data-scope="self"', false)
            ->assertSee('Self View · MGR1')
            ->assertSee('Attendance mix')
            ->assertSee('Leave &amp; Gate Pass Analysis', false)
            ->assertDontSee('My Daily Attendance Log')
            ->assertDontSee('Employees in Scope')
            ->assertDontSee('dp-chart-card', false)
            ->assertDontSee('SUB1');
        $this->assertSame(0, preg_match('/\d+\s*%/', strip_tags($selfPage->getContent())));
    }

    public function test_dashboard_counts_active_people_and_fills_today_absent(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('KPI');
        $present = $this->makeEmployee($org, 'PRE1');
        $absent = $this->makeEmployee($org, 'ABS1');
        $exited = \App\Models\EmploymentStatus::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Left',
            'code' => 'LEFT',
            'is_exit' => true,
            'is_active' => true,
        ]);
        $gone = $this->makeEmployee($org, 'GONE1');
        $gone->forceFill(['employment_status_id' => $exited->id])->save();
        $blocked = $this->makeEmployee($org, 'BLK1');
        $blocked->forceFill(['is_blocked' => true])->save();

        AttendanceDay::query()->create([
            'employee_id' => $present->id,
            'work_date' => today()->toDateString(),
            'status' => 'present',
            'source' => 'device',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $blocked->id,
            'work_date' => today()->toDateString(),
            'status' => 'present',
            'source' => 'device',
        ]);

        $page = $this->actingAsScoped($this->makeUser('hr-admin', $org['company']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('activeEmployees', 2)
            ->assertViewHas('totalEmployees', 4)
            ->assertViewHas('blockedEmployees', 1)
            ->assertViewHas('canSeeBlocked', true)
            ->assertSee('1 <em class="dp-kpi-den">/ 2</em>', false)
            ->assertDontSee('Total employees')
            ->assertDontSee('>Blocked<', false);

        $today = collect($page->viewData('pulse')['today'])->keyBy('key');
        $this->assertSame(1, (int) $today['present']['total']);
        $this->assertSame(1, (int) $today['absent']['total']);
        $this->assertSame('absent', AttendanceDay::query()
            ->where('employee_id', $absent->id)
            ->whereDate('work_date', today())
            ->value('status'));
    }

    public function test_manager_dashboard_leaves_a_blocked_person_out_of_the_counts(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('HIDE');
        $managerRoleId = Role::query()->where('slug', 'manager')->value('id');
        $manager = $this->makeEmployee($org, 'MGRB');
        $open = $this->makeEmployee($org, 'OPEN1', $manager->id);
        $shut = $this->makeEmployee($org, 'SHUT1', $manager->id);
        $shut->forceFill(['is_blocked' => true])->save();
        $manager->forceFill(['role_id' => $managerRoleId])->save();
        $managerUser = $this->makeUser('manager', $org['company']);
        $manager->forceFill(['user_id' => $managerUser->id])->save();

        AttendanceDay::query()->create([
            'employee_id' => $open->id,
            'work_date' => today()->toDateString(),
            'status' => 'present',
            'source' => 'device',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $shut->id,
            'work_date' => today()->toDateString(),
            'status' => 'absent',
            'source' => 'device',
        ]);

        $page = $this->actingAsScoped($managerUser->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('activeEmployees', 1)
            ->assertViewHas('canSeeBlocked', false)
            ->assertSee('1 <em class="dp-kpi-den">/ 1</em>', false)
            ->assertDontSee('SHUT1');

        $this->assertStringNotContainsString('>Blocked<', $page->getContent());

        $today = collect($page->viewData('pulse')['today'])->keyBy('key');
        $this->assertSame(1, (int) $today['present']['total']);
        $this->assertSame(0, (int) $today['absent']['total']);
    }

    public function test_dashboard_only_counts_active_users_and_supports_live_stamp_polling(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('LIVE');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $inactiveOnlyDept = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'InactiveOnly',
            'code' => 'IOD',
            'is_active' => true,
        ]);

        $exitStatus = \App\Models\EmploymentStatus::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Resigned',
            'code' => 'RES',
            'is_exit' => true,
            'is_active' => true,
        ]);

        // 2 active employees (half_day must NOT double-count in Attendance mix donut).
        $act1 = $this->makeEmployee($org, 'ACT1');
        $act2 = $this->makeEmployee($org, 'ACT2');

        // 3 inactive employees: blocked, exited, and deactivated login user.
        $blocked = $this->makeEmployee($org, 'BLK2');
        $blocked->forceFill(['is_blocked' => true])->save();

        $exited = $this->makeEmployee($org, 'EXI2');
        $exited->forceFill([
            'department_id' => $inactiveOnlyDept->id,
            'employment_status_id' => $exitStatus->id,
        ])->save();

        $deactivated = $this->makeEmployee($org, 'DEC2');
        $deactivatedUser = $this->makeUser('employee', $org['company']);
        $deactivatedUser->forceFill(['is_active' => false])->save();
        $deactivated->forceFill(['user_id' => $deactivatedUser->id])->save();

        $todayStr = today()->toDateString();

        // Active #1 is half_day today, Active #2 is absent today.
        AttendanceDay::query()->create([
            'employee_id' => $act1->id,
            'work_date' => $todayStr,
            'status' => 'half_day',
            'source' => 'device',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $act2->id,
            'work_date' => $todayStr,
            'status' => 'absent',
            'source' => 'device',
        ]);

        // Inactive employees have present rows and gate passes that must NOT pollute active metrics.
        foreach ([$blocked, $exited, $deactivated] as $idx => $inactiveEmp) {
            AttendanceDay::query()->create([
                'employee_id' => $inactiveEmp->id,
                'work_date' => $todayStr,
                'status' => 'present',
                'source' => 'device',
            ]);
            GatePass::query()->create([
                'company_id' => $org['company']->id,
                'number' => 'GP-INACT-'.$idx,
                'employee_id' => $inactiveEmp->id,
                'created_by' => $hr->id,
                'date' => $todayStr,
                'out_time' => '10:00',
                'duration_minutes' => 60,
                'work_type' => GatePass::WORK_PERSONAL,
                'reason' => 'Inactive check',
                'status' => GatePass::STATUS_APPROVED,
                'expires_at' => now()->addHours(2),
            ]);
        }

        // Active #1 has 1 approved gate pass today.
        GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-ACT-1',
            'employee_id' => $act1->id,
            'created_by' => $hr->id,
            'date' => $todayStr,
            'out_time' => '11:00',
            'duration_minutes' => 60,
            'work_type' => GatePass::WORK_PERSONAL,
            'reason' => 'Active check',
            'status' => GatePass::STATUS_APPROVED,
            'expires_at' => now()->addHours(2),
        ]);

        $response = $this->actingAsScoped($hr)
            ->get(route('dashboard', ['from' => $todayStr, 'to' => $todayStr]))
            ->assertOk()
            ->assertViewHas('activeEmployees', 2)
            ->assertSee('Organization Overview (2)')
            ->assertSee('1 <em class="dp-kpi-den">/ 2</em>', false)
            ->assertSee('1/2') // Attendance mix donut center & dept row: 1 present / 2 active (half_day not double-counted!)
            ->assertDontSee('InactiveOnly')
            ->assertDontSee('/ 5')
            ->assertDontSee('<b>4</b>', false); // Gate pass count must be 1 (only ACT1), never 4!

        $stamp = (string) $response->viewData('dashStamp');
        $this->assertNotEmpty($stamp);

        // Live poll with same stamp returns unchanged:true without re-rendering HTML.
        $this->actingAsScoped($hr)
            ->getJson(route('dashboard', ['from' => $todayStr, 'to' => $todayStr, 'partial' => 1, 'since' => $stamp]))
            ->assertOk()
            ->assertJson([
                'unchanged' => true,
                'stamp' => $stamp,
            ]);

        // Updating Active #2 attendance invalidates stamp and live poll returns updated HTML with 2 / 2 present.
        AttendanceDay::query()
            ->where('employee_id', $act2->id)
            ->whereDate('work_date', $todayStr)
            ->update(['status' => 'present', 'updated_at' => now()->addSecond()]);

        $livePayload = $this->actingAsScoped($hr)
            ->getJson(route('dashboard', ['from' => $todayStr, 'to' => $todayStr, 'partial' => 1, 'since' => $stamp]))
            ->assertOk()
            ->assertJson(['unchanged' => false])
            ->json();

        $this->assertNotSame($stamp, $livePayload['stamp']);
        $this->assertStringContainsString('2 <em class="dp-kpi-den">/ 2</em>', (string) $livePayload['html']);
        $this->assertStringContainsString('2/2', (string) $livePayload['html']);
    }
}
