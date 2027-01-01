<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\AdvanceRecovery;
use App\Models\AttendanceDay;
use App\Models\AttendanceRule;
use App\Models\DepartmentWorkHour;
use App\Models\EmployeeSalary;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalarySheet;
use App\Services\Employees\EmployeeLoginService;
use App\Services\Operations\AdvanceRecoveryService;
use App\Services\Operations\AttendanceCalculator;
use App\Services\Operations\PayDayMath;
use App\Services\Operations\SalarySheetBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class PayrollAdvanceSandwichPermissionsTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_manual_advance_deduction_is_preserved_across_refresh_and_never_double_deducted(): void
    {
        $org = $this->makeCompany('ATS');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);

        $employee = $this->makeEmployee($org, 'ATS001');
        $employee->forceFill(['salary_type' => 'piece', 'joining_date' => '2026-11-01'])->save();

        $advance = Advance::query()->create([
            'employee_id' => $employee->id,
            'title' => 'Medical & Family Advance',
            'amount' => 35000,
            'emi' => 35000,
            'balance' => 35000,
            'starts_on' => '2026-12-01',
            'status' => 'active',
            'created_by' => $hr->id,
            'approved_by' => $accounts->id,
            'approved_at' => now(),
        ]);

        $builder = app(SalarySheetBuilder::class);

        // Generate sheet #1 with manual deduction of 500 (from 35,000 advance) and piece salary 15,000.
        $sheet = $builder->make(
            (int) $org['company']->id,
            (int) $org['department']->id,
            [(int) $employee->id],
            '2026-12-01',
            '2026-12-15',
            $hr->id,
            'First Half Dec',
            [$employee->id => ['amount' => 15000]],
            [$employee->id => 500],
        );

        $line = $sheet->lines()->firstOrFail();
        $this->assertSame(500.0, (float) $line->advance);
        $this->assertSame(14500.0, (float) $line->net);

        // Opening the pending sheet triggers refreshSheet(): manual 500 deduction MUST remain 500.
        $this->actingAsScoped($hr)->get(route('salary-sheets.show', $sheet))->assertOk();
        $line->refresh();
        $this->assertSame(500.0, (float) $line->advance);
        $this->assertSame(14500.0, (float) $line->net);

        // Approve once -> balance becomes 34,500; original amount stays 35,000; single posted recovery of 500.
        $this->actingAsScoped($accounts)->postJson(route('salary-sheets.approve', $sheet))->assertOk();
        $advance->refresh();
        $this->assertSame(35000.0, (float) $advance->amount);
        $this->assertSame(34500.0, (float) $advance->balance);
        $this->assertSame('active', $advance->status);
        $this->assertSame(1, AdvanceRecovery::query()->where('advance_id', $advance->id)->where('status', 'posted')->count());

        // Attempting to approve again or call postSheet idempotently must NEVER deduct 500 a second time.
        $this->actingAsScoped($accounts)->postJson(route('salary-sheets.approve', $sheet))->assertStatus(422);
        app(AdvanceRecoveryService::class)->postSheet($sheet->fresh(), $accounts->id);
        $this->assertSame(34500.0, (float) $advance->fresh()->balance);
        $this->assertSame(1, AdvanceRecovery::query()->where('advance_id', $advance->id)->where('status', 'posted')->count());

        // Next half-month (16..31): edit deduction manually on sheet and verify open-employee preview cannot clobber it.
        $nextRes = $this->actingAsScoped($hr)->postJson(route('salary-sheets.open-employee'), [
            'employee_id' => $employee->id,
            'starts_on' => '2026-12-16',
            'ends_on' => '2026-12-31',
            'piece_amount' => 12000,
            'advance_deduction' => 1000,
        ])->assertOk();

        $nextSheet = SalarySheet::query()->findOrFail((int) $nextRes->json('sheet_id'));
        $nextLine = $nextSheet->lines()->firstOrFail();
        $this->actingAsScoped($hr)->postJson(route('salary-sheets.line.advance', [$nextSheet, $nextLine]), [
            'advance_id' => $advance->id,
            'amount' => 500,
            'reason' => 'Agreed installment of 500 only.',
            'confirmed' => 1,
        ])->assertOk();

        // Simulate returning to list & clicking View with stale preview deduction 12000: sheet manual 500 is preserved.
        $this->actingAsScoped($hr)->postJson(route('salary-sheets.open-employee'), [
            'employee_id' => $employee->id,
            'starts_on' => '2026-12-16',
            'ends_on' => '2026-12-31',
            'piece_amount' => 12000,
            'advance_deduction' => 12000,
        ])->assertOk();

        $this->assertSame(500.0, (float) $nextLine->fresh()->advance);
        $this->assertSame(11500.0, (float) $nextLine->fresh()->net);
    }

    public function test_holiday_sandwich_rule_defaults_on_and_evaluates_on_off_consecutive_and_leave_scenarios(): void
    {
        $org = $this->makeCompany('SND');
        $hr = $this->makeUser('hr-admin', $org['company']);

        // Default must be ON cleanly for a newly created company.
        $rule = AttendanceRule::forCompany((int) $org['company']->id);
        $this->assertTrue((bool) $rule->holiday_sandwich_enabled);

        DepartmentWorkHour::query()->create([
            'department_id' => $org['department']->id,
            'hours_per_day' => 9,
            'weekday_start' => '09:00',
            'weekday_end' => '18:00',
            'works_sunday' => true,
            'sunday_start' => '09:00',
            'sunday_end' => '18:00',
        ]);

        $emp = $this->makeEmployee($org, 'SND1');
        $emp->forceFill(['salary_type' => 'hours', 'joining_date' => '2026-12-01'])->save();
        EmployeeSalary::query()->create([
            'employee_id' => $emp->id,
            'gross_monthly' => 31000, // 1,000 per day in Dec (31 days)
            'effective_from' => '2026-12-01',
        ]);

        // Dec 11 (Fri), Dec 12 (Sat), Dec 13 (Sun) -> Company Holiday on Sat Dec 12.
        Holiday::query()->create([
            'company_id' => $org['company']->id,
            'holiday_date' => '2026-12-12',
            'name' => 'Foundation Day',
            'kind' => 'public',
        ]);

        $math = app(PayDayMath::class);
        $calc = app(AttendanceCalculator::class);

        // Rule ON: Fri Absent + Sat Holiday + Sun Absent -> ALL 3 days are unpaid cutoff (0 earned in 11..13).
        $calc->recalculate($emp, Carbon::parse('2026-12-11'));
        $calc->recalculate($emp, Carbon::parse('2026-12-12'));
        $this->assertSame('holiday', AttendanceDay::query()->where('employee_id', $emp->id)->whereDate('work_date', '2026-12-12')->value('status'));

        // Marking Sun Absent triggers sandwich propagation onto Sat immediately!
        $calc->recalculate($emp, Carbon::parse('2026-12-13'));
        $satDay = AttendanceDay::query()->where('employee_id', $emp->id)->whereDate('work_date', '2026-12-12')->firstOrFail();
        $this->assertSame('absent', $satDay->status);
        $this->assertSame('Holiday sandwich cutoff', $satDay->remarks);

        $onPay = $math->range($emp, Carbon::parse('2026-12-11'), Carbon::parse('2026-12-13'));
        $this->assertEqualsWithDelta(0.0, $onPay['earned'], 0.01);
        $this->assertEqualsWithDelta(3000.0, $onPay['cutoff'], 0.01);
        $this->assertSame(3.0, (float) $onPay['absence_days']);

        // Approved leave on Fri breaks the sandwich -> Sat stays Paid Holiday (net = 2,000 for Fri+Sat).
        $leaveType = LeaveType::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Casual Leave',
            'code' => 'CL',
            'is_paid' => true,
            'annual_days' => 10,
            'is_active' => true,
        ]);
        $leave = LeaveRequest::query()->create([
            'employee_id' => $emp->id,
            'leave_type_id' => $leaveType->id,
            'starts_on' => '2026-12-11',
            'ends_on' => '2026-12-11',
            'days' => 1,
            'reason' => 'Personal',
            'status' => 'approved',
        ]);
        $leavePay = $math->range($emp, Carbon::parse('2026-12-11'), Carbon::parse('2026-12-13'));
        $this->assertEqualsWithDelta(2000.0, $leavePay['earned'], 0.01);
        $leave->delete();

        // Consecutive holidays: Sat Dec 12 + Sun Dec 13 both holidays -> Fri Absent + Tue Dec 14 Absent cuts both holidays.
        Holiday::query()->create([
            'company_id' => $org['company']->id,
            'holiday_date' => '2026-12-13',
            'name' => 'Extended Holiday',
            'kind' => 'public',
        ]);
        $consecPay = $math->range($emp, Carbon::parse('2026-12-11'), Carbon::parse('2026-12-14'));
        $this->assertEqualsWithDelta(0.0, $consecPay['earned'], 0.01);
        $this->assertEqualsWithDelta(4000.0, $consecPay['cutoff'], 0.01);

        // Toggle Holiday Sandwich Rule OFF via /attendance/rule endpoint -> holidays revert to paid!
        $this->actingAsScoped($hr)->post(route('attendance.rule'), [
            'grace_minutes' => 0,
            'mark_absent_without_punch' => 1,
            'holiday_sandwich_enabled' => 0,
            'store_selfie' => 1,
        ])->assertRedirect();

        $this->assertFalse((bool) $rule->fresh()->holiday_sandwich_enabled);
        $offPay = $math->range($emp, Carbon::parse('2026-12-11'), Carbon::parse('2026-12-14'));
        $this->assertEqualsWithDelta(2000.0, $offPay['earned'], 0.01);
        $this->assertEqualsWithDelta(2000.0, $offPay['cutoff'], 0.01);

        // Weekly off (Sunday off) sandwich scenario when rule toggled back ON via /settings!
        $org['department']->workHour()->update(['works_sunday' => false]);
        Holiday::query()->where('company_id', $org['company']->id)->delete();
        $this->actingAsScoped($hr)->put(route('settings.update'), [
            'block_inactive_days' => 5,
            'out_inactive_minutes' => 5,
            'holiday_sandwich_present' => 1,
            'holiday_sandwich_enabled' => 1,
        ])->assertRedirect();
        $this->assertTrue((bool) $rule->fresh()->holiday_sandwich_enabled);

        // Dec 12 (Sat Absent) + Dec 13 (Sun Weekly Off) + Dec 14 (Mon Absent) -> Sunday sandwiched!
        $wkPay = $math->range($emp->fresh(), Carbon::parse('2026-12-12'), Carbon::parse('2026-12-14'));
        $this->assertEqualsWithDelta(0.0, $wkPay['earned'], 0.01);
        $this->assertEqualsWithDelta(3000.0, $wkPay['cutoff'], 0.01);
    }

    public function test_worker_cannot_apply_edit_delete_or_decide_advances_and_only_views_own_records(): void
    {
        $org = $this->makeCompany('WRKV');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);
        $workerRole = Role::query()->where('slug', 'employee')->firstOrFail();

        $w1 = $this->makeEmployee($org, 'WRK1');
        $w2 = $this->makeEmployee($org, 'WRK2');
        $u1 = $this->makeUser('employee', $org['company']);
        $w1->forceFill(['user_id' => $u1->id, 'role_id' => $workerRole->id])->save();

        $ownAdv = Advance::query()->create([
            'employee_id' => $w1->id,
            'title' => 'My Own Advance',
            'amount' => 5000,
            'emi' => 5000,
            'balance' => 3500,
            'starts_on' => '2026-12-01',
            'status' => 'active',
            'created_by' => $hr->id,
            'approved_by' => $accounts->id,
            'approved_at' => now(),
        ]);
        Advance::query()->create([
            'employee_id' => $w2->id,
            'title' => 'Secret Other Advance',
            'amount' => 9000,
            'emi' => 9000,
            'balance' => 9000,
            'starts_on' => '2026-12-01',
            'status' => 'active',
            'created_by' => $hr->id,
            'approved_by' => $accounts->id,
            'approved_at' => now(),
        ]);

        // UI hides create/apply form; worker sees own advance only.
        $this->actingAsScoped($u1)
            ->get(route('advances.index'))
            ->assertOk()
            ->assertSee('My Own Advance')
            ->assertDontSee('Secret Other Advance')
            ->assertDontSee('id="adCreate"', false);

        // Backend blocks ALL write/decision endpoints for worker.
        $this->actingAsScoped($u1)->postJson(route('advances.store'), [
            'employee_id' => $w1->id,
            'title' => 'Unauthorized',
            'amount' => 1000,
        ])->assertForbidden();

        $this->actingAsScoped($u1)->putJson(route('advances.update', $ownAdv), [
            'title' => 'Hacked',
            'amount' => 1000,
        ])->assertForbidden();

        $this->actingAsScoped($u1)->deleteJson(route('advances.destroy', $ownAdv))->assertForbidden();
        $this->actingAsScoped($u1)->postJson(route('advances.close', $ownAdv))->assertForbidden();
        $this->actingAsScoped($u1)->postJson(route('advances.approve', $ownAdv))->assertForbidden();
        $this->actingAsScoped($u1)->postJson(route('advances.reject', $ownAdv), ['reason' => 'No'])->assertForbidden();
    }

    public function test_dashboard_attendance_mix_and_employee_list_combined_copy_and_permissions(): void
    {
        $org = $this->makeCompany('UIX');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $manager = $this->makeUser('manager', $org['company']);
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();
        $empRole = Role::query()->where('slug', 'employee')->firstOrFail();

        $mgrEmp = $this->makeEmployee($org, 'UIXM1');
        $mgrEmp->forceFill(['user_id' => $manager->id, 'role_id' => $managerRole->id])->save();

        $worker = $this->makeEmployee($org, 'UIXW1', $mgrEmp->id);
        $worker->forceFill(['role_id' => $empRole->id])->save();
        app(EmployeeLoginService::class)->ensure($worker, false, $hr, null, 'Secret#987');

        // Dashboard renders 0/0 cleanly when range has no saved attendance, and when attendance exists shows green ring-card & consistent 4 legend rows without % strings.
        $this->actingAsScoped($hr)->get(route('dashboard', ['from' => '2026-01-01', 'to' => '2026-01-01']))
            ->assertOk()
            ->assertSee('0/0');

        AttendanceDay::query()->create([
            'employee_id' => $worker->id,
            'work_date' => today()->toDateString(),
            'status' => 'present',
            'source' => 'device',
        ]);

        $dash = $this->actingAsScoped($hr)->get(route('dashboard'))->assertOk();
        $dash->assertSee('dp-ring-card', false)
            ->assertSee('Attendance mix')
            ->assertSee('Present')
            ->assertSee('Absent')
            ->assertSee('On Leave')
            ->assertSee('Holiday / Off');
        $this->assertSame(0, preg_match('/\d+\s*%/', strip_tags($dash->getContent())));

        // Authorized HR sees masked password + ONE combined Copy button carrying "Employee ID: UIXW1\nPassword: Secret#987".
        $hrHtml = $this->actingAsScoped($hr)
            ->get(route('employees.index', ['q' => 'UIXW1']))
            ->assertOk()
            ->assertSee("data-copy=\"Employee ID: UIXW1\nPassword: Secret#987\"", false)
            ->assertSee('****987')
            ->assertDontSee('aria-label="Copy Employee ID"', false)
            ->assertDontSee('aria-label="Copy Password"', false)
            ->getContent();

        // Manager without employees.credentials must NOT receive worker's password in HTML DOM / clipboard attributes.
        $this->assertFalse(Permission::query()->where('slug', 'employees.credentials')->firstOrFail()->roles()->where('roles.id', $managerRole->id)->exists());
        $this->actingAsScoped($manager->fresh())
            ->get(route('employees.index', ['blocked' => 0]))
            ->assertOk()
            ->assertDontSee('Secret#987')
            ->assertDontSee('****987')
            ->assertSee('el-cred-locked', false);
    }

    public function test_next_day_approved_advance_shows_immediately_in_prior_month_salary_sheet_for_hours_and_piece(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 15:30:00', 'Asia/Kolkata'));

        try {
            $org = $this->makeCompany('J1D');
            $hr = $this->makeUser('hr-admin', $org['company']);
            $accounts = $this->makeUser('accounts', $org['company']);

            $hoursEmp = $this->makeEmployee($org, 'J1H1');
            $hoursEmp->forceFill(['salary_type' => 'hours', 'joining_date' => '2026-12-01'])->save();
            EmployeeSalary::query()->create([
                'employee_id' => $hoursEmp->id,
                'gross_monthly' => 31000,
                'effective_from' => '2026-12-01',
            ]);

            $pieceEmp = $this->makeEmployee($org, 'J1P1');
            $pieceEmp->forceFill(['salary_type' => 'piece', 'joining_date' => '2026-12-01'])->save();

            // Simulate user opening pending View sheets & saving an earlier draft BEFORE approving new advances on Jan 1.
            $this->actingAsScoped($hr)->postJson(route('salary-sheets.open-employee'), [
                'employee_id' => $hoursEmp->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-30',
            ])->assertOk();

            $this->actingAsScoped($hr)->postJson(route('salary-sheets.open-employee'), [
                'employee_id' => $pieceEmp->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-31',
                'piece_amount' => 12000,
            ])->assertOk();

            // Also save an earlier Dec 1-31 draft for both (Hours: older 1,000 advance or 0; Piece: 12,000 + 0 deduction) at 15:30.
            $this->actingAsScoped($hr)->postJson(route('salary-sheets.draft'), [
                'employee_id' => $hoursEmp->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-31',
                'advance_deduction' => 0,
            ])->assertOk();

            $this->actingAsScoped($hr)->postJson(route('salary-sheets.draft'), [
                'employee_id' => $pieceEmp->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-31',
                'piece_amount' => 12000,
                'advance_deduction' => 0,
            ])->assertOk();

            // Advance 5 mins -> HR creates advances on 1 Jan (2027-01-01) and Accounts approves them WITHOUT generating payout Excel.
            $this->travel(5)->minutes();

            $this->actingAsScoped($hr)->postJson(route('advances.store'), [
                'employee_id' => $hoursEmp->id,
                'title' => 'Jan 1 Cash Hours',
                'amount' => 3000,
            ])->assertOk();

            $this->actingAsScoped($hr)->postJson(route('advances.store'), [
                'employee_id' => $pieceEmp->id,
                'title' => 'Jan 1 Cash Piece',
                'amount' => 4500,
            ])->assertOk();

            $hoursAdv = Advance::query()->where('employee_id', $hoursEmp->id)->firstOrFail();
            $pieceAdv = Advance::query()->where('employee_id', $pieceEmp->id)->firstOrFail();
            $this->assertSame('2027-01-01', $hoursAdv->starts_on->toDateString());
            $this->assertSame('2027-01-01', $pieceAdv->starts_on->toDateString());

            // Pending advances stay excluded before approval.
            $beforeApproveHtml = $this->actingAsScoped($accounts)
                ->get(route('salary-sheets.people', [
                    'department_ids' => [$org['department']->id],
                    'starts_on' => '2026-12-01',
                    'ends_on' => '2026-12-31',
                ]))
                ->assertOk()
                ->assertDontSee('Jan 1 Cash Hours')
                ->assertDontSee('Jan 1 Cash Piece')
                ->getContent();

            // Approve both advances without touching any payout Excel generation.
            $this->actingAsScoped($accounts)->postJson(route('advances.approve', $hoursAdv))->assertOk();
            $this->actingAsScoped($accounts)->postJson(route('advances.approve', $pieceAdv))->assertOk();

            // Immediately upon approval, BOTH Hours (counted) and Piece employees show the Jan 1 advances & deductions in Dec 1-31 sheet!
            $afterApproveHtml = $this->actingAsScoped($accounts)
                ->get(route('salary-sheets.people', [
                    'department_ids' => [$org['department']->id],
                    'starts_on' => '2026-12-01',
                    'ends_on' => '2026-12-31',
                ]))
                ->assertOk()
                ->assertSee('Jan 1 Cash Hours')
                ->assertSee('Jan 1 Cash Piece')
                ->assertSee('− ₹3,000.00')
                ->assertSee('− ₹4,500.00')
                ->assertSee('name="advance_deductions['.$hoursEmp->id.']"', false)
                ->assertSee('value="3000.00"', false)
                ->assertSee('name="advance_deductions['.$pieceEmp->id.']"', false)
                ->assertSee('value="4500.00"', false)
                ->assertSee('+₹7,500.00')
                ->getContent();

            $this->assertStringContainsString('01 Jan 2027 · Jan 1 Cash Hours', $afterApproveHtml);
            $this->assertStringContainsString('01 Jan 2027 · Jan 1 Cash Piece', $afterApproveHtml);

            // Confirming Dec 1-31 directly deducts both Jan 1 advances properly.
            $this->actingAsScoped($accounts)
                ->postJson(route('salary-sheets.confirm'), [
                    'starts_on' => '2026-12-01',
                    'ends_on' => '2026-12-31',
                    'department_ids' => [$org['department']->id],
                    'employee_ids' => [$hoursEmp->id, $pieceEmp->id],
                    'piece_amounts' => [$pieceEmp->id => 12000],
                    'advance_deductions' => [$hoursEmp->id => 3000, $pieceEmp->id => 4500],
                    'review_ok' => 1,
                ])
                ->assertOk();

            $this->assertSame(0.0, (float) $hoursAdv->fresh()->balance);
            $this->assertSame('completed', $hoursAdv->fresh()->status);
            $this->assertSame(0.0, (float) $pieceAdv->fresh()->balance);
            $this->assertSame('completed', $pieceAdv->fresh()->status);
        } finally {
            $this->travelBack();
        }
    }
}
