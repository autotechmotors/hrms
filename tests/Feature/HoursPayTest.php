<?php

namespace Tests\Feature;

use App\Models\DepartmentWorkHour;
use App\Models\EmployeeSalary;
use App\Models\EmployeeWorkHour;
use App\Services\Operations\WorkHourResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class HoursPayTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_department_hours_apply_until_a_person_sets_their_own(): void
    {
        $org = $this->makeCompany('HRS');
        $user = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'E1');

        $clocks = [
            'weekday_start' => '09:00',
            'weekday_end' => '17:00',
            'sunday_start' => '08:00',
            'sunday_end' => '13:00',
            'night_weekday_start' => '21:00',
            'night_weekday_end' => '06:00',
        ];

        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.departments.store', $org['department']), $clocks)
            ->assertOk()
            ->assertJsonPath('value', '8');

        $this->assertDatabaseHas('department_work_hours', [
            'department_id' => $org['department']->id,
            'hours_per_day' => 8,
        ]);

        $this->actingAsScoped($user)
            ->get(route('hours-pay.show', $employee))
            ->assertOk()
            ->assertSee('Use department times');

        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.employees.hours', $employee), $clocks + [
                'mode' => 'own',
                'shift_kind' => 'day',
                'weekday_end' => '16:00',
            ])
            ->assertOk();

        $this->assertTrue(
            EmployeeWorkHour::query()->where('employee_id', $employee->id)->where('uses_department', false)->exists()
        );
        $this->assertSame('8.00', DepartmentWorkHour::query()->where('department_id', $org['department']->id)->value('hours_per_day'));
    }

    public function test_monthly_salary_is_stored_for_payroll(): void
    {
        $org = $this->makeCompany('PAY');
        $user = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'E2');
        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.employees.salary', $employee), [
                'gross_monthly' => 25000,
                'effective_from' => '2026-11-01',
            ])
            ->assertOk();

        $this->assertTrue(
            EmployeeSalary::query()->where('employee_id', $employee->id)->where('gross_monthly', 25000)->exists()
        );
    }

    public function test_no_salary_filter_lists_hours_people_without_a_monthly_amount(): void
    {
        $org = $this->makeCompany('NSP');
        $user = $this->makeUser('hr-admin', $org['company']);
        $missing = $this->makeEmployee($org, 'NOSAL');
        $missing->update(['first_name' => 'NoSalary']);
        $paid = $this->makeEmployee($org, 'HASSAL');
        $paid->update(['first_name' => 'HasSalary']);
        $piece = $this->makeEmployee($org, 'PIECE');
        $piece->update(['first_name' => 'PieceOnly', 'salary_type' => 'piece']);
        EmployeeSalary::query()->create([
            'employee_id' => $paid->id,
            'gross_monthly' => 18000,
            'effective_from' => '2026-04-01',
        ]);

        $this->actingAsScoped($user)
            ->get(route('hours-pay.index', ['pay' => 'no_salary']))
            ->assertOk()
            ->assertSee('No salary')
            ->assertSee('NoSalary')
            ->assertDontSee('HasSalary')
            ->assertDontSee('PieceOnly');
    }

    public function test_manager_cannot_open_hours_and_pay(): void
    {
        $org = $this->makeCompany('MGR');
        $user = $this->makeUser('manager', $org['company']);

        $this->actingAsScoped($user)->get(route('hours-pay.index'))->assertForbidden();
    }

    public function test_sunday_night_is_a_department_switch_with_a_break(): void
    {
        $org = $this->makeCompany('SUN');
        $user = $this->makeUser('hr-admin', $org['company']);
        $night = $this->makeEmployee($org, 'N1');
        $day = $this->makeEmployee($org, 'D1');
        EmployeeWorkHour::query()->create([
            'employee_id' => $night->id,
            'uses_department' => true,
            'shift_kind' => 'night',
            'works_sunday' => true,
            'night_weekday_start' => '21:00:00',
            'night_weekday_end' => '06:00:00',
        ]);
        EmployeeWorkHour::query()->create([
            'employee_id' => $day->id,
            'uses_department' => true,
            'shift_kind' => 'day',
            'day_works_sunday' => false,
        ]);

        $hours = app(WorkHourResolver::class);
        $sunday = Carbon::parse('2026-11-15');
        $this->assertTrue($hours->worksSunday($night));
        $this->assertFalse($hours->worksSunday($day));

        $clocks = [
            'weekday_start' => '09:00',
            'weekday_end' => '18:00',
            'sunday_start' => '08:00',
            'sunday_end' => '13:00',
            'works_sunday' => '1',
            'night_weekday_start' => '21:00',
            'night_weekday_end' => '06:00',
            'weekday_break_start' => '13:00',
            'weekday_break_end' => '14:00',
            'night_weekday_break_start' => '01:00',
            'night_weekday_break_end' => '02:00',
        ];

        $this->actingAsScoped($user)
            ->get(route('hours-pay.index'))
            ->assertOk()
            ->assertSee('Day · Sunday')
            ->assertSee('Night · Sunday');

        // Partial break (start without end) is still rejected cleanly.
        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.departments.store', $org['department']), $clocks + [
                'night_works_sunday' => '1',
                'night_sunday_start' => '21:00',
                'night_sunday_end' => '02:00',
                'night_sunday_break_start' => '01:00',
            ])
            ->assertStatus(422);

        // Night Sunday & Day Sunday save cleanly with optional (empty) break fields.
        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.departments.store', $org['department']), $clocks + [
                'works_sunday' => '1',
                'sunday_start' => '08:00',
                'sunday_end' => '13:00',
                'night_works_sunday' => '1',
                'night_sunday_start' => '21:00',
                'night_sunday_end' => '02:00',
            ])
            ->assertOk();

        $this->assertNull(DepartmentWorkHour::query()->where('department_id', $org['department']->id)->value('sunday_break_start'));
        $this->assertNull(DepartmentWorkHour::query()->where('department_id', $org['department']->id)->value('night_sunday_break_start'));

        $pageHtml = $this->actingAsScoped($user)
            ->get(route('hours-pay.index'))
            ->assertOk()
            ->assertSee('window.HRMS.setTimeFieldState', false)
            ->getContent();
        foreach (['sunday_break_start', 'sunday_break_end', 'night_sunday_break_start', 'night_sunday_break_end'] as $breakField) {
            $this->assertMatchesRegularExpression('/name="' . $breakField . '"[^>]*>/', $pageHtml);
            $this->assertDoesNotMatchRegularExpression('/name="' . $breakField . '"[^>]*\brequired\b/', $pageHtml);
        }

        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.departments.store', $org['department']), $clocks + [
                'night_works_sunday' => '1',
                'night_sunday_start' => '21:00',
                'night_sunday_end' => '02:00',
                'night_sunday_break_start' => '01:00',
                'night_sunday_break_end' => '02:00',
            ])
            ->assertOk();

        $night->unsetRelation('workHour');
        $night->unsetRelation('department');
        $day->unsetRelation('workHour');
        $day->unsetRelation('department');

        $this->assertTrue($hours->worksSunday($night->fresh()));
        $this->assertFalse($hours->worksSunday($day->fresh()));

        $window = $hours->windowFor($night->fresh(), $sunday);
        $this->assertSame('21:00', $window['start']);
        $this->assertSame('02:00', $window['end']);
        $this->assertSame(
            ['start' => '01:00', 'end' => '02:00'],
            $hours->breakClocks($night->fresh(), $sunday)
        );

        $this->assertDatabaseHas('department_work_hours', [
            'department_id' => $org['department']->id,
            'works_sunday' => true,
            'night_works_sunday' => true,
        ]);

        $night->workHour->update([
            'uses_department' => false,
            'works_sunday' => true,
            'night_sunday_start' => '22:00:00',
            'night_sunday_end' => '03:00:00',
            'night_sunday_break_start' => '01:00:00',
            'night_sunday_break_end' => '02:00:00',
        ]);
        $own = $night->fresh();
        $ownWindow = $hours->windowFor($own, $sunday);
        $this->assertSame('22:00', $ownWindow['start']);
        $this->assertSame('03:00', $ownWindow['end']);
        $this->assertSame(['start' => '01:00', 'end' => '02:00'], $hours->breakClocks($own, $sunday));

        // Person custom hours also save cleanly without requiring Sunday breaks.
        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.employees.hours', $day), $clocks + [
                'mode' => 'own',
                'shift_kind' => 'day',
                'day_works_sunday' => '1',
                'sunday_start' => '08:00',
                'sunday_end' => '13:00',
                'works_sunday' => '1',
                'night_sunday_start' => '21:00',
                'night_sunday_end' => '02:00',
            ])
            ->assertOk();

        $dayOwn = EmployeeWorkHour::query()->where('employee_id', $day->id)->firstOrFail();
        $this->assertNull($dayOwn->sunday_break_start);
        $this->assertNull($dayOwn->sunday_break_end);
        $this->assertNull($dayOwn->night_sunday_break_start);
        $this->assertNull($dayOwn->night_sunday_break_end);

        // Non-AJAX form submissions redirect cleanly instead of displaying raw JSON.
        $this->actingAsScoped($user)
            ->post(route('hours-pay.departments.store', $org['department']), $clocks + [
                'works_sunday' => '1',
                'sunday_start' => '08:00',
                'sunday_end' => '13:00',
            ])
            ->assertRedirect(route('hours-pay.index'))
            ->assertSessionHas('success');
    }

    public function test_day_sunday_off_at_department_and_own_times(): void
    {
        $org = $this->makeCompany('DAY');
        $user = $this->makeUser('hr-admin', $org['company']);
        $one = $this->makeEmployee($org, 'D1');
        $two = $this->makeEmployee($org, 'D2');
        $hours = app(WorkHourResolver::class);
        $sunday = Carbon::parse('2026-11-15');

        $clocks = [
            'weekday_start' => '09:00',
            'weekday_end' => '18:00',
            'night_weekday_start' => '21:00',
            'night_weekday_end' => '06:00',
            'works_sunday' => '0',
            'night_works_sunday' => '0',
        ];

        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.departments.store', $org['department']), $clocks)
            ->assertOk();

        $this->assertDatabaseHas('department_work_hours', [
            'department_id' => $org['department']->id,
            'works_sunday' => false,
        ]);
        $this->assertFalse($hours->dayWorksSunday($one->fresh()));
        $this->assertFalse($hours->worksSunday($one->fresh(), $sunday));

        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.departments.store', $org['department']), array_merge($clocks, [
                'works_sunday' => '1',
                'sunday_start' => '08:00',
                'sunday_end' => '13:00',
            ]))
            ->assertOk();

        $this->assertDatabaseHas('department_work_hours', [
            'department_id' => $org['department']->id,
            'works_sunday' => true,
        ]);
        $one->unsetRelation('department');
        $this->assertTrue($hours->dayWorksSunday($one->fresh()));

        $this->actingAsScoped($user)
            ->postJson(route('hours-pay.employees.hours', $two), [
                'mode' => 'own',
                'shift_kind' => 'day',
                'weekday_start' => '09:00',
                'weekday_end' => '18:00',
                'night_weekday_start' => '21:00',
                'night_weekday_end' => '06:00',
                'day_works_sunday' => '0',
                'works_sunday' => '0',
            ])
            ->assertOk();

        $this->assertDatabaseHas('employee_work_hours', [
            'employee_id' => $two->id,
            'day_works_sunday' => false,
            'uses_department' => false,
        ]);
        $this->assertFalse($hours->dayWorksSunday($two->fresh()));
        $this->assertTrue($hours->dayWorksSunday($one->fresh()));

        $this->actingAsScoped($user)
            ->get(route('hours-pay.show', $two))
            ->assertOk()
            ->assertSee('Day · Sunday')
            ->assertSee('Off. Paid Sunday, no punch and no cutoff.');
    }
}
