<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\EmployeeSalary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class PieceSalaryImportAndSelfPayTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_piece_import_fills_only_piece_people_in_the_selected_department(): void
    {
        $org = $this->makeCompany('IMP');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $piece = $this->makeEmployee($org, 'PCE1');
        $piece->update(['salary_type' => 'piece']);
        $hours = $this->makeEmployee($org, 'HRS1');
        EmployeeSalary::query()->create([
            'employee_id' => $hours->id,
            'gross_monthly' => 18000,
            'effective_from' => '2026-11-01',
        ]);
        $otherDept = \App\Models\Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Other',
            'code' => 'OTH',
            'is_active' => true,
        ]);
        $outsider = $this->makeEmployee($org, 'OUT1');
        $outsider->update(['salary_type' => 'piece', 'department_id' => $otherDept->id]);

        $csv = "Employee ID,Net Salary\nPCE1,4500\nHRS1,2000\nOUT1,3000\nNOPE,1000\nPCE1,0\n";
        $file = UploadedFile::fake()->createWithContent('piece.csv', $csv);

        $this->actingAsScoped($hr)
            ->post(route('salary-sheets.piece-import'), [
                'department_id' => $org['department']->id,
                'starts_on' => '2026-12-01',
                'ends_on' => '2026-12-31',
                'file' => $file,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('applied.0.code', 'PCE1')
            ->assertJsonPath('applied.0.amount', 4500)
            ->assertJsonCount(1, 'applied')
            ->assertJsonFragment(['code' => 'HRS1'])
            ->assertJsonFragment(['code' => 'OUT1'])
            ->assertJsonFragment(['code' => 'NOPE']);

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.index', ['department_id' => $org['department']->id]))
            ->assertOk()
            ->assertSee('Import Excel', false);
    }

    public function test_employee_sees_own_salary_line_and_cannot_open_hours_pay_or_full_sheet_export(): void
    {
        $org = $this->makeCompany('SLF');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $mine = $this->makeEmployee($org, 'ME1');
        $other = $this->makeEmployee($org, 'OT1');
        $mine->update(['salary_type' => 'piece']);
        $other->update(['salary_type' => 'piece']);
        $login = $this->makeUser('employee', $org['company']);
        $mine->update(['user_id' => $login->id]);

        $sheet = app(\App\Services\Operations\SalarySheetBuilder::class)->make(
            (int) $org['company']->id,
            (int) $org['department']->id,
            [(int) $mine->id, (int) $other->id],
            '2026-12-01',
            '2026-12-31',
            $hr->id,
            'December',
            [(int) $mine->id => ['amount' => 5000], (int) $other->id => ['amount' => 7000]],
        );

        // Pending sheet is hidden from the employee self-view until approved.
        $this->actingAsScoped($login)
            ->get(route('salary-sheets.index'))
            ->assertOk()
            ->assertSee('My salary sheets')
            ->assertDontSee('Generate salary')
            ->assertDontSee('December');
        $this->actingAsScoped($login)
            ->get(route('salary-sheets.show', $sheet))
            ->assertNotFound();

        // Approve the sheet so it appears in the employee's own login as view-only with PDF only.
        $sheet->update([
            'status' => 'approved',
            'decided_by' => $hr->id,
            'decided_at' => now(),
        ]);

        $mineLine = $sheet->lines->firstWhere('employee_id', $mine->id);

        $this->actingAsScoped($login)
            ->get(route('salary-sheets.index'))
            ->assertOk()
            ->assertSee('My salary sheets')
            ->assertDontSee('Generate salary')
            ->assertDontSee('id="sgStatus"', false)
            ->assertSee('December')
            ->assertSee('01 Dec 2026')
            ->assertSee('Download PDF')
            ->assertSee(route('salary-sheets.line.pdf', [$sheet, $mineLine]), false)
            ->assertDontSee(route('salary-sheets.line.excel', [$sheet, $mineLine]), false);

        $this->actingAsScoped($login)
            ->get(route('salary-sheets.show', $sheet))
            ->assertOk()
            ->assertSee('ME1')
            ->assertSee('01 Dec 2026')
            ->assertSee(route('salary-sheets.line.pdf', [$sheet, $mineLine]), false)
            ->assertDontSee('OT1')
            ->assertDontSee(route('salary-sheets.line.excel', [$sheet, $mineLine]), false)
            ->assertDontSee('Change net');

        $pdf = $this->actingAsScoped($login)
            ->get(route('salary-sheets.line.pdf', [$sheet, $mineLine]))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->streamedContent());

        $this->actingAsScoped($login)->get(route('salary-sheets.line.excel', [$sheet, $mineLine]))->assertForbidden();
        $this->actingAsScoped($login)->get(route('salary-sheets.excel', $sheet))->assertForbidden();
        $this->actingAsScoped($login)->get(route('hours-pay.index'))->assertForbidden();
        $this->actingAsScoped($this->makeUser('manager', $org['company']))
            ->get(route('salary-sheets.index'))
            ->assertForbidden();
    }

    public function test_parent_creates_advance_employee_is_notified_and_records_stay_own(): void
    {
        Notification::fake();
        $org = $this->makeCompany('PAR');
        $parentPerson = $this->makeEmployee($org, 'PAR1');
        $child = $this->makeEmployee($org, 'CH1', $parentPerson->id);
        $stranger = $this->makeEmployee($org, 'ST1');
        $parent = $this->makeUser('manager', $org['company']);
        $parentPerson->update(['user_id' => $parent->id]);
        $childLogin = $this->makeUser('employee', $org['company']);
        $child->update(['user_id' => $childLogin->id]);
        EmployeeSalary::query()->create([
            'employee_id' => $child->id,
            'gross_monthly' => 10000,
            'effective_from' => '2026-11-01',
        ]);

        $this->actingAsScoped($parent)
            ->postJson(route('advances.store'), [
                'employee_id' => $child->id,
                'title' => 'Festival',
                'amount' => 15000,
            ])
            ->assertOk();

        $this->actingAsScoped($parent)
            ->postJson(route('advances.store'), [
                'employee_id' => $stranger->id,
                'title' => 'No',
                'amount' => 1000,
            ])
            ->assertNotFound();

        Notification::assertSentTo($childLogin, \App\Notifications\AdvanceNotice::class);

        $advance = Advance::query()->where('employee_id', $child->id)->first();
        $this->assertNotNull($advance);

        $accounts = $this->makeUser('accounts', $org['company']);
        $this->actingAsScoped($accounts)
            ->get(route('advances.index'))
            ->assertOk()
            ->assertSee('Created')
            ->assertSee('Approved')
            ->assertSee('More than salary');

        $this->actingAsScoped($childLogin)
            ->get(route('advances.records'))
            ->assertOk()
            ->assertSee('CH1')
            ->assertDontSee('ST1');

        $this->actingAsScoped($childLogin)
            ->get(route('advances.records.show', $child))
            ->assertOk()
            ->assertSee('Festival')
            ->assertSee('15,000.00');

        $this->actingAsScoped($childLogin)
            ->get(route('advances.records.show', $stranger))
            ->assertNotFound();
    }

    public function test_employee_and_parent_can_save_bank_and_document(): void
    {
        $org = $this->makeCompany('BNK');
        $parentPerson = $this->makeEmployee($org, 'PB1');
        $child = $this->makeEmployee($org, 'CB1', $parentPerson->id);
        $parent = $this->makeUser('manager', $org['company']);
        $parentPerson->update(['user_id' => $parent->id]);
        $login = $this->makeUser('employee', $org['company']);
        $child->update(['user_id' => $login->id]);

        $this->actingAsScoped($login)
            ->get(route('employees.show', $child))
            ->assertOk()
            ->assertSee('Add');

        $this->actingAsScoped($login)
            ->post(route('employees.bank-accounts.store', $child), [
                'beneficiary_name' => 'Child',
                'bank_name' => 'HDFC Bank',
                'account_number' => '12345678901',
                'ifsc' => 'HDFC0001234',
                'effective_from' => '2026-12-01',
            ])
            ->assertRedirect();

        $file = UploadedFile::fake()->create('id.pdf', 20, 'application/pdf');
        $this->actingAsScoped($parent)
            ->post(route('employees.documents.store', $child), [
                'title' => 'ID card',
                'document' => $file,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('employee_bank_accounts', ['employee_id' => $child->id, 'ifsc' => 'HDFC0001234']);
        $this->assertDatabaseHas('employee_documents', ['employee_id' => $child->id, 'title' => 'ID card']);
    }

    public function test_reject_still_requires_a_reason(): void
    {
        $org = $this->makeCompany('REJ');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);
        $employee = $this->makeEmployee($org, 'RJ1');
        $advance = Advance::query()->create([
            'employee_id' => $employee->id,
            'created_by' => $hr->id,
            'title' => 'Cash',
            'amount' => 2000,
            'emi' => 2000,
            'balance' => 2000,
            'starts_on' => '2026-12-01',
            'status' => 'pending',
        ]);

        $this->actingAsScoped($accounts)
            ->postJson(route('advances.reject', $advance), [])
            ->assertStatus(422);

        $this->actingAsScoped($accounts)
            ->postJson(route('advances.reject', $advance), ['reason' => 'Not this month'])
            ->assertOk();

        $this->assertSame('rejected', $advance->fresh()->status);
    }

    public function test_piece_sample_download_prefills_piece_employee_ids_names_and_departments(): void
    {
        $org = $this->makeCompany('SMP');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $otherDept = \App\Models\Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Cutting',
            'code' => 'CUT',
            'is_active' => true,
        ]);

        $p1 = $this->makeEmployee($org, 'SMP01');
        $p1->update(['first_name' => 'Ramesh', 'last_name' => 'Patel', 'salary_type' => 'piece']);

        $p2 = $this->makeEmployee($org, 'SMP02');
        $p2->update(['first_name' => 'Suresh', 'last_name' => 'Yadav', 'salary_type' => 'piece', 'department_id' => $otherDept->id]);

        $hrs = $this->makeEmployee($org, 'HRS01');
        $hrs->update(['first_name' => 'Hours', 'last_name' => 'User', 'salary_type' => 'hours']);

        $blocked = $this->makeEmployee($org, 'BLK01');
        $blocked->update(['first_name' => 'Blocked', 'last_name' => 'User', 'salary_type' => 'piece', 'is_blocked' => true]);

        // 1) Sample link renders selected department param
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.index', ['department_ids' => [$org['department']->id]]))
            ->assertOk()
            ->assertSee('salary-sheets/piece-template?department_ids', false);

        // 2) Single department sample includes only active piece workers in that department
        $singleResp = $this->actingAsScoped($hr)
            ->get(route('salary-sheets.piece-template', ['department_ids' => [$org['department']->id]]))
            ->assertOk();

        $tmpSingle = tempnam(sys_get_temp_dir(), 'smp_one_').'.xlsx';
        file_put_contents($tmpSingle, $singleResp->streamedContent());
        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpSingle);
            $rows = $book->getActiveSheet()->toArray(null, true, true, false);
            $this->assertSame(['Employee ID', 'Name', 'Department', 'Net Salary'], $rows[0]);
            $codes = array_column(array_slice($rows, 1), 0);
            $names = array_column(array_slice($rows, 1), 1);
            $depts = array_column(array_slice($rows, 1), 2);
            $this->assertSame(['SMP01'], $codes);
            $this->assertSame(['Ramesh Patel'], $names);
            $this->assertSame([$org['department']->name], $depts);
        } finally {
            @unlink($tmpSingle);
        }

        // 3) All Departments sample includes all active piece workers across departments, and supports partial-fill re-import
        $allResp = $this->actingAsScoped($hr)
            ->get(route('salary-sheets.piece-template', ['department_ids' => ['all']]))
            ->assertOk();

        $tmpAll = tempnam(sys_get_temp_dir(), 'smp_all_').'.xlsx';
        file_put_contents($tmpAll, $allResp->streamedContent());
        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpAll);
            $sheet = $book->getActiveSheet();
            $rows = $sheet->toArray(null, true, true, false);
            $codes = array_column(array_slice($rows, 1), 0);
            $this->assertContains('SMP01', $codes);
            $this->assertContains('SMP02', $codes);
            $this->assertNotContains('HRS01', $codes);
            $this->assertNotContains('BLK01', $codes);

            // Fill salary ONLY for row 2 (leave row 3 blank) and re-import without false skipped warnings.
            $sheet->setCellValue('D2', 6250);
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmpAll);

            $upload = new UploadedFile($tmpAll, 'piece-salary-sample.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $this->actingAsScoped($hr)
                ->postJson(route('salary-sheets.piece-import'), [
                    'department_ids' => ['all'],
                    'starts_on' => '2026-12-01',
                    'ends_on' => '2026-12-31',
                    'file' => $upload,
                ])
                ->assertOk()
                ->assertJsonCount(1, 'applied')
                ->assertJsonPath('applied.0.amount', 6250)
                ->assertJsonCount(0, 'skipped');
        } finally {
            @unlink($tmpAll);
        }
    }
}
