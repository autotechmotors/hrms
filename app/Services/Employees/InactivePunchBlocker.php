<?php

namespace App\Services\Employees;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\CompanySetting;
use App\Models\Employee;
use App\Services\Devices\FaceAccess;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class InactivePunchBlocker
{
    /**
     * @return list<string>
     */
    public const PROTECTED_ROLES = ['super-admin', 'hr-admin'];

    /** @var array<int, Carbon>|null */
    private ?array $activity = null;

    public function apply(?int $companyId = null): int
    {
        $query = CompanySetting::query()->where('block_inactive_enabled', true);
        if ($companyId) {
            $query->where('company_id', $companyId);
        }

        $blocked = 0;
        $query->get()->each(function (CompanySetting $setting) use (&$blocked): void {
            $this->candidates($setting)->each(function (Employee $employee) use ($setting, &$blocked): void {
                // Terminal writes can take time. Do not overwrite a reopen or
                // attendance received after the batch was first read.
                $limit = max(1, (int) ($employee->block_inactive_days ?? $setting->block_inactive_days));
                $start = today()->subDays($limit - 1);
                $tomorrow = today()->addDay();
                $changed = Employee::query()
                    ->whereKey($employee->id)
                    ->where('in_suspended', false)
                    ->where('in_opened_at', $employee->in_opened_at)
                    ->whereDoesntHave('punches', fn ($query) => $query
                        ->where('punched_at', '>=', $start)
                        ->where('punched_at', '<', $tomorrow))
                    ->whereNotExists(AttendanceDay::query()
                        ->selectRaw('1')
                        ->whereColumn('employee_id', 'employees.id')
                        ->where('work_date', '>=', $start->toDateString())
                        ->where('work_date', '<', $tomorrow->toDateString())
                        ->where(fn ($query) => $query->whereNotNull('punch_in')->orWhereNotNull('punch_out')))
                    ->update(['in_suspended' => true, 'in_opened_at' => null]);
                if (! $changed) {
                    return;
                }
                app(FaceAccess::class)->syncIn($employee->refresh());
                $blocked++;
            });
        });

        return $blocked;
    }

    /**
     * People an admin opened by hand, who are still inside the saved day count.
     * Punches from before that open do not count.
     *
     * @param  Collection<int, Employee>  $employees
     * @return list<int>
     */
    public function heldOpenIds(Collection $employees): array
    {
        $employees = $employees
            ->filter(fn (Employee $employee) => $employee->in_opened_at !== null)
            ->values();
        if ($employees->isEmpty()) {
            return [];
        }

        $this->rememberActivity($employees);
        $limits = $this->limitsFor($employees);

        return $employees
            ->filter(fn (Employee $employee) => $this->idleDays($employee) < $limits[$employee->id])
            ->map(fn (Employee $employee) => (int) $employee->id)
            ->all();
    }

    /**
     * @return Collection<int, Employee>
     */
    public function candidates(CompanySetting $setting): Collection
    {
        $companyDays = max(1, (int) $setting->block_inactive_days);

        $employees = Employee::query()
            ->with(['role', 'department', 'user.roles', 'employmentStatus'])
            ->where('company_id', $setting->company_id)
            ->where('in_suspended', false)
            ->whereHas('employmentStatus', fn ($query) => $query->where('is_exit', false))
            ->orderBy('first_name')
            ->get();

        $this->rememberActivity($employees);

        return $employees
            ->filter(function (Employee $employee) use ($companyDays): bool {
                $limit = $employee->block_inactive_days !== null
                    ? max(1, (int) $employee->block_inactive_days)
                    : $companyDays;

                return ! $this->isProtected($employee)
                    && $this->idleDays($employee) >= $limit;
            })
            ->values();
    }

    public function idleDays(Employee $employee): int
    {
        // A punch on any of the last N calendar dates, including today, protects IN.
        $anchor = $this->lastPunchAt($employee)->startOfDay();
        if ($employee->in_opened_at) {
            // Preserve the full grace period after a manual reopen, even with a
            // same-day punch. A later punch extends protection in the usual way.
            $anchor = $anchor->max($employee->in_opened_at->copy()->startOfDay()->addDay());
        }

        return max(0, (int) $anchor->diffInDays(today(), false));
    }

    public function lastPunchAt(Employee $employee): Carbon
    {
        if (isset($this->activity[$employee->id])) {
            return $this->activity[$employee->id]->copy();
        }

        $punch = AttendancePunch::query()
            ->where('employee_id', $employee->id)
            ->where('punched_at', '<', today()->addDay())
            ->max('punched_at');

        $day = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->where('work_date', '<', today()->addDay()->toDateString())
            ->where(fn ($query) => $query->whereNotNull('punch_in')->orWhereNotNull('punch_out'))
            ->max('work_date');

        return $this->resolveMark($punch, $day, $employee);
    }

    private function rememberActivity(Collection $employees): void
    {
        $this->activity = [];
        $ids = $employees->modelKeys();
        if ($ids === []) {
            return;
        }

        $punches = AttendancePunch::query()
            ->whereIn('employee_id', $ids)
            ->where('punched_at', '<', today()->addDay())
            ->selectRaw('employee_id, MAX(punched_at) as punched_at')
            ->groupBy('employee_id')
            ->pluck('punched_at', 'employee_id');

        $days = AttendanceDay::query()
            ->whereIn('employee_id', $ids)
            ->where(fn ($query) => $query->whereNotNull('punch_in')->orWhereNotNull('punch_out'))
            ->where('work_date', '<', today()->addDay()->toDateString())
            ->selectRaw('employee_id, MAX(work_date) as work_date')
            ->groupBy('employee_id')
            ->pluck('work_date', 'employee_id');

        foreach ($employees as $employee) {
            $this->activity[$employee->id] = $this->resolveMark(
                $punches[$employee->id] ?? null,
                $days[$employee->id] ?? null,
                $employee,
            );
        }
    }

    private function resolveMark(mixed $punch, mixed $day, Employee $employee): Carbon
    {
        $latest = $punch ? Carbon::parse($punch) : null;
        if ($day) {
            $manual = Carbon::parse($day)->endOfDay();
            $latest = $latest ? $latest->max($manual) : $manual;
        }
        if ($employee->in_opened_at) {
            return $latest ? $latest->max($employee->in_opened_at) : $employee->in_opened_at->copy();
        }

        return $latest ?? Carbon::parse($employee->joining_date ?? $employee->created_at)->startOfDay();
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, int>
     */
    private function limitsFor(Collection $employees): array
    {
        $settings = CompanySetting::query()
            ->whereIn('company_id', $employees->pluck('company_id')->unique()->filter())
            ->get()
            ->keyBy('company_id');
        $limits = [];
        foreach ($employees as $employee) {
            $setting = $settings->get($employee->company_id);
            if ($setting && ! $setting->block_inactive_enabled) {
                $limits[$employee->id] = PHP_INT_MAX;

                continue;
            }
            $companyDays = max(1, (int) ($setting->block_inactive_days ?? 7));
            $limits[$employee->id] = $employee->block_inactive_days !== null
                ? max(1, (int) $employee->block_inactive_days)
                : $companyDays;
        }

        return $limits;
    }

    public function isProtected(Employee $employee): bool
    {
        $employee->loadMissing(['role', 'user.roles']);

        $slugs = collect([$employee->role?->slug])
            ->merge($employee->user?->roles->pluck('slug') ?? [])
            ->filter()
            ->unique();

        return $slugs->intersect(self::PROTECTED_ROLES)->isNotEmpty();
    }
}
