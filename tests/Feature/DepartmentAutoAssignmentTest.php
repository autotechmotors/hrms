<?php

namespace Tests\Feature;

use App\Models\CompanySetting;
use App\Models\Department;
use App\Models\DepartmentAssignmentRule;
use App\Models\Device;
use App\Models\Employee;
use App\Models\EmploymentEvent;
use App\Services\Devices\DevicePeople;
use App\Services\Employees\DepartmentAssignmentService;
use App\Services\Employees\EmployeeImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class DepartmentAutoAssignmentTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
    }

    public function test_department_settings_page_and_bootstrap_avoids_duplicate_departments(): void
    {
        $org = $this->makeCompany('AT');
        $admin = $this->makeUser('hr-admin', $org['company']);
        $manager = $this->makeUser('manager', $org['company']);

        // Pre-create short-name existing departments like the live Autotech DB.
        Department::query()->create(['company_id' => $org['company']->id, 'name' => '7D', 'code' => 'HR', 'is_active' => true]);
        Department::query()->create(['company_id' => $org['company']->id, 'name' => 'Bonding', 'code' => 'B11', 'is_active' => true]);
        Department::query()->create(['company_id' => $org['company']->id, 'name' => 'Cad Office', 'code' => 'FIN', 'is_active' => true]);

        $this->actingAsScoped($manager)->get(route('departments.settings'))->assertForbidden();

        $this->actingAsScoped($admin)
            ->get(route('departments.index'))
            ->assertOk()
            ->assertSee('Department Settings')
            ->assertSee(route('departments.settings'), false);

        $this->actingAsScoped($admin)
            ->get(route('departments.settings'))
            ->assertOk()
            ->assertSee('Sync / Reassign Departments');

        $this->actingAsScoped($admin)
            ->postJson(route('departments.settings.bootstrap'))
            ->assertOk();

        // Should match aliases without creating duplicate "7D Department", "Men's Bonding", or "CAD Office".
        $this->assertSame(1, Department::query()->where('company_id', $org['company']->id)->whereIn('name', ['7D', '7D Department'])->count());
        $this->assertSame(1, Department::query()->where('company_id', $org['company']->id)->whereIn('name', ['Bonding', "Men's Bonding"])->count());
        $this->assertSame(1, Department::query()->where('company_id', $org['company']->id)->whereIn('name', ['Cad Office', 'CAD Office'])->count());
        $this->assertSame(1, Department::query()->where('company_id', $org['company']->id)->where('name', 'General')->count());
        $this->assertSame(16, DepartmentAssignmentRule::query()->where('company_id', $org['company']->id)->count());

        $setting = CompanySetting::forCompany($org['company']->id);
        $general = Department::query()->where('company_id', $org['company']->id)->where('name', 'General')->firstOrFail();
        $this->assertSame($general->id, $setting->default_department_id);
    }

    public function test_initial_patterns_normalization_and_longest_prefix_priority(): void
    {
        $org = $this->makeCompany('AT');
        $service = app(DepartmentAssignmentService::class);
        $service->bootstrapDefaultsForCompany($org['company']->id);

        $cutting = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Cutting',
            'code' => 'C11',
            'is_active' => true,
        ]);
        DepartmentAssignmentRule::query()->create([
            'company_id' => $org['company']->id,
            'department_id' => $cutting->id,
            'prefix' => 'AT',
            'code_pattern' => 'C',
            'priority' => 5, // Lower priority number than AT+CAD (10), yet AT+CAD must win for ATCAD001!
            'is_active' => true,
        ]);

        $cases = [
            'AT7D001' => '7D Department',
            'AUT7D002' => '7D Department',
            'ATO001' => 'Office',
            'AUTO003' => 'Office',
            'ATB001' => "Men's Bonding",
            'ATL001' => 'Lamination',
            'ATS001' => 'Seat Cover',
            'ATX001' => 'X-Liner',
            'ATCAD001' => 'CAD Office',
            '  at cad 005 ' => 'CAD Office',
            'ATC009' => 'Cutting',
            'ATGEN002' => 'General',
        ];

        foreach ($cases as $code => $expectedDepartment) {
            $match = $service->resolveMatch($org['company']->id, $code);
            $this->assertTrue($match['matched'], "Expected rule match for {$code}");
            $this->assertSame($expectedDepartment, $match['department']?->name, "Unexpected department for {$code}");
        }

        // Unmatched code resolves to configured General fallback.
        $unmatched = $service->resolveMatch($org['company']->id, 'XYZ999');
        $this->assertFalse($unmatched['matched']);
        $this->assertTrue($unmatched['is_fallback']);
        $this->assertSame('General', $unmatched['department']?->name);
    }

    public function test_dynamic_department_and_rule_management_prevents_duplicates_and_respects_active_flag(): void
    {
        $org = $this->makeCompany('AT');
        $admin = $this->makeUser('super-admin', $org['company']);

        $this->actingAsScoped($admin)
            ->postJson(route('departments.settings.departments.store'), [
                'name' => 'Dispatch',
                'code' => 'DSP',
                'is_active' => 1,
                'rule_prefix' => 'EMP-',
                'rule_pattern' => 'DSP',
            ])
            ->assertCreated();

        $dispatch = Department::query()->where('company_id', $org['company']->id)->where('code', 'DSP')->firstOrFail();

        // Duplicate department name or code must fail validation.
        $this->actingAsScoped($admin)
            ->postJson(route('departments.settings.departments.store'), [
                'name' => 'dispatch',
                'code' => 'DSP2',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        // Duplicate rule prefix + code_pattern must fail validation.
        $this->actingAsScoped($admin)
            ->postJson(route('departments.settings.rules.store'), [
                'department_id' => $dispatch->id,
                'prefix' => 'emp-',
                'code_pattern' => 'dsp',
                'priority' => 20,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code_pattern');

        // Matches before deactivation.
        $service = app(DepartmentAssignmentService::class);
        $this->assertSame($dispatch->id, $service->resolveMatch($org['company']->id, 'EMP-DSP-004')['department_id']);

        // Deactivate department -> rule skips inactive department.
        $this->actingAsScoped($admin)
            ->patchJson(route('departments.settings.departments.toggle', $dispatch))
            ->assertOk();

        $afterDeactivate = $service->resolveMatch($org['company']->id, 'EMP-DSP-004');
        $this->assertFalse($afterDeactivate['matched']);
        $this->assertTrue($afterDeactivate['matched_inactive_department']);
    }

    public function test_employee_create_update_import_and_device_pull_auto_assign_and_respect_manual_overrides(): void
    {
        $org = $this->makeCompany('AT');
        $hr = $this->makeUser('hr-admin', $org['company']);
        app(DepartmentAssignmentService::class)->bootstrapDefaultsForCompany($org['company']->id);

        $bonding = Department::query()->where('company_id', $org['company']->id)->where('name', "Men's Bonding")->firstOrFail();
        $lamination = Department::query()->where('company_id', $org['company']->id)->where('name', 'Lamination')->firstOrFail();
        $office = Department::query()->where('company_id', $org['company']->id)->where('name', 'Office')->firstOrFail();

        // 1. Live check-code JSON returns department_match payload.
        $this->actingAsScoped($hr)
            ->getJson(route('employees.check-code', ['code' => 'atb001']))
            ->assertOk()
            ->assertJson([
                'available' => true,
                'department_match' => [
                    'matched' => true,
                    'department_id' => $bonding->id,
                    'department_name' => "Men's Bonding",
                ],
            ]);

        // 2. Create employee with blank department_id -> auto-assigned from ATB001.
        $this->actingAsScoped($hr)->post(route('employees.store'), [
            'company_id' => $org['company']->id,
            'employee_code' => 'ATB001',
            'first_name' => 'Raju',
            'last_name' => 'Bond',
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $created = Employee::query()->where('employee_code', 'ATB001')->firstOrFail();
        $this->assertSame($bonding->id, $created->department_id);
        $this->assertFalse($created->department_manually_assigned);

        // 3. Updating Employee ID to ATL002 without changing department_id triggers auto-reassignment cleanly.
        $this->actingAsScoped($hr)->put(route('employees.update', $created), [
            'company_id' => $org['company']->id,
            'department_id' => $bonding->id,
            'employee_code' => 'ATL002',
            'first_name' => 'Raju',
            'last_name' => 'Bond',
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
        ])->assertRedirect(route('employees.show', $created));

        $created->refresh();
        $this->assertSame($lamination->id, $created->department_id);
        $this->assertFalse($created->department_manually_assigned);
        $this->assertTrue(EmploymentEvent::query()->where('employee_id', $created->id)->where('to_department_id', $lamination->id)->exists());

        // 4. Manual override (selecting Office on ATL002) locks department_manually_assigned = true.
        $this->actingAsScoped($hr)->put(route('employees.update', $created), [
            'company_id' => $org['company']->id,
            'department_id' => $office->id,
            'employee_code' => 'ATL002',
            'first_name' => 'Raju',
            'last_name' => 'Bond',
            'employee_type_id' => $org['type']->id,
            'employment_status_id' => $org['status']->id,
            'joining_date' => '2026-04-01',
            'salary_type' => 'hours',
            'movement_reason' => 'Transferred manually to Office',
        ])->assertRedirect(route('employees.show', $created));

        $created->refresh();
        $this->assertSame($office->id, $created->department_id);
        $this->assertTrue($created->department_manually_assigned);

        // 5. Device pull creates employee with ATCAD007 -> auto-assigned to CAD Office.
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'IN',
            'code' => 'IN1',
            'direction' => 'in',
            'connection' => 'push',
            'is_active' => true,
        ]);
        $pulled = app(DevicePeople::class)->ensure($device, 'ATCAD007', 'Kiran Cad');
        $this->assertNotNull($pulled);
        $this->assertSame('CAD Office', $pulled->department?->name);

        // 6. Excel import with blank department_code resolves from employee_code ATX011 -> X-Liner.
        $importRow = array_map(fn (string $header) => match ($header) {
            'employee_id' => 'ATX011',
            'first_name' => 'Neha',
            'last_name' => 'Shah',
            'joining_date' => '2026-04-01',
            'employee_type_code' => 'Permanent',
            'employment_status_code' => 'Confirmed',
            default => '',
        }, EmployeeImporter::HEADERS);
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([
            EmployeeImporter::HEADERS,
            $importRow,
        ], null, 'A1');
        $tmpPath = sys_get_temp_dir().'/dept-import-test.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);
        $upload = new UploadedFile($tmpPath, 'dept-import-test.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $importResult = app(EmployeeImporter::class)->import($upload, $org['company']->id, $hr);
        @unlink($tmpPath);
        $this->assertSame(1, $importResult['created']);
        $this->assertSame([], $importResult['errors']);
        $imported = Employee::query()->where('employee_code', 'ATX011')->firstOrFail();
        $this->assertSame('X-Liner', $imported->department?->name);
    }

    public function test_bulk_sync_preview_and_apply_protects_manual_overrides_until_confirmed(): void
    {
        $org = $this->makeCompany('AT');
        $hr = $this->makeUser('hr-admin', $org['company']);
        app(DepartmentAssignmentService::class)->bootstrapDefaultsForCompany($org['company']->id);

        $seatCover = Department::query()->where('company_id', $org['company']->id)->where('name', 'Seat Cover')->firstOrFail();
        $office = Department::query()->where('company_id', $org['company']->id)->where('name', 'Office')->firstOrFail();

        // Employee placed initially in wrong default Dept, not manual -> should be synced.
        $wrong = $this->makeEmployee($org, 'ATS010');
        // Employee explicitly placed in Office, manual override -> should be skipped unless confirmed.
        $manual = $this->makeEmployee($org, 'ATX020');
        $manual->forceFill(['department_id' => $office->id, 'department_manually_assigned' => true])->save();
        // Employee already correct -> unchanged.
        $correct = $this->makeEmployee($org, 'AUTO001');
        $correct->forceFill(['department_id' => $office->id])->save();
        // Employee unmatched prefix -> reported unmatched & prefix gap detected.
        $unmatched = $this->makeEmployee($org, 'ZZZ001');

        $preview = $this->actingAsScoped($hr)
            ->getJson(route('departments.settings.sync-preview'))
            ->assertOk()
            ->json();

        $this->assertSame(1, $preview['counts']['ready']);
        $this->assertSame(1, $preview['counts']['manual_skipped']);
        $this->assertSame(1, $preview['counts']['unchanged']);
        $this->assertSame(1, $preview['counts']['unmatched']);
        $this->assertSame('ZZZ', $preview['missing_prefix_groups'][0]['pattern'] ?? null);

        // Apply sync WITHOUT include_manual -> updates only $wrong; protects $manual even if ID passed.
        $this->actingAsScoped($hr)
            ->postJson(route('departments.settings.sync-apply'), [
                'employee_ids' => [$wrong->id, $manual->id, $correct->id, $unmatched->id],
                'include_manual' => false,
                'confirmed' => true,
            ])
            ->assertOk()
            ->assertJson([
                'summary' => [
                    'updated' => 1,
                    'unchanged' => 1,
                    'unmatched' => 1,
                    'skipped_manual' => 1,
                ],
            ]);

        $this->assertSame($seatCover->id, $wrong->fresh()->department_id);
        $this->assertSame($office->id, $manual->fresh()->department_id);
        $this->assertTrue($manual->fresh()->department_manually_assigned);

        // Apply sync WITH explicit include_manual + confirmed -> updates $manual to X-Liner.
        $this->actingAsScoped($hr)
            ->postJson(route('departments.settings.sync-apply'), [
                'employee_ids' => [$manual->id],
                'include_manual' => true,
                'confirmed' => true,
            ])
            ->assertOk()
            ->assertJson([
                'summary' => [
                    'updated' => 1,
                ],
            ]);

        $this->assertSame('X-Liner', $manual->fresh()->department?->name);
        $this->assertFalse($manual->fresh()->department_manually_assigned);
    }
}
