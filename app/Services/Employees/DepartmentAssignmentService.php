<?php

namespace App\Services\Employees;

use App\Models\CompanySetting;
use App\Models\Department;
use App\Models\DepartmentAssignmentRule;
use App\Models\Employee;
use App\Models\EmploymentEvent;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DepartmentAssignmentService
{
    /**
     * Normalize an employee ID for pattern matching (uppercase, trimmed, spaces removed).
     */
    public function normalizeCode(?string $employeeCode): string
    {
        $clean = trim((string) $employeeCode);
        if ($clean === '') {
            return '';
        }

        return strtoupper((string) preg_replace('/\s+/', '', $clean));
    }

    /**
     * Normalize a prefix or code pattern segment stored on a rule.
     */
    public function normalizeSegment(?string $segment): string
    {
        $clean = trim((string) $segment);
        if ($clean === '') {
            return '';
        }

        return strtoupper((string) preg_replace('/\s+/', '', $clean));
    }

    /**
     * Resolve an employee ID against active company mapping rules and configured fallback.
     *
     * @param  Collection<int, DepartmentAssignmentRule>|null  $preloadedRules
     * @return array{
     *     normalized_code: string,
     *     matched: bool,
     *     is_fallback: bool,
     *     rule: ?DepartmentAssignmentRule,
     *     department: ?Department,
     *     department_id: ?int,
     *     pattern_label: ?string,
     *     prefix: ?string,
     *     code_pattern: ?string,
     *     matched_inactive_department: bool
     * }
     */
    public function resolveMatch(
        int $companyId,
        ?string $employeeCode,
        ?Collection $preloadedRules = null,
        ?CompanySetting $preloadedSetting = null,
    ): array {
        $normalized = $this->normalizeCode($employeeCode);

        $emptyResult = [
            'normalized_code' => $normalized,
            'matched' => false,
            'is_fallback' => false,
            'rule' => null,
            'department' => null,
            'department_id' => null,
            'pattern_label' => null,
            'prefix' => null,
            'code_pattern' => null,
            'matched_inactive_department' => false,
        ];

        if ($companyId <= 0) {
            return $emptyResult;
        }

        $setting = $preloadedSetting ?? CompanySetting::query()
            ->where('company_id', $companyId)
            ->with('defaultDepartment')
            ->first();

        if ($normalized !== '') {
            $rules = $preloadedRules ?? DepartmentAssignmentRule::query()
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->with('department')
                ->orderBy('priority')
                ->orderBy('id')
                ->get();

            $activeRules = $rules->filter(fn (DepartmentAssignmentRule $rule) => $rule->is_active && $rule->department !== null);

            $matchedInactive = false;
            $matchedRule = $this->matchRuleList($normalized, $activeRules, true, $matchedInactive)
                ?? $this->matchRuleList($normalized, $activeRules, false, $matchedInactive);

            if ($matchedRule) {
                return [
                    'normalized_code' => $normalized,
                    'matched' => true,
                    'is_fallback' => false,
                    'rule' => $matchedRule,
                    'department' => $matchedRule->department,
                    'department_id' => (int) $matchedRule->department_id,
                    'pattern_label' => $matchedRule->patternLabel(),
                    'prefix' => $matchedRule->prefix,
                    'code_pattern' => $matchedRule->code_pattern,
                    'matched_inactive_department' => false,
                ];
            }

            $emptyResult['matched_inactive_department'] = $matchedInactive;
        }

        $fallback = $setting?->defaultDepartment;
        if ($fallback && $fallback->is_active) {
            return [
                ...$emptyResult,
                'is_fallback' => true,
                'department' => $fallback,
                'department_id' => (int) $fallback->id,
            ];
        }

        return $emptyResult;
    }

    /**
     * Decide department_id and department_manually_assigned flag for employee create/update.
     *
     * @return array{
     *     department_id: ?int,
     *     department_manually_assigned: bool,
     *     auto_assigned: bool,
     *     match: array<string, mixed>
     * }
     */
    public function resolveForEmployeeSave(
        int $companyId,
        ?string $employeeCode,
        ?int $submittedDepartmentId,
        bool $codeChanged,
        ?Employee $existing = null,
        bool $preferAutoAssign = false,
    ): array {
        $setting = CompanySetting::query()
            ->where('company_id', $companyId)
            ->with('defaultDepartment')
            ->first();

        $match = $this->resolveMatch($companyId, $employeeCode, null, $setting);
        $matchedDeptId = $match['department_id'];
        $submittedId = $submittedDepartmentId && $submittedDepartmentId > 0 ? $submittedDepartmentId : null;

        if ($existing === null) {
            $autoOnCreate = $setting ? (bool) $setting->auto_assign_department_on_create : true;

            if ($submittedId === null) {
                if ($autoOnCreate && $matchedDeptId !== null) {
                    return [
                        'department_id' => $matchedDeptId,
                        'department_manually_assigned' => false,
                        'auto_assigned' => true,
                        'match' => $match,
                    ];
                }

                return [
                    'department_id' => $matchedDeptId,
                    'department_manually_assigned' => false,
                    'auto_assigned' => $matchedDeptId !== null,
                    'match' => $match,
                ];
            }

            if ($preferAutoAssign && $autoOnCreate && $match['matched'] && $matchedDeptId !== null) {
                return [
                    'department_id' => $matchedDeptId,
                    'department_manually_assigned' => false,
                    'auto_assigned' => true,
                    'match' => $match,
                ];
            }

            $isManualOverride = $match['matched'] && $matchedDeptId !== null
                ? $submittedId !== $matchedDeptId
                : false;

            return [
                'department_id' => $submittedId,
                'department_manually_assigned' => $isManualOverride,
                'auto_assigned' => ! $isManualOverride && $match['matched'] && $submittedId === $matchedDeptId,
                'match' => $match,
            ];
        }

        // Updating an existing employee.
        $existingDeptId = (int) $existing->department_id;
        $autoOnCodeUpdate = $setting ? (bool) $setting->auto_assign_department_on_code_update : true;
        $departmentChangedByUser = $submittedId !== null && $submittedId !== $existingDeptId;

        if ($codeChanged && $autoOnCodeUpdate && ! $departmentChangedByUser && ! $existing->department_manually_assigned) {
            if ($match['matched'] && $matchedDeptId !== null) {
                return [
                    'department_id' => $matchedDeptId,
                    'department_manually_assigned' => false,
                    'auto_assigned' => $matchedDeptId !== $existingDeptId,
                    'match' => $match,
                ];
            }
        }

        if ($preferAutoAssign && $match['matched'] && $matchedDeptId !== null && (! $existing->department_manually_assigned || ! $departmentChangedByUser)) {
            return [
                'department_id' => $matchedDeptId,
                'department_manually_assigned' => false,
                'auto_assigned' => $matchedDeptId !== $existingDeptId,
                'match' => $match,
            ];
        }

        $finalId = $submittedId ?? $existingDeptId;

        if ($departmentChangedByUser) {
            $isManual = $match['matched'] && $matchedDeptId !== null
                ? $finalId !== $matchedDeptId
                : true;

            return [
                'department_id' => $finalId,
                'department_manually_assigned' => $isManual,
                'auto_assigned' => false,
                'match' => $match,
            ];
        }

        // Department dropdown wasn't changed directly; keep existing manual flag unless it now matches rule.
        $manualFlag = $existing->department_manually_assigned
            && (! $match['matched'] || $matchedDeptId !== $finalId);

        return [
            'department_id' => $finalId,
            'department_manually_assigned' => $manualFlag,
            'auto_assigned' => false,
            'match' => $match,
        ];
    }

    /**
     * Scan existing employees against active mapping rules without changing database records.
     *
     * @return array{
     *     counts: array{total: int, ready: int, manual_skipped: int, unchanged: int, unmatched: int, missing_department: int, fallback_ready: int},
     *     rows: list<array<string, mixed>>,
     *     missing_prefix_groups: list<array{pattern: string, count: int, sample_codes: list<string>}>,
     *     unmatched_employees: list<array{id: int, employee_code: string, full_name: string, current_department: ?string}>,
     *     setting: CompanySetting
     * }
     */
    public function previewSync(int $companyId, bool $includeManual = false, bool $applyFallback = false): array
    {
        $setting = CompanySetting::forCompany($companyId)->load('defaultDepartment');
        $rules = DepartmentAssignmentRule::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->with('department')
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $employees = Employee::query()
            ->where('company_id', $companyId)
            ->with('department:id,name,code,is_active')
            ->orderBy('employee_code')
            ->get([
                'id',
                'company_id',
                'department_id',
                'department_manually_assigned',
                'employee_code',
                'first_name',
                'middle_name',
                'last_name',
            ]);

        $counts = [
            'total' => $employees->count(),
            'ready' => 0,
            'manual_skipped' => 0,
            'unchanged' => 0,
            'unmatched' => 0,
            'missing_department' => 0,
            'fallback_ready' => 0,
        ];

        $rows = [];
        $unmatchedEmployees = [];
        $prefixGaps = [];

        foreach ($employees as $employee) {
            $match = $this->resolveMatch($companyId, $employee->employee_code, $rules, $setting);
            $currentId = $employee->department_id ? (int) $employee->department_id : null;
            $currentName = $employee->department?->name;
            $isManual = (bool) $employee->department_manually_assigned;

            if ($currentId === null) {
                $counts['missing_department']++;
            }

            $status = 'unchanged';
            $targetId = $currentId;
            $targetName = $currentName;
            $selectedByDefault = false;

            if ($match['matched'] && $match['department_id'] !== null) {
                $targetId = (int) $match['department_id'];
                $targetName = $match['department']?->name;

                if ($currentId === $targetId) {
                    $status = 'unchanged';
                    $counts['unchanged']++;
                } elseif ($isManual && ! $includeManual) {
                    $status = 'manual_skipped';
                    $counts['manual_skipped']++;
                } else {
                    $status = $isManual ? 'manual_override_ready' : 'ready';
                    $counts['ready']++;
                    $selectedByDefault = true;
                }
            } else {
                $counts['unmatched']++;
                $unmatchedEmployees[] = [
                    'id' => (int) $employee->id,
                    'employee_code' => (string) $employee->employee_code,
                    'full_name' => $employee->full_name,
                    'current_department' => $currentName,
                ];

                $extracted = $this->extractPrefixToken((string) $employee->employee_code);
                if ($extracted !== '') {
                    if (! isset($prefixGaps[$extracted])) {
                        $prefixGaps[$extracted] = ['pattern' => $extracted, 'count' => 0, 'sample_codes' => []];
                    }
                    $prefixGaps[$extracted]['count']++;
                    if (count($prefixGaps[$extracted]['sample_codes']) < 3) {
                        $prefixGaps[$extracted]['sample_codes'][] = (string) $employee->employee_code;
                    }
                }

                if ($applyFallback && $match['is_fallback'] && $match['department_id'] !== null && $currentId !== (int) $match['department_id'] && (! $isManual || $includeManual)) {
                    $status = 'fallback_ready';
                    $targetId = (int) $match['department_id'];
                    $targetName = $match['department']?->name;
                    $counts['fallback_ready']++;
                    $selectedByDefault = true;
                } else {
                    $status = 'unmatched';
                }
            }

            $rows[] = [
                'id' => (int) $employee->id,
                'employee_code' => (string) $employee->employee_code,
                'normalized_code' => $match['normalized_code'],
                'full_name' => $employee->full_name,
                'current_department_id' => $currentId,
                'current_department' => $currentName ?: '—',
                'target_department_id' => $targetId,
                'target_department' => $targetName ?: '—',
                'matched_pattern' => $match['pattern_label'] ?? ($match['is_fallback'] ? 'Fallback (Default)' : 'Unmatched'),
                'is_manual' => $isManual,
                'status' => $status,
                'selected_by_default' => $selectedByDefault,
            ];
        }

        usort($prefixGaps, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return [
            'counts' => $counts,
            'rows' => $rows,
            'missing_prefix_groups' => array_values($prefixGaps),
            'unmatched_employees' => $unmatchedEmployees,
            'setting' => $setting,
        ];
    }

    /**
     * Apply confirmed bulk department updates inside a database transaction.
     *
     * @param  list<int>|null  $selectedIds  Null or empty updates all eligible company employees.
     * @return array{updated: int, unchanged: int, unmatched: int, skipped_manual: int}
     */
    public function applySync(
        int $companyId,
        User $actor,
        ?array $selectedIds = null,
        bool $includeManual = false,
        bool $applyFallback = false,
    ): array {
        return DB::transaction(function () use ($companyId, $actor, $selectedIds, $includeManual, $applyFallback): array {
            $setting = CompanySetting::forCompany($companyId)->load('defaultDepartment');
            $rules = DepartmentAssignmentRule::query()
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->with('department')
                ->orderBy('priority')
                ->orderBy('id')
                ->get();

            $filterIds = is_array($selectedIds)
                ? array_values(array_filter(array_map('intval', $selectedIds), fn (int $id) => $id > 0))
                : [];

            $employees = Employee::query()
                ->where('company_id', $companyId)
                ->when($filterIds !== [], fn ($query) => $query->whereIn('id', $filterIds))
                ->orderBy('id')
                ->get();

            $summary = [
                'updated' => 0,
                'unchanged' => 0,
                'unmatched' => 0,
                'skipped_manual' => 0,
            ];

            foreach ($employees as $employee) {
                $match = $this->resolveMatch($companyId, $employee->employee_code, $rules, $setting);
                $currentId = $employee->department_id ? (int) $employee->department_id : null;
                $isManual = (bool) $employee->department_manually_assigned;

                if (! $match['matched']) {
                    if ($applyFallback && $match['is_fallback'] && $match['department_id'] !== null) {
                        if ($isManual && ! $includeManual) {
                            $summary['skipped_manual']++;
                            continue;
                        }
                        if ($currentId === (int) $match['department_id']) {
                            $summary['unchanged']++;
                            continue;
                        }
                        $this->transferEmployee($employee, (int) $match['department_id'], $actor, 'Fallback department assigned from sync');
                        $summary['updated']++;
                        continue;
                    }

                    $summary['unmatched']++;
                    continue;
                }

                $targetId = (int) $match['department_id'];
                if ($currentId === $targetId) {
                    $summary['unchanged']++;
                    continue;
                }

                if ($isManual && ! $includeManual) {
                    $summary['skipped_manual']++;
                    continue;
                }

                $this->transferEmployee(
                    $employee,
                    $targetId,
                    $actor,
                    'Synced from Employee ID rule ('.$match['pattern_label'].')',
                );
                $summary['updated']++;
            }

            return $summary;
        });
    }

    /**
     * Populate initial standard AT / AUT mapping rules and General fallback for a company without creating duplicates.
     *
     * @return array{departments_created: int, rules_created: int}
     */
    public function bootstrapDefaultsForCompany(int $companyId): array
    {
        return DB::transaction(function () use ($companyId): array {
            $existing = Department::query()
                ->where('company_id', $companyId)
                ->orderBy('id')
                ->get();

            $departmentsCreated = 0;

            $catalog = [
                '7D' => [
                    'aliases' => ['7d', '7ddepartment', '7ddept'],
                    'name' => '7D Department',
                    'code' => '7D',
                ],
                'OFFICE' => [
                    'aliases' => ['office', 'adminoffice'],
                    'name' => 'Office',
                    'code' => 'OFF',
                ],
                'BONDING' => [
                    'aliases' => ['mensbonding', 'bonding', 'menbonding', 'menzbonding'],
                    'name' => "Men's Bonding",
                    'code' => 'BND',
                ],
                'LAMINATION' => [
                    'aliases' => ['lamination', 'lam'],
                    'name' => 'Lamination',
                    'code' => 'LAM',
                ],
                'SEAT_COVER' => [
                    'aliases' => ['seatcover', 'seat'],
                    'name' => 'Seat Cover',
                    'code' => 'SCV',
                ],
                'X_LINER' => [
                    'aliases' => ['xliner', 'xliners'],
                    'name' => 'X-Liner',
                    'code' => 'XLN',
                ],
                'CAD_OFFICE' => [
                    'aliases' => ['cadoffice', 'cad'],
                    'name' => 'CAD Office',
                    'code' => 'CAD',
                ],
                'GENERAL' => [
                    'aliases' => ['general', 'generalother', 'other'],
                    'name' => 'General',
                    'code' => 'GEN',
                ],
            ];

            $resolved = [];
            foreach ($catalog as $key => $spec) {
                $found = $existing->first(function (Department $dept) use ($spec): bool {
                    $normalized = $this->normalizeDeptName($dept->name);

                    return in_array($normalized, $spec['aliases'], true);
                });

                if (! $found) {
                    $code = $this->uniqueDepartmentCode($companyId, $spec['code'], $existing);
                    $found = Department::query()->create([
                        'company_id' => $companyId,
                        'name' => $spec['name'],
                        'code' => $code,
                        'description' => $key === 'GENERAL' ? 'Fallback department for unmatched Employee IDs' : null,
                        'is_active' => true,
                    ]);
                    $existing->push($found);
                    $departmentsCreated++;
                }

                $resolved[$key] = $found;
            }

            $setting = CompanySetting::forCompany($companyId);
            if (! $setting->default_department_id && isset($resolved['GENERAL'])) {
                $setting->forceFill(['default_department_id' => $resolved['GENERAL']->id])->save();
            }

            $rulesSpec = [
                ['prefix' => 'AT', 'code_pattern' => 'CAD', 'key' => 'CAD_OFFICE', 'priority' => 10],
                ['prefix' => 'AUT', 'code_pattern' => 'CAD', 'key' => 'CAD_OFFICE', 'priority' => 10],
                ['prefix' => 'AT', 'code_pattern' => '7D', 'key' => '7D', 'priority' => 20],
                ['prefix' => 'AUT', 'code_pattern' => '7D', 'key' => '7D', 'priority' => 20],
                ['prefix' => 'AT', 'code_pattern' => 'GEN', 'key' => 'GENERAL', 'priority' => 30],
                ['prefix' => 'AUT', 'code_pattern' => 'GEN', 'key' => 'GENERAL', 'priority' => 30],
                ['prefix' => 'AT', 'code_pattern' => 'O', 'key' => 'OFFICE', 'priority' => 40],
                ['prefix' => 'AUT', 'code_pattern' => 'O', 'key' => 'OFFICE', 'priority' => 40],
                ['prefix' => 'AT', 'code_pattern' => 'B', 'key' => 'BONDING', 'priority' => 50],
                ['prefix' => 'AUT', 'code_pattern' => 'B', 'key' => 'BONDING', 'priority' => 50],
                ['prefix' => 'AT', 'code_pattern' => 'L', 'key' => 'LAMINATION', 'priority' => 60],
                ['prefix' => 'AUT', 'code_pattern' => 'L', 'key' => 'LAMINATION', 'priority' => 60],
                ['prefix' => 'AT', 'code_pattern' => 'S', 'key' => 'SEAT_COVER', 'priority' => 70],
                ['prefix' => 'AUT', 'code_pattern' => 'S', 'key' => 'SEAT_COVER', 'priority' => 70],
                ['prefix' => 'AT', 'code_pattern' => 'X', 'key' => 'X_LINER', 'priority' => 80],
                ['prefix' => 'AUT', 'code_pattern' => 'X', 'key' => 'X_LINER', 'priority' => 80],
            ];

            $rulesCreated = 0;
            foreach ($rulesSpec as $item) {
                $dept = $resolved[$item['key']] ?? null;
                if (! $dept) {
                    continue;
                }

                $rule = DepartmentAssignmentRule::query()->firstOrCreate(
                    [
                        'company_id' => $companyId,
                        'prefix' => $item['prefix'],
                        'code_pattern' => $item['code_pattern'],
                    ],
                    [
                        'department_id' => $dept->id,
                        'priority' => $item['priority'],
                        'is_active' => true,
                    ],
                );
                if ($rule->wasRecentlyCreated) {
                    $rulesCreated++;
                }
            }

            return [
                'departments_created' => $departmentsCreated,
                'rules_created' => $rulesCreated,
            ];
        });
    }

    /**
     * @param  Collection<int, DepartmentAssignmentRule>  $rules
     */
    private function matchRuleList(string $normalizedCode, Collection $rules, bool $strictBoundary, bool &$matchedInactive): ?DepartmentAssignmentRule
    {
        $sorted = $rules->sort(function (DepartmentAssignmentRule $a, DepartmentAssignmentRule $b) use ($strictBoundary): int {
            $lenA = strlen($this->normalizeSegment($a->prefix).$this->normalizeSegment($a->code_pattern));
            $lenB = strlen($this->normalizeSegment($b->prefix).$this->normalizeSegment($b->code_pattern));

            if ($strictBoundary) {
                $prioCmp = $a->priority <=> $b->priority;
                if ($prioCmp !== 0) {
                    return $prioCmp;
                }
                $lenCmp = $lenB <=> $lenA;
                if ($lenCmp !== 0) {
                    return $lenCmp;
                }
            } else {
                $lenCmp = $lenB <=> $lenA;
                if ($lenCmp !== 0) {
                    return $lenCmp;
                }
                $prioCmp = $a->priority <=> $b->priority;
                if ($prioCmp !== 0) {
                    return $prioCmp;
                }
            }

            return $a->id <=> $b->id;
        });

        foreach ($sorted as $rule) {
            $prefix = $this->normalizeSegment($rule->prefix);
            $pattern = $this->normalizeSegment($rule->code_pattern);
            if ($pattern === '') {
                continue;
            }

            $regexPrefix = $prefix !== '' ? preg_quote($prefix, '/').'[-_]?' : '';
            $regexPattern = preg_quote($pattern, '/');
            $boundary = $strictBoundary ? '(?=$|[-_0-9])' : '';

            if (preg_match('/^'.$regexPrefix.$regexPattern.$boundary.'/i', $normalizedCode) !== 1) {
                continue;
            }

            if (! $rule->department || ! $rule->department->is_active) {
                $matchedInactive = true;
                continue;
            }

            return $rule;
        }

        return null;
    }

    private function transferEmployee(Employee $employee, int $targetDepartmentId, User $actor, string $reason): void
    {
        $fromDepartmentId = $employee->department_id;

        EmploymentEvent::query()->create([
            'employee_id' => $employee->id,
            'event_type' => 'transfer',
            'effective_date' => now()->toDateString(),
            'reason' => $reason,
            'from_department_id' => $fromDepartmentId,
            'to_department_id' => $targetDepartmentId,
            'from_manager_id' => $employee->reporting_manager_id,
            'to_manager_id' => $employee->reporting_manager_id,
            'created_by' => $actor->id,
        ]);

        $employee->forceFill([
            'department_id' => $targetDepartmentId,
            'department_manually_assigned' => false,
        ])->save();
    }

    private function extractPrefixToken(string $employeeCode): string
    {
        $normalized = $this->normalizeCode($employeeCode);
        if (preg_match('/^(AUT|AT)(7D|CAD|[A-Z]+)/', $normalized, $matches) === 1) {
            return $matches[1].' + '.$matches[2];
        }
        if (preg_match('/^([A-Z]+)/', $normalized, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    private function normalizeDeptName(string $name): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $name));
    }

    /**
     * @param  Collection<int, Department>  $existing
     */
    private function uniqueDepartmentCode(int $companyId, string $preferred, Collection $existing): string
    {
        $used = $existing->pluck('code')->map(fn ($c) => strtoupper((string) $c))->all();
        $candidate = strtoupper($preferred);
        $suffix = 1;
        while (in_array($candidate, $used, true) || Department::query()->where('company_id', $companyId)->where('code', $candidate)->exists()) {
            $candidate = strtoupper($preferred).$suffix;
            $suffix++;
        }

        return $candidate;
    }
}
