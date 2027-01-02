<?php

namespace Tests\Feature;

use App\Models\EmployeeDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
            ->assertSee('data-ef-pane="identity"', false)
            ->assertSee('data-ef-pane="contact"', false)
            ->assertSee('data-ef-pane="placement"', false)
            ->assertSee('data-ef-pane="terms"', false)
            ->assertSee('data-ef-pane="pay"', false)
            ->assertDontSee('data-ef-tab=', false)
            ->assertDontSee('data-ef-step=', false)
            ->assertSee('name="photograph" form="employeeForm"', false)
            ->assertSeeInOrder(['class="ef-aside"', 'data-ef-pane="bank"', 'id="account_number"', 'form="employeeForm"', 'data-ef-pane="documents"'], false);

        $this->actingAsScoped($hr)->get(route('employees.create'))
            ->assertOk()
            ->assertSee('data-ef-pane="identity"', false)
            ->assertDontSee('data-ef-pane="pay"', false)
            ->assertDontSee('data-ef-pane="documents"', false);
    }

    public function test_documents_upload_and_delete_from_the_edit_sidebar(): void
    {
        Storage::fake('local');
        $this->seedAccess();
        $org = $this->makeCompany('DOC');
        $employee = $this->makeEmployee($org, 'DOC1');
        $admin = $this->makeUser('super-admin', $org['company']);

        $uploaded = $this->actingAsScoped($admin)
            ->postJson(route('employees.documents.store', $employee), [
                'title' => 'Aadhaar card',
                'document' => UploadedFile::fake()->create('aadhaar.pdf', 20, 'application/pdf'),
            ])
            ->assertOk()
            ->assertJsonPath('count', 1);
        $this->assertStringContainsString('Aadhaar card', $uploaded->json('html'));

        $this->actingAsScoped($admin)->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertSee('Aadhaar card');

        $document = EmployeeDocument::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->actingAsScoped($admin)
            ->deleteJson(route('employees.documents.destroy', [$employee, $document]))
            ->assertOk()
            ->assertJsonPath('count', 0);
        $this->assertDatabaseMissing('employee_documents', ['id' => $document->id]);
    }

    public function test_employee_update_saves_hours_shift_and_salary_together(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('PAY');
        $employee = $this->makeEmployee($org, 'PAY1');
        $admin = $this->makeUser('super-admin', $org['company']);
        $base = [
            'first_name' => 'Asha',
            'last_name' => 'Patel',
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ];
        $hours = http_build_query([
            'mode' => 'own',
            'shift_kind' => 'day',
            'weekday_start' => '10:00',
            'weekday_end' => '19:00',
            'night_weekday_start' => '21:00',
            'night_weekday_end' => '06:00',
            'day_works_sunday' => '0',
            'works_sunday' => '0',
        ]);
        $shift = http_build_query(['year' => now()->year, 'month' => now()->month, 'continuous' => 'night']);

        $this->actingAsScoped($admin)->put(route('employees.update', $employee), $base + [
            'pay_changes' => [
                'hours' => $hours,
                'shift' => [$shift],
                'salary' => http_build_query(['gross_monthly' => '0', 'effective_from' => '2026-04-01']),
            ],
        ])->assertSessionHasErrors('pay');
        $this->assertSame('Test', $employee->fresh()->first_name);
        $this->assertDatabaseMissing('employee_work_hours', ['employee_id' => $employee->id]);

        $this->actingAsScoped($admin)->put(route('employees.update', $employee), $base + [
            'pay_changes' => [
                'hours' => $hours,
                'shift' => [$shift],
                'salary' => http_build_query(['gross_monthly' => '18000', 'effective_from' => '2026-04-01']),
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame('Asha', $employee->fresh()->first_name);
        $this->assertDatabaseHas('employee_work_hours', ['employee_id' => $employee->id, 'uses_department' => false, 'shift_kind' => 'night']);
        $this->assertDatabaseHas('employee_salaries', ['employee_id' => $employee->id, 'gross_monthly' => 18000]);

        $this->get(route('employees.edit', $employee))->assertOk()->assertSee('name="month_only" value="1"', false);
        $this->put(route('employees.update', $employee), $base + [
            'pay_changes' => [
                'shift' => [http_build_query(['year' => now()->year, 'month' => now()->month, 'month_only' => 1, 'continuous' => 'day'])],
            ],
        ])->assertSessionHasNoErrors();
        $schedule = app(\App\Services\Operations\ShiftSchedule::class);
        $this->assertSame('day', $schedule->kindOn($employee->fresh(), now()));
        $this->assertSame('night', $schedule->kindOn($employee->fresh(), now()->startOfMonth()->addMonth()));
    }
}
