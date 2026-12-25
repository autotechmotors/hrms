<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EmployeeBankAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $this->route('employee');

        return $user && $employee instanceof \App\Models\Employee
            && \App\Support\PayAccess::canKeepBank($user, $employee);
    }

    public function rules(): array
    {
        return [
            'beneficiary_name' => ['required', 'string', 'max:160'],
            'bank_name' => ['required', 'string', 'max:160'],
            'account_number' => ['required', 'string', 'min:6', 'max:30'],
            'ifsc' => ['required', 'string', 'size:11'],
            'branch_name' => ['nullable', 'string', 'max:160'],
            'effective_from' => ['required', 'date'],
        ];
    }
}
