<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\Role;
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
    public function ensure(Employee $employee, bool $resetPassword = false, ?User $actor = null, ?int $fallbackRoleId = null): ?array
    {
        $employee->loadMissing(['role', 'user']);

        if (! $employee->role_id && $fallbackRoleId) {
            $employee->forceFill(['role_id' => $fallbackRoleId])->save();
            $employee->unsetRelation('role');
            $employee->load('role');
        }

        $role = $employee->role;

        if (! $role || ! $role->is_active) {
            return null;
        }

        return DB::transaction(function () use ($employee, $role, $resetPassword, $actor): array {
            $employee->refresh();
            $user = $employee->user;
            $email = $this->loginEmail($employee);

            if (! $user) {
                $user = $this->claimOrCreateUser($employee, $email, $resetPassword);
                $employee->forceFill(['user_id' => $user->id])->save();
                $employee->setRelation('user', $user);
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

    public function defaultEmployeeRoleId(): ?int
    {
        return Role::query()->where('slug', 'employee')->where('is_active', true)->value('id');
    }

    private function claimOrCreateUser(Employee $employee, string $email, bool &$resetPassword): User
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
            $user = User::query()->create([
                'name' => $employee->full_name,
                'email' => $email,
                'password' => $this->plainPassword($employee),
                'is_active' => true,
            ]);
            $resetPassword = true;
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
