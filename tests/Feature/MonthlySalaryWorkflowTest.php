<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\AdvanceRecovery;
use App\Models\AttendanceDay;
use App\Models\CompanyBankAccount;
use App\Models\Department;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeSalary;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class MonthlySalaryWorkflowTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_confirm_bulk_creates_approved_sheet_posts_advance_and_enforces_half_month_overlap_validation(): void
    {
        $org = $this->makeCompany('HLF');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $emp = $this->makeEmployee($org, 'HLF1');
        $otherEmp = $this->makeEmployee($org, 'HLF2');

        $prevMonth = now()->subMonthNoOverflow();
        $firstHalfStart = $prevMonth->copy()->startOfMonth()->toDateString();
        $firstHalfEnd = $prevMonth->copy()->startOfMonth()->addDays(14)->toDateString();
        $fullMonthEnd = $prevMonth->copy()->endOfMonth()->toDateString();
        $secondHalfStart = $prevMonth->copy()->startOfMonth()->addDays(15)->toDateString();

        EmployeeSalary::query()->create([
            'employee_id' => $emp->id,
            'gross_monthly' => 30000,
            'effective_from' => $firstHalfStart,
        ]);
        EmployeeSalary::query()->create([
            'employee_id' => $otherEmp->id,
            'gross_monthly' => 24000,
            'effective_from' => $firstHalfStart,
        ]);
        $this->fillMonthPunches($emp, $prevMonth);
        $this->fillMonthPunches($otherEmp, $prevMonth);

        // Give $emp an approved advance to verify direct confirm immediately posts the recovery.
        $advance = Advance::query()->create([
            'company_id' => $org['company']->id,
            'employee_id' => $emp->id,
            'title' => 'Festival advance',
            'amount' => 2000,
            'balance' => 2000,
            'starts_on' => $firstHalfStart,
            'status' => 'active',
            'created_by' => $hr->id,
            'approved_by' => $hr->id,
            'approved_at' => now(),
        ]);

        // 1) Confirm first half (01..15) directly -> approved immediately, no pending step, advance balance reduced.
        $res = $this->actingAsScoped($hr)->postJson(route('salary-sheets.confirm'), [
            'starts_on' => $firstHalfStart,
            'ends_on' => $firstHalfEnd,
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$emp->id],
            'advance_deductions' => [$emp->id => 1200],
        ])->assertOk();

        $sheetId = (int) $res->json('sheet_id');
        $sheet = SalarySheet::query()->findOrFail($sheetId);
        $this->assertSame('approved', $sheet->status);
        $this->assertSame($hr->id, $sheet->decided_by);
        $this->assertNotNull($sheet->decided_at);

        $advance->refresh();
        $this->assertSame(800.0, (float) $advance->balance);
        $this->assertSame('active', $advance->status);
        $this->assertDatabaseHas('advance_recoveries', [
            'advance_id' => $advance->id,
            'salary_sheet_id' => $sheet->id,
            'status' => 'posted',
            'amount' => 1200.00,
        ]);

        // Live table response already marks $emp as Approved-locked while $otherEmp remains ready.
        $peopleHtml = (string) $res->json('people_html');
        $this->assertStringContainsString('is-approved-locked', $peopleHtml);
        $this->assertMatchesRegularExpression('/name="employee_ids\[\]"\s+value="'.$otherEmp->id.'"/', $peopleHtml);
        $this->assertDoesNotMatchRegularExpression('/name="employee_ids\[\]"\s+value="'.$emp->id.'"/', $peopleHtml);

        // 2) Attempting to confirm full month (01..30/31) for $emp must fail with explicit overlap validation error.
        $overlapRes = $this->actingAsScoped($hr)->postJson(route('salary-sheets.confirm'), [
            'starts_on' => $firstHalfStart,
            'ends_on' => $fullMonthEnd,
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$emp->id],
        ])->assertStatus(422);

        $msg = (string) $overlapRes->json('message');
        $this->assertStringContainsString('Already approved salary exists', $msg);
        $this->assertStringContainsString(Carbon::parse($secondHalfStart)->format('d M Y'), $msg);

        // 3) Confirming the unpaid second half (16..end) for $emp succeeds cleanly and posts remaining advance.
        $secondRes = $this->actingAsScoped($hr)->postJson(route('salary-sheets.confirm'), [
            'starts_on' => $secondHalfStart,
            'ends_on' => $fullMonthEnd,
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$emp->id],
            'advance_deductions' => [$emp->id => 800],
        ])->assertOk();

        $advance->refresh();
        $this->assertSame(0.0, (float) $advance->balance);
        $this->assertSame('completed', $advance->status);
        $this->assertNotSame($sheetId, (int) $secondRes->json('sheet_id'));

        // 4) Future dates cannot be confirmed.
        $futureDate = now()->addDays(2)->toDateString();
        $this->actingAsScoped($hr)->postJson(route('salary-sheets.confirm'), [
            'starts_on' => now()->toDateString(),
            'ends_on' => $futureDate,
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$otherEmp->id],
        ])->assertStatus(422)
            ->assertJsonPath('errors.ends_on.0', 'Future dates cannot be confirmed. Choose dates up to today ('.now()->format('d M Y').').');
    }

    public function test_monthly_summary_hides_future_and_status_supports_view_popup_exports_and_super_admin_only_delete(): void
    {
        $org = $this->makeCompany('MON');
        $deptTwo = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Packing',
            'code' => 'PCK',
            'is_active' => true,
        ]);

        $super = $this->makeUser('super-admin', $org['company']);
        $hr = $this->makeUser('hr-admin', $org['company']);

        $emp1 = $this->makeEmployee($org, 'MN01');
        $emp2 = $this->makeEmployee($org, 'MN02');
        $emp2->update(['department_id' => $deptTwo->id]);

        CompanyBankAccount::query()->create([
            'company_id' => $org['company']->id,
            'label' => 'Primary Kotak',
            'account_holder' => 'Autotech Motors',
            'bank_name' => 'Kotak Mahindra Bank',
            'account_number' => '991100223344',
            'account_last4' => '3344',
            'ifsc' => 'KKBK0000123',
            'is_primary' => true,
        ]);
        EmployeeBankAccount::query()->create([
            'employee_id' => $emp1->id,
            'beneficiary_name' => 'Test MN01',
            'bank_name' => 'Kotak Mahindra Bank',
            'account_number' => '554433221101',
            'account_last4' => '1101',
            'ifsc' => 'KKBK0000999',
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);
        EmployeeBankAccount::query()->create([
            'employee_id' => $emp2->id,
            'beneficiary_name' => 'Test MN02',
            'bank_name' => 'HDFC Bank',
            'account_number' => '664433221102',
            'account_last4' => '1102',
            'ifsc' => 'HDFC0000888',
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);

        $prevMonth = now()->subMonthNoOverflow();
        $monthKey = $prevMonth->format('Y-m');
        $futureMonthKey = now()->addMonthNoOverflow()->format('Y-m');

        $advance = Advance::query()->create([
            'company_id' => $org['company']->id,
            'employee_id' => $emp1->id,
            'title' => 'Month advance',
            'amount' => 1500,
            'balance' => 0,
            'starts_on' => $prevMonth->copy()->startOfMonth()->toDateString(),
            'status' => 'completed',
            'created_by' => $hr->id,
            'approved_by' => $hr->id,
            'approved_at' => now(),
        ]);

        $approvedSheet = SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'created_by' => $hr->id,
            'decided_by' => $hr->id,
            'decided_at' => now(),
            'title' => 'Half Month Payroll',
            'starts_on' => $prevMonth->copy()->startOfMonth()->toDateString(),
            'ends_on' => $prevMonth->copy()->startOfMonth()->addDays(14)->toDateString(),
            'status' => 'approved',
        ]);
        $line1 = SalarySheetLine::query()->create([
            'salary_sheet_id' => $approvedSheet->id,
            'employee_id' => $emp1->id,
            'earned' => 15000,
            'advance' => 1500,
            'net' => 13500,
            'days' => [],
            'breakdown' => ['salary_type' => 'hours'],
        ]);
        $line2 = SalarySheetLine::query()->create([
            'salary_sheet_id' => $approvedSheet->id,
            'employee_id' => $emp2->id,
            'earned' => 11000,
            'advance' => 0,
            'net' => 11000,
            'days' => [],
            'breakdown' => ['salary_type' => 'hours'],
        ]);
        AdvanceRecovery::query()->create([
            'advance_id' => $advance->id,
            'salary_sheet_id' => $approvedSheet->id,
            'salary_sheet_line_id' => $line1->id,
            'employee_id' => $emp1->id,
            'opening_balance' => 1500,
            'default_amount' => 1500,
            'amount' => 1500,
            'closing_balance' => 0,
            'status' => 'posted',
            'posted_at' => now(),
        ]);

        // Future month sheet must never show up on the register or options/records endpoints.
        $futureSheet = SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'created_by' => $hr->id,
            'decided_by' => $hr->id,
            'decided_at' => now(),
            'title' => 'Future Month',
            'starts_on' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
            'ends_on' => now()->addMonthNoOverflow()->endOfMonth()->toDateString(),
            'status' => 'approved',
        ]);
        SalarySheetLine::query()->create([
            'salary_sheet_id' => $futureSheet->id,
            'employee_id' => $emp1->id,
            'earned' => 1000,
            'advance' => 0,
            'net' => 1000,
            'days' => [],
            'breakdown' => [],
        ]);

        // Index renders Monthly Approved Payroll without Status dropdown, showing 2 / 2 active/approved & 4 action buttons.
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.index'))
            ->assertOk()
            ->assertSee('Monthly Approved Payroll')
            ->assertDontSee('id="sgStatus"', false)
            ->assertSee($prevMonth->format('F Y'))
            ->assertSee('2 / 2')
            ->assertSee('24,500.00')
            ->assertSee('1,500.00')
            ->assertDontSee(now()->addMonthNoOverflow()->format('F Y'))
            ->assertSee(route('salary-sheets.month.kotak', $monthKey), false)
            ->assertSee(route('salary-sheets.month.other', $monthKey), false)
            ->assertSee(route('salary-sheets.month.payout', $monthKey), false);

        // Future month URL blocked with 404.
        $this->actingAsScoped($hr)
            ->getJson(route('salary-sheets.month.options', $futureMonthKey))
            ->assertNotFound();

        // Month modal options filter employees by selected department.
        $this->actingAsScoped($hr)
            ->getJson(route('salary-sheets.month.options', ['month' => $monthKey, 'department_id' => $deptTwo->id]))
            ->assertOk()
            ->assertJsonCount(2, 'departments')
            ->assertJsonCount(1, 'employees')
            ->assertJsonPath('employees.0.id', $emp2->id);

        // Records endpoint hides Delete button for non-Super Admin HR, and shows Delete button for Super Admin.
        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.month.records', ['month' => $monthKey, 'department_id' => $org['department']->id]))
            ->assertOk()
            ->assertSee('MN01')
            ->assertDontSee('MN02')
            ->assertDontSee('sg-month-line-del', false);

        $this->actingAsScoped($super)
            ->get(route('salary-sheets.month.records', ['month' => $monthKey]))
            ->assertOk()
            ->assertSee('sg-month-line-del', false);

        // All 3 monthly Excel exports stream valid XLSX files.
        $k2kBook = $this->readXlsxResponse($this->actingAsScoped($hr)->get(route('salary-sheets.month.kotak', $monthKey))->assertOk());
        $this->assertStringContainsString('13500', json_encode($k2kBook->getActiveSheet()->toArray(null, false, false)));

        $k2oBook = $this->readXlsxResponse($this->actingAsScoped($hr)->get(route('salary-sheets.month.other', $monthKey))->assertOk());
        $this->assertStringContainsString('11000', json_encode($k2oBook->getActiveSheet()->toArray(null, false, false)));

        $payoutBook = $this->readXlsxResponse($this->actingAsScoped($hr)->get(route('salary-sheets.month.payout', $monthKey))->assertOk());
        $payoutTab = $payoutBook->getActiveSheet();
        $this->assertSame('Employee Code', $payoutTab->getCell('A1')->getValue());
        $this->assertSame(13500.0, (float) $payoutTab->getCell('F2')->getValue());
        $this->assertSame(11000.0, (float) $payoutTab->getCell('F3')->getValue());

        // Non-Super Admin cannot delete an approved month salary line (403).
        $this->actingAsScoped($hr)
            ->deleteJson(route('salary-sheets.month.line.destroy', [$monthKey, $line1->id]))
            ->assertForbidden();

        // Super Admin deletes $line1 -> reverses advance balance back to 1500 & active so it can be regenerated.
        $this->actingAsScoped($super)
            ->deleteJson(route('salary-sheets.month.line.destroy', [$monthKey, $line1->id]))
            ->assertOk();

        $this->assertDatabaseMissing('salary_sheet_lines', ['id' => $line1->id]);
        $advance->refresh();
        $this->assertSame(1500.0, (float) $advance->balance);
        $this->assertSame('active', $advance->status);
        $this->assertDatabaseMissing('advance_recoveries', [
            'advance_id' => $advance->id,
            'salary_sheet_id' => $approvedSheet->id,
        ]);
        $this->assertDatabaseHas('advance_recovery_events', [
            'advance_id' => $advance->id,
            'salary_sheet_id' => $approvedSheet->id,
            'event' => 'reversed',
        ]);
    }

    public function test_approved_salary_notifies_employee_and_displays_view_only_date_range_breakdown_and_pdf_only(): void
    {
        $org = $this->makeCompany('SLV');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $emp = $this->makeEmployee($org, 'SLV01');
        $empUser = $this->makeUser('employee', $org['company']);
        $emp->update(['user_id' => $empUser->id]);

        $prevMonth = now()->subMonthNoOverflow();
        $firstStart = $prevMonth->copy()->startOfMonth()->toDateString();
        $firstEnd = $prevMonth->copy()->startOfMonth()->addDays(14)->toDateString();

        EmployeeSalary::query()->create([
            'employee_id' => $emp->id,
            'gross_monthly' => 30000,
            'effective_from' => $firstStart,
        ]);
        $this->fillMonthPunches($emp, $prevMonth);

        Advance::query()->create([
            'company_id' => $org['company']->id,
            'employee_id' => $emp->id,
            'title' => 'Mid Advance',
            'amount' => 1000,
            'balance' => 1000,
            'starts_on' => $firstStart,
            'status' => 'active',
            'created_by' => $hr->id,
            'approved_by' => $hr->id,
            'approved_at' => now(),
        ]);

        // Pending draft stays invisible in employee login.
        $draft = app(\App\Services\Operations\SalarySheetBuilder::class)->make(
            (int) $org['company']->id,
            (int) $org['department']->id,
            [(int) $emp->id],
            $prevMonth->copy()->startOfMonth()->addDays(15)->toDateString(),
            $prevMonth->copy()->endOfMonth()->toDateString(),
            $hr->id,
            'Draft Second Half',
        );

        // Confirm first half directly -> notifies $empUser and unlocks view-only date-range record + PDF only.
        $res = $this->actingAsScoped($hr)->postJson(route('salary-sheets.confirm'), [
            'starts_on' => $firstStart,
            'ends_on' => $firstEnd,
            'department_ids' => [$org['department']->id],
            'employee_ids' => [$emp->id],
            'advance_deductions' => [$emp->id => 1000],
        ])->assertOk();

        $approvedSheetId = (int) $res->json('sheet_id');
        $approvedSheet = SalarySheet::query()->findOrFail($approvedSheetId);
        $approvedLine = $approvedSheet->lines()->where('employee_id', $emp->id)->firstOrFail();

        $notice = $empUser->notifications()->latest()->first();
        $this->assertNotNull($notice);
        $this->assertSame('Your salary is approved', $notice->data['title']);
        $this->assertStringContainsString(route('salary-sheets.show', $approvedSheet, false), $notice->data['action_url']);

        // Employee index lists approved cycle with Earned, Cutoff, Overtime, Advance Cut, Attendance counts, & Download PDF only.
        $this->actingAsScoped($empUser)
            ->get(route('salary-sheets.index'))
            ->assertOk()
            ->assertSee('My salary sheets')
            ->assertDontSee('Draft Second Half')
            ->assertSee($approvedSheet->starts_on->format('d M Y'))
            ->assertSee($approvedSheet->ends_on->format('d M Y'))
            ->assertSee('Earned')
            ->assertSee('Salary Cutoff')
            ->assertSee('Overtime')
            ->assertSee('Advance Cut')
            ->assertSee('Present')
            ->assertSee('Absent')
            ->assertSee('Download PDF')
            ->assertSee(route('salary-sheets.line.pdf', [$approvedSheet, $approvedLine]), false)
            ->assertDontSee(route('salary-sheets.line.excel', [$approvedSheet, $approvedLine]), false);

        // Employee show page displays full date-row breakdown & mobile card labels, no edit/change controls, no Excel.
        $this->actingAsScoped($empUser)
            ->get(route('salary-sheets.show', $approvedSheet))
            ->assertOk()
            ->assertSee('SLV01')
            ->assertSee('Present days')
            ->assertSee('Total Salary cutoff')
            ->assertSee('Total Overtime pay')
            ->assertSee('Advance records &amp; recovery ledger', false)
            ->assertSee('Mid Advance')
            ->assertSee('sg-grid', false)
            ->assertSee('Sessions (in – out)')
            ->assertSee($approvedSheet->starts_on->format('d M Y'))
            ->assertSee(route('salary-sheets.line.pdf', [$approvedSheet, $approvedLine]), false)
            ->assertDontSee(route('salary-sheets.line.excel', [$approvedSheet, $approvedLine]), false)
            ->assertDontSee('Change net')
            ->assertDontSee('Edit deduction')
            ->assertDontSee('Double-click Check-In');

        // Unapproved draft sheet stays 404 for employee.
        $this->actingAsScoped($empUser)
            ->get(route('salary-sheets.show', $draft))
            ->assertNotFound();

        // Only PDF download works; Excel download is 403 Forbidden.
        $pdfRes = $this->actingAsScoped($empUser)
            ->get(route('salary-sheets.line.pdf', [$approvedSheet, $approvedLine]))
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdfRes->streamedContent());

        $this->actingAsScoped($empUser)
            ->get(route('salary-sheets.line.excel', [$approvedSheet, $approvedLine]))
            ->assertForbidden();
    }

    private function fillMonthPunches(\App\Models\Employee $employee, Carbon $month): void
    {
        $cursor = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        while ($cursor->lte($end)) {
            $sunday = $cursor->dayOfWeek === 0;
            AttendanceDay::query()->create([
                'employee_id' => $employee->id,
                'work_date' => $cursor->toDateString(),
                'punch_in' => $sunday ? '08:00:00' : '09:00:00',
                'punch_out' => $sunday ? '13:00:00' : '18:00:00',
                'status' => 'present',
                'source' => 'manual',
            ]);
            $cursor->addDay();
        }
    }

    private function readXlsxResponse($response): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        ob_start();
        $response->baseResponse->sendContent();
        $binary = (string) ob_get_clean();
        $tmp = tempnam(sys_get_temp_dir(), 'mon_xlsx_');
        file_put_contents($tmp, $binary);
        try {
            return IOFactory::load($tmp);
        } finally {
            @unlink($tmp);
        }
    }
}
