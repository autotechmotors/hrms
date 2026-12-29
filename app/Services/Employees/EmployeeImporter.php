<?php

namespace App\Services\Employees;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeCustomField;
use App\Models\EmployeeCustomFieldValue;
use App\Models\EmployeeSalary;
use App\Models\EmployeeType;
use App\Models\EmploymentStatus;
use App\Models\Role;
use App\Models\User;
use App\Services\AccessScope;
use App\Support\BankName;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class EmployeeImporter
{
    public const HEADERS = [
        'employee_id',
        'first_name',
        'middle_name',
        'last_name',
        'email',
        'phone',
        'alternate_phone',
        'gender',
        'date_of_birth',
        'joining_date',
        'address',
        'city',
        'state',
        'postal_code',
        'department_code',
        'employee_type_code',
        'employment_status_code',
        'role',
        'reporting_manager_id',
        'salary_type',
        'salary',
        'starts_on',
        'bank_holder_name',
        'bank',
        'account_number',
        'ifsc',
        'branch',
        'effective_from',
        'blood_group',
    ];

    /**
     * Header aliases so both user-friendly column variants and legacy templates work seamlessly.
     *
     * @var array<string, string>
     */
    private const HEADER_ALIASES = [
        'employee_id' => 'employee_id',
        'employe_id' => 'employee_id',
        'employee_code' => 'employee_id',
        'emp_id' => 'employee_id',
        'code' => 'employee_id',
        'first_name' => 'first_name',
        'firstname' => 'first_name',
        'middle_name' => 'middle_name',
        'middlename' => 'middle_name',
        'last_name' => 'last_name',
        'lastname' => 'last_name',
        'email' => 'email',
        'e_mail' => 'email',
        'phone' => 'phone',
        'mobile' => 'phone',
        'contact' => 'phone',
        'alternate_phone' => 'alternate_phone',
        'alt_phone' => 'alternate_phone',
        'secondary_phone' => 'alternate_phone',
        'gender' => 'gender',
        'sex' => 'gender',
        'date_of_birth' => 'date_of_birth',
        'dob' => 'date_of_birth',
        'joining_date' => 'joining_date',
        'join_date' => 'joining_date',
        'joined_on' => 'joining_date',
        'address' => 'address',
        'city' => 'city',
        'state' => 'state',
        'postal_code' => 'postal_code',
        'pincode' => 'postal_code',
        'zip' => 'postal_code',
        'postal' => 'postal_code',
        'department_code' => 'department_code',
        'department_name' => 'department_code',
        'department' => 'department_code',
        'dept_code' => 'department_code',
        'employee_type_code' => 'employee_type_code',
        'employee_type_name' => 'employee_type_code',
        'employee_type' => 'employee_type_code',
        'category_code' => 'employee_type_code',
        'category' => 'employee_type_code',
        'employment_status_code' => 'employment_status_code',
        'employment_status_name' => 'employment_status_code',
        'employment_status' => 'employment_status_code',
        'status_code' => 'employment_status_code',
        'status' => 'employment_status_code',
        'role' => 'role',
        'role_slug' => 'role',
        'role_name' => 'role',
        'reporting_manager_id' => 'reporting_manager_id',
        'reporting_manager_code' => 'reporting_manager_id',
        'reporting_manager' => 'reporting_manager_id',
        'manager_id' => 'reporting_manager_id',
        'parent_id' => 'reporting_manager_id',
        'salary_type' => 'salary_type',
        'salarytype' => 'salary_type',
        'salarytype_value' => 'salary_type',
        'salary_type_value' => 'salary_type',
        'salary' => 'salary',
        'gross_monthly' => 'salary',
        'monthly_salary' => 'salary',
        'starts_on' => 'starts_on',
        'salary_starts_on' => 'starts_on',
        'salary_effective_from' => 'starts_on',
        'salary_from' => 'starts_on',
        'bank_holder_name' => 'bank_holder_name',
        'bankholder_name' => 'bank_holder_name',
        'beneficiary_name' => 'bank_holder_name',
        'account_holder_name' => 'bank_holder_name',
        'bank' => 'bank',
        'bank_name' => 'bank',
        'account_number' => 'account_number',
        'acccount_number' => 'account_number',
        'account_no' => 'account_number',
        'ifsc' => 'ifsc',
        'ifsc_code' => 'ifsc',
        'branch' => 'branch',
        'branch_name' => 'branch',
        'effective_from' => 'effective_from',
        'efective_from' => 'effective_from',
        'bank_effective_from' => 'effective_from',
        'blood_group' => 'blood_group',
        'bloodgroup' => 'blood_group',
        'blood' => 'blood_group',
    ];

    public const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'O+', 'O-', 'AB+', 'AB-'];

    public function __construct(
        private readonly EmployeeService $employees,
        private readonly AccessScope $access,
        private readonly DepartmentAssignmentService $departmentRules,
    ) {}

    /**
     * @return list<string>
     */
    public function allowedBloodGroups(int $companyId): array
    {
        if ($companyId > 0) {
            $bloodField = EmployeeCustomField::query()
                ->where('company_id', $companyId)
                ->where(function ($query): void {
                    $query->where('code', 'BLOOD')->orWhereRaw('LOWER(name) = ?', ['blood group']);
                })
                ->where('is_active', true)
                ->first();
            if ($bloodField && is_array($bloodField->options) && $bloodField->options !== []) {
                return array_values(array_map('strval', $bloodField->options));
            }
        }

        return self::BLOOD_GROUPS;
    }

    /**
     * Import or preview employees from Excel/CSV. Matching employee_id updates existing employees in place.
     *
     * @return array{
     *     created: int,
     *     updated: int,
     *     errors: list<string>,
     *     preview: list<array<string, mixed>>,
     *     saved: list<array{id: int, code: string, name: string, action: string, line: int}>
     * }
     */
    public function import(UploadedFile $file, int $companyId, User $actor, bool $dryRun = false): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }

        $parsed = $this->preparePlans($file, $companyId, $actor);
        if ($parsed['errors'] !== []) {
            return [
                'created' => 0,
                'updated' => 0,
                'errors' => $parsed['errors'],
                'preview' => $parsed['preview'],
                'saved' => [],
            ];
        }

        $plans = $parsed['plans'];
        $preview = $parsed['preview'];
        $bloodField = $parsed['blood_field'];

        if ($dryRun) {
            $createdCount = count(array_filter($plans, fn (array $p) => $p['existing'] === null));
            $updatedCount = count($plans) - $createdCount;

            return [
                'created' => $createdCount,
                'updated' => $updatedCount,
                'errors' => [],
                'preview' => $preview,
                'saved' => [],
            ];
        }

        try {
            $createdInBatch = [];
            $persisted = DB::transaction(fn (): array => $this->persistPlans($plans, $companyId, $actor, $bloodField, $createdInBatch));
        } catch (ValidationException $exception) {
            return $this->fail(collect($exception->errors())->flatten()->values()->all());
        }

        return [
            'created' => $persisted['created'],
            'updated' => $persisted['updated'],
            'errors' => [],
            'preview' => $preview,
            'saved' => $persisted['saved'],
        ];
    }

    /**
     * Parse and validate a workbook once, storing a temporary batch for chunked progress commits.
     *
     * @return array{
     *     batch_token: ?string,
     *     total: int,
     *     created: int,
     *     updated: int,
     *     errors: list<string>,
     *     preview: list<array<string, mixed>>
     * }
     */
    public function prepareBatch(UploadedFile $file, int $companyId, User $actor): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }

        $parsed = $this->preparePlans($file, $companyId, $actor);
        if ($parsed['errors'] !== []) {
            return [
                'batch_token' => null,
                'total' => count($parsed['preview']),
                'created' => 0,
                'updated' => 0,
                'errors' => $parsed['errors'],
                'preview' => $parsed['preview'],
            ];
        }

        $plans = $parsed['plans'];
        $createdCount = count(array_filter($plans, fn (array $p) => $p['existing'] === null));
        $updatedCount = count($plans) - $createdCount;
        $token = (string) Str::uuid();

        $serializable = array_map(fn (array $plan): array => [
            'line' => (int) $plan['line'],
            'existing_id' => $plan['existing']?->id ? (int) $plan['existing']->id : null,
            'payload' => $plan['payload'],
            'manager_code' => $plan['manager_code'],
            'salary' => $plan['salary'],
            'starts_on' => $plan['starts_on'],
            'blood_group' => $plan['blood_group'],
        ], $plans);

        $dir = storage_path('app/private/import-batches');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        foreach (glob($dir.'/*.json') ?: [] as $oldFile) {
            if (@filemtime($oldFile) < now()->subHours(2)->timestamp) {
                @unlink($oldFile);
            }
        }

        file_put_contents($dir.'/'.$token.'.json', json_encode([
            'user_id' => (int) $actor->id,
            'company_id' => $companyId,
            'created_at' => now()->timestamp,
            'plans' => $serializable,
        ], JSON_THROW_ON_ERROR));

        return [
            'batch_token' => $token,
            'total' => count($plans),
            'created' => $createdCount,
            'updated' => $updatedCount,
            'errors' => [],
            'preview' => $parsed['preview'],
        ];
    }

    /**
     * Commit a single slice of a prepared import batch inside a transaction.
     *
     * @return array{
     *     done: bool,
     *     total: int,
     *     offset: int,
     *     processed: int,
     *     created: int,
     *     updated: int,
     *     saved: list<array{id: int, code: string, name: string, action: string, line: int}>,
     *     errors: list<string>
     * }
     */
    public function commitBatchChunk(string $token, int $companyId, User $actor, int $offset, int $limit = 20): array
    {
        if (! $this->access->canAccessCompany($actor, $companyId)) {
            return ['done' => true, 'total' => 0, 'offset' => $offset, 'processed' => 0, 'created' => 0, 'updated' => 0, 'saved' => [], 'errors' => ['You cannot import into this company.']];
        }
        if (! preg_match('/^[0-9a-f\-]{36}$/i', $token)) {
            return ['done' => true, 'total' => 0, 'offset' => $offset, 'processed' => 0, 'created' => 0, 'updated' => 0, 'saved' => [], 'errors' => ['Invalid import batch token.']];
        }

        $path = storage_path('app/private/import-batches/'.$token.'.json');
        if (! is_file($path)) {
            return ['done' => true, 'total' => 0, 'offset' => $offset, 'processed' => 0, 'created' => 0, 'updated' => 0, 'saved' => [], 'errors' => ['This import batch expired. Upload the file again.']];
        }

        $batch = json_decode((string) file_get_contents($path), true);
        if (! is_array($batch) || (int) ($batch['user_id'] ?? 0) !== (int) $actor->id || (int) ($batch['company_id'] ?? 0) !== $companyId) {
            return ['done' => true, 'total' => 0, 'offset' => $offset, 'processed' => 0, 'created' => 0, 'updated' => 0, 'saved' => [], 'errors' => ['You cannot commit this import batch.']];
        }

        $allPlans = $batch['plans'] ?? [];
        $total = count($allPlans);
        $slice = array_slice($allPlans, $offset, $limit);
        $existingIds = array_values(array_filter(array_map(fn (array $row) => $row['existing_id'] ?? null, $slice)));
        $existingMap = $existingIds !== []
            ? Employee::query()->where('company_id', $companyId)->whereIn('id', $existingIds)->with(['customValues.field'])->get()->keyBy('id')
            : collect();

        $chunkPlans = array_map(fn (array $row): array => [
            'line' => (int) $row['line'],
            'existing' => ! empty($row['existing_id']) ? $existingMap->get((int) $row['existing_id']) : null,
            'payload' => $row['payload'],
            'manager_code' => (string) ($row['manager_code'] ?? ''),
            'salary' => $row['salary'],
            'starts_on' => (string) $row['starts_on'],
            'blood_group' => $row['blood_group'],
        ], $slice);

        $bloodField = EmployeeCustomField::query()
            ->where('company_id', $companyId)
            ->where(function ($query): void {
                $query->where('code', 'BLOOD')->orWhereRaw('LOWER(name) = ?', ['blood group']);
            })
            ->where('is_active', true)
            ->first();

        try {
            $createdInBatch = [];
            $persisted = DB::transaction(fn (): array => $this->persistPlans($chunkPlans, $companyId, $actor, $bloodField, $createdInBatch));
        } catch (ValidationException $exception) {
            @unlink($path);

            return [
                'done' => true,
                'total' => $total,
                'offset' => $offset,
                'processed' => $offset,
                'created' => 0,
                'updated' => 0,
                'saved' => [],
                'errors' => collect($exception->errors())->flatten()->values()->all(),
            ];
        }

        $processed = min($total, $offset + count($slice));
        $done = $processed >= $total;
        if ($done) {
            @unlink($path);
        }

        return [
            'done' => $done,
            'total' => $total,
            'offset' => $offset,
            'processed' => $processed,
            'created' => $persisted['created'],
            'updated' => $persisted['updated'],
            'saved' => $persisted['saved'],
            'errors' => [],
        ];
    }

    /**
     * @return array{plans: list<array<string, mixed>>, preview: list<array<string, mixed>>, errors: list<string>, blood_field: ?EmployeeCustomField}
     */
    private function preparePlans(UploadedFile $file, int $companyId, User $actor): array
    {
        if (! $this->access->canAccessCompany($actor, $companyId)) {
            return ['plans' => [], 'preview' => [], 'errors' => ['You cannot import into this company.'], 'blood_field' => null];
        }

        try {
            $spreadsheet = IOFactory::load($file->getRealPath());
        } catch (\Throwable) {
            return ['plans' => [], 'preview' => [], 'errors' => ['Could not read the uploaded spreadsheet. Upload a valid .xlsx, .xls, or .csv file.'], 'blood_field' => null];
        }

        $sheet = $spreadsheet->getActiveSheet();
        $rows = $sheet->toArray(null, true, false, false);
        $rawHeaders = $rows[0] ?? [];
        $indexes = [];

        foreach ($rawHeaders as $columnIndex => $rawHeader) {
            $normalized = $this->normalizeHeader($rawHeader);
            if ($normalized !== '' && ! isset($indexes[$normalized])) {
                $indexes[$normalized] = $columnIndex;
            }
        }

        if (! isset($indexes['first_name']) && ! isset($indexes['employee_id'])) {
            return ['plans' => [], 'preview' => [], 'errors' => ['The file must contain the first_name or employee_id column header in row 1.'], 'blood_field' => null];
        }

        $departments = Department::query()->where('company_id', $companyId)->get();
        $departmentLookup = $this->buildCodedLookup($departments);
        $defaultDepartment = $departments->firstWhere('is_active', true) ?? $departments->first();

        $types = EmployeeType::query()->where('company_id', $companyId)->get();
        $typeLookup = $this->buildCodedLookup($types);
        $defaultType = $types->firstWhere('is_active', true) ?? $types->first();

        $statuses = EmploymentStatus::query()->where('company_id', $companyId)->get();
        $statusLookup = $this->buildCodedLookup($statuses);
        $defaultStatus = $statuses->first(fn (EmploymentStatus $s) => $s->is_active && ! $s->is_exit)
            ?? $statuses->firstWhere('is_active', true)
            ?? $statuses->first();

        $roles = Role::query()->where('is_active', true)->get();
        $roleLookup = $this->buildCodedLookup($roles, 'slug');

        $existingEmployees = Employee::query()
            ->where('company_id', $companyId)
            ->with(['activeBankAccount', 'currentSalary', 'salaries', 'customValues.field', 'role', 'user.roles'])
            ->get();
        $existingByCode = $existingEmployees
            ->keyBy(fn (Employee $employee) => strtoupper(trim((string) $employee->employee_code)));
        $existingByEmail = [];
        foreach ($existingEmployees as $emp) {
            if (filled($emp->email)) {
                $existingByEmail[strtolower(trim((string) $emp->email))] = $emp;
            }
        }

        $bloodField = EmployeeCustomField::query()
            ->where('company_id', $companyId)
            ->where(function ($query): void {
                $query->where('code', 'BLOOD')->orWhereRaw('LOWER(name) = ?', ['blood group']);
            })
            ->where('is_active', true)
            ->first();

        $plans = [];
        $preview = [];
        $errors = [];
        $seenCodes = [];
        $seenEmails = [];

        foreach (array_slice($rows, 1) as $offset => $row) {
            $line = $offset + 2;
            if ($this->rowIsEmpty($row)) {
                continue;
            }

            $read = fn (string $column): string => isset($indexes[$column])
                ? trim((string) ($row[$indexes[$column]] ?? ''))
                : '';

            $rawCode = $read('employee_id');
            $employeeCode = $rawCode !== '' ? $this->departmentRules->normalizeCode($rawCode) : '';
            $rowErrors = [];

            if ($employeeCode !== '') {
                if (! preg_match('/^[A-Za-z0-9_-]+$/', $employeeCode) || strlen($employeeCode) > 40) {
                    $rowErrors[] = 'employee_id may only contain letters, numbers, hyphens, and underscores (max 40 chars)';
                } elseif (isset($seenCodes[$employeeCode])) {
                    $rowErrors[] = 'duplicate employee_id '.$employeeCode.' in file (already on row '.$seenCodes[$employeeCode].')';
                }
                $seenCodes[$employeeCode] = $line;
            }

            /** @var Employee|null $existing */
            $existing = $employeeCode !== '' ? $existingByCode->get($employeeCode) : null;
            $isUpdate = $existing !== null;

            $firstNameRaw = $read('first_name');
            $firstName = $firstNameRaw !== '' ? $firstNameRaw : ($existing?->first_name ?? '');
            if ($firstName === '') {
                $rowErrors[] = 'first_name is required';
            }

            $middleNameRaw = $read('middle_name');
            $middleName = $middleNameRaw !== '' ? $middleNameRaw : $existing?->middle_name;

            $lastNameRaw = $read('last_name');
            $lastName = $lastNameRaw !== '' ? $lastNameRaw : ($existing?->last_name ?? '');

            $emailRaw = $read('email');
            if ($emailRaw !== '' && ! filter_var($emailRaw, FILTER_VALIDATE_EMAIL)) {
                $rowErrors[] = 'email is not valid';
            }
            $email = $emailRaw !== '' ? $emailRaw : $existing?->email;
            if (filled($email)) {
                $emailKey = strtolower(trim((string) $email));
                if (isset($seenEmails[$emailKey]) && $seenEmails[$emailKey] !== $line) {
                    $rowErrors[] = 'email "'.$email.'" is duplicated within this file (row '.$seenEmails[$emailKey].')';
                } elseif (isset($existingByEmail[$emailKey]) && (int) $existingByEmail[$emailKey]->id !== (int) ($existing?->id ?? 0)) {
                    $rowErrors[] = 'email "'.$email.'" already belongs to '.$existingByEmail[$emailKey]->employee_code;
                } else {
                    $seenEmails[$emailKey] = $line;
                }
            }

            $phoneRaw = $read('phone');
            $phone = $phoneRaw !== '' ? $phoneRaw : $existing?->phone;

            $altPhoneRaw = $read('alternate_phone');
            $altPhone = $altPhoneRaw !== '' ? $altPhoneRaw : $existing?->alternate_phone;

            $genderRaw = strtolower($read('gender'));
            $genderMap = [
                'm' => 'male',
                'male' => 'male',
                'f' => 'female',
                'female' => 'female',
                'other' => 'other',
                'unknown' => 'other',
                'unk' => 'other',
                'u' => 'other',
                'n/a' => 'other',
                'na' => 'other',
            ];
            // Any other non-empty value (e.g. Unknown) maps to other — do not block the import.
            $gender = $genderRaw !== ''
                ? ($genderMap[$genderRaw] ?? 'other')
                : $existing?->gender;

            $dobParsed = $this->parseOptionalDate($row[$indexes['date_of_birth'] ?? -1] ?? null, $read('date_of_birth'));
            if ($dobParsed['invalid']) {
                $rowErrors[] = 'date_of_birth must be YYYY-MM-DD';
            }
            $dob = $dobParsed['value'] ?? $existing?->date_of_birth?->toDateString();

            $startsOnRaw = $read('starts_on');
            $startsOnParsed = $this->parseOptionalDate($row[$indexes['starts_on'] ?? -1] ?? null, $startsOnRaw);
            if ($startsOnParsed['invalid']) {
                $rowErrors[] = 'starts_on must be YYYY-MM-DD';
            }

            $joiningRaw = $read('joining_date');
            $joiningParsed = $this->parseOptionalDate($row[$indexes['joining_date'] ?? -1] ?? null, $joiningRaw);
            if ($joiningParsed['invalid']) {
                $rowErrors[] = 'joining_date must be YYYY-MM-DD';
            }
            $joiningDate = $joiningParsed['value']
                ?? $existing?->joining_date?->toDateString()
                ?? $startsOnParsed['value']
                ?? now()->toDateString();

            $addressRaw = $read('address');
            $address = $addressRaw !== '' ? $addressRaw : $existing?->address;
            $cityRaw = $read('city');
            $city = $cityRaw !== '' ? $cityRaw : $existing?->city;
            $stateRaw = $read('state');
            $state = $stateRaw !== '' ? $stateRaw : $existing?->state;
            $postalRaw = $read('postal_code');
            $postal = $postalRaw !== '' ? $postalRaw : $existing?->postal_code;

            // Department: code/name match -> auto-assign rule from employee_id -> existing/default
            $deptRaw = $read('department_code');
            $departmentId = $existing?->department_id;
            $departmentLabel = $existing?->department?->name ?? '';
            $autoAssignDept = false;

            if ($deptRaw !== '') {
                $dept = $this->resolveCodedRecord($departmentLookup, $deptRaw);
                if (! $dept) {
                    $rowErrors[] = 'department_code "'.$deptRaw.'" was not found (use exact full name or code)';
                } else {
                    $departmentId = $dept->id;
                    $departmentLabel = $dept->name;
                }
            } elseif (! $isUpdate) {
                $resolvedMatch = $employeeCode !== ''
                    ? $this->departmentRules->resolveMatch($companyId, $employeeCode)
                    : null;
                $matchedId = $resolvedMatch['department_id'] ?? null;
                if ($matchedId) {
                    $departmentId = (int) $matchedId;
                    $autoAssignDept = true;
                    $departmentLabel = $departments->firstWhere('id', $departmentId)?->name ?? '';
                } elseif ($defaultDepartment) {
                    $departmentId = (int) $defaultDepartment->id;
                    $departmentLabel = $defaultDepartment->name;
                } else {
                    $rowErrors[] = 'department_code is required because no active department was found';
                }
            }

            // Employee Type
            $typeRaw = $read('employee_type_code');
            $typeId = $existing?->employee_type_id;
            if ($typeRaw !== '') {
                $type = $this->resolveCodedRecord($typeLookup, $typeRaw);
                if (! $type) {
                    $rowErrors[] = 'employee_type_code "'.$typeRaw.'" was not found (use exact full name or code)';
                } else {
                    $typeId = $type->id;
                }
            } elseif (! $isUpdate) {
                if ($defaultType) {
                    $typeId = $defaultType->id;
                } else {
                    $rowErrors[] = 'employee_type_code was not found';
                }
            }

            // Employment Status
            $statusRaw = $read('employment_status_code');
            $statusId = $existing?->employment_status_id;
            if ($statusRaw !== '') {
                $status = $this->resolveCodedRecord($statusLookup, $statusRaw);
                if (! $status) {
                    $rowErrors[] = 'employment_status_code "'.$statusRaw.'" was not found (use exact full name or code)';
                } else {
                    $statusId = $status->id;
                }
            } elseif (! $isUpdate) {
                if ($defaultStatus) {
                    $statusId = $defaultStatus->id;
                } else {
                    $rowErrors[] = 'employment_status_code was not found';
                }
            }

            // Role
            $roleRaw = $read('role');
            $roleId = $existing?->role_id;
            $resolvedRole = null;
            if ($roleRaw !== '') {
                $role = $this->resolveCodedRecord($roleLookup, $roleRaw);
                if (! $role) {
                    $rowErrors[] = 'role "'.$roleRaw.'" was not found (use active role name or slug)';
                } elseif ($role->slug === 'super-admin' && ! $actor->isSuperAdmin()) {
                    $rowErrors[] = 'only a Super Admin can assign the Super Admin role';
                } else {
                    $roleId = $role->id;
                    $resolvedRole = $role;
                }
            }

            // Reporting manager (may refer to existing employee or an employee created earlier in this file)
            $managerRaw = $read('reporting_manager_id');
            $managerCode = $managerRaw !== '' ? $this->departmentRules->normalizeCode($managerRaw) : '';
            $managerId = $existing?->reporting_manager_id;
            if ($managerCode !== '') {
                if ($employeeCode !== '' && strcasecmp($managerCode, $employeeCode) === 0) {
                    $rowErrors[] = 'reporting_manager_id cannot match employee_id';
                } else {
                    $managerModel = $existingByCode->get($managerCode);
                    if ($managerModel) {
                        $managerId = $managerModel->id;
                    } elseif (isset($seenCodes[$managerCode])) {
                        $managerId = null; // Deferred lookup after earlier row creates the manager
                    } else {
                        $rowErrors[] = 'reporting_manager_id "'.$managerRaw.'" was not found';
                    }
                }
            }

            $effectiveRole = $resolvedRole ?? ($existing?->role ?? $existing?->user?->roles?->first());
            if ($effectiveRole?->requiresReportingManager() && $managerId === null && $managerCode === '') {
                $rowErrors[] = 'reporting_manager_id is required for role '.$effectiveRole->name;
            }

            // Salary type & optional salary
            $salaryTypeRaw = strtolower($read('salary_type'));
            $salaryTypeMap = [
                'hours' => Employee::SALARY_HOURS,
                'hours based' => Employee::SALARY_HOURS,
                'hour' => Employee::SALARY_HOURS,
                'piece' => Employee::SALARY_PIECE,
                'piece based' => Employee::SALARY_PIECE,
            ];
            if ($salaryTypeRaw !== '' && ! isset($salaryTypeMap[$salaryTypeRaw])) {
                $rowErrors[] = 'salary_type must be hours or piece';
            }
            $salaryType = $salaryTypeRaw !== ''
                ? ($salaryTypeMap[$salaryTypeRaw] ?? Employee::SALARY_HOURS)
                : ($existing?->salary_type ?: Employee::SALARY_HOURS);

            $salaryRaw = str_replace([',', '₹', ' '], '', $read('salary'));
            $salaryAmount = null;
            if ($salaryRaw !== '') {
                if (! is_numeric($salaryRaw) || (float) $salaryRaw < 0) {
                    $rowErrors[] = 'salary must be a positive number';
                } else {
                    $salaryAmount = round((float) $salaryRaw, 2);
                    if ($salaryAmount > 0 && $salaryType === Employee::SALARY_PIECE) {
                        $rowErrors[] = 'salary cannot be set when salary_type is piece';
                    }
                }
            }

            // Bank details (optional; if partial bank details are provided, ensure required bank fields exist)
            $bankHolder = $read('bank_holder_name');
            $bankName = $read('bank');
            $accountNumber = $this->accountDigits($row[$indexes['account_number'] ?? -1] ?? null);
            $ifsc = strtoupper(preg_replace('/\s+/', '', $read('ifsc')) ?? '');
            // A sheet with the account and IFSC but no bank name still gets its account. The IFSC names the bank.
            if ($bankName === '' && $accountNumber !== '' && $ifsc !== '') {
                $bankName = BankName::toStore($existing?->activeBankAccount && strtoupper((string) $existing->activeBankAccount->ifsc) === $ifsc
                    ? $existing->activeBankAccount->bank_name
                    : null, $ifsc);
            }
            $branch = $read('branch');
            $effectiveParsed = $this->parseOptionalDate($row[$indexes['effective_from'] ?? -1] ?? null, $read('effective_from'));
            if ($effectiveParsed['invalid']) {
                $rowErrors[] = 'effective_from must be YYYY-MM-DD';
            }

            // Kotak accounts may leave IFSC blank. A blank cell keeps the KKBK IFSC already saved for the same account.
            $ifscOptional = BankName::ifscOptional($bankName);
            if ($ifscOptional && in_array($ifsc, ['-', '--', 'NA', 'N/A', 'NIL', 'NONE', '0'], true)) {
                $ifsc = '';
            }
            $savedBank = $existing?->activeBankAccount;
            if ($ifscOptional && $ifsc === '' && $savedBank
                && (string) $savedBank->account_number === $accountNumber
                && str_starts_with(strtoupper((string) $savedBank->ifsc), 'KKBK')) {
                $ifsc = strtoupper((string) $savedBank->ifsc);
            }

            // Bank is optional. Save when bank + account_number + ifsc are present and valid; Kotak needs no ifsc.
            // Partial bank columns no longer block the employee row.
            $anyBankInput = $bankHolder !== '' || $bankName !== '' || $accountNumber !== '' || $ifsc !== '' || $branch !== '';
            $bankPayload = [];
            if ($anyBankInput && $bankName !== '' && $accountNumber !== '' && ($ifsc !== '' || $ifscOptional)) {
                if ($bankHolder === '') {
                    $bankHolder = trim(implode(' ', array_filter([$firstName, $middleName, $lastName])));
                }
                if (strlen($accountNumber) < 6 || strlen($accountNumber) > 30) {
                    $rowErrors[] = 'account_number must be between 6 and 30 characters';
                } elseif ($ifsc !== '' && strlen($ifsc) !== 11) {
                    $rowErrors[] = 'ifsc must be 11 characters';
                } else {
                    $bankPayload = [
                        'beneficiary_name' => $bankHolder,
                        'bank_name' => $bankName,
                        'account_number' => $accountNumber,
                        'ifsc' => $ifsc,
                        'branch_name' => $branch !== '' ? $branch : null,
                        'effective_from' => $effectiveParsed['value'] ?? $joiningDate,
                    ];
                }
            }

            // Blood group
            $bloodRaw = strtoupper(str_replace(' ', '', $read('blood_group')));
            if ($bloodRaw !== '') {
                $allowedBlood = ($bloodField && is_array($bloodField->options) && $bloodField->options !== [])
                    ? array_map('strtoupper', $bloodField->options)
                    : self::BLOOD_GROUPS;
                if (! in_array($bloodRaw, $allowedBlood, true)) {
                    $rowErrors[] = 'blood_group "'.$read('blood_group').'" is invalid (allowed: '.implode(', ', $allowedBlood).')';
                }
            }

            $preview[] = [
                'row' => $line,
                'action' => $isUpdate ? 'update' : 'create',
                'employee_id' => $employeeCode !== '' ? $employeeCode : 'Auto',
                'full_name' => trim(implode(' ', array_filter([$firstName, $middleName, $lastName]))),
                'department' => $departmentLabel,
                'salary_type' => $salaryType,
                'salary' => $salaryAmount,
                'bank' => $bankPayload['bank_name'] ?? ($existing?->activeBankAccount?->bank_name ?? ''),
                'blood_group' => $bloodRaw !== '' ? $bloodRaw : $this->readBloodGroup($existing),
                'errors' => $rowErrors,
            ];

            if ($rowErrors !== []) {
                $errors[] = 'Row '.$line.': '.implode(', ', $rowErrors).'.';

                continue;
            }

            $payload = array_merge([
                'company_id' => $companyId,
                'employee_code' => $employeeCode !== '' ? $employeeCode : null,
                'first_name' => $firstName,
                'middle_name' => $middleName,
                'last_name' => $lastName,
                'email' => $email,
                'phone' => $phone,
                'alternate_phone' => $altPhone,
                'gender' => $gender,
                'date_of_birth' => $dob,
                'joining_date' => $joiningDate,
                'address' => $address,
                'city' => $city,
                'state' => $state,
                'postal_code' => $postal,
                'department_id' => $departmentId,
                'auto_assign_department' => $autoAssignDept,
                'employee_type_id' => $typeId,
                'employment_status_id' => $statusId,
                'reporting_manager_id' => $managerId,
                'salary_type' => $salaryType,
            ], $bankPayload);

            if ($roleId !== null) {
                $payload['role_id'] = $roleId;
            }
            if ($isUpdate) {
                $payload['movement_reason'] = 'Updated via employee Excel import';
                $existingFieldValues = [];
                foreach ($existing->customValues as $val) {
                    $existingFieldValues[$val->employee_custom_field_id] = $val->value;
                }
                if ($existingFieldValues !== []) {
                    $payload['field_values'] = $existingFieldValues;
                }
            }

            $plans[] = [
                'line' => $line,
                'existing' => $existing,
                'payload' => $payload,
                'manager_code' => $managerCode,
                'salary' => $salaryAmount,
                'starts_on' => $startsOnParsed['value'] ?? $effectiveParsed['value'] ?? $joiningDate,
                'blood_group' => $bloodRaw !== '' ? $bloodRaw : null,
            ];
        }

        if ($preview === [] && $errors === []) {
            return ['plans' => [], 'preview' => [], 'errors' => ['The file has no employee rows.'], 'blood_field' => $bloodField];
        }

        return [
            'plans' => $errors === [] ? $plans : [],
            'preview' => $preview,
            'errors' => $errors,
            'blood_field' => $bloodField,
        ];
    }

    /**
     * Persist validated plans inside an active transaction and return created/updated counts & saved rows.
     *
     * @param  list<array<string, mixed>>  $plans
     * @param  array<string, Employee>  $createdInBatch
     * @return array{created: int, updated: int, saved: list<array{id: int, code: string, name: string, action: string, line: int}>}
     */
    private function persistPlans(array $plans, int $companyId, User $actor, ?EmployeeCustomField $bloodField, array &$createdInBatch): array
    {
        $created = 0;
        $updated = 0;
        $saved = [];

        foreach ($plans as $plan) {
            /** @var Employee|null $existing */
            $existing = $plan['existing'];
            $payload = $plan['payload'];

            if ($payload['reporting_manager_id'] === null && $plan['manager_code'] !== '') {
                $deferredManager = $createdInBatch[$plan['manager_code']]
                    ?? Employee::query()->where('company_id', $companyId)->whereRaw('LOWER(employee_code) = ?', [strtolower($plan['manager_code'])])->first();
                if (! $deferredManager) {
                    throw ValidationException::withMessages(['reporting_manager_id' => 'Row '.$plan['line'].': reporting_manager_id "'.$plan['manager_code'].'" was not found.']);
                }
                $payload['reporting_manager_id'] = $deferredManager->id;
            }

            if ($plan['blood_group'] !== null) {
                $bloodField ??= $this->ensureBloodGroupField($companyId);
                $payload['field_values'] = ($payload['field_values'] ?? []);
                $payload['field_values'][$bloodField->id] = $plan['blood_group'];
            }

            if ($existing) {
                $fresh = $existing->fresh();
                $employee = $this->employees->update($fresh, $payload, $actor);
                $updated++;
                $action = 'updated';
            } else {
                $employee = $this->employees->create($payload, $actor);
                $created++;
                $action = 'created';
            }

            $createdInBatch[strtoupper((string) $employee->employee_code)] = $employee;

            if ($plan['salary'] !== null && $plan['salary'] > 0 && $employee->isHoursSalary()) {
                $this->upsertSalary($employee, (float) $plan['salary'], (string) $plan['starts_on']);
            }

            if ($plan['blood_group'] !== null && $bloodField) {
                EmployeeCustomFieldValue::query()->updateOrCreate(
                    ['employee_id' => $employee->id, 'employee_custom_field_id' => $bloodField->id],
                    ['value' => $plan['blood_group']],
                );
            }

            $saved[] = [
                'id' => (int) $employee->id,
                'code' => (string) $employee->employee_code,
                'name' => (string) $employee->full_name,
                'action' => $action,
                'line' => (int) $plan['line'],
            ];
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'saved' => $saved,
        ];
    }

    public function template(?int $companyId = null, bool $includeSuperAdmin = true): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Employees');

        foreach (self::HEADERS as $index => $header) {
            $sheet->setCellValue([$index + 1, 1], $header);
        }
        $lastCol = $this->columnLetter(count(self::HEADERS));
        $sheet->getStyle('A1:'.$lastCol.'1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E10613']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');

        $depts = $companyId
            ? Department::query()->where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(['code', 'name'])
            : collect();
        $types = $companyId
            ? EmployeeType::query()->where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(['code', 'name'])
            : collect();
        $statuses = $companyId
            ? EmploymentStatus::query()->where('company_id', $companyId)->where('is_active', true)->where('is_exit', false)->orderBy('name')->get(['code', 'name'])
            : collect();
        $roles = Role::query()
            ->where('is_active', true)
            ->when(! $includeSuperAdmin, fn ($query) => $query->where('slug', '!=', 'super-admin'))
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'has_parent', 'has_child']);

        $firstDept = $depts->first();
        $deptName = $firstDept?->name ?: '7D Department';
        $deptCode = strtoupper((string) ($firstDept?->code ?? '7D'));
        $typeName = $types->first()?->name ?: 'Permanent';
        $statusName = $statuses->first()?->name ?: 'Confirmed';
        $topRoleName = $roles->first(fn (Role $r) => ! $r->has_parent && $r->has_child && $r->slug !== 'super-admin')?->name ?? '';
        $staffRoleName = $roles->firstWhere('slug', 'employee')?->name
            ?? ($roles->first(fn (Role $r) => $r->slug !== 'super-admin')?->name ?? 'Employee');
        $demoOneId = $deptCode === '7D' ? 'AT7D901' : 'EMP901';
        $demoTwoId = $deptCode === '7D' ? 'AT7D902' : 'EMP902';

        $demoRows = [
            [
                'employee_id' => $demoOneId,
                'first_name' => 'Rahul',
                'middle_name' => 'Kishorbhai',
                'last_name' => 'Patel',
                'email' => 'rahul.demo@autotech.test',
                'phone' => '9876543210',
                'alternate_phone' => '9876501234',
                'gender' => 'male',
                'date_of_birth' => '1996-05-14',
                'joining_date' => '2026-11-01',
                'address' => 'Plot 14, GIDC Phase 2',
                'city' => 'Rajkot',
                'state' => 'Gujarat',
                'postal_code' => '360003',
                'department_code' => $deptName,
                'employee_type_code' => $typeName,
                'employment_status_code' => $statusName,
                'role' => $topRoleName,
                'reporting_manager_id' => '',
                'salary_type' => 'hours',
                'salary' => '22000',
                'starts_on' => '2026-11-01',
                'bank_holder_name' => 'Rahul Kishorbhai Patel',
                'bank' => 'State Bank of India',
                'account_number' => '321456789012',
                'ifsc' => 'SBIN0001234',
                'branch' => 'Rajkot Main',
                'effective_from' => '2026-11-01',
                'blood_group' => 'O+',
            ],
            [
                'employee_id' => $demoTwoId,
                'first_name' => 'Suresh',
                'middle_name' => '',
                'last_name' => 'Parmar',
                'email' => '',
                'phone' => '9876511111',
                'alternate_phone' => '',
                'gender' => 'male',
                'date_of_birth' => '',
                'joining_date' => '2026-11-05',
                'address' => 'Near Bus Stand',
                'city' => 'Rajkot',
                'state' => 'Gujarat',
                'postal_code' => '360002',
                'department_code' => $deptName,
                'employee_type_code' => $typeName,
                'employment_status_code' => $statusName,
                'role' => $staffRoleName,
                'reporting_manager_id' => $demoOneId,
                'salary_type' => 'piece',
                'salary' => '',
                'starts_on' => '',
                'bank_holder_name' => '',
                'bank' => '',
                'account_number' => '',
                'ifsc' => '',
                'branch' => '',
                'effective_from' => '',
                'blood_group' => 'B+',
            ],
        ];

        $stringCols = [
            'employee_id', 'phone', 'alternate_phone', 'postal_code',
            'department_code', 'employee_type_code', 'employment_status_code', 'role',
            'account_number', 'ifsc', 'reporting_manager_id',
        ];
        foreach ($demoRows as $rowIndex => $demo) {
            $excelRow = $rowIndex + 2;
            foreach (self::HEADERS as $colIndex => $colName) {
                $cellCoord = $this->columnLetter($colIndex + 1).$excelRow;
                $val = (string) ($demo[$colName] ?? '');
                if (in_array($colName, $stringCols, true)) {
                    $sheet->setCellValueExplicit($cellCoord, $val, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue($cellCoord, $val);
                }
            }
        }

        $sheet->getStyle('A1:'.$lastCol.'3')->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
        ]);
        for ($i = 1; $i <= count(self::HEADERS); $i++) {
            $sheet->getColumnDimension($this->columnLetter($i))->setAutoSize(true);
        }

        // Second sheet with valid format notes and live company codes.
        $guide = $spreadsheet->createSheet();
        $guide->setTitle('Guide & Codes');
        $guide->fromArray(['Section', 'Details'], null, 'A1');
        $guide->getStyle('A1:B1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1C161A']],
        ]);
        $guideRows = [
            ['Update rule', 'If employee_id matches an existing employee, all provided columns update that record in place (no duplicate ID created).'],
            ['Auto ID rule', 'Leave employee_id blank for new hires to auto-generate the next ID cleanly.'],
            ['Dept / Type / Status / Role', 'Use full names (exported in Excel by default) in department_code, employee_type_code, employment_status_code, and role. Short codes / slugs also remain valid on import.'],
            ['Dates format', 'Use YYYY-MM-DD (e.g. 2026-11-01) for joining_date, date_of_birth, starts_on, and effective_from.'],
            ['salary_type', 'Allowed values: hours or piece (optional, defaults to hours). Salary amount applies to hours only.'],
            ['bank / ifsc', 'Fill bank, account_number, and ifsc. Kotak accounts may leave ifsc blank. A blank bank name is filled from the ifsc.'],
            ['blood_group', 'Allowed values: '.implode(', ', self::BLOOD_GROUPS)],
            ['Departments', $depts->isNotEmpty() ? $depts->map(fn ($d) => $d->name)->implode(', ') : 'Use full department names configured in Organization → Departments'],
            ['Categories (Type)', $types->isNotEmpty() ? $types->map(fn ($t) => $t->name)->implode(', ') : 'Optional — defaults to first active employee type'],
            ['Statuses', $statuses->isNotEmpty() ? $statuses->map(fn ($s) => $s->name)->implode(', ') : 'Optional — defaults to Confirmed / active status'],
            ['Roles', $roles->isNotEmpty() ? $roles->map(fn ($r) => $r->name)->implode(', ') : 'Optional — assign any active role name'],
        ];
        $guide->fromArray($guideRows, null, 'A2');
        $guide->getColumnDimension('A')->setWidth(24);
        $guide->getColumnDimension('B')->setWidth(95);

        $spreadsheet->setActiveSheetIndex(0);

        $path = storage_path('app/private/employee-import-template'.($companyId ? '-'.$companyId : '').'.xlsx');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    /**
     * @return array{created: int, updated: int, errors: list<string>, preview: list<array<string, mixed>>, saved: list<array{id: int, code: string, name: string, action: string}>}
     */
    private function fail(array $errors): array
    {
        return [
            'created' => 0,
            'updated' => 0,
            'errors' => $errors,
            'preview' => [],
            'saved' => [],
        ];
    }

    /**
     * Build normalized name, code/slug, and id lookup maps, letting active records win on collisions.
     *
     * @param  Collection<int, object>  $items
     * @return array{by_name: array<string, object>, by_code: array<string, object>, by_id: array<int, object>}
     */
    private function buildCodedLookup(Collection $items, string $codeColumn = 'code'): array
    {
        $byName = [];
        $byCode = [];
        $byId = [];

        foreach ($items->sortBy(fn ($item) => [($item->is_active ?? true) ? 1 : 0, (int) $item->id]) as $item) {
            $id = (int) ($item->id ?? 0);
            $nameKey = $this->normalizeLookup((string) ($item->name ?? ''));
            $codeKey = strtoupper(trim((string) ($item->{$codeColumn} ?? '')));
            if ($id > 0) {
                $byId[$id] = $item;
            }
            if ($nameKey !== '') {
                $byName[$nameKey] = $item;
            }
            if ($codeKey !== '') {
                $byCode[$codeKey] = $item;
            }
        }

        return ['by_name' => $byName, 'by_code' => $byCode, 'by_id' => $byId];
    }

    /**
     * Resolve a department, category, status, or role by full name first, with code/slug/id fallback.
     *
     * @param  array{by_name: array<string, object>, by_code: array<string, object>, by_id: array<int, object>}  $lookup
     */
    private function resolveCodedRecord(array $lookup, string $raw): ?object
    {
        $nameKey = $this->normalizeLookup($raw);
        if ($nameKey !== '' && isset($lookup['by_name'][$nameKey])) {
            return $lookup['by_name'][$nameKey];
        }

        $codeKey = strtoupper(trim((string) (preg_replace('/\s+/', '', $raw) ?? '')));
        if ($codeKey !== '' && isset($lookup['by_code'][$codeKey])) {
            return $lookup['by_code'][$codeKey];
        }

        $slugKey = strtoupper(trim((string) (preg_replace('/[\s_]+/', '-', $raw) ?? '')));
        if ($slugKey !== '' && isset($lookup['by_code'][$slugKey])) {
            return $lookup['by_code'][$slugKey];
        }

        $stripped = preg_replace('/\s*[\(\[][^()\]]+[\)\]]\s*$/', '', $raw) ?? '';
        $strippedKey = $this->normalizeLookup($stripped);
        if ($strippedKey !== '' && isset($lookup['by_name'][$strippedKey])) {
            return $lookup['by_name'][$strippedKey];
        }

        $trimmed = trim($raw);
        if ($trimmed !== '' && ctype_digit($trimmed) && isset($lookup['by_id'][(int) $trimmed])) {
            return $lookup['by_id'][(int) $trimmed];
        }

        return null;
    }

    private function normalizeLookup(string $value): string
    {
        $clean = str_replace(
            ["\u{00A0}", "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2013}", "\u{2014}"],
            [' ', "'", "'", '"', '"', '-', '-'],
            $value
        );
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? '';

        return mb_strtolower($clean);
    }

    private function normalizeHeader(mixed $raw): string
    {
        $stripped = preg_replace('/\([^)]*\)/', '', (string) $raw) ?? '';
        $clean = strtolower(trim((string) preg_replace('/[\s\-]+/', '_', $stripped)));
        $clean = trim($clean, '_');

        return self::HEADER_ALIASES[$clean] ?? $clean;
    }

    private function rowIsEmpty(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Account number as digits. A long number Excel stored as a number comes back whole, not as 3.01235E+14.
     */
    private function accountDigits(mixed $cell): string
    {
        if (is_float($cell) || is_int($cell)) {
            $cell = sprintf('%.0f', $cell);
        }

        return preg_replace('/\s+/', '', trim((string) ($cell ?? ''))) ?? '';
    }

    /**
     * @return array{value: ?string, invalid: bool}
     */
    private function parseOptionalDate(mixed $rawCell, string $trimmedText): array
    {
        if ($rawCell instanceof \DateTimeInterface) {
            return ['value' => $rawCell->format('Y-m-d'), 'invalid' => false];
        }
        if ($trimmedText === '') {
            return ['value' => null, 'invalid' => false];
        }
        if (is_numeric($rawCell)) {
            try {
                return ['value' => ExcelDate::excelToDateTimeObject((float) $rawCell)->format('Y-m-d'), 'invalid' => false];
            } catch (\Throwable) {
                return ['value' => null, 'invalid' => true];
            }
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmedText)) {
            return ['value' => $trimmedText, 'invalid' => false];
        }
        foreach (['d/m/Y', 'd-m-Y', 'Y/m/d'] as $fmt) {
            try {
                $parsed = Carbon::createFromFormat($fmt, $trimmedText);
                if ($parsed && $parsed->format($fmt) === $trimmedText) {
                    return ['value' => $parsed->format('Y-m-d'), 'invalid' => false];
                }
            } catch (\Throwable) {
            }
        }

        return ['value' => null, 'invalid' => true];
    }

    private function ensureBloodGroupField(int $companyId): EmployeeCustomField
    {
        return EmployeeCustomField::query()->updateOrCreate(
            ['company_id' => $companyId, 'code' => 'BLOOD'],
            [
                'name' => 'Blood group',
                'field_type' => 'select',
                'options' => self::BLOOD_GROUPS,
                'is_required' => false,
                'sort_order' => 1,
                'is_active' => true,
            ]
        );
    }

    private function upsertSalary(Employee $employee, float $grossMonthly, string $startsOn): void
    {
        $onDate = EmployeeSalary::query()
            ->where('employee_id', $employee->id)
            ->whereDate('effective_from', $startsOn)
            ->first();

        if ($onDate) {
            if (abs((float) $onDate->gross_monthly - $grossMonthly) > 0.009) {
                $onDate->update(['gross_monthly' => $grossMonthly]);
            }

            return;
        }

        $latest = EmployeeSalary::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if ($latest && abs((float) $latest->gross_monthly - $grossMonthly) <= 0.009) {
            return;
        }

        EmployeeSalary::query()->create([
            'employee_id' => $employee->id,
            'gross_monthly' => $grossMonthly,
            'effective_from' => $startsOn,
        ]);
    }

    private function readBloodGroup(?Employee $employee): string
    {
        if (! $employee) {
            return '';
        }

        $match = $employee->customValues->first(function (EmployeeCustomFieldValue $val): bool {
            $field = $val->field;

            return $field && ($field->code === 'BLOOD' || mb_strtolower(trim($field->name)) === 'blood group');
        });

        return (string) ($match?->value ?? '');
    }

    private function columnLetter(int $index): string
    {
        $name = '';
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)).$name;
            $index = intdiv($index, 26);
        }

        return $name;
    }
}
