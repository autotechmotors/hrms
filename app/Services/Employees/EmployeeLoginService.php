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
     *
     * @return array{employee_id: string, password: string}|null
     */
    public function ensure(Employee $employee, bool $resetPassword = false, ?User $actor = null): ?array
    {
        $employee->loadMissing(['role', 'user']);
        $role = $employee->role;

        if (! $role || ! $role->is_active) {
            if ($employee->user && ! $employee->user->isSuperAdmin()) {
                $employee->user->roles()->detach();
            }

            return null;
        }

        return DB::transaction(function () use ($employee, $role, $resetPassword, $actor): array {
            $employee->refresh();
            $user = $employee->user;
            $email = $this->loginEmail($employee);

            if (! $user) {
                $user = User::query()->where('email', $email)->first();
                if ($user && $user->employee && (int) $user->employee->id !== (int) $employee->id) {
                    throw ValidationException::withMessages([
                        'email' => 'That email already belongs to another employee login.',
                    ]);
                }
                if (! $user) {
                    $user = User::query()->create([
                        'name' => $employee->full_name,
                        'email' => $email,
                        'password' => $this->plainPassword($employee),
                        'is_active' => true,
                    ]);
                    $resetPassword = true;
                }
                $employee->forceFill(['user_id' => $user->id])->save();
            }

            if ($user->isSuperAdmin() && $role->slug !== 'super-admin' && $actor && ! $actor->isSuperAdmin()) {
                throw ValidationException::withMessages(['role_id' => 'Only a Super Admin can remove the Super Admin role.']);
            }

            $plain = $employee->generated_password;
            if ($resetPassword || blank($plain)) {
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
                if (blank($employee->getRawOriginal('generated_password'))) {
                    $employee->forceFill(['generated_password' => $plain])->save();
                }
            }

            if ($user->email !== $email && filled($employee->email)) {
                $taken = User::query()->where('email', $email)->whereKeyNot($user->id)->exists();
                if (! $taken) {
                    $user->forceFill(['email' => $email])->save();
                }
            }

            $user->roles()->sync([$role->id]);
            $user->unsetRelation('roles');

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

        return strtolower(trim((string) $employee->employee_code)).'@employees.local';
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
}
