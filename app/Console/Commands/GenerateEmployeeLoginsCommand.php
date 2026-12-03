<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Role;
use App\Services\Employees\EmployeeLoginService;
use Illuminate\Console\Command;

class GenerateEmployeeLoginsCommand extends Command
{
    protected $signature = 'employees:generate-logins
        {--force : Reset password even when one already exists}
        {--all : Also cover employees without a role (assign Employee role)}
        {--dry-run : Show what would change without writing}';

    protected $description = 'Create or refresh Employee ID + password logins (GMS style: first name + last digits)';

    public function handle(EmployeeLoginService $logins): int
    {
        $force = (bool) $this->option('force');
        $all = (bool) $this->option('all');
        $dry = (bool) $this->option('dry-run');
        $made = 0;
        $skipped = 0;
        $employeeRoleId = Role::query()->where('slug', 'employee')->where('is_active', true)->value('id');

        $this->info($dry ? 'Dry run — no passwords will be saved.' : 'Generating employee logins…');

        Employee::query()
            ->with(['role', 'user'])
            ->when(! $all, fn ($query) => $query->whereNotNull('role_id'))
            ->orderBy('id')
            ->chunkById(100, function ($people) use ($logins, $force, $all, $dry, $employeeRoleId, &$made, &$skipped): void {
                foreach ($people as $employee) {
                    if (! $employee->role_id && $all && $employeeRoleId) {
                        if (! $dry) {
                            $employee->forceFill(['role_id' => $employeeRoleId])->save();
                            $employee->unsetRelation('role');
                            $employee->load('role');
                        }
                    }

                    if (! $employee->role?->is_active && ! ($dry && $all && ! $employee->role_id && $employeeRoleId)) {
                        $skipped++;
                        $this->line('skip  '.$employee->employee_code.' — inactive / missing role');

                        continue;
                    }

                    $plain = $logins->plainPassword($employee);
                    $needs = $force || blank($employee->generated_password) || ! $employee->user_id;

                    if (! $needs) {
                        $skipped++;
                        $this->line('keep  '.$employee->employee_code.' — already has login');

                        continue;
                    }

                    if ($dry) {
                        $made++;
                        $this->line('would '.$employee->employee_code.' → '.$plain);

                        continue;
                    }

                    $login = $logins->ensure($employee, $force || blank($employee->generated_password));
                    if (! $login) {
                        $skipped++;
                        $this->line('skip  '.$employee->employee_code);

                        continue;
                    }

                    $made++;
                    $this->line('ok    '.$login['employee_id'].' / '.$login['password']);
                }
            });

        $this->newLine();
        $this->info("Done. Updated: {$made}. Skipped: {$skipped}.");
        if (! $dry) {
            $this->comment('Sign in with Employee ID + Password. Copy both from /employees.');
        }

        return self::SUCCESS;
    }
}
