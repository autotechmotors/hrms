<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use App\Models\UserScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeLoginService
{
    /**
     * Ensure the employee has a User login and a GMS-style generated password.
     * No role is required — every employee can get ID + password.
     *
     * @return array{employee_id: string, password: string}
     */
    public function ensure(Employee $employee, bool $resetPassword = false, ?User $actor = null, ?int $fallbackRoleId = null, ?string $explicitPassword = null): array
    {
        $employee->loadMissing(['role', 'user']);

        // Optional only: if caller passes a fallback and person has no role, attach it.
        if (! $employee->role_id && $fallbackRoleId) {
            $employee->forceFill(['role_id' => $fallbackRoleId])->save();
            $employee->unsetRelation('role');
            $employee->load('role');
        }

        $role = $employee->role;
        $explicitPassword = is_string($explicitPassword) ? trim($explicitPassword) : null;
        if ($explicitPassword === '') {
            $explicitPassword = null;
        }

        return DB::transaction(function () use ($employee, $role, $resetPassword, $actor, $explicitPassword): array {
            $employee->refresh();
            $user = $employee->user;
            $email = $this->loginEmail($employee);

            if (! $user) {
                $user = $this->claimOrCreateUser($employee, $email, $resetPassword, $explicitPassword);
                $employee->forceFill(['user_id' => $user->id])->save();
                $employee->setRelation('user', $user);
            }

            if ($user->isSuperAdmin() && $role && $role->slug !== 'super-admin' && $actor && ! $actor->isSuperAdmin()) {
                throw ValidationException::withMessages(['role_id' => 'Only a Super Admin can remove the Super Admin role.']);
            }

            $plain = $employee->generated_password;
            if ($explicitPassword !== null) {
                $user->forceFill([
                    'name' => $employee->full_name,
                    'password' => $explicitPassword,
                    'is_active' => true,
                ])->save();
                $employee->forceFill(['generated_password' => $explicitPassword])->save();
            } elseif ($resetPassword || blank($plain)) {
                $plain = $this->plainPassword($employee);
                $user->forceFill([
                    'name' => $employee->full_name,
                    'password' => $plain,
                    'is_active' => true,
                ])->save();
                $employee->forceFill(['generated_password' => $plain])->save();
            } else {
                $user->forceFill([
                    'name' => $employee->full_name,
                    'is_active' => true,
                ])->save();
            }

            $shouldSyncSyntheticEmail = blank($employee->email) && str_ends_with(strtolower((string) $user->email), '@employees.local');
            if (($user->email !== $email && filled($employee->email)) || ($shouldSyncSyntheticEmail && $user->email !== $email)) {
                $taken = User::query()->where('email', $email)->whereKeyNot($user->id)->exists();
                if (! $taken) {
                    $user->forceFill(['email' => $email])->save();
                }
            }

            if ($role) {
                $user->roles()->sync([$role->id]);
                $user->unsetRelation('roles');
            }

            UserScope::query()->updateOrCreate([
                'user_id' => $user->id,
                'scope_type' => 'company',
                'scope_id' => $employee->company_id,
            ]);

            return [
                'employee_id' => (string) $employee->employee_code,
                'password' => (string) $employee->fresh()->generated_password,
            ];
        });
    }

    public function plainPassword(Employee $employee): string
    {
        return Employee::generatePlainPassword($employee->full_name, (string) $employee->employee_code);
    }

    public function loginEmail(Employee $employee): string
    {
        if (filled($employee->email)) {
            return strtolower(trim((string) $employee->email));
        }

        return $this->localEmail($employee);
    }

    public function findUserByEmployeeId(string $employeeId): ?User
    {
        $code = trim($employeeId);
        if ($code === '') {
            return null;
        }

        $employee = Employee::query()
            ->with('user.roles')
            ->whereRaw('LOWER(employee_code) = ?', [strtolower($code)])
            ->first();

        return $employee?->user;
    }

    private function claimOrCreateUser(Employee $employee, string $email, bool &$resetPassword, ?string $explicitPassword = null): User
    {
        $user = User::query()->where('email', $email)->first();

        if ($user) {
            $linked = Employee::query()->where('user_id', $user->id)->whereKeyNot($employee->id)->exists();
            if ($linked) {
                $email = $this->localEmail($employee);
                $user = User::query()->where('email', $email)->first();
            }
        }

        if ($user) {
            $linked = Employee::query()->where('user_id', $user->id)->whereKeyNot($employee->id)->exists();
            if ($linked) {
                $email = $this->uniqueLocalEmail($employee);
                $user = null;
            }
        }

        if (! $user) {
            $initial = $explicitPassword ?? ($employee->generated_password ?: $this->plainPassword($employee));
            $user = User::query()->create([
                'name' => $employee->full_name,
                'email' => $email,
                'password' => $initial,
                'is_active' => true,
            ]);
            if ($explicitPassword === null && blank($employee->generated_password)) {
                $resetPassword = true;
            }
        }

        return $user;
    }

    private function localEmail(Employee $employee): string
    {
        return strtolower(trim((string) $employee->employee_code)).'@employees.local';
    }

    private function uniqueLocalEmail(Employee $employee): string
    {
        $base = $this->localEmail($employee);
        if (! User::query()->where('email', $base)->exists()) {
            return $base;
        }

        return strtolower(trim((string) $employee->employee_code)).'.'.$employee->id.'@employees.local';
    }
}
