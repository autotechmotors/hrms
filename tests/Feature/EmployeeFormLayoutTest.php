<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class EmployeeFormLayoutTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    public function test_employee_form_lists_its_sections_and_keeps_the_photo_on_the_form(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('EFL');
        $employee = $this->makeEmployee($org, 'EFL1');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertSee('data-ef-tab="identity"', false)
            ->assertSee('data-ef-tab="contact"', false)
            ->assertSee('data-ef-tab="placement"', false)
            ->assertSee('data-ef-tab="terms"', false)
            ->assertSee('data-ef-tab="pay"', false)
            ->assertSee('name="photograph" form="employeeForm"', false);

        $this->actingAsScoped($hr)->get(route('employees.create'))
            ->assertOk()
            ->assertSee('data-ef-tab="identity"', false)
            ->assertDontSee('data-ef-tab="pay"', false);
    }
}
