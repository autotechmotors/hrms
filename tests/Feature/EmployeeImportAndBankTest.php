<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class EmployeeImportAndBankTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
    }

    public function test_invalid_import_creates_nobody(): void
    {
        $org = $this->makeCompany('IMP');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)->post(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'file' => $this->spreadsheet([
                ['employee_code', 'first_name', 'last_name', 'email', 'phone', 'joining_date', 'department_code', 'employee_type_code', 'employment_status_code', 'reporting_manager_code'],
                ['E100', 'Rita', 'Shah', '', '', '2026-04-01', 'MISSING', 'PERM', 'CONF', ''],
            ]),
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertSame(0, Employee::query()->count());
    }

    public function test_valid_import_creates_the_employee(): void
    {
        $org = $this->makeCompany('IMP');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)->post(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'file' => $this->spreadsheet([
                ['employee_code', 'first_name', 'last_name', 'email', 'phone', 'joining_date', 'department_code', 'employee_type_code', 'employment_status_code', 'reporting_manager_code'],
                ['E100', 'Rita', 'Shah', 'rita@example.test', '', '2026-04-01', 'DEP', 'PERM', 'CONF', ''],
            ]),
        ])->assertRedirect(route('employees.index'));

        $this->assertDatabaseHas('employees', ['employee_code' => 'E100', 'company_id' => $org['company']->id]);
    }

    public function test_employee_form_shows_and_saves_bank_details(): void
    {
        $org = $this->makeCompany('BFM');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->get(route('employees.create'))
            ->assertOk()
            ->assertSee('Bank account')
            ->assertSee('name="account_number"', false)
            ->assertSee('name="ifsc"', false);

        $employee = $this->makeEmployee($org, 'BFM1');
        $this->actingAsScoped($hr)
            ->put(route('employees.update', $employee), [
                'department_id' => $org['department']->id,
                'employee_type_id' => $org['type']->id,
                'employment_status_id' => $org['status']->id,
                'first_name' => 'Bank',
                'last_name' => 'Form',
                'joining_date' => '2026-04-01',
                'salary_type' => 'hours',
                'beneficiary_name' => 'Bank Form',
                'bank_name' => 'Demo Bank',
                'account_number' => '112233445566',
                'ifsc' => 'DEMO0001122',
                'effective_from' => '2026-04-01',
            ])
            ->assertRedirect(route('employees.index'));

        $this->assertDatabaseHas('employee_bank_accounts', [
            'employee_id' => $employee->id,
            'bank_name' => 'Demo Bank',
            'account_last4' => '5566',
            'is_active' => 1,
        ]);

        // Create and edit without bank details save cleanly (no required / min validation blockers).
        $this->actingAsScoped($hr)->post(route('employees.store'), [
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'first_name' => 'NoBank',
            'last_name' => 'Hire',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
            'beneficiary_name' => '',
            'bank_name' => '',
            'account_number' => '',
            'ifsc' => '',
            'effective_from' => '',
        ])->assertRedirect();

        $noBank = Employee::query()->where('first_name', 'NoBank')->firstOrFail();
        $this->assertSame(0, $noBank->bankAccounts()->count());

        $editHtml = $this->actingAsScoped($hr)->get(route('employees.edit', $noBank))->assertOk()->getContent();
        $this->assertStringContainsString('name="beneficiary_name"', $editHtml);
        $this->assertStringNotContainsString('value="NoBank Hire"', $editHtml);

        $this->actingAsScoped($hr)->put(route('employees.update', $noBank), [
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'first_name' => 'NoBank',
            'last_name' => 'Edited',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
            'beneficiary_name' => 'NoBank Edited',
            'bank_name' => '',
            'account_number' => '',
            'ifsc' => '',
            'effective_from' => '2026-12-16',
        ])->assertRedirect(route('employees.index'));

        $this->assertSame('Edited', $noBank->fresh()->last_name);
        $this->assertSame(0, $noBank->bankAccounts()->count());

        // Short account number & IFSC without min:6/size:11 blockers or blank beneficiary save cleanly when Bank/Acc/IFSC provided.
        $this->actingAsScoped($hr)->put(route('employees.update', $noBank), [
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'first_name' => 'NoBank',
            'last_name' => 'Edited',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
            'beneficiary_name' => '',
            'bank_name' => 'Local Coop',
            'account_number' => '1234',
            'ifsc' => 'COOP01',
            'effective_from' => '',
        ])->assertRedirect(route('employees.index'));

        $this->assertDatabaseHas('employee_bank_accounts', [
            'employee_id' => $noBank->id,
            'beneficiary_name' => 'NoBank Edited',
            'bank_name' => 'Local Coop',
            'ifsc' => 'COOP01',
            'account_last4' => '1234',
            'is_active' => 1,
        ]);
    }

    public function test_bank_account_is_masked_and_replaced_without_losing_history(): void
    {
        $org = $this->makeCompany('BNK');
        $employee = $this->makeEmployee($org, 'BNK1');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)->post(route('employees.bank-accounts.store', $employee), [
            'beneficiary_name' => 'Rita Shah',
            'bank_name' => 'Example Bank',
            'account_number' => '123456789012',
            'ifsc' => 'EXAM0001234',
            'effective_from' => '2026-04-01',
        ])->assertRedirect();

        $this->actingAsScoped($hr)->post(route('employees.bank-accounts.store', $employee), [
            'beneficiary_name' => 'Rita Shah',
            'bank_name' => 'Example Bank',
            'account_number' => '999900001111',
            'ifsc' => 'EXAM0001234',
            'effective_from' => '2026-08-01',
        ])->assertRedirect();

        $this->assertSame(2, EmployeeBankAccount::query()->count());
        $this->assertSame(1, EmployeeBankAccount::query()->where('is_active', true)->count());

        $html = $this->actingAsScoped($hr)->get(route('employees.show', $employee))->assertOk()->getContent();
        $this->assertStringContainsString('XXXXXX1111', $html);
        $this->assertStringContainsString('999900001111', $html);

        $viewer = $this->makeUser('manager', $org['company']);
        $employee->update(['user_id' => $viewer->id, 'reporting_manager_id' => null]);
        $own = $this->actingAsScoped($viewer->fresh())->get(route('employees.show', $employee))->assertOk()->getContent();
        $this->assertStringContainsString('999900001111', $own);

        $viewerOnly = $this->makeUser('device-administrator', $org['company']);
        $hidden = $this->actingAsScoped($viewerOnly)->get(route('employees.show', $employee))->assertOk()->getContent();
        $this->assertStringNotContainsString('999900001111', $hidden);
    }

    public function test_document_from_another_company_is_not_found(): void
    {
        $first = $this->makeCompany('D1');
        $second = $this->makeCompany('D2');
        $employee = $this->makeEmployee($second, 'DOC1');
        $document = EmployeeDocument::query()->create([
            'employee_id' => $employee->id,
            'title' => 'ID',
            'file_path' => 'employee-documents/secret.pdf',
            'original_name' => 'secret.pdf',
            'size' => 10,
        ]);
        $hr = $this->makeUser('hr-admin', $first['company']);

        $this->actingAsScoped($hr)
            ->get(route('employees.documents.download', [$employee, $document]))
            ->assertNotFound();
    }

    public function test_a_removed_employee_post_returns_to_the_list(): void
    {
        $org = $this->makeCompany('GONE');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->get('/employees/99999')
            ->assertNotFound();

        $this->actingAsScoped($hr)
            ->post('/employees/99999', ['_method' => 'DELETE'])
            ->assertRedirect(route('employees.index'))
            ->assertSessionHas('error', 'This employee is no longer in the list. Refresh and try again.');

        $this->actingAsScoped($hr)
            ->postJson('/employees/99999', ['_method' => 'DELETE'])
            ->assertNotFound()
            ->assertJsonPath('message', 'This employee is no longer in the list. Refresh and try again.');
    }

    public function test_sample_template_has_demo_rows_and_all_fields_and_import_upserts_by_employee_id(): void
    {
        $org = $this->makeCompany('UPS');
        $hr = $this->makeUser('hr-admin', $org['company']);

        // 0. Import page renders without Blade errors and lists valid full names including system roles and blood groups.
        $this->actingAsScoped($hr)->get(route('employees.import'))
            ->assertOk()
            ->assertSee('Valid Full Names')
            ->assertSee('Dept')
            ->assertSee('Permanent')
            ->assertSee('Confirmed')
            ->assertSee('Roles:')
            ->assertSee('HR Admin')
            ->assertSee('Manager')
            ->assertSee('Employee')
            ->assertSee('Blood Groups:')
            ->assertSee('A+, A-, B+, B-, O+, O-, AB+, AB-');

        // 1. Sample template contains expected headers, 2 demo employees with full names, and Guide & Codes tab.
        $tplResp = $this->actingAsScoped($hr)->get(route('employees.import.template', ['company_id' => $org['company']->id]));
        $tplResp->assertOk();
        $tplPath = $tplResp->baseResponse->getFile()->getPathname();
        $tplBook = \PhpOffice\PhpSpreadsheet\IOFactory::load($tplPath);
        $this->assertSame('Employees', $tplBook->getSheet(0)->getTitle());
        $this->assertSame('Guide & Codes', $tplBook->getSheet(1)->getTitle());
        $this->assertSame('employee_id', $tplBook->getSheet(0)->getCell('A1')->getValue());
        $this->assertSame('blood_group', $tplBook->getSheet(0)->getCell('AC1')->getValue());
        $this->assertSame('Rahul', $tplBook->getSheet(0)->getCell('B2')->getValue());
        $this->assertSame('Suresh', $tplBook->getSheet(0)->getCell('B3')->getValue());
        $this->assertSame('Dept', $tplBook->getSheet(0)->getCell('O2')->getValue());
        $this->assertSame('Permanent', $tplBook->getSheet(0)->getCell('P2')->getValue());
        $this->assertSame('Confirmed', $tplBook->getSheet(0)->getCell('Q2')->getValue());
        $this->assertSame('Director', $tplBook->getSheet(0)->getCell('R2')->getValue());
        $this->assertSame('Employee', $tplBook->getSheet(0)->getCell('R3')->getValue());

        // 2. Import using user header variants (employe_id, optional parenthetical labels, acccount_number, efective_from).
        $headers = [
            'employe_id', 'first_name', 'middle_name(optional)', 'last_name(optional)',
            'email(op)', 'phone(op)', 'joining_date(op)', 'address(optional)',
            'city(optional)', 'state(optional)', 'postal code(optional)',
            'salarytype-value(hours,piece)', 'bankholder name(optional)', 'bank(optional)',
            'acccount number(optional)', 'ifsc(optional)', 'branch(optional)',
            'efective_from(optional)', 'blood_group(optional)', 'salary(optional)', 'starts on(optional)',
        ];
        $rowCreate = [
            'AT7D501', 'Karan', 'Kumar', '',
            'karan@example.test', '9876543210', '2026-11-01', 'Main Street',
            'Rajkot', 'Gujarat', '360001',
            'hours', 'Karan Kumar', 'State Bank',
            '001122334455', 'SBIN0001234', 'Rajkot Branch',
            '2026-11-01', 'o+', '22000', '2026-11-01',
        ];

        // AJAX dry-run preview does not persist records.
        $this->actingAsScoped($hr)->postJson(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'dry_run' => 1,
            'file' => $this->spreadsheet([$headers, $rowCreate]),
        ])->assertOk()
            ->assertJsonPath('dry_run', true)
            ->assertJsonPath('created', 1)
            ->assertJsonPath('updated', 0)
            ->assertJsonPath('preview.0.action', 'create');
        $this->assertSame(0, Employee::query()->count());

        // AJAX real import creates employee + bank + salary + blood_group.
        $this->actingAsScoped($hr)->postJson(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'file' => $this->spreadsheet([$headers, $rowCreate]),
        ])->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('updated', 0);

        $emp = Employee::query()->where('employee_code', 'AT7D501')->firstOrFail();
        $this->assertSame('Rajkot', $emp->city);
        $this->assertSame('hours', $emp->salary_type);
        $this->assertSame(22000.0, (float) $emp->salaries()->firstOrFail()->gross_monthly);
        $this->assertSame('001122334455', (string) $emp->activeBankAccount?->account_number);
        $this->assertSame('O+', $emp->customValues()->first()?->value);

        // 3. Re-importing same employee_id updates existing record in place using full names without creating duplicate.
        $bondingDept = \App\Models\Department::query()->create(['company_id' => $org['company']->id, 'name' => "Men's Bonding", 'code' => 'B', 'is_active' => true]);
        $contractType = \App\Models\EmployeeType::query()->create(['company_id' => $org['company']->id, 'name' => 'Contract', 'code' => 'CONT', 'is_active' => true]);
        $probationStatus = \App\Models\EmploymentStatus::query()->create(['company_id' => $org['company']->id, 'name' => 'Probation', 'code' => 'PROB', 'is_exit' => false, 'is_active' => true]);

        $updateHeaders = array_merge($headers, ['department_code', 'employee_type_code', 'employment_status_code', 'role']);
        $rowUpdate = [
            'AT7D501', 'Karan', 'Kumar', 'Patel',
            '', '9999988888', '', 'New Ring Road',
            'Ahmedabad', 'Gujarat', '380015',
            'hours', 'Karan Patel', 'HDFC Bank',
            '555566667777', 'HDFC0000123', 'SG Highway',
            '2026-12-01', 'AB+', '25000', '2026-12-01',
            "Men\u{2019}s   Bonding", 'contract', 'Probation', 'HR Admin',
        ];
        $this->actingAsScoped($hr)->postJson(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'file' => $this->spreadsheet([$updateHeaders, $rowUpdate]),
        ])->assertOk()
            ->assertJsonPath('created', 0)
            ->assertJsonPath('updated', 1);

        $this->assertSame(1, Employee::query()->count());
        $emp->refresh();
        $this->assertSame('Patel', $emp->last_name);
        $this->assertSame('karan@example.test', $emp->email); // Blank preserved existing email
        $this->assertSame('9999988888', $emp->phone);
        $this->assertSame('Ahmedabad', $emp->city);
        $this->assertSame($bondingDept->id, $emp->department_id);
        $this->assertSame($contractType->id, $emp->employee_type_id);
        $this->assertSame($probationStatus->id, $emp->employment_status_id);
        $this->assertSame('HR Admin', $emp->role?->name);
        $this->assertSame('AB+', $emp->customValues()->first()?->value);
        $this->assertSame('555566667777', (string) $emp->activeBankAccount?->account_number);
        $this->assertSame(25000.0, (float) $emp->salaries()->latest('id')->firstOrFail()->gross_monthly);

        // 4. Export includes all filled values + full names matching round-trip schema.
        $exportResp = $this->actingAsScoped($hr)->get(route('employees.export'));
        $exportResp->assertOk();
        ob_start();
        $exportResp->sendContent();
        $binary = ob_get_clean();
        $tmp = tempnam(sys_get_temp_dir(), 'emp_exp_');
        file_put_contents($tmp, $binary);
        try {
            $expBook = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
            $expSheet = $expBook->getActiveSheet();
            $this->assertSame('AT7D501', $expSheet->getCell('A2')->getValue());
            $this->assertSame('Karan', $expSheet->getCell('B2')->getValue());
            $this->assertSame('Ahmedabad', $expSheet->getCell('L2')->getValue());
            $this->assertSame("Men's Bonding", $expSheet->getCell('O2')->getValue());
            $this->assertSame('Contract', $expSheet->getCell('P2')->getValue());
            $this->assertSame('Probation', $expSheet->getCell('Q2')->getValue());
            $this->assertSame('HR Admin', $expSheet->getCell('R2')->getValue());
            $this->assertSame('hours', $expSheet->getCell('T2')->getValue());
            $this->assertSame(25000.0, (float) $expSheet->getCell('U2')->getValue());
            $this->assertSame('2026-12-01', $expSheet->getCell('V2')->getValue());
            $this->assertSame('555566667777', (string) $expSheet->getCell('Y2')->getValue());
            $this->assertSame('HDFC0000123', (string) $expSheet->getCell('Z2')->getValue());
            $this->assertSame('AB+', (string) $expSheet->getCell('AC2')->getValue());
        } finally {
            @unlink($tmp);
        }

        // 5. Unknown full name in department_code / employee_type_code / employment_status_code / role is rejected on import.
        $badRow = $rowUpdate;
        $badRow[count($badRow) - 4] = 'Unknown Dept';
        $badRow[count($badRow) - 3] = 'Unknown Type';
        $badRow[count($badRow) - 2] = 'Unknown Status';
        $badRow[count($badRow) - 1] = 'Unknown Role';
        $this->actingAsScoped($hr)->postJson(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'file' => $this->spreadsheet([$updateHeaders, $badRow]),
        ])->assertStatus(422)
            ->assertJsonCount(1, 'errors')
            ->assertJsonPath('preview.0.errors.0', 'department_code "Unknown Dept" was not found (use exact full name or code)')
            ->assertJsonPath('preview.0.errors.1', 'employee_type_code "Unknown Type" was not found (use exact full name or code)')
            ->assertJsonPath('preview.0.errors.2', 'employment_status_code "Unknown Status" was not found (use exact full name or code)')
            ->assertJsonPath('preview.0.errors.3', 'role "Unknown Role" was not found (use active role name or slug)');
    }

    public function test_chunked_prepare_and_batch_commit_imports_progressively(): void
    {
        $org = $this->makeCompany('CHK');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $headers = ['employee_id', 'first_name', 'last_name', 'role', 'reporting_manager_id', 'blood_group'];
        $rows = [
            $headers,
            ['CHK001', 'Asha', 'Lead', 'Director', '', 'A+'],
            ['CHK002', 'Vijay', 'Staff', 'Employee', 'CHK001', 'O-'],
        ];

        $prep = $this->actingAsScoped($hr)->postJson(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'prepare' => 1,
            'file' => $this->spreadsheet($rows),
        ])->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('created', 2)
            ->assertJsonPath('updated', 0);

        $token = (string) $prep->json('batch_token');
        $this->assertNotSame('', $token);

        $this->actingAsScoped($hr)->postJson(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'batch_token' => $token,
            'offset' => 0,
            'limit' => 1,
        ])->assertOk()
            ->assertJsonPath('done', false)
            ->assertJsonPath('processed', 1)
            ->assertJsonPath('created', 1)
            ->assertJsonPath('saved.0.line', 2);

        $this->actingAsScoped($hr)->postJson(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'batch_token' => $token,
            'offset' => 1,
            'limit' => 1,
        ])->assertOk()
            ->assertJsonPath('done', true)
            ->assertJsonPath('processed', 2)
            ->assertJsonPath('created', 1)
            ->assertJsonPath('saved.0.line', 3);

        $lead = Employee::query()->where('employee_code', 'CHK001')->firstOrFail();
        $staff = Employee::query()->where('employee_code', 'CHK002')->firstOrFail();
        $this->assertSame($lead->id, $staff->reporting_manager_id);
        $this->assertSame('O-', $staff->customValues()->first()?->value);
    }

    public function test_import_keeps_an_account_when_the_bank_name_is_blank(): void
    {
        $org = $this->makeCompany('BNK');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)->post(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'file' => $this->spreadsheet([
                ['employee_id', 'first_name', 'last_name', 'joining_date', 'department_code', 'employee_type_code', 'employment_status_code', 'bank_holder_name', 'bank', 'account_number', 'ifsc'],
                ['ATS347', 'Asha', 'Patel', '2026-04-01', 'DEP', 'PERM', 'CONF', 'Asha Patel', '', '123456789012', 'SBIN0001234'],
            ]),
        ])->assertRedirect(route('employees.index'));

        $employee = Employee::query()->where('employee_code', 'ATS347')->firstOrFail();
        $account = EmployeeBankAccount::query()->where('employee_id', $employee->id)->where('is_active', true)->first();
        $this->assertNotNull($account);
        $this->assertSame('State Bank of India', $account->bank_name);
        $this->assertSame('123456789012', $account->account_number);

        $account->forceFill(['bank_name' => ''])->save();
        $this->actingAsScoped($hr)
            ->get(route('employees.show', $employee))
            ->assertOk()
            ->assertSee('State Bank of India');
    }

    public function test_kotak_account_saves_without_ifsc_and_stays_payable(): void
    {
        $org = $this->makeCompany('KTK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $headers = ['employee_id', 'first_name', 'last_name', 'joining_date', 'department_code', 'employee_type_code', 'employment_status_code', 'bank_holder_name', 'bank', 'account_number', 'ifsc', 'branch'];
        $import = fn (array $rows) => $this->actingAsScoped($hr)->post(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'file' => $this->spreadsheet(array_merge([$headers], $rows)),
        ])->assertRedirect(route('employees.index'));

        $import([
            ['KTK1', 'Ravi', 'Shah', '2026-04-01', 'DEP', 'PERM', 'CONF', 'Ravi K Shah', 'KOTAK', '1234567890', '', 'Kadodra'],
            ['KTK2', 'Mina', 'Shah', '2026-04-01', 'DEP', 'PERM', 'CONF', '', 'Kotak Bank', '2234567890', 'KKBK0000841', ''],
            ['KTK3', 'Asha', 'Shah', '2026-04-01', 'DEP', 'PERM', 'CONF', '', 'SBI', '3234567890', '', ''],
        ]);

        $ravi = Employee::query()->where('employee_code', 'KTK1')->firstOrFail();
        $account = $ravi->activeBankAccount;
        $this->assertNotNull($account);
        $this->assertSame('KOTAK', $account->bank_name);
        $this->assertSame('Ravi K Shah', $account->beneficiary_name);
        $this->assertSame('1234567890', $account->account_number);
        $this->assertSame('', (string) $account->ifsc);
        $this->assertSame('Kadodra', $account->branch_name);

        // Non-Kotak banks (e.g. SBI) also save without IFSC and stay payable (routed to Other export).
        $asha = Employee::query()->where('employee_code', 'KTK3')->firstOrFail();
        $ashaBank = $asha->activeBankAccount;
        $this->assertNotNull($ashaBank);
        $this->assertSame('SBI', $ashaBank->bank_name);
        $this->assertSame('', (string) $ashaBank->ifsc);

        $exporter = app(\App\Services\Operations\KotakBankExporter::class);
        $this->assertTrue($exporter->lineReady($account));
        $this->assertTrue($exporter->isKotakAccount($account));
        $this->assertTrue($exporter->lineReady($ashaBank));
        $this->assertFalse($exporter->isKotakAccount($ashaBank));

        // Re-importing the same account with a blank IFSC keeps the IFSC already saved.
        $import([['KTK2', 'Mina', 'Shah', '2026-04-01', 'DEP', 'PERM', 'CONF', '', 'Kotak Bank', '2234567890', '', '']]);
        $mina = Employee::query()->where('employee_code', 'KTK2')->firstOrFail();
        $this->assertSame('KKBK0000841', $mina->activeBankAccount->ifsc);
        $this->assertSame(1, $mina->bankAccounts()->count());

        $this->actingAsScoped($hr)->get(route('employees.show', $ravi))->assertOk()->assertSee('KOTAK');
        $this->actingAsScoped($hr)->post(route('employees.bank-accounts.store', $ravi), [
            'beneficiary_name' => 'Ravi Shah',
            'bank_name' => 'Kotak Mahindra Bank',
            'account_number' => '4234567890',
            'ifsc' => '',
            'effective_from' => '2026-12-01',
        ])->assertSessionHasNoErrors();
        $this->assertSame('7890', $ravi->activeBankAccount()->first()->account_last4);
        $this->assertSame('4234567890', $ravi->activeBankAccount()->first()->account_number);

        $this->actingAsScoped($hr)->put(route('employees.update', $ravi), [
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'first_name' => 'Ravi',
            'last_name' => 'Shah',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
            'bank_name' => 'Kotak',
            'account_number' => '5234567891',
            'ifsc' => '',
        ])->assertSessionHasNoErrors()->assertRedirect(route('employees.index'));
        $this->assertSame('5234567891', $ravi->activeBankAccount()->first()->account_number);

        // Non-Kotak (HDFC) bank saves cleanly without IFSC across bank-accounts endpoint, employee update, and profile.
        $this->actingAsScoped($hr)->post(route('employees.bank-accounts.store', $ravi), [
            'beneficiary_name' => 'Ravi Shah',
            'bank_name' => 'HDFC Bank',
            'account_number' => '6234567891',
            'ifsc' => '',
            'effective_from' => '2026-12-01',
        ])->assertSessionHasNoErrors();
        $this->assertSame('HDFC Bank', $ravi->activeBankAccount()->first()->bank_name);
        $this->assertSame('', (string) $ravi->activeBankAccount()->first()->ifsc);

        $this->actingAsScoped($hr)->put(route('employees.update', $ravi), [
            'department_id' => $org['department']->id,
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'first_name' => 'Ravi',
            'last_name' => 'Shah',
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
            'bank_name' => 'State Bank of India',
            'account_number' => '7234567892',
            'ifsc' => '',
        ])->assertSessionHasNoErrors()->assertRedirect(route('employees.index'));
        $this->assertSame('State Bank of India', $ravi->activeBankAccount()->first()->bank_name);

        // Company payout account also saves without IFSC.
        $accounts = $this->makeUser('accounts', $org['company']);
        $this->actingAsScoped($accounts)->post(route('bank.accounts.store'), [
            'label' => 'HDFC Salary',
            'account_holder' => 'Autotech Motors',
            'bank_name' => 'HDFC Bank',
            'account_number' => '887766554433',
            'ifsc' => '',
            'is_primary' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('company_bank_accounts', [
            'company_id' => $org['company']->id,
            'label' => 'HDFC Salary',
            'bank_name' => 'HDFC Bank',
            'account_last4' => '4433',
            'ifsc' => '',
        ]);
    }

    public function test_import_allows_more_than_500_rows(): void
    {
        $org = $this->makeCompany('BIG');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)->get(route('employees.import'))
            ->assertOk()
            ->assertSee('multiple rows supported')
            ->assertDontSee('up to 500 rows per batch');

        $rows = [['employee_id', 'first_name', 'last_name']];
        for ($i = 1; $i <= 505; $i++) {
            $rows[] = ['BIG'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'Worker', (string) $i];
        }

        $prep = $this->actingAsScoped($hr)->postJson(route('employees.import.store'), [
            'company_id' => $org['company']->id,
            'prepare' => 1,
            'file' => $this->spreadsheet($rows),
        ])->assertOk()
            ->assertJsonPath('total', 505)
            ->assertJsonPath('created', 505)
            ->assertJsonPath('preview.504.employee_id', 'BIG0505');

        $this->assertNotEmpty($prep->json('batch_token'));
    }

    public function test_employees_list_checklist_filter_filters_docs_and_bank_statuses(): void
    {
        $org = $this->makeCompany('CHK');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $none = $this->makeEmployee($org, 'CHK01');
        $docsOnly = $this->makeEmployee($org, 'CHK02');
        $bankOnly = $this->makeEmployee($org, 'CHK03');
        $both = $this->makeEmployee($org, 'CHK04');
        $blockedNone = $this->makeEmployee($org, 'CHK05');
        $blockedNone->update(['is_blocked' => true]);

        foreach ([$docsOnly, $both] as $emp) {
            EmployeeDocument::query()->create([
                'employee_id' => $emp->id,
                'title' => 'ID Proof',
                'disk' => 'local',
                'file_path' => 'docs/id_'.$emp->id.'.pdf',
                'original_name' => 'id.pdf',
                'mime_type' => 'application/pdf',
                'file_size' => 1024,
            ]);
        }

        foreach ([$bankOnly, $both] as $emp) {
            EmployeeBankAccount::query()->create([
                'employee_id' => $emp->id,
                'beneficiary_name' => $emp->full_name,
                'bank_name' => 'HDFC Bank',
                'account_number' => '1234567890',
                'account_last4' => '7890',
                'ifsc' => '',
                'effective_from' => '2026-12-01',
                'is_active' => true,
            ]);
        }

        // pending_any with blocked=0 excludes blocked employees & shows both-missing (CHK01) FIRST, then CHK02 & CHK03.
        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['blocked' => '0', 'checklist' => 'pending_any']))
            ->assertOk()
            ->assertSeeInOrder(['CHK01', 'CHK02', 'CHK03'])
            ->assertDontSee('CHK04')
            ->assertDontSee('CHK05');

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['blocked' => '0', 'checklist' => 'both_missing']))
            ->assertOk()
            ->assertSee('CHK01')
            ->assertDontSee('CHK02')
            ->assertDontSee('CHK03')
            ->assertDontSee('CHK04');

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['blocked' => '0', 'checklist' => 'docs_missing']))
            ->assertOk()
            ->assertSee('CHK01')
            ->assertSee('CHK03')
            ->assertDontSee('CHK02')
            ->assertDontSee('CHK04');

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['blocked' => '0', 'checklist' => 'bank_missing']))
            ->assertOk()
            ->assertSee('CHK01')
            ->assertSee('CHK02')
            ->assertDontSee('CHK03')
            ->assertDontSee('CHK04');

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['blocked' => '0', 'checklist' => 'docs_filled']))
            ->assertOk()
            ->assertSee('CHK02')
            ->assertSee('CHK04')
            ->assertDontSee('CHK01')
            ->assertDontSee('CHK03');

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['blocked' => '0', 'checklist' => 'bank_filled']))
            ->assertOk()
            ->assertSee('CHK03')
            ->assertSee('CHK04')
            ->assertDontSee('CHK01')
            ->assertDontSee('CHK02');

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['blocked' => '0', 'checklist' => 'both_filled']))
            ->assertOk()
            ->assertSee('CHK04')
            ->assertDontSee('CHK01')
            ->assertDontSee('CHK02')
            ->assertDontSee('CHK03');
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function spreadsheet(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1');
        $path = storage_path('framework/testing/import.xlsx');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'import.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
