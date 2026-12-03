<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_id.required' => 'Enter your Employee ID.',
        ];
    }
}
