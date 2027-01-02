<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\EmployeeRent;
use App\Models\EmployeeSalary;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use App\Models\SalarySheetRent;
use App\Support\SalarySheetMoney;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class EmployeeRentTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_employee_create_and_edit_validate_month_format_and_save_rent_for_hours_and_piece(): void
    {
        $org = $this->makeCompany('RNT');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $m1 = Carbon::today()->subMonthsNoOverflow(2)->format('Y-m');
        $m2 = Carbon::today()->subMonthsNoOverflow(1)->format('Y-m');
        $m3 = Carbon::today()->format('Y-m');

        $basePayload = [
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'joining_date' => '2026-04-01',
        ];

        // 1) Day-level effective date (YYYY-MM-DD) must be rejected — only YYYY-MM months allowed.
        $this->actingAsScoped($hr)->post(route('employees.store'), $basePayload + [
            'first_name' => 'Bad',
            'last_name' => 'Date',
            'salary_type' => 'hours',
            'monthly_rent' => 500,
            'rent_effective_month' => $m1.'-01',
        ])->assertSessionHasErrors('rent_effective_month');

        // 2) Create Hours employee with monthly rent = 500 starting M1.
        $this->actingAsScoped($hr)->post(route('employees.store'), $basePayload + [
            'first_name' => 'Hours',
            'last_name' => 'Worker',
            'salary_type' => 'hours',
            'gross_monthly' => 15000,
            'monthly_rent' => 500,
            'rent_effective_month' => $m1,
        ])->assertSessionHasNoErrors();

        $hoursEmp = Employee::query()->where('first_name', 'Hours')->firstOrFail();
        $this->assertDatabaseHas('employee_rents', [
            'employee_id' => $hoursEmp->id,
            'monthly_amount' => 500.00,
            'effective_month' => $m1,
        ]);

        // 3) Create Piece employee with monthly rent = 700 starting M2.
        $this->actingAsScoped($hr)->post(route('employees.store'), $basePayload + [
            'first_name' => 'Piece',
            'last_name' => 'Maker',
            'salary_type' => 'piece',
            'monthly_rent' => 700,
            'rent_effective_month' => $m2,
        ])->assertSessionHasNoErrors();

        $pieceEmp = Employee::query()->where('first_name', 'Piece')->firstOrFail();
        $this->assertSame('piece', $pieceEmp->salary_type);
        $this->assertDatabaseHas('employee_rents', [
            'employee_id' => $pieceEmp->id,
            'monthly_amount' => 700.00,
            'effective_month' => $m2,
        ]);

        // 4) Update rent on Hours employee from Hours & Pay endpoint (M3 -> 800), preserving M1 = 500.
        $this->actingAsScoped($hr)->postJson(route('hours-pay.employees.rent', $hoursEmp), [
            'monthly_amount' => 800,
            'effective_month' => $m3,
            'note' => 'Room upgrade',
        ])->assertOk()->assertJsonPath('message', 'Monthly rent ₹800.00 saved from '.Carbon::createFromFormat('!Y-m', $m3)->format('M Y').'.');

        $this->assertSame(2, EmployeeRent::query()->where('employee_id', $hoursEmp->id)->count());

        // 5) Update rent on Piece employee inline inside Employee Edit (pay_changes[rent]).
        $this->actingAsScoped($hr)->put(route('employees.update', $pieceEmp), $basePayload + [
            'first_name' => 'Piece',
            'last_name' => 'Maker',
            'salary_type' => 'piece',
            'pay_changes' => [
                'rent' => http_build_query([
                    'monthly_amount' => '900',
                    'effective_month' => $m3,
                    'note' => 'Updated rent',
                ]),
            ],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('employee_rents', [
            'employee_id' => $pieceEmp->id,
            'monthly_amount' => 900.00,
            'effective_month' => $m3,
        ]);

        // 6) Verify UI across Employees list, Employee show (Monthly rent tab), Edit, and Hours & pay detail.
        $this->actingAsScoped($hr)->get(route('employees.index'))
            ->assertOk()
            ->assertSee('el-rent-tag', false)
            ->assertSee('800')
            ->assertSee('900');

        $this->actingAsScoped($hr)->get(route('employees.show', $pieceEmp))
            ->assertOk()
            ->assertSee('Monthly rent')
            ->assertSee('900');

        $this->actingAsScoped($hr)->get(route('employees.edit', $pieceEmp))
            ->assertOk()
            ->assertSee('pay_changes[rent]', false)
            ->assertSee('type="month"', false);

        $this->actingAsScoped($hr)->get(route('hours-pay.show', $hoursEmp))
            ->assertOk()
            ->assertSee('Monthly rent')
            ->assertSee('800')
            ->assertSee('500');
    }

    public function test_employee_edit_shows_last_saved_rent_even_when_backdated_across_years(): void
    {
        $this->travelTo(Carbon::parse('2027-01-02 12:00', 'Asia/Kolkata'));
        $org = $this->makeCompany('RBACK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'RB01');
        $employee->update(['joining_date' => '2026-11-01']);
        $service = app(\App\Services\Operations\EmployeeRentService::class);
        $service->saveRevision($employee, 500, '2027-01', null, $hr->id);
        $this->actingAsScoped($hr);

        foreach ([500, 650] as $amount) {
            $this->put(route('employees.update', $employee), [
                'first_name' => $employee->first_name,
                'last_name' => $employee->last_name,
                'department_id' => $org['department']->id,
                'employee_type_id' => $org['type']->id,
                'employment_status_id' => $org['status']->id,
                'joining_date' => '2026-11-01',
                'salary_type' => 'hours',
                'pay_changes' => ['rent' => http_build_query([
                    'monthly_amount' => $amount,
                    'effective_month' => '2026-12',
                ])],
            ])->assertSessionHasNoErrors();

            $dec = $service->partitionForEmployees(collect([$employee]), Carbon::parse('2026-12-31'))[$employee->id];
            $this->assertSame((float) $amount, $dec['current_rate']);
            $jan = $service->historySummary($employee);
            $this->assertSame('2027-01', $jan['current']->effective_month);
            $this->assertSame(500.0, $jan['partition']['current_rate']);
            $this->assertSame($amount + 500.0, $jan['partition']['total_pending']);

            $this->get(route('employees.edit', $employee))->assertOk()
                ->assertSee('name="effective_month" value="2026-12"', false)
                ->assertSee('inputmode="decimal" value="'.$amount.'.00" placeholder="500.00"', false)
                ->assertSeeInOrder(['Rent rate history', '(2026-12)', '(2027-01)']);
        }
    }

    public function test_absent_months_accrue_rent_and_semi_monthly_sheets_never_double_pay_or_lose_reversal(): void
    {
        $org = $this->makeCompany('RACC');
        $super = $this->makeUser('super-admin', $org['company']);
        $hr = $this->makeUser('hr-admin', $org['company']);

        $m3 = Carbon::today()->subMonthsNoOverflow(3)->startOfMonth();
        $m2 = $m3->copy()->addMonth()->startOfMonth();
        $m1 = $m2->copy()->addMonth()->startOfMonth();
        $m0 = $m1->copy()->addMonth()->startOfMonth();

        $emp = $this->makeEmployee($org, 'RNT01');
        $emp->update(['joining_date' => $m3->toDateString()]);

        EmployeeSalary::query()->create([
            'employee_id' => $emp->id,
            'gross_monthly' => 15000,
            'effective_from' => $m3->toDateString(),
        ]);

        // ₹500/month starting M3, revised to ₹800/month starting current month M0.
        EmployeeRent::query()->create([
            'employee_id' => $emp->id,
            'monthly_amount' => 500,
            'effective_month' => $m3->format('Y-m'),
            'effective_from' => $m3->toDateString(),
        ]);
        EmployeeRent::query()->create([
            'employee_id' => $emp->id,
            'monthly_amount' => 800,
            'effective_month' => $m0->format('Y-m'),
            'effective_from' => $m0->toDateString(),
        ]);

        // Zero attendance in M3 and M2; employee only returns and punches in M1.
        $this->fillRangePunches($emp, $m1->copy(), $m1->copy()->endOfMonth());

        $firstHalfStart = $m1->toDateString();
        $firstHalfEnd = $m1->copy()->addDays(14)->toDateString();
        $secondHalfStart = $m1->copy()->addDays(15)->toDateString();
        $secondHalfEnd = $m1->copy()->endOfMonth()->toDateString();

        // 1) Previewing M1 first half must already accumulate M3 (500) + M2 (500) + M1 (500) = 1500 read-only pending rent.
        $this->actingAsScoped($hr)->get(route('salary-sheets.index', [
            'department_id' => $org['department']->id,
            'starts_on' => $firstHalfStart,
            'ends_on' => $firstHalfEnd,
        ]))->assertOk()
            ->assertSee('+ ₹1,500.00')
            ->assertDontSee('name="rent_amounts[', false)
            ->assertSee($m3->format('M Y'))
            ->assertSee($m2->format('M Y'))
            ->assertSee($m1->format('M Y'));

        // 2) Confirm M1 first half -> pays all 3 pending months (1500 total) and adds +1500 onto Net Pay.
        $confirmFirst = $this->actingAsScoped($hr)->postJson(route('salary-sheets.confirm'), [
            'starts_on' => $firstHalfStart,
            'ends_on' => $firstHalfEnd,
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$emp->id],
        ])->assertOk();

        $lineFirst = SalarySheetLine::query()
            ->where('salary_sheet_id', (int) $confirmFirst->json('sheet_id'))
            ->where('employee_id', $emp->id)
            ->firstOrFail();

        $this->assertSame(1500.0, (float) $lineFirst->rent);
        $this->assertSame(round((float) $lineFirst->earned + 1500.0 - (float) $lineFirst->advance, 2), (float) $lineFirst->net);
        $this->assertSame(3, SalarySheetRent::query()->where('salary_sheet_line_id', $lineFirst->id)->where('status', 'posted')->count());
        $this->assertDatabaseHas('salary_sheet_rents', ['employee_id' => $emp->id, 'rent_month' => $m3->format('Y-m'), 'amount' => 500.00, 'status' => 'posted']);
        $this->assertDatabaseHas('salary_sheet_rents', ['employee_id' => $emp->id, 'rent_month' => $m2->format('Y-m'), 'amount' => 500.00, 'status' => 'posted']);
        $this->assertDatabaseHas('salary_sheet_rents', ['employee_id' => $emp->id, 'rent_month' => $m1->format('Y-m'), 'amount' => 500.00, 'status' => 'posted']);

        // 3) Summary breakdown rows include Monthly rent when > 0.
        $summaryLabels = collect(SalarySheetMoney::summaryRows($lineFirst, false))->pluck(0)->all();
        $this->assertContains('Monthly rent', $summaryLabels);

        // 4) Second half of M1 (16..endOfMonth) must pay 0 rent because M1 was already paid in first half.
        $confirmSecond = $this->actingAsScoped($hr)->postJson(route('salary-sheets.confirm'), [
            'starts_on' => $secondHalfStart,
            'ends_on' => $secondHalfEnd,
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$emp->id],
        ])->assertOk();

        $lineSecond = SalarySheetLine::query()
            ->where('salary_sheet_id', (int) $confirmSecond->json('sheet_id'))
            ->where('employee_id', $emp->id)
            ->firstOrFail();

        $this->assertSame(0.0, (float) $lineSecond->rent);
        $this->assertSame(0, SalarySheetRent::query()->where('salary_sheet_line_id', $lineSecond->id)->count());

        // 5) Current month M0 pays ONLY M0 at revised rate = 800.00 (never touching M3..M1).
        $m0End = Carbon::today()->toDateString();
        $this->fillRangePunches($emp, $m0->copy(), Carbon::today());
        $confirmM0 = $this->actingAsScoped($hr)->postJson(route('salary-sheets.confirm'), [
            'starts_on' => $m0->toDateString(),
            'ends_on' => $m0End,
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$emp->id],
        ])->assertOk();

        $lineM0 = SalarySheetLine::query()
            ->where('salary_sheet_id', (int) $confirmM0->json('sheet_id'))
            ->where('employee_id', $emp->id)
            ->firstOrFail();

        $this->assertSame(800.0, (float) $lineM0->rent);
        $this->assertDatabaseHas('salary_sheet_rents', ['salary_sheet_line_id' => $lineM0->id, 'rent_month' => $m0->format('Y-m'), 'amount' => 800.00, 'status' => 'posted']);

        // 6) Super Admin deletes the first-half approved line -> reverses M3..M1 posted rent back to unpaid!
        $this->actingAsScoped($super)
            ->deleteJson(route('salary-sheets.month.line.destroy', [$m1->format('Y-m'), $lineFirst->id]))
            ->assertOk();

        $this->assertDatabaseMissing('salary_sheet_rents', ['salary_sheet_line_id' => $lineFirst->id]);

        // Now second half of M1 still exists in DB, or previewing first half of M1 sees ₹1,500 pending again!
        $this->actingAsScoped($hr)->get(route('salary-sheets.index', [
            'department_id' => $org['department']->id,
            'starts_on' => $firstHalfStart,
            'ends_on' => $firstHalfEnd,
        ]))->assertOk()
            ->assertSee('+ ₹1,500.00');
    }

    public function test_piece_employee_supports_rent_payout_with_zero_piece_pay_and_pending_line_adjustment(): void
    {
        $org = $this->makeCompany('RPCE');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $mPrev = Carbon::today()->subMonthsNoOverflow(1)->startOfMonth();
        $piece = $this->makeEmployee($org, 'RP01');
        $piece->update([
            'salary_type' => 'piece',
            'joining_date' => $mPrev->toDateString(),
        ]);

        EmployeeRent::query()->create([
            'employee_id' => $piece->id,
            'monthly_amount' => 700,
            'effective_month' => $mPrev->format('Y-m'),
            'effective_from' => $mPrev->toDateString(),
        ]);

        $starts = $mPrev->toDateString();
        $ends = $mPrev->copy()->endOfMonth()->toDateString();

        // 1) Blank piece amount still blocked with explicit message.
        $this->actingAsScoped($hr)->postJson(route('salary-sheets.confirm'), [
            'starts_on' => $starts,
            'ends_on' => $ends,
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$piece->id],
            'rent_amounts' => [$piece->id => 700],
        ])->assertStatus(422);

        // 2) Creating a pending sheet with explicit 0 piece amount + rent 700 works and can be adjusted before destroy.
        $this->actingAsScoped($hr)->post(route('salary-sheets.store'), [
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$piece->id],
            'starts_on' => $starts,
            'ends_on' => $ends,
            'piece_amounts' => [$piece->id => 0],
            'rent_amounts' => [$piece->id => 700],
        ])->assertRedirect();

        $sheet = SalarySheet::query()->latest('id')->firstOrFail();
        $line = SalarySheetLine::query()->where('salary_sheet_id', $sheet->id)->where('employee_id', $piece->id)->firstOrFail();
        $this->assertSame(0.0, (float) $line->earned);
        $this->assertSame(700.0, (float) $line->rent);
        $this->assertSame(700.0, (float) $line->net);

        // 3) Admin can adjust rent on pending line (e.g. partial ₹500 -> remaining ₹200 still pending in that month).
        $this->actingAsScoped($hr)->postJson(route('salary-sheets.line.rent', [$sheet, $line]), [
            'amount' => 500,
        ])->assertOk();

        $line->refresh();
        $this->assertSame(500.0, (float) $line->rent);
        $this->assertSame(500.0, (float) $line->net);

        // 4) Deleting the pending sheet clears planned rent allocations cleanly.
        $this->actingAsScoped($hr)->delete(route('salary-sheets.destroy', $sheet))->assertRedirect();
        $this->assertDatabaseMissing('salary_sheet_rents', ['salary_sheet_line_id' => $line->id]);

        // 5) Direct Confirm & Approve with explicit 0 piece pay & ₹700 rent pays ₹700 net cleanly.
        $confirm = $this->actingAsScoped($hr)->postJson(route('salary-sheets.confirm'), [
            'starts_on' => $starts,
            'ends_on' => $ends,
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$piece->id],
            'piece_amounts' => [$piece->id => 0],
            'rent_amounts' => [$piece->id => 700],
        ])->assertOk();

        $approvedLine = SalarySheetLine::query()
            ->where('salary_sheet_id', (int) $confirm->json('sheet_id'))
            ->where('employee_id', $piece->id)
            ->firstOrFail();
        $this->assertSame(700.0, (float) $approvedLine->rent);
        $this->assertSame(700.0, (float) $approvedLine->net);
    }

    public function test_future_rent_never_applies_to_past_months_and_switches_only_from_chosen_month(): void
    {
        $org = $this->makeCompany('RFUT');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $now = Carbon::today()->startOfMonth();
        $twoAgo = $now->copy()->subMonthsNoOverflow(2);
        $oneAgo = $now->copy()->subMonthsNoOverflow(1);
        $nextMonth = $now->copy()->addMonthsNoOverflow(1);
        $twoAhead = $now->copy()->addMonthsNoOverflow(2);

        // Employee joined way earlier (4 months ago); opening edit/hours form must default effective_month to CURRENT month, not joining_date.
        $pastEmp = $this->makeEmployee($org, 'RF01');
        $pastEmp->update(['joining_date' => $now->copy()->subMonthsNoOverflow(4)->toDateString()]);

        $this->actingAsScoped($hr)->get(route('hours-pay.show', $pastEmp))
            ->assertOk()
            ->assertSee('name="effective_month" value="'.$now->format('Y-m').'"', false);

        // 1) Creating employee with a FUTURE month rent (nextMonth = 600) must leave past & current months at 0.
        $this->actingAsScoped($hr)->post(route('employees.store'), [
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'first_name' => 'Future',
            'last_name' => 'Only',
            'joining_date' => $twoAgo->toDateString(),
            'salary_type' => 'hours',
            'gross_monthly' => 15000,
            'monthly_rent' => 600,
            'rent_effective_month' => $nextMonth->format('Y-m'),
        ])->assertSessionHasNoErrors();

        $futureOnly = Employee::query()->where('first_name', 'Future')->firstOrFail();
        $rentService = app(\App\Services\Operations\EmployeeRentService::class);

        $this->assertSame(0.0, $rentService->partitionForEmployees(collect([$futureOnly]), $oneAgo->copy()->endOfMonth())[$futureOnly->id]['total_pending']);
        $this->assertSame(0.0, $rentService->partitionForEmployees(collect([$futureOnly]), $now->copy()->endOfMonth())[$futureOnly->id]['total_pending']);
        $this->assertSame(600.0, $rentService->partitionForEmployees(collect([$futureOnly]), $nextMonth->copy()->endOfMonth())[$futureOnly->id]['total_pending']);
        $this->actingAsScoped($hr)->get(route('hours-pay.show', $futureOnly))
            ->assertOk()
            ->assertSee('Upcoming: ₹600.00 from '.$nextMonth->format('M Y'));

        // 2) Setting oneAgo (e.g. Dec 2026) = 500 AND nextMonth (e.g. Feb 2027) = 600:
        //    - twoAgo (Nov 2026) => 0
        //    - oneAgo (Dec 2026) => 500
        //    - now    (Jan 2027) => 500 (same until nextMonth)
        //    - nextMonth (Feb 2027) => 600
        //    - twoAhead  (Mar 2027) => 600
        $emp = $this->makeEmployee($org, 'RF02');
        $emp->update(['joining_date' => $now->copy()->subMonthsNoOverflow(5)->toDateString()]);
        $rentService->saveRevision($emp, 500, $oneAgo->format('Y-m'));
        $rentService->saveRevision($emp, 600, $nextMonth->format('Y-m'));

        $this->assertSame(0.0, $rentService->partitionForEmployees(collect([$emp]), $twoAgo->copy()->endOfMonth())[$emp->id]['total_pending']);
        $this->assertSame(500.0, $rentService->partitionForEmployees(collect([$emp]), $oneAgo->copy()->endOfMonth())[$emp->id]['total_pending']);
        $janPart = $rentService->partitionForEmployees(collect([$emp]), $now->copy()->endOfMonth())[$emp->id];
        $this->assertSame(500.0, $janPart['current_rate']);
        $this->assertSame(1000.0, $janPart['total_pending']); // oneAgo 500 + now 500; future 600 NOT added

        $febPart = $rentService->partitionForEmployees(collect([$emp]), $nextMonth->copy()->endOfMonth())[$emp->id];
        $this->assertSame(600.0, $febPart['current_rate']);
        $this->assertSame(1600.0, $febPart['total_pending']); // 500 + 500 + 600

        $marPart = $rentService->partitionForEmployees(collect([$emp]), $twoAhead->copy()->endOfMonth())[$emp->id];
        $this->assertSame(600.0, $marPart['current_rate']);
        $this->assertSame(2200.0, $marPart['total_pending']); // 500 + 500 + 600 + 600
    }

    public function test_manager_can_add_rent_for_subordinates_via_edit_and_role_permission_controls_access(): void
    {
        $org = $this->makeCompany('MGR');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();

        // 1) Employee Rent permission module is visible on Roles & Permissions edit page.
        $this->actingAsScoped($hr)
            ->get(route('roles.edit', $managerRole))
            ->assertOk()
            ->assertSee('Employee Rent')
            ->assertSee('Add &amp; Edit', false);
        $this->assertTrue(Permission::query()->where('slug', 'employee_rent.view')->exists());
        $this->assertTrue(Permission::query()->where('slug', 'employee_rent.edit')->exists());

        $managerEmp = $this->makeEmployee($org, 'MGR01');
        $managerEmp->update(['role_id' => $managerRole->id]);
        $directChild = $this->makeEmployee($org, 'SUB01', $managerEmp->id);
        $directChild->update(['first_name' => 'Kiran', 'last_name' => 'Joshi', 'salary_type' => 'piece']);
        $grandChild = $this->makeEmployee($org, 'SUB02', $directChild->id);
        $grandChild->update(['first_name' => 'Dipak', 'last_name' => 'Kumar', 'salary_type' => 'hours']);
        $outsider = $this->makeEmployee($org, 'OUT01');

        $managerUser = $this->makeUser('manager', $org['company']);
        $managerEmp->update(['user_id' => $managerUser->id]);
        $managerUser = $managerUser->fresh();

        $ym = Carbon::today()->format('Y-m');

        // 2) Manager opens subordinate Employee profile -> sees Edit rent button and editable Monthly rent card.
        $this->actingAsScoped($managerUser)
            ->get(route('employees.show', $directChild))
            ->assertOk()
            ->assertSee('Edit rent')
            ->assertSee(route('hours-pay.employees.rent', $directChild), false);

        // 3) Manager opens subordinate Edit page -> enters Rent edit mode (profile read-only, rent editable).
        $this->actingAsScoped($managerUser)
            ->get(route('employees.edit', $directChild))
            ->assertOk()
            ->assertSee('Rent edit mode')
            ->assertSee('pay_changes[rent]', false)
            ->assertSee(route('hours-pay.employees.rent', $directChild), false)
            ->assertDontSee('name="gross_monthly"', false);

        // 4) Saving via Employee Edit (PUT employees.update with pay_changes[rent]) saves rent without letting manager mutate HR name.
        $this->actingAsScoped($managerUser)
            ->putJson(route('employees.update', $directChild), [
                'first_name' => 'TamperedName',
                'pay_changes' => [
                    'rent' => http_build_query([
                        'monthly_amount' => '750',
                        'effective_month' => $ym,
                        'note' => 'Subordinate room rent',
                    ]),
                ],
            ])
            ->assertOk();

        $this->assertSame('Kiran', $directChild->fresh()->first_name);
        $this->assertDatabaseHas('employee_rents', [
            'employee_id' => $directChild->id,
            'monthly_amount' => 750.00,
            'effective_month' => $ym,
        ]);

        // 5) Nested subordinate (grandchild under manager) also works via direct Hours & Pay rent endpoint.
        $this->actingAsScoped($managerUser)
            ->postJson(route('hours-pay.employees.rent', $grandChild), [
                'monthly_amount' => 600,
                'effective_month' => $ym,
                'note' => 'Nested report rent',
            ])
            ->assertOk();

        $this->assertDatabaseHas('employee_rents', [
            'employee_id' => $grandChild->id,
            'monthly_amount' => 600.00,
            'effective_month' => $ym,
        ]);

        // 6) Manager CANNOT add/edit rent for themselves or an outsider outside their reporting tree.
        $this->actingAsScoped($managerUser)->get(route('employees.edit', $managerEmp))->assertForbidden();
        $this->actingAsScoped($managerUser)->postJson(route('hours-pay.employees.rent', $managerEmp), [
            'monthly_amount' => 9999,
            'effective_month' => $ym,
        ])->assertForbidden();
        $this->actingAsScoped($managerUser)->get(route('employees.edit', $outsider))->assertNotFound();
        $this->actingAsScoped($managerUser)->postJson(route('hours-pay.employees.rent', $outsider), [
            'monthly_amount' => 500,
            'effective_month' => $ym,
        ])->assertNotFound();

        // 7) Detaching employee_rent.edit from Manager role immediately revokes Edit/Rent access (kept View-only if employee_rent.view remains).
        $rentEditPermId = Permission::query()->where('slug', 'employee_rent.edit')->value('id');
        $managerRole->permissions()->detach($rentEditPermId);

        $this->actingAsScoped($managerUser->fresh())->get(route('employees.edit', $directChild))->assertForbidden();
        $this->actingAsScoped($managerUser->fresh())->postJson(route('hours-pay.employees.rent', $directChild), [
            'monthly_amount' => 888,
            'effective_month' => $ym,
        ])->assertForbidden();
        $this->actingAsScoped($managerUser->fresh())
            ->get(route('employees.show', $directChild))
            ->assertOk()
            ->assertSee('View only')
            ->assertDontSee('Edit rent');
    }

    private function fillRangePunches(Employee $employee, Carbon $from, Carbon $to): void
    {
        $cursor = $from->copy();
        while ($cursor->lte($to)) {
            if (! $cursor->isSunday()) {
                AttendanceDay::query()->updateOrCreate(
                    ['employee_id' => $employee->id, 'work_date' => $cursor->toDateString()],
                    [
                        'in_at' => $cursor->copy()->setTime(9, 0),
                        'out_at' => $cursor->copy()->setTime(18, 0),
                        'worked_minutes' => 540,
                        'status' => 'present',
                        'source' => 'device',
                    ]
                );
            }
            $cursor->addDay();
        }
    }
}
