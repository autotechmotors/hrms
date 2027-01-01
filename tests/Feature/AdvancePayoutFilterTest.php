<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\AdvancePayoutSheet;
use App\Models\CompanyBankAccount;
use App\Models\Department;
use App\Models\EmployeeBankAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class AdvancePayoutFilterTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_accounts_sees_approve_and_payroll_admin_does_not(): void
    {
        $org = $this->makeCompany('ADF');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);
        $payroll = $this->makeUser('payroll-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'AF1');
        Advance::query()->create([
            'employee_id' => $employee->id,
            'created_by' => $hr->id,
            'title' => 'Fuel',
            'amount' => 1500,
            'emi' => 1500,
            'balance' => 1500,
            'starts_on' => '2027-01-01',
            'status' => 'pending',
        ]);

        $this->actingAsScoped($accounts)
            ->get(route('advances.index'))
            ->assertOk()
            ->assertSee('Approve selected')
            ->assertSee('Generate advance payout Excel')
            ->assertSee('id="adBarGenerateExcel"', false)
            ->assertDontSee('id="adBulkApprovePayout"', false)
            ->assertDontSee('triggerPayoutGenerationForIds', false)
            ->assertSeeInOrder(['Employee', 'Amount', 'Reason', 'Send request'])
            ->assertDontSee('class="ib ad-payout-del"', false);

        $superAdmin = $this->makeUser('super-admin', $org['company']);
        $this->actingAsScoped($superAdmin)
            ->get(route('advances.index'))
            ->assertOk()
            ->assertSee('id="adBarGenerateExcel"', false);

        $this->actingAsScoped($payroll)
            ->get(route('advances.index'))
            ->assertOk()
            ->assertDontSee('Approve selected')
            ->assertDontSee('Generate advance payout Excel');
    }

    public function test_department_and_date_filters_and_bulk_approve(): void
    {
        $org = $this->makeCompany('ADB');
        $other = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Packing',
            'code' => 'PAK',
            'is_active' => true,
        ]);
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);
        $one = $this->makeEmployee($org, 'B1');
        $two = $this->makeEmployee($org, 'B2');
        $two->update(['department_id' => $other->id]);

        $first = Advance::query()->create([
            'employee_id' => $one->id,
            'created_by' => $hr->id,
            'title' => 'One',
            'amount' => 1000,
            'emi' => 1000,
            'balance' => 1000,
            'starts_on' => '2027-01-02',
            'status' => 'pending',
        ]);
        $second = Advance::query()->create([
            'employee_id' => $two->id,
            'created_by' => $hr->id,
            'title' => 'Two',
            'amount' => 2000,
            'emi' => 2000,
            'balance' => 2000,
            'starts_on' => '2027-01-03',
            'status' => 'pending',
        ]);

        $this->actingAsScoped($accounts)
            ->get(route('advances.index', ['department_id' => $other->id, 'from' => '2027-01-01', 'to' => '2027-01-31', 'partial' => 1]))
            ->assertOk()
            ->assertSee('B2')
            ->assertDontSee('B1');

        $this->actingAsScoped($this->makeUser('payroll-admin', $org['company']))
            ->postJson(route('advances.bulk-approve'), ['ids' => [$first->id, $second->id]])
            ->assertForbidden();

        $this->actingAsScoped($accounts)
            ->postJson(route('advances.bulk-approve'), ['ids' => [$first->id, $second->id]])
            ->assertOk()
            ->assertJsonPath('approved', 2);

        $this->assertSame('active', $first->fresh()->status);
        $this->assertSame('active', $second->fresh()->status);
        $this->assertSame($accounts->id, (int) $first->fresh()->decided_by);
    }

    public function test_generate_payout_sheet_lists_who_when_and_amount(): void
    {
        $org = $this->makeCompany('ADP');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);
        $kotak = $this->makeEmployee($org, 'K1');
        $other = $this->makeEmployee($org, 'O1');
        CompanyBankAccount::query()->create([
            'company_id' => $org['company']->id,
            'label' => 'Kotak current',
            'account_holder' => 'Autotech Motors',
            'bank_name' => 'Kotak Mahindra Bank',
            'account_number' => '1234567890',
            'account_last4' => '7890',
            'ifsc' => 'KKBK0001234',
            'is_primary' => true,
        ]);
        EmployeeBankAccount::query()->create([
            'employee_id' => $kotak->id,
            'beneficiary_name' => 'Kotak Person',
            'bank_name' => 'Kotak Mahindra Bank',
            'account_number' => '1111222233',
            'account_last4' => '2233',
            'ifsc' => 'KKBK0001111',
            'effective_from' => '2026-04-01',
            'is_active' => true,
        ]);
        EmployeeBankAccount::query()->create([
            'employee_id' => $other->id,
            'beneficiary_name' => 'Other Person',
            'bank_name' => 'HDFC Bank',
            'account_number' => '9999888877',
            'account_last4' => '8877',
            'ifsc' => 'HDFC0001234',
            'effective_from' => '2026-04-01',
            'is_active' => true,
        ]);
        foreach ([$kotak, $other] as $person) {
            Advance::query()->create([
                'employee_id' => $person->id,
                'created_by' => $hr->id,
                'decided_by' => $accounts->id,
                'decided_at' => '2027-01-04 11:00:00',
                'title' => 'Advance',
                'amount' => 2500,
                'emi' => 2500,
                'balance' => 2500,
                'starts_on' => '2027-01-04',
                'status' => 'active',
            ]);
        }

        $this->actingAsScoped($accounts)
            ->getJson(route('advances.payouts.preview', [
                'from' => '2027-01-01',
                'to' => '2027-01-31',
            ]))
            ->assertOk()
            ->assertJsonPath('kotak', 1)
            ->assertJsonPath('other', 1);

        $this->actingAsScoped($accounts)
            ->postJson(route('advances.payouts.store'), [
                'from' => '2027-01-01',
                'to' => '2027-01-31',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Advance payout sheet generated.');

        $sheet = AdvancePayoutSheet::query()->firstOrFail();
        $this->assertSame($accounts->id, (int) $sheet->generated_by);
        $this->assertSame(1, (int) $sheet->kotak_count);
        $this->assertSame(1, (int) $sheet->other_count);
        $this->assertEquals(2500, (float) $sheet->kotak_amount);

        $this->actingAsScoped($accounts)
            ->get(route('advances.index'))
            ->assertOk()
            ->assertSee('Kotak to Kotak')
            ->assertSee('Kotak to Other')
            ->assertSee('Payout Excel')
            ->assertSee('K1')
            ->assertSee('O1')
            ->assertDontSee('ad-payout-del', false);

        $excel = $this->actingAsScoped($accounts)
            ->get(route('advances.payouts.excel', [$sheet, 'format' => 'kotak']));
        $excel->assertOk();
        $this->assertStringContainsString('ADVANCE_KOTAK_TO_KOTAK', (string) $excel->headers->get('content-disposition'));

        // Consolidated Payout Excel export includes both Kotak and Other ready employees cleanly.
        $payoutResp = $this->actingAsScoped($accounts)
            ->get(route('advances.payouts.excel', [$sheet, 'format' => 'payout']));
        $payoutResp->assertOk();
        $this->assertStringContainsString('ADVANCE_PAYOUT', (string) $payoutResp->headers->get('content-disposition'));
        $payoutBook = $this->readXlsxResponse($payoutResp);
        $payoutRows = $payoutBook->getActiveSheet()->toArray(null, false, false);
        $payoutJson = json_encode($payoutRows);
        $this->assertStringContainsString('Employee Code', $payoutJson);
        $this->assertStringContainsString('K1', $payoutJson);
        $this->assertStringContainsString('O1', $payoutJson);

        $this->actingAsScoped($this->makeUser('payroll-admin', $org['company']))
            ->postJson(route('advances.payouts.store'), [
                'from' => '2027-01-01',
                'to' => '2027-01-31',
            ])
            ->assertForbidden();

        // Multi-time generation: generating again over already-batched approved advances succeeds anytime.
        $secondGen = $this->actingAsScoped($accounts)
            ->postJson(route('advances.payouts.store'), [
                'from' => '2027-01-01',
                'to' => '2027-01-31',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Advance payout sheet generated.');
        $secondSheet = AdvancePayoutSheet::query()->findOrFail((int) $secondGen->json('id'));
        $this->assertNotSame($sheet->id, $secondSheet->id);

        // Deleting a generated payout sheet is strictly limited to Super Admin (403 for Accounts / HR Admin).
        $this->actingAsScoped($accounts)
            ->deleteJson(route('advances.payouts.destroy', $sheet))
            ->assertForbidden();
        $this->actingAsScoped($hr)
            ->deleteJson(route('advances.payouts.destroy', $sheet))
            ->assertForbidden();

        $superAdmin = $this->makeUser('super-admin', $org['company']);
        $this->actingAsScoped($superAdmin)
            ->get(route('advances.index'))
            ->assertOk()
            ->assertSee('ad-payout-del', false);

        $this->actingAsScoped($superAdmin)
            ->deleteJson(route('advances.payouts.destroy', $sheet))
            ->assertOk();
        $this->assertDatabaseMissing('advance_payout_sheets', ['id' => $sheet->id]);
        $this->actingAsScoped($superAdmin)
            ->deleteJson(route('advances.payouts.destroy', $secondSheet))
            ->assertOk();

        // Department filter on generation scopes only matching department.
        $otherDept = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Cutting',
            'code' => 'CUT',
            'is_active' => true,
        ]);
        $other->update(['department_id' => $otherDept->id]);

        $deptGen = $this->actingAsScoped($accounts)
            ->postJson(route('advances.payouts.store'), [
                'from' => '2027-01-01',
                'to' => '2027-01-31',
                'department_id' => $otherDept->id,
            ])
            ->assertOk()
            ->assertJsonPath('kotak_url', null);
        $this->assertNotNull($deptGen->json('other_url'));
        $this->assertNotNull($deptGen->json('payout_url'));
    }

    private function readXlsxResponse($response): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $tmp = tempnam(sys_get_temp_dir(), 'adv_xlsx_');
        file_put_contents($tmp, $response->streamedContent());
        try {
            return \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
        } finally {
            @unlink($tmp);
        }
    }
}
