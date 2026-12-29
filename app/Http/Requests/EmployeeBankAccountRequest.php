<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Support\BankName;
use App\Support\PayAccess;
use Illuminate\Foundation\Http\FormRequest;

class EmployeeBankAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $this->route('employee');

        return $user && $employee instanceof Employee
            && PayAccess::canKeepBank($user, $employee);
    }

    protected function prepareForValidation(): void
    {
        $ifsc = strtoupper(preg_replace('/\s+/', '', (string) $this->input('ifsc', '')) ?? '');
        $name = is_string($this->input('bank_name')) ? $this->input('bank_name') : null;
        if ($ifsc === '' && ! BankName::ifscOptional($name)) {
            return;
        }

        $employee = $this->route('employee');
        $this->merge([
            'ifsc' => $ifsc,
            'bank_name' => BankName::toStore($this->input('bank_name'), $ifsc),
            'beneficiary_name' => filled($this->input('beneficiary_name'))
                ? $this->input('beneficiary_name')
                : ($employee instanceof Employee ? $employee->full_name : null),
        ]);
    }

    public function rules(): array
    {
        return [
            'beneficiary_name' => ['required', 'string', 'max:160'],
            'bank_name' => ['required', 'string', 'max:160'],
            'account_number' => ['required', 'string', 'min:6', 'max:30'],
            'ifsc' => [
                is_string($this->input('bank_name')) && BankName::ifscOptional($this->input('bank_name')) ? 'nullable' : 'required',
                'string',
                'size:11',
            ],
            'branch_name' => ['nullable', 'string', 'max:160'],
            'effective_from' => ['required', 'date'],
        ];
    }
}
