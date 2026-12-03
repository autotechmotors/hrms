<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Services\Employees\EmployeeLoginService;
use Illuminate\Console\Command;
use Throwable;

class GenerateEmployeeLoginsCommand extends Command
{
    protected $signature = 'employees:generate-logins
        {--force : Reset password even when one already exists}
        {--all : Include every employee (role-less get Employee role) — default on}
        {--only-with-role : Only employees that already have a role_id}
        {--dry-run : Show what would change without writing}';

    protected $description = 'Create or refresh Employee ID + password for every employee (all roles, GMS style)';

    public function handle(EmployeeLoginService $logins): int
    {
        $force = (bool) $this->option('force');
        $dry = (bool) $this->option('dry-run');
        $onlyWithRole = (bool) $this->option('only-with-role');
        $includeAll = ! $onlyWithRole;
        $fallbackRoleId = $logins->defaultEmployeeRoleId();
        $made = 0;
        $kept = 0;
        $failed = 0;
        $skipped = 0;

        $total = Employee::query()
            ->when($onlyWithRole, fn ($query) => $query->whereNotNull('role_id'))
            ->count();

        $this->info($dry
            ? "Dry run — checking {$total} employees…"
            : "Generating logins for {$total} employees…");

        if ($includeAll && ! $fallbackRoleId) {
            $this->error('Active Employee role is missing. Seed roles first.');

            return self::FAILURE;
        }

        Employee::query()
            ->with(['role', 'user'])
            ->when($onlyWithRole, fn ($query) => $query->whereNotNull('role_id'))
            ->orderBy('id')
            ->chunkById(100, function ($people) use ($logins, $force, $dry, $includeAll, $fallbackRoleId, &$made, &$kept, &$failed, &$skipped): void {
                foreach ($people as $employee) {
                    $code = (string) $employee->employee_code;

                    try {
                        if (! $employee->role_id && $includeAll && $fallbackRoleId && ! $dry) {
                            $employee->forceFill(['role_id' => $fallbackRoleId])->save();
                            $employee->unsetRelation('role');
                            $employee->load('role');
                        }

                        $hasRole = (bool) $employee->role?->is_active
                            || ($dry && $includeAll && ! $employee->role_id && $fallbackRoleId);

                        if (! $hasRole) {
                            $skipped++;
                            $this->line("skip  {$code} — no active role");

                            continue;
                        }

                        $needs = $force || blank($employee->generated_password) || ! $employee->user_id;
                        $plain = $logins->plainPassword($employee);

                        if (! $needs) {
                            $kept++;
                            $this->line("keep  {$code} — already has login");

                            continue;
                        }

                        if ($dry) {
                            $made++;
                            $roleName = $employee->role?->name ?? 'Employee';
                            $this->line("would {$code} [{$roleName}] → {$plain}");

                            continue;
                        }

                        $login = $logins->ensure(
                            $employee,
                            $force || blank($employee->generated_password),
                            null,
                            $includeAll ? $fallbackRoleId : null,
                        );

                        if (! $login) {
                            $skipped++;
                            $this->line("skip  {$code} — login not created");

                            continue;
                        }

                        $made++;
                        $this->line("ok    {$login['employee_id']} / {$login['password']}");
                    } catch (Throwable $exception) {
                        $failed++;
                        $this->error("fail  {$code} — ".$exception->getMessage());
                    }
                }
            });

        $this->newLine();
        $this->info("Done. Updated: {$made}. Kept: {$kept}. Skipped: {$skipped}. Failed: {$failed}.");

        if (! $dry && $made > 0) {
            $this->comment('Sign in with Employee ID + Password. Copy both from /employees.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
