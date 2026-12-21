<?php

namespace Tests\Feature;

use App\Models\CompanyBankAccount;
use App\Models\EmployeeBankAccount;
use App\Models\PaymentBatch;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class BankTransferTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_company_account_keeps_gst_optional_and_the_bulk_file_pays_each_net(): void
    {
        $org = $this->makeCompany('BNK');
        $accounts = $this->makeUser('accounts', $org['company']);
        $paid = $this->makeEmployee($org, 'BNK1');
        $unpaid = $this->makeEmployee($org, 'BNK2');
        EmployeeBankAccount::query()->create([
            'employee_id' => $paid->id,
            'beneficiary_name' => 'Ravi Solanki',
            'bank_name' => 'Example Bank',
            'account_number' => '111122223333',
            'account_last4' => '3333',
            'ifsc' => 'EXAM0001111',
            'branch_name' => 'Plant Road',
            'effective_from' => '2026-04-01',
            'is_active' => true,
        ]);

        $this->actingAsScoped($accounts)->post(route('bank.accounts.store'), [
            'label' => 'Salary',
            'account_holder' => 'Autotech',
            'bank_name' => 'Example Bank',
            'branch_name' => 'Main',
            'account_number' => '555566667777',
            'ifsc' => 'exam0002222',
            'is_primary' => 1,
        ])->assertRedirect()->assertSessionHas('success');

        $this->actingAsScoped($accounts)->post(route('bank.accounts.store'), [
            'label' => 'Salary',
            'account_holder' => 'Autotech',
            'bank_name' => 'Example Bank',
            'account_number' => '555566667778',
            'ifsc' => 'EXAM0002222',
            'gst_number' => 'not-a-gst',
        ])->assertSessionHasErrors('gst_number');

        $this->actingAsScoped($accounts)->post(route('bank.accounts.store'), [
            'label' => 'Current',
            'account_holder' => 'Autotech Motors',
            'bank_name' => 'Example Bank',
            'branch_name' => 'Ring Road',
            'account_number' => '555566667779',
            'ifsc' => 'EXAM0003333',
            'gst_number' => '24abcde1234f1z5',
            'is_primary' => 1,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(1, CompanyBankAccount::query()->where('is_primary', true)->count());

        $page = $this->actingAsScoped($accounts)->get(route('bank.index'))->assertOk()->getContent();
        $this->assertStringContainsString('24ABCDE1234F1Z5', $page);
        $this->assertStringNotContainsString('555566667779', $page);

        $sheet = SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'title' => 'September',
            'starts_on' => '2026-09-01',
            'ends_on' => '2026-09-30',
            'status' => 'approved',
        ]);
        SalarySheetLine::query()->create([
            'salary_sheet_id' => $sheet->id,
            'employee_id' => $paid->id,
            'net' => 18000.50,
            'days' => [],
            'breakdown' => [],
        ]);
        SalarySheetLine::query()->create([
            'salary_sheet_id' => $sheet->id,
            'employee_id' => $unpaid->id,
            'net' => 9000,
            'days' => [],
            'breakdown' => [],
        ]);
        $accountId = CompanyBankAccount::query()->where('gst_number', '24ABCDE1234F1Z5')->value('id');

        $this->actingAsScoped($accounts)->post(route('bank.batches.store'), [
            'salary_sheet_id' => $sheet->id,
            'company_bank_account_id' => $accountId,
            'scheduled_on' => '2026-10-01',
        ])->assertRedirect()->assertSessionHas('success');

        $batchId = PaymentBatch::query()->value('id');
        $response = $this->actingAsScoped($accounts)->get(route('bank.export', $batchId))->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('content-disposition'));

        $tmp = tempnam(sys_get_temp_dir(), 'bk');
        file_put_contents($tmp, $response->streamedContent());
        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
            $this->assertSame(2, $book->getSheetCount());
            $tab = $book->getSheetByName('Ready');
            $this->assertSame('Debit Account Number', $tab->getCell('A1')->getValue());
            $this->assertSame('Debit IFSC', $tab->getCell('B1')->getValue());
            $this->assertSame('Employee Code', $tab->getCell('C1')->getValue());
            $this->assertSame('Name', $tab->getCell('D1')->getValue());
            $this->assertSame('Account Holder Name', $tab->getCell('E1')->getValue());
            $this->assertSame('IFSC Code', $tab->getCell('F1')->getValue());
            $this->assertSame('Account Number', $tab->getCell('G1')->getValue());
            $this->assertSame('Net Salary', $tab->getCell('H1')->getValue());
            $this->assertSame('555566667779', $tab->getCell('A2')->getValue());
            $this->assertSame('EXAM0003333', $tab->getCell('B2')->getValue());
            $this->assertSame('BNK1', $tab->getCell('C2')->getValue());
            $this->assertSame('Ravi Solanki', $tab->getCell('E2')->getValue());
            $this->assertSame('EXAM0001111', $tab->getCell('F2')->getValue());
            $this->assertSame('111122223333', $tab->getCell('G2')->getValue());
            $this->assertSame(18001.0, (float) $tab->getCell('H2')->getValue());
            $this->assertSame('', (string) $tab->getCell('C3')->getValue());

            $missing = $book->getSheetByName('Missing bank');
            $this->assertSame('BNK2', $missing->getCell('A2')->getValue());
            $this->assertSame(9000.0, (float) $missing->getCell('C2')->getValue());
            $this->assertSame('No active bank account', $missing->getCell('D2')->getValue());
        } finally {
            @unlink($tmp);
        }

        $page = $this->actingAsScoped($accounts)->get(route('bank.index', ['salary_sheet_id' => $sheet->id]))->assertOk();
        $page->assertSee('bk-i', false)->assertSee('Download Excel')->assertSee('1 ready')->assertSee('1 missing bank');
    }

    public function test_sample_debit_account_cannot_prepare_a_file(): void
    {
        $org = $this->makeCompany('SMP');
        $accounts = $this->makeUser('accounts', $org['company']);
        $paid = $this->makeEmployee($org, 'SMP1');
        EmployeeBankAccount::query()->create([
            'employee_id' => $paid->id,
            'beneficiary_name' => 'Ravi Solanki',
            'bank_name' => 'Example Bank',
            'account_number' => '111122223333',
            'account_last4' => '3333',
            'ifsc' => 'EXAM0001111',
            'effective_from' => '2026-04-01',
            'is_active' => true,
        ]);
        $this->actingAsScoped($accounts)->post(route('bank.accounts.store'), [
            'label' => 'Salary',
            'account_holder' => 'Autotech',
            'bank_name' => 'Sample Bank',
            'account_number' => '123456789012',
            'ifsc' => 'SBIN0001234',
            'is_primary' => 1,
        ])->assertRedirect();

        $sheet = SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'title' => 'Sample debit',
            'starts_on' => '2026-09-01',
            'ends_on' => '2026-09-30',
            'status' => 'approved',
        ]);
        SalarySheetLine::query()->create([
            'salary_sheet_id' => $sheet->id,
            'employee_id' => $paid->id,
            'net' => 1000,
            'days' => [],
            'breakdown' => [],
        ]);
        $accountId = CompanyBankAccount::query()->where('company_id', $org['company']->id)->value('id');

        $this->actingAsScoped($accounts)->post(route('bank.batches.store'), [
            'salary_sheet_id' => $sheet->id,
            'company_bank_account_id' => $accountId,
            'scheduled_on' => '2026-10-01',
        ])->assertSessionHasErrors('company_bank_account_id');
        $this->assertSame(0, PaymentBatch::query()->count());
    }
}
