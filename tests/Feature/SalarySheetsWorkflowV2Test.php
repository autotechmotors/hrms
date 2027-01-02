<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\AttendanceDay;
use App\Models\Department;
use App\Models\DepartmentWorkHour;
use App\Models\EmployeeRent;
use App\Models\EmployeeSalary;
use App\Models\Holiday;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalarySheet;
use App\Models\SalarySheetDraft;
use App\Services\Operations\PayDayMath;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class SalarySheetsWorkflowV2Test extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_role_permissions_scoping_and_not_available_department_validation(): void
    {
        $org = $this->makeCompany('SCP2');
        $deptA = $org['department'];
        $deptB = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Cutting Dept',
            'code' => 'CUT2',
            'is_active' => true,
        ]);

        $headEmp = $this->makeEmployee($org, 'HEAD2');
        $mgrEmp = $this->makeEmployee($org, 'MGR2', $headEmp->id);
        $teamEmp = $this->makeEmployee($org, 'TEAM2', $mgrEmp->id);
        $sameDeptOther = $this->makeEmployee($org, 'SAME2');
        $cutEmp = $this->makeEmployee(array_merge($org, ['department' => $deptB]), 'CUT01');

        foreach ([$teamEmp, $sameDeptOther, $cutEmp] as $emp) {
            $emp->update(['salary_type' => 'hours', 'joining_date' => '2026-11-01']);
            EmployeeSalary::query()->create([
                'employee_id' => $emp->id,
                'gross_monthly' => 15000,
                'effective_from' => '2026-11-01',
            ]);
        }

        $headUser = $this->makeUser('head', $org['company']);
        $headEmp->update(['user_id' => $headUser->id]);
        $mgrUser = $this->makeUser('manager', $org['company']);
        $mgrEmp->update(['user_id' => $mgrUser->id]);
        $accounts = $this->makeUser('accounts', $org['company']);

        // Head sees all departments & both SEAT and CUT employees on /salary-sheets,
        // without Confirm & Approve unless granted salary.decide.
        $this->actingAsScoped($headUser->fresh())
            ->get(route('salary-sheets.index'))
            ->assertOk()
            ->assertDontSee('id="sgAttendanceBtn"', false)
            ->assertDontSee('<a class="btn" href="'.route('hours-pay.index').'">Hours &amp; pay</a>', false)
            ->assertDontSee('id="sgConfirmApproveBtn"', false);

        $this->actingAsScoped($headUser->fresh())
            ->get(route('salary-sheets.people', [
                'department_ids' => ['all'],
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
            ]))
            ->assertOk()
            ->assertSee('TEAM2')
            ->assertSee('SAME2')
            ->assertSee('CUT01');

        // Head cannot confirm bulk without salary.decide.
        $this->actingAsScoped($headUser->fresh())
            ->postJson(route('salary-sheets.confirm'), [
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
                'department_ids' => [$deptA->id],
                'employee_ids' => [$teamEmp->id],
            ])
            ->assertForbidden();

        // Manager dropdown lists All Departments & both departments, yet "all" only returns their own team!
        $this->actingAsScoped($mgrUser->fresh())
            ->get(route('salary-sheets.index'))
            ->assertOk()
            ->assertSee('All Departments')
            ->assertSee('Cutting Dept')
            ->assertDontSee('id="sgConfirmApproveBtn"', false);

        $this->actingAsScoped($mgrUser->fresh())
            ->get(route('salary-sheets.people', [
                'department_ids' => ['all'],
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
            ]))
            ->assertOk()
            ->assertSee('TEAM2')
            ->assertDontSee('SAME2')
            ->assertDontSee('CUT01');

        // Selecting an inaccessible department shows "Not available" and blocks draft save with 403.
        $this->actingAsScoped($mgrUser->fresh())
            ->get(route('salary-sheets.people', [
                'department_ids' => [$deptB->id],
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
            ]))
            ->assertOk()
            ->assertSee('Not available')
            ->assertDontSee('CUT01');

        $this->actingAsScoped($mgrUser->fresh())
            ->postJson(route('salary-sheets.draft'), [
                'employee_id' => $cutEmp->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
                'advance_deduction' => 0,
            ])
            ->assertForbidden();

        // Accounts sees all departments AND sees Confirm & Approve (salary.decide).
        $this->actingAsScoped($accounts)
            ->get(route('salary-sheets.index'))
            ->assertOk()
            ->assertSee('id="sgConfirmApproveBtn"', false);

        $this->actingAsScoped($accounts)
            ->get(route('salary-sheets.people', [
                'department_ids' => [$deptB->id],
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
            ]))
            ->assertOk()
            ->assertSee('CUT01');
    }

    public function test_imported_piece_drafts_require_both_dates_to_match(): void
    {
        $this->travelTo(Carbon::parse('2027-01-02 12:00:00'));
        $org = $this->makeCompany('RNG');
        $employee = $this->makeEmployee($org, 'PCS1');
        $employee->update(['salary_type' => 'piece', 'joining_date' => '2026-11-01']);
        $this->actingAsScoped($this->makeUser('hr-admin', $org['company']));
        $scope = ['department_id' => $org['department']->id];
        $jan = $scope + ['starts_on' => '2027-01-01', 'ends_on' => '2027-01-02'];
        $dec = $scope + ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31'];
        $this->postJson(route('salary-sheets.piece-import'), $jan + [
            'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('pay.csv', "Employee ID,Net Salary\nPCS1,8123.45\n"),
        ])->assertOk()->assertJsonPath('applied.0.amount', 8123.45);
        $this->assertTrue(\App\Models\SalarySheetDraft::query()
            ->where('employee_id', $employee->id)
            ->whereDate('starts_on', '2027-01-01')
            ->whereDate('ends_on', '2027-01-02')
            ->where('piece_amount', 8123.45)
            ->exists());
        foreach ([$dec, ['ends_on' => '2027-01-01'] + $jan, ['starts_on' => '2027-01-02'] + $jan] as $period) {
            $this->get(route('salary-sheets.people', $period))->assertOk()->assertSee('PCS1')->assertDontSee('8123.45');
        }
        $this->postJson(route('salary-sheets.piece-import'), $dec + [
            'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('pay.csv', "Employee ID,Net Salary\nPCS1,4500\n"),
        ])->assertOk()->assertJsonPath('applied.0.amount', 4500);
        $this->get(route('salary-sheets.people', $dec))->assertOk()->assertSee('value="4500.00"', false)->assertDontSee('8123.45');
        $this->get(route('salary-sheets.people', $jan))->assertOk()->assertSee('value="8123.45"', false)->assertDontSee('4500.00');
    }

    public function test_piece_import_saves_drafts_directly_for_selected_dates_and_preserves_security(): void
    {
        $org = $this->makeCompany('BULK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $piece = $this->makeEmployee($org, 'PCS1');
        $piece->update(['salary_type' => 'piece', 'first_name' => 'A very long employee name for testing']);
        $hours = $this->makeEmployee($org, 'HRS2');
        $hours->salaries()->create(['gross_monthly' => 18000, 'effective_from' => '2026-10-01']);
        $other = $this->makeEmployee($org, 'PCS3');
        $other->update(['salary_type' => 'piece']);
        foreach ([$piece, $hours] as $person) {
            Advance::create([
                'employee_id' => $person->id, 'created_by' => $hr->id, 'title' => 'Advance',
                'amount' => 2500, 'emi' => 2500, 'balance' => 2500, 'starts_on' => '2026-12-05', 'status' => 'active',
            ]);
        }

        $period = ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31'];
        $params = $period + ['department_id' => $org['department']->id];
        $this->actingAsScoped($hr)->get(route('salary-sheets.index', $params))
            ->assertOk()
            ->assertDontSee('Bulk Save Draft')
            ->assertDontSee('id="sgBulkDraft"', false)
            ->assertSee('sg-emp-name');

        $this->postJson(route('salary-sheets.piece-import'), $params + [
            'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('pay.csv', "Employee ID,Net Salary\nPCS1,8123.45\nHRS2,1200\n"),
        ])->assertOk()
            ->assertJsonCount(1, 'applied')
            ->assertJsonCount(1, 'skipped')
            ->assertJsonPath('applied.0.amount', 8123.45)
            ->assertJsonPath('applied.0.events.0.new_piece_amount', 8123.45);

        $this->postJson(route('salary-sheets.draft'), $period + ['employee_id' => $piece->id, 'advance_deduction' => 500])
            ->assertOk();
        $this->postJson(route('salary-sheets.draft'), $period + ['employee_id' => $hours->id, 'advance_deduction' => 0])
            ->assertOk();

        $this->assertDatabaseHas('salary_sheet_drafts', ['employee_id' => $piece->id, 'piece_amount' => 8123.45, 'advance_deduction' => 500]);
        $this->assertDatabaseHas('salary_sheet_drafts', ['employee_id' => $hours->id, 'piece_amount' => null, 'advance_deduction' => 0]);
        $this->assertDatabaseMissing('salary_sheet_drafts', ['employee_id' => $other->id]);
        $this->assertDatabaseCount('salary_sheets', 0);
        $this->get(route('salary-sheets.people', $params))->assertOk()->assertSee('value="8123.45"', false);

        $this->actingAsScoped($this->makeUser('manager', $org['company']))
            ->postJson(route('salary-sheets.piece-import'), $params + [
                'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('pay.csv', "Employee ID,Net Salary\nPCS1,9999\n"),
            ])->assertForbidden();

        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.draft'), $period + ['employee_id' => $hours->id, 'piece_amount' => 1200])
            ->assertUnprocessable();
        $this->assertDatabaseHas('salary_sheet_drafts', ['employee_id' => $piece->id, 'piece_amount' => 8123.45]);
        $this->postJson(route('salary-sheets.draft'), $period + ['employee_id' => 9999999, 'advance_deduction' => 100])
            ->assertForbidden();
    }

    public function test_open_later_dated_advance_read_only_rent_merged_ot_and_draft_pen_save_workflow(): void
    {
        $org = $this->makeCompany('DRF');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);

        $headEmp = $this->makeEmployee($org, 'HEAD3');
        $mgrEmp = $this->makeEmployee($org, 'MGR3', $headEmp->id);
        $worker = $this->makeEmployee($org, 'WRK3', $mgrEmp->id);
        $pieceEmp = $this->makeEmployee($org, 'PCS3', $mgrEmp->id);

        $mgrUser = $this->makeUser('manager', $org['company']);
        $mgrEmp->update(['user_id' => $mgrUser->id]);

        $worker->update(['salary_type' => 'hours', 'joining_date' => '2026-12-01']);
        $pieceEmp->update(['salary_type' => 'piece', 'joining_date' => '2026-12-01']);

        EmployeeSalary::query()->create([
            'employee_id' => $worker->id,
            'gross_monthly' => 31000, // 1,000/day in Dec -> Dec 1..15 = 15,000 + rent 500 = 15,500
            'effective_from' => '2026-12-01',
        ]);
        EmployeeRent::query()->create([
            'employee_id' => $worker->id,
            'effective_month' => '2026-12',
            'effective_from' => '2026-12-01',
            'monthly_amount' => 500,
        ]);

        // Dec 30 open advance of 15,000 MUST still show & default into Dec 1..15 cycle!
        $dec30Adv = Advance::query()->create([
            'employee_id' => $worker->id,
            'created_by' => $hr->id,
            'decided_by' => $accounts->id,
            'decided_at' => '2026-12-30 10:00:00',
            'title' => 'Year End Emergency',
            'amount' => 15000,
            'emi' => 15000,
            'balance' => 15000,
            'starts_on' => '2026-12-30',
            'status' => 'active',
        ]);
        // Settled/completed advance must stay hidden from open Advance deductions.
        Advance::query()->create([
            'employee_id' => $worker->id,
            'created_by' => $hr->id,
            'decided_by' => $accounts->id,
            'decided_at' => '2026-11-05 10:00:00',
            'title' => 'Already Paid Old Advance',
            'amount' => 2000,
            'emi' => 2000,
            'balance' => 0,
            'starts_on' => '2026-11-05',
            'status' => 'completed',
        ]);

        $previewHtml = $this->actingAsScoped($mgrUser->fresh())
            ->get(route('salary-sheets.people', [
                'department_ids' => [$org['department']->id],
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
            ]))
            ->assertOk()
            ->assertSee('Year End Emergency')
            ->assertDontSee('Already Paid Old Advance')
            ->assertSee('value="15000.00"', false)
            ->assertSee('sg-rent-ro', false)
            ->assertDontSee('name="rent_amounts[', false)
            ->assertDontSee('Total Overtime Pay')
            ->assertDontSee('sg-ot-cell', false)
            ->getContent();

        $this->assertStringContainsString('sg-save-draft-btn', $previewHtml);

        // Manager saves a Draft deduction = 5,000 for WRK3 and piece salary = 8,000 for PCS3 via pen button.
        $this->actingAsScoped($mgrUser->fresh())
            ->postJson(route('salary-sheets.draft'), [
                'employee_id' => $worker->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
                'advance_deduction' => 5000,
            ])
            ->assertOk()
            ->assertJsonPath('advance_deduction', 5000)
            ->assertJsonPath('events.0.old_deduction', 15000)
            ->assertJsonPath('events.0.new_deduction', 5000);

        $this->actingAsScoped($mgrUser->fresh())
            ->postJson(route('salary-sheets.draft'), [
                'employee_id' => $pieceEmp->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
                'piece_amount' => 8000,
            ])
            ->assertOk()
            ->assertJsonPath('piece_amount', 8000);

        $this->assertDatabaseHas('salary_sheet_drafts', [
            'employee_id' => $worker->id,
            'advance_deduction' => 5000.00,
            'edited_by' => $mgrUser->id,
        ]);

        // Accounts opens /salary-sheets/people and sees saved Draft values + Draft audit log automatically!
        $this->actingAsScoped($accounts)
            ->get(route('salary-sheets.people', [
                'department_ids' => [$org['department']->id],
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
            ]))
            ->assertOk()
            ->assertSee('value="5000.00"', false)
            ->assertSee('value="8000.00"', false)
            ->assertSee('Draft')
            ->assertSee('MGR3');

        // Accounts clicks Confirm & Approve without overriding -> triggers negative-net review guard when net < 0,
        // and confirming with review_ok=1 applies saved draft deduction (5000) & piece salary (8000)!
        $this->actingAsScoped($accounts)
            ->postJson(route('salary-sheets.confirm'), [
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
                'department_ids' => [$org['department']->id],
                'employee_ids' => [$worker->id, $pieceEmp->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('review', true);

        $this->actingAsScoped($accounts)
            ->postJson(route('salary-sheets.confirm'), [
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
                'department_ids' => [$org['department']->id],
                'employee_ids' => [$worker->id, $pieceEmp->id],
                'review_ok' => 1,
            ])
            ->assertOk();

        $sheet = SalarySheet::query()->latest('id')->firstOrFail();
        $this->assertSame('approved', $sheet->status);
        $this->actingAsScoped($mgrUser->fresh())->postJson(route('salary-sheets.draft'), [
            'starts_on' => '2026-12-01',
            'ends_on' => '2026-12-15',
            'employee_id' => $pieceEmp->id,
            'piece_amount' => 9000,
        ])->assertUnprocessable()->assertJsonValidationErrors('rows');
        $workerLine = $sheet->lines()->where('employee_id', $worker->id)->firstOrFail();
        $pieceLine = $sheet->lines()->where('employee_id', $pieceEmp->id)->firstOrFail();

        $this->assertSame(5000.0, (float) $workerLine->advance);
        $this->assertSame(500.0, (float) $workerLine->rent);
        $this->assertSame(8000.0, (float) $pieceLine->earned);
        $this->assertEqualsWithDelta(10000.0, (float) $dec30Adv->fresh()->balance, 0.01);

        // Approved sheet show page keeps Saved table draft audit log visible.
        $this->actingAsScoped($accounts)
            ->get(route('salary-sheets.show', $sheet))
            ->assertOk()
            ->assertSee('Saved table draft audit log')
            ->assertSee('MGR3');
    }

    public function test_sunday_before_first_monday_is_unpaid_even_as_a_company_holiday(): void
    {
        $org = $this->makeCompany('SUN');
        DepartmentWorkHour::create([
            'department_id' => $org['department']->id, 'works_sunday' => false,
            'hours_per_day' => 9, 'weekday_start' => '09:00', 'weekday_end' => '18:00',
        ]);
        $person = $this->makeEmployee($org, 'SUN1');
        $person->update(['salary_type' => 'hours', 'joining_date' => '2026-12-01']);
        $person->salaries()->create(['gross_monthly' => 31000, 'effective_from' => '2026-12-01']);
        Holiday::create([
            'company_id' => $org['company']->id, 'holiday_date' => '2026-12-13',
            'name' => 'Leave from Company', 'kind' => 'public',
        ]);
        $punch = [
            'employee_id' => $person->id, 'punch_in' => '09:00:00', 'punch_out' => '18:00:00',
            'status' => 'present', 'source' => 'manual',
        ];
        AttendanceDay::create(['work_date' => '2026-12-14'] + $punch);
        $math = app(PayDayMath::class);
        $sun = Carbon::parse('2026-12-13');
        $mon = $sun->copy()->addDay();
        $pay = $math->range($person, $sun, $mon);
        $this->assertSame(0.0, $pay['days']['2026-12-13']['net']);
        $this->assertSame(1000.0, $pay['earned']);
        $this->assertSame(0.0, $math->range($person, $sun, $sun)['earned']);
        $newHire = $this->makeEmployee($org, 'SUN2');
        $newHire->update(['salary_type' => 'hours', 'joining_date' => '2026-12-14']);
        $newHire->salaries()->create(['gross_monthly' => 31000, 'effective_from' => '2026-12-01']);
        $this->assertSame(0.0, $math->range($newHire, $sun, $sun)['earned']);
        $batch = $math->rangesBatch(collect([$person]), $sun, $mon);
        $this->assertSame(0.0, $batch[$person->id]['days']['2026-12-13']['net']);
        $this->assertStringContainsString('returned Monday', $batch[$person->id]['days']['2026-12-13']['holiday']);
        // No Monday return on the 7th. The new rule must not cut this other Sunday.
        $previous = Carbon::parse('2026-12-06');
        $this->assertSame(1000.0, $math->range($person, $previous, $previous)['earned']);
        $this->assertSame(1000.0, $batch[$person->id]['earned']);

        // Absent across the whole past week Mon–Sat despite older Dec 02 work -> Dec 13 Sunday stays unpaid on Monday return.
        AttendanceDay::create(['work_date' => '2026-12-02'] + $punch);
        $this->assertSame(1000.0, $math->range($person, $sun, $mon)['earned']);

        // Working inside the preceding Mon–Sat week keeps Dec 13 Sunday paid.
        AttendanceDay::create(['work_date' => '2026-12-11'] + $punch);
        $this->assertSame(2000.0, $math->range($person, $sun, $mon)['earned']);
    }

    public function test_later_pending_arrears_do_not_hide_december_rent_or_pay_it_twice(): void
    {
        $this->travelTo(Carbon::parse('2027-01-02 12:00'));
        $org = $this->makeCompany('CARRY');
        $person = $this->makeEmployee($org, 'ATS025');
        $person->update(['salary_type' => 'piece']);
        $this->actingAsScoped($this->makeUser('hr-admin', $org['company']));
        app(\App\Services\Operations\EmployeeRentService::class)->saveRevision($person, 500, '2026-12');
        $scope = ['department_ids' => [$org['department']->id]];
        $jan = $scope + ['starts_on' => '2027-01-01', 'ends_on' => '2027-01-01'];
        $dec = $scope + ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31'];
        $input = ['employee_id' => $person->id, 'piece_amount' => 8000];
        $this->postJson(route('salary-sheets.open-employee'), $jan + $input)->assertOk();
        $later = SalarySheet::sole()->lines()->sole();
        $this->assertSame(1000.0, (float) $later->rent);
        $this->postJson(route('salary-sheets.draft'), $dec + $input)->assertOk();
        $url = route('salary-sheets.people', $dec + ['rent_only' => 1]);
        $this->getJson($url)->assertOk()->assertJsonPath('rows.'.$person->id.'.amount', 500);
        $this->get(route('salary-sheets.people', $dec + ['find' => 'ATS025']))->assertOk()->assertSee('8,500.00');
        $this->assertSame(1000.0, (float) $later->fresh()->rent);

        $this->postJson(route('salary-sheets.open-employee'), $dec + $input + ['rent_amount' => 200])->assertOk();
        $this->assertSame(800.0, (float) $later->fresh()->rent);
        $this->assertSame(8800.0, (float) $later->fresh()->net);
        $this->actingAsScoped($this->makeUser('accounts', $org['company']))
            ->postJson(route('salary-sheets.confirm'), $dec + ['employee_ids' => [$person->id]])->assertOk();
        $line = SalarySheet::where('status', 'approved')->sole()->lines()->sole();
        $this->assertSame(500.0, (float) $line->rent);
        $this->assertSame(8500.0, (float) $line->net);
        $this->assertSame(500.0, (float) $later->fresh()->rent);
        $this->assertSame(8500.0, (float) $later->fresh()->net);
        $this->assertSame(['2027-01'], array_column($later->fresh()->breakdown['rents'], 'rent_month'));
        $this->getJson($url)->assertOk()->assertJsonPath('rows.'.$person->id.'.amount', 0);
    }

    public function test_live_rent_snapshot_counts_only_due_months_and_updates_net_once(): void
    {
        $this->travelTo(Carbon::parse('2027-01-02 12:00'));
        $org = $this->makeCompany('LIVE');
        $person = $this->makeEmployee($org, 'LIVE1');
        $person->update(['salary_type' => 'piece']);
        $this->actingAsScoped($this->makeUser('hr-admin', $org['company']));
        $period = ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'department_ids' => [$org['department']->id]];
        $this->postJson(route('salary-sheets.draft'), $period + [
            'employee_id' => $person->id,
            'piece_amount' => 8000,
        ])->assertOk();
        $url = route('salary-sheets.people', $period + ['rent_only' => 1]);
        $initial = $this->getJson($url)->assertOk()->assertJsonCount(0, 'rows');
        $rent = app(\App\Services\Operations\EmployeeRentService::class);
        $rent->saveRevision($person, 500, '2026-11');
        $rent->saveRevision($person, 700, '2026-12');
        $rent->saveRevision($person, 900, '2027-01');
        $updated = $this->getJson($url.'&rent_version='.$initial->json('version'))->assertOk()
            ->assertJsonPath('rows.'.$person->id.'.amount', 1200);
        $this->getJson($url.'&rent_version='.$updated->json('version'))->assertOk()->assertJsonMissingPath('rows');
        $this->get(route('salary-sheets.people', $period))->assertOk()->assertSee('9,200.00');
        $rent->saveRevision($person, 800, '2026-12');
        $this->getJson($url)->assertOk()->assertJsonPath('rows.'.$person->id.'.amount', 1300);
        $this->get(route('salary-sheets.people', $period))->assertOk()->assertSee('9,300.00');

        // Viewing a line creates a pending reservation. Bulk approval replaces it.
        $this->postJson(route('salary-sheets.open-employee'), $period + ['employee_id' => $person->id])->assertOk();
        $this->assertDatabaseHas('salary_sheet_rents', ['employee_id' => $person->id, 'status' => 'planned']);
        $this->getJson($url)->assertOk()->assertJsonPath('rows.'.$person->id.'.amount', 1300);
        $this->get(route('salary-sheets.people', $period))->assertOk()->assertSee('9,300.00');
        $this->actingAsScoped($this->makeUser('accounts', $org['company']))
            ->postJson(route('salary-sheets.confirm'), $period + ['employee_ids' => [$person->id]])->assertOk();
        $line = SalarySheet::where('status', 'approved')->firstOrFail()->lines()->firstOrFail();
        $this->assertSame(1300.0, (float) $line->rent);
        $this->assertSame(9300.0, (float) $line->net);
        $this->getJson($url)->assertOk()->assertJsonPath('rows.'.$person->id.'.amount', 0);
    }

    public function test_company_holiday_and_sunday_off_punches_award_full_day_salary_plus_overtime(): void
    {
        $org = $this->makeCompany('HOLOT');
        $hr = $this->makeUser('hr-admin', $org['company']);
        DepartmentWorkHour::query()->create([
            'department_id' => $org['department']->id,
            'hours_per_day' => 9,
            'weekday_start' => '09:00:00',
            'weekday_end' => '18:00:00',
            'works_sunday' => false,
            'sunday_start' => '08:00:00',
            'sunday_end' => '13:00:00',
        ]);

        $emp = $this->makeEmployee($org, 'HOL01');
        $emp->update(['salary_type' => 'hours', 'joining_date' => '2026-12-01']);
        EmployeeSalary::query()->create([
            'employee_id' => $emp->id,
            'gross_monthly' => 31000, // 1,000/day, 9h shift -> 111.1111/hr
            'effective_from' => '2026-12-01',
        ]);

        // Dec 25 (Fri) = Company Public Holiday; employee works 09:00 -> 18:00 (540m = 9h).
        Holiday::query()->create([
            'company_id' => $org['company']->id,
            'holiday_date' => '2026-12-25',
            'name' => 'Christmas Holiday',
            'kind' => 'public',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $emp->id,
            'work_date' => '2026-12-25',
            'punch_in' => '09:00:00',
            'punch_out' => '18:00:00',
            'status' => 'holiday',
            'source' => 'manual',
        ]);

        // Dec 20 (Sun) = Sunday Off (works_sunday = false); employee comes 09:00 -> 13:30 (270m = 4.5h).
        AttendanceDay::query()->create([
            'employee_id' => $emp->id,
            'work_date' => '2026-12-20',
            'punch_in' => '09:00:00',
            'punch_out' => '13:30:00',
            'status' => 'present',
            'source' => 'manual',
        ]);

        $math = app(PayDayMath::class);
        $holPay = $math->range($emp, Carbon::parse('2026-12-25'), Carbon::parse('2026-12-25'));
        $this->assertEqualsWithDelta(1000.0, $holPay['earned'], 0.02);
        $this->assertSame(540, $holPay['overtime_minutes']);
        $this->assertEqualsWithDelta(1000.0, $holPay['overtime_pay'], 0.02);

        $sunPay = $math->range($emp, Carbon::parse('2026-12-20'), Carbon::parse('2026-12-20'));
        $this->assertEqualsWithDelta(1000.0, $sunPay['earned'], 0.02);
        $this->assertSame(270, $sunPay['overtime_minutes']);
        $this->assertEqualsWithDelta(500.0, $sunPay['overtime_pay'], 0.02);

        // Live preview combines earned + OT inside Base Salary column (1000 + 500 = 1,500.00).
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.people', [
                'department_ids' => [$org['department']->id],
                'starts_on' => '2026-12-20',
                'ends_on' => '2026-12-20',
            ]))
            ->assertOk()
            ->assertSee('₹1,500.00')
            ->assertSee('4h 30m')
            ->assertDontSee('Total Overtime Pay');
    }
}
