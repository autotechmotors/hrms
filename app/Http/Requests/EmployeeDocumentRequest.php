<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EmployeeDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $this->route('employee');

        return $user && $employee instanceof \App\Models\Employee
            && \App\Support\PayAccess::canKeepFiles($user, $employee);
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:160'],
            'document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:5120'],
        ];
    }
}
