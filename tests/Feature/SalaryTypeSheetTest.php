<?php

namespace Tests\Feature;

use App\Models\EmployeeSalary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class SalaryTypeSheetTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_piece_employees_require_salary_before_generate_and_support_mixed_sheet_and_attendance_list(): void
    {
        $org = $this->makeCompany('STY');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $ready = $this->makeEmployee($org, 'RDY');
        $piece = $this->makeEmployee($org, 'PCE');
        $piece->update(['salary_type' => 'piece']);
        $noPay = $this->makeEmployee($org, 'NOP');
        EmployeeSalary::query()->create([
            'employee_id' => $ready->id,
            'gross_monthly' => 20000,
            'effective_from' => '2026-11-01',
        ]);

        // Index uses a single range date picker (with hidden starts_on/ends_on) and direct Salary field (no Pieces/Rate inputs).
        $index = $this->actingAsScoped($hr)
            ->get(route('salary-sheets.index', ['department_id' => $org['department']->id]))
            ->assertOk()
            ->assertSee('id="sgDateRange"', false)
            ->assertSee('id="sgStartsOn"', false)
            ->assertSee('id="sgEndsOn"', false)
            ->assertSee('type="hidden" name="starts_on"', false)
            ->assertSee('type="hidden" name="ends_on"', false)
            ->assertSee('piece_amounts['.$piece->id.']', false)
            ->assertSee(now()->startOfMonth()->toDateString(), false)
            ->assertSee(now()->toDateString(), false)
            ->assertSee(route('hours-pay.show', $noPay), false)
            ->assertDontSee('id="sgMonth"', false)
            ->assertDontSee('piece_counts[', false)
            ->assertDontSee('piece_rates[', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/name="employee_ids\[\]"\s+value="'.$ready->id.'"[^>]*checked/', $index);
        $this->assertDoesNotMatchRegularExpression('/name="employee_ids\[\]"\s+value="'.$piece->id.'"[^>]*checked/', $index);

        // Attendance list button route still works directly for piece-only employees without salary.
        $query = [
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-07',
            'department_id' => $org['department']->id,
            'employee_ids' => [$piece->id],
        ];

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.attendance', $query))
            ->assertOk()
            ->assertSee('Attendance list')
            ->assertSee('PCE')
            ->assertSee('no salary amounts')
            ->assertDontSee('Net pay')
            ->assertDontSee('Monthly')
            ->assertDontSee('Earned')
            ->assertSee('Excel')
            ->assertSee('PDF')
            ->assertSee('Gate pass')
            ->assertSee('Early Leave');

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.attendance.excel', $query))
            ->assertOk()
            ->assertHeader('content-disposition');

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.attendance.pdf', $query))
            ->assertOk();

        // Checked piece-based employee without piece salary must fail validation asking to add salary first.
        $this->actingAsScoped($hr)
            ->post(route('salary-sheets.store'), [
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-07',
                'department_id' => $org['department']->id,
                'employee_ids' => [$ready->id, $piece->id],
            ])
            ->assertSessionHasErrors(['employee_ids', 'piece_amounts.'.$piece->id]);

        // Hours-based employee without monthly salary still fails validation.
        $this->actingAsScoped($hr)
            ->post(route('salary-sheets.store'), [
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-07',
                'department_id' => $org['department']->id,
                'employee_ids' => [$noPay->id],
            ])
            ->assertSessionHasErrors('employee_ids');

        // Mixed Hours + Piece generation with direct piece salary creates ONE sheet with both people.
        $this->actingAsScoped($hr)
            ->post(route('salary-sheets.store'), [
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-07',
                'department_id' => $org['department']->id,
                'employee_ids' => [$ready->id, $piece->id],
                'piece_amounts' => [$piece->id => 6000],
            ])
            ->assertRedirect();

        $sheet = \App\Models\SalarySheet::query()->latest('id')->firstOrFail();
        $this->assertDatabaseHas('salary_sheet_lines', ['salary_sheet_id' => $sheet->id, 'employee_id' => $ready->id]);
        $this->assertDatabaseHas('salary_sheet_lines', ['salary_sheet_id' => $sheet->id, 'employee_id' => $piece->id, 'earned' => 6000, 'net' => 6000]);

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.show', $sheet))
            ->assertOk()
            ->assertSee('Piece based')
            ->assertSee('Hours based')
            ->assertSee('6,000');

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.excel', $sheet))
            ->assertOk()
            ->assertHeader('content-disposition');

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.pdf', $sheet))
            ->assertOk();
    }

    public function test_the_first_page_of_the_full_download_lists_bank_details_and_net_only(): void
    {
        $org = $this->makeCompany('SUM');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $banked = $this->makeEmployee($org, 'SM1');
        $unbanked = $this->makeEmployee($org, 'SM2');
        foreach ([$banked, $unbanked] as $person) {
            $person->update(['salary_type' => 'piece']);
        }
        \App\Models\EmployeeBankAccount::query()->create([
            'employee_id' => $banked->id,
            'beneficiary_name' => 'Alpha Account Holder',
            'bank_name' => 'State Bank',
            'account_number' => '0012345678901234',
            'account_last4' => '1234',
            'ifsc' => 'SBIN0001234',
            'effective_from' => '2026-11-01',
            'is_active' => true,
        ]);

        $this->actingAsScoped($hr)
            ->post(route('salary-sheets.store'), [
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-07',
                'department_id' => $org['department']->id,
                'employee_ids' => [$banked->id, $unbanked->id],
                'piece_amounts' => [$banked->id => 6000, $unbanked->id => 4000],
            ])
            ->assertRedirect();
        $sheet = \App\Models\SalarySheet::query()->latest('id')->firstOrFail();

        $binary = $this->actingAsScoped($hr)->get(route('salary-sheets.excel', $sheet))->assertOk()->streamedContent();
        $path = tempnam(sys_get_temp_dir(), 'sum');
        file_put_contents($path, $binary);
        $tab = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getSheetByName('Summary');
        unlink($path);

        $this->assertSame(
            ['Code', 'Name', 'Bank', 'IFSC Code', 'Account No.', 'Acc. Holder Name', 'Net Salary'],
            $tab->rangeToArray('A4:G4')[0]
        );
        $this->assertSame('G', $tab->getHighestColumn());
        $rows = collect($tab->rangeToArray('A5:G6', null, false, false))->keyBy(0);
        $this->assertSame(
            ['State Bank', 'SBIN0001234', '0012345678901234', 'Alpha Account Holder'],
            array_slice($rows['SM1'], 2, 4)
        );
        $this->assertEquals(6000, $rows['SM1'][6]);
        $this->assertSame('', (string) $rows['SM2'][4]);
        $this->assertEquals(10000, $tab->getCell('G7')->getCalculatedValue());

        $sheet->load(['lines.employee.activeBankAccount', 'company']);
        $html = view('operations.salary-sheets.print', ['sheet' => $sheet])->render();
        $first = strstr(strstr($html, '<table class="roster">'), '</table>', true);
        $this->assertStringContainsString('Acc. Holder Name', $first);
        $this->assertStringContainsString('0012345678901234', $first);
        $this->assertStringContainsString('10,000', $first);
        $this->assertStringNotContainsString('Attended', $first);

        $this->actingAsScoped($hr)->get(route('salary-sheets.pdf', $sheet))->assertOk();
    }

    public function test_approved_sheet_unlocks_clean_payout_excel_for_bank_transfer(): void
    {
        $org = $this->makeCompany('PAY');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);
        $one = $this->makeEmployee($org, 'BK1');
        $two = $this->makeEmployee($org, 'BK2');
        $two->update(['salary_type' => 'piece']);

        \App\Models\EmployeeBankAccount::query()->create([
            'employee_id' => $one->id,
            'beneficiary_name' => 'Alpha Account Holder',
            'bank_name' => 'State Bank',
            'account_number' => '0012345678901234',
            'account_last4' => '1234',
            'ifsc' => 'SBIN0001234',
            'effective_from' => '2026-11-01',
            'is_active' => true,
        ]);
        \App\Models\EmployeeBankAccount::query()->create([
            'employee_id' => $two->id,
            'beneficiary_name' => 'Beta Holder',
            'bank_name' => 'HDFC Bank',
            'account_number' => '50100987654321',
            'account_last4' => '4321',
            'ifsc' => 'HDFC0000456',
            'effective_from' => '2026-11-01',
            'is_active' => true,
        ]);

        $sheet = \App\Models\SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'created_by' => $hr->id,
            'title' => '7D Department',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-07',
            'status' => 'pending',
        ]);
        \App\Models\SalarySheetLine::query()->create([
            'salary_sheet_id' => $sheet->id,
            'employee_id' => $one->id,
            'earned' => 15000,
            'net' => 14500.50,
            'days' => [],
            'breakdown' => ['salary_type' => 'hours', 'cutoff' => 500],
        ]);
        \App\Models\SalarySheetLine::query()->create([
            'salary_sheet_id' => $sheet->id,
            'employee_id' => $two->id,
            'earned' => 6200,
            'net' => 6200,
            'days' => [],
            'breakdown' => ['salary_type' => 'piece', 'piece_count' => 124],
        ]);

        // Pending sheet cannot download payout Excel and month has no approved summary row yet.
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.index'))
            ->assertOk()
            ->assertDontSee(route('salary-sheets.month.payout', '2026-11'), false)
            ->assertDontSee(route('salary-sheets.payout-excel', $sheet), false);
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.payout-excel', $sheet))
            ->assertStatus(422);

        // Approve the sheet.
        $this->actingAsScoped($accounts)
            ->postJson(route('salary-sheets.approve', $sheet))
            ->assertOk()
            ->assertJsonPath('payout_url', route('salary-sheets.payout-excel', $sheet));

        // Monthly summary buttons & sheet detail Payout Excel are now visible.
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.index'))
            ->assertOk()
            ->assertSee(route('salary-sheets.month.kotak', '2026-11'), false)
            ->assertSee(route('salary-sheets.month.other', '2026-11'), false)
            ->assertSee(route('salary-sheets.month.payout', '2026-11'), false)
            ->assertSee('Payout Excel');
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.show', $sheet))
            ->assertOk()
            ->assertSee(route('salary-sheets.payout-excel', $sheet), false);

        // Download payout Excel and verify exact 6 columns & contents.
        $response = $this->actingAsScoped($hr)
            ->get(route('salary-sheets.payout-excel', $sheet));
        $response->assertOk();

        ob_start();
        $response->sendContent();
        $binary = ob_get_clean();

        $tmp = tempnam(sys_get_temp_dir(), 'payout_');
        file_put_contents($tmp, $binary);
        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
            $tab = $book->getActiveSheet();
            $this->assertSame(1, $book->getSheetCount());
            $this->assertSame('Employee Code', $tab->getCell('A1')->getValue());
            $this->assertSame('Name', $tab->getCell('B1')->getValue());
            $this->assertSame('IFSC Code', $tab->getCell('C1')->getValue());
            $this->assertSame('Account Holder Name', $tab->getCell('D1')->getValue());
            $this->assertSame('Account Number', $tab->getCell('E1')->getValue());
            $this->assertSame('Net Salary', $tab->getCell('F1')->getValue());
            $this->assertNull($tab->getCell('G1')->getValue());

            $this->assertSame($one->employee_code, $tab->getCell('A2')->getValue());
            $this->assertSame('SBIN0001234', $tab->getCell('C2')->getValue());
            $this->assertSame('Alpha Account Holder', $tab->getCell('D2')->getValue());
            $this->assertSame('0012345678901234', (string) $tab->getCell('E2')->getValue());
            $this->assertSame(14501.0, (float) $tab->getCell('F2')->getValue());

            $this->assertSame($two->employee_code, $tab->getCell('A3')->getValue());
            $this->assertSame('HDFC0000456', $tab->getCell('C3')->getValue());
            $this->assertSame('Beta Holder', $tab->getCell('D3')->getValue());
            $this->assertSame('50100987654321', (string) $tab->getCell('E3')->getValue());
            $this->assertSame(6200.0, (float) $tab->getCell('F3')->getValue());
        } finally {
            @unlink($tmp);
        }

        // Single-person approved sheet also exports the same clean 6-column Payout Excel.
        $singleSheet = \App\Models\SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'created_by' => $hr->id,
            'title' => 'Single Piece Person',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-07',
            'status' => 'approved',
        ]);
        \App\Models\SalarySheetLine::query()->create([
            'salary_sheet_id' => $singleSheet->id,
            'employee_id' => $two->id,
            'earned' => 4500,
            'net' => 4500,
            'days' => [],
            'breakdown' => ['salary_type' => 'piece'],
        ]);

        $singleResp = $this->actingAsScoped($hr)
            ->get(route('salary-sheets.payout-excel', $singleSheet));
        $singleResp->assertOk();
        ob_start();
        $singleResp->sendContent();
        $singleBin = ob_get_clean();
        $singleTmp = tempnam(sys_get_temp_dir(), 'payout_single_');
        file_put_contents($singleTmp, $singleBin);
        try {
            $singleBook = \PhpOffice\PhpSpreadsheet\IOFactory::load($singleTmp);
            $singleTab = $singleBook->getActiveSheet();
            $this->assertSame($two->employee_code, $singleTab->getCell('A2')->getValue());
            $this->assertSame('50100987654321', (string) $singleTab->getCell('E2')->getValue());
            $this->assertSame(4500.0, (float) $singleTab->getCell('F2')->getValue());
            $this->assertNull($singleTab->getCell('A3')->getValue());
        } finally {
            @unlink($singleTmp);
        }
    }

    public function test_piece_based_person_cannot_save_monthly_salary(): void
    {
        $org = $this->makeCompany('PCS');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'PC1');
        $employee->update(['salary_type' => 'piece']);

        $this->actingAsScoped($hr)
            ->postJson(route('hours-pay.employees.salary', $employee), [
                'gross_monthly' => 15000,
                'effective_from' => '2026-11-01',
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('employee_salaries', ['employee_id' => $employee->id]);
    }

    public function test_employee_form_requires_salary_type(): void
    {
        $org = $this->makeCompany('FRM');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->post(route('employees.store'), [
                'department_id' => $org['department']->id,
                'employee_type_id' => $org['type']->id,
                'employment_status_id' => $org['status']->id,
                'first_name' => 'Kiran',
                'last_name' => 'Shah',
                'joining_date' => '2026-04-01',
            ])
            ->assertSessionHasErrors('salary_type');
    }

    public function test_salary_sheet_row_can_be_deleted(): void
    {
        $org = $this->makeCompany('DEL');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $person = $this->makeEmployee($org, 'D1');
        $sheet = \App\Models\SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'title' => 'Delete me',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-07',
            'status' => 'pending',
        ]);
        \App\Models\SalarySheetLine::query()->create([
            'salary_sheet_id' => $sheet->id,
            'employee_id' => $person->id,
            'earned' => 1000,
            'net' => 1000,
            'days' => [],
            'breakdown' => [],
        ]);

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.show', $sheet))
            ->assertOk()
            ->assertSee('Delete me', false);

        $this->actingAsScoped($hr)
            ->delete(route('salary-sheets.destroy', $sheet))
            ->assertRedirect(route('salary-sheets.index'));

        $this->assertDatabaseMissing('salary_sheets', ['id' => $sheet->id]);
        $this->assertDatabaseMissing('salary_sheet_lines', ['salary_sheet_id' => $sheet->id]);
    }

    public function test_piece_batch_attendance_summaries_match_pay_day_math_range(): void
    {
        $org = $this->makeCompany('BAT');
        $pieceOne = $this->makeEmployee($org, 'PB1');
        $pieceTwo = $this->makeEmployee($org, 'PB2');
        $pieceOne->update(['salary_type' => 'piece']);
        $pieceTwo->update(['salary_type' => 'piece']);

        \App\Models\AttendanceDay::query()->create([
            'employee_id' => $pieceOne->id,
            'work_date' => '2026-11-02',
            'punch_in' => '09:05:00',
            'punch_out' => '18:00:00',
            'minutes_worked' => 535,
            'status' => 'present',
        ]);
        \App\Models\AttendanceDay::query()->create([
            'employee_id' => $pieceTwo->id,
            'work_date' => '2026-11-02',
            'punch_in' => '09:00:00',
            'punch_out' => '18:00:00',
            'minutes_worked' => 540,
            'status' => 'present',
        ]);

        $from = \Carbon\Carbon::parse('2026-11-02')->startOfDay();
        $to = \Carbon\Carbon::parse('2026-11-04')->startOfDay();
        $math = app(\App\Services\Operations\PayDayMath::class);

        $batch = $math->pieceAttendanceSummaries(collect([$pieceOne, $pieceTwo]), $from, $to);
        $singleOne = $math->range($pieceOne, $from, $to, true);

        $this->assertSame(
            collect($singleOne['days'])->filter(fn ($cell) => ($cell['status'] ?? '') === 'P')->count(),
            $batch[$pieceOne->id]['present']
        );
        $this->assertSame((float) $singleOne['absence_days'], $batch[$pieceOne->id]['absent']);
        $this->assertSame((int) $singleOne['attended_minutes'], $batch[$pieceOne->id]['attended_minutes']);
        $this->assertSame(540, $batch[$pieceTwo->id]['attended_minutes']);
    }

    public function test_generate_warns_when_a_pending_sheet_already_covers_the_same_people(): void
    {
        $org = $this->makeCompany('OVL');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $ready = $this->makeEmployee($org, 'OVL1');
        EmployeeSalary::query()->create([
            'employee_id' => $ready->id,
            'gross_monthly' => 20000,
            'effective_from' => '2026-11-01',
        ]);

        $payload = [
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-07',
            'department_id' => $org['department']->id,
            'employee_ids' => [$ready->id],
        ];

        $this->actingAsScoped($hr)->post(route('salary-sheets.store'), $payload)->assertRedirect();
        $this->actingAsScoped($hr)
            ->from(route('salary-sheets.index'))
            ->post(route('salary-sheets.store'), $payload)
            ->assertRedirect(route('salary-sheets.index'))
            ->assertSessionHasErrors('overlap');

        $this->actingAsScoped($hr)
            ->post(route('salary-sheets.store'), $payload + ['overlap_ok' => 1])
            ->assertRedirect();
        $this->assertSame(2, \App\Models\SalarySheet::query()->count());
    }

    public function test_approved_sheet_stays_frozen_and_asks_to_regenerate_after_salary_changes(): void
    {
        $org = $this->makeCompany('FRZ');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);
        $ready = $this->makeEmployee($org, 'FRZ1');
        EmployeeSalary::query()->create([
            'employee_id' => $ready->id,
            'gross_monthly' => 20000,
            'effective_from' => '2026-11-01',
        ]);

        $this->actingAsScoped($hr)->post(route('salary-sheets.store'), [
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-07',
            'department_id' => $org['department']->id,
            'employee_ids' => [$ready->id],
        ])->assertRedirect();

        $sheet = \App\Models\SalarySheet::query()->latest('id')->firstOrFail();
        $frozen = (float) $sheet->lines()->value('net');
        $this->actingAsScoped($accounts)->postJson(route('salary-sheets.approve', $sheet))->assertOk();

        EmployeeSalary::query()->create([
            'employee_id' => $ready->id,
            'gross_monthly' => 30000,
            'effective_from' => '2026-11-01',
        ]);

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.show', $sheet))
            ->assertOk()
            ->assertSee('Needs regenerate')
            ->assertSee('Prepare bank file');
        $this->assertSame($frozen, (float) $sheet->fresh()->lines()->value('net'));
    }

    public function test_salary_sheets_support_multi_select_and_all_departments(): void
    {
        $org = $this->makeCompany('MLT');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $deptA = $org['department'];
        $deptB = \App\Models\Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Bonding',
            'code' => 'BND',
            'is_active' => true,
        ]);
        $deptC = \App\Models\Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Lamination',
            'code' => 'LAM',
            'is_active' => true,
        ]);

        $empA = $this->makeEmployee($org, 'MLTA1');
        $empA->update(['department_id' => $deptA->id, 'salary_type' => \App\Models\Employee::SALARY_HOURS]);
        EmployeeSalary::query()->create(['employee_id' => $empA->id, 'gross_monthly' => 18000, 'effective_from' => '2026-11-01']);

        $empB = $this->makeEmployee($org, 'MLTB1');
        $empB->update(['department_id' => $deptB->id, 'salary_type' => \App\Models\Employee::SALARY_PIECE]);

        $empC = $this->makeEmployee($org, 'MLTC1');
        $empC->update(['department_id' => $deptC->id, 'salary_type' => \App\Models\Employee::SALARY_HOURS]);
        EmployeeSalary::query()->create(['employee_id' => $empC->id, 'gross_monthly' => 21000, 'effective_from' => '2026-11-01']);

        // 1) UI shows multi-select with All Departments and Select all button
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.index'))
            ->assertOk()
            ->assertSee('All Departments')
            ->assertSee('Select all')
            ->assertSee('department_ids[]', false);

        // 2) Picking multiple departments returns people across only those departments with dept badge
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.people', [
                'department_ids' => [$deptA->id, $deptB->id],
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-07',
            ]))
            ->assertOk()
            ->assertSee('MLTA1')
            ->assertSee('MLTB1')
            ->assertDontSee('MLTC1')
            ->assertSee('Bonding');

        // 3) Picking All Departments returns all 3 employees
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.people', [
                'department_ids' => ['all'],
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-07',
            ]))
            ->assertOk()
            ->assertSee('MLTA1')
            ->assertSee('MLTB1')
            ->assertSee('MLTC1');

        // 4) Piece Excel import across All Departments matches piece employees from any selected dept
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $ws = $book->getActiveSheet();
        $ws->setCellValue('A1', 'Employee ID');
        $ws->setCellValue('B1', 'Net Salary');
        $ws->setCellValue('A2', 'MLTB1');
        $ws->setCellValue('B2', 5400);
        $tmp = tempnam(sys_get_temp_dir(), 'piece_all_').'.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmp);
        try {
            $file = new \Illuminate\Http\UploadedFile($tmp, 'piece.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $this->actingAsScoped($hr)
                ->postJson(route('salary-sheets.piece-import'), [
                    'department_ids' => ['all'],
                    'starts_on' => '2026-11-01',
                    'ends_on' => '2026-11-07',
                    'file' => $file,
                ])
                ->assertOk()
                ->assertJsonPath('applied.0.code', 'MLTB1');
        } finally {
            @unlink($tmp);
        }

        // 5) Attendance list + Excel + PDF work cleanly with All Departments
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.attendance', [
                'department_ids' => ['all'],
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-03',
                'employee_ids' => [$empA->id, $empC->id],
            ]))
            ->assertOk()
            ->assertSee('All Departments')
            ->assertSee('MLTA1')
            ->assertSee('MLTC1');

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.attendance.excel', [
                'department_ids' => ['all'],
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-03',
                'employee_ids' => [$empA->id, $empC->id],
            ]))
            ->assertOk();

        // 6) Generate combined sheet across All Departments
        $this->actingAsScoped($hr)
            ->post(route('salary-sheets.store'), [
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-07',
                'department_ids' => ['all'],
                'employee_ids' => [$empA->id, $empB->id, $empC->id],
                'piece_amounts' => [$empB->id => 5400],
            ])
            ->assertRedirect();

        $sheet = \App\Models\SalarySheet::query()->latest('id')->firstOrFail();
        $this->assertNull($sheet->department_id);
        $this->assertSame('All Departments', $sheet->title);
        $this->assertSame(3, $sheet->lines()->count());

        // 7) Overlap guard still warns when a single-dept sheet overlaps an All-Departments sheet
        $this->actingAsScoped($hr)
            ->post(route('salary-sheets.store'), [
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-07',
                'department_ids' => [$deptA->id],
                'employee_ids' => [$empA->id],
            ])
            ->assertSessionHasErrors('overlap');
    }

    public function test_salary_sheet_live_preview_shows_totals_type_filter_advance_partition_carryover_ot_negative_net_and_view_modal(): void
    {
        $org = $this->makeCompany('LVP');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $approver = $this->makeUser('accounts', $org['company']);

        $creatorEmp = $this->makeEmployee($org, 'CRE01');
        $creatorEmp->update(['user_id' => $hr->id]);
        $approverEmp = $this->makeEmployee($org, 'APR01');
        $approverEmp->update(['user_id' => $approver->id]);

        $hoursEmp = $this->makeEmployee($org, 'LVP01');
        $hoursEmp->update(['joining_date' => '2026-10-01']);
        EmployeeSalary::query()->create([
            'employee_id' => $hoursEmp->id,
            'gross_monthly' => 15000,
            'effective_from' => '2026-10-01',
        ]);
        // Overtime attendance on 2026-12-03 (09:00 to 20:00 -> 2h extra OT for default 09:00-18:00 shift).
        \App\Models\AttendanceDay::query()->create([
            'employee_id' => $hoursEmp->id,
            'work_date' => '2026-12-03',
            'punch_in' => '09:00:00',
            'punch_out' => '20:00:00',
            'minutes_worked' => 600,
            'status' => 'present',
            'source' => 'manual',
        ]);

        // Nov 5 advance of 5000 with 2000 recovered in Nov -> 3000 carryover pending into December.
        $novAdv = \App\Models\Advance::query()->create([
            'employee_id' => $hoursEmp->id,
            'created_by' => $hr->id,
            'decided_by' => $approver->id,
            'decided_at' => '2026-11-05 11:30:00',
            'title' => 'Nov Carryover',
            'amount' => 5000,
            'emi' => 5000,
            'balance' => 3000,
            'starts_on' => '2026-11-05',
            'status' => 'active',
        ]);
        $novSheet = \App\Models\SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'created_by' => $hr->id,
            'title' => 'November 2026',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-30',
            'status' => 'approved',
        ]);
        \App\Models\AdvanceRecovery::query()->create([
            'advance_id' => $novAdv->id,
            'salary_sheet_id' => $novSheet->id,
            'employee_id' => $hoursEmp->id,
            'opening_balance' => 5000,
            'default_amount' => 2000,
            'amount' => 2000,
            'closing_balance' => 3000,
            'status' => 'posted',
            'approved_by' => $approver->id,
            'posted_at' => '2026-11-30 18:00:00',
        ]);

        // Two Dec advances inside selected range (5000 + 2000 = 7000) -> Total open pending = 10,000.
        \App\Models\Advance::query()->create([
            'employee_id' => $hoursEmp->id,
            'created_by' => $hr->id,
            'decided_by' => $approver->id,
            'decided_at' => '2026-12-05 10:15:00',
            'title' => 'Dec Early Advance',
            'amount' => 5000,
            'emi' => 5000,
            'balance' => 5000,
            'starts_on' => '2026-12-05',
            'status' => 'active',
        ]);
        \App\Models\Advance::query()->create([
            'employee_id' => $hoursEmp->id,
            'created_by' => $hr->id,
            'decided_by' => $approver->id,
            'decided_at' => '2026-12-15 16:40:00',
            'title' => 'Dec Mid Advance',
            'amount' => 2000,
            'emi' => 2000,
            'balance' => 2000,
            'starts_on' => '2026-12-15',
            'status' => 'active',
        ]);

        $pieceEmp = $this->makeEmployee($org, 'LVP02');
        $pieceEmp->update(['salary_type' => 'piece']);
        // Piece worker with carryover 3000 -> default deduction makes Net Pay -3000.00 (red).
        \App\Models\Advance::query()->create([
            'employee_id' => $pieceEmp->id,
            'created_by' => $hr->id,
            'decided_by' => $approver->id,
            'decided_at' => '2026-11-20 09:00:00',
            'title' => 'Piece Advance',
            'amount' => 3000,
            'emi' => 3000,
            'balance' => 3000,
            'starts_on' => '2026-11-20',
            'status' => 'active',
        ]);

        // Index hides Hours & pay header link, Attendance list button, and commented Generate button.
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.index', [
                'department_id' => $org['department']->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertDontSee('id="sgGenerateBtn"', false)
            ->assertDontSee('id="sgAttendanceBtn"', false)
            ->assertDontSee('<a class="btn" href="'.route('hours-pay.index').'">Hours &amp; pay</a>', false)
            ->assertSee('Piece pay total')
            ->assertSee('Hours pay total')
            ->assertSee('id="sgTypeFilter"', false);

        // AJAX preview endpoint returns advance partition, carryover, creator/approver IDs, OT, negative net, and View buttons.
        $peopleHtml = $this->actingAsScoped($hr)
            ->get(route('salary-sheets.people', [
                'department_ids' => [$org['department']->id],
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertSee('− ₹10,000.00')
            ->assertSee('Dates: ₹7,000 · Prev: ₹3,000')
            ->assertSee('05 Dec 2026 · Dec Early Advance')
            ->assertSee('15 Dec 2026 · Dec Mid Advance')
            ->assertSee('05 Nov 2026 · Nov Carryover')
            ->assertSee('CRE01')
            ->assertSee('APR01')
            ->assertSee('name="advance_deductions['.$hoursEmp->id.']"', false)
            ->assertSee('value="10000.00"', false)
            ->assertSee('data-deduct-preset="3000.00"', false)
            ->assertSee('2h')
            ->assertSee('sg-net-pill js-row-net is-neg', false)
            ->assertSee('-₹3,000.00')
            ->assertSee('sg-view-btn', false)
            ->getContent();

        $this->assertStringContainsString('salary-sheets/open-employee', $peopleHtml);

        // Clicking View on a row creates/opens a single-employee sheet and redirects directly to /salary-sheets/{id}
        // with Approve, Edit deduction, Change net, Advance records & recovery ledger, and full day-by-day timing grid.
        $openResponse = $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.open-employee'), [
                'employee_id' => $hoursEmp->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-31',
                'advance_deduction' => 3000,
            ])
            ->assertOk();

        $openedSheet = \App\Models\SalarySheet::query()->latest('id')->firstOrFail();
        $openResponse->assertJsonPath('redirect', route('salary-sheets.show', $openedSheet));
        $this->assertSame(3000.0, (float) $openedSheet->lines->first()->advance);

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.show', $openedSheet))
            ->assertOk()
            ->assertSee('LVP01')
            ->assertSee('data-back', false)
            ->assertSee('class="ed-back"', false)
            ->assertSee('Back')
            ->assertSee('Approve')
            ->assertSee('Reject')
            ->assertSee('Edit deduction')
            ->assertSee('Change net')
            ->assertSee('Advance records &amp; recovery ledger', false)
            ->assertSee('Dec Early Advance')
            ->assertSee('CRE01')
            ->assertSee('APR01')
            ->assertSee('Check-In')
            ->assertSee('Check-Out')
            ->assertSee('Total Overtime pay');

        // Re-clicking View while pending reuses that same single-employee sheet rather than creating duplicates.
        $countBefore = \App\Models\SalarySheet::query()->count();
        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.open-employee'), [
                'employee_id' => $hoursEmp->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-31',
                'advance_deduction' => 4500,
            ])
            ->assertOk()
            ->assertJsonPath('sheet_id', $openedSheet->id);
        $this->assertSame($countBefore, \App\Models\SalarySheet::query()->count());
        $this->assertSame(4500.0, (float) $openedSheet->lines()->first()->advance);

        // Negative-net sheet requires review_ok confirmation, then Approve succeeds cleanly on the opened sheet page.
        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.approve', $openedSheet))
            ->assertStatus(422)
            ->assertJsonPath('review', true);

        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.approve', $openedSheet), ['review_ok' => 1])
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('payout_url', route('salary-sheets.payout-excel', $openedSheet));
    }

    public function test_back_navigation_from_sheet_show_preserves_salary_filters_and_moment(): void
    {
        $org = $this->makeCompany('BKF');
        $deptB = \App\Models\Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Cutting Back',
            'code' => 'CUTB',
            'is_active' => true,
        ]);
        $hr = $this->makeUser('hr-admin', $org['company']);
        $emp = $this->makeEmployee(array_merge($org, ['department' => $deptB]), 'BKF1');
        $emp->update(['salary_type' => 'piece']);

        $returnUrl = route('salary-sheets.index', [
            'starts_on' => '2026-12-01',
            'ends_on' => '2026-12-15',
            'department_ids' => [$deptB->id],
            'type' => 'piece',
            'find' => 'BKF1',
            'q' => 'December',
        ], false);

        // Passing return_to when opening an employee appends safe return_to & stores session fallback.
        $openRes = $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.open-employee'), [
                'employee_id' => $emp->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-15',
                'piece_amount' => 4500,
                'return_to' => $returnUrl,
            ])
            ->assertOk();

        $sheet = \App\Models\SalarySheet::query()->latest('id')->firstOrFail();
        $expectedRedirect = route('salary-sheets.show', ['salarySheet' => $sheet->id, 'return_to' => $returnUrl]);
        $openRes->assertJsonPath('redirect', $expectedRedirect);

        // Show page renders exact filtered return_to on both Back links with data-prefer-href,
        // and keeps that exact URL on subsequent reloads even without query param via session fallback.
        $escapedHref = htmlspecialchars($returnUrl, ENT_QUOTES, 'UTF-8');
        $this->actingAsScoped($hr)
            ->get($expectedRedirect)
            ->assertOk()
            ->assertSee('href="'.$escapedHref.'"', false)
            ->assertSee('data-prefer-href="1"', false);

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.show', $sheet))
            ->assertOk()
            ->assertSee('href="'.$escapedHref.'"', false);

        // Loading the preserved index URL restores the exact dates, department, type filter, find input, and search input.
        $this->actingAsScoped($hr)
            ->get($returnUrl)
            ->assertOk()
            ->assertSee('value="2026-12-01"', false)
            ->assertSee('value="2026-12-15"', false)
            ->assertSee('sg-tf-btn is-active" data-type-filter="piece"', false)
            ->assertSee('id="sgFind" type="search" value="BKF1"', false)
            ->assertSee('value="December"', false)
            ->assertSee('BKF1');

        // Untrusted external return_to URLs are rejected cleanly.
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.show', ['salarySheet' => $sheet->id, 'return_to' => 'https://evil.example/phish']))
            ->assertOk()
            ->assertDontSee('evil.example');
    }
}
