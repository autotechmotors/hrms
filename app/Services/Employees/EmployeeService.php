<?php

namespace App\Services\Employees;

use App\Models\Company;
use App\Models\Department;
use App\Models\DeviceTerminalUser;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeCustomField;
use App\Models\EmployeeCustomFieldValue;
use App\Models\EmployeeType;
use App\Models\EmploymentEvent;
use App\Models\EmploymentStatus;
use App\Models\Role;
use App\Models\User;
use App\Services\AccessScope;
use App\Services\NumberSequenceService;
use App\Services\Workspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class EmployeeService
{
    public function __construct(
        private readonly NumberSequenceService $sequences,
        private readonly AccessScope $access,
        private readonly EmployeeLoginService $logins,
        private readonly DepartmentAssignmentService $departments,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor, ?UploadedFile $photo = null): Employee
    {
        return DB::transaction(function () use ($data, $actor, $photo): Employee {
            $requestedCompanyId = (int) ($data['company_id'] ?? 0);
            $company = $requestedCompanyId > 0 && $this->access->canAccessCompany($actor, $requestedCompanyId)
                ? Company::query()->find($requestedCompanyId)
                : null;
            $company ??= app(Workspace::class)->company($actor);
            if (! $company) {
                throw ValidationException::withMessages(['department_id' => 'No company is available for this account.']);
            }
            $data['company_id'] = $company->id;
            $loginPassword = trim((string) ($data['login_password'] ?? ''));
            unset($data['login_password']);
            if (blank($data['employee_code'] ?? null)) {
                $data['employee_code'] = $this->sequences->nextEmployeeCode($company);
            } else {
                $data['employee_code'] = $this->departments->normalizeCode((string) $data['employee_code']);
            }
            $preferAuto = (bool) ($data['auto_assign_department'] ?? false);
            unset($data['auto_assign_department']);
            $submittedDeptId = filled($data['department_id'] ?? null) ? (int) $data['department_id'] : null;
            $deptResolution = $this->departments->resolveForEmployeeSave(
                $company->id,
                $data['employee_code'],
                $submittedDeptId,
                true,
                null,
                $preferAuto,
            );
            $data['department_id'] = $deptResolution['department_id'];
            $data['department_manually_assigned'] = $deptResolution['department_manually_assigned'];

            $this->assertPlacement($actor, $data, null);
            $data = $this->nullBlanks($data);

            $bank = $this->pullBank($data);
            $employee = Employee::query()->create($data);
            $this->syncCustomFields($employee, $data['field_values'] ?? []);
            $this->syncBank($employee, $bank, $actor);

            if ($photo) {
                $this->storePhoto($employee, $photo);
            }

            $this->syncStaffFromRole($employee->fresh(), $actor, $loginPassword !== '' ? $loginPassword : null);

            return $employee->fresh(['role', 'user.roles']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Employee $employee, array $data, User $actor, ?UploadedFile $photo = null): Employee
    {
        return DB::transaction(function () use ($employee, $data, $actor, $photo): Employee {
            $data['company_id'] = $employee->company_id;
            $loginPassword = trim((string) ($data['login_password'] ?? ''));
            unset($data['login_password']);
            $oldCode = (string) $employee->employee_code;
            if (blank($data['employee_code'] ?? null)) {
                unset($data['employee_code']);
                $effectiveCode = $oldCode;
            } else {
                $data['employee_code'] = $this->departments->normalizeCode((string) $data['employee_code']);
                $effectiveCode = $data['employee_code'];
            }
            $codeChanged = strcasecmp($oldCode, $effectiveCode) !== 0;
            $preferAuto = (bool) ($data['auto_assign_department'] ?? false);
            unset($data['auto_assign_department']);
            $submittedDeptId = filled($data['department_id'] ?? null) ? (int) $data['department_id'] : null;
            $deptResolution = $this->departments->resolveForEmployeeSave(
                $employee->company_id,
                $effectiveCode,
                $submittedDeptId,
                $codeChanged,
                $employee,
                $preferAuto,
            );
            $data['department_id'] = $deptResolution['department_id'];
            $data['department_manually_assigned'] = $deptResolution['department_manually_assigned'];
            if ($deptResolution['auto_assigned'] && (int) $employee->department_id !== (int) $data['department_id'] && blank($data['movement_reason'] ?? null)) {
                $data['movement_reason'] = 'Auto-assigned from Employee ID ('.$effectiveCode.')';
            }

            $this->assertPlacement($actor, $data, $employee);
            $data = $this->nullBlanks($data);
            $fieldValues = $data['field_values'] ?? [];

            $placementChanged = $this->placementChanged($employee, $data);
            $statusChanged = (int) $employee->employment_status_id !== (int) $data['employment_status_id'];

            if (($placementChanged || $statusChanged) && blank($data['movement_reason'] ?? null)) {
                throw ValidationException::withMessages([
                    'movement_reason' => 'A reason is required when department, manager, or status changes.',
                ]);
            }

            if ($placementChanged || $statusChanged) {
                EmploymentEvent::query()->create([
                    'employee_id' => $employee->id,
                    'event_type' => $placementChanged ? 'transfer' : 'status_change',
                    'effective_date' => $data['movement_effective_date'] ?? now()->toDateString(),
                    'reason' => $data['movement_reason'],
                    'from_department_id' => $employee->department_id,
                    'to_department_id' => $data['department_id'],
                    'from_manager_id' => $employee->reporting_manager_id,
                    'to_manager_id' => $data['reporting_manager_id'] ?? null,
                    'created_by' => $actor->id,
                ]);
            }

            $bank = $this->pullBank($data);
            unset($data['field_values'], $data['movement_reason'], $data['movement_effective_date']);
            $employee->update($data);
            $this->syncCustomFields($employee, $fieldValues);
            $this->syncBank($employee, $bank, $actor);

            if ($photo) {
                $this->storePhoto($employee, $photo);
            } elseif (request()->boolean('remove_photo') && $employee->photograph_path) {
                Storage::disk('local')->delete($employee->photograph_path);
                $employee->update(['photograph_path' => null]);
            }

            $fresh = $employee->fresh();
            if ($fresh && $oldCode !== (string) $fresh->employee_code) {
                DeviceTerminalUser::query()
                    ->where('employee_id', $fresh->id)
                    ->where('user_id', $oldCode)
                    ->update(['user_id' => $fresh->employee_code]);
            }

            $this->syncStaffFromRole($fresh, $actor, $loginPassword !== '' ? $loginPassword : null);

            return $employee->fresh(['role', 'user.roles']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function pullBank(array &$data): ?array
    {
        $keys = ['beneficiary_name', 'bank_name', 'account_number', 'ifsc', 'branch_name', 'effective_from'];
        $bank = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                $bank[$key] = $data[$key];
                unset($data[$key]);
            }
        }

        if (blank($bank['account_number'] ?? null) || blank($bank['bank_name'] ?? null) || blank($bank['ifsc'] ?? null) || blank($bank['beneficiary_name'] ?? null)) {
            return null;
        }

        $number = preg_replace('/\s+/', '', (string) $bank['account_number']) ?? '';
        $bank['account_number'] = $number;
        $bank['account_last4'] = substr($number, -4);
        $bank['ifsc'] = strtoupper((string) $bank['ifsc']);
        $bank['effective_from'] = $bank['effective_from'] ?: now()->toDateString();

        return $bank;
    }

    /**
     * @param  array<string, mixed>  $bank
     */
    private function syncBank(Employee $employee, ?array $bank, User $actor): void
    {
        if ($bank === null) {
            return;
        }

        $current = $employee->activeBankAccount()->first();
        $same = $current
            && (string) $current->account_number === (string) $bank['account_number']
            && strtoupper((string) $current->ifsc) === (string) $bank['ifsc']
            && (string) $current->bank_name === (string) $bank['bank_name']
            && (string) $current->beneficiary_name === (string) $bank['beneficiary_name']
            && (string) ($current->branch_name ?? '') === (string) ($bank['branch_name'] ?? '');

        if ($same) {
            return;
        }

        EmployeeBankAccount::query()
            ->where('employee_id', $employee->id)
            ->where('is_active', true)
            ->update(['is_active' => false]);

        EmployeeBankAccount::query()->create([
            'employee_id' => $employee->id,
            'beneficiary_name' => $bank['beneficiary_name'],
            'bank_name' => $bank['bank_name'],
            'account_number' => $bank['account_number'],
            'account_last4' => $bank['account_last4'],
            'ifsc' => $bank['ifsc'],
            'branch_name' => $bank['branch_name'] ?? null,
            'effective_from' => $bank['effective_from'],
            'is_active' => true,
            'created_by' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertPlacement(User $actor, array &$data, ?Employee $employee): void
    {
        $companyId = (int) $data['company_id'];

        if (! $this->access->canAccessCompany($actor, $companyId)) {
            throw ValidationException::withMessages(['company_id' => 'You cannot use this company.']);
        }

        $department = Department::query()->find($data['department_id'] ?? null);
        $type = EmployeeType::query()->find($data['employee_type_id'] ?? null);
        $status = EmploymentStatus::query()->find($data['employment_status_id'] ?? null);

        if (! $department || (int) $department->company_id !== $companyId) {
            throw ValidationException::withMessages(['department_id' => 'Select a department from the chosen company.']);
        }
        if (! $type || (int) $type->company_id !== $companyId) {
            throw ValidationException::withMessages(['employee_type_id' => 'Select a category from the chosen company.']);
        }
        if (! $status || (int) $status->company_id !== $companyId) {
            throw ValidationException::withMessages(['employment_status_id' => 'Select a status from the chosen company.']);
        }

        if (! empty($data['reporting_manager_id'])) {
            $manager = Employee::query()->find($data['reporting_manager_id']);
            if (! $manager || (int) $manager->company_id !== $companyId) {
                throw ValidationException::withMessages(['reporting_manager_id' => 'Select a manager from the same company.']);
            }
            if ($employee && $this->createsManagerCycle($employee, $manager)) {
                throw ValidationException::withMessages(['reporting_manager_id' => 'That manager would create a reporting cycle.']);
            }

            $hasCatalog = Employee::query()
                ->where('company_id', $companyId)
                ->parentCandidates()
                ->exists();
            $keepingCurrent = $employee && (int) $employee->reporting_manager_id === (int) $manager->id;
            if ($hasCatalog && ! $keepingCurrent && ! $manager->isParentCandidate()) {
                throw ValidationException::withMessages(['reporting_manager_id' => 'Select someone whose role can have children, or who already has people under them.']);
            }
        }

        $roleId = (int) ($data['role_id'] ?? 0);
        $role = $roleId > 0 ? Role::query()->find($roleId) : null;
        $keepingRole = $employee && $roleId > 0 && (int) $employee->role_id === $roleId;
        if ($roleId > 0 && (! $role || (! $role->is_active && ! $keepingRole))) {
            throw ValidationException::withMessages(['role_id' => 'Select an active role.']);
        }
        if ($role?->slug === 'super-admin' && ! $actor->isSuperAdmin()) {
            throw ValidationException::withMessages(['role_id' => 'Only a Super Admin can assign the Super Admin role.']);
        }

        $employee?->loadMissing('user.roles');
        if ($employee?->user?->isSuperAdmin() && $role?->slug !== 'super-admin') {
            if (! $actor->isSuperAdmin()) {
                throw ValidationException::withMessages(['role_id' => 'Only a Super Admin can remove the Super Admin role.']);
            }

            $remaining = User::query()
                ->whereKeyNot($employee->user->id)
                ->where('is_active', true)
                ->whereHas('roles', fn ($query) => $query->where('slug', 'super-admin'))
                ->exists();
            if (! $remaining) {
                throw ValidationException::withMessages(['role_id' => 'The last active Super Admin must keep that role.']);
            }
        }

        $roleSubmitted = array_key_exists('role_id', $data);
        $needsParent = $role?->requiresReportingManager();
        if (! $roleSubmitted && $employee) {
            $needsParent = $employee->needsReportingManager();
        }
        if ($needsParent && empty($data['reporting_manager_id'])) {
            throw ValidationException::withMessages(['reporting_manager_id' => 'This employee’s role requires a parent / reporting manager.']);
        }

        $actor->loadMissing('scopes');
        $companyScopes = $actor->scopes->where('scope_type', 'company');
        $departmentScopes = $actor->scopes->where('scope_type', 'department');

        if (! $actor->isSuperAdmin() && $departmentScopes->isNotEmpty() && $companyScopes->isEmpty()) {
            if (! $departmentScopes->pluck('scope_id')->contains((int) $department->id)) {
                throw ValidationException::withMessages(['department_id' => 'You cannot assign this department.']);
            }
        }

        if (! empty($data['email'])) {
            $exists = Employee::query()
                ->where('company_id', $companyId)
                ->where('email', $data['email'])
                ->when($employee, fn ($query) => $query->whereKeyNot($employee->id))
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages(['email' => 'Another employee in this company already uses this email.']);
            }
        }

        if (! empty($data['employee_code'])) {
            $normalizedCode = strtolower(trim((string) $data['employee_code']));
            $exists = Employee::query()
                ->where('company_id', $companyId)
                ->whereRaw('LOWER(employee_code) = ?', [$normalizedCode])
                ->when($employee, fn ($query) => $query->whereKeyNot($employee->id))
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages(['employee_code' => 'This Employee ID is already assigned to another employee.']);
            }
        }
    }

    private function createsManagerCycle(Employee $employee, Employee $manager): bool
    {
        $cursor = $manager;
        $guard = 0;

        while ($cursor && $guard < 50) {
            if ((int) $cursor->id === (int) $employee->id) {
                return true;
            }
            $cursor = $cursor->reporting_manager_id
                ? Employee::query()->find($cursor->reporting_manager_id)
                : null;
            $guard++;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function placementChanged(Employee $employee, array $data): bool
    {
        return (int) $employee->department_id !== (int) $data['department_id']
            || (int) ($employee->reporting_manager_id ?? 0) !== (int) ($data['reporting_manager_id'] ?? 0);
    }

    /**
     * @param  array<string|int, mixed>  $values
     */
    private function syncCustomFields(Employee $employee, array $values): void
    {
        $fields = EmployeeCustomField::query()
            ->where('company_id', $employee->company_id)
            ->where('is_active', true)
            ->get();

        $errors = [];

        foreach ($fields as $field) {
            $value = $values[$field->id] ?? null;
            $value = is_string($value) ? trim($value) : $value;

            if ($field->is_required && ($value === null || $value === '')) {
                $errors['field_values.'.$field->id] = $field->name.' is required.';

                continue;
            }

            if ($field->field_type === 'select' && $value !== null && $value !== '' && ! in_array($value, $field->options ?? [], true)) {
                $errors['field_values.'.$field->id] = $field->name.' has an invalid option.';

                continue;
            }

            EmployeeCustomFieldValue::query()->updateOrCreate(
                ['employee_id' => $employee->id, 'employee_custom_field_id' => $field->id],
                ['value' => $value === '' ? null : $value],
            );
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function storePhoto(Employee $employee, UploadedFile $photo): void
    {
        if ($employee->photograph_path) {
            Storage::disk('local')->delete($employee->photograph_path);
        }

        $path = $photo->store('employee-photos/'.$employee->id, 'local');
        $employee->update(['photograph_path' => $path]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function nullBlanks(array $data): array
    {
        foreach (['email', 'phone', 'alternate_phone', 'address', 'city', 'state', 'postal_code', 'middle_name', 'role_id', 'reporting_manager_id', 'confirmation_date', 'date_of_birth', 'probation_days', 'notice_period_days', 'block_inactive_days'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] === '') {
                $data[$key] = null;
            }
        }

        return $data;
    }

    private function syncStaffFromRole(Employee $employee, User $actor, ?string $explicitPassword = null): void
    {
        $this->logins->ensure($employee, false, $actor, null, $explicitPassword);
    }
}
