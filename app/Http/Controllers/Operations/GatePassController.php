<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Http\Requests\StoreGatePassRequest;
use App\Http\Requests\UpdateGatePassRequest;
use App\Models\GatePass;
use App\Models\GatePassSetting;
use App\Models\User;
use App\Services\Operations\GatePassCutoff;
use App\Services\Operations\GatePassService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GatePassController extends Controller
{
    use UsesWorkspace;

    public function __construct(protected GatePassService $gatePasses) {}

    public function index(Request $request): View|JsonResponse
    {
        $this->authorizeAny('gate_passes.view');
        $isAppend = ($request->ajax() || $request->boolean('partial')) && $request->boolean('append');
        if (! $isAppend) {
            GatePass::expireStale();
        }

        $user = $request->user();
        $employeesQuery = $this->gatePassEmployees($user);
        $employees = (clone $employeesQuery)->get(['id', 'employee_code', 'first_name', 'middle_name', 'last_name']);
        $ids = $employees->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $canSeeOthers = $user->isGatePassAdmin()
            || ($user->employee ? $employees->contains(fn ($emp) => (int) $emp->id !== (int) $user->employee->id) : $employees->count() > 1);

        $filters = $this->resolveFilters($request, $canSeeOthers);

        $scopedBase = GatePass::query()
            ->where('company_id', $this->companyId())
            ->forEmployees($ids);
        $rangeBase = $this->applyDateRange(clone $scopedBase, $filters['starts_on'], $filters['ends_on']);

        $filtered = $this->applyFilters(clone $scopedBase, $user, $filters);
        $passes = (clone $filtered)
            ->with([
                'employee.department',
                'creator.employee:id,user_id,employee_code',
                'decider.employee:id,user_id,employee_code',
            ])
            ->latest('id')
            ->paginate(\App\Support\PageSize::resolve($request, 20))
            ->appends($request->except('page', 'partial', 'append'));

        $canDecide = $user->hasPermission('gate_passes.approve')
            || $user->hasPermission('gate_passes.reject')
            || $user->hasPermission('gate_passes.decide')
            || $user->hasPermission('gate_passes.manage')
            || ($user->employee && $user->employee->managedEmployeeIds()->isNotEmpty());

        if ($isAppend) {
            return response()->json([
                'html' => view('operations.gate-passes._cards', [
                    'passes' => $passes,
                    'canDecide' => $canDecide,
                ])->render(),
                'page' => $passes->currentPage(),
                'last_page' => $passes->lastPage(),
                'has_more' => $passes->hasMorePages(),
                'total' => $passes->total(),
            ]);
        }

        $nowStr = now()->toDateTimeString();
        $statsRow = (clone $rangeBase)
            ->when($filters['scope'] === 'mine', function (Builder $inner) use ($user): void {
                $user->loadMissing('employee');
                if ($user->employee) {
                    $inner->where('employee_id', $user->employee->id);
                } else {
                    $inner->where('created_by', $user->id);
                }
            })
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_cnt", [GatePass::STATUS_PENDING])
            ->selectRaw("SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as approved_cnt", [GatePass::STATUS_APPROVED])
            ->selectRaw("SUM(CASE WHEN status = ? AND expires_at > ? THEN 1 ELSE 0 END) as active_cnt", [GatePass::STATUS_APPROVED, $nowStr])
            ->first();

        $managed = $user->employee?->managedEmployeeIds() ?? collect();
        $data = [
            'passes' => $passes,
            'stats' => [
                'pending' => (int) ($statsRow->pending_cnt ?? 0),
                'approved_today' => (int) ($statsRow->approved_cnt ?? 0),
                'active' => (int) ($statsRow->active_cnt ?? 0),
                'total' => (int) ($statsRow->total ?? 0),
            ],
            'pendingToday' => $managed->isEmpty()
                ? collect()
                : GatePass::query()
                    ->with(['employee.department', 'creator.employee:id,user_id,employee_code'])
                    ->forEmployees($managed)
                    ->pending()
                    ->today()
                    ->latest('id')
                    ->get(),
            'employees' => $employees,
            'canSeeOthers' => $canSeeOthers,
            'filters' => $filters,
            'todayIso' => now()->toDateString(),
            'canCreate' => $user->hasPermission('gate_passes.create'),
            'canDecide' => $canDecide,
            'canManage' => $user->hasPermission('gate_passes.manage'),
        ];

        if ($request->ajax() || $request->boolean('partial')) {
            return view('operations.gate-passes._board', $data);
        }

        return view('operations.gate-passes.index', $data);
    }

    public function bulkCutoff(Request $request): JsonResponse
    {
        $this->authorizeAny('gate_passes.view');
        $user = $request->user();
        $canDecide = $user->hasPermission('gate_passes.approve')
            || $user->hasPermission('gate_passes.reject')
            || $user->hasPermission('gate_passes.decide')
            || $user->hasPermission('gate_passes.manage')
            || ($user->employee && $user->employee->managedEmployeeIds()->isNotEmpty());
        abort_unless($canDecide, 403);

        $data = $request->validate([
            'no_cutoff' => ['required', 'boolean'],
            'select_all' => ['nullable', 'boolean'],
            'ids' => ['nullable', 'array'],
            'ids.*' => ['integer'],
        ]);

        $employees = $this->gatePassEmployees($user)->get(['id']);
        $visibleIds = $employees->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $canSeeOthers = $user->isGatePassAdmin()
            || ($user->employee ? $employees->contains(fn ($emp) => (int) $emp->id !== (int) $user->employee->id) : $employees->count() > 1);

        $base = GatePass::query()
            ->where('company_id', $this->companyId())
            ->forEmployees($visibleIds)
            ->with('employee.department');

        if (! empty($data['select_all'])) {
            $filters = $this->resolveFilters($request, $canSeeOthers);
            $passes = $this->applyFilters($base, $user, $filters)->get();
        } else {
            $picked = array_values(array_unique(array_filter(array_map('intval', $data['ids'] ?? []))));
            if ($picked === []) {
                return response()->json(['message' => 'Select at least one gate pass first.'], 422);
            }
            $passes = $base->whereIn('id', $picked)->get();
        }

        $noCutoff = (bool) $data['no_cutoff'];
        $result = $this->gatePasses->bulkSetCutoff($passes, $user, $noCutoff);

        if ($result['updated'] === 0) {
            return response()->json([
                'message' => 'No eligible approved or expired personal gate passes matched for cutoff update.',
                'updated' => 0,
                'skipped' => $result['skipped'],
            ], 422);
        }

        $label = $noCutoff ? 'No cutoff (hours kept)' : 'Cutoff (time outside break cut)';
        $msg = $result['updated'].' '.\Illuminate\Support\Str::plural('gate pass', $result['updated']).' updated to '.$label.'.';
        if ($result['skipped'] > 0) {
            $msg .= ' '.$result['skipped'].' skipped (office / pending / self).';
        }

        return response()->json([
            'message' => $msg,
            'updated' => $result['updated'],
            'skipped' => $result['skipped'],
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorizeAny('gate_passes.create');
        $settings = GatePassSetting::forCompany($this->companyId());
        $minutes = max(15, (int) $settings->default_duration_minutes);

        $user = $request->user();

        $employees = $this->assignableEmployees($user->isGatePassAdmin())
            ->get(['id', 'company_id', 'employee_code', 'first_name', 'middle_name', 'last_name']);

        return view('operations.gate-passes.create', [
            'employees' => $employees,
            'autoApproveIds' => $employees
                ->filter(fn ($employee) => $this->gatePasses->willAutoApprove($user, $employee))
                ->pluck('id')
                ->all(),
            'settings' => $settings,
            'selfEmployee' => $user->employee,
            'defaultDuration' => sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60),
            'gatePass' => null,
        ]);
    }

    public function edit(Request $request, GatePass $gatePass): View
    {
        $this->assertVisible($gatePass);
        abort_unless($request->user()->canEditGatePass($gatePass), 403);
        $gatePass->loadMissing('employee');

        $settings = GatePassSetting::forCompany($this->companyId());
        $user = $request->user();
        $employees = $this->assignableEmployees($user->isGatePassAdmin())
            ->get(['id', 'company_id', 'employee_code', 'first_name', 'middle_name', 'last_name']);
        if ($gatePass->employee && ! $employees->contains('id', $gatePass->employee_id)) {
            $employees = $employees->prepend($gatePass->employee);
        }

        return view('operations.gate-passes.create', [
            'employees' => $employees,
            'autoApproveIds' => [],
            'settings' => $settings,
            'selfEmployee' => $user->employee,
            'defaultDuration' => sprintf('%02d:%02d', intdiv((int) $gatePass->duration_minutes, 60), ((int) $gatePass->duration_minutes) % 60),
            'gatePass' => $gatePass,
        ]);
    }

    public function store(StoreGatePassRequest $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $pass = $this->gatePasses->create(
            $user,
            $request->validated(),
            $this->assignableEmployees($user->isGatePassAdmin())->findOrFail($request->integer('employee_id'))
        );
        $message = $pass->isPending()
            ? 'Gate Pass requested. Parent must approve before the OUT machine will allow exit.'
            : 'Gate Pass approved. OUT machine access is available until '.$pass->expires_at?->format('h:i A').'.';

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => $message,
                'redirect' => route('gate-passes.show', $pass),
            ]);
        }

        return redirect()->route('gate-passes.show', $pass)->with('success', $message);
    }

    public function show(GatePass $gatePass): View
    {
        $this->assertVisible($gatePass);
        GatePass::expireStale();
        $gatePass->refresh()->load(['employee.department', 'employee.manager', 'decider.employee', 'creator.employee']);
        $user = request()->user();

        return view('operations.gate-passes.show', [
            'gatePass' => $gatePass,
            'canDecide' => $gatePass->isPending()
                && $gatePass->employee
                && $user->canApproveGatePassFor($gatePass->employee),
            'canReject' => $gatePass->isPending()
                && $gatePass->employee
                && $user->canRejectGatePassFor($gatePass->employee),
            'canDownloadPass' => (bool) $user?->isSuperAdmin(),
        ]);
    }

    public function approve(Request $request, GatePass $gatePass): RedirectResponse|JsonResponse
    {
        $this->authorizeAny('gate_passes.view');
        $this->assertVisible($gatePass);
        $pass = $this->gatePasses->approve($gatePass, $request->user(), $request->boolean('no_cutoff'));
        $cutoff = $pass->isOfficeWork() ? '' : ($pass->no_cutoff ? ' Working hours are not cut.' : ' Time outside break is cut from working hours.');
        if ($pass->expires_at?->lt(now())) {
            $message = 'Approved late: the requested time ended at '.$pass->expires_at->format('h:i A').', so OUT stays closed. Make a new pass if they still need to go.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        return $this->done($request, 'Gate Pass approved. OUT machine access is available until '.$pass->expires_at?->format('h:i A').'.'.$cutoff.' '.$pass->employee?->full_name.' has been notified.', url()->previous());
    }

    public function cutoffPreview(Request $request, GatePass $gatePass, GatePassCutoff $cutoff): JsonResponse
    {
        $this->authorizeAny('gate_passes.view');
        $this->assertVisible($gatePass);
        $gatePass->loadMissing('employee.department');
        abort_unless($gatePass->employee && $request->user()->canApproveGatePassFor($gatePass->employee), 403);

        return response()->json($cutoff->preview($gatePass));
    }

    public function cutoff(Request $request, GatePass $gatePass): RedirectResponse
    {
        $this->authorizeAny('gate_passes.view');
        $this->assertVisible($gatePass);
        $pass = $this->gatePasses->setCutoff($gatePass, $request->user(), $request->boolean('no_cutoff'));

        return back()->with('success', $pass->no_cutoff
            ? 'Gate Pass updated. Working hours are not cut for '.$pass->employee?->full_name.'.'
            : 'Gate Pass updated. Time outside break is cut from working hours for '.$pass->employee?->full_name.'.');
    }

    public function reject(Request $request, GatePass $gatePass): RedirectResponse|JsonResponse
    {
        $this->authorizeAny('gate_passes.view');
        $this->assertVisible($gatePass);
        $pass = $this->gatePasses->reject($gatePass, $request->user(), $request->validate([
            'decision_note' => ['required', 'string', 'min:3', 'max:500'],
        ])['decision_note']);

        return $this->done($request, 'Gate Pass rejected. OUT machine stays closed. '.$pass->employee?->full_name.' has been notified.', url()->previous());
    }

    public function cancel(Request $request, GatePass $gatePass): RedirectResponse|JsonResponse
    {
        $this->authorizeAny('gate_passes.view');
        $this->assertVisible($gatePass);
        $pass = $this->gatePasses->cancel($request->user(), $gatePass, $request->input('decision_note'));

        return $this->done($request, 'Gate Pass cancelled. OUT lock follows Settings again for '.$pass->employee?->full_name.'.', route('gate-passes.show', $pass));
    }

    public function update(UpdateGatePassRequest $request, GatePass $gatePass): RedirectResponse|JsonResponse
    {
        $this->assertVisible($gatePass);
        $this->gatePasses->update($request->user(), $gatePass, $request->validated());

        return $this->done($request, 'Gate Pass updated.', route('gate-passes.show', $gatePass));
    }

    public function destroy(Request $request, GatePass $gatePass): RedirectResponse|JsonResponse
    {
        $this->assertVisible($gatePass);
        $this->gatePasses->delete($request->user(), $gatePass);

        return $this->done($request, 'Gate Pass deleted.', route('gate-passes.index'));
    }

    public function settings(): View
    {
        $this->authorizeAny('gate_passes.manage');

        return view('operations.gate-passes.settings', [
            'settings' => GatePassSetting::forCompany($this->companyId()),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $this->authorizeAny('gate_passes.manage');
        $data = $request->validate([
            'max_duration_minutes' => ['required', 'integer', 'min:15', 'max:1440'],
            'default_duration_minutes' => ['required', 'integer', 'min:15', 'max:1440'],
        ]);

        GatePassSetting::forCompany($this->companyId())->update([
            'allow_self_apply' => $request->boolean('allow_self_apply'),
            'require_parent_approval' => $request->boolean('require_parent_approval'),
            'prevent_duplicate_active' => $request->boolean('prevent_duplicate_active'),
            ...$data,
        ]);

        return redirect()->route('gate-passes.settings')->with('success', 'Gate Pass rules saved.');
    }

    protected function assertVisible(GatePass $gatePass): void
    {
        $this->authorizeAny('gate_passes.view');
        abort_unless($this->gatePassEmployees(request()->user())->whereKey($gatePass->employee_id)->exists(), 404);
    }

    /**
     * Gate Pass scope: Super Admin / HR Admin / gate_passes.manage see visible company employees;
     * every linked parent or staff login sees only themselves + their reporting-tree children.
     */
    private function gatePassEmployees(User $user): Builder
    {
        if ($user->isGatePassAdmin()) {
            return $this->activeEmployees();
        }
        $user->loadMissing('employee');
        if ($user->employee) {
            $ids = $user->employee->familyMemberIds()->map(fn ($id) => (int) $id)->values()->all();

            return $ids === []
                ? $this->activeEmployees()->whereRaw('1 = 0')
                : $this->activeEmployees()->whereIn('id', $ids);
        }

        return $this->activeEmployees();
    }

    /**
     * @return array{
     *     q: string,
     *     scope: string,
     *     status: string,
     *     starts_on: string,
     *     ends_on: string,
     *     all_dates: bool,
     *     employee_id: ?int,
     *     work_type: string,
     *     leave_kind: string,
     *     duration_filter: string,
     *     cutoff_filter: string
     * }
     */
    private function resolveFilters(Request $request, bool $canSeeOthers): array
    {
        $today = now()->toDateString();
        $parseDate = static function (mixed $raw): ?string {
            $str = trim((string) $raw);
            if ($str === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
                return null;
            }
            try {
                return Carbon::createFromFormat('Y-m-d', $str)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        };

        $allDates = $request->boolean('all_dates');
        if ($allDates) {
            $startsOn = '';
            $endsOn = '';
        } elseif ($request->filled('date')) {
            $single = $parseDate($request->input('date')) ?? $today;
            $startsOn = $single;
            $endsOn = $single;
        } elseif ($request->filled('starts_on') || $request->filled('ends_on')) {
            $s = $parseDate($request->input('starts_on'));
            $e = $parseDate($request->input('ends_on'));
            $startsOn = $s ?? $e ?? $today;
            $endsOn = $e ?? $s ?? $today;
            if ($startsOn > $endsOn) {
                [$startsOn, $endsOn] = [$endsOn, $startsOn];
            }
        } else {
            $startsOn = $today;
            $endsOn = $today;
        }

        $scope = (string) $request->input('scope', 'all');
        if (! $canSeeOthers || $scope === 'mine') {
            $scope = 'mine';
        } else {
            $scope = 'all';
        }

        $leaveKind = (string) $request->input('leave_kind', '');
        if (! in_array($leaveKind, ['return', 'early'], true)) {
            $leaveKind = '';
        }

        $durationFilter = (string) $request->input('duration_filter', '');
        if (! in_array($durationFilter, ['0-30', '31-60', '61-120', '121-180', '181+'], true)) {
            $durationFilter = '';
        }

        $cutoffFilter = (string) $request->input('cutoff_filter', '');
        if (! in_array($cutoffFilter, ['cutoff', 'no_cutoff'], true)) {
            $cutoffFilter = '';
        }

        $workType = (string) $request->input('work_type', '');
        if (! in_array($workType, [GatePass::WORK_PERSONAL, GatePass::WORK_OFFICE], true)) {
            $workType = '';
        }

        return [
            'q' => trim((string) $request->input('q', '')),
            'scope' => $scope,
            'status' => trim((string) $request->input('status', '')),
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'all_dates' => $allDates,
            'employee_id' => $scope === 'mine' ? null : ($request->integer('employee_id') ?: null),
            'work_type' => $workType,
            'leave_kind' => $leaveKind,
            'duration_filter' => $durationFilter,
            'cutoff_filter' => $cutoffFilter,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, User $user, array $filters): Builder
    {
        $this->applyDateRange($query, $filters['starts_on'], $filters['ends_on']);

        if ($filters['scope'] === 'mine') {
            $user->loadMissing('employee');
            if ($user->employee) {
                $query->where('employee_id', $user->employee->id);
            } else {
                $query->where('created_by', $user->id);
            }
        } elseif (! empty($filters['employee_id'])) {
            $query->where('employee_id', (int) $filters['employee_id']);
        }

        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }
        if ($filters['work_type'] !== '') {
            $query->where('work_type', $filters['work_type']);
        }
        if ($filters['leave_kind'] === 'early') {
            $query->where('is_early_leave', true);
        } elseif ($filters['leave_kind'] === 'return') {
            $query->where('is_early_leave', false);
        }

        match ($filters['duration_filter']) {
            '0-30' => $query->where('is_early_leave', false)->whereBetween('duration_minutes', [0, 30]),
            '31-60' => $query->where('is_early_leave', false)->whereBetween('duration_minutes', [31, 60]),
            '61-120' => $query->where('is_early_leave', false)->whereBetween('duration_minutes', [61, 120]),
            '121-180' => $query->where('is_early_leave', false)->whereBetween('duration_minutes', [121, 180]),
            '181+' => $query->where(fn (Builder $inner) => $inner->where('is_early_leave', true)->orWhere('duration_minutes', '>=', 181)),
            default => null,
        };

        if ($filters['cutoff_filter'] === 'cutoff') {
            $query->where('work_type', GatePass::WORK_PERSONAL)->where('no_cutoff', false);
        } elseif ($filters['cutoff_filter'] === 'no_cutoff') {
            $query->where('work_type', GatePass::WORK_PERSONAL)->where('no_cutoff', true);
        }

        if ($filters['q'] !== '') {
            $query->search($filters['q']);
        }

        return $query;
    }

    private function applyDateRange(Builder $query, string $startsOn, string $endsOn): Builder
    {
        if ($startsOn === '' || $endsOn === '') {
            return $query;
        }

        $driver = $query->getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            return $query->whereDate('date', '>=', $startsOn)->whereDate('date', '<=', $endsOn);
        }

        return $query->where('date', '>=', $startsOn)->where('date', '<=', $endsOn);
    }

    private function done(Request $request, string $message, string $to): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => $message, 'redirect' => $to]);
        }

        return redirect($to)->with('success', $message);
    }
}
