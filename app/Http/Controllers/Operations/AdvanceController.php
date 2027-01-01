<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\Advance;
use App\Models\AdvancePayoutSheet;
use App\Models\AdvanceRecovery;
use App\Models\AdvanceRecoveryEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\SalarySheetLine;
use App\Models\User;
use App\Notifications\AdvanceNotice;
use App\Services\AccessScope;
use App\Services\Operations\AdvancePayoutService;
use App\Services\Operations\AdvanceRecoveryService;
use App\Services\Operations\KotakBankExporter;
use App\Support\PayAccess;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdvanceController extends Controller
{
    use UsesWorkspace;

    public function __construct(
        private readonly AdvanceRecoveryService $recoveries,
        private readonly AdvancePayoutService $payouts,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeAny('advances.view', 'advances.manage', 'advances.decide', 'salary.manage');
        $partial = $request->ajax() || $request->boolean('partial');
        $user = $request->user();
        $canManage = $user->hasPermission('advances.manage') || $user->hasPermission('salary.manage');
        $isWorkerView = PayAccess::staffLogin($user) && ! $canManage && ! $user->hasPermission('advances.decide');

        $canCreate = PayAccess::canApplyAdvance($user);
        $canDecide = ! $isWorkerView && $user->hasPermission('advances.decide');
        $canPayout = ! $isWorkerView && ($canDecide || $user->hasPermission('payments.release'));

        if ($request->boolean('payouts')) {
            abort_unless($canPayout, 403);

            return view('operations.advances._payouts', [
                'payoutSheets' => $this->payoutSheets($user),
                'canPayout' => $canPayout,
                'canDeletePayout' => $user->isSuperAdmin(),
            ]);
        }

        if ($isWorkerView) {
            $ownId = PayAccess::ownEmployeeId($user);
            $employeeIds = $ownId ? collect([$ownId]) : collect();
        } else {
            $employeeIds = $this->activeEmployees()->pluck('id');
        }

        $query = Advance::query()
            ->whereIn('employee_id', $employeeIds->all() ?: [0])
            ->with([
                'employee.department',
                'employee.currentSalary',
                'author:id,name',
                'author.employee:id,user_id,employee_code',
                'decider:id,name',
                'decider.employee:id,user_id,employee_code',
                'recoveries' => fn ($q) => $q->where('status', 'posted')->with('sheet:id,title,starts_on,ends_on')->orderBy('id'),
            ]);
        $this->applySearch($query, $request);
        $this->applyListFilters($query, $request);

        $stats = [
            'pending' => (clone $query)->where('status', 'pending')->count(),
            'active' => (clone $query)->where('status', 'active')->count(),
            'deducted' => (clone $query)->where('status', 'completed')->count(),
            'balance' => (float) (clone $query)->where('status', 'active')->sum('balance'),
        ];

        if (in_array($request->input('status'), ['pending', 'active', 'rejected', 'closed', 'completed'], true)) {
            $query->where('status', $request->input('status'));
        }

        $companyWide = $canManage || $user->isSuperAdmin() || $user->hasRole('hr-admin');
        $page = $query->latest()->paginate(\App\Support\PageSize::resolve($request, 20))->withQueryString();
        $pieceNets = $this->pieceNets($page->getCollection()->pluck('employee_id')->all());
        $filters = [
            'q' => trim((string) $request->input('q', '')),
            'status' => (string) $request->input('status', ''),
            'department_id' => (string) $request->input('department_id', ''),
            'from' => (string) $request->input('from', ''),
            'to' => (string) $request->input('to', ''),
        ];

        return view($partial ? 'operations.advances._list' : 'operations.advances.index', [
            'advances' => $page,
            'pieceNets' => $pieceNets,
            'employees' => $partial || ! $canCreate ? collect() : $this->assignableEmployees($companyWide)->with(['currentSalary', 'department'])->get(),
            'departments' => $partial || $isWorkerView
                ? collect()
                : Department::query()->visibleTo($user)->where('company_id', $this->companyId())->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'payoutSheets' => $partial || ! $canPayout ? collect() : $this->payoutSheets($user),
            'canEdit' => $canManage,
            'canCreate' => $canCreate,
            'isWorkerView' => $isWorkerView,
            'canDecide' => $canDecide,
            'canPayout' => $canPayout,
            'canDeletePayout' => $user->isSuperAdmin(),
            'isSuperAdmin' => $user->isSuperAdmin(),
            'stats' => $stats,
            'filters' => $filters,
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless(PayAccess::canApplyAdvance($user), 403);
        $canManage = $user->hasPermission('advances.manage') || $user->hasPermission('salary.manage');
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'min:1'],
        ]);
        $companyWide = $canManage || $user->isSuperAdmin() || $user->hasRole('hr-admin');
        $employee = $this->assignableEmployees($companyWide)->findOrFail($data['employee_id']);
        $given = now();
        $advance = Advance::query()->create([
            'employee_id' => $employee->id,
            'created_by' => $request->user()->id,
            'title' => $data['title'],
            'amount' => $data['amount'],
            'emi' => $data['amount'],
            'balance' => $data['amount'],
            'starts_on' => $given->toDateString(),
            'status' => 'pending',
        ]);
        $this->recoveries->recordAdvanceEvent($advance, 'created', $request->user()->id);
        $this->notify($advance, 'pending', $request->user()->id);

        $message = 'Advance request sent for '.$given->format('F Y').'. The accountant must approve it before salary can deduct it.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function update(Request $request, Advance $advance): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $isSuperAdmin = $user->isSuperAdmin();
        abort_unless($user->hasPermission('advances.manage') || $user->hasPermission('salary.manage'), 403);
        $this->guard($advance);

        if (! $isSuperAdmin && ! $advance->isPending()) {
            $message = 'Only a pending advance can be edited.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withErrors(['status' => $message]);
        }

        $rules = [
            'title' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'min:1'],
        ];
        if ($isSuperAdmin) {
            $rules['starts_on'] = ['nullable', 'date'];
            $rules['balance'] = ['nullable', 'numeric', 'min:0'];
        }
        $data = $request->validate($rules);

        $amount = round((float) $data['amount'], 2);
        $oldAmount = round((float) $advance->amount, 2);

        if ($isSuperAdmin) {
            $hasBalanceInput = array_key_exists('balance', $data) && $data['balance'] !== null && $data['balance'] !== '';
            if ($hasBalanceInput) {
                $nextBalance = round((float) $data['balance'], 2);
                if ($nextBalance - $amount > 0.001) {
                    $message = 'Remaining balance cannot exceed the advance amount.';
                    if ($request->expectsJson()) {
                        return response()->json(['message' => $message, 'errors' => ['balance' => [$message]]], 422);
                    }

                    return back()->withErrors(['balance' => $message])->withInput();
                }
            } elseif (in_array($advance->status, ['active', 'completed'], true)) {
                $postedSum = round((float) $advance->recoveries()->where('status', 'posted')->sum('amount'), 2);
                $nextBalance = round(max(0.0, $amount - $postedSum), 2);
            } else {
                $nextBalance = $amount;
            }

            $nextStatus = in_array($advance->status, ['active', 'completed'], true)
                ? ($nextBalance <= 0.001 ? 'completed' : 'active')
                : $advance->status;
            $nextDate = ! empty($data['starts_on']) ? (string) $data['starts_on'] : $advance->starts_on?->toDateString();

            DB::transaction(function () use ($advance, $data, $amount, $oldAmount, $nextBalance, $nextStatus, $nextDate, $user): void {
                $advance->update([
                    'title' => $data['title'],
                    'amount' => $amount,
                    'emi' => $amount,
                    'balance' => $nextBalance,
                    'starts_on' => $nextDate,
                    'status' => $nextStatus,
                ]);
                AdvanceRecoveryEvent::query()->create([
                    'advance_id' => $advance->id,
                    'employee_id' => $advance->employee_id,
                    'event' => 'admin_edited',
                    'old_amount' => $oldAmount,
                    'new_amount' => $amount,
                    'reason' => 'Updated by Super Admin',
                    'changed_by' => $user->id,
                    'created_at' => now(),
                ]);
                $this->recoveries->replanEmployee((int) $advance->employee_id, $user->id);
            });
        } else {
            $advance->update([
                'title' => $data['title'],
                'amount' => $amount,
                'emi' => $amount,
                'balance' => $amount,
            ]);
        }

        $message = 'Advance updated.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function destroy(Request $request, Advance $advance): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $isSuperAdmin = $user->isSuperAdmin();
        abort_unless($user->hasPermission('advances.manage') || $user->hasPermission('salary.manage'), 403);
        $this->guard($advance);

        if (! $isSuperAdmin && ! in_array($advance->status, ['pending', 'rejected', 'closed'], true)) {
            $message = 'Only a pending, rejected, or closed advance can be deleted.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withErrors(['status' => $message]);
        }

        DB::transaction(function () use ($advance, $user): void {
            $employeeId = (int) $advance->employee_id;
            AdvanceRecovery::query()
                ->where('advance_id', $advance->id)
                ->where('status', 'planned')
                ->delete();
            $advance->delete();
            $this->recoveries->replanEmployee($employeeId, $user->id);
        });

        $message = 'Advance deleted.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function close(Request $request, Advance $advance): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()->hasPermission('advances.manage') || $request->user()->hasPermission('salary.manage'), 403);
        $this->guard($advance);
        if ($advance->status !== 'active') {
            $message = 'Only an approved advance can be closed.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withErrors(['status' => $message]);
        }

        if ($this->recoveries->hasPendingRecovery($advance)) {
            $message = 'This advance is planned on a pending salary sheet. Change that deduction first.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withErrors(['status' => $message]);
        }

        $advance->update(['status' => 'closed']);
        $this->recoveries->recordAdvanceEvent($advance, 'closed', $request->user()->id);
        $this->recoveries->replanEmployee((int) $advance->employee_id, $request->user()->id);

        $message = 'Advance closed. It will not be deducted from salary.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function approve(Request $request, Advance $advance): RedirectResponse|JsonResponse
    {
        return $this->decide($request, $advance, 'active', null);
    }

    public function bulkApprove(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('advances.decide'), 403);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
        ]);

        $approved = 0;
        $skipped = 0;
        $approvedIds = [];
        foreach ($data['ids'] as $id) {
            $advance = Advance::query()->find($id);
            if (! $advance) {
                $skipped++;

                continue;
            }
            try {
                $this->guard($advance);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                $skipped++;

                continue;
            }
            if (! $advance->isPending()) {
                $skipped++;

                continue;
            }
            $this->markDecided($advance, $request->user(), 'active', null);
            $approved++;
            $approvedIds[] = (int) $advance->id;
        }

        if ($approved === 0) {
            return response()->json([
                'message' => __('No pending advance could be approved.'),
                'approved' => 0,
                'skipped' => $skipped,
            ], 422);
        }

        return response()->json([
            'message' => $approved === 1
                ? __('1 advance approved.')
                : __(':count advances approved.', ['count' => $approved]),
            'approved' => $approved,
            'skipped' => $skipped,
            'approved_ids' => $approvedIds,
        ]);
    }

    public function payoutPreview(Request $request): JsonResponse
    {
        $this->authorizePayout($request);
        $range = $this->payoutRange($request);

        return response()->json($this->payouts->preview(
            $this->companyId(),
            $request->user(),
            $range['from'],
            $range['to'],
            $range['department_id'],
            $range['advance_ids'],
        ));
    }

    public function payoutStore(Request $request): JsonResponse
    {
        $this->authorizePayout($request);
        $range = $this->payoutRange($request);
        $sheet = $this->payouts->generate(
            $this->companyId(),
            $request->user(),
            $range['from'],
            $range['to'],
            $range['department_id'],
            $range['advance_ids'],
        );

        $readyCount = (int) $sheet->kotak_count + (int) $sheet->other_count;

        return response()->json([
            'message' => __('Advance payout sheet generated.'),
            'id' => $sheet->id,
            'kotak_url' => $sheet->kotak_count > 0 ? route('advances.payouts.excel', [$sheet, 'format' => 'kotak']) : null,
            'other_url' => $sheet->other_count > 0 ? route('advances.payouts.excel', [$sheet, 'format' => 'other']) : null,
            'payout_url' => $readyCount > 0 ? route('advances.payouts.excel', [$sheet, 'format' => 'payout']) : null,
        ]);
    }

    public function payoutExcel(Request $request, AdvancePayoutSheet $sheet): StreamedResponse
    {
        $this->authorizePayout($request);
        abort_unless((int) $sheet->company_id === $this->companyId(), 404);
        $format = strtolower(trim((string) $request->query('format', KotakBankExporter::FORMAT_KOTAK)));
        abort_unless(in_array($format, [KotakBankExporter::FORMAT_KOTAK, KotakBankExporter::FORMAT_OTHER, KotakBankExporter::FORMAT_PAYOUT], true), 404);

        $period = strtoupper($sheet->from_on->format('d M Y').' - '.$sheet->to_on->format('d M Y'));
        $exporter = app(KotakBankExporter::class);

        if ($format === KotakBankExporter::FORMAT_PAYOUT) {
            $rows = $this->payouts->payoutExcelRows($sheet);
            abort_if($rows === [], 422, 'This sheet has no ready bank rows.');
            $book = $exporter->advancePayoutWorkbook($rows, $period, $sheet->generated_at);
            $filename = $exporter->advanceFilename($format, $sheet->generated_at);

            return response()->streamDownload(function () use ($book): void {
                (new Xlsx($book))->save('php://output');
            }, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
        }

        $account = $sheet->account ?: $this->payouts->debitAccount($this->companyId());
        $rows = $this->payouts->excelRows($sheet, $format);
        abort_if($rows === [], 422, 'This sheet has no '.$format.' rows.');
        $book = $exporter->advanceWorkbook($account, $format, $rows, $period, $sheet->generated_at);
        $filename = $exporter->advanceFilename($format, $sheet->generated_at);

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function payoutDestroy(Request $request, AdvancePayoutSheet $sheet): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only Super Admin can delete payout sheets.');
        abort_unless((int) $sheet->company_id === $this->companyId(), 404);
        $this->payouts->deleteSheet($sheet);

        return response()->json([
            'message' => __('Advance payout sheet removed.'),
        ]);
    }

    public function reject(Request $request, Advance $advance): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()->hasPermission('advances.decide'), 403);
        $this->guard($advance);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return $this->decide($request, $advance, 'rejected', trim($data['reason']));
    }

    private function decide(Request $request, Advance $advance, string $status, ?string $reason): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()->hasPermission('advances.decide'), 403);
        $this->guard($advance);

        if (! $advance->isPending()) {
            $message = 'This advance request is already decided.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withErrors(['status' => $message]);
        }

        $this->markDecided($advance, $request->user(), $status, $reason);

        $message = $status === 'active' ? 'Advance approved.' : 'Advance rejected.';
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'approved_id' => $status === 'active' ? (int) $advance->id : null,
            ]);
        }

        return back()->with('success', $message);
    }

    private function guard(Advance $advance): void
    {
        $advance->loadMissing('employee');
        abort_unless($advance->employee && (int) $advance->employee->company_id === $this->companyId(), 404);
        abort_unless(
            Employee::query()->visibleTo(request()->user())->whereKey($advance->employee_id)->exists(),
            404,
        );
    }

    private function notify(Advance $advance, string $event, ?int $exceptUserId = null): void
    {
        $advance->loadMissing(['employee.user', 'author']);
        $companyId = (int) ($advance->employee?->company_id ?? 0);
        if ($companyId === 0) {
            return;
        }

        $scope = app(AccessScope::class);
        $recipients = User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->whereIn('slug', ['accounts', 'super-admin', 'hr-admin']))
            ->get()
            ->filter(function (User $user) use ($scope, $companyId, $exceptUserId) {
                if ($exceptUserId && (int) $user->id === $exceptUserId) {
                    return false;
                }

                return $user->isSuperAdmin() || in_array($companyId, $scope->companyIds($user), true);
            });

        if (in_array($event, ['approved', 'rejected'], true) && $advance->author && (int) $advance->author->id !== (int) $exceptUserId) {
            $recipients->push($advance->author);
        }

        $employeeUser = $advance->employee?->user;
        if ($employeeUser && $employeeUser->is_active && (int) $employeeUser->id !== (int) $exceptUserId) {
            $recipients->push($employeeUser);
        }

        $recipients->unique('id')->each(fn (User $user) => $user->notify(new AdvanceNotice($advance, $event)));
    }

    /**
     * @param  list<int|string>  $employeeIds
     * @return array<int, float>
     */
    private function pieceNets(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $nets = [];
        SalarySheetLine::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereHas('sheet', fn (Builder $query) => $query->whereIn('status', ['pending', 'approved']))
            ->orderByDesc('id')
            ->get(['employee_id', 'net'])
            ->each(function (SalarySheetLine $line) use (&$nets): void {
                $id = (int) $line->employee_id;
                if (! array_key_exists($id, $nets)) {
                    $nets[$id] = (float) $line->net;
                }
            });

        return $nets;
    }

    private function markDecided(Advance $advance, User $user, string $status, ?string $reason): void
    {
        $advance->update([
            'status' => $status,
            'decided_by' => $user->id,
            'decided_at' => now(),
            'decision_note' => $reason,
        ]);
        $advance->load(['employee', 'author', 'decider']);
        $this->recoveries->recordAdvanceEvent($advance, $status === 'active' ? 'approved' : 'rejected', $user->id, $reason);
        if ($status === 'active') {
            $this->recoveries->replanEmployee((int) $advance->employee_id, $user->id);
        }
        $this->notify($advance, $status === 'active' ? 'approved' : 'rejected', $user->id);
    }

    private function applyListFilters(Builder $query, Request $request): void
    {
        $departmentId = (int) $request->input('department_id', 0);
        if ($departmentId > 0) {
            $query->whereHas('employee', fn (Builder $employee) => $employee->where('department_id', $departmentId));
        }

        $from = trim((string) $request->input('from', ''));
        $to = trim((string) $request->input('to', ''));
        if ($from !== '' || $to !== '') {
            $fromDate = $from !== '' ? Carbon::parse($from, 'Asia/Kolkata')->toDateString() : '1970-01-01';
            $toDate = $to !== '' ? Carbon::parse($to, 'Asia/Kolkata')->toDateString() : now('Asia/Kolkata')->toDateString();
            if ($fromDate > $toDate) {
                [$fromDate, $toDate] = [$toDate, $fromDate];
            }
            $fromAt = Carbon::parse($fromDate, 'Asia/Kolkata')->startOfDay();
            $toAt = Carbon::parse($toDate, 'Asia/Kolkata')->endOfDay();
            $query->where(function (Builder $inner) use ($fromDate, $toDate, $fromAt, $toAt): void {
                $inner->whereBetween('starts_on', [$fromDate, $toDate])
                    ->orWhereBetween('created_at', [$fromAt, $toAt])
                    ->orWhereBetween('decided_at', [$fromAt, $toAt]);
            });
        }
    }

    /**
     * @return array{from: string, to: string, department_id: int|null, advance_ids: list<int>|null}
     */
    private function payoutRange(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'department_id' => ['nullable', 'integer'],
            'advance_ids' => ['nullable', 'array'],
            'advance_ids.*' => ['integer'],
        ]);

        $from = ! empty($data['from'])
            ? Carbon::parse($data['from'], 'Asia/Kolkata')->toDateString()
            : now('Asia/Kolkata')->startOfMonth()->toDateString();
        $to = ! empty($data['to'])
            ? Carbon::parse($data['to'], 'Asia/Kolkata')->toDateString()
            : now('Asia/Kolkata')->toDateString();

        $ids = collect($data['advance_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        return [
            'from' => $from,
            'to' => $to,
            'department_id' => $this->payouts->departmentId($this->companyId(), $request->user(), $data['department_id'] ?? null),
            'advance_ids' => $ids !== [] ? $ids : null,
        ];
    }

    private function authorizePayout(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->hasPermission('advances.decide') || $user->hasPermission('payments.release'), 403);
    }

    /**
     * @return \Illuminate\Support\Collection<int, AdvancePayoutSheet>
     */
    private function payoutSheets(User $user)
    {
        $visible = Employee::query()
            ->visibleTo($user)
            ->where('company_id', $this->companyId())
            ->pluck('id');

        return AdvancePayoutSheet::query()
            ->where('company_id', $this->companyId())
            ->whereHas('lines', fn (Builder $query) => $query->whereIn('employee_id', $visible->all() ?: [0]))
            ->with([
                'generator.employee',
                'department',
                'lines.employee.department',
                'lines.employee.activeBankAccount',
                'lines.advance.decider.employee',
                'lines.advance.author.employee',
            ])
            ->latest('generated_at')
            ->limit(100)
            ->get()
            ->each(function (AdvancePayoutSheet $sheet) use ($visible): void {
                $sheet->setRelation('lines', $sheet->lines->whereIn('employee_id', $visible->all())->values());
            })
            ->filter(fn (AdvancePayoutSheet $sheet) => $sheet->lines->isNotEmpty())
            ->values();
    }

    protected function applySearch(Builder $query, Request $request): void
    {
        $q = trim((string) $request->input('q', ''));
        if ($q === '') {
            return;
        }

        $like = '%'.$q.'%';
        $query->where(function (Builder $inner) use ($like, $q): void {
            $inner->where('title', 'like', $like)
                ->orWhereHas('employee', fn (Builder $employee) => $employee->search($q));
        });
    }
}
