<?php

namespace App\Http\Controllers;

use App\Models\AttendanceDay;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeExit;
use App\Models\GatePass;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\AccessScope;
use App\Services\Operations\LiveWorkTimerService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(LiveWorkTimerService $liveTimer): View|Response|JsonResponse
    {
        $user = request()->user();
        abort_unless($user->hasPermission('dashboard.view'), 403);

        [$from, $to] = $this->range();
        $scopeInfo = $this->resolveScope($user, request('scope'));
        $baseEmployees = $scopeInfo['query'];

        $departmentId = request()->filled('department_id') ? request()->integer('department_id') : null;
        $activeBaseEmployees = $this->applyActiveEmployees(clone $baseEmployees);
        $scopedDepartmentIds = (clone $activeBaseEmployees)
            ->whereNotNull('employees.department_id')
            ->distinct()
            ->pluck('employees.department_id');
        if ($departmentId && $scopedDepartmentIds->contains($departmentId)) {
            $filteredEmployees = (clone $baseEmployees)->where('employees.department_id', $departmentId);
        } else {
            $departmentId = null;
            $filteredEmployees = (clone $baseEmployees);
        }

        // Counted without a join, so a status row can never drop or double a person.
        // Only active, unblocked, non-exited employees with active user accounts count in live metrics.
        $activeQuery = $this->applyActiveEmployees(clone $filteredEmployees);
        $headcount = (object) [
            'total' => (clone $filteredEmployees)->count(),
            'active_total' => (clone $activeQuery)->count(),
            'exited_total' => (clone $filteredEmployees)->whereHas('employmentStatus', fn (Builder $status) => $status->where('is_exit', true))->count(),
        ];

        $isSelfView = $scopeInfo['active_scope'] === 'self' && $scopeInfo['self_employee'] !== null;
        $departmentRows = $isSelfView
            ? collect()
            : $this->departmentAnalytics($activeQuery, $to);
        $roleRows = $isSelfView
            ? []
            : $this->roleAnalytics($activeQuery, $to);

        $gateStats = $this->gatePassAnalytics($user, $activeQuery, $from, $to);
        $leaveStats = $this->leaveAnalytics($user, $activeQuery, $from, $to);

        // Today is counted only after every active person in scope has today's row, so nobody absent is left out.
        if ($user->hasPermission('attendance.view') && $to->isToday()) {
            $this->markToday((clone $activeQuery)->pluck('employees.id'));
        }

        $refreshedAt = now()->timezone('Asia/Kolkata')->format('h:i:s A');
        $selfTimer = $liveTimer->forEmployee($scopeInfo['self_employee']);
        $dashStamp = $this->dashboardStamp(
            $activeQuery,
            $from,
            $to,
            $departmentId,
            $scopeInfo['active_scope'],
            $user->hasPermission('attendance.view'),
            $user->hasPermission('gate_passes.view'),
            $user->hasPermission('leave.view')
        );

        $isPartialRequest = request()->ajax() || request()->expectsJson();
        if ($isPartialRequest && request()->boolean('partial') && request()->has('since')) {
            if (hash_equals($dashStamp, (string) request()->input('since', ''))) {
                return response()->json([
                    'unchanged' => true,
                    'stamp' => $dashStamp,
                    'refreshed_at' => $refreshedAt,
                    'self_timer' => $selfTimer,
                ]);
            }
        }

        $pulse = $user->hasPermission('attendance.view')
            ? $this->pulse($activeQuery, $from, $to, $gateStats['by_date'], $leaveStats['by_date'])
            : null;

        $filterDepartments = $scopedDepartmentIds->isEmpty()
            ? collect()
            : Department::query()->whereIn('id', $scopedDepartmentIds)->orderBy('name')->get(['id', 'name', 'code']);

        $data = [
            'totalEmployees' => (int) ($headcount->total ?? 0),
            'activeEmployees' => (int) ($headcount->active_total ?? 0),
            'exitedEmployees' => (int) ($headcount->exited_total ?? 0),
            'departments' => $scopedDepartmentIds->count(),
            'filterDepartments' => $filterDepartments,
            'selectedDepartmentId' => $departmentId,
            'openExits' => EmployeeExit::query()
                ->whereIn('employee_id', (clone $filteredEmployees)->select('employees.id'))
                ->where('fnf_status', '!=', 'completed')
                ->count(),
            'departmentRows' => $departmentRows,
            'roleRows' => $roleRows,
            'gatePassPending' => $gateStats['summary']['pending'],
            'gatePassActive' => $gateStats['summary']['active_now'],
            'gateStats' => $gateStats,
            'leaveStats' => $leaveStats,
            'blockedEmployees' => (clone $filteredEmployees)
                ->where('is_blocked', true)
                ->where(fn (Builder $query) => $this->stillEmployed($query))
                ->count(),
            'canSeeBlocked' => app(AccessScope::class)->seesBlocked($user),
            'pulse' => $pulse,
            'rangeFrom' => $from,
            'rangeTo' => $to,
            'rangePreset' => $this->preset($from, $to),
            'dashStamp' => $dashStamp,
            'refreshedAt' => $refreshedAt,
            'selfTimer' => $selfTimer,
            'scopeMeta' => [
                'can_toggle' => $scopeInfo['can_toggle'],
                'active_scope' => $scopeInfo['active_scope'],
                'assigned_count' => $scopeInfo['assigned_count'],
                'self_employee' => $scopeInfo['self_employee'],
                'is_admin' => $scopeInfo['is_admin'],
            ],
        ];

        if ($isPartialRequest && request()->boolean('partial')) {
            if (request()->has('since')) {
                return response()->json([
                    'unchanged' => false,
                    'stamp' => $dashStamp,
                    'refreshed_at' => $refreshedAt,
                    'self_timer' => $selfTimer,
                    'html' => view('dashboard._panel', $data)->render(),
                ]);
            }

            return response()->view('dashboard._panel', $data);
        }

        return view('dashboard', $data);
    }

    /**
     * Resolve whether this login sees Self, Assign Employees (default when assigned subordinates exist), or Admin scope.
     *
     * @return array{
     *     can_toggle: bool,
     *     active_scope: string,
     *     assigned_count: int,
     *     self_employee: ?Employee,
     *     is_admin: bool,
     *     query: Builder
     * }
     */
    private function resolveScope(User $user, mixed $requestedScope): array
    {
        $user->loadMissing('employee.department', 'employee.role', 'roles');
        $self = $user->employee;
        $isAdmin = $user->isSuperAdmin() || $user->hasRole('hr-admin');

        $managedIds = $self
            ? $self->managedEmployeeIds()->map(fn ($id) => (int) $id)->values()->all()
            : [];

        $activeManagedIds = $managedIds === []
            ? []
            : $this->applyActiveEmployees(Employee::query()->whereIn('employees.id', $managedIds))
                ->pluck('employees.id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

        $hasCompanyTeam = $isAdmin && $self
            && $this->applyActiveEmployees(Employee::query()->visibleTo($user)->where('employees.id', '!=', $self->id))->exists();

        $hasAssigned = $self !== null && (count($activeManagedIds) > 0 || $hasCompanyTeam);
        $assignedCount = $isAdmin && count($activeManagedIds) === 0
            ? (int) $this->applyActiveEmployees(Employee::query()->visibleTo($user))->count()
            : count($activeManagedIds);

        $requested = in_array((string) $requestedScope, ['self', 'assigned'], true)
            ? (string) $requestedScope
            : null;

        if ($hasAssigned) {
            $activeScope = $requested ?? 'assigned';
        } elseif ($self !== null && ! $isAdmin) {
            $activeScope = 'self';
        } elseif ($self !== null && $isAdmin) {
            $activeScope = 'self';
        } else {
            $activeScope = 'assigned';
        }

        // Strict data isolation based on resolved role & scope.
        if ($activeScope === 'self' && $self !== null) {
            $query = Employee::query()->whereKey($self->id);
        } elseif ($activeScope === 'assigned' && ! $isAdmin && $self !== null) {
            $query = $activeManagedIds === []
                ? Employee::query()->whereKey($self->id)
                : Employee::query()->whereIn('employees.id', $activeManagedIds);
        } else {
            $query = Employee::query()->visibleTo($user);
        }

        return [
            'can_toggle' => $hasAssigned,
            'active_scope' => $activeScope,
            'assigned_count' => $assignedCount,
            'self_employee' => $self,
            'is_admin' => $isAdmin,
            'query' => $query,
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(): array
    {
        $today = today();
        $to = $this->day(request('to')) ?? $today->copy();
        $from = $this->day(request('from')) ?? $to->copy()->subDays(6);
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to->copy(), $from->copy()];
        }
        if ($to->greaterThan($today)) {
            $to = $today->copy();
        }
        if ($from->greaterThan($to)) {
            $from = $to->copy();
        }
        if (abs((int) $from->diffInDays($to)) > 31) {
            $from = $to->copy()->subDays(30);
        }

        return [$from->startOfDay(), $to->startOfDay()];
    }

    private function day(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function preset(Carbon $from, Carbon $to): string
    {
        if ($to->isToday() && $from->isToday()) {
            return 'today';
        }
        if ($to->isToday() && $from->equalTo($to->copy()->subDays(6))) {
            return '7';
        }
        if ($to->isToday() && $from->equalTo($to->copy()->subDays(29))) {
            return '30';
        }
        if ($to->isToday() && $from->equalTo($to->copy()->startOfMonth())) {
            return 'month';
        }

        return 'custom';
    }

    private function passesInRange(Builder $employeeIds, Carbon $from, Carbon $to): Builder
    {
        return GatePass::query()
            ->forEmployees($employeeIds)
            ->where(function (Builder $query) use ($from, $to): void {
                $query->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                    ->orWhereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]);
            });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, int|string>  $ids
     */
    private function markToday($ids): void
    {
        $today = now('Asia/Kolkata')->startOfDay();
        $have = AttendanceDay::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', $today->toDateString())
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id);
        $missing = $ids->map(fn ($id) => (int) $id)->diff($have)->values();
        if ($missing->isEmpty()) {
            return;
        }
        if ($missing->count() > 50) {
            set_time_limit(120);
        }

        $calculator = app(\App\Services\Operations\AttendanceCalculator::class);
        Employee::query()->whereIn('id', $missing->all())->orderBy('id')->each(function (Employee $employee) use ($calculator, $today): void {
            try {
                $calculator->recalculate($employee, $today->copy());
            } catch (\Throwable) {
                // The card counts this person as not marked until the register fills the day.
            }
        });
    }

    private function applyActiveEmployees(Builder $query): Builder
    {
        return $query
            ->where('employees.is_blocked', false)
            ->where(fn (Builder $statusQuery) => $this->stillEmployed($statusQuery))
            ->where(function (Builder $userQuery): void {
                $userQuery->whereNull('employees.user_id')
                    ->orWhereHas('user', fn (Builder $u) => $u->where('is_active', true));
            });
    }

    private function stillEmployed(Builder $query): void
    {
        $query->whereDoesntHave('employmentStatus')
            ->orWhereHas('employmentStatus', fn (Builder $status) => $status
                ->where('is_exit', false)
                ->where('is_active', true));
    }

    /**
     * Lightweight fingerprint so 5s live polls only re-render HTML when underlying active data changes.
     */
    private function dashboardStamp(
        Builder $activeEmployees,
        Carbon $from,
        Carbon $to,
        ?int $deptId,
        string $scope,
        bool $withAtt,
        bool $withGp,
        bool $withLeave
    ): string {
        $empCount = (clone $activeEmployees)->count();
        $empUpdated = (clone $activeEmployees)->max('updated_at');
        $empIds = (clone $activeEmployees)->select('employees.id');

        $attPart = '0';
        if ($withAtt) {
            $attAgg = AttendanceDay::query()
                ->whereIn('employee_id', clone $empIds)
                ->whereDate('work_date', '>=', $from->toDateString())
                ->whereDate('work_date', '<=', $to->toDateString())
                ->selectRaw('count(*) as cnt, max(updated_at) as ts')
                ->first();
            $attPart = ($attAgg->cnt ?? 0).':'.($attAgg->ts ?? '');
        }

        $gpPart = '0';
        if ($withGp) {
            $gpAgg = $this->passesInRange(clone $empIds, $from, $to)
                ->selectRaw('count(*) as cnt, max(updated_at) as ts')
                ->first();
            $gpPart = ($gpAgg->cnt ?? 0).':'.($gpAgg->ts ?? '');
        }

        $lvPart = '0';
        if ($withLeave) {
            $lvAgg = LeaveRequest::query()
                ->whereIn('employee_id', clone $empIds)
                ->whereDate('starts_on', '<=', $to->toDateString())
                ->whereDate('ends_on', '>=', $from->toDateString())
                ->selectRaw('count(*) as cnt, max(updated_at) as ts')
                ->first();
            $lvPart = ($lvAgg->cnt ?? 0).':'.($lvAgg->ts ?? '');
        }

        return md5(implode('|', [
            $scope,
            (string) ($deptId ?? ''),
            $from->toDateString(),
            $to->toDateString(),
            $empCount,
            (string) $empUpdated,
            $attPart,
            $gpPart,
            $lvPart,
        ]));
    }

    /**
     * Compute active department headcount plus focus-day working stats (present/late/half-day).
     */
    private function departmentAnalytics(Builder $activeEmployees, Carbon $to)
    {
        $byDepartment = (clone $activeEmployees)
            ->selectRaw('employees.department_id as department_id, count(*) as total')
            ->groupBy('employees.department_id')
            ->pluck('total', 'department_id');

        if ($byDepartment->isEmpty()) {
            return collect();
        }

        $deptIds = $byDepartment->keys()->filter()->all();
        $departments = Department::query()
            ->whereIn('id', $deptIds)
            ->orderBy('name')
            ->get();

        $empDeptMap = (clone $activeEmployees)
            ->pluck('department_id', 'id')
            ->all();

        $focusByDept = [];
        $focusRows = AttendanceDay::query()
            ->whereIn('employee_id', array_keys($empDeptMap) ?: [0])
            ->whereDate('work_date', $to->toDateString())
            ->get(['employee_id', 'status']);

        foreach ($focusRows as $row) {
            $dId = (int) ($empDeptMap[$row->employee_id] ?? 0);
            if ($dId <= 0) {
                continue;
            }
            $focusByDept[$dId][$row->status] = ($focusByDept[$dId][$row->status] ?? 0) + 1;
        }

        $gpByDept = [];
        $gpRows = $this->passesInRange((clone $activeEmployees)->select('employees.id'), $to, $to)
            ->get(['employee_id']);
        foreach ($gpRows as $gp) {
            $dId = (int) ($empDeptMap[$gp->employee_id] ?? 0);
            if ($dId > 0) {
                $gpByDept[$dId] = ($gpByDept[$dId] ?? 0) + 1;
            }
        }

        return $departments->each(function (Department $department) use ($byDepartment, $focusByDept, $gpByDept): void {
            $dId = (int) $department->id;
            $bucket = $focusByDept[$dId] ?? [];
            $presentFocus = (int) ($bucket['present'] ?? 0)
                + (int) ($bucket['late'] ?? 0)
                + (int) ($bucket['half_day'] ?? 0);

            $department->total = (int) ($byDepartment[$dId] ?? 0);
            $department->present_count = $presentFocus;
            $department->absent_count = (int) ($bucket['absent'] ?? 0);
            $department->leave_count = (int) ($bucket['on_leave'] ?? 0);
            $department->gate_pass_count = (int) ($gpByDept[$dId] ?? 0);
        })->sortByDesc('total')->values();
    }

    /**
     * Summarize active workforce by assigned role + focus-day attendance per role.
     *
     * @return list<array{id: ?int, name: string, total: int, present: int, absent: int}>
     */
    private function roleAnalytics(Builder $activeEmployees, Carbon $focusDate): array
    {
        $employees = (clone $activeEmployees)
            ->with('role:id,name,has_parent,has_child')
            ->get(['employees.id', 'employees.role_id']);

        if ($employees->isEmpty()) {
            return [];
        }

        $focusStatuses = AttendanceDay::query()
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereDate('work_date', $focusDate->toDateString())
            ->pluck('status', 'employee_id');

        $groups = [];
        foreach ($employees as $emp) {
            $rId = $emp->role?->id;
            $rName = $emp->role?->name ?: __('General Staff (No Role)');
            $key = $rId ? (string) $rId : 'none';
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'id' => $rId ? (int) $rId : null,
                    'name' => $rName,
                    'total' => 0,
                    'present' => 0,
                    'absent' => 0,
                ];
            }
            $groups[$key]['total']++;
            $status = (string) ($focusStatuses[$emp->id] ?? '');
            if (in_array($status, ['present', 'late', 'half_day'], true)) {
                $groups[$key]['present']++;
            } elseif ($status === 'absent') {
                $groups[$key]['absent']++;
            }
        }

        $rows = array_values($groups);
        usort($rows, fn (array $a, array $b) => $b['total'] <=> $a['total']);

        return $rows;
    }

    /**
     * @return array{
     *     summary: array{total: int, pending: ?int, approved: int, rejected: int, expired: int, active_now: ?int, personal: int, office: int, early_leave: int},
     *     by_date: array<string, int>,
     *     recent: \Illuminate\Support\Collection
     * }
     */
    private function gatePassAnalytics(User $user, Builder $filteredEmployees, Carbon $from, Carbon $to): array
    {
        $canView = $user->hasPermission('gate_passes.view');
        if (! $canView) {
            return [
                'summary' => [
                    'total' => 0, 'pending' => null, 'approved' => 0, 'rejected' => 0,
                    'expired' => 0, 'active_now' => null, 'personal' => 0, 'office' => 0, 'early_leave' => 0,
                ],
                'by_date' => [],
                'recent' => collect(),
            ];
        }

        $empSub = (clone $filteredEmployees)->select('employees.id');
        $passes = $this->passesInRange($empSub, $from, $to)
            ->with(['employee:id,first_name,middle_name,last_name,employee_code'])
            ->latest('date')
            ->latest('id')
            ->get();

        $byDate = [];
        $summary = [
            'total' => $passes->count(),
            'pending' => 0,
            'approved' => 0,
            'rejected' => 0,
            'expired' => 0,
            'active_now' => 0,
            'personal' => 0,
            'office' => 0,
            'early_leave' => 0,
        ];

        foreach ($passes as $pass) {
            if ($pass->status === GatePass::STATUS_PENDING) {
                $summary['pending']++;
            } elseif ($pass->status === GatePass::STATUS_APPROVED) {
                $summary['approved']++;
                if ($pass->isActive()) {
                    $summary['active_now']++;
                }
            } elseif ($pass->status === GatePass::STATUS_REJECTED) {
                $summary['rejected']++;
            } elseif ($pass->status === GatePass::STATUS_EXPIRED) {
                $summary['expired']++;
            }

            if ($pass->isEarlyLeave()) {
                $summary['early_leave']++;
            } elseif ($pass->work_type === GatePass::WORK_OFFICE) {
                $summary['office']++;
            } else {
                $summary['personal']++;
            }

            $dayKey = $pass->date ? $pass->date->toDateString() : ($pass->created_at?->toDateString() ?? '');
            if ($dayKey !== '') {
                $byDate[$dayKey] = ($byDate[$dayKey] ?? 0) + 1;
            }
        }

        return [
            'summary' => $summary,
            'by_date' => $byDate,
            'recent' => $passes->take(5),
        ];
    }

    /**
     * @return array{
     *     summary: array{total: int, approved: int, pending: int, rejected: int, approved_days: float},
     *     by_type: list<array{name: string, count: int, days: float}>,
     *     by_date: array<string, int>,
     *     recent: \Illuminate\Support\Collection
     * }
     */
    private function leaveAnalytics(User $user, Builder $filteredEmployees, Carbon $from, Carbon $to): array
    {
        if (! $user->hasPermission('leave.view')) {
            return [
                'summary' => ['total' => 0, 'approved' => 0, 'pending' => 0, 'rejected' => 0, 'approved_days' => 0.0],
                'by_type' => [],
                'by_date' => [],
                'recent' => collect(),
            ];
        }

        $requests = LeaveRequest::query()
            ->whereIn('employee_id', (clone $filteredEmployees)->select('employees.id'))
            ->whereDate('starts_on', '<=', $to->toDateString())
            ->whereDate('ends_on', '>=', $from->toDateString())
            ->with(['leaveType:id,name', 'employee:id,first_name,middle_name,last_name,employee_code'])
            ->latest('starts_on')
            ->get();

        $summary = [
            'total' => $requests->count(),
            'approved' => 0,
            'pending' => 0,
            'rejected' => 0,
            'approved_days' => 0.0,
        ];
        $byType = [];
        $byDate = [];

        foreach ($requests as $leave) {
            if ($leave->status === 'approved') {
                $summary['approved']++;
                $summary['approved_days'] += (float) $leave->days;
            } elseif ($leave->status === 'pending') {
                $summary['pending']++;
            } elseif ($leave->status === 'rejected') {
                $summary['rejected']++;
            }

            $typeName = $leave->leaveType?->name ?: __('Leave');
            if (! isset($byType[$typeName])) {
                $byType[$typeName] = ['name' => $typeName, 'count' => 0, 'days' => 0.0];
            }
            $byType[$typeName]['count']++;
            $byType[$typeName]['days'] += (float) $leave->days;

            if ($leave->status === 'approved' && $leave->starts_on && $leave->ends_on) {
                $cursor = $leave->starts_on->copy()->max($from)->startOfDay();
                $end = $leave->ends_on->copy()->min($to)->startOfDay();
                while ($cursor->lessThanOrEqualTo($end)) {
                    $key = $cursor->toDateString();
                    $byDate[$key] = ($byDate[$key] ?? 0) + 1;
                    $cursor->addDay();
                }
            }
        }

        $typesList = array_values($byType);
        usort($typesList, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return [
            'summary' => $summary,
            'by_type' => $typesList,
            'by_date' => $byDate,
            'recent' => $requests->take(5),
        ];
    }

    /**
     * @param  array<string, int>  $gatePassByDate
     * @param  array<string, int>  $leaveRequestByDate
     * @return array<string, mixed>
     */
    private function pulse(Builder $active, Carbon $from, Carbon $to, array $gatePassByDate, array $leaveRequestByDate): array
    {
        $activeCount = (clone $active)->count();
        $today = AttendanceDay::query()
            ->whereIn('employee_id', (clone $active)->select('employees.id'))
            ->whereDate('work_date', $to->toDateString())
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $known = [
            'present' => ['Present', 'ok'],
            'late' => ['Late', 'wn'],
            'half_day' => ['Half day', 'wn'],
            'absent' => ['Absent', 'er'],
            'on_leave' => ['On leave', 'wn'],
            'holiday' => ['Holiday', 'mu'],
            'weekly_off' => ['Weekly off', 'mu'],
        ];
        $rows = [];
        $seen = 0;
        foreach ($known as $key => [$label, $tone]) {
            $total = (int) ($today[$key] ?? 0);
            $seen += $total;
            $rows[] = ['key' => $key, 'label' => $label, 'total' => $total, 'tone' => $tone];
        }
        $rows[] = [
            'key' => 'unmarked',
            'label' => 'Not marked',
            'total' => max(0, $activeCount - $seen),
            'tone' => 'mu',
        ];

        $weekRows = AttendanceDay::query()
            ->whereIn('employee_id', (clone $active)->select('employees.id'))
            ->whereDate('work_date', '>=', $from->toDateString())
            ->whereDate('work_date', '<=', $to->toDateString())
            ->selectRaw('work_date, status, count(*) as total')
            ->groupBy('work_date', 'status')
            ->get();

        $byDate = [];
        foreach ($weekRows as $row) {
            $date = Carbon::parse($row->work_date)->toDateString();
            $cnt = (int) $row->total;
            $byDate[$date][$row->status] = ($byDate[$date][$row->status] ?? 0) + $cnt;
        }

        $span = abs((int) $from->diffInDays($to)) + 1;
        $short = $span > 10;
        $week = [];
        for ($i = 0; $i < $span; $i++) {
            $date = $from->copy()->addDays($i);
            $dateStr = $date->toDateString();
            $bucket = $byDate[$dateStr] ?? [];
            $present = (int) ($bucket['present'] ?? 0)
                + (int) ($bucket['late'] ?? 0)
                + (int) ($bucket['half_day'] ?? 0);
            $half = (int) ($bucket['half_day'] ?? 0);
            $absent = (int) ($bucket['absent'] ?? 0);
            $leaveAtt = (int) ($bucket['on_leave'] ?? 0);
            $leaveDisplay = max($leaveAtt, (int) ($leaveRequestByDate[$dateStr] ?? 0));
            $other = array_sum($bucket) - $present - $absent - $leaveAtt;
            $week[] = [
                'date' => $dateStr,
                'label' => $short ? $date->format('j') : $date->translatedFormat('D'),
                'month' => $date->translatedFormat('M'),
                'full' => $date->translatedFormat('D j M'),
                'present' => $present,
                'half_day' => $half,
                'absent' => $absent,
                'leave' => $leaveDisplay,
                'leave_att' => $leaveAtt,
                'gate_pass' => (int) ($gatePassByDate[$dateStr] ?? 0),
                'other' => max(0, $other),
                'is_today' => $date->isToday(),
            ];
        }

        return [
            'active' => $activeCount,
            'today' => $rows,
            'week' => $week,
        ];
    }
}
