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
        {--dry-run : Show what would change without writing}';

    protected $description = 'Create or refresh Employee ID + password for every employee (no role filter)';

    public function handle(EmployeeLoginService $logins): int
    {
        $force = (bool) $this->option('force');
        $dry = (bool) $this->option('dry-run');
        $made = 0;
        $kept = 0;
        $failed = 0;

        $total = Employee::query()->count();
        $this->info($dry
            ? "Dry run — checking {$total} employees…"
            : "Generating logins for {$total} employees…");

        Employee::query()
            ->with(['role', 'user'])
            ->orderBy('id')
            ->chunkById(100, function ($people) use ($logins, $force, $dry, &$made, &$kept, &$failed): void {
                foreach ($people as $employee) {
                    $code = (string) $employee->employee_code;

                    try {
                        $needs = $force || blank($employee->generated_password) || ! $employee->user_id;
                        $plain = $logins->plainPassword($employee);
                        $roleName = $employee->role?->name ?? 'no role';

                        if (! $needs) {
                            $kept++;
                            $this->line("keep  {$code} [{$roleName}] — already has login");

                            continue;
                        }

                        if ($dry) {
                            $made++;
                            $this->line("would {$code} [{$roleName}] → {$plain}");

                            continue;
                        }

                        $login = $logins->ensure(
                            $employee,
                            $force || blank($employee->generated_password),
                        );

                        if (! $login || blank($login['password'] ?? null)) {
                            $failed++;
                            $this->error("fail  {$code} — password not saved");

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
        $this->info("Done. Updated: {$made}. Kept: {$kept}. Failed: {$failed}.");

        if (! $dry && $made > 0) {
            $this->comment('Sign in with Employee ID + Password. Copy both from /employees.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
