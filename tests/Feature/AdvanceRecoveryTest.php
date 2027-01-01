<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\AdvanceRecovery;
use App\Models\Department;
use App\Models\EmployeeBankAccount;
use App\Models\PaymentBatch;
use App\Models\Role;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use App\Models\User;
use App\Models\UserScope;
use App\Services\Operations\SalarySheetBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class AdvanceRecoveryTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_partial_zero_and_full_recovery_carry_forward_month_to_month(): void
    {
        [$org, $hr, $accounts, $employee] = $this->piecePerson('RCV', 20000);
        $advance = $this->activeAdvance($employee->id, $hr->id, 10000, '2026-11-10');

        $december = $this->sheet($org, $hr, $employee, '2026-12-01', '2026-12-31', 20000);
        $line = $december->lines->first();
        $this->assertSame(10000.0, (float) $line->advance);
        $this->assertSame(10000.0, (float) $line->net);

        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$december, $line]), [
                'advance_id' => $advance->id,
                'amount' => 3000,
                'reason' => 'Employee requested partial deduction.',
                'confirmed' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('recovery.amount', 3000)
            ->assertJsonPath('recovery.remaining', 7000);

        $this->actingAsScoped($accounts)->postJson(route('salary-sheets.approve', $december))->assertOk();
        $advance->refresh();
        $this->assertSame('active', $advance->status);
        $this->assertSame(7000.0, (float) $advance->balance);
        $this->assertSame(3000.0, (float) $line->fresh()->advance);

        $january = $this->sheet($org, $hr, $employee, '2027-01-01', '2027-01-31', 20000);
        $janLine = $january->lines->first();
        $this->assertSame(7000.0, (float) $janLine->advance);

        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$january, $janLine]), [
                'advance_id' => $advance->id,
                'amount' => 0,
                'reason' => 'Recovery postponed to next month.',
                'confirmed' => 1,
            ])
            ->assertOk();
        $this->actingAsScoped($accounts)->postJson(route('salary-sheets.approve', $january))->assertOk();
        $this->assertSame(7000.0, (float) $advance->fresh()->balance);

        $february = $this->sheet($org, $hr, $employee, '2027-02-01', '2027-02-28', 20000);
        $this->assertSame(7000.0, (float) $february->lines->first()->advance);
        $this->actingAsScoped($accounts)->postJson(route('salary-sheets.approve', $february))->assertOk();
        $advance->refresh();
        $this->assertSame('completed', $advance->status);
        $this->assertSame(0.0, (float) $advance->balance);
        $this->assertDatabaseHas('advance_recovery_events', [
            'advance_id' => $advance->id,
            'event' => 'edited',
        ]);
    }

    public function test_multiple_advances_recover_independently_and_negative_salary_is_not_clamped(): void
    {
        [$org, $hr, $accounts, $employee] = $this->piecePerson('MUL', 5000);
        $first = $this->activeAdvance($employee->id, $hr->id, 4000, '2026-11-02');
        $second = $this->activeAdvance($employee->id, $hr->id, 3000, '2026-11-20');

        $sheet = $this->sheet($org, $hr, $employee, '2026-12-01', '2026-12-31', 5000);
        $line = $sheet->lines->first();
        $this->assertSame(5000.0, (float) $line->advance);
        $this->assertSame(0.0, (float) $line->net);

        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$sheet, $line]), [
                'advance_id' => $first->id,
                'amount' => 4000,
                'confirmed' => 1,
            ])
            ->assertOk();
        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$sheet, $line->fresh()]), [
                'advance_id' => $second->id,
                'amount' => 3000,
                'confirmed' => 1,
            ])
            ->assertOk();

        $line->refresh();
        $this->assertSame(7000.0, (float) $line->advance);
        $this->assertSame(-2000.0, (float) $line->net);

        $this->actingAsScoped($accounts)
            ->postJson(route('salary-sheets.approve', $sheet))
            ->assertStatus(422);

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.show', $sheet))
            ->assertOk()
            ->assertSee('Review the recovery amount before approving payroll.');

        $this->actingAsScoped($accounts)
            ->postJson(route('salary-sheets.approve', $sheet), ['review_ok' => 1])
            ->assertOk();

        $this->assertSame(0.0, (float) $first->fresh()->balance);
        $this->assertSame(0.0, (float) $second->fresh()->balance);

        EmployeeBankAccount::query()->create([
            'employee_id' => $employee->id,
            'beneficiary_name' => 'Test MUL',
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
            'bank_name' => 'Example Bank',
            'account_number' => '555566667777',
            'ifsc' => 'EXAM0002222',
            'is_primary' => 1,
        ])->assertRedirect();
        $accountId = \App\Models\CompanyBankAccount::query()->value('id');
        $this->actingAsScoped($accounts)->post(route('bank.batches.store'), [
            'salary_sheet_id' => $sheet->id,
            'company_bank_account_id' => $accountId,
            'scheduled_on' => '2027-01-02',
        ])->assertSessionHasErrors('salary_sheet_id');
        $this->assertSame(0, PaymentBatch::query()->count());

        $payout = $this->actingAsScoped($accounts)->get(route('salary-sheets.payout-excel', $sheet));
        $payout->assertOk();
    }

    public function test_reduced_deduction_needs_a_reason_and_cannot_exceed_outstanding(): void
    {
        [$org, $hr, , $employee] = $this->piecePerson('VAL', 20000);
        $advance = $this->activeAdvance($employee->id, $hr->id, 10000, '2026-12-01');
        $sheet = $this->sheet($org, $hr, $employee, '2026-12-01', '2026-12-31', 20000);
        $line = $sheet->lines->first();

        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$sheet, $line]), [
                'advance_id' => $advance->id,
                'amount' => 2000,
                'confirmed' => 1,
            ])
            ->assertStatus(422);

        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$sheet, $line]), [
                'advance_id' => $advance->id,
                'amount' => -1,
                'reason' => 'Bad amount',
                'confirmed' => 1,
            ])
            ->assertStatus(422);

        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$sheet, $line]), [
                'advance_id' => $advance->id,
                'amount' => 12000,
                'confirmed' => 1,
            ])
            ->assertStatus(422);
    }

    public function test_parent_outside_the_tree_and_accounts_deduction_edit_permissions(): void
    {
        [$org, $hr, $accounts, $employee] = $this->piecePerson('SCP', 20000);
        $advance = $this->activeAdvance($employee->id, $hr->id, 2000, '2026-12-01');
        $sheet = $this->sheet($org, $hr, $employee, '2026-12-01', '2026-12-31', 20000);
        $line = $sheet->lines->first();

        // Accounts can edit advance deductions on pending salary lines across departments.
        $this->actingAsScoped($accounts)
            ->postJson(route('salary-sheets.line.advance', [$sheet, $line]), [
                'advance_id' => $advance->id,
                'amount' => 500,
                'reason' => 'Management decision.',
                'confirmed' => 1,
            ])
            ->assertOk();

        $other = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Other',
            'code' => 'OTH',
            'is_active' => true,
        ]);
        $payroll = User::factory()->create(['is_active' => true]);
        $payroll->roles()->sync([Role::query()->where('slug', 'payroll-admin')->value('id')]);
        UserScope::query()->create([
            'user_id' => $payroll->id,
            'scope_type' => 'department',
            'scope_id' => $other->id,
        ]);

        $this->actingAsScoped($payroll->refresh())
            ->postJson(route('salary-sheets.line.advance', [$sheet, $line]), [
                'advance_id' => $advance->id,
                'amount' => 500,
                'reason' => 'Management decision.',
                'confirmed' => 1,
            ])
            ->assertNotFound();

        $this->actingAsScoped($payroll)
            ->postJson(route('advances.approve', $advance))
            ->assertForbidden();
    }

    public function test_concurrent_edit_keeps_one_recovery_row_and_approved_sheets_stay_frozen(): void
    {
        [$org, $hr, $accounts, $employee] = $this->piecePerson('LCK', 20000);
        $advance = $this->activeAdvance($employee->id, $hr->id, 8000, '2026-12-01');
        $sheet = $this->sheet($org, $hr, $employee, '2026-12-01', '2026-12-31', 20000);
        $line = $sheet->lines->first();

        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$sheet, $line]), [
                'advance_id' => $advance->id,
                'amount' => 2500,
                'reason' => 'Employee requested partial deduction.',
                'confirmed' => 1,
            ])
            ->assertOk();
        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$sheet, $line->fresh()]), [
                'advance_id' => $advance->id,
                'amount' => 1500,
                'reason' => 'Financial difficulty.',
                'confirmed' => 1,
            ])
            ->assertOk();

        $this->assertSame(1, AdvanceRecovery::query()->where('advance_id', $advance->id)->where('salary_sheet_id', $sheet->id)->count());
        $this->assertSame(1500.0, (float) AdvanceRecovery::query()->where('advance_id', $advance->id)->value('amount'));

        $this->actingAsScoped($accounts)->postJson(route('salary-sheets.approve', $sheet))->assertOk();
        $this->assertSame(6500.0, (float) $advance->fresh()->balance);

        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$sheet, $line->fresh()]), [
                'advance_id' => $advance->id,
                'amount' => 1000,
                'reason' => 'Management decision.',
                'confirmed' => 1,
            ])
            ->assertStatus(422);

        $debit = \App\Models\CompanyBankAccount::query()->create([
            'company_id' => $org['company']->id,
            'label' => 'Salary',
            'account_holder' => 'Autotech',
            'bank_name' => 'Example Bank',
            'account_number' => '555566667777',
            'account_last4' => '7777',
            'ifsc' => 'EXAM0002222',
            'is_primary' => true,
        ]);
        PaymentBatch::query()->create([
            'company_id' => $org['company']->id,
            'salary_sheet_id' => $sheet->id,
            'company_bank_account_id' => $debit->id,
            'scheduled_on' => '2027-01-02',
            'status' => 'exported',
            'total' => 18500,
        ]);
        $this->actingAsScoped($hr)
            ->postJson(route('salary-sheets.line.advance', [$sheet->fresh(), $line->fresh()]), [
                'advance_id' => $advance->id,
                'amount' => 500,
                'reason' => 'Management decision.',
                'confirmed' => 1,
            ])
            ->assertStatus(422);
        $this->assertSame(6500.0, (float) $advance->fresh()->balance);
        $this->assertSame(1500.0, (float) SalarySheetLine::query()->whereKey($line->id)->value('advance'));
    }

    public function test_employee_profile_keeps_advance_history_after_recovery(): void
    {
        [$org, $hr, $accounts, $employee] = $this->piecePerson('HIS', 20000);
        $this->activeAdvance($employee->id, $hr->id, 10000, '2026-11-10');
        $sheet = $this->sheet($org, $hr, $employee, '2026-12-01', '2026-12-31', 20000);
        $this->actingAsScoped($accounts)->postJson(route('salary-sheets.approve', $sheet))->assertOk();

        $this->actingAsScoped($hr)
            ->get(route('employees.show', $employee))
            ->assertOk()
            ->assertSee('Advance history')
            ->assertSee('Completed');
    }

    /**
     * @return array{0: array<string, mixed>, 1: \App\Models\User, 2: \App\Models\User, 3: \App\Models\Employee}
     */
    private function piecePerson(string $code, float $amount): array
    {
        $org = $this->makeCompany($code);
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);
        $employee = $this->makeEmployee($org, $code.'1');
        $employee->update(['salary_type' => 'piece']);

        return [$org, $hr, $accounts, $employee];
    }

    private function activeAdvance(int $employeeId, int $userId, float $amount, string $startsOn): Advance
    {
        return Advance::query()->create([
            'employee_id' => $employeeId,
            'created_by' => $userId,
            'title' => 'Cash',
            'amount' => $amount,
            'emi' => $amount,
            'balance' => $amount,
            'starts_on' => $startsOn,
            'status' => 'active',
            'decided_by' => $userId,
            'decided_at' => now(),
        ]);
    }

    private function sheet(array $org, $hr, $employee, string $start, string $end, float $amount): SalarySheet
    {
        return app(SalarySheetBuilder::class)->make(
            (int) $org['company']->id,
            (int) $org['department']->id,
            [(int) $employee->id],
            $start,
            $end,
            $hr->id,
            'Sheet '.$start,
            [(int) $employee->id => ['amount' => $amount]],
        );
    }
}
