<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EmployeeDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($this->routeIs('profile.documents.update')) {
            $employee = $user?->employee;

            return $employee && $user->hasPermission('profile.edit')
                && (int) $employee->id === (int) $this->route('document')->employee_id
                && \App\Support\PayAccess::canViewDocuments($user, $employee)
                && \App\Support\PayAccess::canAddDocuments($user, $employee);
        }
        $employee = $this->route('employee');

        return $user && $employee instanceof \App\Models\Employee
            && \App\Support\PayAccess::canKeepFiles($user, $employee);
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:160'],
            'document' => [$this->routeIs('profile.documents.update') ? 'nullable' : 'required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:5120'],
        ];
    }
}
