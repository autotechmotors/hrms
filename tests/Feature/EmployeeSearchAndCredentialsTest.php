<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\CompanySetting;
use App\Models\Device;
use App\Models\DeviceTerminalUser;
use App\Models\Employee;
use App\Models\GatePass;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use App\Services\Employees\EmployeeLoginService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class EmployeeSearchAndCredentialsTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
    }

    public function test_full_name_middle_name_email_phone_and_code_search_across_modules(): void
    {
        $org = $this->makeCompany('AUT');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $target = Employee::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'employee_code' => 'AT0269',
            'first_name' => 'JITENDRA',
            'middle_name' => 'RAJESH',
            'last_name' => 'CHATURVEDI',
            'email' => 'jitendra.rc@autotech.local',
            'phone' => '9876543210',
            'alternate_phone' => '9123456780',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ]);

        Employee::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'employee_code' => 'AT0999',
            'first_name' => 'RAMESH',
            'last_name' => 'PATEL',
            'email' => 'ramesh@autotech.local',
            'phone' => '9000000001',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ]);

        $leaveType = LeaveType::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Paid Leave',
            'code' => 'PL',
            'is_paid' => true,
            'annual_days' => 12,
            'is_active' => true,
        ]);
        LeaveRequest::query()->create([
            'employee_id' => $target->id,
            'leave_type_id' => $leaveType->id,
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->toDateString(),
            'days' => 1,
            'reason' => 'Personal work',
            'status' => 'pending',
        ]);
        GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-001',
            'employee_id' => $target->id,
            'created_by' => $hr->id,
            'date' => now()->toDateString(),
            'out_time' => '11:00',
            'duration_minutes' => 60,
            'work_type' => GatePass::WORK_PERSONAL,
            'reason' => 'Bank visit',
            'status' => GatePass::STATUS_PENDING,
        ]);
        Advance::query()->create([
            'employee_id' => $target->id,
            'created_by' => $hr->id,
            'title' => 'Festival advance',
            'amount' => 1000,
            'emi' => 500,
            'balance' => 1000,
            'starts_on' => now()->toDateString(),
            'status' => 'approved',
        ]);
        $sheet = SalarySheet::query()->create([
            'company_id' => $org['company']->id,
            'created_by' => $hr->id,
            'title' => 'Monthly Sheet',
            'starts_on' => now()->startOfMonth()->toDateString(),
            'ends_on' => now()->endOfMonth()->toDateString(),
            'status' => 'approved',
        ]);
        SalarySheetLine::query()->create([
            'salary_sheet_id' => $sheet->id,
            'employee_id' => $target->id,
            'monthly_salary' => 10000,
            'hours_per_day' => 8,
            'hourly_rate' => 50,
            'attended_minutes' => 480,
            'paid_minutes' => 480,
            'ot_minutes' => 0,
            'late_minutes' => 0,
            'early_minutes' => 0,
            'break_minutes' => 0,
            'absence_days' => 0,
            'paid_leave_days' => 0,
            'unpaid_leave_days' => 0,
            'earned' => 10000,
            'advance' => 0,
            'deductions' => 0,
            'net' => 10000,
            'days' => [],
            'breakdown' => [],
        ]);

        foreach ([
            'JITENDRA CHATURVEDI',
            'RAJESH',
            'jitendra.rc@autotech.local',
            '9123456780',
            'AT0269',
        ] as $term) {
            $this->actingAsScoped($hr)
                ->get(route('employees.index', ['q' => $term]))
                ->assertOk()
                ->assertSee('data-copy="Employee ID: AT0269"', false)
                ->assertDontSee('RAMESH PATEL');
        }

        $this->actingAsScoped($hr)
            ->get(route('attendance.index', ['q' => 'JITENDRA CHATURVEDI', 'partial' => 1]))
            ->assertOk()
            ->assertSee('JITENDRA RAJESH CHATURVEDI')
            ->assertDontSee('RAMESH PATEL');

        $this->actingAsScoped($hr)
            ->get(route('shifts.index', ['q' => 'JITENDRA CHATURVEDI', 'partial' => 1]))
            ->assertOk()
            ->assertSee('JITENDRA RAJESH CHATURVEDI')
            ->assertDontSee('RAMESH PATEL');

        $this->actingAsScoped($hr)
            ->get(route('leave.index', ['q' => 'JITENDRA CHATURVEDI']))
            ->assertOk()
            ->assertSee('JITENDRA RAJESH CHATURVEDI');

        $this->actingAsScoped($hr)
            ->get(route('advances.index', ['q' => 'JITENDRA CHATURVEDI']))
            ->assertOk()
            ->assertSee('JITENDRA RAJESH CHATURVEDI');

        $this->actingAsScoped($hr)
            ->get(route('gate-passes.index', ['q' => 'JITENDRA CHATURVEDI']))
            ->assertOk()
            ->assertSee('JITENDRA RAJESH CHATURVEDI');

        $this->actingAsScoped($hr)
            ->get(route('salary-sheets.index', ['q' => 'JITENDRA CHATURVEDI']))
            ->assertOk()
            ->assertSee(now()->format('F Y'));
    }

    public function test_employee_list_shows_full_id_and_masks_password_while_copy_button_preserves_full_values(): void
    {
        $org = $this->makeCompany('AUT');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $employee = $this->makeEmployee($org, 'AT0269');
        $employee->forceFill(['generated_password' => 'jiten0269'])->save();

        $this->assertSame('****269', Employee::maskCredential('jiten0269'));
        $this->assertSame('****A12', Employee::maskCredential('A12'));
        $this->assertSame('', Employee::maskCredential(''));

        $response = $this->actingAsScoped($hr)->get(route('employees.index'));
        $response->assertOk();
        $response->assertSee('>AT0269<', false);
        $response->assertSee('****269');
        $response->assertSee("data-copy=\"Employee ID: AT0269\nPassword: jiten0269\"", false);
        $response->assertDontSee('data-copy="AT0269"', false);
        $response->assertDontSee('data-copy="jiten0269"', false);
        $response->assertDontSee('>jiten0269<', false);
    }

    public function test_create_and_edit_employee_custom_id_and_password_and_live_check(): void
    {
        $org = $this->makeCompany('AUT');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $directorRoleId = Role::query()->where('slug', 'director')->value('id');
        $employeeRoleId = Role::query()->where('slug', 'employee')->value('id');

        $manager = $this->makeEmployee($org, 'DIR001');
        $manager->forceFill(['role_id' => $directorRoleId])->save();
        $existing = $this->makeEmployee($org, 'AT0999');

        $this->actingAsScoped($hr)->post(route('employees.store'), [
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'role_id' => $employeeRoleId,
            'reporting_manager_id' => $manager->id,
            'employee_code' => 'CUSTOM77',
            'login_password' => 'MySecret77',
            'first_name' => 'Custom',
            'last_name' => 'Person',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $created = Employee::query()->where('employee_code', 'CUSTOM77')->firstOrFail();
        $created->load('user');
        $this->assertNotNull($created->user);
        $this->assertSame('custom77@employees.local', $created->user->email);
        $this->assertSame('MySecret77', $created->generated_password);
        $this->assertTrue(Hash::check('MySecret77', $created->user->password));

        $this->actingAsScoped($hr)
            ->getJson(route('employees.check-code', ['code' => 'custom77']))
            ->assertOk()
            ->assertJson(['available' => false]);

        $this->actingAsScoped($hr)
            ->getJson(route('employees.check-code', ['code' => 'custom77', 'ignore' => $created->id]))
            ->assertOk()
            ->assertJson(['available' => true]);

        $this->actingAsScoped($hr)
            ->getJson(route('employees.check-code', ['code' => 'NEW888']))
            ->assertOk()
            ->assertJson(['available' => true]);

        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'IN Door',
            'code' => 'IN-1',
            'direction' => 'in',
            'connection' => 'push',
            'is_active' => true,
        ]);
        $terminalRow = DeviceTerminalUser::query()->create([
            'device_id' => $device->id,
            'employee_id' => $created->id,
            'user_id' => 'CUSTOM77',
            'name' => $created->full_name,
        ]);

        // Duplicate employee_code on update must fail validation.
        $this->actingAsScoped($hr)->put(route('employees.update', $created), [
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'role_id' => $employeeRoleId,
            'reporting_manager_id' => $manager->id,
            'employee_code' => $existing->employee_code,
            'first_name' => 'Custom',
            'last_name' => 'Person',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ])->assertSessionHasErrors('employee_code');

        // Updating to a unique code & new password updates User, synthetic email, and DeviceTerminalUser.
        $this->actingAsScoped($hr)->put(route('employees.update', $created), [
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'role_id' => $employeeRoleId,
            'reporting_manager_id' => $manager->id,
            'employee_code' => 'NEW888',
            'login_password' => 'Updated99',
            'first_name' => 'Custom',
            'last_name' => 'Person',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ])->assertRedirect(route('employees.index'));

        $created->refresh()->load('user');
        $terminalRow->refresh();
        $this->assertSame('NEW888', $created->employee_code);
        $this->assertSame('NEW888', $terminalRow->user_id);
        $this->assertSame('new888@employees.local', $created->user->email);
        $this->assertSame('Updated99', $created->generated_password);
        $this->assertTrue(Hash::check('Updated99', $created->user->password));
    }

    public function test_settings_generate_missing_passwords_only_populates_missing_employees(): void
    {
        $org = $this->makeCompany('AUT');
        $admin = $this->makeUser('super-admin', $org['company']);
        CompanySetting::forCompany($org['company']->id);

        $missing = $this->makeEmployee($org, 'AT0001');
        $already = $this->makeEmployee($org, 'AT0002');
        app(EmployeeLoginService::class)->ensure($already, false, $admin, null, 'KeepMe123');

        $this->actingAsScoped($admin)
            ->get(route('settings.edit'))
            ->assertOk()
            ->assertSee('id="stMissingPasswordsCount">1<', false);

        $this->actingAsScoped($admin)
            ->postJson(route('settings.generate-passwords'))
            ->assertOk()
            ->assertJson([
                'generated' => 1,
                'remaining' => 0,
            ]);

        $missing->refresh();
        $already->refresh();
        $this->assertNotNull($missing->user_id);
        $this->assertNotEmpty($missing->generated_password);
        $this->assertSame('KeepMe123', $already->generated_password);
    }

    public function test_export_id_and_password_popup_supports_all_and_single_department_with_scope_and_auto_generate(): void
    {
        $org = $this->makeCompany('EXP');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $deptSevenD = \App\Models\Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => '7D',
            'code' => '7D',
            'is_active' => true,
        ]);

        $empDeptA = $this->makeEmployee($org, 'EXP001');
        $empDeptA->update(['first_name' => 'Aarav', 'last_name' => 'Patel', 'phone' => '9876500001']);
        app(EmployeeLoginService::class)->ensure($empDeptA, false, $hr, null, 'Pass@111');

        $empSevenD = $this->makeEmployee($org, 'AT7D001');
        $empSevenD->update([
            'department_id' => $deptSevenD->id,
            'first_name' => 'Rohan',
            'last_name' => 'Shah',
            'phone' => '9876500002',
            'salary_type' => 'piece',
        ]);

        $blockedSevenD = $this->makeEmployee($org, 'AT7D099');
        $blockedSevenD->update([
            'department_id' => $deptSevenD->id,
            'first_name' => 'Blocked',
            'last_name' => 'Worker',
            'is_blocked' => true,
        ]);

        $otherOrg = $this->makeCompany('OTH');
        $otherEmp = $this->makeEmployee($otherOrg, 'OTH001');

        // Unauthorized employee cannot access the popup export or preview.
        $plainEmployee = $this->makeUser('employee', $org['company']);
        $this->actingAsScoped($plainEmployee)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertDontSee('id="shareCredentialsModal"', false);
        $this->actingAsScoped($plainEmployee)
            ->getJson(route('employees.credentials.export.preview', ['scope' => 'all']))
            ->assertForbidden();
        $this->actingAsScoped($plainEmployee)
            ->post(route('employees.credentials.export'), ['scope' => 'all'])
            ->assertForbidden();

        // HR Admin sees popup controls, stacked ID & Password, separate Phone & Salary type columns, and Working hours & salary inside Edit.
        $this->actingAsScoped($hr)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('ID &amp; Password', false)
            ->assertSee('el-cred-stack', false)
            ->assertSee('>Phone</th>', false)
            ->assertSee('>Salary type</th>', false)
            ->assertSee('el-phone-link', false)
            ->assertSee('el-salary-type', false)
            ->assertSee('9876500001')
            ->assertSee('tel:9876500001', false)
            ->assertSee('el-pay-tag is-salary', false)
            ->assertSee('el-pay-tag is-piece', false)
            ->assertSee('>Salary<', false)
            ->assertDontSee('aria-label="Salary"', false)
            ->assertSee('id="elShareCredentialsBtn"', false)
            ->assertSee('id="shareCredentialsModal"', false);

        $this->actingAsScoped($hr)
            ->get(route('employees.edit', $empDeptA))
            ->assertOk()
            ->assertSee('id="hoursAndPaySection"', false)
            ->assertSee('id="hpDetail"', false)
            ->assertSee(route('hours-pay.employees.hours', $empDeptA), false)
            ->assertSee(route('hours-pay.employees.salary', $empDeptA), false);

        $this->actingAsScoped($hr)
            ->postJson(route('hours-pay.employees.salary', $empDeptA), [
                'gross_monthly' => 24000,
                'effective_from' => '2026-12-01',
            ])
            ->assertOk()
            ->assertJsonStructure(['message', 'html']);

        $this->assertDatabaseHas('employee_salaries', [
            'employee_id' => $empDeptA->id,
            'gross_monthly' => 24000,
        ]);

        // Live preview counts (all active vs single department).
        $this->actingAsScoped($hr)
            ->getJson(route('employees.credentials.export.preview', ['scope' => 'all', 'status' => 'active']))
            ->assertOk()
            ->assertJson([
                'total' => 2,
                'with_password' => 1,
                'missing_password' => 1,
                'department_name' => null,
            ]);

        $this->actingAsScoped($hr)
            ->getJson(route('employees.credentials.export.preview', [
                'scope' => 'single',
                'department_id' => $deptSevenD->id,
                'status' => 'active',
            ]))
            ->assertOk()
            ->assertJson([
                'total' => 1,
                'with_password' => 0,
                'missing_password' => 1,
                'department_name' => '7D',
            ]);

        // Single scope without a department is rejected cleanly.
        $this->actingAsScoped($hr)
            ->post(route('employees.credentials.export'), [
                'scope' => 'single',
                'status' => 'active',
            ])
            ->assertSessionHasErrors('department_id');

        // Export Single Department (7D) with auto_generate=1.
        $singleResponse = $this->actingAsScoped($hr)
            ->post(route('employees.credentials.export'), [
                'scope' => 'single',
                'department_id' => $deptSevenD->id,
                'status' => 'active',
                'auto_generate' => '1',
            ])
            ->assertOk();

        $disposition = (string) $singleResponse->headers->get('content-disposition');
        $this->assertStringContainsString('employee-id-password-7d', $disposition);

        $tmpSingle = tempnam(sys_get_temp_dir(), 'cred_single_').'.xlsx';
        file_put_contents($tmpSingle, $singleResponse->streamedContent());
        $sheetSingle = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpSingle)->getActiveSheet();
        @unlink($tmpSingle);

        $this->assertSame(['Employee Name', 'Employee ID', 'Password'], [
            $sheetSingle->getCell('A1')->getValue(),
            $sheetSingle->getCell('B1')->getValue(),
            $sheetSingle->getCell('C1')->getValue(),
        ]);
        $this->assertSame('C', $sheetSingle->getHighestColumn());
        $this->assertSame(2, $sheetSingle->getHighestRow());
        $empSevenD->refresh();
        $this->assertNotEmpty($empSevenD->generated_password);
        $this->assertSame('Rohan Shah', (string) $sheetSingle->getCell('A2')->getValue());
        $this->assertSame('AT7D001', (string) $sheetSingle->getCell('B2')->getValue());
        $this->assertSame($empSevenD->generated_password, (string) $sheetSingle->getCell('C2')->getValue());

        // Export All Departments (Active + Blocked) keeps existing password & stays inside company scope.
        $allResponse = $this->actingAsScoped($hr)
            ->post(route('employees.credentials.export'), [
                'scope' => 'all',
                'status' => 'all',
                'auto_generate' => '0',
            ])
            ->assertOk();

        $tmpAll = tempnam(sys_get_temp_dir(), 'cred_all_').'.xlsx';
        file_put_contents($tmpAll, $allResponse->streamedContent());
        $sheetAll = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpAll)->getActiveSheet();
        @unlink($tmpAll);

        $this->assertSame('C', $sheetAll->getHighestColumn());
        $this->assertSame(4, $sheetAll->getHighestRow());
        $rows = [];
        for ($r = 2; $r <= 4; $r++) {
            $rows[(string) $sheetAll->getCell('B'.$r)->getValue()] = [
                'name' => (string) $sheetAll->getCell('A'.$r)->getValue(),
                'password' => (string) $sheetAll->getCell('C'.$r)->getValue(),
            ];
        }
        $this->assertArrayHasKey('EXP001', $rows);
        $this->assertArrayHasKey('AT7D001', $rows);
        $this->assertArrayHasKey('AT7D099', $rows);
        $this->assertArrayNotHasKey('OTH001', $rows);
        $this->assertSame('Aarav Patel', $rows['EXP001']['name']);
        $this->assertSame('Pass@111', $rows['EXP001']['password']);
    }

    public function test_employee_profile_uses_studio_right_rail_with_advance_above_attendance_and_toggleable_attendance_log(): void
    {
        $org = $this->makeCompany('PRO');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $emp = Employee::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'employee_code' => 'AT7D101',
            'first_name' => 'Amina',
            'last_name' => 'Khan',
            'phone' => '9876501122',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ]);

        Advance::query()->create([
            'employee_id' => $emp->id,
            'created_by' => $hr->id,
            'title' => 'Tool advance',
            'amount' => 1500,
            'emi' => 500,
            'balance' => 1500,
            'starts_on' => now()->toDateString(),
            'status' => 'approved',
        ]);

        $response = $this->actingAsScoped($hr)
            ->get(route('employees.show', $emp))
            ->assertOk()
            ->assertSee('id="employeeProfileStudio"', false)
            ->assertSee('ef-studio ed-studio', false)
            ->assertSee('class="card ef-rail"', false)
            ->assertSee('class="ef-person"', false)
            ->assertSee('class="ef-tabs"', false)
            ->assertSee('id="edViewAllBtn"', false)
            ->assertSee('data-ef-step="-1"', false)
            ->assertSee('data-ef-step="1"', false)
            ->assertSee('class="ed-att-summary"', false)
            ->assertSee('id="edAttToggleBtn"', false)
            ->assertSee('aria-expanded="false"', false)
            ->assertSee('<div id="edAttListWrap" hidden>', false);

        $html = $response->getContent();

        $advTabPos = strpos($html, 'id="ef-tab-advances"');
        $attTabPos = strpos($html, 'id="ef-tab-attendance"');
        $this->assertNotFalse($advTabPos);
        $this->assertNotFalse($attTabPos);
        $this->assertLessThan($attTabPos, $advTabPos);

        $advPanePos = strpos($html, 'id="ef-pane-advances"');
        $attPanePos = strpos($html, 'id="ef-pane-attendance"');
        $this->assertNotFalse($advPanePos);
        $this->assertNotFalse($attPanePos);
        $this->assertLessThan($attPanePos, $advPanePos);
    }

    public function test_manager_and_other_logins_render_separated_phone_and_salary_type_with_manager_hidden_columns(): void
    {
        $org = $this->makeCompany('MGRV');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $headUser = $this->makeUser('head', $org['company']);
        $managerUser = $this->makeUser('manager', $org['company']);

        $headRole = Role::query()->where('slug', 'head')->firstOrFail();
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();
        $empRole = Role::query()->where('slug', 'employee')->firstOrFail();

        $headEmp = $this->makeEmployee($org, 'HD101');
        $headEmp->forceFill(['user_id' => $headUser->id, 'role_id' => $headRole->id, 'phone' => '9898001100'])->save();

        $managerEmp = $this->makeEmployee($org, 'MG101', $headEmp->id);
        $managerEmp->forceFill(['user_id' => $managerUser->id, 'role_id' => $managerRole->id, 'phone' => '9898002200', 'salary_type' => 'hours'])->save();
        app(EmployeeLoginService::class)->ensure($managerEmp, false, $hr, null, 'MgrPass1');

        $hoursWorker = $this->makeEmployee($org, 'WRK201', $managerEmp->id);
        $hoursWorker->forceFill([
            'role_id' => $empRole->id,
            'first_name' => 'Kiran',
            'last_name' => 'Parmar',
            'phone' => '9898112233',
            'salary_type' => 'hours',
        ])->save();
        app(EmployeeLoginService::class)->ensure($hoursWorker, false, $hr, null, 'WrkPass1');
        \App\Models\EmployeeSalary::query()->create([
            'employee_id' => $hoursWorker->id,
            'gross_monthly' => 22500,
            'effective_from' => '2026-04-01',
        ]);

        $pieceWorker = $this->makeEmployee($org, 'WRK202', $managerEmp->id);
        $pieceWorker->forceFill([
            'role_id' => $empRole->id,
            'first_name' => 'Raju',
            'last_name' => 'Rathod',
            'phone' => '9898445566',
            'salary_type' => 'piece',
        ])->save();
        app(EmployeeLoginService::class)->ensure($pieceWorker, false, $hr, null, 'PcePass1');
        // Piece worker must keep salary amount blank even if an old salary row exists.
        \App\Models\EmployeeSalary::query()->create([
            'employee_id' => $pieceWorker->id,
            'gross_monthly' => 19000,
            'effective_from' => '2026-04-01',
        ]);

        // Manager login on /employees?blocked=0: hides Status, Access, Block, and Actions; shows crisp Phone, Salary type + amount (blank for piece), Checklist, IN, OUT.
        $this->actingAsScoped($managerUser->fresh())
            ->get(route('employees.index', ['blocked' => 0]))
            ->assertOk()
            ->assertSee('data-manager-view="1"', false)
            ->assertSee('el-table tw is-manager', false)
            ->assertSee('<th>Employee</th>', false)
            ->assertSee('<th>Parent</th>', false)
            ->assertSee('>Assigned</th>', false)
            ->assertSee('ID &amp; Password', false)
            ->assertSee('>Phone</th>', false)
            ->assertSee('>Salary type</th>', false)
            ->assertSee('<th>Checklist</th>', false)
            ->assertSee('>IN</th>', false)
            ->assertSee('>OUT</th>', false)
            ->assertSee('el-phone-link', false)
            ->assertSee('9898112233')
            ->assertSee('tel:9898112233', false)
            ->assertSee('₹22,500')
            ->assertSee('el-pay-tag is-piece', false)
            ->assertDontSee('19,000')
            ->assertDontSee('<th>Status</th>', false)
            ->assertDontSee('>Access</th>', false)
            ->assertDontSee('>Block</th>', false)
            ->assertDontSee('>Actions</th>', false)
            ->assertDontSee('class="ac-cred"', false)
            ->assertDontSee('aria-label="Edit"', false);

        // Other logins (Head & HR Admin) keep Status, Access, Block, Actions while using the same Phone + Salary type column structure.
        foreach ([$headUser->fresh(), $hr->fresh()] as $otherActor) {
            $this->actingAsScoped($otherActor)
                ->get(route('employees.index', ['blocked' => 0]))
                ->assertOk()
                ->assertDontSee('data-manager-view="1"', false)
                ->assertSee('<th>Status</th>', false)
                ->assertSee('>Phone</th>', false)
                ->assertSee('>Salary type</th>', false)
                ->assertSee('<th>Checklist</th>', false)
                ->assertSee('>Access</th>', false)
                ->assertSee('>Block</th>', false)
                ->assertSee('>Actions</th>', false)
                ->assertSee('9898112233')
                ->assertSee('₹22,500')
                ->assertDontSee('19,000');
        }
    }

    public function test_employee_edit_save_redirects_to_filtered_list_with_ajax_and_safe_return_to(): void
    {
        $org = $this->makeCompany('RET');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'RET001');
        $employee->update(['first_name' => 'Rohan', 'last_name' => 'Patel']);

        // 1. AJAX partial list filter stores sanitized return URL (ignoring internal partial/devmode/analytics params) and links Edit with return_to.
        $filteredUrl = '/employees?q=Rohan&department_id='.$org['department']->id.'&blocked=0&per_page=25&page=1';
        $listHtml = $this->actingAsScoped($hr)
            ->get(route('employees.index', [
                'q' => 'Rohan',
                'department_id' => $org['department']->id,
                'blocked' => '0',
                'per_page' => 25,
                'page' => 1,
                'partial' => 1,
                'devmode' => 1,
                'salary_analytics' => 1,
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('return_to='.urlencode($filteredUrl), $listHtml);

        // 2. Opening Edit without repeating ?return_to= falls back to session's active filtered list URL.
        $editResponse = $this->actingAsScoped($hr)
            ->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertSee('data-ajax-save="1"', false)
            ->assertSee('name="return_to" value="'.e($filteredUrl).'"', false)
            ->assertSee('href="'.e($filteredUrl).'"', false);
        $this->assertStringNotContainsString('href="'.route('employees.show', $employee).'"', $editResponse->getContent());

        // 3. AJAX 422 validation failure returns field errors as JSON without page redirect.
        $this->actingAsScoped($hr)
            ->putJson(route('employees.update', $employee), [
                'company_id' => $org['company']->id,
                'department_id' => $org['department']->id,
                'employee_type_id' => $org['type']->id,
                'employment_status_id' => $org['status']->id,
                'first_name' => '',
                'last_name' => 'Patel',
                'joining_date' => '2026-04-01',
                'salary_type' => 'hours',
                'return_to' => $filteredUrl,
            ], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['first_name']);

        // 4. AJAX Save changes succeeds with JSON redirect URL preserving all active filters + flashes session toast.
        $this->actingAsScoped($hr)
            ->putJson(route('employees.update', $employee), [
                'company_id' => $org['company']->id,
                'department_id' => $org['department']->id,
                'employee_type_id' => $org['type']->id,
                'employment_status_id' => $org['status']->id,
                'first_name' => 'Rohan Updated',
                'last_name' => 'Patel',
                'joining_date' => '2026-04-01',
                'salary_type' => 'hours',
                'return_to' => $filteredUrl,
            ], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertJsonPath('redirect', $filteredUrl)
            ->assertSessionHas('success');

        $this->assertSame('Rohan Updated', $employee->fresh()->first_name);

        // 5. Standard POST save with tampered external or non-list return_to ignores unsafe targets cleanly.
        $this->actingAsScoped($hr)->get(route('employees.index'))->assertOk();

        foreach (['https://evil.example/employees?blocked=0', '//evil.example/employees', '/settings', '/employees/'.$employee->id] as $unsafe) {
            $this->actingAsScoped($hr)
                ->put(route('employees.update', $employee), [
                    'company_id' => $org['company']->id,
                    'department_id' => $org['department']->id,
                    'employee_type_id' => $org['type']->id,
                    'employment_status_id' => $org['status']->id,
                    'first_name' => 'Rohan Safe',
                    'last_name' => 'Patel',
                    'joining_date' => '2026-04-01',
                    'salary_type' => 'hours',
                    'return_to' => $unsafe,
                ])
                ->assertRedirect(route('employees.index'));
        }
    }
}
