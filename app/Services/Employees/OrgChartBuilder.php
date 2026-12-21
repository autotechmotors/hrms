<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;

class OrgChartBuilder
{
    /**
     * Reporting tree for people the viewer may already see.
     * Roots are people whose parent is missing or outside the visible set.
     *
     * @return array{roots: list<array<string, mixed>>, total: int, departments: list<array{id: int, name: string}>}
     */
    public function for(User $user, ?int $departmentId = null): array
    {
        $people = Employee::query()
            ->visibleTo($user)
            ->where('is_blocked', false)
            ->whereHas('employmentStatus', fn ($query) => $query->where('is_exit', false))
            ->when($departmentId, fn ($query) => $query->where('department_id', $departmentId))
            ->with(['department', 'role', 'employeeType'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        $ids = $people->pluck('id')->map(fn ($id) => (int) $id)->all();
        $byParent = $people->groupBy(fn (Employee $row) => (int) ($row->reporting_manager_id ?? 0));

        $build = function (Employee $person) use (&$build, $byParent): array {
            $kids = ($byParent[(int) $person->id] ?? collect())
                ->sortBy(fn (Employee $row) => mb_strtolower($row->full_name))
                ->values();

            $children = $kids->map(fn (Employee $child) => $build($child))->all();
            $groups = [];
            foreach ($children as $childNode) {
                $key = (string) ($childNode['department_id'] ?: 0);
                if (! isset($groups[$key])) {
                    $groups[$key] = [
                        'id' => $childNode['department_id'],
                        'name' => $childNode['department'],
                        'nodes' => [],
                    ];
                }
                $groups[$key]['nodes'][] = $childNode;
            }
            $team = 0;
            foreach ($children as $childNode) {
                $team += 1 + (int) ($childNode['team'] ?? 0);
            }

            return [
                'id' => (int) $person->id,
                'name' => $person->full_name,
                'code' => $person->employee_code,
                'role' => $person->role?->name ?: ($person->employeeType?->name ?: 'No role'),
                'department' => $person->department?->name ?: 'No department',
                'department_id' => $person->department_id ? (int) $person->department_id : null,
                'url' => route('employees.show', $person),
                'photo' => filled($person->photograph_path) ? route('employees.photo', $person) : null,
                'reports' => count($children),
                'team' => $team,
                'children' => $children,
                'department_groups' => array_values($groups),
            ];
        };

        $roots = $people
            ->filter(function (Employee $person) use ($ids): bool {
                $parentId = (int) ($person->reporting_manager_id ?? 0);

                return $parentId === 0 || ! in_array($parentId, $ids, true);
            })
            ->sortBy(fn (Employee $row) => mb_strtolower($row->full_name))
            ->values()
            ->map(fn (Employee $person) => $build($person))
            ->all();

        $departments = $people
            ->filter(fn (Employee $row) => $row->department_id)
            ->unique('department_id')
            ->sortBy(fn (Employee $row) => mb_strtolower((string) $row->department?->name))
            ->values()
            ->map(fn (Employee $row) => [
                'id' => (int) $row->department_id,
                'name' => (string) $row->department?->name,
            ])
            ->all();

        return [
            'roots' => $roots,
            'total' => $people->count(),
            'departments' => $departments,
        ];
    }
}
