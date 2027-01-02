<?php

namespace App\Http\Controllers;

use App\Services\Employees\ProfileSchedule;
use App\Support\Navigation;
use App\Support\PayAccess;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function more(Request $request): View
    {
        $user = $request->user();
        $user->loadMissing(['roles', 'employee.department', 'employee.role']);

        return view('account.more', [
            'groups' => Navigation::phoneBar($user)['more'],
            'employee' => $user->employee,
            'roleLabel' => $user->roles->pluck('name')->filter()->unique()->join(', ') ?: ($user->employee?->role?->name ?: 'Staff'),
            'unreadNotifications' => $user->unreadNotifications()->count(),
            'canViewProfile' => $user->hasAnyPermission(['profile.view', 'profile.edit', 'employees.view']),
            'canEditProfile' => $user->hasPermission('profile.edit'),
        ]);
    }

    public function edit(Request $request, ProfileSchedule $schedule): View
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission(['profile.view', 'profile.edit', 'employees.view']), 403);

        $user->loadMissing('roles');
        $employee = $user->employee()
            ->with([
                'department',
                'role',
                'employeeType',
                'employmentStatus',
                'manager',
                'documents',
                'bankAccounts' => fn ($query) => $query->orderByDesc('is_active')->orderByDesc('effective_from'),
                'activeBankAccount',
                'currentSalary',
                'currentRent',
            ])
            ->first();

        $canViewBank = $employee
            ? (PayAccess::canViewBank($user, $employee)
                || PayAccess::canAddBank($user, $employee)
                || PayAccess::canEditBank($user, $employee))
            : false;

        if ($employee && $canViewBank) {
            $employee->bankAccounts->each->makeVisible('account_number');
            $employee->activeBankAccount?->makeVisible('account_number');
        }

        $canViewDocuments = $employee && PayAccess::canViewDocuments($user, $employee);
        $canAddDocuments = $employee && PayAccess::canAddDocuments($user, $employee);
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = $request->filled('month')
            ? Carbon::createFromFormat('!Y-m', $request->input('month'))
            : today()->startOfMonth();

        return view('account.profile', [
            'schedule' => $employee ? $schedule->month($employee, $month) : null,
            'canEditDocuments' => $canViewDocuments && $canAddDocuments && $user->hasPermission('profile.edit'),
            'account' => $user,
            'employee' => $employee,
            'roleLabel' => $user->roles->pluck('name')->filter()->unique()->join(', ') ?: ($employee?->role?->name ?: 'Staff'),
            'canEditProfile' => $user->hasPermission('profile.edit'),
            'canViewDocuments' => $canViewDocuments,
            'canAddDocuments' => $canAddDocuments,
            'canDeleteDocuments' => $employee ? PayAccess::canDeleteDocuments($user, $employee) : false,
            'canViewBank' => $canViewBank,
            'canAddBank' => $employee ? PayAccess::canAddBank($user, $employee) : false,
            'canEditBank' => $employee ? PayAccess::canEditBank($user, $employee) : false,
            'activeBank' => $employee?->activeBankAccount,
        ]);
    }

    public function loginPassword(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission(['profile.view', 'profile.edit']), 403);
        $employee = $user->employee()->firstOrFail();
        $password = $employee->generated_password;
        // A later password reset may have invalidated the generated credential.
        abort_unless(filled($password) && password_verify($password, $user->password), 404);

        return response()->json(['password' => $password])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('profile.edit'), 403);

        $employee = $user->employee()->first();

        if (! $employee) {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:160'],
                'email' => ['required', 'email', 'max:160', Rule::unique('users', 'email')->ignore($user->id)],
            ]);
            $user->name = $data['name'];
            $user->email = $data['email'];
            $user->save();

            return redirect()->route('profile.edit')->with('success', 'Profile updated.');
        }

        // Self profile updates allow safe contact/address details only.
        // Employee ID, photo, password, role, department, and pay terms remain locked.
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:160', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'alternate_phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:20'],
        ]);

        $employee->update([
            'email' => $data['email'] ?? $employee->email,
            'phone' => $data['phone'] ?? null,
            'alternate_phone' => $data['alternate_phone'] ?? null,
            'address' => $data['address'] ?? null,
            'city' => $data['city'] ?? null,
            'state' => $data['state'] ?? null,
            'postal_code' => $data['postal_code'] ?? null,
        ]);

        if (filled($data['email'] ?? null)) {
            $user->email = $data['email'];
            $user->save();
        }

        return redirect()->route('profile.edit')->with('success', 'Profile updated.');
    }
}
