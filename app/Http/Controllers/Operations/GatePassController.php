<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Http\Requests\StoreGatePassRequest;
use App\Http\Requests\UpdateGatePassRequest;
use App\Models\GatePass;
use App\Models\GatePassSetting;
use App\Services\Operations\GatePassCutoff;
use App\Services\Operations\GatePassService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GatePassController extends Controller
{
    use UsesWorkspace;

    public function __construct(protected GatePassService $gatePasses) {}

    public function index(Request $request): View
    {
        $this->authorizeAny('gate_passes.view');
        GatePass::expireStale();

        $user = $request->user();
        $ids = $this->activeEmployees()->pluck('id');
        $base = GatePass::query()->forEmployees($ids)->with([
            'employee.department',
            'creator.employee:id,user_id,employee_code',
            'decider.employee:id,user_id,employee_code',
        ]);

        $passes = (clone $base)
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->boolean('today'), fn ($query) => $query->today())
            ->when($request->filled('date'), fn ($query) => $query->whereDate('date', $request->date('date')))
            ->when($request->integer('employee_id'), fn ($query) => $query->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('work_type'), fn ($query) => $query->where('work_type', $request->string('work_type')))
            ->when($request->filled('q'), fn ($query) => $query->search((string) $request->input('q')))
            ->latest()
            ->paginate(\App\Support\PageSize::resolve($request, 20))
            ->withQueryString();

        $managed = $user->employee?->managedEmployeeIds() ?? collect();
        $data = [
            'passes' => $passes,
            'stats' => [
                'pending' => (clone $base)->pending()->count(),
                'active' => (clone $base)->active()->count(),
                'approved_today' => (clone $base)->where('status', GatePass::STATUS_APPROVED)->whereDate('decided_at', now()->toDateString())->count(),
                'total' => (clone $base)->count(),
            ],
            'pendingToday' => $managed->isEmpty()
                ? collect()
                : GatePass::query()
                    ->with(['employee.department', 'creator.employee:id,user_id,employee_code'])
                    ->forEmployees($managed)
                    ->pending()
                    ->today()
                    ->latest()
                    ->get(),
            'employees' => $this->activeEmployees()->get(['id', 'employee_code', 'first_name', 'middle_name', 'last_name']),
            'filters' => [
                'q' => (string) $request->input('q', ''),
                'status' => (string) $request->input('status', ''),
                'date' => (string) $request->input('date', ''),
                'employee_id' => $request->integer('employee_id') ?: null,
                'work_type' => (string) $request->input('work_type', ''),
                'today' => $request->boolean('today'),
            ],
            'canCreate' => $user->hasPermission('gate_passes.create'),
            'canDecide' => $user->hasPermission('gate_passes.approve')
                || $user->hasPermission('gate_passes.reject')
                || $user->hasPermission('gate_passes.decide')
                || $user->hasPermission('gate_passes.manage')
                || ($user->employee && $user->employee->managedEmployeeIds()->isNotEmpty()),
            'canManage' => $user->hasPermission('gate_passes.manage'),
        ];

        if ($request->ajax() || $request->boolean('partial')) {
            return view('operations.gate-passes._board', $data);
        }

        return view('operations.gate-passes.index', $data);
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
        abort_unless($this->activeEmployees()->whereKey($gatePass->employee_id)->exists(), 404);
    }

    private function done(Request $request, string $message, string $to): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => $message, 'redirect' => $to]);
        }

        return redirect($to)->with('success', $message);
    }
}
