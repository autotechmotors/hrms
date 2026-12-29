<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeSalary;
use App\Models\PaymentBatch;
use App\Models\PaymentBatchLine;
use App\Models\Role;
use App\Services\Operations\SalarySheetBuilder;
use App\Support\AmountInWords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;
use ZipArchive;

class SalarySlipTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_amount_in_words_matches_indian_rupees_format(): void
    {
        $this->assertSame('Thirty nine thousand, eight hundred twenty five Rupees Only', AmountInWords::rupees(39825));
        $this->assertSame('One lakh, two thousand, fifty Rupees Only', AmountInWords::rupees(102050));
        $this->assertSame('Zero Rupees Only', AmountInWords::rupees(0));
    }

    public function test_single_month_payslip_preview_pdf_and_excel_render_without_duplicate_letterhead_details(): void
    {
        $org = $this->makeCompany('SLP');
        Company::query()->whereKey($org['company']->id)->update([
            'legal_name' => 'AUTOTECH UNIQUE LEGAL',
            'address' => 'UNIQUE FACTORY ADDRESS LINE',
            'phone' => '9998887776',
        ]);
        $hr = $this->makeUser('hr-admin', $org['company']);

        $emp = $this->makeEmployee($org, 'AT7D101');
        $emp->update([
            'first_name' => 'MO',
            'last_name' => 'RAJIK',
            'joining_date' => '2023-04-01',
            'salary_type' => Employee::SALARY_PIECE,
        ]);
        EmployeeBankAccount::query()->create([
            'employee_id' => $emp->id,
            'beneficiary_name' => 'MO RAJIK',
            'bank_name' => 'HDFC Bank',
            'account_number' => '123456789012',
            'account_last4' => '9012',
            'ifsc' => 'HDFC0000123',
            'effective_from' => '2023-04-01',
            'is_active' => true,
        ]);

        $sheet = app(SalarySheetBuilder::class)->make(
            (int) $org['company']->id,
            (int) $org['department']->id,
            [(int) $emp->id],
            '2026-02-01',
            '2026-02-28',
            $hr->id,
            'February 2026',
            [(int) $emp->id => ['amount' => 39825]],
        );
        $sheet->update(['status' => 'approved', 'decided_by' => $hr->id, 'decided_at' => '2026-03-05 10:00:00']);

        $companyBank = CompanyBankAccount::query()->create([
            'company_id' => $org['company']->id,
            'label' => 'Main HDFC',
            'account_holder' => 'AUTOTECH',
            'bank_name' => 'HDFC Bank',
            'account_number' => '999988887777',
            'account_last4' => '7777',
            'ifsc' => 'HDFC0000999',
            'is_primary' => true,
        ]);
        $batch = PaymentBatch::query()->create([
            'company_id' => $org['company']->id,
            'salary_sheet_id' => $sheet->id,
            'company_bank_account_id' => $companyBank->id,
            'scheduled_on' => '2026-03-05',
            'status' => 'exported',
            'total' => 39825,
        ]);
        PaymentBatchLine::query()->create([
            'payment_batch_id' => $batch->id,
            'employee_id' => $emp->id,
            'amount' => 39825,
            'account_last4' => '9012',
        ]);

        $this->actingAsScoped($hr)
            ->get(route('salary-slips.index'))
            ->assertOk()
            ->assertSee('Salary slips')
            ->assertSee('Single Month Payslip')
            ->assertSee('Multi Month Certificate');

        $preview = $this->actingAsScoped($hr)
            ->postJson(route('salary-slips.preview'), [
                'mode' => 'single',
                'department_id' => $org['department']->id,
                'employee_ids' => [$emp->id],
                'month' => '2026-02',
                'letterhead' => 1,
            ])
            ->assertOk();

        $html = (string) $preview->json('html');
        $this->assertStringContainsString('Payslip for the Month of', $html);
        $this->assertStringContainsString('FEB-2026', $html);
        $this->assertStringContainsString('MO RAJIK', $html);
        $this->assertStringContainsString('05-03-26', $html);
        $this->assertStringContainsString('Rs. 39,825/-', $html);
        $this->assertStringContainsString('Thirty nine thousand, eight hundred twenty five Rupees Only', $html);
        // Must NOT repeat company header details inside slip body when placed on letterhead
        $this->assertStringNotContainsString('AUTOTECH UNIQUE LEGAL', $html);
        $this->assertStringNotContainsString('UNIQUE FACTORY ADDRESS LINE', $html);

        // Plain-paper mode renders company block once when letterhead is turned off
        $plain = $this->actingAsScoped($hr)
            ->postJson(route('salary-slips.preview'), [
                'mode' => 'single',
                'department_id' => $org['department']->id,
                'employee_ids' => [$emp->id],
                'month' => '2026-02',
                'letterhead' => 0,
            ])
            ->assertOk();
        $this->assertStringContainsString('AUTOTECH UNIQUE LEGAL', (string) $plain->json('html'));
        $this->assertStringContainsString('UNIQUE FACTORY ADDRESS LINE', (string) $plain->json('html'));

        // PDF download on letterhead
        $pdfRes = $this->actingAsScoped($hr)
            ->post(route('salary-slips.pdf'), [
                'mode' => 'single',
                'department_id' => $org['department']->id,
                'employee_ids' => [$emp->id],
                'month' => '2026-02',
                'letterhead' => 1,
            ]);
        $pdfRes->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('Content-Type'));
        $pdfBytes = $pdfRes->streamedContent();
        $this->assertStringStartsWith('%PDF-', $pdfBytes);

        // Excel download matching XLS Payslip without duplicate company header
        $xlsRes = $this->actingAsScoped($hr)
            ->post(route('salary-slips.excel'), [
                'mode' => 'single',
                'department_id' => $org['department']->id,
                'employee_ids' => [$emp->id],
                'month' => '2026-02',
                'letterhead' => 1,
            ]);
        $xlsRes->assertOk();
        $tmpXls = tempnam(sys_get_temp_dir(), 'slip_xlsx_');
        file_put_contents($tmpXls, $xlsRes->streamedContent());
        $workbook = IOFactory::load($tmpXls);
        $active = $workbook->getActiveSheet();
        $this->assertSame('Payslip for the Month of  FEB-2026', $active->getCell('A1')->getValue());
        $this->assertStringNotContainsString('AUTOTECH UNIQUE LEGAL', (string) $active->getCell('A1')->getValue());
        $this->assertSame(15930, (int) $active->getCell('B11')->getValue());
        $this->assertSame(11948, (int) $active->getCell('B12')->getValue());
        $this->assertSame(11947, (int) $active->getCell('B13')->getValue());
        $this->assertSame('Other Deduction', $active->getCell('D13')->getValue());
        $this->assertSame(39825, (int) $active->getCell('B14')->getValue());
        $this->assertStringContainsString('IFSC: HDFC0000123', (string) $active->getCell('D7')->getValue());
        $this->assertStringContainsString('A/C No: 123456789012', (string) $active->getCell('D7')->getValue());
        $this->assertSame('Bank', $active->getCell('D16')->getValue());
        $this->assertSame(39825, (int) $active->getCell('E16')->getValue()); // Bank row
        @unlink($tmpXls);
    }

    public function test_multi_month_certificate_and_bulk_department_docx_pdf_work(): void
    {
        $org = $this->makeCompany('MLT');
        Company::query()->whereKey($org['company']->id)->update([
            'legal_name' => 'AUTOTECH UNIQUE LEGAL',
            'address' => 'UNIQUE FACTORY ADDRESS LINE',
        ]);
        $hr = $this->makeUser('hr-admin', $org['company']);
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();

        $emp1 = $this->makeEmployee($org, 'ATM001');
        $emp1->update([
            'first_name' => 'MANISH',
            'middle_name' => 'R.',
            'last_name' => 'LAHERI',
            'role_id' => $managerRole->id,
            'joining_date' => '2022-04-01',
            'salary_type' => Employee::SALARY_HOURS,
        ]);
        EmployeeBankAccount::query()->create([
            'employee_id' => $emp1->id,
            'beneficiary_name' => 'MANISH R LAHERI',
            'bank_name' => 'SBI',
            'account_number' => '555000111222',
            'account_last4' => '1222',
            'ifsc' => 'SBIN0001234',
            'effective_from' => '2022-04-01',
            'is_active' => true,
        ]);
        EmployeeSalary::query()->create([
            'employee_id' => $emp1->id,
            'gross_monthly' => 38500,
            'effective_from' => '2023-01-01',
        ]);

        // Second employee in same department (for bulk department pack)
        $emp2 = $this->makeEmployee($org, 'ATM002');
        $emp2->update([
            'first_name' => 'SURESH',
            'last_name' => 'PATEL',
            'joining_date' => '2024-01-01',
            'salary_type' => Employee::SALARY_HOURS,
        ]);
        EmployeeSalary::query()->create([
            'employee_id' => $emp2->id,
            'gross_monthly' => 24000,
            'effective_from' => '2024-01-01',
        ]);

        // Override check on single-employee preview (e.g. Oct salary raised from 38500 to 42350)
        $preview = $this->actingAsScoped($hr)
            ->postJson(route('salary-slips.preview'), [
                'mode' => 'multi',
                'department_id' => $org['department']->id,
                'employee_ids' => [$emp1->id],
                'from_month' => '2025-01',
                'to_month' => '2025-12',
                'issue_date' => '2026-01-10',
                'source_mode' => 'auto',
                'letterhead' => 1,
                'overrides' => [
                    'duration_text' => 'Last 4 Years',
                    'rows' => [
                        '2025-11' => ['amount' => 42350, 'mode' => 'TRANSFER', 'pay_date' => '2025-12-05'],
                        '2025-12' => ['amount' => 42350, 'mode' => 'TRANSFER', 'pay_date' => '2026-01-05'],
                    ],
                ],
            ])
            ->assertOk();

        $html = (string) $preview->json('html');
        $this->assertStringContainsString('To Whom It May Concern', $html);
        $this->assertStringContainsString('Mr. MANISH R. LAHERI', $html);
        $this->assertStringContainsString('MANAGER', $html);
        $this->assertStringContainsString('Last 4 Years', $html);
        $this->assertStringContainsString('-: Last Twelve Month Salary Details:-', $html);
        $this->assertStringContainsString('38500/-', $html);
        $this->assertStringContainsString('42350/-', $html);
        $this->assertStringContainsString('Your Faithfully', $html);
        $this->assertStringNotContainsString('AUTOTECH UNIQUE LEGAL', $html);

        // Bulk department DOCX (both employees on letterhead spacing, zero duplicate company text)
        $docxRes = $this->actingAsScoped($hr)
            ->post(route('salary-slips.docx'), [
                'mode' => 'multi',
                'department_id' => $org['department']->id,
                'from_month' => '2025-01',
                'to_month' => '2025-12',
                'issue_date' => '2026-01-10',
                'letterhead' => 1,
            ]);
        $docxRes->assertOk();
        $tmpDocx = tempnam(sys_get_temp_dir(), 'slip_docx_');
        file_put_contents($tmpDocx, $docxRes->streamedContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmpDocx) === true);
        $docXml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($tmpDocx);

        $this->assertStringContainsString('MANISH R. LAHERI', $docXml);
        $this->assertStringContainsString('SURESH PATEL', $docXml);
        $this->assertStringContainsString('Last Twelve Month Salary Details', $docXml);
        $this->assertStringContainsString('TRANSFER', $docXml);
        $this->assertStringContainsString('CASH', $docXml);
        $this->assertStringNotContainsString('AUTOTECH UNIQUE LEGAL', $docXml);

        // Bulk department PDF
        $bulkPdf = $this->actingAsScoped($hr)
            ->post(route('salary-slips.pdf'), [
                'mode' => 'multi',
                'department_id' => $org['department']->id,
                'from_month' => '2025-07',
                'to_month' => '2025-12',
                'letterhead' => 1,
            ]);
        $bulkPdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $bulkPdf->streamedContent());
    }

    public function test_employee_self_service_is_limited_to_own_slip_and_manager_is_forbidden(): void
    {
        $org = $this->makeCompany('SCP');
        $otherDept = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Cutting',
            'code' => 'CUT',
            'is_active' => true,
        ]);

        $mine = $this->makeEmployee($org, 'EMP1');
        $mine->update(['first_name' => 'OWN', 'last_name' => 'PERSON', 'salary_type' => Employee::SALARY_HOURS]);
        EmployeeSalary::query()->create(['employee_id' => $mine->id, 'gross_monthly' => 18000, 'effective_from' => '2025-01-01']);

        $other = $this->makeEmployee($org, 'EMP2');
        $other->update(['first_name' => 'OTHER', 'last_name' => 'PERSON', 'department_id' => $otherDept->id, 'salary_type' => Employee::SALARY_HOURS]);
        EmployeeSalary::query()->create(['employee_id' => $other->id, 'gross_monthly' => 55000, 'effective_from' => '2025-01-01']);

        $empUser = $this->makeUser('employee', $org['company']);
        $mine->update(['user_id' => $empUser->id]);

        $this->actingAsScoped($empUser)
            ->get(route('salary-slips.index'))
            ->assertOk()
            ->assertSee('OWN PERSON')
            ->assertDontSee('OTHER PERSON');

        // Self employee cannot export another employee's ID
        $this->actingAsScoped($empUser)
            ->post(route('salary-slips.pdf'), [
                'mode' => 'single',
                'employee_ids' => [$other->id],
                'month' => '2026-02',
            ])
            ->assertStatus(422);

        // Self employee CAN download their own PDF
        $ownPdf = $this->actingAsScoped($empUser)
            ->post(route('salary-slips.pdf'), [
                'mode' => 'single',
                'employee_ids' => [$mine->id],
                'month' => '2026-02',
            ]);
        $ownPdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $ownPdf->streamedContent());

        // Manager without salary permissions cannot access salary slips
        $manager = $this->makeUser('manager', $org['company']);
        $this->actingAsScoped($manager)->get(route('salary-slips.index'))->assertForbidden();
        $this->actingAsScoped($manager)->post(route('salary-slips.pdf'), ['mode' => 'single'])->assertForbidden();
    }
}
