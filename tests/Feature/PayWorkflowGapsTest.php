<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\EmployeeBankAccount;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Operations\SalarySheetBuilder;
use App\Services\Operations\SalarySlipBuilder;
use App\Support\SalarySlipRatio;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class PayWorkflowGapsTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_ratio_split_always_adds_up_to_gross(): void
    {
        $this->assertSame([4000, 3000, 3000], SalarySlipRatio::split(10000));
        foreach ([0, 1, 3, 7, 999, 12345, 39825] as $gross) {
            $this->assertSame($gross, array_sum(SalarySlipRatio::split($gross)));
        }
    }

    public function test_months_do_not_shift_on_the_31st(): void
    {
        Carbon::setTestNow('2026-03-31 10:00:00');
        $builder = app(SalarySlipBuilder::class);

        $this->assertSame(['2026-02'], $builder->resolveMonths(['month' => '2026-02'], 'single'));
        $this->assertSame(['2026-01', '2026-02', '2026-03'], $builder->resolveMonths(['from_month' => '2026-01', 'to_month' => '2026-03'], 'multi'));
        Carbon::setTestNow();
    }

    public function test_worker_role_gets_own_salary_bank_and_advances(): void
    {
        $org = $this->makeCompany('WRK');
        $worker = Role::query()->create([
            'name' => 'Worker', 'slug' => 'worker', 'is_system' => false,
            'requires_mfa' => false, 'has_parent' => true, 'has_child' => false, 'is_active' => true,
        ]);
        $worker->permissions()->sync(Permission::query()->whereIn('slug', ['dashboard.view', 'attendance.view', 'profile.view'])->pluck('id'));
        Role::query()->where('slug', 'device-administrator')->firstOrFail()
            ->permissions()->attach(Permission::query()->where('slug', 'employee_bank.view')->value('id'));

        $mine = $this->makeEmployee($org, 'WK1');
        $other = $this->makeEmployee($org, 'WK2');
        $login = User::factory()->create(['is_active' => true]);
        $login->roles()->sync([$worker->id]);
        $login->scopes()->create(['scope_type' => 'company', 'scope_id' => $org['company']->id]);
        $mine->update(['user_id' => $login->id, 'role_id' => $worker->id]);

        $this->actingAsScoped($login->fresh())->get(route('advances.records'))->assertForbidden();

        (require base_path('database/migrations/2026_12_29_100000_grant_self_service_to_staff_roles.php'))->up();
        $login = $login->fresh();

        $this->actingAsScoped($login)->postJson(route('advances.store'), ['employee_id' => $mine->id, 'title' => 'Own', 'amount' => 300])->assertForbidden();
        $this->actingAsScoped($login)->get(route('advances.index'))
            ->assertOk()
            ->assertDontSee('id="adCreate"', false)
            ->assertDontSee('id="adEditModal"', false);
        $this->actingAsScoped($login)->get(route('advances.records.show', $mine))->assertOk();
        $this->actingAsScoped($login)->get(route('advances.records.show', $other))->assertNotFound();
        $this->actingAsScoped($login)->get(route('salary-sheets.index'))->assertOk();
        $this->actingAsScoped($login)->get(route('salary-slips.index'))->assertOk()->assertDontSee('WK2');
        $this->assertContains($this->actingAsScoped($login)->get(route('employees.show', $other))->getStatusCode(), [403, 404]);

        $this->actingAsScoped($login)->post(route('employees.bank-accounts.store', $mine), [
            'beneficiary_name' => '',
            'bank_name' => '',
            'account_number' => '1122334455',
            'ifsc' => 'zzqb0001234',
            'effective_from' => '2026-12-01',
        ])->assertRedirect();

        $bank = EmployeeBankAccount::query()->where('employee_id', $mine->id)->firstOrFail();
        $this->assertSame('ZZQB Bank', $bank->bank_name);
        $this->assertSame('ZZQB0001234', $bank->ifsc);
        $this->assertSame($mine->full_name, $bank->beneficiary_name);
        $this->actingAsScoped($login)->get(route('profile.edit'))->assertOk()->assertSee('1122334455');

        $this->assertFalse(Role::query()->where('slug', 'device-administrator')->firstOrFail()->permissions()->where('slug', 'employee_bank.view')->exists());
    }

    public function test_approved_advance_lands_on_pending_sheet_and_slip(): void
    {
        $org = $this->makeCompany('ADV');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $person = $this->makeEmployee($org, 'AD1');
        $person->update(['salary_type' => 'piece', 'joining_date' => '2026-11-20']);
        $sheets = app(SalarySheetBuilder::class);

        $first = $sheets->make((int) $org['company']->id, (int) $org['department']->id, [(int) $person->id], '2026-12-01', '2026-12-15', $hr->id, 'First half', [(int) $person->id => ['amount' => 6000]]);
        $advance = Advance::query()->create([
            'employee_id' => $person->id, 'created_by' => $hr->id, 'title' => 'Festival', 'amount' => 8000,
            'emi' => 8000, 'balance' => 8000, 'starts_on' => '2026-12-02', 'status' => 'pending',
        ]);

        $this->actingAsScoped($hr)->postJson(route('advances.approve', $advance))->assertOk();
        $line = $first->lines()->first();
        $this->assertEquals(6000, (float) $line->advance);
        $this->assertEquals(0, (float) $line->net);

        $this->actingAsScoped($hr)->postJson(route('salary-sheets.approve', $first))->assertOk();
        $this->assertEquals(2000, (float) $advance->fresh()->balance);

        $second = $sheets->make((int) $org['company']->id, (int) $org['department']->id, [(int) $person->id], '2026-12-16', '2026-12-31', $hr->id, 'Second half', [(int) $person->id => ['amount' => 4000]]);

        $slip = app(SalarySlipBuilder::class)->buildSlips($hr, ['mode' => 'single', 'month' => '2026-12', 'employee_ids' => [$person->id]])['slips'][0];
        $this->assertSame('pending', $slip['source']);
        $this->assertSame(['basic' => 4000, 'allowances' => 3000, 'other_benefits' => 3000, 'gross' => 10000], $slip['earnings']);
        $this->assertSame(8000, $slip['deductions']['advance']);
        $this->assertSame(0, $slip['deductions']['other']);
        $this->assertSame(2000, $slip['net_payable']);
        $this->assertSame(0, $slip['deductions']['advance_left']);

        $cert = app(SalarySlipBuilder::class)->buildSlips($hr, ['mode' => 'multi', 'from_month' => '2026-02', 'to_month' => '2026-12', 'employee_ids' => [$person->id]])['slips'][0];
        $this->assertSame('Last 11 Months', $cert['duration_text']);
        $this->assertStringContainsString('Eleven Month Salary Details (Feb-2026 to Dec-2026)', $cert['section_heading']);

        $this->actingAsScoped($hr)
            ->get(route('salary-slips.index', ['salary_sheet_id' => $second->id]))
            ->assertOk()
            ->assertSee('DEC-2026')
            ->assertSee('No bank')
            ->assertSee('without bank details');
    }
}
