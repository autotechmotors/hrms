<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\Role;
use App\Services\Employees\DepartmentAssignmentService;
use App\Services\Workspace;
use App\Support\BankName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class EmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        if ($this->isRentOnlyUpdate()) {
            return [
                'return_to' => ['nullable', 'string', 'max:2000'],
                'pay_changes' => ['sometimes', 'array'],
                'pay_changes.rent' => ['sometimes', 'string', 'max:1000'],
            ];
        }

        return [
            'employee_code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'login_password' => ['nullable', 'string', 'min:4', 'max:64'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'auto_assign_department' => ['sometimes', 'boolean'],
            'employee_type_id' => ['required', 'integer', 'exists:employee_types,id'],
            'employment_status_id' => ['required', 'integer', 'exists:employment_statuses,id'],
            'role_id' => ['nullable', 'integer', 'exists:roles,id'],
            'reporting_manager_id' => [
                $this->employeeNeedsParent() ? 'required' : 'nullable',
                'integer',
                'exists:employees,id',
            ],
            'first_name' => ['required', 'string', 'max:80'],
            'middle_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:30'],
            'alternate_phone' => ['nullable', 'string', 'max:30'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(['female', 'male', 'other'])],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'joining_date' => ['required', 'date'],
            'confirmation_date' => ['nullable', 'date', 'after_or_equal:joining_date'],
            'probation_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'notice_period_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'block_inactive_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'salary_type' => ['required', Rule::in(['hours', 'piece'])],
            'monthly_rent' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'rent_effective_month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'rent_note' => ['nullable', 'string', 'max:255'],
            'movement_reason' => ['nullable', 'string', 'max:255'],
            'movement_effective_date' => ['nullable', 'date'],
            'photograph' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_photo' => ['sometimes', 'boolean'],
            'field_values' => ['nullable', 'array'],
            'field_values.*' => ['nullable', 'string', 'max:1000'],
            'beneficiary_name' => ['nullable', 'string', 'max:160'],
            'bank_name' => ['nullable', 'string', 'max:160'],
            'account_number' => ['nullable', 'string', 'max:30'],
            'ifsc' => ['nullable', 'string', 'max:11'],
            'branch_name' => ['nullable', 'string', 'max:160'],
            'effective_from' => ['nullable', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        if ($this->isRentOnlyUpdate()) {
            return;
        }

        $validator->after(function (Validator $validator): void {
            $hasNumber = filled($this->input('account_number'));
            $hasIfsc = filled($this->input('ifsc'));
            if ($hasIfsc && ! $hasNumber) {
                $validator->errors()->add('account_number', 'Enter the account number for this IFSC code.');
            }
        });

        $validator->after(function (Validator $validator): void {
            if (filled($this->input('department_id'))) {
                return;
            }

            $existing = $this->route('employee');
            $companyId = $existing instanceof Employee
                ? (int) $existing->company_id
                : (int) ($this->input('company_id') ?: app(Workspace::class)->company($this->user())?->id ?: 0);

            if ($companyId <= 0) {
                $validator->errors()->add('department_id', 'Please select a department.');

                return;
            }

            $match = app(DepartmentAssignmentService::class)->resolveMatch($companyId, (string) $this->input('employee_code', ''));
            if (! $match['department_id']) {
                $validator->errors()->add('department_id', 'Select a department or enter an Employee ID matching an active assignment rule.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'employee_code.regex' => 'Employee ID may only contain letters, numbers, hyphens, and underscores.',
        ];
    }

    public function isRentOnlyUpdate(): bool
    {
        $employee = $this->route('employee');
        $user = $this->user();

        return $user !== null
            && $employee instanceof Employee
            && ! $user->hasPermission('employees.edit')
            && \App\Support\PayAccess::canEditRent($user, $employee);
    }

    private function employeeNeedsParent(): bool
    {
        if ($this->exists('role_id')) {
            $roleId = (int) $this->input('role_id');

            return $roleId > 0 && (bool) Role::query()->find($roleId)?->requiresReportingManager();
        }

        $employee = $this->route('employee');
        if (! $employee instanceof Employee) {
            return false;
        }

        return $employee->needsReportingManager();
    }
}
