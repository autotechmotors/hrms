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
        $page->assertSee('bk-i', false)
            ->assertSee('Kotak to Kotak')
            ->assertSee('Kotak to Other')
            ->assertSee('1 ready')
            ->assertSee('1 missing bank');
    }

    public function test_multi_sheet_kotak_exports_preview_and_deletes(): void
    {
        $org = $this->makeCompany('KTK');
        $org['company']->update([
            'legal_name' => 'Autotech Motors',
            'address' => 'Plot 1 to 20, Bagumara',
            'city' => 'Surat',
            'phone' => '9879422176',
        ]);

        $accounts = $this->makeUser('accounts', $org['company']);
        $kotakEmp = $this->makeEmployee($org, 'KTK1');
        $otherEmp = $this->makeEmployee($org, 'SBI1');
        $noBankEmp = $this->makeEmployee($org, 'NOB1');

        EmployeeBankAccount::query()->create([
            'employee_id' => $kotakEmp->id,
            'beneficiary_name' => 'Pankaj Ashok Saste',
            'bank_name' => 'Kotak Mahindra Bank',
            'account_number' => '004549145666',
            'account_last4' => '5666',
            'ifsc' => 'KKBK0000841',
            'branch_name' => 'Kadodra',
            'effective_from' => '2026-11-01',
            'is_active' => true,
        ]);
        EmployeeBankAccount::query()->create([
            'employee_id' => $otherEmp->id,
            'beneficiary_name' => 'Hamja Seikh',
            'bank_name' => 'State Bank of India',
            'account_number' => '35619956679',
            'account_last4' => '6679',
            'ifsc' => 'SBIN0002106',
            'branch_name' => 'Surat',
            'effective_from' => '2026-11-01',
            'is_active' => true,
        ]);

        $this->actingAsScoped($accounts)->post(route('bank.accounts.store'), [
            'label' => 'Kotak Salary',
            'account_holder' => 'Autotech Motors',
            'bank_name' => 'Kotak Mahindra Bank',
            'branch_name' => 'Kadodra',
            'account_number' => '5555522221',
            'ifsc' => 'KKBK0000841',
            'is_primary' => 1,
        ])->assertRedirect();
        $this->actingAsScoped($accounts)->post(route('bank.accounts.store'), [
            'label' => 'Unused Reserve',
            'account_holder' => 'Autotech Motors',
            'bank_name' => 'Kotak Mahindra Bank',
            'branch_name' => 'Ring Road',
            'account_number' => '9999888877',
            'ifsc' => 'KKBK0000842',
            'is_primary' => 0,
        ])->assertRedirect();

        $primaryAccount = CompanyBankAccount::query()->where('company_id', $org['company']->id)->where('is_primary', true)->firstOrFail();
        $unusedAccount = CompanyBankAccount::query()->where('company_id', $org['company']->id)->where('is_primary', false)->firstOrFail();

        $sheet1 = SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'title' => '7D · Nov 2026',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-15',
            'status' => 'approved',
        ]);
        $sheet2 = SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'title' => 'Bonding · Nov 2026',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-15',
            'status' => 'approved',
        ]);

        SalarySheetLine::query()->create([
            'salary_sheet_id' => $sheet1->id,
            'employee_id' => $kotakEmp->id,
            'net' => 20000,
            'days' => [],
            'breakdown' => [],
        ]);
        SalarySheetLine::query()->create([
            'salary_sheet_id' => $sheet1->id,
            'employee_id' => $noBankEmp->id,
            'net' => 4500,
            'days' => [],
            'breakdown' => [],
        ]);
        SalarySheetLine::query()->create([
            'salary_sheet_id' => $sheet2->id,
            'employee_id' => $otherEmp->id,
            'net' => 2610,
            'days' => [],
            'breakdown' => [],
        ]);

        $this->actingAsScoped($accounts)
            ->getJson(route('bank.preview', ['salary_sheet_ids' => [$sheet1->id, $sheet2->id]]))
            ->assertOk()
            ->assertJson([
                'ready' => 2,
                'kotak' => 1,
                'other' => 1,
                'missing' => 1,
                'review' => 0,
            ]);

        $this->actingAsScoped($accounts)->post(route('bank.batches.store'), [
            'salary_sheet_ids' => [$sheet1->id, $sheet2->id],
            'company_bank_account_id' => $primaryAccount->id,
            'scheduled_on' => '2026-11-18',
        ])->assertRedirect()->assertSessionHas('success');

        $batch = PaymentBatch::query()->where('company_id', $org['company']->id)->firstOrFail();
        $this->assertSame([$sheet1->id, $sheet2->id], $batch->resolvedSheetIds());

        $page = $this->actingAsScoped($accounts)->get(route('bank.index'))->assertOk();
        $page->assertSee('7D · Nov 2026 · Bonding · Nov 2026');

        // 1) Kotak to Kotak Excel check
        $k2k = $this->actingAsScoped($accounts)->get(route('bank.export', ['batch' => $batch->id, 'format' => 'kotak']))->assertOk();
        $this->assertStringContainsString('18-11-26_KOTAK_TO_KOTAK.xlsx', (string) $k2k->headers->get('content-disposition'));
        $tmp1 = tempnam(sys_get_temp_dir(), 'k2k');
        file_put_contents($tmp1, $k2k->streamedContent());
        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp1);
            $ws = $book->getActiveSheet();
            $header1 = (string) $ws->getCell('A1')->getValue();
            $this->assertStringContainsString('AUTOTECH MOTORS', $header1);
            $this->assertStringContainsString('PLOT NO. 1 TO 20, BLOCK NO. 187,PRAMUKH PARK INDUSTRIAL, BAGUMARA,', $header1);
            $this->assertStringContainsString('Palsana, Surat            Mo: 9879422176                               DATE:18-11-26', $header1);
            $this->assertStringContainsString('BRANCH MANAGER', $header1);
            $this->assertStringContainsString('KOTAK MAHINDRA BANK, KADODRA', $header1);
            $this->assertStringContainsString('THE DETAILS OF STAFF AND THE ACCOUNT MENTION BELOW FOR SALARY HALF MONTH OF NOVEMBER 2026', $header1);
            $this->assertSame('SR NO', $ws->getCell('A2')->getValue());
            $this->assertSame('AMOUNT', $ws->getCell('B2')->getValue());
            $this->assertSame('TXN DATE', $ws->getCell('C2')->getValue());
            $this->assertSame('SENDING CUSTOMER AC NO', $ws->getCell('D2')->getValue());
            $this->assertSame('BENEFICIARY BRANCH IFSC', $ws->getCell('E2')->getValue());
            $this->assertSame('BENEFICIARY AC TYPE', $ws->getCell('F2')->getValue());
            $this->assertSame('BENEFICIARY AC NO', $ws->getCell('G2')->getValue());
            $this->assertSame('BENEFICIARY NAME', $ws->getCell('H2')->getValue());
            $this->assertSame('SENDER ADDRESS', $ws->getCell('I2')->getValue());
            $this->assertSame('PAYMENT DETAIL 1', $ws->getCell('J2')->getValue());
            $this->assertSame('PAYMENT DETAIL 2', $ws->getCell('K2')->getValue());
            $this->assertSame('FFFFFF00', $ws->getStyle('A2')->getFill()->getStartColor()->getARGB());

            $this->assertSame('1', (string) $ws->getCell('A3')->getValue());
            $this->assertSame(20000.0, (float) $ws->getCell('B3')->getValue());
            $this->assertSame('18.11.26', $ws->getCell('C3')->getValue());
            $this->assertSame('5555522221', (string) $ws->getCell('D3')->getValue());
            $this->assertSame('KKBK0000841', $ws->getCell('E3')->getValue());
            $this->assertSame('SAVING', $ws->getCell('F3')->getValue());
            $this->assertSame('004549145666', (string) $ws->getCell('G3')->getValue());
            $this->assertSame('Pankaj Ashok Saste', $ws->getCell('H3')->getValue());
            $this->assertSame('KADODRA', $ws->getCell('I3')->getValue());
            $this->assertSame('NEFT', $ws->getCell('J3')->getValue());
            $this->assertSame('SALARY FOR NOVEMBER 2026', $ws->getCell('K3')->getValue());
            $this->assertNull($ws->getCell('A4')->getValue());
            $this->assertSame('=SUM(B3:B3)', $ws->getCell('B5')->getValue());
        } finally {
            @unlink($tmp1);
        }

        // 2) Kotak to Other Excel check
        $k2o = $this->actingAsScoped($accounts)->get(route('bank.export', ['batch' => $batch->id, 'format' => 'other']))->assertOk();
        $this->assertStringContainsString('18-11-26_KOTAK_TO_OTHER.xlsx', (string) $k2o->headers->get('content-disposition'));
        $tmp2 = tempnam(sys_get_temp_dir(), 'k2o');
        file_put_contents($tmp2, $k2o->streamedContent());
        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp2);
            $ws = $book->getActiveSheet();
            $header2 = (string) $ws->getCell('A1')->getValue();
            $this->assertStringContainsString('AUTOTECH MOTORS', $header2);
            $this->assertStringContainsString('PLOT NO. 1 TO 20, BLOCK NO. 187,PRAMUKH PARK INDUSTRIAL, BAGUMARA,', $header2);
            $this->assertStringContainsString('Palsana, Surat            Mo: 9879422176', $header2);
            $this->assertSame('SR NO', $ws->getCell('A2')->getValue());
            $this->assertSame('BENEFICIARY BRANCH IFSC', $ws->getCell('E2')->getValue());
            $this->assertSame('PAYMENT DETAIL 1', $ws->getCell('J2')->getValue());
            $this->assertNull($ws->getCell('K2')->getValue());

            $this->assertSame('1', (string) $ws->getCell('A3')->getValue());
            $this->assertSame(2610.0, (float) $ws->getCell('B3')->getValue());
            $this->assertSame('18.11.26', $ws->getCell('C3')->getValue());
            $this->assertSame('5555522221', (string) $ws->getCell('D3')->getValue());
            $this->assertSame('SBIN0002106', $ws->getCell('E3')->getValue());
            $this->assertSame('SAVING', $ws->getCell('F3')->getValue());
            $this->assertSame('35619956679', (string) $ws->getCell('G3')->getValue());
            $this->assertSame('Hamja Seikh', $ws->getCell('H3')->getValue());
            $this->assertSame('KADODRA', $ws->getCell('I3')->getValue());
            $this->assertSame('NEFT', $ws->getCell('J3')->getValue());
            $this->assertSame('=SUM(B3:B3)', $ws->getCell('B5')->getValue());
        } finally {
            @unlink($tmp2);
        }

        // 3) Company account deletion blocked while batch uses it; unused account deletes cleanly
        $this->actingAsScoped($accounts)
            ->deleteJson(route('bank.accounts.destroy', $primaryAccount))
            ->assertStatus(422);

        $this->actingAsScoped($accounts)
            ->deleteJson(route('bank.accounts.destroy', $unusedAccount))
            ->assertOk()
            ->assertJson(['ok' => true]);
        $this->assertDatabaseMissing('company_bank_accounts', ['id' => $unusedAccount->id]);

        // 4) Payment file delete removes batch & lines, then allows deleting the previously linked company account
        $this->actingAsScoped($accounts)
            ->deleteJson(route('bank.batches.destroy', $batch))
            ->assertOk()
            ->assertJson(['ok' => true]);
        $this->assertDatabaseMissing('payment_batches', ['id' => $batch->id]);
        $this->assertSame(0, PaymentBatch::query()->where('company_id', $org['company']->id)->count());

        $this->actingAsScoped($accounts)
            ->deleteJson(route('bank.accounts.destroy', $primaryAccount))
            ->assertOk()
            ->assertJson(['ok' => true]);
        $this->assertDatabaseMissing('company_bank_accounts', ['id' => $primaryAccount->id]);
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
