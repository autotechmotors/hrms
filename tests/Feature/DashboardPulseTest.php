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

    public function test_home_shows_today_and_the_week_for_people_in_scope(): void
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

        $this->actingAsScoped($this->makeUser('hr-admin', $org['company']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Today')
            ->assertSee('Last 7 days')
            ->assertSee('Seven-day numbers')
            ->assertSee('Present today')
            ->assertSee('Night')
            ->assertSee('Leave &amp; Gate Pass Analysis', false)
            ->assertSee('Workforce by Role');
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

        // Even if URL tries ?scope=assigned, user with 0 assigned people must see ONLY self and NO toggle buttons.
        $this->actingAsScoped($workerUser->fresh())
            ->get(route('dashboard', ['scope' => 'assigned']))
            ->assertOk()
            ->assertSee('Self View')
            ->assertSee('My Daily Attendance Log')
            ->assertDontSee('id="dashScopeSwitch"', false)
            ->assertDontSee('Assign Employees');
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
        $this->actingAsScoped($managerUser->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('id="dashScopeSwitch"', false)
            ->assertSee('Assign Employees (2)')
            ->assertSee('data-scope="assigned"', false)
            ->assertSee('SUB1')
            ->assertSee('SUB2')
            ->assertSee('Bonding')
            ->assertDontSee('OUT1');

        // AJAX partial switch to Self shows strictly Manager's personal view & daily log.
        $this->actingAsScoped($managerUser->fresh())
            ->get(route('dashboard', ['scope' => 'self', 'partial' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('data-scope="self"', false)
            ->assertSee('Self View · MGR1')
            ->assertSee('My Daily Attendance Log')
            ->assertDontSee('SUB1');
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
            ->assertSee('Blocked')
            ->assertSee('<b>2</b>', false);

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
            ->assertDontSee('SHUT1')
            ->assertSee('OPEN1');

        $this->assertStringNotContainsString('>Blocked<', $page->getContent());

        $today = collect($page->viewData('pulse')['today'])->keyBy('key');
        $this->assertSame(1, (int) $today['present']['total']);
        $this->assertSame(0, (int) $today['absent']['total']);
    }
}
