<?php

namespace App\Services\Devices;

use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\User;
use App\Services\GatePass\OutDoorAuthorizationService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class OutLockPause
{
    public function __construct(private readonly OutDoorAuthorizationService $doors) {}

    public function companyPaused(int $companyId): bool
    {
        return (bool) CompanySetting::forCompany($companyId)->out_lock_paused;
    }

    /**
     * People whose OUT lock stays on while the company pause is on.
     *
     * @return Collection<int, Employee>
     */
    public function enforcedPeople(int $companyId, User $actor): Collection
    {
        return Employee::query()
            ->visibleTo($actor)
            ->where('company_id', $companyId)
            ->where('out_lock_enforced', true)
            ->orderBy('employee_code')
            ->get(['id', 'employee_code', 'first_name', 'middle_name', 'last_name']);
    }

    /**
     * @return list<array{id: int, text: string}>
     */
    public function search(int $companyId, User $actor, string $term): array
    {
        $query = Employee::query()
            ->visibleTo($actor)
            ->where('company_id', $companyId)
            ->orderBy('employee_code');

        $term = trim($term);
        if ($term !== '') {
            $query->search($term);
        }

        return $query->limit(20)->get()->map(fn (Employee $person) => [
            'id' => (int) $person->id,
            'text' => trim($person->employee_code.' — '.$person->full_name),
        ])->all();
    }

    /**
     * @return array{paused: bool, enforced: list<array{id: int, code: string, name: string}>, message: string, ids: list<int>}
     */
    public function apply(int $companyId, User $actor, bool $paused, string $scope, ?int $employeeId, bool $writeDoors = true): array
    {
        $setting = CompanySetting::forCompany($companyId);

        if ($paused) {
            if ($scope === 'one') {
                $employee = $this->employee($companyId, $actor, $employeeId);
                $employee->update(['out_lock_enforced' => false]);
                $this->doors->syncEmployee($employee->fresh(), true);

                return $this->state($companyId, $actor, __('OUT lock is paused again for :name.', [
                    'name' => $employee->full_name,
                ]));
            }

            $setting->update(['out_lock_paused' => true]);
            Employee::query()
                ->where('company_id', $companyId)
                ->where('out_lock_enforced', true)
                ->update(['out_lock_enforced' => false]);
            $ids = $this->doors->pauseAffectedIds($companyId);
            if ($writeDoors) {
                $this->doors->syncEmployees($ids, true);
            }

            return $this->state($companyId, $actor, __('OUT lock is paused, so an IN does not close the OUT door.'), $ids);
        }

        if ($scope === 'all') {
            $setting->update(['out_lock_paused' => false]);
            Employee::query()
                ->where('company_id', $companyId)
                ->where('out_lock_enforced', true)
                ->update(['out_lock_enforced' => false]);
            $ids = $this->doors->pauseAffectedIds($companyId);
            if ($writeDoors) {
                $this->doors->syncEmployees($ids, true);
            }

            return $this->state($companyId, $actor, __('OUT lock is on again for every employee.'), $ids);
        }

        $employee = $this->employee($companyId, $actor, $employeeId);
        $setting->update(['out_lock_paused' => true]);
        $employee->update(['out_lock_enforced' => true]);
        $this->doors->syncEmployee($employee->fresh(), true);

        return $this->state($companyId, $actor, __('OUT lock is on for :name. Everyone else stays paused.', [
            'name' => $employee->full_name,
        ]));
    }

    /**
     * @param  list<int>  $ids
     * @return array{paused: bool, enforced: list<array{id: int, code: string, name: string}>, message: string, ids: list<int>}
     */
    public function state(int $companyId, User $actor, string $message = '', array $ids = []): array
    {
        return [
            'paused' => $this->companyPaused($companyId),
            'enforced' => $this->enforcedPeople($companyId, $actor)->map(fn (Employee $person) => [
                'id' => (int) $person->id,
                'code' => (string) $person->employee_code,
                'name' => (string) $person->full_name,
            ])->values()->all(),
            'message' => $message,
            'ids' => array_values(array_map('intval', $ids)),
        ];
    }

    private function employee(int $companyId, User $actor, ?int $employeeId): Employee
    {
        if (! $employeeId) {
            throw ValidationException::withMessages([
                'employee_id' => __('Select one employee.'),
            ]);
        }

        $employee = Employee::query()
            ->visibleTo($actor)
            ->where('company_id', $companyId)
            ->whereKey($employeeId)
            ->first();

        if (! $employee) {
            throw ValidationException::withMessages([
                'employee_id' => __('That employee was not found.'),
            ]);
        }

        return $employee;
    }
}
