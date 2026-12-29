<?php

namespace Tests\Feature;

use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class EmployeeSalaryTypeFilterTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    public function test_employee_list_filters_by_salary_and_piece(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('STF');
        $this->makeEmployee($org, 'HRS001');
        $piece = $this->makeEmployee($org, 'PCS001');
        $piece->update(['salary_type' => Employee::SALARY_PIECE]);
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)->get(route('employees.index', ['salary_type' => 'piece']))
            ->assertOk()
            ->assertSee('name="salary_type"', false)
            ->assertSee('PCS001')
            ->assertDontSee('HRS001');

        $this->actingAsScoped($hr)->get(route('employees.index', ['salary_type' => 'hours', 'partial' => 1]))
            ->assertOk()
            ->assertSee('HRS001')
            ->assertDontSee('PCS001');

        $this->actingAsScoped($hr)->get(route('employees.index', ['salary_type' => 'other', 'partial' => 1]))
            ->assertOk()
            ->assertSee('HRS001')
            ->assertSee('PCS001');
    }
}
